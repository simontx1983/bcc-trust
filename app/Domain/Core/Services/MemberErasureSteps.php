<?php
/**
 * What a deleted account leaves in our tables, step by step. The ONE list:
 * a delete that belongs to an account's deletion goes here, not on a hook of
 * its own. Two still have one, in UserLifecycleService: the details of
 * watches, which are found only until WordPress's event is over, and feedback.
 *
 * It is for deleted accounts only. Every step may run again after it is done
 * or was stopped halfway, and answers whether it is finished: a database
 * error is an answer, never "nothing left".
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoMemberEraser;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\MemberErasureRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\CollectionSignalRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ClaimService;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberErasureSteps
{
    /** Not tried yet. */
    public const OPEN = 'open';
    public const DONE = 'done';
    /** A part is done and the time was up. */
    public const MORE   = 'more';
    public const FAILED = 'failed';

    /**
     * These run while the account still exists: the pages they give back or
     * recalculate may ask about it. The operator profile comes after the
     * claims: without one, nobody can save it again. Its logo is only removed
     * while it is the member's own, and staff can hand a deleted member's
     * content to somebody else.
     *
     * The wallet links are not among them: if the deletion stops here, the
     * member can still sign in and try again.
     */
    public const WHILE_IT_EXISTS = ['votes', 'claims', 'operator'];

    /**
     * Not a step but a mark on the row: this account was complete when its
     * deletion began. FAILED: WordPress stopped halfway, and staff have to
     * delete it once more (MemberErasure::waitForStaff()).
     */
    public const ACCOUNT = 'account';

    /**
     * These run once the account is gone. The wallets first: until they are
     * free, nobody can sign up with them. The reviews about the member before
     * the edges: a new edge to them is only written from an active review.
     */
    private const ONCE_IT_IS_GONE = [
        'wallets',
        'member_info',
        'self_page',
        'fingerprints',
        'fraud_analysis',
        'disputes',
        'reviews_about_them',
        'edges',
        'quest_log',
        'patterns',
        'suspensions',
        'page_flags',
        'score_events',
        'digest_sends',
        'verifications',
        'push',
        'attestations',
        'reports',
        'own_score_rows',
        'reliability',
        'rank',
        'page_watches',
        'watch_batches',
        'reactions',
        'photo_texts',
        'collection_votes',
        'staff_checks',
        'on_profile',
    ];

    private const BATCH = 1000;

    /** @return list<string> every step, in the order they run */
    public static function all(): array
    {
        return array_merge(self::WHILE_IT_EXISTS, self::ONCE_IT_IS_GONE);
    }

    /**
     * Run one step.
     *
     * @param string $startedBy 'member', 'staff' or 'system'
     * @param float  $deadline  microtime(true) after which no new batch starts
     */
    public static function run(string $step, int $userId, string $startedBy, float $deadline): string
    {
        if ($userId <= 0) {
            return self::FAILED;
        }

        try {
            $answer = self::perform($step, $userId, $startedBy, $deadline);
        } catch (\Throwable $e) {
            $answer = self::FAILED;
            $error  = $e->getMessage();
        }

        if ($answer === self::FAILED) {
            Logger::error('[bcc-trust] a step of a member\'s erasure failed; it will be tried again', [
                'user_id' => $userId,
                'step'    => $step,
                'error'   => $error ?? 'the database refused it',
            ]);
        }

        return $answer;
    }

    /**
     * The view counts of a member's posts. Not a step that can be repeated:
     * they are found through the posts, which go with the account. Batched,
     * so that a prolific member can't cause one long lock.
     */
    public static function removePostViews(int $userId): void
    {
        for ($batch = 0; $batch < 50; $batch++) {
            $purged = PostReachRepository::deleteForAuthor($userId);
            if ($purged === null) {
                Logger::error('[bcc-trust] post-reach purge failed on user delete', [
                    'user_id' => $userId,
                    'batches' => $batch,
                ]);

                return;
            }
            if ($purged === 0) {
                return;
            }
        }
    }

    /**
     * Every place the steps empty, for the read-only check.
     *
     * Not on it, because no number column says whose they are: the divergence
     * row of the member's profile, and the details of watches. Nor are
     * reviews: they end at once, and their rows go with the daily clean-up.
     *
     * @return list<array{0: string, 1: string, 2: int}> table, column and the number to look for
     */
    public static function places(int $userId): array
    {
        $places = array_merge([
            [TableRegistry::userInfo(), 'user_id'],
            [TableRegistry::pushSubscriptions(), 'user_id'],
            [TableRegistry::trustAttestations(), 'attestor_user_id'],
            [UserReportRepository::user_reports_table(), 'reporter_id'],
            [UserReportRepository::user_reports_table(), 'reported_id'],
            [TableRegistry::operatorProfiles(), 'user_id'],
            [TableRegistry::operatorProfileOverrides(), 'user_id'],
            [TableRegistry::pageFollows(), 'user_id'],
        ], self::walletPlaces());

        return array_merge(
            array_merge(...array_values(self::tables($userId))),
            [[DisputeRepository::disputes_table(), 'page_id', MemberSelfPageService::selfPageId($userId)]],
            array_map(static fn (array $place): array => [$place[0], $place[1], $userId], $places)
        );
    }

    private static function perform(string $step, int $userId, string $startedBy, float $deadline): string
    {
        if ($step === 'own_score_rows' && !(new MemberErasureRepository())->deleteDivergenceRow($userId) && !self::isMissing(TableRegistry::targetDivergenceState())) {
            return self::FAILED;
        }
        if ($step === 'page_watches' && self::isMissing(TableRegistry::pageFollows())) {
            return self::DONE;
        }
        if ($step === 'watch_batches') {
            $details = self::batchedWatchDetails($userId, $deadline);
            if ($details !== self::DONE) {
                return $details;
            }
        }
        $tables = self::tables($userId);
        if (isset($tables[$step])) {
            return self::emptyTables($tables[$step], $deadline);
        }

        return match ($step) {
            'votes'        => self::votes($userId),
            'claims'       => self::answer(self::endClaims($userId, $startedBy, (new MemberErasureRepository())->accountExists($userId))),
            'wallets'      => self::answer(self::removeWallets($userId, $startedBy)),
            'operator'     => self::answer(Plugin::instance()->userLifecycleService()->deleteOperatorProfileOf($userId)),
            'member_info'  => self::answer(Plugin::instance()->userInfoRepository()->deleteByUserId($userId) !== false),
            'self_page'    => self::selfPage($userId),
            'push'         => self::answer((new PushSubscriptionRepository())->deleteAllForUser($userId) !== null),
            'attestations' => self::answer(Plugin::instance()->userLifecycleService()->purgeAttestationsFor($userId)),
            'disputes'     => self::answer(self::closeDisputes($userId)),
            'reviews_about_them' => self::answer(self::endReviewsAbout($userId)),
            'reports'      => self::answer(DisputeRepository::deleteForUser($userId)),
            'page_watches' => Plugin::instance()->userLifecycleService()->removePageWatchesOf($userId, $deadline),
            'on_profile'   => self::postsOnProfile($userId, $deadline),
            // A name an older version wrote: nothing to do for it any more.
            default        => self::DONE,
        };
    }

    /**
     * Steps that are rows with the member's number, or the number of their
     * own score page, in a column.
     *
     * @return array<string, list<array{0: string, 1: string, 2: int}>> step => table, column and number
     */
    private static function tables(int $userId): array
    {
        $selfPage = MemberSelfPageService::selfPageId($userId);
        $columns  = [
            'fingerprints'   => [[TableRegistry::fingerprints(), 'user_id']],
            'fraud_analysis' => [[TableRegistry::fraudAnalysis(), 'user_id']],
            'edges'          => [
                [TableRegistry::edges(), 'source_user_id'],
                [TableRegistry::edges(), 'target_user_id'],
            ],
            'quest_log'      => [[TableRegistry::questLog(), 'user_id']],
            'patterns'       => [[TableRegistry::patterns(), 'user_id']],
            'suspensions'    => [[TableRegistry::suspensions(), 'user_id']],
            'page_flags'     => [[TableRegistry::pageFlags(), 'user_id']],
            'score_events'   => [[TableRegistry::scoreEvents(), 'actor_user_id']],
            'digest_sends'   => [[TableRegistry::digestSends(), 'user_id']],
            // Identity verifications (github / x / wallet).
            'verifications'  => [[TableRegistry::userVerifications(), 'user_id']],
            // What was recorded about their own score.
            'own_score_rows' => [
                [TableRegistry::scoreVelocity(), 'page_id', $selfPage],
                [TableRegistry::scoreEvents(), 'page_id', $selfPage],
                [TableRegistry::pageFlags(), 'page_id', $selfPage],
                [TableRegistry::dirtyQueue(), 'page_id', $selfPage],
            ],
            'reliability'    => [[TableRegistry::attestorReliabilityCache(), 'user_id']],
            // The state goes first: the daily run takes its members from it.
            'rank'           => [
                [TableRegistry::rankState(), 'user_id'],
                [TableRegistry::rankPending(), 'user_id'],
                [TableRegistry::rankEvents(), 'subject_user_id'],
                [TableRegistry::tierDays(), 'user_id'],
                [TableRegistry::loginDays(), 'user_id'],
            ],
            'watch_batches'  => [[TableRegistry::watchBatches(), 'user_id']],
            // Without the event of an un-mark: the author keeps their rank.
            'reactions'      => [
                [TableRegistry::stokes(), 'user_id'],
                [TableRegistry::helpfulMarks(), 'user_id'],
            ],
            'photo_texts'      => [[TableRegistry::photoAlts(), 'owner_id']],
            'collection_votes' => [[CollectionSignalRepository::table(), 'user_id']],
            'staff_checks'     => [
                [TableRegistry::validatorStepUps(), 'user_id'],
                [TableRegistry::validatorStepUps(), 'target_user_id'],
            ],
        ];

        return array_map(static fn (array $places): array => array_map(
            static fn (array $place): array => [$place[0], $place[1], $place[2] ?? $userId],
            $places
        ), $columns);
    }

    /**
     * The details of their watches whose batch names them. UserLifecycleService
     * removes the details of every watch, but gets one try. What it left
     * without such a batch says nothing about them once the watch is gone.
     */
    private static function batchedWatchDetails(int $userId, float $deadline): string
    {
        $repository = new WatchMetaRepository();
        do {
            $deleted = $repository->deleteByBatchPrefix(WatchBatchAggregator::batchPrefix($userId), self::BATCH);
            if ($deleted === null) {
                return self::answer(self::isMissing(TableRegistry::watchMeta()));
            }
            if ($deleted === self::BATCH && microtime(true) >= $deadline) {
                return self::MORE;
            }
        } while ($deleted === self::BATCH);

        return self::DONE;
    }

    /** @param list<array{0: string, 1: string, 2: int}> $places */
    private static function emptyTables(array $places, float $deadline): string
    {
        $repository = new MemberErasureRepository();
        $failed     = false;

        foreach ($places as [$table, $column, $number]) {
            do {
                $deleted = $repository->deleteBatch($table, $column, $number, self::BATCH);
                if ($deleted === null) {
                    $failed = $failed || !self::isMissing($table);
                } elseif ($deleted === self::BATCH && microtime(true) >= $deadline) {
                    return self::MORE;
                }
            } while ($deleted === self::BATCH);
        }

        return self::answer(!$failed);
    }

    /** A table this site doesn't have holds nothing. False when that could not be read. */
    private static function isMissing(string $table): bool
    {
        return TableRegistry::existsOrUnknown($table) === false;
    }

    /**
     * Their active votes go through the single removal path, so the pages
     * they voted on are recalculated and the vote ids are audited (F-81).
     * Dispute-removed votes keep their status.
     */
    private static function votes(int $userId): string
    {
        Plugin::instance()->voteRemovalService()->removeVotesCastBy([$userId], 'user_deleted_votes', get_current_user_id());

        return self::DONE;
    }

    /** Architecture A: a member's trust lives on their self-page score row. */
    private static function selfPage(int $userId): string
    {
        Plugin::instance()->scoreRepository()->deleteSelfPage(MemberSelfPageService::selfPageId($userId));

        return self::DONE;
    }

    /**
     * Their claims. Each verified one is revoked first, audited, and its page
     * released (F-521). Touches no wallet link.
     *
     * While the account exists, the row of a page that could not be released
     * stays, without its wallet, so that PageOwnershipAligner frees the page
     * also when the deletion stops here. removeWallets() deletes it.
     *
     * @return bool false when claims are left that had to go
     */
    private static function endClaims(int $userId, string $startedBy, bool $accountExists = false): bool
    {
        // Whoever started the deletion ends the claims, also when the job
        // finishes it later.
        $actorId = match ($startedBy) {
            'member' => $userId,
            'staff'  => get_current_user_id() ?: null,
            default  => null,
        };

        return ClaimService::purgeForDeletedUser($userId, $startedBy, $actorId, $accountExists);
    }

    /**
     * Everything that hangs on their wallet links, and the links: a shared
     * clean-up of a wallet link can take the place of this method. Only for an
     * account that is gone.
     *
     * NFT holdings have no user_id of their own: they are found through the
     * wallet links, so they go BEFORE the links.
     *
     * @return bool false when rows are left, or the account still exists
     */
    private static function removeWallets(int $userId, string $startedBy): bool
    {
        $repository = new MemberErasureRepository();
        if ($repository->accountExists($userId)) {
            return false;
        }

        NftHoldingsRepository::deleteForUser($userId);
        NftSelectionRepository::deleteForUser($userId);
        // A claim made since the claims step ends here, while its page can
        // still be found through the wallet link.
        self::endClaims($userId, $startedBy);
        WalletRepository::deleteForUser($userId);
        // Not a duplicate. A claim that is being written locks its wallet
        // link, so the delete of the links waits for it: a claim written
        // after the line above is there by now, and only this one ends it.
        self::endClaims($userId, $startedBy);
        SignalRepository::deleteForUser($userId);

        // These deletes don't say whether they ran, so look.
        foreach (self::walletPlaces() as [$table, $column]) {
            if ($repository->countRows($table, $column, $userId) > 0) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{0: string, 1: string}> table and column */
    private static function walletPlaces(): array
    {
        return [
            [NftSelectionRepository::table(), 'user_id'],
            [ClaimRepository::table(), 'user_id'],
            [WalletRepository::table(), 'user_id'],
            [SignalRepository::table(), 'user_id'],
        ];
    }

    /**
     * What others wrote about them ends as the reviews of a deleted page do
     * (UserLifecycleService::onPageDelete()), with the disputes on it, and
     * here also what such a dispute removed. The writers keep the credit they
     * earned with it.
     */
    private static function endReviewsAbout(int $userId): bool
    {
        $selfPage = MemberSelfPageService::selfPageId($userId);

        return PageReadModelRepository::softDeleteVotesForPage($selfPage, true)
            && DisputeRepository::deleteForPage($selfPage);
    }

    /** Open disputes and reports by or against them are dismissed. */
    private static function closeDisputes(int $userId): bool
    {
        $result = DisputeRepository::cleanupForDeletedUser($userId);
        if (!$result['committed']) {
            return false;
        }

        foreach ($result['affected_dispute_ids'] as $disputeId) {
            DisputeRepository::invalidateDispute((int) $disputeId);
        }
        wp_cache_delete('report_status_counts', 'bcc_disputes');

        return true;
    }

    /**
     * What others wrote on their profile. bcc-core finds it by the profile's
     * owner, so it doesn't matter that PeepSo removed the member's own posts
     * before. It refuses while the account may still exist.
     */
    private static function postsOnProfile(int $userId, float $deadline): string
    {
        do {
            $answer = PeepSoMemberEraser::run(PeepSoMemberEraser::STEP_ON_PROFILE, $userId);
        } while ($answer === PeepSoMemberEraser::MORE && microtime(true) < $deadline);

        return match ($answer) {
            PeepSoMemberEraser::DONE => self::DONE,
            PeepSoMemberEraser::MORE => self::MORE,
            default                  => self::FAILED,
        };
    }

    private static function answer(bool $done): string
    {
        return $done ? self::DONE : self::FAILED;
    }
}
