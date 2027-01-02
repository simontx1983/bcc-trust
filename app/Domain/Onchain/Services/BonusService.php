<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies on-chain trust bonuses to page scores via the ScoreContributor contract.
 *
 * Two entry points:
 *   - applyBonus()      — raw bonus application (signals only)
 *   - applyClaimBonus() — combined signals + claim bonuses after a claim is verified
 */
final class BonusService
{
    /** The page has its new bonus. */
    public const WRITTEN = 'written';
    /** Not now; BonusRetryService computes it again. */
    public const QUEUED = 'queued';
    /** Neither: nothing will repeat it by itself. */
    public const FAILED = 'failed';

    /**
     * Claim bonus values by role.
     */
    private const CLAIM_BONUS_MAP = [
        'operator' => 5.0,
        'creator'  => 5.0,
        'holder'   => 1.0,
    ];

    /** Pages of one owner that one recompute brings up to date, at most. */
    public const OWNER_PAGES_MAX = 50;

    /**
     * Apply an on-chain bonus to a page's trust score.
     *
     * Delegates to bcc-trust's Core domain via ScoreContributorInterface.
     * If unavailable, queues for retry.
     *
     * @return self::WRITTEN|self::QUEUED|self::FAILED
     */
    public static function applyBonus(int $pageId, float $bonus): string
    {
        if (!class_exists('\\BCC\\Core\\ServiceLocator')
            || !\BCC\Core\ServiceLocator::hasRealService(\BCC\Core\Contracts\ScoreContributorInterface::class)
        ) {
            return self::queue($pageId, $bonus);
        }

        $contributor = \BCC\Core\ServiceLocator::resolveScoreContributor();
        $applied     = $contributor->applyBonus($pageId, 'onchain', $bonus);

        if (!$applied) {
            return self::queue($pageId, $bonus);
        }

        BonusRetryService::clear($pageId);

        return self::WRITTEN;
    }

    /** @return self::QUEUED|self::FAILED */
    private static function queue(int $pageId, float $bonus): string
    {
        return BonusRetryService::queue($pageId, $bonus) ? self::QUEUED : self::FAILED;
    }

    /**
     * Handle wallet disconnect: revoke claims for the wallet and recalculate bonuses.
     *
     * Extracted from the boot file closure so business logic lives in a service.
     *
     * Atomicity: the claim delete and signal delete MUST commit together.
     * Under DB latency spikes (200-500ms), a PHP timeout between the two
     * deletes would leave claims revoked but signals intact — yielding an
     * inflated onchain_bonus that only self-heals on the next signal refresh
     * (up to 24h later). Both deletes run inside a single transaction;
     * recomputeAndApply runs AFTER commit because it takes an advisory lock
     * and calls the trust-engine, neither of which belong inside a DB txn.
     */
    public static function handleWalletDisconnect(int $userId, string $chainSlug, string $walletAddress): void
    {
        // A blank address is no wallet: there is nothing to revoke or purge,
        // and matching on it would reach claims that store no wallet.
        if (trim($walletAddress) === '') {
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-onchain] handleWalletDisconnect: blank wallet address ignored', [
                    'user_id' => $userId,
                    'chain'   => $chainSlug,
                ]);
            }
            return;
        }

        // Resolve chain_id so deletion is scoped to the specific chain.
        // Prevents collateral deletion of claims on other chains sharing
        // the same address format (e.g., Ethereum + Polygon + Arbitrum).
        // A since-deactivated chain is still that chain: resolve it too, so
        // the unlink stays scoped to it rather than matching the address on
        // every chain. Only a truly unknown slug falls back to the wallet
        // alone (the revoke stays audited either way).
        $chainId = \BCC\Trust\Onchain\Repositories\ChainRepository::resolveId($chainSlug)
            ?? ($chainSlug !== '' ? \BCC\Trust\Onchain\Repositories\ChainRepository::resolveIdAnyState($chainSlug) : null);

        try {
            // F-521: revoke-and-release FIRST. Each verified claim on this
            // wallet is revoked through the audited path, which frees the page
            // it granted (PeepSo owner and author) and fires
            // bcc_onchain_claim_revoked. A failure throws before the purge, so
            // nothing is removed unaudited.
            //
            // ⛔ NOT a repeat of the revoke that ran before the link was
            // deleted. A claim written between that revoke and the delete
            // makes the delete wait (lockVerifiedLinkOrThrow() holds the link
            // row), so it is found here, after the delete, and only here.
            [$actorKind, $actorId] = ClaimService::initiatorFor($userId, get_current_user_id());
            ClaimService::revokeAllForUser($userId, 'wallet_unlinked', $walletAddress, $chainId, $actorKind, $actorId);

            // Both deletes run atomically inside the repository's own
            // transaction. Services-layer code does not touch $wpdb
            // transaction control directly — that rule is enforced by
            // arch-guardrails.
            $deleted = \BCC\Trust\Onchain\Repositories\ClaimRepository::purgeDisconnectedWallet(
                $userId,
                $walletAddress,
                $chainId,
                $chainSlug
            );
        } catch (\Throwable $e) {
            if (class_exists('BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-onchain] handleWalletDisconnect rolled back', [
                    'user_id' => $userId,
                    'chain'   => $chainSlug,
                    'error'   => $e->getMessage(),
                ]);
            }
            throw $e;
        }

        // Recalculate the on-chain bonus with the claims AND signals removed.
        // Must include BOTH signal scores AND remaining claim bonuses
        // (from other wallets the user still has connected).
        // Idempotent: if anything below fails, the next refresh recomputes.
        self::recomputeForMember($userId);

        if ($deleted && class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::info('[bcc-onchain] claims revoked on wallet disconnect', [
                'user_id' => $userId, 'wallet' => $walletAddress, 'claims_deleted' => $deleted,
            ]);
        }
    }

    /** Recompute the bonus on this member's pages; nothing to do without one. */
    public static function recomputeForMember(int $userId): void
    {
        $pageId = \BCC\Core\ServiceLocator::resolvePageOwnerResolver()->getPageForOwner($userId);
        if ($pageId) {
            self::recomputeAndApply($pageId, $userId);
        }
    }

    /**
     * Acquire a MySQL named lock to serialize bonus recomputation per page.
     *
     * Returns true if the lock was acquired, false on timeout. The caller
     * MUST call releaseBonusLock() when done (use try/finally).
     */
    private static function acquireBonusLock(int $pageId, int $timeoutSeconds = 5): bool
    {
        return AdvisoryLock::acquire('bcc_onchain_bonus_' . $pageId, $timeoutSeconds);
    }

    private static function releaseBonusLock(int $pageId): void
    {
        AdvisoryLock::release('bcc_onchain_bonus_' . $pageId);
    }

    /**
     * Recompute and apply the full on-chain bonus for a page, then for the
     * owner's other pages: the bonus is the person's, so what changes it on
     * one page changes it on all of them.
     *
     * @return self::WRITTEN|self::QUEUED|self::FAILED the worst of these pages
     */
    public static function recomputeAndApply(int $pageId, int $userId): string
    {
        return self::worst([
            self::recomputePage($pageId, $userId),
            self::recomputeOtherPages($userId, $pageId),
        ]);
    }

    /**
     * Every page of $userId that has a score row, except $donePageId, which
     * was just written. Only existing rows: a page without one gets its bonus
     * from the next refresh after the row is made.
     *
     * Each page is recomputed under its own lock, one after the other. A list
     * that could not be read is not "no other pages": $donePageId is queued,
     * and its retry comes back here.
     *
     * @return self::WRITTEN|self::QUEUED|self::FAILED
     */
    public static function recomputeOtherPages(int $userId, int $donePageId): string
    {
        if ($userId <= 0) {
            return self::WRITTEN;
        }

        try {
            $pages = \BCC\Trust\Core\Plugin::instance()->scoreRepository()
                ->getOwnedPageIdsOrThrow($userId, self::OWNER_PAGES_MAX + 1);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            return self::queue($donePageId, 0.0);
        }

        $selfPageId = \BCC\Trust\Core\Services\MemberSelfPageService::selfPageId($userId);
        $entities   = array_values(array_diff($pages, [$selfPageId]));
        if (count($entities) > self::OWNER_PAGES_MAX && class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-onchain] an owner has more pages than one recompute covers', [
                'user_id' => $userId,
                'limit'   => self::OWNER_PAGES_MAX,
            ]);
        }

        $outcomes = [];
        foreach (array_diff(array_slice($entities, 0, self::OWNER_PAGES_MAX), [$donePageId]) as $pageId) {
            $outcomes[] = self::recomputePage($pageId, $userId, listed: true);
        }
        if ($donePageId !== $selfPageId) {
            $outcomes[] = self::settleSelfPageBonus($userId);
        }

        return self::worst($outcomes);
    }

    /**
     * @param list<self::WRITTEN|self::QUEUED|self::FAILED> $outcomes
     * @return self::WRITTEN|self::QUEUED|self::FAILED
     */
    private static function worst(array $outcomes): string
    {
        foreach ([self::FAILED, self::QUEUED] as $worse) {
            if (in_array($worse, $outcomes, true)) {
                return $worse;
            }
        }

        return self::WRITTEN;
    }

    /**
     * One page's recompute.
     *
     * Serialized via MySQL named lock to prevent concurrent recomputations
     * from overwriting each other with stale snapshots.
     *
     * @param bool $listed one of the pages the walk over an owner's pages
     *                     found. It is left alone when it has this bonus
     *                     already (most do), and when it stopped being
     *                     theirs since the list was read: whoever releases a
     *                     page clears its bonus under this same lock.
     * @return self::WRITTEN|self::QUEUED|self::FAILED
     */
    private static function recomputePage(int $pageId, int $userId, bool $listed = false): string
    {
        $locked = self::acquireBonusLock($pageId);
        if (!$locked) {
            return self::queue($pageId, 0.0);
        }

        try {
            // F-101: a failed read must not be written as "no signals" or
            // "no claims"; retry later, as on lock contention.
            try {
                $scores = \BCC\Trust\Core\Plugin::instance()->scoreRepository();
                // The table, not the cached score. A failed read answers 0:
                // the page then waits for the next refresh.
                if ($listed && $scores->getPageOwnerId($pageId) !== $userId) {
                    return self::WRITTEN;
                }
                $totalBonus = self::computeBonus($pageId, $userId);
                $stored     = $listed ? $scores->getByPageIdOrFail($pageId) : null;
            } catch (\Throwable $e) {
                return self::queueUnreadable($pageId, $e);
            }

            if ($stored !== null && abs($stored->getOnchainBonus() - $totalBonus) < 0.005) {
                BonusRetryService::clear($pageId);

                return self::WRITTEN;
            }

            return self::applyBonus($pageId, $totalBonus);
        } finally {
            self::releaseBonusLock($pageId);
        }
    }

    /**
     * A page whose bonus could not be worked out, or whose stored score does
     * not add up (PageScore refuses to load it), is tried again later. It
     * never stops the owner's other pages.
     *
     * @return self::QUEUED|self::FAILED
     */
    private static function queueUnreadable(int $pageId, \Throwable $e): string
    {
        if (!$e instanceof \BCC\Trust\Onchain\Repositories\RepositoryReadFailure && class_exists('BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::error('[bcc-onchain] bonus recompute: page could not be read', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
        }

        return self::queue($pageId, 0.0);
    }

    /**
     * The on-chain bonus this page should have now. Reads only.
     *
     * $userId is the page's owner, and both parts are theirs, so all their
     * entity pages come out the same.
     *
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the
     *         signals or claims could not be read: that is never 0
     */
    public static function computeBonus(int $pageId, int $userId): float
    {
        if (!self::carriesOnchainBonus($pageId, $userId)) {
            // A self-page whose owner runs an entity page carries nothing
            // (no signal read).
            return 0.0;
        }

        $signalBonus = self::walletBonus(SignalRepository::get_for_user($userId));

        return (float) min($signalBonus + ClaimRepository::computePageClaimBonus($userId), BCC_ONCHAIN_MAX_TOTAL_BONUS);
    }

    /**
     * What a member's wallets bring: on each network the best wallet counts.
     *
     * @param array<int, array<string, mixed>> $signalRows the member's stored signal rows
     */
    public static function walletBonus(array $signalRows): float
    {
        $best = [];
        foreach ($signalRows as $row) {
            $chain        = strtolower((string) ($row['chain'] ?? ''));
            $best[$chain] = max($best[$chain] ?? 0.0, (float) ($row['score_contribution'] ?? 0));
        }

        return (float) array_sum($best);
    }

    /**
     * May $pageId carry its owner's on-chain bonus? The bonus is the
     * PERSON's (contract §J.12). Owner decision 2026-12-25: every entity page
     * they own carries it in full. Owner decision 2026-11-18 (option a),
     * still in force for the self-page: it carries the bonus only while its
     * owner has no entity page.
     *
     * Both bonus computations apply it — this recompute and
     * BonusRetryService::processAll — so a retry can never write the bonus
     * back onto a self-page it was cleared from.
     */
    public static function carriesOnchainBonus(int $pageId, int $ownerId): bool
    {
        if (!\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            return true;
        }
        if ($ownerId <= 0) {
            return true;
        }
        $bonusPage = \BCC\Trust\Core\Plugin::instance()->scoreRepository()->getPageIdForOwner($ownerId);

        return $bonusPage <= 0 || \BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($bonusPage);
    }

    /**
     * After a bonus write to one of $userId's pages: recompute their
     * self-page under its own lock, which carriesOnchainBonus() turns into
     * 0 while they own an entity page. Skipped when the self-page has no
     * row or no bonus to clear (no row is ever created here).
     *
     * @return self::WRITTEN|self::QUEUED|self::FAILED
     */
    public static function settleSelfPageBonus(int $userId): string
    {
        if ($userId <= 0) {
            return self::WRITTEN;
        }
        $selfPageId = \BCC\Trust\Core\Services\MemberSelfPageService::selfPageId($userId);
        try {
            $row = \BCC\Trust\Core\Plugin::instance()->scoreRepository()->getByPageId($selfPageId);
        } catch (\Throwable $e) {
            return self::queueUnreadable($selfPageId, $e);
        }
        if ($row === null || $row->getOnchainBonus() <= 0.0) {
            return self::WRITTEN;
        }

        return self::recomputePage($selfPageId, $userId);
    }

    /**
     * F-334 owner-0: a released page nobody owns carries no on-chain bonus.
     * An EXPLICIT 0, never a recompute through an owner lookup:
     * PageOwnerResolver::$ownerCache can still name the revoked owner for
     * the rest of this request, and a recompute would write their signals
     * back. A busy lock queues a retry, which recomputes
     * from the page's owner in a later request: 0, so it also lands on 0.
     *
     * A page with a verified claim is being handed over to that member, and
     * keeps the bonus their claim wrote. Read under the lock: a claim made
     * after it writes its bonus after this. When it can't be read, the retry
     * decides.
     */
    public static function clearForUnownedPage(int $pageId): void
    {
        if ($pageId <= 0) {
            return;
        }
        if (!self::acquireBonusLock($pageId)) {
            BonusRetryService::queue($pageId, 0.0);
            return;
        }
        try {
            if (!ClaimRepository::anyPrimaryClaimBoundToPage($pageId)) {
                self::applyBonus($pageId, 0.0);
            }
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            BonusRetryService::queue($pageId, 0.0); // the read has logged it
        } finally {
            self::releaseBonusLock($pageId);
        }
    }

    /**
     * Apply a trust bonus when an on-chain claim is verified.
     *
     * Recomputes the TOTAL bonus (signals + all verified claims) for the page,
     * then applies via applyBonus(). This avoids overwriting — applyBonus does
     * SET not ADD, so we always pass the full combined value.
     *
     * Serialized per-page via MySQL GET_LOCK to prevent concurrent claim
     * verifications from reading stale snapshots and overwriting each other.
     *
     * Hooked to: bcc_onchain_claim_verified
     */
    public static function applyClaimBonus(int $userId, string $entityType, int $entityId, string $role): void
    {
        $claimBonus = self::CLAIM_BONUS_MAP[$role] ?? 0.0;
        if ($claimBonus <= 0.0) {
            return;
        }

        $entityTable = ($entityType === 'validator')
            ? ValidatorRepository::table()
            : CollectionRepository::table();

        // Resolve page_id: entity → wallet_link → post_id.
        $pageId = \BCC\Trust\Onchain\Repositories\WalletRepository::getPostIdForEntity($entityTable, $entityId);

        // Bulk-indexed entities have wallet_link_id = NULL. A system-minted
        // placeholder page binds to its validator through the
        // `_bcc_onchain_validator_id` post_meta instead — the same second leg
        // ValidatorRepository::findAllByPageId() resolves, read the other way.
        //
        // ⚠ This leg is load-bearing, not belt-and-braces: it is the ONLY one
        // that resolves during a first claim on a placeholder page. The
        // getPageForOwner() fallback below cannot, because
        // `bcc_onchain_claim_verified` fires inside ClaimService::claim()
        // while `post_author` is only transferred later, on
        // `bcc_page_claimed` — so the page is not yet owned, and the scores
        // row it would otherwise be found by is the row we are creating.
        if (!$pageId && $entityType === 'validator') {
            $pageId = ValidatorRepository::findPlaceholderPageId($entityId);
        }

        if (!$pageId) {
            $pageId = \BCC\Core\ServiceLocator::resolvePageOwnerResolver()->getPageForOwner($userId);
        }

        if (!$pageId) {
            return;
        }

        self::recomputeAndApply($pageId, $userId);
    }
}
