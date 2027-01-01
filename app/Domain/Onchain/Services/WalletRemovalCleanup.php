<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\QuestProgressRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\DelegationRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finishes the clean-up after a member removed a wallet.
 *
 * The removal's own request cleans up too (WalletController and the
 * bcc_wallet_disconnected listeners). It can stop half-way: a failed query,
 * a busy lock, a request that ends. This job is stored BEFORE the wallet
 * goes and repeats until it has read back that nothing is left:
 *   - what hangs on the link id: NFT holdings, chosen NFTs, delegations, and
 *     the collections and validators that point at it;
 *   - the wallet's points;
 *   - the connect_wallet quest and the on-chain bonus, which follow from them.
 * It also books the check of the member's wallet communities on that chain
 * ({@see WalletRemovalCommunityCheck}).
 *
 * Running it twice changes nothing the first run didn't. It never touches
 * another member's data or a wallet that was added again.
 *
 * Not here: claims and their pages, Helius (it has retries of its own) and
 * collection votes.
 */
final class WalletRemovalCleanup
{
    public const HOOK = 'bcc_wallet_removal_cleanup';

    /** Everything is gone, and that was read back. */
    public const GONE = 'gone';
    /** Something is still there. */
    public const MORE = 'more';
    /** Something could not be read or written. */
    public const FAILED = 'failed';
    /** The wallet itself is still linked; nothing was touched. */
    public const STILL_LINKED = 'still_linked';

    /** Seconds until the next attempt: one entry per repeat. */
    private const WAIT = [60, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS];

    /**
     * A link that is still there after this many repeats was not removed: the
     * job is stored first, so a removal that failed afterwards leaves one.
     */
    private const LINKED_REPEATS = 3;

    private const QUEUE_GROUP = 'bcc-onchain';

    /**
     * Store the job, before the wallet is removed. False means it is not
     * stored: the caller must not remove the wallet then.
     *
     * WordPress refuses an event that is already waiting with the same
     * arguments. That one does the same work, so it counts as stored.
     *
     * @param list<int> $pointsRowIds the wallet's rows in onchain_signals
     */
    public static function store(int $userId, int $walletLinkId, array $pointsRowIds, int $chainId): bool
    {
        $args = [$userId, $walletLinkId, $pointsRowIds, 0, $chainId];

        return AsyncDispatcher::enqueueAsync(self::HOOK, $args, self::QUEUE_GROUP)
            || wp_next_scheduled(self::HOOK, $args) !== false;
    }

    /**
     * The job. WordPress forgets an event before it runs it, so the next
     * attempt is stored first and taken back once everything is gone.
     *
     * @param list<int> $pointsRowIds
     * @param int       $chainId      the wallet's chain; 0 in a job stored before it was handed over
     */
    public static function run(int $userId, int $walletLinkId, array $pointsRowIds, int $attempt, int $chainId = 0): void
    {
        $next = [$userId, $walletLinkId, $pointsRowIds, $attempt + 1, $chainId];
        $wait = self::WAIT[$attempt] ?? null;
        if ($wait !== null) {
            AsyncDispatcher::scheduleSingle(time() + $wait, self::HOOK, $next, self::QUEUE_GROUP);
        }
        // scheduleSingle() doesn't say whether it worked.
        $repeats = $wait !== null && wp_next_scheduled(self::HOOK, $next) !== false;

        $outcome = self::clean($userId, $walletLinkId, $pointsRowIds, $chainId);
        $context = ['user_id' => $userId, 'wallet_link_id' => $walletLinkId, 'attempt' => $attempt, 'outcome' => $outcome];

        if ($outcome === self::GONE || ($outcome === self::STILL_LINKED && $attempt >= self::LINKED_REPEATS)) {
            wp_clear_scheduled_hook(self::HOOK, $next);
            Logger::info('[bcc-onchain] wallet removal clean-up ended', $context);
            return;
        }

        if (!$repeats) {
            // Only the daily look can find it now ({@see WalletLeftoverCheck}).
            Logger::error('[bcc-onchain] wallet removal clean-up ends here, something is left', $context + ['was_the_last' => $wait === null]);
        }
    }

    /**
     * One round. Every step runs, also after one that failed.
     *
     * @param list<int> $pointsRowIds
     * @return self::GONE|self::MORE|self::FAILED|self::STILL_LINKED
     */
    private static function clean(int $userId, int $walletLinkId, array $pointsRowIds, int $chainId): string
    {
        $outcome = self::GONE;
        foreach ([
            'link'   => static fn (): string => WalletRepository::linkExistsOrThrow($walletLinkId) ? self::STILL_LINKED : self::GONE,
            'data'   => static fn (): string => self::removeLinkData($userId, $walletLinkId),
            'points' => static fn (): string => self::removePoints($userId, $pointsRowIds),
            'groups' => static fn (): string => WalletRemovalCommunityCheck::bookFor($userId, $chainId) ? self::GONE : self::MORE,
            'member' => static fn (): string => self::settleMember($userId),
        ] as $step => $work) {
            try {
                $result = $work();
            } catch (\Throwable $e) {
                Logger::error('[bcc-onchain] wallet removal clean-up: a step failed', [
                    'user_id'        => $userId,
                    'wallet_link_id' => $walletLinkId,
                    'step'           => $step,
                    'error'          => $e->getMessage(),
                ]);
                $result = self::FAILED;
            }

            // Not gone, or can't tell: nothing else may be touched.
            if ($step === 'link' && $result !== self::GONE) {
                return $result;
            }
            if ($result === self::FAILED || $outcome === self::GONE) {
                $outcome = $result;
            }
        }

        return $outcome;
    }

    /**
     * What is stored under a link id that no longer exists. Used by the daily
     * look, which can't tell whose link it was.
     *
     * @throws \Throwable when the link could not be read; nothing is touched
     */
    public static function removeDeadLinkData(int $walletLinkId): void
    {
        if (!WalletRepository::linkExistsOrThrow($walletLinkId)) {
            self::removeLinkData(0, $walletLinkId);
        }
    }

    /** @return self::GONE|self::MORE */
    private static function removeLinkData(int $userId, int $walletLinkId): string
    {
        NftHoldingsRepository::deleteForWalletLink($walletLinkId);
        NftSelectionRepository::deleteForWalletLink($walletLinkId, $userId);
        DelegationRepository::deleteForWalletLink($walletLinkId);
        CollectionRepository::forgetWalletLink($walletLinkId);
        ValidatorRepository::forgetWalletLink($walletLinkId);

        // None of the five says whether it worked, so look.
        return WalletRepository::linkDataLeftOrThrow($walletLinkId) ? self::MORE : self::GONE;
    }

    /**
     * @param list<int> $pointsRowIds
     * @return self::GONE|self::MORE
     */
    private static function removePoints(int $userId, array $pointsRowIds): string
    {
        $outcome = self::GONE;
        foreach ($pointsRowIds as $id) {
            SignalRepository::deleteUnlinkedRow($id, $userId);
            if (SignalRepository::unlinkedRowLeftOrThrow($id, $userId)) {
                $outcome = self::MORE;
            }
        }

        return $outcome;
    }

    /**
     * The quest and the bonus. For a deleted account neither is computed
     * again, because that can write rows back; a page it owned still is.
     *
     * @return self::GONE|self::MORE|self::FAILED
     */
    private static function settleMember(int $userId): string
    {
        $exists  = ClaimRepository::accountExistsStrict($userId);
        $outcome = !$exists || self::settleQuest($userId) ? self::GONE : self::MORE;

        $pageId = Plugin::instance()->scoreRepository()->getPageIdForOwnerOrThrow($userId);
        if ($pageId > 0 && ($exists || !MemberSelfPageService::isSelfPage($pageId))
            && BonusService::recomputeAndApply($pageId, $userId) === BonusService::FAILED
        ) {
            return self::FAILED;
        }

        return $outcome;
    }

    /**
     * A member without a verified wallet doesn't keep the connect_wallet
     * quest. Also called by the bcc_wallet_disconnected listener.
     *
     * @return bool true when the quest is right now, false when it is still there
     * @throws \Throwable when the wallets or the quest could not be read:
     *                    that is never "no wallet"
     */
    public static function settleQuest(int $userId): bool
    {
        if (WalletRepository::getForUserOrThrow($userId, null, true) !== []) {
            return true;
        }

        do_action('bcc_trust_quest_signal_revoke', $userId, 'connect_wallet');

        return !(new QuestProgressRepository())->hasCompletionOrThrow($userId, 'connect_wallet');
    }
}
