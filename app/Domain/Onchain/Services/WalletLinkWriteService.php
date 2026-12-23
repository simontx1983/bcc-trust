<?php

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\Contracts\WalletLinkWriteInterface;
use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Core\Support\WalletAddressValidator;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;

/**
 * Write service for bcc_wallet_links, exposed via WalletLinkWriteInterface.
 *
 * Allows trust-engine to write wallet records to the canonical store
 * without direct cross-plugin table access.
 *
 * @phpstan-import-type WalletWithChain from WalletRepository
 */
final class WalletLinkWriteService implements WalletLinkWriteInterface
{
    /** removeOwnWallet(): the link is gone. */
    public const REMOVED = 'removed';
    /** removeOwnWallet(): no such wallet of this member; nothing was changed. */
    public const NOT_FOUND = 'not_found';
    /** removeOwnWallet(): refused, it is the member's only way back in. */
    public const LAST_WAY_IN = 'last_way_in';
    /** removeOwnWallet(): could not be done now, the wallet is still linked. */
    public const UNAVAILABLE = 'unavailable';

    /** Seconds one removal waits for another removal by the same member. */
    private const REMOVAL_LOCK_WAIT = 5;

    public function linkWallet(
        int $userId,
        string $chainSlug,
        string $walletAddress,
        int $postId = 0,
        string $walletType = 'user',
        string $label = ''
    ): int {
        // Resolve chain slug → chain_id
        $chain = ChainRepository::getBySlug($chainSlug);
        if (!$chain) {
            return 0;
        }

        $chainId = (int) $chain->id;

        // Every link is written here, so this is where the rule holds
        // whatever the caller checked: a wallet is linked only in the form of
        // its own chain. The routes ask first, for a clear answer.
        $form = WalletAddressValidator::chainForm($walletAddress, $chain);
        if ($form !== WalletAddressValidator::FORM_OWN) {
            \BCC\Core\Log\Logger::error('[bcc-onchain] wallet link refused: the address is not in the form of its chain', [
                'user_id' => $userId,
                'chain'   => $chainSlug,
                'form'    => $form,
            ]);
            return 0;
        }

        // Atomic insert-or-find: uses INSERT ... ON DUPLICATE KEY UPDATE
        // against the UNIQUE KEY (user_id, chain_id, wallet_address).
        // Eliminates the TOCTOU race between exists() check and insert().
        $result = WalletRepository::insertOrFind([
            'user_id'        => $userId,
            'post_id'        => $postId,
            'wallet_address' => $walletAddress,
            'chain_id'       => $chainId,
            'wallet_type'    => $walletType,
            'label'          => $label,
        ]);

        $walletLinkId = $result['id'];

        if (!$walletLinkId) {
            return 0;
        }

        // Mark verified immediately (the caller already verified the sig).
        // Called on BOTH the inserted and the found path: if a prior attempt
        // created the row via insertOrFind but died before verifying, the
        // retry hits ODK-UPDATE (inserted=false) and this heals the row.
        // verify() is idempotent (verified_at IS NULL guard), so re-linking
        // an already-verified wallet is a harmless no-op.
        WalletRepository::verify($walletLinkId);

        if ($result['inserted']) {
            // Auto-set primary if first wallet on this chain for this user
            $chainCount = WalletRepository::countForUserByChain($userId, $chainId);
            if ($chainCount <= 1) {
                WalletRepository::setPrimary($walletLinkId, $userId);
            }
        }

        return $walletLinkId;
    }

    public function unlinkWallet(int $userId, string $chainSlug, string $walletAddress): bool
    {
        $chain = ChainRepository::getBySlug($chainSlug);
        if (!$chain) {
            return false;
        }

        $walletLinkId = WalletRepository::findIdByUserChainAddress(
            $userId,
            (int) $chain->id,
            $walletAddress
        );

        if (!$walletLinkId) {
            return false;
        }

        // On any refusal the link stays and this answers false, so the
        // disconnect event does not fire either; the caller may retry.
        return self::removeOwnWallet($userId, $walletLinkId)['outcome'] === self::REMOVED;
    }

    /**
     * Remove one of a member's own wallets. Both unlink paths end here:
     * unlinkWallet() above and the REST unlink
     * (WalletController::rest_unlink_wallet).
     *
     * A member's removals run one at a time, under one lock around ALL of
     * it: reading the wallet, checking that another way to sign in is left,
     * revoking the wallet's claims and deleting the link. Each removal
     * therefore decides on what the previous one left behind. This is the
     * outermost lock: revoking a claim takes locks of its own.
     *
     * The check: an account without a usable recovery email signs in with a
     * wallet only, so its last wallet that can sign in stays. A wallet on a
     * switched-off chain is not such a wallet.
     *
     * Before anything changes, the job that finishes the clean-up is stored
     * ({@see WalletRemovalCleanup}). Without it there is no removal. A
     * removal that fails after that leaves a job which finds the wallet
     * still linked and stops by itself.
     *
     * Whatever could not be read or locked refuses the removal.
     *
     * With $endSessions every session of the account ends right before the
     * delete, and once more right after it. If they can't be ended before it,
     * the wallet stays. If the delete itself fails after that, the member
     * signs in again: the wallet is still linked.
     * The caller's own session is checked again under the lock; if it ended
     * while the request waited, nothing changes.
     *
     * @return array{outcome: self::REMOVED|self::NOT_FOUND|self::LAST_WAY_IN|self::UNAVAILABLE, wallet: WalletWithChain|null}
     *         `wallet` is the row as it was before the delete, on REMOVED only
     */
    public static function removeOwnWallet(int $userId, int $walletLinkId, bool $endSessions = false): array
    {
        $lock = self::removalLockName($userId);
        if (!AdvisoryLock::acquire($lock, self::REMOVAL_LOCK_WAIT)) {
            return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
        }

        try {
            if ($endSessions && !self::callersSessionIsLive()) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
            }

            // Someone else's id and an absent one answer the same, and
            // nothing is deleted.
            try {
                $wallet = WalletRepository::getByIdOrThrow($walletLinkId);
            } catch (RepositoryReadFailure) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null]; // Logged where it failed.
            }
            if ($wallet === null || (int) $wallet->user_id !== $userId) {
                return ['outcome' => self::NOT_FOUND, 'wallet' => null];
            }

            $hasEmail = empty($wallet->verified_at) ? true : AccountRecoveryService::hasRecoveryEmailOrUnknown($userId);
            if ($hasEmail === null) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
            }
            if (!$hasEmail) {
                $others = WalletRepository::countOtherSignInWallets($userId, $walletLinkId);
                if ($others === null) {
                    return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
                }
                if ($others === 0) {
                    return ['outcome' => self::LAST_WAY_IN, 'wallet' => null];
                }
            }

            if (!self::storeCleanup($userId, $walletLinkId, (string) ($wallet->wallet_address ?? ''), (string) ($wallet->chain_slug ?? ''), (int) ($wallet->chain_id ?? 0))) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
            }

            // Revoke what the wallet granted BEFORE the link goes, so a claim
            // never outlives the wallet that justified it.
            if (!self::revokeClaimsBeforeUnlink(
                $userId,
                (string) ($wallet->wallet_address ?? ''),
                (int) ($wallet->chain_id ?? 0),
                $walletLinkId
            )) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
            }

            // The last step before the delete, so that nothing else can fail
            // in between.
            if ($endSessions && JwtToken::revokeAllForUser($userId) === null) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null]; // Logged there.
            }

            // The row was read above under this lock, so a delete that
            // removes nothing is a failed write, not "already gone".
            if (!WalletRepository::delete($walletLinkId, $userId)) {
                return ['outcome' => self::UNAVAILABLE, 'wallet' => null];
            }

            // Again, for a session that began since. The wallet is gone, so a
            // failure (logged there) doesn't undo the removal.
            if ($endSessions) {
                JwtToken::revokeAllForUser($userId);
            }

            return ['outcome' => self::REMOVED, 'wallet' => $wallet];
        } finally {
            AdvisoryLock::release($lock);
        }
    }

    /** A request without a bearer token (a WordPress cookie) has no such session to lose. */
    private static function callersSessionIsLive(): bool
    {
        $token = BearerAuth::readBearerToken();

        return $token === null || JwtToken::decode($token)['ok'] === true;
    }

    /**
     * One lock per member and site. MySQL's named locks are shared by every
     * database on the server, so the name carries the database and the table
     * prefix (hashed: a lock name may have 64 characters).
     */
    public static function removalLockName(int $userId): string
    {
        $site = substr(hash('sha256', DB_NAME . '|' . WalletRepository::table()), 0, 12);

        return 'bcc_wallet_removal_' . $site . '_' . $userId;
    }

    /** False when the points could not be read or the job was not stored. */
    private static function storeCleanup(int $userId, int $walletLinkId, string $walletAddress, string $chainSlug, int $chainId): bool
    {
        try {
            $stored = WalletRemovalCleanup::store(
                $userId,
                $walletLinkId,
                SignalRepository::idsForWalletOrThrow($userId, $walletAddress, $chainSlug),
                $chainId
            );
            $reason = 'the job was not accepted';
        } catch (\Throwable $e) {
            $stored = false;
            $reason = $e->getMessage();
        }

        if (!$stored) {
            \BCC\Core\Log\Logger::error('[bcc-onchain] wallet unlink refused: its clean-up could not be stored', [
                'user_id'        => $userId,
                'wallet_link_id' => $walletLinkId,
                'error'          => $reason,
            ]);
        }

        return $stored;
    }

    /**
     * Revoke every verified claim a wallet proved, BEFORE its link is
     * deleted. Called by removeOwnWallet() only.
     *
     * Each revoke goes through the audited path (ClaimService::
     * revokeAllForUser, reason `wallet_unlinked`), which frees the page it
     * granted. It cannot share one transaction with the delete:
     * revokeAllForUser must not run inside TransactionManager::run().
     *
     * Returns true when the unlink may go ahead, false when a revoke failed
     * (logged). On false the caller keeps the link; claims revoked before
     * the failure stay revoked. That direction is safe (a member can
     * re-claim). The opposite, a claim left on a wallet that is gone, is
     * what this prevents.
     *
     * A blank address revokes nothing and may go ahead: a wallet's claims
     * are the ones stored with that exact address (and proven by a wallet),
     * no claim proven by a wallet stores a blank one, and the claim read
     * refuses a blank address (the same guard as BonusService::
     * handleWalletDisconnect).
     */
    private static function revokeClaimsBeforeUnlink(int $userId, string $walletAddress, int $chainId, int $walletLinkId): bool
    {
        if (trim($walletAddress) === '') {
            return true;
        }

        try {
            [$actorKind, $actorId] = ClaimService::initiatorFor($userId, get_current_user_id());
            ClaimService::revokeAllForUser(
                $userId,
                'wallet_unlinked',
                $walletAddress,
                $chainId > 0 ? $chainId : null,
                $actorKind,
                $actorId
            );
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-onchain] wallet unlink refused: its claims could not be revoked first', [
                'user_id'        => $userId,
                'wallet_link_id' => $walletLinkId,
                'error'          => $e->getMessage(),
            ]);
            return false;
        }

        return true;
    }
}
