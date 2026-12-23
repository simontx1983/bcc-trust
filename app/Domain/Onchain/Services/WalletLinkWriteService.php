<?php

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\Contracts\WalletLinkWriteInterface;
use BCC\Trust\Core\Support\WalletAddressValidator;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;

/**
 * Write service for bcc_wallet_links, exposed via WalletLinkWriteInterface.
 *
 * Allows trust-engine to write wallet records to the canonical store
 * without direct cross-plugin table access.
 */
final class WalletLinkWriteService implements WalletLinkWriteInterface
{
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

        // Revoke the wallet's claims BEFORE its link goes. On a failure
        // nothing is deleted and this answers false, so the disconnect event
        // does not fire either; the caller may retry.
        if (!self::revokeClaimsBeforeUnlink($userId, $walletAddress, (int) $chain->id, $walletLinkId)) {
            return false;
        }

        return WalletRepository::delete($walletLinkId, $userId);
    }

    /**
     * Revoke every verified claim a wallet proved, BEFORE its link is
     * deleted. Both unlink paths call this: unlinkWallet() above and the
     * REST unlink (WalletController::rest_unlink_wallet).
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
    public static function revokeClaimsBeforeUnlink(int $userId, string $walletAddress, int $chainId, int $walletLinkId): bool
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
