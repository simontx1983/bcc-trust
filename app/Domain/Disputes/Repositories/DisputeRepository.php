<?php

namespace BCC\Trust\Disputes\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\DTO\RowAssert;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Disputes\DTO\DisputeResolutionCandidateDTO;
use BCC\Trust\Disputes\DTO\OrphanedDisputeDTO;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

class DisputeRepository
{
    use GuardsReadFailures;

    /** Cache group for all dispute-related keys. */
    private const CACHE_GROUP = DisputeRepositorySupport::CACHE_GROUP;

    /** How long a dispute counts against BCC_DISPUTES_MAX_PER_PAGE. */
    public const LIMIT_DAYS = 30;

    /** After deleting a disputed review, its writer waits this long before a new one on that page. */
    public const REVIEW_WAIT_DAYS = 30;

    /**
     * Those disputes. UTC_TIMESTAMP(), because created_at is written in UTC.
     * Not a dismissed one: the review or a member was gone before anybody
     * decided, which must not cost the owner one of theirs.
     */
    private const RECENT_ON_PAGE_SQL = "page_id = %d AND status <> 'dismissed' AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::LIMIT_DAYS . ' DAY)';

    /** The disputes that count against BCC_DISPUTES_REPORTER_MAX_ACTIVE. */
    private const OPEN_BY_MEMBER_SQL = 'reporter_id = %d AND status IN (' . DisputeStatus::OPEN_SQL . ')';

    /** TTL for data that changes frequently (counts, active queues). */
    private const TTL_HOT = DisputeRepositorySupport::TTL_HOT;

    /** TTL for data that changes less often (individual dispute lookups). */
    private const TTL_WARM = DisputeRepositorySupport::TTL_WARM;

    /**
     * Done-option of the `dispute_emailed_marker_v1` migration (kept equal to
     * the registry entry in includes/database/migration-runner.php; a unit
     * test pins the two together).
     */
    public const EMAILED_MARKER_DONE_OPTION = 'bcc_trust_dispute_emailed_marker_backfilled';

    /** Most claims one stuck-claim reset releases per tick. */
    public const STUCK_CLAIM_RESET_LIMIT = 500;

    /** One member's disputes on one page: more than this is refused, not cut off. */
    public const VOTER_PAGE_LIMIT = 500;

    public static function disputes_table(): string
    {
        return DB::table('disputes');
    }

    // The §1.0 raw-transaction guards (beginTx / commitTx / rollbackTx)
    // live in DisputeRepositorySupport — shared with UserReportRepository
    // so every raw `START TRANSACTION` site in the dispute domain routes
    // through one audited implementation.

    // ── Delete-cascade (page deletion) ────────────────────────────────────

    /**
     * Hard-delete every dispute attached to a deleted page.
     *
     * The §D5 participation-row child cascade retired with the panel
     * (Rank Phase 6, D-7) — `bcc_dispute_participations` is dropped.
     * Ballot rows on a dispute's poll live in the Rank domain
     * (bcc_trust_ballots) and are the poll engine's audit record; they
     * reference the poll, not the dispute row, and are retained.
     *
     * Called from UserLifecycleService::onPageDelete (before_delete_post) so
     * a permanently-deleted page leaves no dispute residue, and from
     * MemberErasureSteps with a deleted member's own score page. Disputes are
     * page-scoped via the disputes.page_id column.
     *
     * @return bool false when nothing was removed
     */
    public static function deleteForPage(int $pageId): bool
    {
        if ($pageId <= 0) {
            return true;
        }

        global $wpdb;
        $disputeTable = self::disputes_table();

        if (!DisputeRepositorySupport::beginTx()) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] START TRANSACTION failed in deleteForPage', [
                'page_id'  => $pageId,
                'db_error' => (string) $wpdb->last_error,
            ]);
            return false;
        }

        try {
            DisputeDecisionRepository::deleteForPage($pageId);
            if ($wpdb->delete($disputeTable, ['page_id' => $pageId], ['%d']) === false) {
                throw new \RuntimeException((string) $wpdb->last_error);
            }

            if (!DisputeRepositorySupport::commitTx('deleteForPage')) {
                \BCC\Core\Log\Logger::error('[bcc-disputes] COMMIT failed in deleteForPage', [
                    'page_id'  => $pageId,
                    'db_error' => (string) $wpdb->last_error,
                ]);
                return false;
            }
        } catch (\Throwable $e) {
            DisputeRepositorySupport::rollbackTx('deleteForPage:exception');
            \BCC\Core\Log\Logger::error('[bcc-disputes] deleteForPage cascade failed', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }

        // Invalidate the status-counts cache so post-delete reads reflect
        // the empty state.
        wp_cache_delete('dispute_status_counts', self::CACHE_GROUP);

        return true;
    }

    /**
     * Hard-delete every dispute-domain row a deleted user appears in:
     *   - bcc_user_reports.reporter_id / reported_id (both directions)
     *
     * The §D5 participation leg retired with the panel (Rank Phase 6,
     * D-7). Dispute ROWS themselves are NOT deleted here — a dispute is
     * page-scoped, not user-scoped, and its reporter_id/voter_id are
     * historical references that survive the user. Ballot rows on the
     * dispute's poll live in the Rank domain (bcc_trust_ballots) and
     * are evaluated by the poll engine at close time.
     * Single transaction so the user's dispute footprint is removed atomically.
     *
     * Called from MemberErasureSteps.
     *
     * @return bool false when nothing was removed
     */
    public static function deleteForUser(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }

        global $wpdb;
        $reportsTable = UserReportRepository::user_reports_table();

        if (!DisputeRepositorySupport::beginTx()) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] START TRANSACTION failed in deleteForUser', [
                'user_id'  => $userId,
                'db_error' => (string) $wpdb->last_error,
            ]);
            return false;
        }

        try {
            // bcc_user_reports keys the user in BOTH directions — clean each.
            if ($wpdb->delete($reportsTable, ['reporter_id' => $userId], ['%d']) === false
                || $wpdb->delete($reportsTable, ['reported_id' => $userId], ['%d']) === false
            ) {
                throw new \RuntimeException((string) $wpdb->last_error);
            }

            if (!DisputeRepositorySupport::commitTx('deleteForUser')) {
                \BCC\Core\Log\Logger::error('[bcc-disputes] COMMIT failed in deleteForUser', [
                    'user_id'  => $userId,
                    'db_error' => (string) $wpdb->last_error,
                ]);
                return false;
            }
        } catch (\Throwable $e) {
            DisputeRepositorySupport::rollbackTx('deleteForUser:exception');
            \BCC\Core\Log\Logger::error('[bcc-disputes] deleteForUser cascade failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }

        wp_cache_delete('dispute_status_counts', self::CACHE_GROUP);
        wp_cache_delete('report_status_counts', self::CACHE_GROUP);

        return true;
    }

    // Verdict math retired (Rank Phase 6 Wave 3): quorum/majority for
    // dispute votes is evaluated by the generic poll engine (PollService).

    // Generation-counter cache helpers (getGeneration / bumpGeneration)
    // live in DisputeRepositorySupport — shared with UserReportRepository
    // so reporter keys and the invalidation bumps here stay in lockstep.

    // ── Advisory locks ────────────────────────────────────────────────────────

    /**
     * Acquire a MySQL advisory lock for auto-resolve cron.
     *
     * GET_LOCK returns 1 if acquired, 0 if already held by another connection.
     * Timeout of 0 means non-blocking (return immediately if unavailable).
     */
    public static function acquireAutoResolveLock(): bool
    {
        // Route through AdvisoryLock so NULL returns (driver/permission
        // errors) are distinguished from 0 (held elsewhere) — the prior
        // raw (int)-cast collapsed both to false, silently disabling the
        // auto-resolve cron whenever MySQL errored on GET_LOCK.
        if (class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            return \BCC\Core\DB\AdvisoryLock::acquire('bcc_disputes_auto_resolve', 0);
        }
        global $wpdb;
        return (int) $wpdb->get_var("SELECT GET_LOCK('bcc_disputes_auto_resolve', 0)") === 1;
    }

    /**
     * Release the auto-resolve advisory lock.
     */
    public static function releaseAutoResolveLock(): void
    {
        global $wpdb;
        $result = $wpdb->query("SELECT RELEASE_LOCK('bcc_disputes_auto_resolve')");
        if ($result === false && class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] Failed to release auto-resolve lock', [
                'db_error' => $wpdb->last_error,
            ]);
        }
    }

    // Emergency-resolve lock retired with the panel-queue endpoint (Rank
    // Phase 6 Wave 3) — the poll engine's hourly sweep + the daily
    // backstop replace the REST-triggered emergency path.

    /**
     * Acquire the reconciliation advisory lock (separate from auto-resolve
     * so the two cron events do not block each other).
     */
    public static function acquireReconcileLock(): bool
    {
        if (class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            return \BCC\Core\DB\AdvisoryLock::acquire('bcc_disputes_reconcile', 0);
        }
        global $wpdb;
        return (int) $wpdb->get_var("SELECT GET_LOCK('bcc_disputes_reconcile', 0)") === 1;
    }

    /**
     * Release the reconciliation advisory lock.
     */
    public static function releaseReconcileLock(): void
    {
        global $wpdb;
        $result = $wpdb->query("SELECT RELEASE_LOCK('bcc_disputes_reconcile')");
        if ($result === false && class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] Failed to release reconcile lock', [
                'db_error' => $wpdb->last_error,
            ]);
        }
    }

    // ── Health-check queries ────────────────────────────────────────────────

    /**
     * Count disputes that resolved >1 hour ago but still have pending/failed
     * adjudication.  Used by DisputeScheduler::checkAdjudicationHealth() to
     * detect prolonged trust-engine unavailability.
     */
    public static function countStaleAdjudications(): int
    {
        global $wpdb;
        $table = self::disputes_table();

        return (int) $wpdb->get_var(
            "SELECT COUNT(*)
             FROM {$table}
             WHERE status IN ('accepted', 'rejected')
               AND adjudication_status IN ('pending', 'failed')
               AND resolved_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)"
        );
    }

    // ── Query methods ────────────────────────────────────────────────────────

    /**
     * Check whether an open dispute (being voted on, or waiting for staff)
     * already exists for a vote.
     */
    public static function hasActiveDisputeForVote(int $voteId): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE vote_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ") LIMIT 1",
            $voteId
        ));

        return (bool) $existing;
    }

    /**
     * Check whether any open dispute exists against this
     * entity page. Page-scoped predicate for §J.8 `negative_signals.under_review`
     * + the V1 `DivergenceStateClassifier::STATE_DISPUTED` branch.
     *
     * Open means DisputeStatus::OPEN_SQL (being voted on, or waiting for
     * staff) — accepted/rejected/dismissed/timeout_no_quorum are all
     * terminal and do NOT count. Mirrors `hasActiveDisputeForVote` shape but keys on
     * `page_id` instead of `vote_id` (votes are vote-scoped; the
     * negative-signal surface is page-scoped — a single page can carry
     * disputes across multiple votes).
     */
    public static function hasActiveDisputeForPage(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }

        global $wpdb;
        $table = self::disputes_table();

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE page_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ") LIMIT 1",
            $pageId
        ));

        return (bool) $existing;
    }

    /**
     * Distinct `page_id`s with any dispute activity (created OR
     * status-changed) since the given UTC timestamp. Feeds
     * `PolarizationTransitionNotifier::sweep()` candidate set so the
     * daily worker re-classifies entities whose dispute state may
     * have flipped.
     *
     * Bounded by LIMIT (5000 cap; daily dispute volume is realistically
     * single digits to low double digits). Distinct page_ids only — a
     * single page can have multiple dispute rows over time; the
     * classifier handles that via `hasActiveDisputeForPage`.
     *
     * @param string $sinceMysqlUtc UTC datetime "YYYY-MM-DD HH:MM:SS".
     * @return list<int>
     */
    public static function listPagesWithRecentDisputeActivity(string $sinceMysqlUtc): array
    {
        if ($sinceMysqlUtc === '') {
            return [];
        }

        global $wpdb;
        $table = self::disputes_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT page_id FROM {$table}
              WHERE created_at >= %s OR resolved_at >= %s
              LIMIT 5000",
            $sinceMysqlUtc,
            $sinceMysqlUtc
        ));
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_object($row) || !isset($row->page_id)) {
                continue;
            }
            $pageId = (int) $row->page_id;
            if ($pageId > 0) {
                $out[] = $pageId;
            }
        }
        return $out;
    }

    /**
     * Count open disputes against this entity page. Feeds
     * `negative_signals.unresolved_claims_count` on the §J.6 view-model.
     * Returns 0 for missing/invalid page IDs. Bounded scan via the
     * existing (page_id, status) index.
     */
    public static function countActiveDisputesForPage(int $pageId): int
    {
        if ($pageId <= 0) {
            return 0;
        }

        global $wpdb;
        $table = self::disputes_table();

        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE page_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ") LIMIT 5000",
            $pageId
        ));

        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Grouped variant of countActiveDisputesForPage — one bounded
     * GROUP BY query for a whole cards-list page. Same
     * DisputeStatus::OPEN_SQL predicate as both per-page methods (verified:
     * hasActiveDisputeForPage and countActiveDisputesForPage use the
     * identical active-state definition, so `has_active ≡ count > 0`
     * and consumers derive both signals from this single map).
     *
     * Pages with zero active disputes are absent from the map —
     * consumers default with `?? 0`.
     *
     * Bounded: caller-paginated IN-list (cards per_page ≤ 50), one
     * row per page via GROUP BY on the (page_id, status) index.
     *
     * @param list<int> $pageIds
     * @return array<int, int> page_id => open dispute count.
     */
    public static function countActiveDisputesForPages(array $pageIds): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $table = self::disputes_table();
        $ph    = implode(',', array_fill(0, count($ids), '%d'));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT page_id, COUNT(*) AS c FROM {$table}
              WHERE page_id IN ({$ph}) AND status IN (" . DisputeStatus::OPEN_SQL . ")
              GROUP BY page_id
              LIMIT 100",
            ...array_keys($ids)
        ));
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_object($row) || !isset($row->page_id, $row->c)) {
                continue;
            }
            $pageId = (int) $row->page_id;
            if ($pageId > 0) {
                $out[$pageId] = (int) $row->c;
            }
        }
        return $out;
    }

    /**
     * Terminal (resolved) disputes for a set of pages, grouped by page_id —
     * the dispute-outcome input for the §J.3.2.1 Operator Reliability
     * classifier (Slice 2). Batched (one bounded IN-list query for a whole
     * attestor's target set) so the classifier never N+1s the disputes table.
     *
     * "Terminal" = resolved_at IS NOT NULL. The status carried back is the raw
     * column value (one of accepted / rejected / dismissed / timeout_no_quorum
     * — never an open one, whose resolved_at is NULL). The classifier maps
     * direction itself (the load-bearing `rejected` ⇒ the target's negative
     * mark was UPHELD ⇒ a NEGATIVE outcome for whoever backed them; accepted ⇒
     * the target was VINDICATED; dismissed / timeout_no_quorum ⇒ nobody
     * decided, so the dispute is ignored). A dispute whose downvote was
     * already gone when the decision was carried out counts for or against
     * nobody either, so it is left out here ({@see countsForSomeoneSql()}).
     *
     * Bounded: caller-paginated IN-list + a defensive LIMIT (a page's lifetime
     * dispute count is realistically single digits — BCC_DISPUTES_MAX_PER_PAGE
     * per 30-day window).
     *
     * A failed read looks like "no disputes" unless $throwOnReadFailure is
     * set; the nightly reliability sweep sets it, because it saves the result.
     *
     * @param list<int> $pageIds
     * @return array<int, list<object{status: string, resolved_at: string}>>
     *     Keyed by page_id; pages with no terminal disputes are absent.
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure only with $throwOnReadFailure
     */
    public static function listResolvedForPages(array $pageIds, bool $throwOnReadFailure = false): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $table = self::disputes_table();
        $ph    = implode(',', array_fill(0, count($ids), '%d'));

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT d.page_id, d.status, d.resolved_at FROM {$table} d
              WHERE d.page_id IN ({$ph}) AND d.resolved_at IS NOT NULL
                AND " . self::countsForSomeoneSql() . "
              LIMIT 5000",
            ...array_keys($ids)
        ), __FUNCTION__, $throwOnReadFailure);

        $out = [];
        foreach ($rows as $row) {
            if (!is_object($row) || !isset($row->page_id, $row->status, $row->resolved_at)) {
                continue;
            }
            $pageId = (int) $row->page_id;
            if ($pageId <= 0) {
                continue;
            }
            $out[$pageId][] = (object) [
                'status'      => (string) $row->status,
                'resolved_at' => (string) $row->resolved_at,
            ];
        }
        return $out;
    }

    /**
     * Atomically create a dispute row. The page limit, the reporter limit,
     * the duplicate check, the vote-row lock and the INSERT all run in ONE
     * TransactionManager::run() transaction, so every FOR UPDATE lock taken
     * here, the vote row's included, is held by that transaction until it
     * commits (F-598). The community-vote poll is opened by the caller
     * AFTER commit (DisputeVoteService::openPollForDispute) — poll rows
     * belong to the Rank domain and must not join this transaction.
     *
     * Result codes (`db_error`, with `id` null):
     *   - `dispute_limit_reached`, `reporter_limit_reached`,
     *     `already_disputed`, `vote_no_longer_active`: refused, nothing
     *     written;
     *   - the INSERT's own error: refused, nothing written;
     *   - `tx_failed`: the transaction could not start or commit, or one of
     *     its reads did not run (TransactionManager retries a deadlock
     *     first). Nothing was written; the caller may retry.
     *   - `create_failed`: anything else went wrong inside it (a logic error,
     *     a TypeError). Rolled back, so nothing was written; logged, and not
     *     a transient failure.
     *
     * Nothing escapes as an exception: TransactionManager has already rolled
     * back by the time it rethrows.
     *
     * ⚠ No caller may already be inside TransactionManager::run(): a
     * nested call would run as a SAVEPOINT of the caller's transaction and
     * commit with it, not here.
     *
     * @param array<string, mixed> $disputeData  Dispute column values.
     * @return array{id: ?int, db_error: ?string}
     */
    public static function createDispute(array $disputeData): array
    {
        try {
            /** @var array{id: ?int, db_error: ?string} $result */
            $result = TransactionManager::run(
                static fn (): array => self::createDisputeInTransaction($disputeData)
            );
        } catch (\RuntimeException $e) {
            // TransactionManager's start/commit failures and a read that did
            // not run (RepositoryReadFailure) are all RuntimeExceptions.
            \BCC\Core\Log\Logger::error('[bcc-disputes] createDispute transaction failed', [
                'exception' => get_class($e),
                'db_error'  => $e->getMessage(),
            ]);
            return ['id' => null, 'db_error' => 'tx_failed'];
        } catch (\Throwable $e) {
            // Anything else (a LogicException, a TypeError, TransactionManager's
            // own retries-exhausted Exception) was rolled back too. Not
            // transient: the controller answers it as a 500.
            \BCC\Core\Log\Logger::error('[bcc-disputes] createDispute failed unexpectedly', [
                'exception' => get_class($e),
                'error'     => $e->getMessage(),
            ]);
            return ['id' => null, 'db_error' => 'create_failed'];
        }

        if ($result['id'] === null) {
            return $result;
        }

        // Invalidate: reporter's dispute list, status counts.
        DisputeRepositorySupport::bumpGeneration("reporter_gen:{$disputeData['reporter_id']}");
        wp_cache_delete('dispute_status_counts', self::CACHE_GROUP);

        // Invalidate the "is this vote disputed?" cache so the newly-disputed
        // vote is immediately recognized (prevents stale "not disputed" reads).
        if (!empty($disputeData['vote_id'])) {
            wp_cache_delete("disputed_vote:{$disputeData['vote_id']}", self::CACHE_GROUP);
        }

        return $result;
    }

    /**
     * The body of createDispute(), run ONLY as its TransactionManager::run()
     * callback. Never call it directly.
     *
     * A refusal RETURNS its result instead of throwing. Every refusal comes
     * before the INSERT, or is the INSERT failing, so the transaction holds
     * only FOR UPDATE locks and committing it ends it exactly as a rollback
     * would.
     *
     * A failed READ throws (fail-closed). An InnoDB deadlock rolls the whole
     * transaction back, so carrying on as if the read found nothing would
     * run the rest of this body outside any transaction.
     * TransactionManager rolls back, retries a deadlock, and otherwise
     * rethrows to createDispute().
     *
     * @param array<string, mixed> $disputeData
     * @return array{id: ?int, db_error: ?string}
     * @throws RepositoryReadFailure when a read did not run
     */
    private static function createDisputeInTransaction(array $disputeData): array
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException(
                'DisputeRepository::createDisputeInTransaction() runs only inside TransactionManager::run().'
            );
        }

        global $wpdb;
        $disputeTable = self::disputes_table();

        // Both counts FOR UPDATE, so two requests at the same moment can't
        // both read one below the limit. The second limit is across pages.
        $limit = self::limitReached(
            self::lockedCount((string) $wpdb->prepare(
                "SELECT COUNT(*) AS n FROM {$disputeTable} WHERE " . self::RECENT_ON_PAGE_SQL . ' FOR UPDATE',
                (int) $disputeData['page_id']
            )),
            self::lockedCount((string) $wpdb->prepare(
                "SELECT COUNT(*) AS n FROM {$disputeTable} WHERE " . self::OPEN_BY_MEMBER_SQL . ' FOR UPDATE',
                (int) $disputeData['reporter_id']
            ))
        );
        if ($limit !== null) {
            return ['id' => null, 'db_error' => $limit];
        }

        // Atomic duplicate check: verify no active dispute exists for this
        // vote_id while holding a row-level lock. FOR UPDATE ensures that a
        // concurrent transaction inserting for the same vote_id will block
        // until this transaction commits or rolls back, preventing duplicate
        // disputes from being created via race condition.
        $voteId = (int) $disputeData['vote_id'];
        $existingForVote = self::runReadRow((string) $wpdb->prepare(
            "SELECT id FROM {$disputeTable}
             WHERE vote_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")
             LIMIT 1
             FOR UPDATE",
            $voteId
        ), __FUNCTION__, true);
        if ($existingForVote !== null) {
            return ['id' => null, 'db_error' => 'already_disputed'];
        }

        // Verify the vote is still an active downvote via the TrustReadService contract.
        // Cross-plugin coupling MUST go through the interface — a direct query
        // against Trust\Database\TableRegistry::votes() would break silently
        // when the trust-engine schema changes. lockActiveVoteForDispute also
        // holds a FOR UPDATE lock on the vote row for the remainder of THIS
        // transaction (it requires TransactionManager::run(), which is why
        // this body runs inside one), preventing the trust engine from
        // soft-deleting the vote underneath us. NullTrustReadService returns
        // false here, so disputes cannot be created while the trust engine
        // is inactive (fail-closed).
        $trustRead = \BCC\Core\ServiceLocator::resolveTrustReadService();
        if (!$trustRead->lockActiveVoteForDispute($voteId)) {
            return ['id' => null, 'db_error' => 'vote_no_longer_active'];
        }

        // created_at written explicitly in UTC. The column DEFAULT is
        // CURRENT_TIMESTAMP (MySQL session tz, time_zone=SYSTEM), but every
        // reader compares it against UTC cutoffs — the 30-day rate window
        // above, the backstop sweep cutoff, recent-activity, and
        // reporter-rate reads. Writing UTC here puts the column on the
        // one clock they all use. Mirrors UserReportRepository's
        // created_at handling.
        $inserted = $wpdb->insert($disputeTable, [
            'vote_id'      => $disputeData['vote_id'],
            'page_id'      => $disputeData['page_id'],
            'reporter_id'  => $disputeData['reporter_id'],
            'voter_id'     => $disputeData['voter_id'],
            'reason'       => $disputeData['reason'],
            'evidence_url' => $disputeData['evidence_url'],
            'status'       => $disputeData['status'],
            'created_at'   => gmdate('Y-m-d H:i:s'),
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s']);

        // ⚠ Checked BEFORE insert_id is read. A failure BEFORE the query
        // runs (insert() refusing a value, or one of wpdb's silent bails)
        // leaves insert_id holding the last SUCCESSFUL insert's id on this
        // connection, so reading it first could report an earlier row as this
        // dispute. (A driver error resets it to 0.) The INSERT's own result is
        // the truth either way.
        if ($inserted === false) {
            // Capture last_error FIRST — the next $wpdb call (COMMIT
            // included) clears it, which previously meant production logs
            // contained empty db_error strings.
            $insertError = (string) $wpdb->last_error;
            if (self::isLockConflict($insertError)) {
                // A deadlock or lock-wait timeout. Throw, so TransactionManager
                // rolls back and retries the whole body; its isDeadlock()
                // recognises this message.
                throw new \RuntimeException('[bcc-disputes] dispute INSERT hit a lock conflict: ' . $insertError);
            }
            if (stripos($insertError, 'Duplicate entry') !== false) {
                return ['id' => null, 'db_error' => 'already_disputed'];
            }
            return ['id' => null, 'db_error' => $insertError !== '' ? $insertError : 'insert_failed'];
        }

        $disputeId = (int) $wpdb->insert_id;
        if ($disputeId <= 0) {
            return ['id' => null, 'db_error' => 'insert_failed'];
        }

        return ['id' => $disputeId, 'db_error' => null];
    }

    /**
     * MySQL / MariaDB 1213 (deadlock) or 1205 (lock-wait timeout), by the
     * driver message. The same phrases TransactionManager::isDeadlock()
     * retries on; keep them in step.
     */
    private static function isLockConflict(string $error): bool
    {
        return stripos($error, 'Deadlock found when trying to get lock') !== false
            || stripos($error, 'Lock wait timeout exceeded') !== false;
    }

    /**
     * Run a locking `SELECT COUNT(*) AS n …` and return n, fail-closed: a
     * read that did not run throws, never counts as 0 (which would pass
     * the limit check it feeds).
     *
     * @throws RepositoryReadFailure
     */
    private static function lockedCount(string $sql): int
    {
        $row = self::runReadRow($sql, 'createDispute', true);
        if ($row === null || !isset($row->n)) {
            throw new RepositoryReadFailure(static::class, 'createDispute', 'COUNT(*) returned no row');
        }

        return (int) $row->n;
    }

    /**
     * What the disputes about this member's review of this page mean for a new
     * or changed one:
     *   - `accepted`: staff found a downvote unfair, also when it was already
     *     gone by the time that was carried out;
     *   - `members_only`: one was accepted before staff confirmed results, and
     *     staff never found one unfair. That stops nothing;
     *   - `open`: a dispute still runs;
     *   - `next_review_at` (UTC): the member deleted a disputed review and
     *     waits until then; null when they don't.
     *
     * Read from the disputes, not from the vote row: a review the member
     * took back carries no mark, and its row is deleted after a while.
     *
     * $lock = true is the check that decides, inside the transaction that
     * writes the vote and BEFORE it locks the vote row. That is the order a
     * staff decision and the member's own deletion take their locks in, so
     * they run one after the other: either this read sees what they wrote, or
     * they find the new vote. A decision finds it because a new vote uses the
     * old vote's row again, and VoteRepository::cleanupOldDeleted() keeps that
     * row while the dispute is open.
     *
     * The status is compared here and not in the query: under READ COMMITTED
     * a locking read keeps only the rows that match, and a dispute that still
     * waits for staff has to stay locked too. More rows than one read returns
     * counts as "could not be read", never as "no".
     *
     * @return array{accepted: bool, members_only: bool, open: bool, next_review_at: string|null}
     * @throws RepositoryReadFailure
     */
    public static function aboutReviewOf(int $voterId, int $pageId, bool $lock): array
    {
        if ($lock && !\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('DisputeRepository::aboutReviewOf() locks only inside TransactionManager::run().');
        }

        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();
        $until     = 'd.review_deleted_at + INTERVAL ' . self::REVIEW_WAIT_DAYS . ' DAY';

        // LOCK IN SHARE MODE, not FOR SHARE: MariaDB has only the first. A
        // JOIN and not a subquery: the lock, and so the newest state, covers
        // the staff decision too.
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT d.status, x.id AS decision_id, IF({$until} > UTC_TIMESTAMP(), {$until}, NULL) AS next_review_at
               FROM {$table} d
               LEFT JOIN {$decisions} x ON x.dispute_id = d.id
              WHERE d.page_id = %d AND d.voter_id = %d
              LIMIT %d" . ($lock ? ' LOCK IN SHARE MODE' : ''),
            $pageId,
            $voterId,
            self::VOTER_PAGE_LIMIT
        ), __FUNCTION__, true);
        if (count($rows) >= self::VOTER_PAGE_LIMIT) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'more disputes than one read returns');
        }

        $statuses = array_map(static fn (object $row): string => (string) ($row->status ?? ''), $rows);
        $waits    = array_filter(array_map(static fn (object $row): string => (string) ($row->next_review_at ?? ''), $rows));
        $accepted = array_filter($rows, static fn (object $row): bool => ($row->status ?? '') === DisputeStatus::ACCEPTED);
        $byStaff  = array_filter($accepted, static fn (object $row): bool => (int) ($row->decision_id ?? 0) > 0);

        return [
            'accepted'       => $byStaff !== [],
            'members_only'   => $accepted !== [] && $byStaff === [],
            'open'           => array_filter($statuses, DisputeStatus::isOpen(...)) !== [],
            'next_review_at' => $waits === [] ? null : max($waits),
        ];
    }

    /**
     * On which of these pages is the member's own review disputed? One read
     * for a whole feed page.
     *
     * @param list<int> $pageIds
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function pagesWithOpenDisputeAbout(int $voterId, array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        global $wpdb;
        $table = self::disputes_table();
        $in    = implode(',', array_fill(0, count($pageIds), '%d'));

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT DISTINCT page_id FROM {$table}
              WHERE voter_id = %d AND page_id IN ({$in}) AND status IN (" . DisputeStatus::OPEN_SQL . ')
              LIMIT %d',
            ...[$voterId, ...$pageIds, count($pageIds)]
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) ($row->page_id ?? 0), $rows);
    }

    /**
     * Did this dispute end because the review was deleted?
     *
     * @throws RepositoryReadFailure
     */
    public static function endedByDeletion(int $disputeId): bool
    {
        global $wpdb;

        return self::runReadRow((string) $wpdb->prepare(
            'SELECT id FROM ' . self::disputes_table() . ' WHERE id = %d AND status = %s AND review_deleted_at IS NOT NULL LIMIT 1',
            $disputeId,
            DisputeStatus::DISMISSED
        ), __FUNCTION__, true) !== null;
    }

    /**
     * The open disputes about this member's review of this page, locked until
     * the caller's transaction ends. The same rows as aboutReviewOf() reads.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function lockOpenAboutReviewOf(int $voterId, int $pageId): array
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('DisputeRepository::lockOpenAboutReviewOf() runs only inside TransactionManager::run().');
        }

        global $wpdb;
        $table = self::disputes_table();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT id, status FROM {$table}
              WHERE page_id = %d AND voter_id = %d
              LIMIT %d FOR UPDATE",
            $pageId,
            $voterId,
            self::VOTER_PAGE_LIMIT
        ), __FUNCTION__, true);
        if (count($rows) >= self::VOTER_PAGE_LIMIT) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'more disputes than one read returns');
        }

        $open = [];
        foreach ($rows as $row) {
            if (DisputeStatus::isOpen((string) ($row->status ?? ''))) {
                $open[] = (int) ($row->id ?? 0);
            }
        }

        return $open;
    }

    /**
     * The writer deleted the disputed review. The dispute keeps when, for the
     * wait before a new review, and ends without a decision. If staff have
     * already decided, that stands and is still carried out.
     *
     * @throws \RuntimeException when it was not written; the caller's transaction rolls back
     */
    public static function endForDeletedReview(int $disputeId): void
    {
        global $wpdb;
        $table     = self::disputes_table();
        $undecided = 'NOT EXISTS (SELECT 1 FROM ' . DisputeDecisionRepository::decisions_table() . " x WHERE x.dispute_id = {$table}.id)";

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET review_deleted_at = UTC_TIMESTAMP(),
                    resolved_at = IF({$undecided}, UTC_TIMESTAMP(), resolved_at),
                    status = IF({$undecided}, 'dismissed', status)
              WHERE id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ')',
            $disputeId
        ));
        if ($changed !== 1) {
            // The message carries the driver's words: TransactionManager
            // retries a deadlock by them.
            throw new \RuntimeException("[bcc-disputes] dispute {$disputeId} did not end with its review: " . (string) $wpdb->last_error);
        }
    }

    /** The limit that stops a new dispute, as POST /disputes names it: the member's own first. */
    private static function limitReached(int $recentOnPage, int $openByMember): ?string
    {
        return match (true) {
            $openByMember >= BCC_DISPUTES_REPORTER_MAX_ACTIVE => 'reporter_limit_reached',
            $recentOnPage >= BCC_DISPUTES_MAX_PER_PAGE        => 'dispute_limit_reached',
            default                                           => null,
        };
    }

    /**
     * What would stop the page's owner from opening a dispute now, before
     * they write anything; null when nothing does. createDispute() decides
     * again, by the same limits. One read, for one card.
     *
     * `next_action_at` (UTC): for the limit per page, from when the next
     * dispute is possible.
     *
     * @return array{reason_code: string, next_action_at: string|null}|null
     * @throws RepositoryReadFailure
     */
    public static function openingRefusal(int $pageId, int $ownerId): ?array
    {
        global $wpdb;

        $disputes = self::disputes_table();
        $downvote = 'SELECT 1 FROM ' . TableRegistry::votes() . ' v WHERE v.page_id = %d AND '
            . \BCC\Trust\Core\Plugin::instance()->voteRepository()->countingDownvote('v');

        /** @var object{downvotes: numeric-string, undisputed: numeric-string, recent: numeric-string, open_by_member: numeric-string, next_action_at: string|null}|null $row */
        $row = self::runReadRow((string) $wpdb->prepare(
            "SELECT EXISTS({$downvote}) AS downvotes,
                    EXISTS({$downvote} AND NOT EXISTS (
                        SELECT 1 FROM {$disputes} d WHERE d.vote_id = v.id AND " . self::disputedSql() . "
                    )) AS undisputed,
                    (SELECT COUNT(*) FROM {$disputes} WHERE " . self::RECENT_ON_PAGE_SQL . ") AS recent,
                    (SELECT COUNT(*) FROM {$disputes} WHERE " . self::OPEN_BY_MEMBER_SQL . ") AS open_by_member,
                    (SELECT created_at + INTERVAL " . self::LIMIT_DAYS . " DAY + INTERVAL 1 SECOND FROM {$disputes}
                      WHERE " . self::RECENT_ON_PAGE_SQL . '
                      ORDER BY created_at DESC LIMIT 1 OFFSET %d) AS next_action_at',
            $pageId,
            $pageId,
            $pageId,
            $ownerId,
            $pageId,
            BCC_DISPUTES_MAX_PER_PAGE - 1
        ), __FUNCTION__, true);
        if ($row === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the one row did not come back');
        }

        $code = match (true) {
            (int) $row->downvotes === 0  => 'no_contestable_downvote',
            (int) $row->undisputed === 0 => 'already_disputed',
            default                      => self::limitReached((int) $row->recent, (int) $row->open_by_member),
        };

        return $code === null ? null : [
            'reason_code'    => $code,
            'next_action_at' => $code === 'dispute_limit_reached' ? $row->next_action_at : null,
        ];
    }

    /**
     * SQL condition on a dispute `d`: its downvote can't be disputed again.
     * Only a staff decision closes that for good, as in aboutReviewOf(): who
     * may give a new downvote must also have one that can be disputed.
     */
    private static function disputedSql(): string
    {
        return '(d.status IN (' . DisputeStatus::OPEN_SQL . ") OR (d.status = 'accepted' AND EXISTS (SELECT 1 FROM "
            . DisputeDecisionRepository::decisions_table()
            . " x WHERE x.dispute_id = d.id AND (x.downvote_result IS NULL OR x.downvote_result <> '" . DisputeDecisionDTO::DOWNVOTE_GONE . "'))))";
    }

    /**
     * SQL condition on a vote: no dispute in which staff found it unfair.
     *
     * @param string $votes the votes table's name in the query around it
     */
    public static function notFoundUnfairSql(string $votes): string
    {
        return "NOT ({$votes}.vote_type = -1 AND EXISTS (SELECT 1 FROM " . self::disputes_table() . ' d INNER JOIN '
            . DisputeDecisionRepository::decisions_table()
            . " x ON x.dispute_id = d.id WHERE d.vote_id = {$votes}.id AND d.status = 'accepted'))";
    }

    /**
     * SQL condition on a dispute `d`: there was still a downvote to remove or
     * keep when the staff decision was carried out. Also true for a dispute
     * that ended before staff confirmed results, which has no decision row.
     */
    private static function countsForSomeoneSql(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM ' . DisputeDecisionRepository::decisions_table()
            . " x WHERE x.dispute_id = d.id AND x.downvote_result = '" . DisputeDecisionDTO::DOWNVOTE_GONE . "')";
    }

    /**
     * Return vote IDs (from a given set) that have an open dispute, or one
     * that staff accepted.
     *
     * An accepted dispute whose downvote was already gone doesn't count: the
     * row is used again when the member gives the downvote again, and nothing
     * was decided about that one. Nor does one that staff never decided.
     *
     * @param int[] $voteIds
     * @return array<int, true>  vote_id => true for disputed votes.
     */
    public static function getDisputedVoteIds(array $voteIds): array
    {
        if (empty($voteIds)) {
            return [];
        }

        // Cache per individual vote ID rather than per-set to avoid
        // unbounded unique cache keys from different combinations.
        $result = [];
        $uncached = [];
        foreach ($voteIds as $vid) {
            $cached = wp_cache_get("disputed_vote:{$vid}", self::CACHE_GROUP);
            // Accept both int and string forms — some object-cache backends
            // round-trip integers as strings. Anything outside {0,1,"0","1"}
            // (including false for miss) is treated as a miss and re-fetched,
            // so UX cannot lie about dispute state from a type-corrupt entry.
            if ($cached === 1 || $cached === '1') {
                $result[$vid] = true;
            } elseif ($cached === 0 || $cached === '0') {
                // Confirmed not-disputed — nothing to add.
            } else {
                $uncached[] = $vid;
            }
        }
        if (empty($uncached)) {
            return $result;
        }

        global $wpdb;
        $table = self::disputes_table();

        $placeholders = implode(',', array_fill(0, count($uncached), '%d'));
        $sql = $wpdb->prepare(
            "SELECT DISTINCT d.vote_id
             FROM {$table} d
             WHERE d.vote_id IN ({$placeholders})
               AND " . self::disputedSql(),
            ...$uncached
        );

        // F-100: get_col() returns [] on a failed query (never null), which
        // used to read as "none of these votes are disputed" and was then
        // cached as 0 for every vote in the batch for TTL_HOT. runRead()
        // (GuardsReadFailures — the shared runProbe-pattern helper) clears
        // last_error, calls query() itself and treats `=== false` OR a set
        // last_error as failure, so neither the silent wpdb early return nor
        // a stale last_result can pass as "no rows". It logs the failure.
        //
        // On failure: cache NOTHING and fail CLOSED — report every
        // unresolved vote as disputed. The only caller (the page-owner vote
        // list) uses this as the "already disputed" gate, so a transient DB
        // error hides the dispute action for one request instead of
        // pinning a wrong "not disputed" answer in the cache.
        try {
            $rows = self::runRead((string) $sql, __FUNCTION__, true);
        } catch (RepositoryReadFailure $e) {
            foreach ($uncached as $vid) {
                $result[$vid] = true;
            }
            return $result;
        }

        $disputed = [];
        foreach ($rows as $row) {
            $disputed[(int) ($row->vote_id ?? 0)] = true;
        }

        // Cache each vote ID individually (disputed=1, not disputed=0).
        foreach ($uncached as $vid) {
            $isDisputed = isset($disputed[$vid]);
            wp_cache_set("disputed_vote:{$vid}", $isDisputed ? 1 : 0, self::CACHE_GROUP, self::TTL_HOT);
            if ($isDisputed) {
                $result[$vid] = true;
            }
        }

        return $result;
    }

    /**
     * Count disputes filed by a user.
     *
     * @param list<int> $excludePageIds pages whose disputes this count leaves
     *        out (F-528: the secret pages the viewer may not see). Pass the
     *        same list to {@see getByReporterPaginated()}. It is part of the
     *        cache key, so each exclusion is cached on its own.
     */
    public static function countByReporter(int $userId, ?int $pageId = null, array $excludePageIds = []): int
    {
        $exclude    = self::excludedPageIds($excludePageIds);
        $pageSuffix = ($pageId !== null ? ":{$pageId}" : '') . self::excludeSuffix($exclude);
        $gen      = DisputeRepositorySupport::getGeneration("reporter_gen:{$userId}");
        $cacheKey = "reporter_count:{$userId}:{$gen}{$pageSuffix}";
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        if ($cached !== false) {
            return (int) $cached;
        }

        global $wpdb;
        $table = self::disputes_table();

        $where  = "reporter_id = %d";
        $params = [$userId];

        if ($pageId !== null) {
            $where   .= " AND page_id = %d";
            $params[] = $pageId;
        }
        if ($exclude !== []) {
            $where .= ' AND page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';
            $params = [...$params, ...$exclude];
        }

        // F-101: a failed read used to cache 0 ("signed no disputes") for
        // TTL_HOT. It now answers 0 for this call only.
        try {
            $rows = self::runRead((string) $wpdb->prepare(
                "SELECT COUNT(*) AS n FROM {$table} WHERE {$where}",
                ...$params
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return 0;
        }
        $count = (int) ($rows[0]->n ?? 0);

        wp_cache_set($cacheKey, $count, self::CACHE_GROUP, self::TTL_HOT);
        return $count;
    }

    /**
     * Batched lifetime dispute-filed count per reporter. One bounded
     * GROUP BY replaces N sequential countByReporter() calls for
     * list-shape consumers (member directory / feed cold-start
     * `disputes_signed`). Reporters with no filed disputes are absent
     * from the map; callers default to 0.
     *
     * Replaces the retired FlagsRepository::countByFlaggers. A member's
     * filed disputes key on `reporter_id` (= their user id — they own
     * the self-page being defended), so the map is user-id keyed
     * directly. Uncached (bounded IN aggregate; the batched consumers
     * are already prefetch-bounded).
     *
     * @param int[] $userIds Bounded by caller.
     * @param list<int> $excludePageIds pages whose disputes these counts
     *        leave out (F-571: on member cards, the SECRET pages the viewer
     *        may not see, so a card's chip agrees with the member's Disputes
     *        list); none by default
     * @return array<int, int> reporter_id => count
     */
    public static function countByReporters(array $userIds, array $excludePageIds = []): array
    {
        $clean = [];
        foreach ($userIds as $id) {
            $intVal = (int) $id;
            if ($intVal > 0) {
                $clean[$intVal] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $idList = array_keys($clean);

        global $wpdb;
        $table = self::disputes_table();
        $placeholders = implode(',', array_fill(0, count($idList), '%d'));
        $exclude      = self::excludedPageIds($excludePageIds);
        $notIn        = $exclude === []
            ? ''
            : ' AND page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';

        /** @var list<array{reporter_id: string, c: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT reporter_id, COUNT(*) AS c
                   FROM {$table}
                  WHERE reporter_id IN ({$placeholders}){$notIn}
                  GROUP BY reporter_id",
                ...[...$idList, ...$exclude]
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $out[(int) $row['reporter_id']] = (int) $row['c'];
        }
        return $out;
    }

    /**
     * Count disputes UPHELD against this page that resolved within a trailing
     * window. The §J.12 elite gate's clean-record condition.
     *
     * POLARITY — read before touching this query. "Upheld" is not a status
     * value; it is DisputeStatus::REJECTED. A dispute contests a negative mark
     * against a page, so a REJECTED dispute means the contest FAILED and the
     * negative mark STANDS — bad for the page. ACCEPTED means the page was
     * vindicated; DISMISSED and TIMEOUT_NO_QUORUM mean nobody decided, which
     * counts for or against nobody. Nor does a dispute whose downvote was
     * already gone ({@see countsForSomeoneSql()}). Filtering on
     * 'accepted' here, or inventing an 'upheld' literal, inverts the gate and
     * blocks exactly the wrong population. Canonical statement of this
     * direction: AttestationOutcomeClassifier::disputeOutcomeFor().
     *
     * SUBJECT — keyed on page_id, the DISPUTED page. Note that
     * DisputeAdjudicator::rejectVoteDispute applies its -5 penalty to the
     * REPORTER's self-page, which is a different subject entirely; do not
     * reuse that path's identifier here.
     *
     * Uncached: a moving `since` boundary makes caching counterproductive,
     * same rationale as countByReporterSince.
     *
     * FAIL-CLOSED (F-466): a failed read THROWS, never a count of 0. Its
     * only caller, EliteEligibilityService::recomputeFor(), PERSISTS the
     * elite flag and tier from this answer.
     *
     * @param string $sinceMysqlUtc UTC 'Y-m-d H:i:s' window start.
     * @throws RepositoryReadFailure
     */
    public static function countUpheldSince(int $pageId, string $sinceMysqlUtc): int
    {
        if ($pageId <= 0 || $sinceMysqlUtc === '') {
            return 0;
        }

        global $wpdb;
        $table = self::disputes_table();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT COUNT(*) AS upheld FROM {$table} d
              WHERE d.page_id = %d
                AND d.status = %s
                AND d.resolved_at IS NOT NULL
                AND d.resolved_at >= %s
                AND " . self::countsForSomeoneSql() . "
              LIMIT 5000",
            $pageId,
            DisputeStatus::REJECTED,
            $sinceMysqlUtc
        ), __FUNCTION__, true);

        $raw = $rows[0]->upheld ?? null;
        if (!is_numeric($raw)) {
            // COUNT(*) always answers one numeric row; anything else is not
            // a count this gate can trust.
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'COUNT(*) returned no number');
        }

        return (int) $raw;
    }

    /**
     * Count disputes filed by this reporter since a MySQL DATETIME
     * boundary. Powers the §O3 living-header today-line ("today: 1
     * dispute opened") and the watching summary. Replaces the retired
     * FlagsRepository::countByFlaggerSince. Uncached — a moving `since`
     * boundary makes caching counterproductive; aggregate COUNT is cheap.
     */
    public static function countByReporterSince(int $userId, string $sinceMysql): int
    {
        if ($userId <= 0 || $sinceMysql === '') {
            return 0;
        }

        global $wpdb;
        $table = self::disputes_table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE reporter_id = %d
                AND created_at >= %s",
            $userId,
            $sinceMysql
        ));
    }

    /**
     * How many disputes `$userId` filed that are still open (being voted on,
     * or waiting for staff): the open subset of exactly what `GET /disputes/mine`
     * lists. Drives the `disputes_open` badge (`GET /me/badges`).
     *
     * TRI-STATE: NULL when the read did not run (GuardsReadFailures::runRead,
     * fail-closed), never 0, so a failed read can't show "no open cases".
     * Uncached here; BadgesService caches the payload, keyed on this
     * reporter's generation (bumped on create and on every status change).
     * Bounded by idx_reporter.
     */
    public static function countOpenByReporter(int $userId): ?int
    {
        if ($userId <= 0) {
            return 0;
        }

        global $wpdb;
        $table = self::disputes_table();

        try {
            $rows = self::runRead((string) $wpdb->prepare(
                "SELECT COUNT(*) AS n FROM {$table}
                  WHERE reporter_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")",
                $userId
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null;
        }

        return (int) ($rows[0]->n ?? 0);
    }

    /**
     * Paginated disputes filed by a user, with post/user display names.
     *
     * @param list<int> $excludePageIds as {@see countByReporter()}
     * @return list<DisputeDetailDTO>
     */
    public static function getByReporterPaginated(int $userId, int $limit, int $offset, ?int $pageId = null, array $excludePageIds = []): array
    {
        $exclude    = self::excludedPageIds($excludePageIds);
        $pageSuffix = ($pageId !== null ? ":{$pageId}" : '') . self::excludeSuffix($exclude);
        $gen      = DisputeRepositorySupport::getGeneration("reporter_gen:{$userId}");
        $cacheKey = "reporter:{$userId}:{$gen}:{$limit}:{$offset}{$pageSuffix}";
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        $validated = DisputeRepositorySupport::validateCachedDtoList($cached, DisputeDetailDTO::class);
        if ($validated !== null) {
            return $validated;
        }

        global $wpdb;
        $table = self::disputes_table();

        $where  = "d.reporter_id = %d";
        $params = [$userId];

        if ($pageId !== null) {
            $where   .= " AND d.page_id = %d";
            $params[] = $pageId;
        }
        if ($exclude !== []) {
            $where .= ' AND d.page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';
            $params = [...$params, ...$exclude];
        }

        $params[] = $limit;
        $params[] = $offset;

        // F-101: get_results() returns [] (not null) on a SQL error, so the
        // is_array() guard never caught one and an empty "my disputes" page
        // was cached for TTL_HOT. A failed read now returns [] uncached.
        try {
            $objects = self::runRead((string) $wpdb->prepare(
            "SELECT d.id, d.vote_id, d.page_id, d.reason, d.evidence_url, d.status,
                    d.voter_id, d.reporter_id, d.created_at, d.resolved_at,
                    d.review_deleted_at IS NOT NULL AS review_deleted,
                    p.post_title AS page_title,
                    u.display_name AS voter_name,
                    r.display_name AS reporter_name
             FROM {$table} d
             LEFT JOIN {$wpdb->posts} p ON d.page_id = p.ID
             LEFT JOIN {$wpdb->users} u ON d.voter_id = u.ID
             LEFT JOIN {$wpdb->users} r ON d.reporter_id = r.ID
             WHERE {$where}
             ORDER BY d.created_at DESC
             LIMIT %d OFFSET %d",
            ...$params
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return [];
        }
        // (array) is exactly what ARRAY_A does.
        $rows = array_map(static fn (object $o): array => (array) $o, $objects);

        $dtos = [];
        foreach ($rows as $row) {
            // Fail-soft at the list edge: a single corrupt legacy row must not
            // take down the whole reporter view. Single-entity reads
            // (getDisputeById) remain fail-fast.
            try {
                $dtos[] = DisputeRepositorySupport::hydrateDisputeDetail($row);
            } catch (\LogicException $e) {
                \BCC\Core\Log\Logger::error('[bcc-disputes] invalid_dispute_row_skipped', [
                    'source'     => 'getByReporterPaginated',
                    'dispute_id' => $row['id'] ?? null,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        wp_cache_set($cacheKey, $dtos, self::CACHE_GROUP, self::TTL_HOT);
        return $dtos;
    }

    /**
     * The SECRET pages this user has filed a dispute on, each once (F-528).
     * bcc-core's shared rule decides what is secret
     * (PeepSoPagePrivacy::notSecretSql()), so this agrees with PageAccess.
     * A member self-page has no post and is never returned.
     *
     * The member's Disputes list passes these through
     * PageAccess::hiddenAmong() for a viewer other than the member, and
     * leaves the ones that viewer may not see out of its rows and total.
     *
     * ⚠ FAILS CLOSED, and is NOT cached: a read that did not run, or more
     * than PageAccess::HIDDEN_LIST_CAP secret pages, THROWS, and the list
     * answers 503. An empty answer would show every dispute.
     *
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    public static function findSecretPageIdsDisputedBy(int $reporterId): array
    {
        return self::secretPageIdsDisputedBy([$reporterId], __FUNCTION__);
    }

    /**
     * The SECRET pages ANY of these members has filed a dispute on, each once
     * (F-571): findSecretPageIdsDisputedBy() for a whole list of member
     * cards, in one read. The cards' disputes_signed counts pass these
     * through ONE PageAccess::hiddenAmong() for the viewer and leave the
     * hidden ones out (countByReporters()), as the member's own Disputes
     * list does (MemberSummaryPrefetcher::contentCountsFor()).
     *
     * ⚠ FAILS CLOSED, and is NOT cached: a read that did not run THROWS, and
     * so does a list whose members together disputed more than
     * PageAccess::HIDDEN_LIST_CAP secret pages (logged and counted). The cap
     * is the LIST's, so a list costs at most as many page checks as one
     * member's tab.
     *
     * @param list<int> $reporterIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    public static function findSecretPageIdsDisputedByAny(array $reporterIds): array
    {
        return self::secretPageIdsDisputedBy($reporterIds, __FUNCTION__);
    }

    /**
     * The one read behind both secret-page methods above.
     *
     * @param array<mixed> $reporterIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    private static function secretPageIdsDisputedBy(array $reporterIds, string $method): array
    {
        $ids = self::excludedPageIds($reporterIds); // positive ids, each once: user ids here
        if ($ids === []) {
            return [];
        }
        global $wpdb;
        $table     = self::disputes_table();
        $notSecret = \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('d.page_id');

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT DISTINCT d.page_id
               FROM {$table} d
              WHERE d.reporter_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
                AND NOT ({$notSecret})
              LIMIT %d",
            ...[...$ids, \BCC\Trust\Core\Support\PageAccess::HIDDEN_LIST_CAP + 1]
        ), $method, true);

        if (count($rows) > \BCC\Trust\Core\Support\PageAccess::HIDDEN_LIST_CAP) {
            \BCC\Trust\Core\Support\PageAccess::refuseOverCap(self::class, $method, ...$ids);
        }

        return self::excludedPageIds(array_map(
            static fn (object $row): int => (int) ($row->page_id ?? 0),
            $rows
        ));
    }

    /**
     * Positive ids, each once, ascending, so one exclusion always builds
     * one cache key.
     *
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function excludedPageIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $out[$i] = $i;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * The cache-key part for an exclusion: '' for none, so the keys of an
     * unfiltered read are unchanged.
     *
     * @param list<int> $exclude from excludedPageIds()
     */
    private static function excludeSuffix(array $exclude): string
    {
        return $exclude === [] ? '' : ':x' . md5(implode(',', $exclude));
    }

    /**
     * Get a dispute by ID (selected columns for controller use).
     *
     * @return DisputeCoreDTO|null  Core dispute row, or null if not found.
     */
    public static function getDisputeById(int $disputeId): ?DisputeCoreDTO
    {
        try {
            return self::getDisputeByIdOrFail($disputeId);
        } catch (RepositoryReadFailure) {
            return null;
        }
    }

    /**
     * getDisputeById() for a caller that must tell "no such dispute" from
     * "couldn't be read".
     *
     * @throws RepositoryReadFailure
     */
    public static function getDisputeByIdOrFail(int $disputeId): ?DisputeCoreDTO
    {
        $cacheKey = "dispute:{$disputeId}";
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        if ($cached !== false) {
            if ($cached === 'NULL') {
                return null;
            }
            if ($cached instanceof DisputeCoreDTO) {
                return $cached;
            }
            // Cache poisoning (stale DTO shape across a deploy, cross-plugin
            // key collision, etc.). Delete the bad entry, log, and fall through
            // to the DB re-fetch below — the single source of truth is the
            // disputes table and hydrateDisputeCore still enforces every
            // trust-critical invariant. No recursion: we continue on to the
            // existing SELECT path rather than re-calling getDisputeById.
            wp_cache_delete($cacheKey, self::CACHE_GROUP);
            \BCC\Core\Log\Logger::error('[bcc-disputes] cache_poisoning_recovered', [
                'dispute_id' => $disputeId,
                'got'        => get_debug_type($cached),
            ]);
        }

        global $wpdb;
        $table = self::disputes_table();

        // F-101: a failed read used to be cached as 'NULL' (not found) for
        // TTL_WARM: force-resolve 404'd and the dispute-vote gate refused
        // votes. It now throws, and is never cached.
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT id, status, vote_id, page_id, voter_id, reporter_id
             FROM {$table} WHERE id = %d LIMIT 1",
            $disputeId
        ), __FUNCTION__, true);
        $row = isset($rows[0]) ? (array) $rows[0] : null;

        if (!is_array($row)) {
            wp_cache_set($cacheKey, 'NULL', self::CACHE_GROUP, self::TTL_WARM);
            return null;
        }

        $dto = self::hydrateDisputeCore($row);
        wp_cache_set($cacheKey, $dto, self::CACHE_GROUP, self::TTL_WARM);
        return $dto;
    }

    /**
     * Strict hydration of an ARRAY_A row from the disputes table into a
     * DisputeCoreDTO. Fails-fast on any missing or wrong-typed trust-critical
     * field; the DTO constructor additionally enforces the ID invariants.
     *
     * @param array<string, scalar|null> $row
     */
    private static function hydrateDisputeCore(array $row): DisputeCoreDTO
    {
        $id         = RowAssert::requireDigitInt($row, 'id');
        $voteId     = RowAssert::requireDigitInt($row, 'vote_id');
        $pageId     = RowAssert::requireDigitInt($row, 'page_id');
        $voterId    = RowAssert::requireDigitInt($row, 'voter_id');
        $reporterId = RowAssert::requireDigitInt($row, 'reporter_id');

        if (!isset($row['status']) || !is_string($row['status'])) {
            throw new \LogicException('DisputeCore hydration: status missing or not string');
        }
        $status = DisputeStatus::assert($row['status']);

        return new DisputeCoreDTO(
            id:          $id,
            status:      $status,
            vote_id:     $voteId,
            page_id:     $pageId,
            voter_id:    $voterId,
            reporter_id: $reporterId,
        );
    }

    /**
     * Strict hydration into a DisputeResolutionCandidateDTO for scheduler paths.
     *
     * @param array<string, scalar|null> $row
     */
    private static function hydrateResolutionCandidate(array $row): DisputeResolutionCandidateDTO
    {
        return new DisputeResolutionCandidateDTO(
            id:          RowAssert::requireDigitInt($row, 'id'),
            vote_id:     RowAssert::requireDigitInt($row, 'vote_id'),
            page_id:     RowAssert::requireDigitInt($row, 'page_id'),
            voter_id:    RowAssert::requireDigitInt($row, 'voter_id'),
            reporter_id: RowAssert::requireDigitInt($row, 'reporter_id'),
        );
    }

    /**
     * Atomically claim the right to send the reporter-result email.
     *
     * Returns true only when this call transitions `resolved_notified_at` from
     * NULL → $ts. The caller treats false as "someone else already claimed /
     * sent; bail out." $ts MUST be caller-generated and stored in a local var
     * so clearResolvedNotified() can scope the rollback to *this* claim and
     * not blow away a concurrent successful send's marker.
     *
     * `resolved_notified_at` is the CLAIM marker only. Whether the email was
     * actually settled (delivered, or nothing to deliver to) is recorded
     * separately in `resolved_emailed_at` by markResolvedEmailed(); a row that
     * is already settled can never be claimed again.
     *
     * This is the claim half of the claim-before-send pattern. Do NOT call
     * this AFTER wp_mail() — the whole point is to serialise two concurrent
     * AS workers before either one sends.
     */
    public static function markResolvedNotified(int $disputeId, string $ts): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET resolved_notified_at = %s
             WHERE id = %d AND resolved_notified_at IS NULL AND resolved_emailed_at IS NULL",
            $ts,
            $disputeId
        ));

        return $affected > 0;
    }

    /**
     * Record that the reporter-result email is settled: it was delivered, or
     * there is no recipient address to deliver to.
     *
     * Scoped to OUR claim ($ts, the value markResolvedNotified() stored), so a
     * worker whose claim was already released cannot stamp a row another
     * worker now owns. Written only AFTER wp_mail() succeeds (or on the
     * no-recipient branch) — never before. The stuck-claim reset and the
     * pending sweep both treat a settled row as done, so this is what stops a
     * delivered email from being sent again.
     */
    public static function markResolvedEmailed(int $disputeId, string $ts): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET resolved_emailed_at = %s
             WHERE id = %d AND resolved_notified_at = %s AND resolved_emailed_at IS NULL",
            $ts,
            $disputeId,
            $ts
        ));

        return $affected > 0;
    }

    /**
     * True once the `resolved_emailed_at` backfill has completed.
     *
     * The stuck-claim reset and the pending sweep must not run before it: in
     * the window between the column existing and the existing claims being
     * stamped settled, every already-delivered row would look unsent. The
     * option is the migration runner's done-option for
     * `dispute_emailed_marker_v1` (includes/database/migration-runner.php).
     */
    public static function emailedMarkerReady(): bool
    {
        return (bool) get_option(self::EMAILED_MARKER_DONE_OPTION);
    }

    /**
     * Release a tentative reporter-result claim when the send failed.
     *
     * Scoped by $ts so we can only clear OUR OWN claim — a concurrent worker
     * that successfully sent with a different timestamp is untouched.
     */
    public static function clearResolvedNotified(int $disputeId, string $ts): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET resolved_notified_at = NULL
             WHERE id = %d AND resolved_notified_at = %s",
            $disputeId,
            $ts
        ));

        return $affected > 0;
    }

    // ── Scheduler query methods ─────────────────────────────────────────────

    /**
     * Reviewing disputes created at or before the cutoff — the daily
     * backstop sweep's candidate batch (DisputeScheduler →
     * DisputeVoteService::reconcileReviewingDispute resolves each
     * against its poll's state). Bounded, oldest first.
     *
     * F-38 keyset: only rows with `id > $afterId`, ordered by id. The
     * auto-increment id is the unique, monotonic order key (creation order),
     * so the caller's persisted cursor pages the WHOLE reviewing set across
     * runs. The old `ORDER BY created_at LIMIT` (no cursor, non-unique key)
     * re-selected the same oldest rows every run; when those were disputes
     * whose poll is still open (skipped by reconcile, still 'reviewing'),
     * every dispute behind them starved.
     *
     * FAIL-CLOSED read (GuardsReadFailures::runRead): a failed query throws
     * RepositoryReadFailure instead of returning []. For the cursor, [] is
     * an ANSWER ("end of the set — wrap to 0"), so a DB error read as empty
     * would reset the sweep's position and report a successful run. Throwing
     * stops the batch before the cursor is written, and auto_resolve_expired()
     * records the failure in its last_failure option.
     *
     * @return list<DisputeResolutionCandidateDTO>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function listReviewingCreatedBefore(string $cutoff, int $limit = 50, int $afterId = 0): array
    {
        global $wpdb;
        $table = self::disputes_table();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT id, vote_id, page_id, voter_id, reporter_id
             FROM {$table}
             WHERE status = 'reviewing'
               AND created_at <= %s
               AND id > %d
             ORDER BY id ASC
             LIMIT %d",
            $cutoff, max(0, $afterId), $limit
        ), __FUNCTION__, true);

        $dtos = [];
        foreach ($rows as $row) {
            $dtos[] = self::hydrateResolutionCandidate((array) $row);
        }
        return $dtos;
    }

    // ── Waiting for staff ───────────────────────────────────────────────────

    /**
     * The community vote is closed: hand the dispute to staff. Moves only a
     * dispute that is still being voted on, so a second call changes nothing.
     * The caller has read in the database that the vote is closed.
     *
     * @return bool true only for the call that moved it
     */
    public static function moveToAwaitingStaff(int $disputeId): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $moved = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET status = 'awaiting_staff', awaiting_staff_at = %s, resolution_enqueued_at = NULL
              WHERE id = %d AND status = 'reviewing'",
            gmdate('Y-m-d H:i:s'),
            $disputeId
        ));
        if ($moved === false) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] move_to_awaiting_staff_failed', [
                'dispute_id' => $disputeId,
                'db_error'   => (string) $wpdb->last_error,
            ]);
            return false;
        }
        if ($moved === 0) {
            return false;
        }

        self::invalidateDispute($disputeId);

        return true;
    }

    /**
     * The dispute as it is in the database, locked until the caller's
     * transaction ends. Never the cached copy.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function lockForDecision(int $disputeId): ?DisputeCoreDTO
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('DisputeRepository::lockForDecision() runs only inside TransactionManager::run().');
        }

        global $wpdb;
        $table = self::disputes_table();

        $row = self::runReadRow((string) $wpdb->prepare(
            "SELECT id, status, vote_id, page_id, voter_id, reporter_id
             FROM {$table} WHERE id = %d LIMIT 1 FOR UPDATE",
            $disputeId
        ), __FUNCTION__, true);

        return $row === null ? null : self::hydrateDisputeCore((array) $row);
    }

    /**
     * The status in the database right now, or null when the dispute is gone.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function currentStatusOrFail(int $disputeId): ?string
    {
        global $wpdb;
        $table = self::disputes_table();

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT status FROM {$table} WHERE id = %d LIMIT 1",
            $disputeId
        ), __FUNCTION__, true);
    }

    /**
     * Disputes no staff member has decided yet, and since when the oldest of
     * them waits.
     *
     * @return array{count: int, oldest_at: ?string}
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function waitingForStaff(): array
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        $row = self::runReadRow(
            "SELECT COUNT(*) AS n, MIN(d.awaiting_staff_at) AS oldest_at
               FROM {$table} d
               LEFT JOIN {$decisions} x ON x.dispute_id = d.id
              WHERE d.status = 'awaiting_staff' AND x.id IS NULL",
            __FUNCTION__,
            true
        );

        return [
            'count'     => (int) ($row->n ?? 0),
            'oldest_at' => isset($row->oldest_at) ? (string) $row->oldest_at : null,
        ];
    }

    /**
     * Decided disputes that are not finished $olderThanSeconds later: the
     * job never started, or carrying it out keeps failing (also after the
     * last retry), or a dispute from before staff confirmed results that
     * could not be put right by itself.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function countNotCarriedOut(int $olderThanSeconds): int
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();
        $cutoff    = gmdate('Y-m-d H:i:s', time() - max(0, $olderThanSeconds));

        return (int) self::runReadVar((string) $wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$table} d
               LEFT JOIN {$decisions} x ON x.dispute_id = d.id
              WHERE (d.status = 'awaiting_staff' AND x.decided_at < %s)
                 OR (d.status IN ('accepted', 'rejected', 'timeout_no_quorum')
                     AND d.adjudication_status IN ('pending', 'failed')
                     AND d.resolved_at < %s
                     AND (x.id IS NOT NULL OR d.status <> 'timeout_no_quorum'))",
            $cutoff,
            $cutoff
        ), __FUNCTION__, true);
    }

    // ── Results from before staff confirmed them ────────────────────────────

    /**
     * Accepted / rejected disputes that were never finished and have no
     * staff decision: the vote's result was about to be carried out by
     * itself. The ones past the retry limit are included. Only rows from
     * before staff confirmed results can match, so the set only shrinks.
     *
     * @return list<int> dispute ids, oldest first
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function listUnfinishedWithoutDecision(string $resolvedBefore, int $limit): array
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT d.id FROM {$table} d
              LEFT JOIN {$decisions} x ON x.dispute_id = d.id
              WHERE d.status IN ('accepted', 'rejected')
                AND d.adjudication_status IN ('pending', 'failed')
                AND d.resolved_at < %s
                AND x.id IS NULL
              ORDER BY d.id ASC
              LIMIT %d",
            $resolvedBefore,
            $limit
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) ($row->id ?? 0), $rows);
    }

    /**
     * Lock one of those rows and answer its status, or null when it no longer
     * matches.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function lockUnfinishedWithoutDecision(int $disputeId, string $resolvedBefore): ?string
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('DisputeRepository::lockUnfinishedWithoutDecision() runs only inside TransactionManager::run().');
        }

        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT d.status FROM {$table} d
              WHERE d.id = %d
                AND d.status IN ('accepted', 'rejected')
                AND d.adjudication_status IN ('pending', 'failed')
                AND d.resolved_at < %s
                AND NOT EXISTS (SELECT 1 FROM {$decisions} x WHERE x.dispute_id = d.id)
              LIMIT 1
              FOR UPDATE",
            $disputeId,
            $resolvedBefore
        ), __FUNCTION__, true);
    }

    /**
     * Put a result that was never carried out back to "waiting for staff",
     * with everything the resolve path wrote cleared.
     *
     * @throws \RuntimeException when the row could not be written; its message
     *         names a duplicate key when a newer dispute on the same downvote
     *         is open
     */
    public static function sendBackToStaff(int $disputeId): void
    {
        global $wpdb;
        $table = self::disputes_table();

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET status = 'awaiting_staff',
                    awaiting_staff_at = %s,
                    resolved_at = NULL,
                    adjudication_status = 'none',
                    reopen_count = 0,
                    resolution_enqueued_at = NULL
              WHERE id = %d AND status IN ('accepted', 'rejected')",
            gmdate('Y-m-d H:i:s'),
            $disputeId
        ));
        if ($updated === false) {
            throw new \RuntimeException('[bcc-disputes] the dispute could not be sent back to staff: ' . (string) $wpdb->last_error);
        }
    }

    // ── Transaction methods (for DisputeResolver) ─────────────────────

    /**
     * Begin carrying out a staff decision: START TRANSACTION, UPDATE status.
     *
     * The result comes from the stored decision, inside the UPDATE itself:
     * without a decision row for this dispute, nothing can match, and the
     * caller has no way to name a result. Only a dispute that still waits for
     * staff moves; one that was dismissed in the meantime stays dismissed.
     *
     * The transaction is left OPEN on success — caller must call
     * commitTransaction().
     *
     * @return array{success: bool, affected_rows: int, db_error: ?string, race: bool}
     */
    public static function beginResolveTransaction(int $disputeId, int $decisionId): array
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        if (!DisputeRepositorySupport::beginTx()) {
            $startError = (string) $wpdb->last_error;
            \BCC\Core\Log\Logger::error('[bcc-disputes] START TRANSACTION failed in beginResolveTransaction', [
                'dispute_id' => $disputeId,
                'db_error'   => $startError,
            ]);
            return ['success' => false, 'affected_rows' => 0, 'db_error' => $startError !== '' ? $startError : 'tx_begin_failed', 'race' => false];
        }

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} d
              INNER JOIN {$decisions} x ON x.dispute_id = d.id AND x.id = %d
                SET d.status = x.decision, d.resolved_at = %s, d.adjudication_status = 'pending'
              WHERE d.id = %d AND d.status = 'awaiting_staff'",
            $decisionId,
            gmdate('Y-m-d H:i:s'),
            $disputeId
        ));

        if ($result === false) {
            $updateError = (string) $wpdb->last_error; // capture before ROLLBACK clears it
            DisputeRepositorySupport::rollbackTx('beginResolveTransaction:update_failed');
            return ['success' => false, 'affected_rows' => 0, 'db_error' => $updateError, 'race' => false];
        }

        if ($result === 0) {
            DisputeRepositorySupport::rollbackTx('beginResolveTransaction:race');
            return ['success' => false, 'affected_rows' => 0, 'db_error' => null, 'race' => true];
        }

        // Transaction still OPEN — caller must commit.
        return ['success' => true, 'affected_rows' => $result, 'db_error' => null, 'race' => false];
    }

    /**
     * Commit the current open transaction.
     *
     * Returns false when MySQL rolled the transaction back at commit time
     * (commit-time deadlock, serialization failure, connection drop).
     * Callers MUST treat false as write failure — the status UPDATE in
     * beginResolveTransaction will have been silently reverted, so the
     * dispute is still 'awaiting_staff' on disk despite the pre-commit logic
     * having "resolved" it.
     */
    public static function commitTransaction(): bool
    {
        return DisputeRepositorySupport::commitTx('resolve_commit');
    }

    // ── Adjudication status tracking ──────────────────────────────────────

    /**
     * Mark the adjudication status for a dispute.
     *
     * Values: 'pending' (committed, awaiting adjudication),
     *         'completed' (adjudication succeeded),
     *         'failed' (adjudication failed, requires reconciliation).
     *
     * Returns true only when the UPDATE executed successfully against the DB.
     * Callers that gate irreversible side-effects (penalty hook, reporter
     * email) on this write MUST check the return value and treat false as
     * "do not proceed — let reconciliation retry."
     */
    public static function setAdjudicationStatus(int $disputeId, string $status): bool
    {
        global $wpdb;
        $table = self::disputes_table();
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET adjudication_status = %s WHERE id = %d",
            $status,
            $disputeId
        ));

        if ($result === false) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] setAdjudicationStatus DB error', [
                'dispute_id' => $disputeId,
                'status'     => $status,
                'db_error'   => $wpdb->last_error,
            ]);
            return false;
        }

        // Invalidate cached dispute so subsequent reads see the new status.
        self::invalidateDispute($disputeId);

        /**
         * Fires when a dispute's adjudication status changes.
         *
         * Cross-plugin consumers can hook here to react to dispute
         * lifecycle events (e.g. clearing derived caches, updating
         * admin dashboards, sending notifications).
         *
         * ## Semantics (READ BEFORE HOOKING)
         *
         * This action fires on EVERY setAdjudicationStatus() write — not
         * just on terminal transitions. Under reconciliation retries a
         * single dispute can legitimately cycle:
         *   pending → failed → pending → failed → completed
         * firing this hook five times. Listeners MUST therefore be:
         *
         *   1. **Idempotent**: receiving the same (disputeId, status)
         *      tuple multiple times must not double-apply side-effects.
         *      Use an internal claim/marker per (disputeId, status) if
         *      you mutate state.
         *   2. **Non-blocking**: no slow network calls or heavy DB writes
         *      on the synchronous hook fire. Queue work for async workers.
         *   3. **Order-tolerant**: a 'failed' observation may arrive
         *      after 'completed' due to retry interleaving. Treat the
         *      current on-disk adjudication_status as authoritative, not
         *      the sequence of hook fires.
         *
         * @param int    $disputeId  The dispute that changed.
         * @param string $status     New status: 'pending', 'completed', or 'failed'.
         */
        do_action('bcc_dispute_status_changed', $disputeId, $status);

        return true;
    }

    /**
     * Read the adjudication_status directly from DB, bypassing cache.
     *
     * Use this when you need post-write consistency — e.g. verifying
     * that a setAdjudicationStatus() write actually persisted before
     * firing irreversible side-effects.
     *
     * getDisputeById() must NOT be used for this purpose because:
     * (1) it returns cached data (stale after recent writes), and
     * (2) its SELECT does not include the adjudication_status column.
     *
     * @param int $disputeId
     * @return string|null The status, or null if dispute not found.
     */
    public static function getAdjudicationStatus(int $disputeId): ?string
    {
        global $wpdb;
        $table = self::disputes_table();
        return $wpdb->get_var($wpdb->prepare(
            "SELECT adjudication_status FROM {$table} WHERE id = %d",
            $disputeId
        ));
    }

    /**
     * Staff decisions whose carrying out started but never finished: the
     * dispute has its result, adjudication_status says pending or failed.
     * A dispute without a decision is never returned.
     *
     * @return list<OrphanedDisputeDTO>
     */
    public static function getOrphanedDisputes(int $limit = 10): array
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id, d.vote_id, d.page_id, d.reporter_id, d.voter_id, d.status, d.reopen_count,
                    x.decided_by, x.apply_penalty
             FROM {$table} d
             INNER JOIN {$decisions} x ON x.dispute_id = d.id AND x.decision = d.status
             WHERE d.status IN ('accepted', 'rejected', 'timeout_no_quorum')
               AND d.adjudication_status IN ('pending', 'failed')
               AND d.reopen_count < %d
               AND d.resolved_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)
             ORDER BY d.resolved_at ASC
             LIMIT %d",
            (int) BCC_DISPUTES_MAX_REOPEN_ATTEMPTS,
            $limit
        ), ARRAY_A);

        if (!is_array($rows)) {
            return [];
        }

        $dtos = [];
        foreach ($rows as $row) {
            if (!isset($row['status']) || !is_string($row['status'])) {
                throw new \LogicException('getOrphanedDisputes: status missing or not string');
            }
            $dtos[] = new OrphanedDisputeDTO(
                id:           RowAssert::requireDigitInt($row, 'id'),
                vote_id:      RowAssert::requireDigitInt($row, 'vote_id'),
                page_id:      RowAssert::requireDigitInt($row, 'page_id'),
                voter_id:     RowAssert::requireDigitInt($row, 'voter_id'),
                reporter_id: RowAssert::requireDigitInt($row, 'reporter_id'),
                status:       DisputeStatus::assert($row['status']),
                reopen_count: RowAssert::requireDigitInt($row, 'reopen_count'),
                decided_by:    RowAssert::requireDigitInt($row, 'decided_by'),
                apply_penalty: RowAssert::requireDigitInt($row, 'apply_penalty') === 1,
            );
        }
        return $dtos;
    }

    /**
     * Count orphaned disputes (committed but adjudication pending/failed).
     * Uses COUNT(*) instead of hydrating full rows.
     */
    public static function countOrphanedDisputes(): int
    {
        global $wpdb;
        $table = self::disputes_table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE status IN ('accepted', 'rejected')
               AND adjudication_status IN ('pending', 'failed')
               AND reopen_count < %d
               AND resolved_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)",
            (int) BCC_DISPUTES_MAX_REOPEN_ATTEMPTS
        ));
    }

    // ── Cache invalidation ─────────────────────────────────────────────────

    /**
     * Invalidate all caches affected by a dispute status change.
     *
     * Must be called by any code that writes to the disputes table
     * outside of this repository (e.g. DisputeResolver).
     *
     * Invalidates:
     * - dispute:{disputeId} (direct delete)
     * - disputed_vote:{voteId} (direct delete — UI re-dispute gate after rejection)
     * - reporter_gen:{reporterId} (generation bump)
     */
    public static function invalidateDispute(int $disputeId): void
    {
        wp_cache_delete("dispute:{$disputeId}", self::CACHE_GROUP);
        wp_cache_delete('dispute_status_counts', self::CACHE_GROUP);

        global $wpdb;
        $disputeTable = self::disputes_table();

        // Fetch reporter_id AND vote_id in one round-trip so we can invalidate
        // the per-vote "is this vote disputed?" cache too. Previously only the
        // create path deleted this key; resolve paths left a ≤60s stale entry
        // that blocked re-dispute in the UI after a rejected outcome.
        $dispute = $wpdb->get_row($wpdb->prepare(
            "SELECT reporter_id, vote_id FROM {$disputeTable} WHERE id = %d LIMIT 1",
            $disputeId
        ));

        if ($dispute) {
            DisputeRepositorySupport::bumpGeneration("reporter_gen:{$dispute->reporter_id}");
            if (!empty($dispute->vote_id)) {
                wp_cache_delete("disputed_vote:{$dispute->vote_id}", self::CACHE_GROUP);
            }
        }
    }

    // ── User deletion cleanup ──────────────────────────────────────────────

    /**
     * Remove all dispute/report traces for a deleted user, atomically.
     *
     * - Dismisses open disputes they filed (also ones waiting for staff; a
     *   decision that was not carried out yet no longer can be)
     * - Dismisses open disputes filed against them
     * - Forgets when they deleted a disputed review: it only made them wait
     * - Dismisses open reports filed by or against them
     *
     * The user's dispute-vote ballots live on the Rank domain's poll
     * engine (bcc_trust_ballots) and are evaluated at poll close; they
     * are not touched here.
     *
     * Returns the list of dispute IDs whose caches must be invalidated
     * after commit so callers can bump generation counters outside the
     * transaction.
     *
     * @return array{affected_dispute_ids: int[], committed: bool}
     */
    public static function cleanupForDeletedUser(int $userId): array
    {
        global $wpdb;
        $disputes = self::disputes_table();
        $reports  = UserReportRepository::user_reports_table();

        // Collect affected dispute IDs BEFORE modifying rows so callers
        // can invalidate caches after the transaction commits.
        $reporterDisputeIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$disputes} WHERE reporter_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")",
            $userId
        ));
        // Also capture disputes filed AGAINST this user (voter_id).
        // Without this, an adjudicator call at resolve time would try to
        // mutate trust scores for a deleted user — either fatalling or
        // leaving the dispute as a permanent orphan. Closing here keeps
        // the adjudicator boundary clean.
        $voterDisputeIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$disputes} WHERE voter_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")",
            $userId
        ));
        $affectedDisputeIds = array_values(array_unique(array_map(
            'intval',
            array_merge($reporterDisputeIds, $voterDisputeIds)
        )));

        // Asked, and answered, BEFORE the try: its catch rolls back, which
        // must never reach a transaction this method did not start.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);
        if ($startToken === null) {
            // The connection could not say whether a transaction is open: not
            // started, nothing rolled back, the same answer as a failed start.
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-disputes] delete_user_cleanup_failed', [
                    'user_id' => $userId,
                    'error'   => '[bcc-disputes] START TRANSACTION not sent in cleanupForDeletedUser: transaction state unknown',
                ]);
            }
            return ['affected_dispute_ids' => [], 'committed' => false];
        }
        try {
            if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
                throw new \RuntimeException(
                    '[bcc-disputes] START TRANSACTION failed in cleanupForDeletedUser: ' . (string) $wpdb->last_error
                );
            }

            $closed = [];
            // Close any open disputes filed BY this user (reporter leaving).
            $closed[] = $wpdb->query($wpdb->prepare(
                "UPDATE {$disputes} SET status = 'dismissed', resolved_at = UTC_TIMESTAMP()
                 WHERE reporter_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")",
                $userId
            ));

            // Close any open disputes filed AGAINST this user (target leaving).
            // Same reasoning as the voter_id select above — no resolve path
            // should ever call the adjudicator against a deleted user.
            $closed[] = $wpdb->query($wpdb->prepare(
                "UPDATE {$disputes} SET status = 'dismissed', resolved_at = UTC_TIMESTAMP()
                 WHERE voter_id = %d AND status IN (" . DisputeStatus::OPEN_SQL . ")",
                $userId
            ));

            $closed[] = $wpdb->query($wpdb->prepare(
                "UPDATE {$disputes} SET review_deleted_at = NULL WHERE voter_id = %d AND review_deleted_at IS NOT NULL",
                $userId
            ));

            // Close reports filed by or against this user.
            $closed[] = $wpdb->query($wpdb->prepare(
                "UPDATE {$reports} SET status = 'dismissed', reviewed_at = UTC_TIMESTAMP()
                 WHERE (reporter_id = %d OR reported_id = %d) AND status = 'open'",
                $userId, $userId
            ));

            if (in_array(false, $closed, true)) {
                throw new \RuntimeException(
                    '[bcc-disputes] an update did not run in cleanupForDeletedUser: ' . (string) $wpdb->last_error
                );
            }

            if (!DisputeRepositorySupport::commitTx('cleanupForDeletedUser')) {
                // COMMIT failed → all cleanup writes were rolled back by MySQL.
                // Return committed=false so the caller does NOT invalidate
                // caches and a future retry path can re-run the cleanup.
                return ['affected_dispute_ids' => [], 'committed' => false];
            }
        } catch (\Throwable $e) {
            DisputeRepositorySupport::rollbackTx('cleanupForDeletedUser:exception');
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-disputes] delete_user_cleanup_failed', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }
            return ['affected_dispute_ids' => [], 'committed' => false];
        }

        return ['affected_dispute_ids' => $affectedDisputeIds, 'committed' => true];
    }

    // ── Reconciliation helpers ──────────────────────────────────────────────

    /**
     * Atomically increment the reopen_count circuit breaker for a dispute.
     */
    public static function incrementReopenCount(int $disputeId): void
    {
        global $wpdb;
        $table = self::disputes_table();

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET reopen_count = reopen_count + 1 WHERE id = %d",
            $disputeId
        ));

        self::invalidateDispute($disputeId);
    }

    /**
     * Atomically mark adjudication as failed AND bump reopen_count in a
     * single UPDATE.
     *
     * The reconcile cron previously issued two separate updates
     * (setAdjudicationStatus → incrementReopenCount). If the first succeeded
     * but the second failed (DB error between them, deadlock on the reopen
     * counter), the circuit breaker counter never advanced and the dispute
     * could be re-picked on every reconcile tick forever.
     *
     * @return bool True on success, false on DB error (caller MUST retry).
     */
    public static function markAdjudicationFailedAndBumpReopen(int $disputeId): bool
    {
        global $wpdb;
        $table = self::disputes_table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET adjudication_status = 'failed',
                 reopen_count        = reopen_count + 1
             WHERE id = %d",
            $disputeId
        ));

        if ($result === false) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] markAdjudicationFailedAndBumpReopen DB error', [
                'dispute_id' => $disputeId,
                'db_error'   => $wpdb->last_error,
            ]);
            return false;
        }

        self::invalidateDispute($disputeId);

        do_action('bcc_dispute_status_changed', $disputeId, 'failed');

        return true;
    }

    // ── Notification reconciliation ────────────────────────────────────────

    /**
     * Find resolved disputes whose reporter-result email has not yet been
     * sent. Used by the reconciliation cron to catch gaps where the async
     * enqueue soft-failed OR wp_mail failed and Action Scheduler exhausted
     * retries.
     *
     * A row is pending only while it is neither claimed (resolved_notified_at,
     * set before the send) nor settled (resolved_emailed_at, set after a
     * confirmed send or when there is nobody to send to). The settled check
     * is redundant with the claim check on the normal path and is kept so a
     * settled row can never be re-selected even if its claim is ever cleared.
     * The result is capped by $limit.
     *
     * Grace period (180s) avoids colliding with the original enqueue dispatch.
     * Only terminal statuses are picked up (accepted / rejected / timeout_no_quorum);
     * 'dismissed' disputes are deliberately excluded — those are cleanup events
     * triggered by user deletion, not user-visible resolutions.
     *
     * `outcome` is the status, or DisputeResolver::OUTCOME_DOWNVOTE_GONE when
     * there was no downvote left to remove or keep.
     *
     * @return list<array{dispute_id:int, reporter_id:int, outcome:string}>
     */
    public static function getPendingReporterResultEmails(string $cutoff, int $limit = 20): array
    {
        global $wpdb;
        $table     = self::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id AS dispute_id, d.reporter_id,
                    IF(x.downvote_result = 'gone', 'downvote_gone', d.status) AS outcome
             FROM {$table} d
             LEFT JOIN {$decisions} x ON x.dispute_id = d.id
             WHERE d.status IN ('accepted', 'rejected', 'timeout_no_quorum')
               AND d.adjudication_status = 'completed'
               AND d.resolved_notified_at IS NULL
               AND d.resolved_emailed_at IS NULL
               AND d.resolved_at <= %s
             ORDER BY d.resolved_at ASC
             LIMIT %d",
            $cutoff,
            $limit
        ), ARRAY_A);

        if (!is_array($rows)) {
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'dispute_id'  => (int) $row['dispute_id'],
                'reporter_id' => (int) $row['reporter_id'],
                'outcome'     => (string) $row['outcome'],
            ];
        }
        return $result;
    }

    // ── Notification idempotency ───────────────────────────────────────────

    /**
     * Reset stuck reporter-result email claims (claim-then-send rows
     * whose worker died; targets disputes.resolved_notified_at).
     *
     * Only a row that is claimed AND not settled is stuck. A row whose
     * resolved_emailed_at is set was delivered (or had no recipient) and is
     * never touched, so a delivered email is not sent again.
     *
     * Guard: only reset where the dispute has reached a terminal status
     * and adjudication_status = 'completed'.  This avoids resetting
     * in-flight claims that the notification worker may legitimately
     * still be processing.
     *
     * Bounded: releases at most STUCK_CLAIM_RESET_LIMIT claims per call; the
     * rest are picked up on the next tick.
     *
     * @return int Number of stuck claims released (0 on driver error).
     */
    public static function resetStuckReporterResultClaims(string $cutoff): int
    {
        global $wpdb;
        $table = self::disputes_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET resolved_notified_at = NULL
             WHERE resolved_notified_at IS NOT NULL
               AND resolved_emailed_at IS NULL
               AND resolved_notified_at < %s
               AND status IN ('accepted', 'rejected', 'timeout_no_quorum')
               AND adjudication_status = 'completed'
             LIMIT %d",
            $cutoff,
            self::STUCK_CLAIM_RESET_LIMIT
        ));

        return $affected === false ? 0 : (int) $affected;
    }

    // ── Schema installation ──────────────────────────────────────────────────

    public static function install(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $disputes = self::disputes_table();

        // Panel-era columns (panel_accepts/panel_rejects/panel_size) and the
        // bcc_dispute_panel table are RETIRED (Rank Phase 6 Wave 3, D-7);
        // the cleanup_dispute_panel_v1 migration drops them on live sites.
        $sql = "
        CREATE TABLE {$disputes} (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            vote_id         BIGINT UNSIGNED NOT NULL,
            page_id         BIGINT UNSIGNED NOT NULL,
            reporter_id     BIGINT UNSIGNED NOT NULL,
            voter_id        BIGINT UNSIGNED NOT NULL,
            reason          VARCHAR(1000)   NOT NULL DEFAULT '',
            evidence_url    VARCHAR(2083)            DEFAULT NULL,
            status          VARCHAR(20)     NOT NULL DEFAULT 'reviewing',
            adjudication_status VARCHAR(20) NOT NULL DEFAULT 'none',
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reopen_count    TINYINT UNSIGNED NOT NULL DEFAULT 0,
            resolved_at              DATETIME DEFAULT NULL,
            resolved_notified_at     DATETIME DEFAULT NULL,
            resolved_emailed_at      DATETIME DEFAULT NULL,
            resolution_enqueued_at  DATETIME DEFAULT NULL,
            awaiting_staff_at        DATETIME DEFAULT NULL,
            review_deleted_at        DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            INDEX idx_page   (page_id),
            INDEX idx_vote   (vote_id),
            INDEX idx_status (status),
            INDEX idx_reporter (reporter_id),
            INDEX idx_reporter_created (reporter_id, created_at),
            INDEX idx_status_created (status, created_at),
            INDEX idx_adjudication (adjudication_status),
            INDEX idx_reconcile (status, adjudication_status, resolved_at)
        ) {$charset};
        ";

        $reports = UserReportRepository::user_reports_table();

        $sql .= "
        CREATE TABLE {$reports} (
            id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            reported_id       BIGINT UNSIGNED NOT NULL,
            reporter_id       BIGINT UNSIGNED NOT NULL,
            page_id           BIGINT UNSIGNED NOT NULL DEFAULT 0,
            reason_key        VARCHAR(100)    NOT NULL DEFAULT '',
            reason_detail     VARCHAR(1000)   NOT NULL DEFAULT '',
            status            VARCHAR(20)     NOT NULL DEFAULT 'open',
            created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at       DATETIME                 DEFAULT NULL,
            notified_at       DATETIME                 DEFAULT NULL,
            admin_notified_at DATETIME                 DEFAULT NULL,
            PRIMARY KEY (id),
            INDEX idx_reported (reported_id),
            INDEX idx_reporter (reporter_id),
            INDEX idx_status   (status),
            INDEX idx_reporter_reported (reporter_id, reported_id)
        ) {$charset};
        ";

        // One staff decision per dispute. Written once, never changed; the
        // last two columns record what was really carried out.
        // vote_active / vote_type / vote_text_hash are the downvote as staff
        // saw it.
        $decisions = DisputeDecisionRepository::decisions_table();

        $sql .= "
        CREATE TABLE {$decisions} (
            id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            dispute_id         BIGINT UNSIGNED NOT NULL,
            decided_by         BIGINT UNSIGNED NOT NULL,
            decided_at         DATETIME        NOT NULL,
            decision           VARCHAR(20)     NOT NULL,
            vote_outcome       VARCHAR(20)     NOT NULL,
            counted_voters     INT UNSIGNED    NOT NULL DEFAULT 0,
            weight_uphold      DECIMAL(12,4)   NOT NULL DEFAULT 0,
            weight_reject      DECIMAL(12,4)   NOT NULL DEFAULT 0,
            quorum_met         TINYINT UNSIGNED NOT NULL DEFAULT 0,
            apply_penalty      TINYINT UNSIGNED NOT NULL DEFAULT 0,
            reason             VARCHAR(1000)   NOT NULL DEFAULT '',
            vote_active        TINYINT UNSIGNED NOT NULL DEFAULT 0,
            vote_type          TINYINT         NOT NULL DEFAULT 0,
            vote_text_hash     CHAR(64)        NOT NULL DEFAULT '',
            penalty_applied_at DATETIME                 DEFAULT NULL,
            downvote_result    VARCHAR(10)              DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_dispute (dispute_id)
        ) ENGINE=InnoDB {$charset};
        ";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // dbDelta() is most reliable with one CREATE TABLE per call.
        $statements = preg_split('/(?=CREATE TABLE)/i', $sql, -1, PREG_SPLIT_NO_EMPTY);
        if ($statements === false) {
            throw new \LogicException('DisputeRepository::install: preg_split failed — invalid pattern');
        }
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                dbDelta($statement);
            }
        }

        // Post-install migration: add DB-level unique constraint for active disputes.
        // MySQL doesn't support partial unique indexes, so we use a generated column
        // that is vote_id while the dispute is open and NULL otherwise. UNIQUE indexes
        // in MySQL ignore NULL values, so only one open row per vote_id is allowed.
        self::migrateActiveDisputeConstraint();

        // Post-install migration: add admin_notified_at to user_reports for
        // DB-backed admin-email idempotency (replaces transient-based locking
        // which was prone to eviction and duplicate admin notifications).
        self::migrateAdminNotifiedAt();

        // Post-install migration: add resolved_emailed_at to disputes, the
        // settled marker of the reporter-result email (the claim marker,
        // resolved_notified_at, cannot tell a delivered email from a dead
        // worker). Existing claims are stamped by the dispute_emailed_marker_v1
        // data migration, which the scheduler waits for.
        self::migrateResolvedEmailedAt();

        // Post-install migration: since when a dispute waits for staff.
        self::addDateColumn('awaiting_staff_at');

        // Post-install migration: when the writer deleted the disputed review.
        self::addDateColumn('review_deleted_at');
    }

    /**
     * Add an empty date column to an existing disputes table. Idempotent. A
     * failure is logged and the next install pass tries again. Until then:
     *   - without `awaiting_staff_at` no dispute can be handed to staff: it
     *     stays 'reviewing' and the daily backstop tries again;
     *   - without `review_deleted_at` nobody can say whether a member has to
     *     wait, so every review answers "try again".
     *
     * @param 'awaiting_staff_at'|'review_deleted_at' $column
     */
    private static function addDateColumn(string $column): void
    {
        global $wpdb;

        $table = self::disputes_table();

        $colExists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            DB_NAME,
            $table,
            $column
        ));

        if ((int) $colExists > 0) {
            return;
        }

        $wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} DATETIME DEFAULT NULL");

        if ($wpdb->last_error) {
            \BCC\Core\Log\Logger::error("[bcc-disputes] Failed to add {$column} column", [
                'error' => $wpdb->last_error,
            ]);
        }
    }

    /**
     * Add resolved_emailed_at to an existing disputes table.
     *
     * Idempotent: safe to run on every plugins_loaded version bump. A failure
     * is logged and leaves the column absent; the data migration then reports
     * INCOMPLETE and the scheduler keeps the reporter-result sweeps held, so a
     * missing column can never cause a re-send.
     */
    private static function migrateResolvedEmailedAt(): void
    {
        global $wpdb;

        $table = self::disputes_table();

        $colExists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'resolved_emailed_at'",
            DB_NAME,
            $table
        ));

        if ((int) $colExists > 0) {
            return;
        }

        $wpdb->query("ALTER TABLE {$table} ADD COLUMN resolved_emailed_at DATETIME DEFAULT NULL AFTER resolved_notified_at");

        if ($wpdb->last_error) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] Failed to add resolved_emailed_at column', [
                'error' => $wpdb->last_error,
            ]);
        }
    }

    /**
     * Add a generated column + unique index to enforce one active dispute per vote
     * at the database level. Complements the application-level FOR UPDATE check.
     *
     * The generated column `active_vote_lock` is:
     *   - vote_id while the dispute is open  (enforces uniqueness)
     *   - NULL    otherwise                  (ignored by UNIQUE index)
     *
     * A column from before disputes waited for staff only knows 'reviewing'.
     * It is rebuilt in one ALTER, so there is no moment without the rule, and
     * the expression decides whether that is needed, not the column's name.
     *
     * Migration failure is SURFACED via a persistent transient so admins see a
     * red notice until the underlying data issue (duplicate open rows) is
     * resolved. Previously the error was only logged; operators had no way to
     * know the app-layer FOR UPDATE check was their sole remaining guarantee.
     */
    private static function migrateActiveDisputeConstraint(): void
    {
        global $wpdb;

        $table = self::disputes_table();

        try {
            $expression = self::runReadVar((string) $wpdb->prepare(
                "SELECT GENERATION_EXPRESSION AS expr FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'active_vote_lock'",
                DB_NAME,
                $table
            ), __FUNCTION__, true);
            $hasKey = self::runReadVar((string) $wpdb->prepare(
                "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.STATISTICS
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = 'uq_active_vote'",
                DB_NAME,
                $table
            ), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            // Logged by the read. Unknown is not "fine": the failure marker
            // stays as it is, and the next install pass looks again.
            return;
        }

        if ($expression !== null && str_contains($expression, 'awaiting_staff') && (int) $hasKey > 0) {
            // Already migrated — clear any prior failure marker.
            delete_option('bcc_disputes_constraint_missing');
            return;
        }

        // IF() returns vote_id for open rows, NULL otherwise. STORED so it can
        // be indexed. The UNIQUE index ignores NULLs per SQL standard.
        $drop = ((int) $hasKey > 0 ? 'DROP INDEX uq_active_vote, ' : '')
            . ($expression !== null ? 'DROP COLUMN active_vote_lock, ' : '');
        $wpdb->query(
            "ALTER TABLE {$table} {$drop}
             ADD COLUMN active_vote_lock BIGINT UNSIGNED
                 GENERATED ALWAYS AS (IF(status IN (" . DisputeStatus::OPEN_SQL . "), vote_id, NULL)) STORED,
             ADD UNIQUE KEY uq_active_vote (active_vote_lock)"
        );

        if ($wpdb->last_error) {
            $err = $wpdb->last_error;
            \BCC\Core\Log\Logger::error('[bcc-disputes] Failed to add active_vote_lock constraint', [
                'error' => $err,
            ]);
            // Persist failure marker for admin_notices (see warnIfConstraintMissing).
            // NOT autoloaded — the warn hook only get_option()s it on admin
            // pages, where one cheap keyed query beats carrying the row in
            // the alloptions blob on every front-end request.
            update_option('bcc_disputes_constraint_missing', $err, false);
            return;
        }

        delete_option('bcc_disputes_constraint_missing');
    }

    /**
     * Add admin_notified_at column to user_reports for DB-backed idempotency
     * of admin-report emails. Replaces the prior transient-based gate which
     * could be evicted under memory pressure, causing duplicate admin alerts.
     *
     * Idempotent: safe to run on every plugins_loaded version bump.
     */
    private static function migrateAdminNotifiedAt(): void
    {
        global $wpdb;

        $table = UserReportRepository::user_reports_table();

        $colExists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'admin_notified_at'",
            DB_NAME,
            $table
        ));

        if ((int) $colExists > 0) {
            return;
        }

        $wpdb->query("ALTER TABLE {$table} ADD COLUMN admin_notified_at DATETIME DEFAULT NULL AFTER notified_at");

        if ($wpdb->last_error) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] Failed to add admin_notified_at column', [
                'error' => $wpdb->last_error,
            ]);
            // Fail-loud: without this column, admin emails will duplicate on
            // every Action Scheduler retry (the idempotency gate becomes a
            // no-op since the SELECT returns NULL forever). NOT autoloaded —
            // read only by the admin_notices hook (one cheap keyed query).
            update_option('bcc_disputes_admin_notified_missing', $wpdb->last_error, false);
        }
    }
}
