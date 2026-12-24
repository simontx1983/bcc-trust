<?php
/**
 * Vote Repository
 *
 * Handles database operations for votes.
 * Uses config constants for thresholds and limits.
 *
 * @package BCC\Trust\Core\Repositories
 * @version 2.2.0
 */

namespace BCC\Trust\Core\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Exception;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Support\SiteClock;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

/**
 * Row shape returned by bcc_trust_votes reads. Numeric columns are returned
 * by $wpdb as string|null; the union with the native numeric type lets
 * downstream code continue to rely on the existing loose-compare / cast
 * behaviour without introducing new type errors.
 *
 * @phpstan-type VoteRow object{
 *   id: int|numeric-string,
 *   voter_user_id: int|numeric-string,
 *   page_id: int|numeric-string,
 *   category_id: int|numeric-string,
 *   vote_type: int|numeric-string,
 *   weight: float|numeric-string,
 *   vested_weight: float|numeric-string,
 *   fraud_score_at_vote: int|numeric-string|null,
 *   vesting_stage: int|numeric-string,
 *   vesting_started_at: string|null,
 *   fully_vested_at: string|null,
 *   weight_corrected_at: string|null,
 *   reason: string|null,
 *   explanation: string|null,
 *   status: int|numeric-string,
 *   ip_address: string|null,
 *   created_at: string,
 *   updated_at: string
 * }
 * @phpstan-type VoteAggregateRow object{
 *   positive_score: float|numeric-string,
 *   negative_score: float|numeric-string,
 *   vote_count: int|numeric-string,
 *   unique_voters: int|numeric-string,
 *   mature_unique_voters: int|numeric-string,
 *   last_vote_at: string|null
 * }
 * @phpstan-type VotePageStatsRow object{
 *   total_votes: int|numeric-string,
 *   total_positive_weight: float|numeric-string|null,
 *   total_negative_weight: float|numeric-string|null,
 *   unique_voters: int|numeric-string,
 *   last_vote_at: string|null,
 *   avg_upvote_weight: float|numeric-string|null,
 *   avg_downvote_weight: float|numeric-string|null
 * }
 * @phpstan-type VoteTypeStatsRow object{
 *   positive: int|numeric-string|null,
 *   negative: int|numeric-string|null,
 *   total: int|numeric-string
 * }
 * @phpstan-type MutualVotePair object{
 *   user_a: int|numeric-string,
 *   user_b: int|numeric-string,
 *   mutual_count: int|numeric-string,
 *   total_weight: float|numeric-string
 * }
 * @phpstan-type UserVoteWithContext object{
 *   id: int|numeric-string,
 *   voter_user_id: int|numeric-string,
 *   page_id: int|numeric-string,
 *   category_id: int|numeric-string,
 *   vote_type: int|numeric-string,
 *   weight: float|numeric-string,
 *   vested_weight: float|numeric-string,
 *   fraud_score_at_vote: int|numeric-string|null,
 *   vesting_stage: int|numeric-string,
 *   vesting_started_at: string|null,
 *   fully_vested_at: string|null,
 *   weight_corrected_at: string|null,
 *   reason: string|null,
 *   explanation: string|null,
 *   status: int|numeric-string,
 *   ip_address: string|null,
 *   created_at: string,
 *   updated_at: string,
 *   fraud_score: int|numeric-string|null,
 *   risk_level: string|null,
 *   automation_score: int|numeric-string|null,
 *   voter_tier: string|null
 * }
 * @phpstan-type VoterWeightRow object{
 *   voter_user_id: int|numeric-string,
 *   weight: float|numeric-string,
 *   fraud_score: int|numeric-string|null,
 *   reputation_tier: string|null,
 *   trust_rank: float|numeric-string|null
 * }
 * @phpstan-type VoteByVoterRow object{
 *   id: int|numeric-string,
 *   voter_user_id: int|numeric-string,
 *   page_id: int|numeric-string,
 *   category_id: int|numeric-string,
 *   vote_type: int|numeric-string,
 *   weight: float|numeric-string,
 *   vested_weight: float|numeric-string,
 *   fraud_score_at_vote: int|numeric-string|null,
 *   vesting_stage: int|numeric-string,
 *   vesting_started_at: string|null,
 *   fully_vested_at: string|null,
 *   weight_corrected_at: string|null,
 *   reason: string|null,
 *   explanation: string|null,
 *   status: int|numeric-string,
 *   ip_address: string|null,
 *   created_at: string,
 *   updated_at: string,
 *   page_title: string|null,
 *   page_score: float|numeric-string|null,
 *   page_tier: string|null
 * }
 * @phpstan-type VoteDistributionByTierRow object{
 *   reputation_tier: string|null,
 *   vote_count: int|numeric-string,
 *   total_weight: float|numeric-string,
 *   avg_weight: float|numeric-string
 * }
 * @phpstan-type VoteSummaryRow object{
 *   total_votes: int|numeric-string,
 *   unique_pages: int|numeric-string,
 *   unique_voters: int|numeric-string,
 *   upvotes: int|numeric-string,
 *   downvotes: int|numeric-string,
 *   total_weight: float|numeric-string|null,
 *   avg_weight: float|numeric-string|null,
 *   last_vote_at: string|null,
 *   config?: array<string, mixed>
 * }
 */
class VoteRepository {

    use GuardsReadFailures;

    /** Explicit column list for bcc_trust_votes table. */
    private const COLUMNS = 'id, voter_user_id, page_id, category_id, vote_type, weight, vested_weight, fraud_score_at_vote, vesting_stage, vesting_started_at, fully_vested_at, weight_corrected_at, reason, explanation, status, ip_address, created_at, updated_at';

    private const CACHE_GROUP = 'bcc_votes';
    private const CACHE_TTL   = 60; // seconds

    // ── votes.status values ──────────────────────────────────────────────
    /** Retracted by the voter (re-casting restores the row). */
    public const STATUS_REMOVED            = 0;
    /** Live vote — the only status any score/feed reader counts. */
    public const STATUS_ACTIVE             = 1;
    /** Removed by an accepted dispute: a new downvote is blocked, an upvote isn't. */
    public const STATUS_DISPUTE_REMOVED    = 2;
    /**
     * Removed by moderation (admin clear, ring invalidation, account
     * deletion) — re-vote blocked, restorable for
     * MODERATION_RESTORE_WINDOW_DAYS, then purged (F-104).
     */
    public const STATUS_MODERATION_REMOVED = 3;

    /** How long a moderation-removed vote stays restorable before purge. */
    public const MODERATION_RESTORE_WINDOW_DAYS = 90;

    /** Max ids per IN (…) list in the bulk status helpers. */
    private const BULK_CHUNK = 500;

    private string $table;

    /**
     * Config thresholds
     */
    private float $minVoteWeight;
    private float $maxVoteWeight;
    private float $defaultVoteWeight;
    private int   $decayDays;
    private float $decayMin;
    private int   $fraudMedium;
    private float $fraudFloor;
    private int   $cleanupDays;

    public function __construct() {
        $this->table             = \BCC\Trust\Core\Database\TableRegistry::votes();

        $this->minVoteWeight     = BCC_TRUST_MIN_VOTE_WEIGHT;
        $this->maxVoteWeight     = BCC_TRUST_MAX_VOTE_WEIGHT;
        $this->defaultVoteWeight = BCC_TRUST_WEIGHT_NEUTRAL;
        $this->decayDays         = BCC_TRUST_DECAY_DAYS;
        $this->decayMin          = BCC_TRUST_DECAY_MIN;
        $this->fraudMedium       = BCC_TRUST_FRAUD_MEDIUM;
        $this->fraudFloor        = BCC_TRUST_RETROACTIVE_FRAUD_FLOOR;
        $this->cleanupDays       = BCC_TRUST_CLEANUP_VOTES;
    }

    // -------------------------------------------------------------------------
    // Read methods
    // -------------------------------------------------------------------------

    /**
     * Get vote by voter, page, and category.
     * Pass $categoryId = null to match any category (legacy callers).
     *
     * @phpstan-return VoteRow|null
     */
    public function get( int $voterId, int $pageId, ?int $categoryId = null ): ?object {
        global $wpdb;

        if ( $categoryId !== null ) {
            return $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT " . self::COLUMNS . " FROM {$this->table}
                     WHERE voter_user_id = %d
                       AND page_id       = %d
                       AND category_id   = %d
                       AND status        = 1",
                    $voterId,
                    $pageId,
                    $categoryId
                )
            );
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT " . self::COLUMNS . " FROM {$this->table}
                 WHERE voter_user_id = %d
                   AND page_id       = %d
                   AND status        = 1
                 LIMIT 1",
                $voterId,
                $pageId
            )
        );
    }

    /**
     * Get vote by ID.
     *
     * @phpstan-return VoteRow|null
     */
    public function getById( int $voteId ): ?object {
        try {
            return $this->getByIdOrFail($voteId);
        } catch (RepositoryReadFailure) {
            // F-101: fail open, uncached; the next call retries.
            return null;
        }
    }

    /**
     * getById() for callers that must tell "no such vote" from "could not
     * read": a failed read THROWS. VoteFraudAnalyzer::run() needs this —
     * reading null after a DB blip ended the run as if it had succeeded,
     * so the F-107 retry never fired for exactly the case it targets.
     *
     * @phpstan-return VoteRow|null
     * @throws RepositoryReadFailure when the read did not run
     */
    public function getByIdOrFail( int $voteId ): ?object {
        $cacheKey = "vote_{$voteId}";
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        if ($cached !== false) {
            return $cached ?: null;
        }

        global $wpdb;
        // F-101: a failed read used to be cached as "no such vote" ('') for
        // CACHE_TTL. runRead() now throws before anything is cached.
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$this->table} WHERE id = %d",
            $voteId
        ), 'getById', true);
        /** @var VoteRow|null $row */
        $row = $rows[0] ?? null;

        wp_cache_set($cacheKey, $row ?: '', self::CACHE_GROUP, self::CACHE_TTL);
        return $row;
    }

    /**
     * Lock the vote row FOR UPDATE and report whether it is still active.
     *
     * IMPORTANT: uses SELECT … FOR UPDATE and therefore MUST be called from
     * inside the caller's open TransactionManager::run() closure on the
     * shared $wpdb connection; the row lock is released on that
     * transaction's COMMIT/ROLLBACK. Prevents the trust engine from
     * soft-deleting the vote between dispute-create validation and the
     * dispute INSERT.
     *
     * Bounded by the id primary key (LIMIT 1). LIMIT MUST precede FOR UPDATE
     * in MySQL — the reversed order is a syntax error that $wpdb swallows
     * (get_var → null), which made every dispute creation fail as
     * "vote_no_longer_active".
     *
     * Fail-closed (F-598 follow-up): a read that did not run THROWS, so it
     * rolls the caller's transaction back (and TransactionManager retries a
     * deadlock) instead of answering "the vote is no longer active". false
     * means only that no active vote row has that id.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function lockActiveForDispute(int $voteId): bool
    {
        // Runtime guard: SELECT … FOR UPDATE below requires an active transaction.
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new Exception(
                'VoteRepository::lockActiveForDispute() must be called inside TransactionManager::run(). '
                . 'SELECT … FOR UPDATE without a transaction will not lock correctly.'
            );
        }

        if ($voteId <= 0) {
            return false;
        }

        global $wpdb;
        $locked = self::runReadRow((string) $wpdb->prepare(
            "SELECT id FROM {$this->table} WHERE id = %d AND status = 1 LIMIT 1 FOR UPDATE",
            $voteId
        ), __FUNCTION__, true);

        return $locked !== null;
    }

    /**
     * Bulk-fetch ACTIVE (status = 1) vote rows by primary key. Used by
     * ReviewBodyHydrator to hydrate review post bodies for an entire feed
     * page in one round trip (vs N+1).
     *
     * Active only (F-88): a review whose vote was retracted (0), removed by
     * dispute (2) or removed by moderation (3) must not render in any feed.
     * A missing row here is how the feed learns to drop the item.
     *
     * Cache is intentionally bypassed — feed-page hydration is rare
     * enough that the per-vote cache (60s TTL) doesn't help, and the
     * IN-list query is already a single round trip. Bounded by the
     * feed page cap (50 items at a time).
     *
     * @param list<int> $voteIds
     * @return array<int, object> vote_id → row (active votes only)
     */
    public function findManyActiveByIds(array $voteIds): array
    {
        if ($voteIds === []) {
            return [];
        }

        // Sanitize + dedupe + bound. Defensive in case a future caller
        // passes an unbounded list.
        $ids = [];
        foreach ($voteIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = implode(',', array_keys($ids));

        global $wpdb;
        /** @var list<object>|null $rows */
        $rows = $wpdb->get_results(
            "SELECT " . self::COLUMNS . " FROM {$this->table}
              WHERE id IN ({$idList})
                AND status = 1"
        );

        $out = [];
        foreach ($rows ?: [] as $row) {
            $rowId = (int) ($row->id ?? 0);
            if ($rowId > 0) {
                $out[$rowId] = $row;
            }
        }
        return $out;
    }

    /**
     * Batch-check which of the given pages this voter has an active
     * vote on. Used by PageCardPrefetcher so the cards-list path can
     * resolve `viewer_has_reviewed` for a whole page of cards in one
     * round trip instead of N per-card `get()` calls.
     *
     * Replicates the exact predicate `get($voterId, $pageId)` uses on
     * the null-category path (voter + page + status = 1) — kept in
     * lockstep so the batch and single-card answers can never diverge.
     *
     * Bounded: the IN-list is caller-paginated (cards per_page ≤ 50);
     * DISTINCT caps the result at one row per page.
     *
     * @param list<int> $pageIds
     * @return array<int, true> Set keyed by page_id for O(1) lookup.
     */
    public function getVotedPageIdsForVoter(int $voterId, array $pageIds): array
    {
        if ($voterId <= 0 || $pageIds === []) {
            return [];
        }

        // Sanitize + dedupe — same defensive posture as findManyByIds.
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
        $idList = implode(',', array_keys($ids));

        global $wpdb;
        /** @var list<object{page_id: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT page_id FROM {$this->table}
              WHERE voter_user_id = %d
                AND page_id IN ({$idList})
                AND status = 1",
            $voterId
        ));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $pageId = (int) $row->page_id;
            if ($pageId > 0) {
                $out[$pageId] = true;
            }
        }
        return $out;
    }

    /**
     * Set the long-form `explanation` body on a single vote row.
     *
     * Per §D2 reviews this is the persistence path for the review's
     * paragraph-of-text — VoteService's castPageVote / VoteWriter
     * write the gated trust signal (vote_type + weight + reason)
     * inside a security-critical transaction, then PostsService
     * follows up with this method to attach the long-form body.
     *
     * Two-step write rationale: keeping castPageVote untouched
     * preserves its fraud / fan-in / sybil / idempotency invariants.
     * If this update fails, the vote still stands as a degraded
     * signal (a bare upvote/downvote) — recoverable from the UI.
     *
     * Returns the number of rows affected (0 = vote_id not found).
     */
    public function setExplanation(int $voteId, string $explanation): int
    {
        if ($voteId <= 0) {
            return 0;
        }

        global $wpdb;
        $rows = $wpdb->update(
            $this->table,
            ['explanation' => $explanation],
            ['id' => $voteId],
            ['%s'],
            ['%d']
        );

        // Bust the per-vote cache so subsequent getById reflects the
        // new body without waiting for the 60s TTL.
        wp_cache_delete("vote_{$voteId}", self::CACHE_GROUP);

        return is_int($rows) ? $rows : 0;
    }

    // lockForUpdate() removed — dead code. lockAllForUpdate() is the live method.

    /**
     * Acquire row-level locks on ALL active votes for a voter+page pair.
     *
     * Used by removePageVote() to lock every category row before reversing
     * score deltas. Returns an empty array when no active rows exist.
     *
     * @return object[]
     * @phpstan-return list<VoteRow>
     */
    public function lockAllForUpdate( int $voterId, int $pageId ): array {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT " . self::COLUMNS . " FROM {$this->table}
                 WHERE voter_user_id = %d
                   AND page_id       = %d
                   AND status        = 1
                 FOR UPDATE",
                $voterId,
                $pageId
            )
        ) ?: [];
    }

    /**
     * Acquire a row-level lock on a SINGLE active vote by id.
     *
     * Companion to lockAllForUpdate() for row-scoped dispute acceptance —
     * used when the dispute policy is "delete only the disputed row" rather
     * than "delete all votes by this user on this page". Returns the row as
     * a single-element array (same shape as lockAllForUpdate) or [] when
     * the row is missing / already removed.
     *
     * @return object[]
     * @phpstan-return list<VoteRow>
     */
    public function lockOneForUpdate(int $voteId): array {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT " . self::COLUMNS . " FROM {$this->table}
                 WHERE id     = %d
                   AND status = 1
                 FOR UPDATE",
                $voteId
            )
        ) ?: [];
    }

    /**
     * Count ACTIVE vote rows for a voter+page pair, OPTIONALLY excluding an id.
     *
     * Used by the row-scoped dispute-accept path to determine whether the
     * just-removed vote was this voter's LAST active vote on the page —
     * which tells scoreRepository::reverseVoteDelta whether to decrement
     * unique_voters. Counting inside the same open transaction as the
     * UPDATE is safe because the row-lock serialises concurrent writes.
     *
     * @param int $voterId
     * @param int $pageId
     * @param int $excludeVoteId   Vote id to exclude (0 to count all)
     */
    public function countActiveForVoterOnPage(int $voterId, int $pageId, int $excludeVoteId = 0): int {
        global $wpdb;

        if ($excludeVoteId > 0) {
            $sql = $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table}
                 WHERE voter_user_id = %d
                   AND page_id       = %d
                   AND status        = 1
                   AND id           <> %d",
                $voterId,
                $pageId,
                $excludeVoteId
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table}
                 WHERE voter_user_id = %d
                   AND page_id       = %d
                   AND status        = 1",
                $voterId,
                $pageId
            );
        }

        return (int) $wpdb->get_var($sql);
    }

    // -------------------------------------------------------------------------
    // Write methods
    // -------------------------------------------------------------------------

    // upsert() REMOVED — wraps its own TransactionManager::run(), which incorrectly
    // nests transactions when called from VoteWriter. All production callers use
    // upsertRaw() directly inside the VoteWriter transaction.

    /**
     * Insert or update a vote row assuming the caller already holds an open
     * database transaction. Skips data validation — callers must normalise
     * the data array before calling this method.
     *
     * Use this from VoteWriter, which wraps the entire write stage (vote +
     * score) in a single TransactionManager::run() call. Calling the standard
     * upsert() from inside an existing transaction would open a nested
     * START TRANSACTION, silently committing the outer transaction and
     * breaking atomicity with the score update.
     *
     * @param array<string, mixed> $data
     * @return array{vote_id:int,was_inserted:bool,vote_type_changed:bool,weight_changed:bool,previous_vote_type:int|null,previous_weight:float,previous_applied_weight:float}
     */
    public function upsertRaw( array $data ): array {
        // Runtime assertion: this method's FOR UPDATE lock is only
        // meaningful inside an outer transaction. In autocommit mode the
        // row lock releases immediately, re-opening the double-insert
        // race the method's docblock warns about. The in-file comment at
        // line 362 is the only prior enforcement; this guard is the
        // belt-and-braces.
        if ( ! \BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__) ) {
            throw new \LogicException(
                'VoteRepository::upsertRaw() must be called inside TransactionManager::run(). '
                . 'Its FOR UPDATE lock is a no-op under autocommit.'
            );
        }

        if ( empty( $data['voter_user_id'] ) || empty( $data['page_id'] ) || ! isset( $data['vote_type'] ) ) {
            throw new Exception( 'Missing required vote data' );
        }

        if ( ! in_array( (int) $data['vote_type'], [ 1, -1 ], true ) ) {
            throw new Exception( 'Invalid vote type. Must be 1 or -1' );
        }

        $now      = current_time( 'mysql' );
        $voteData = $this->normaliseVoteData( $data );

        return $this->executeUpsert( $voteData, $now );
    }

    /**
     * Soft-delete a vote row (sets status = 0) and ERASE the review text
     * that was written on it.
     *
     * This is the member's own removal of their review. The row stays (its
     * score reversal and audit trail point at it), but `explanation`, the
     * member's written text, is set to NULL in the SAME UPDATE, so the
     * status change and the erasure commit or roll back together. Nothing
     * else needs to run to make the text go: every reader of the text
     * already skips a row whose status is not 1, and this makes the
     * stored value match what they show.
     *
     * `reason` is left alone. It holds a fixed system code or NULL, never
     * text a member typed.
     *
     * The staff removal path (VoteRemovalService, status 3) and the dispute
     * paths (status 2) are separate methods and keep the text.
     *
     * Edge recalculation and stats updates are intentionally NOT performed
     * here. The caller (VoteService::removePageVote) dispatches async jobs via
     * VoteJobDispatcher::dispatchRemoval() after the transaction commits.
     *
     * @throws RepositoryException on database failure
     */
    public function delete( int $voterId, int $pageId ): void {
        global $wpdb;

        // Collect affected vote ids BEFORE the UPDATE so we can bust the
        // per-row cache; otherwise getById() returns stale status=1 rows
        // until CACHE_TTL expires.
        $affectedIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->table}
              WHERE voter_user_id = %d AND page_id = %d AND status = 1",
            $voterId,
            $pageId
        ));

        // CRITICAL: scope UPDATE to status=1 so dispute-removed rows (status=2)
        // are not silently reverted to status=0 and their audit trail lost.
        $result = $wpdb->update(
            $this->table,
            [
                'status'      => 0,
                'explanation' => null,
                'updated_at'  => current_time( 'mysql' ),
            ],
            [
                'voter_user_id' => $voterId,
                'page_id'       => $pageId,
                'status'        => 1,
            ],
            [ '%d', '%s', '%s' ],
            [ '%d', '%d', '%d' ]
        );

        if ( $result === false ) {
            throw new RepositoryException( 'VoteRepository::delete failed: ' . $wpdb->last_error );
        }

        foreach ($affectedIds as $id) {
            $this->bustVoteCache((int) $id);
        }
    }

    /**
     * Soft-delete a vote as removed by dispute (sets status = 2).
     *
     * Uses a distinct status from regular soft-delete (status = 0) so that
     * dispute-removed votes can be identified and reversed independently.
     *   status 0 = user/admin removed
     *   status 1 = active
     *   status 2 = removed by dispute
     *
     * @throws RepositoryException on database failure
     */
    public function deleteByDispute( int $voterId, int $pageId ): void {
        global $wpdb;

        // Audit MED-3: require caller to own a run() transaction.  The
        // adjudicator must wrap delete + score reversal atomically; a
        // crash between the two leaves vote-count in the read model out
        // of sync with the scored state until the next recalc cron tick.
        if ( ! \BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__) ) {
            throw new \LogicException(
                'VoteRepository::deleteByDispute must be called inside TransactionManager::run()'
            );
        }

        // Collect affected ids first so we can bust their per-row cache
        // after the UPDATE (getById() would otherwise return status=1 rows
        // for up to CACHE_TTL, misleading the dispute adjudicator).
        $affectedIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->table}
              WHERE voter_user_id = %d AND page_id = %d AND status = 1",
            $voterId,
            $pageId
        ));

        $result = $wpdb->update(
            $this->table,
            [
                'status'     => 2,
                'updated_at' => current_time( 'mysql' ),
            ],
            [
                'voter_user_id' => $voterId,
                'page_id'       => $pageId,
                'status'        => 1,
            ],
            [ '%d', '%s' ],
            [ '%d', '%d', '%d' ]
        );

        if ( $result === false ) {
            throw new RepositoryException( 'VoteRepository::deleteByDispute failed: ' . $wpdb->last_error );
        }

        foreach ($affectedIds as $id) {
            $this->bustVoteCache((int) $id);
        }
    }

    /**
     * Soft-delete a SINGLE vote row as removed by dispute (status = 2).
     *
     * Companion to deleteByDispute() for row-scoped dispute acceptance.
     * Used when the dispute policy is "only the specific disputed vote row
     * is removed" — other active votes by the same voter on the same page
     * (different categories) are preserved.
     *
     * Returns the number of rows updated (0 or 1). A 0 return means the
     * row was already removed or never existed as status=1 — callers should
     * treat it as a race / idempotent no-op, not an error.
     *
     * @throws RepositoryException on database failure
     */
    public function deleteOneByDispute(int $voteId): int {
        global $wpdb;

        // Audit MED-3: require caller to own a run() transaction (same
        // reason as deleteByDispute).
        if ( ! \BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__) ) {
            throw new \LogicException(
                'VoteRepository::deleteOneByDispute must be called inside TransactionManager::run()'
            );
        }

        $result = $wpdb->update(
            $this->table,
            [
                'status'     => 2,
                'updated_at' => current_time( 'mysql' ),
            ],
            [
                'id'     => $voteId,
                'status' => 1,
            ],
            [ '%d', '%s' ],
            [ '%d', '%d' ]
        );

        if ( $result === false ) {
            throw new RepositoryException( 'VoteRepository::deleteOneByDispute failed: ' . $wpdb->last_error );
        }

        if ( $result > 0 ) {
            $this->bustVoteCache( $voteId );
        }

        return (int) $result;
    }

    // -------------------------------------------------------------------------
    // Query methods
    // -------------------------------------------------------------------------

    /**
     * Count active votes for a page.
     *
     * @param int $pageId
     */
    public function countActiveForPage( int $pageId ): int {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                // Moderation-hidden reviews do not count (user decision; see
                // hiddenReviewExclusion()).
                "SELECT COUNT(*) FROM {$this->table} v
                  WHERE v.page_id = %d AND v.status = 1
                    AND " . $this->hiddenReviewExclusion('v'),
                $pageId
            )
        );
    }

    /**
     * Get all active votes for a page.
     *
     * @return object[]
     * @phpstan-return list<object{
     *   id: int|numeric-string,
     *   voter_user_id: int|numeric-string,
     *   page_id: int|numeric-string,
     *   category_id: int|numeric-string,
     *   vote_type: int|numeric-string,
     *   weight: float|numeric-string,
     *   fraud_score_at_vote: int|numeric-string|null,
     *   vesting_stage: int|numeric-string,
     *   vesting_started_at: string|null,
     *   reason: string|null,
     *   status: int|numeric-string,
     *   created_at: string,
     *   voter_name: string|null,
     *   fraud_score: int|numeric-string|null,
     *   risk_level: string|null,
     *   automation_score: int|numeric-string|null,
     *   voter_is_verified: int|numeric-string|null,
     *   voter_behavior_score: int|numeric-string|null,
     *   voter_trust_rank: float|numeric-string|null,
     *   voter_reputation_tier: string|null
     * }>
     */
    public function getAllForPage( int $pageId, int $limit = 500, int $offset = 0 ): array {
        global $wpdb;

        // Architecture A: the voter's tier lives on their self-page score row
        // (page_id = ID_BASE + voter_user_id, category_id = 0), not the retired
        // bcc_trust_reputation table.
        $scoreTable = \BCC\Trust\Core\Database\TableRegistry::scores();
        $idBase     = \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT v.id, v.voter_user_id, v.page_id, v.category_id,
                        v.vote_type, v.weight, v.fraud_score_at_vote,
                        v.vesting_stage, v.vesting_started_at, v.reason,
                        v.status, v.created_at,
                        u.display_name as voter_name,
                        ui.fraud_score, ui.risk_level, ui.automation_score,
                        ui.is_verified as voter_is_verified,
                        ui.behavior_score as voter_behavior_score,
                        ui.trust_rank as voter_trust_rank,
                        r.reputation_tier as voter_reputation_tier
                 FROM {$this->table} v
                 LEFT JOIN {$wpdb->users} u  ON v.voter_user_id = u.ID
                 LEFT JOIN " . \BCC\Trust\Core\Database\TableRegistry::userInfo() . " ui ON v.voter_user_id = ui.user_id
                 LEFT JOIN {$scoreTable} r ON r.page_id = ({$idBase} + v.voter_user_id) AND r.category_id = 0
                 WHERE v.page_id = %d
                   AND v.status  = 1
                 ORDER BY v.created_at DESC
                 LIMIT %d OFFSET %d",
                $pageId,
                $limit,
                $offset
            )
        );
    }

    /**
     * Aggregate vote scores for a page using SQL.
     *
     * Computes positive_score, negative_score, vote_count, unique_voters,
     * and last_vote_at in a single query — no per-row PHP loop required.
     *
     * The effective weight per vote is:
     *   stored_weight × retroactive_fraud_discount × time_decay
     *
     * Fraud discount mirrors FraudDiscountCalculator::retroactiveFactor():
     *   - No discount if current fraud_score <= FRAUD_MEDIUM
     *   - Otherwise: incremental discount = current_factor / original_factor
     *     where factor = GREATEST(BCC_TRUST_RETROACTIVE_FRAUD_FLOOR, 1 - fraud_score / 100)
     *   - Only applied when fraud has INCREASED since vote time
     *
     * Time decay mirrors VoteRepository::applyTimeDecay():
     *   - Linear decay over decayDays, floored at decayMin
     *   - Uses TIMESTAMPDIFF(SECOND, …) / 86400 for fractional days
     *
     * @param int $pageId  Page to aggregate votes for.
     * @return object      Always returns a row with positive_score, negative_score,
     *                     vote_count, unique_voters, mature_unique_voters,
     *                     last_vote_at. vote_count = 0 when no active votes exist.
     *                     mature_unique_voters counts only voters whose
     *                     wp_users.user_registered is at least
     *                     bcc_trust_confidence_min_voter_age_days old (default 7).
     *                     Used by calculateConfidenceScore's diversity term so
     *                     24-hour-old sockpuppets cannot inflate confidence tier.
     * @throws RepositoryReadFailure when the read did not run. Never
     *                     returns a zero row for a failed read: the
     *                     recalc would save it as the page's score.
     *
     * @phpstan-return VoteAggregateRow
     */
    /*
     * ── Why this query carries no embedded SQL comments ──
     *
     * Everything below used to be documented INSIDE the string handed to
     * $wpdb->prepare(). Two independent WordPress behaviours turned that prose
     * into a silent outage, and both are invisible in code review:
     *
     *  1. prepare() counts placeholders TEXTUALLY. A documented constant
     *     written as "Floor (%f) = …" counted as a 14th placeholder against 13
     *     arguments, so prepare() reported _doing_it_wrong and returned an
     *     empty string.
     *
     *  2. wpdb::query() calls get_table_from_query(), which regex-matches the
     *     first "FROM <word>". A comment reading "…are excluded from the
     *     mature_unique_voters count…" made it resolve the table name as
     *     "the". check_safe_collation() then failed and the query was rejected
     *     with "Could not perform query because it contains invalid data".
     *
     * Either one alone yielded an empty result, which an `if (!$result)` guard
     * used to convert into a zero row — indistinguishable from "this page has
     * no votes". A failed read now throws (runRead, fail-closed), but the
     * query would still never run, so keep the SQL prose-free; document it
     * here instead.
     *
     * ── voter maturity (confidence-diversity term) ──
     * Fresh accounts (age < N days) are left out of the mature_unique_voters
     * distinct count. user_registered is WordPress core's UTC column (it was
     * documented here as site-local and compared with the DB session's NOW()),
     * so its cutoff is bound from gmdate() (F-87 L3).
     *
     * ── vesting-aware weight ──
     * Sums vested_weight — the value VoteWriter applied to the score,
     * including any velocity-cap clamp written back by correctWeight().
     * There is deliberately NO fallback to the raw `weight` column: the old
     * COALESCE(NULLIF(vested_weight, 0), weight) treated 0 as "unset", so a
     * vote the velocity cap had FULLY blocked (vested_weight = 0) re-entered
     * every recalc at its raw, unvested weight and undid the cap (F-80).
     * Every vote row is written through VoteWriter, which always sets
     * vested_weight; production had zero legacy rows relying on the fallback
     * when it was removed (measured 2026-11-10).
     *
     * ── moderation-hidden reviews ──
     * A review whose feed activity is moderation-hidden does not count while
     * it is hidden, and counts again once restored (user decision). Same
     * predicate as the review list reads (hiddenReviewExclusion(), F-55).
     * Hide / restore re-trigger this recalculation for the page via
     * ReviewVisibilityScoreSync.
     *
     * ── retroactive fraud discount ──
     * SAFETY CONTRACT: the SQL implements a simplified fraud_score-only model.
     * The full multi-signal logic (automation, device, behaviour,
     * multi-account) lives only in PHP — see FraudDiscountCalculator::compute().
     * To keep both paths aligned, ALL fraud signals MUST ultimately update
     * user_info.fraud_score. A signal that penalises in PHP without flowing
     * into fraud_score leaves historical votes under-discounted on recalc.
     * The GREATEST() floor is BCC_TRUST_RETROACTIVE_FRAUD_FLOOR and must match
     * the PHP constant.
     * @see FraudDiscountCalculator::retroactiveFactor() — PHP equivalent
     *
     * ── time decay ──
     * The final CASE applies the linear decay described in the docblock above.
     * Vote age is measured from a bound site-local "now" — created_at's frame —
     * not UTC_TIMESTAMP(), which is off by the site's UTC offset (F-87 L3).
     *
     * Guarded by tests/Unit/PreparedSqlCommentPlaceholderTest.php.
     */
    public function getVoteAggregatesForPage( int $pageId ): object {
        global $wpdb;

        $userInfoTable = \BCC\Trust\Core\Database\TableRegistry::userInfo();
        $fraudMedium   = $this->fraudMedium;
        $fraudFloor    = $this->fraudFloor;
        $decayDays     = $this->decayDays;
        $decayMin      = $this->decayMin;
        $nowLocal      = SiteClock::now();

        /** @var int $minVoterAgeDays */
        $minVoterAgeDays = (int) apply_filters('bcc_trust_confidence_min_voter_age_days', 7);
        if ($minVoterAgeDays < 0) {
            $minVoterAgeDays = 0;
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $wpdb->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN d.vote_type > 0  THEN d.eff_weight ELSE 0 END), 0) AS positive_score,
                COALESCE(SUM(CASE WHEN d.vote_type <= 0 THEN d.eff_weight ELSE 0 END), 0) AS negative_score,
                COUNT(*)                   AS vote_count,
                COUNT(DISTINCT d.voter_id) AS unique_voters,
                COUNT(DISTINCT CASE WHEN d.is_mature = 1 THEN d.voter_id END) AS mature_unique_voters,
                MAX(d.created_at)          AS last_vote_at
             FROM (
                SELECT
                    v.vote_type,
                    v.voter_user_id AS voter_id,
                    v.created_at,
                    CASE
                        WHEN u.user_registered IS NOT NULL
                         AND u.user_registered <= %s
                          THEN 1
                        ELSE 0
                    END AS is_mature,
                    v.vested_weight
                    * CASE
                        WHEN COALESCE(ui.fraud_score, 0) <= %d
                          THEN 1.0
                        WHEN GREATEST(%f, 1.0 - COALESCE(ui.fraud_score, 0) / 100.0)
                             >= IF(COALESCE(v.fraud_score_at_vote, 0) > %d,
                                   GREATEST(%f, 1.0 - COALESCE(v.fraud_score_at_vote, 0) / 100.0),
                                   1.0)
                          THEN 1.0
                        ELSE GREATEST(%f, 1.0 - COALESCE(ui.fraud_score, 0) / 100.0)
                             / IF(COALESCE(v.fraud_score_at_vote, 0) > %d,
                                  GREATEST(%f, 1.0 - COALESCE(v.fraud_score_at_vote, 0) / 100.0),
                                  1.0)
                      END
                    * CASE
                        WHEN TIMESTAMPDIFF(SECOND, v.created_at, %s) / 86400.0 > %d
                          THEN %f
                        ELSE GREATEST(%f, 1.0 - TIMESTAMPDIFF(SECOND, v.created_at, %s) / (86400.0 * %d))
                      END
                    AS eff_weight
                FROM {$this->table} v
                LEFT JOIN {$userInfoTable} ui ON v.voter_user_id = ui.user_id
                LEFT JOIN {$wpdb->users} u ON v.voter_user_id = u.ID
                WHERE v.page_id = %d
                  AND v.status  = 1
                  AND " . $this->hiddenReviewExclusion('v') . "
             ) d",
            gmdate('Y-m-d H:i:s', time() - $minVoterAgeDays * 86400), // maturity: user_registered (UTC) cutoff
            $fraudMedium,   // fraud: current <= threshold → no discount
            $fraudFloor,    // fraud: GREATEST floor (current factor)
            $fraudMedium,   // fraud: original > threshold (>= branch)
            $fraudFloor,    // fraud: GREATEST floor (original factor, >= branch)
            $fraudFloor,    // fraud: GREATEST floor (current factor, ELSE branch)
            $fraudMedium,   // fraud: original > threshold (ELSE branch)
            $fraudFloor,    // fraud: GREATEST floor (original factor, ELSE branch)
            $nowLocal,      // decay: vote age measured to site-local now
            $decayDays,     // decay: beyond threshold → min
            $decayMin,      // decay: min factor (beyond threshold)
            $decayMin,      // decay: GREATEST floor
            $nowLocal,      // decay: vote age measured to site-local now
            $decayDays,     // decay: divisor for linear interpolation
            $pageId         // WHERE page_id
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // FAIL-CLOSED. This read feeds recalculateScore(), which SAVES what
        // it returns. The old get_row() + `if (!$result)` turned a failed
        // read (lock-wait timeout, dropped connection, a refused prepare())
        // into an all-zero row, and the recalc then wrote positive = negative
        // = 0 over the page's real score and cleared its recalc flag. A
        // failed read now throws RepositoryReadFailure: the recalc
        // transaction rolls back, the stored score stays, and the caller
        // re-flags the page. runRead() also catches wpdb's early-return
        // failures that leave last_error empty (see GuardsReadFailures).
        $rows = self::runRead((string) $sql, __FUNCTION__, true);

        // An aggregate with no GROUP BY yields exactly one row, even over
        // zero votes. No row means the result is not this query's.
        if (!isset($rows[0])) {
            throw new RepositoryReadFailure(static::class, __FUNCTION__, 'aggregate returned no row');
        }

        /** @var VoteAggregateRow $result */
        $result = $rows[0];

        return $result;
    }

    /**
     * Get votes by voter.
     *
     * @return object[]
     * @phpstan-return list<VoteByVoterRow>
     */
    public function getByVoter( int $voterId, int $limit = 20 ): array {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT v.id, v.voter_user_id, v.page_id, v.category_id, v.vote_type, v.weight, v.vested_weight, v.fraud_score_at_vote, v.vesting_stage, v.vesting_started_at, v.fully_vested_at, v.weight_corrected_at, v.reason, v.explanation, v.status, v.ip_address, v.created_at, v.updated_at, p.post_title as page_title,
                        s.total_score as page_score,
                        s.reputation_tier as page_tier
                 FROM {$this->table} v
                 LEFT JOIN {$wpdb->posts} p ON v.page_id = p.ID
                 LEFT JOIN " . \BCC\Trust\Core\Database\TableRegistry::scores() . " s ON v.page_id = s.page_id
                 WHERE v.voter_user_id = %d
                   AND v.status        = 1
                 ORDER BY v.created_at DESC
                 LIMIT %d",
                $voterId,
                $limit
            )
        );
    }

    /**
     * Paginated review list for the §V1.5 /users/:handle/reviews tab.
     *
     * Joins post_name + post_type so the service can compose `subject_handle`
     * + `scope_label` without a follow-up query per row. `explanation`
     * carries the long-form review body when present (reviews are the
     * §D2 long-form variant of votes — bare votes leave it empty).
     *
     * @param list<int> $excludePageIds pages whose reviews this read leaves
     *        out (F-528: the secret pages the viewer may not see); pass the
     *        same list to {@see countReviewsByVoter()} so the total agrees
     * @return list<object{
     *   id: int|numeric-string,
     *   page_id: int|numeric-string,
     *   vote_type: int|numeric-string,
     *   explanation: string|null,
     *   reason: string|null,
     *   created_at: string,
     *   page_title: string|null,
     *   page_name: string|null,
     *   page_type: string|null
     * }>
     */
    public function findByVoterPaginated(int $voterId, int $limit, int $offset, array $excludePageIds = []): array
    {
        if ($voterId <= 0) {
            return [];
        }
        global $wpdb;

        $exclude = self::positiveIds($excludePageIds);
        $notIn   = $exclude === []
            ? ''
            : ' AND v.page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT v.id,
                        v.page_id,
                        v.vote_type,
                        v.explanation,
                        v.reason,
                        v.created_at,
                        p.post_title AS page_title,
                        p.post_name  AS page_name,
                        p.post_type  AS page_type
                 FROM {$this->table} v
                 LEFT JOIN {$wpdb->posts} p ON v.page_id = p.ID
                 WHERE v.voter_user_id = %d
                   AND v.status        = 1
                   AND " . $this->hiddenReviewExclusion('v') . $notIn . "
                 ORDER BY v.created_at DESC
                 LIMIT %d OFFSET %d",
                ...[$voterId, ...$exclude, $limit, $offset]
            )
        );

        /** @var list<object{
         *   id: int|numeric-string,
         *   page_id: int|numeric-string,
         *   vote_type: int|numeric-string,
         *   explanation: string|null,
         *   reason: string|null,
         *   created_at: string,
         *   page_title: string|null,
         *   page_name: string|null,
         *   page_type: string|null
         * }> $rows
         */
        return $rows ?: [];
    }

    /**
     * Page-side counterpart to {@see findByVoterPaginated()} — paginated
     * list of active reviews whose subject is the given page. Used by
     * `/entities/{kind}/{id}/reviews` to power the Reviews tab on
     * entity profiles.
     *
     * No JOIN here — the service hydrates each voter via the shared
     * `MemberSummaryPrefetcher` + `UserViewService::getSummary` so the
     * caller can render a full MemberSummary card per row instead of
     * a flat `voter_login` string.
     *
     * @return list<object{
     *   id: int|numeric-string,
     *   voter_user_id: int|numeric-string,
     *   vote_type: int|numeric-string,
     *   explanation: string|null,
     *   reason: string|null,
     *   created_at: string
     * }>
     */
    public function findByPageIdPaginated(int $pageId, int $limit, int $offset): array
    {
        if ($pageId <= 0) {
            return [];
        }
        $limit  = max(1, min(100, $limit));
        $offset = max(0, $offset);

        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id,
                        voter_user_id,
                        vote_type,
                        explanation,
                        reason,
                        created_at
                 FROM {$this->table} v
                 WHERE v.page_id = %d
                   AND v.status  = 1
                   AND " . $this->hiddenReviewExclusion('v') . "
                 ORDER BY v.created_at DESC
                 LIMIT %d OFFSET %d",
                $pageId,
                $limit,
                $offset
            )
        );

        /** @var list<object{
         *   id: int|numeric-string,
         *   voter_user_id: int|numeric-string,
         *   vote_type: int|numeric-string,
         *   explanation: string|null,
         *   reason: string|null,
         *   created_at: string
         * }> $rows
         */
        return $rows ?: [];
    }

    /**
     * Hard row ceiling for {@see listRecentActiveReviews()}. The gates
     * applied downstream drop rows, so the ledger over-reads to fill a
     * page of 8 — but it over-reads by a BOUNDED amount. A week of
     * reviews across every page is the only read in this class with no
     * page and no voter to narrow it, so it gets an explicit fence.
     */
    public const RECENT_WINDOW_MAX_ROWS = 200;

    /**
     * ACTIVE, non-moderation-hidden reviews cast since $sinceMysqlUtc,
     * newest first — the floor ledger's review events (A2, 2026-12-02).
     *
     * ⚠ NO `explanation` AND NO `reason`. The ledger carries a verb, a
     * grade and two names; it never carries review text. Projecting a
     * column the response cannot hold is how it would start to leak, so
     * the projection is the narrowest that answers the question.
     *
     * ⚠ THIS READER APPLIES NO PRIVACY. It is deliberately the raw
     * candidate set: every gate (suspension, F-02, shadow-limiting, the
     * actor's F-341 Reviews switch, the target page) is composed in ONE
     * place, {@see \BCC\Trust\Core\Services\FloorLedgerService::gate()},
     * because a filter split between the SQL and the service is how half
     * of it comes to be forgotten. The one exception is below, and it is
     * an exception because the predicate already exists.
     *
     * ⚠ `hiddenReviewExclusion('v')` is REUSED, not restated: it is the
     * same predicate the page's own Reviews tab applies, and it is public
     * precisely so a second reader cannot grow a parallel one (§11). A
     * moderation-hidden review is therefore absent here exactly where it
     * is absent there — and the predicate keeps itself on an UNREADABLE
     * existence probe, so an unknown never counts as "nothing hidden".
     *
     * ⚠ FAIL-CLOSED: runRead() THROWS when the read did not run, so an
     * unreadable votes table cannot be mistaken for a quiet week. A
     * prepare() that produced nothing becomes '' and throws the same way.
     *
     * @param string $sinceMysqlLocal SITE-LOCAL DATETIME, from
     *        {@see SiteClock::secondsAgo()}. ⚠ NOT UTC: `created_at` on this
     *        table is written with SiteClock::now() (F-87 L3), so a gmdate()
     *        boundary would silently shift the window by the site offset.
     * @return list<object{
     *   id: int|numeric-string,
     *   voter_user_id: int|numeric-string,
     *   page_id: int|numeric-string,
     *   vote_type: int|numeric-string,
     *   created_at: string
     * }>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function listRecentActiveReviews(string $sinceMysqlLocal, int $limit): array
    {
        if ($sinceMysqlLocal === '') {
            return [];
        }
        $limit = max(1, min(self::RECENT_WINDOW_MAX_ROWS, $limit));

        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT v.id,
                    v.voter_user_id,
                    v.page_id,
                    v.vote_type,
                    v.created_at
               FROM {$this->table} v
              WHERE v.status = 1
                AND v.created_at >= %s
                AND " . $this->hiddenReviewExclusion('v') . "
              ORDER BY v.created_at DESC, v.id DESC
              LIMIT %d",
            $sinceMysqlLocal,
            $limit
        );

        /** @var list<object{
         *   id: int|numeric-string,
         *   voter_user_id: int|numeric-string,
         *   page_id: int|numeric-string,
         *   vote_type: int|numeric-string,
         *   created_at: string
         * }> $rows
         */
        $rows = self::runRead((string) $sql, __FUNCTION__, true);

        return $rows;
    }

    /**
     * Count total active votes whose subject is the given page. Pair
     * to {@see findByPageIdPaginated()} for `pagination.total`.
     */
    public function countByPageId(int $pageId): int
    {
        if ($pageId <= 0) {
            return 0;
        }
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} v
             WHERE v.page_id = %d
               AND v.status  = 1
               AND " . $this->hiddenReviewExclusion('v'),
            $pageId
        ));
    }

    /**
     * Count of the reviews a member wrote that their profile's Reviews
     * list SHOWS: active, and not moderation-hidden (F-55). The paired
     * count for {@see findByVoterPaginated()}.
     *
     * ⚠ Deliberately NOT a change to {@see countByVoter()}: that count
     * feeds vote weight, quests and profile stats, where whether a hidden
     * review should still count is an open product question (scoring is
     * out of F-55's scope).
     *
     * @param list<int> $excludePageIds as {@see findByVoterPaginated()}
     */
    public function countReviewsByVoter(int $voterId, array $excludePageIds = []): int
    {
        if ($voterId <= 0) {
            return 0;
        }
        global $wpdb;

        $exclude = self::positiveIds($excludePageIds);
        $notIn   = $exclude === []
            ? ''
            : ' AND v.page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} v
             WHERE v.voter_user_id = %d
               AND v.status        = 1
               AND " . $this->hiddenReviewExclusion('v') . $notIn,
            ...[$voterId, ...$exclude]
        ));
    }

    /**
     * The SECRET pages this member has an active review of, each once
     * (F-528). bcc-core's shared rule decides what is secret
     * (PeepSoPagePrivacy::notSecretSql()), so this agrees with
     * PageAccess. A member self-page has no post and is never returned.
     *
     * The member's Reviews list passes these through
     * PageAccess::hiddenAmong() for a viewer other than the member, and
     * leaves the ones that viewer may not see out of its rows and total.
     * Only secret pages are read, so the list stays small for every member.
     *
     * ⚠ FAILS CLOSED: a read that did not run, or a member with more than
     * PageAccess::HIDDEN_LIST_CAP secret pages, THROWS, and the list
     * answers 503. An empty answer would show every review.
     *
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    public function findSecretPageIdsReviewedBy(int $voterId): array
    {
        return $this->secretPageIdsReviewedBy([$voterId], __FUNCTION__);
    }

    /**
     * The SECRET pages ANY of these members has an active review of, each
     * once (F-571): findSecretPageIdsReviewedBy() for a whole list of member
     * cards, in one read. The cards' reviews_written counts pass these
     * through ONE PageAccess::hiddenAmong() for the viewer and leave the
     * hidden ones out (countByVoters()), as the member's own Reviews list
     * does (MemberSummaryPrefetcher::contentCountsFor()).
     *
     * ⚠ FAILS CLOSED: a read that did not run THROWS, and so does a list
     * whose members together reviewed more than PageAccess::HIDDEN_LIST_CAP
     * secret pages (logged and counted). The cap is the LIST's, so a list
     * costs at most as many page checks as one member's tab.
     *
     * @param list<int> $voterIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    public function findSecretPageIdsReviewedByAny(array $voterIds): array
    {
        return $this->secretPageIdsReviewedBy($voterIds, __FUNCTION__);
    }

    /**
     * The one read behind both secret-page methods above.
     *
     * @param array<mixed> $voterIds
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run, or over the cap
     */
    private function secretPageIdsReviewedBy(array $voterIds, string $method): array
    {
        $ids = self::positiveIds($voterIds);
        if ($ids === []) {
            return [];
        }
        global $wpdb;

        $notSecret = \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('v.page_id');
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT DISTINCT v.page_id
               FROM {$this->table} v
              WHERE v.voter_user_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ")
                AND v.status        = 1
                AND NOT ({$notSecret})
              LIMIT %d",
            ...[...$ids, \BCC\Trust\Core\Support\PageAccess::HIDDEN_LIST_CAP + 1]
        ), $method, true);

        if (count($rows) > \BCC\Trust\Core\Support\PageAccess::HIDDEN_LIST_CAP) {
            \BCC\Trust\Core\Support\PageAccess::refuseOverCap(self::class, $method, ...$ids);
        }

        return self::positiveIds(array_map(
            static fn (object $row): int => (int) ($row->page_id ?? 0),
            $rows
        ));
    }

    /**
     * F-55 — SQL predicate excluding reviews whose FEED ACTIVITY is
     * moderation-hidden, for the review LIST reads only.
     *
     * A review is a votes row. Its feed activity (ActivityStreamWriter::
     * handleReviewPublished) points act_external_id at a backing wp_post
     * whose meta is `_bcc_activity_module = 'review'` and
     * `_bcc_activity_sidecar_id = <vote id>`. Moderation (admin hide,
     * auto-hide, undo-of-restore: every writer of bcc_hidden_activities)
     * hides that ACTIVITY, so a list that reads the votes table directly
     * kept showing the hidden review. Excluding in SQL keeps COUNT and
     * LIMIT/OFFSET consistent; a PHP post-filter would not.
     *
     * - Driven from the (small) hidden table; every join is on an indexed
     *   key (act_id, post_id).
     * - The sidecar id is compared NUMERICALLY: a string compare of the
     *   LONGTEXT meta_value against CAST(id AS CHAR) can raise an
     *   illegal-mix-of-collations error on MySQL 8.
     * - Without PeepSo's activities table there are no review activities
     *   to hide, and the join would error, so the predicate is a no-op.
     *   ⚠ ONLY when a table is CONFIRMED missing. When the existence probe
     *   cannot be trusted, the exclusion is still emitted, so no read or
     *   recalc built on it counts a hidden review on an unknown. The
     *   statement itself then proves the tables: exact when they exist.
     *   When they really are missing it fails, and each read's own failure
     *   handling takes over: the recalc's runRead() throws before anything
     *   is saved, and an edge recalc throws before it writes.
     *   Rationale: M7 (private tracker).
     *
     * PUBLIC so the scoring follow-up (a moderation-hidden review stops
     * counting toward scores and tallies while hidden; user decision) can
     * reuse exactly this predicate instead of growing a parallel one (§11).
     * It is single-purpose: give it the votes-table alias, AND it into a
     * WHERE clause.
     *
     * @param string $alias the votes-table alias in the calling query
     */
    public function hiddenReviewExclusion(string $alias): string
    {
        global $wpdb;
        $activities = $wpdb->prefix . 'peepso_activities';
        $hidden     = \BCC\Trust\Core\Database\TableRegistry::hiddenActivities();
        // `=== false`, never `!`: null (unknown) must keep the exclusion.
        if (\BCC\Trust\Core\Database\TableRegistry::existsOrUnknown($activities) === false
            || \BCC\Trust\Core\Database\TableRegistry::existsOrUnknown($hidden) === false) {
            return '1 = 1';
        }

        return "NOT EXISTS (
                    SELECT 1
                      FROM {$hidden} h
                      INNER JOIN {$activities} a ON a.act_id = h.act_id
                      INNER JOIN {$wpdb->postmeta} pm_mod
                              ON pm_mod.post_id = a.act_external_id
                             AND pm_mod.meta_key = '_bcc_activity_module'
                             AND pm_mod.meta_value = 'review'
                      INNER JOIN {$wpdb->postmeta} pm_sc
                              ON pm_sc.post_id = a.act_external_id
                             AND pm_sc.meta_key = '_bcc_activity_sidecar_id'
                     WHERE CAST(pm_sc.meta_value AS UNSIGNED) = {$alias}.id
                )";
    }

    /**
     * A downvote that counts now: active, and not hidden by staff. AND it
     * into a WHERE clause; `$alias` is the votes table's alias there.
     */
    private function countingDownvote(string $alias): string
    {
        return "{$alias}.status = 1 AND {$alias}.vote_type < 0 AND " . $this->hiddenReviewExclusion($alias);
    }

    /**
     * How many downvotes disputableForPage() has for this page.
     *
     * @throws RepositoryReadFailure
     */
    public function countDisputableForPage(int $pageId): int
    {
        global $wpdb;

        return (int) self::runReadVar((string) $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} v
              WHERE v.page_id = %d AND " . $this->countingDownvote('v'),
            $pageId
        ), __FUNCTION__, true);
    }

    /**
     * The downvotes the owner of a page may choose from to open a dispute,
     * newest first.
     *
     * @return list<array{id: int, voter_user_id: int, weight: float, reason: string, created_at: string|null}>
     * @throws RepositoryReadFailure
     */
    public function disputableForPage(int $pageId, int $limit, int $offset): array
    {
        global $wpdb;

        /** @var list<object{id: numeric-string, voter_user_id: numeric-string, weight: numeric-string, reason: string|null, created_at: string|null}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT v.id, v.voter_user_id, v.weight, v.reason, v.created_at FROM {$this->table} v
              WHERE v.page_id = %d AND " . $this->countingDownvote('v') . '
              ORDER BY v.created_at DESC, v.id DESC
              LIMIT %d OFFSET %d',
            $pageId,
            $limit,
            $offset
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): array => [
            'id'            => (int) $row->id,
            'voter_user_id' => (int) $row->voter_user_id,
            'weight'        => (float) $row->weight,
            'reason'        => (string) $row->reason,
            'created_at'    => $row->created_at,
        ], $rows);
    }

    /**
     * Has staff hidden this review now? Ask only about a vote that exists.
     *
     * @throws RepositoryReadFailure also when there is no such vote
     */
    public function isReviewHidden(int $voteId): bool
    {
        global $wpdb;

        $shown = self::runReadVar((string) $wpdb->prepare(
            'SELECT CASE WHEN ' . $this->hiddenReviewExclusion('v') . " THEN 1 ELSE 0 END AS shown
               FROM {$this->table} v
              WHERE v.id = %d
              LIMIT 1",
            $voteId
        ), __FUNCTION__, true);
        if ($shown === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'there is no such vote');
        }

        return (int) $shown === 0;
    }

    /**
     * The text of a downvote that is on the page now, or null when there is
     * none: taken back, changed, removed, or hidden by staff. `text` is null
     * for a downvote without words. As a review is shown: the long text, else
     * the short reason.
     *
     * @return array{text: string|null}|null
     * @throws RepositoryReadFailure
     */
    public function shownDownvoteText(int $voteId): ?array
    {
        global $wpdb;

        $row = self::runReadRow((string) $wpdb->prepare(
            "SELECT v.explanation, v.reason FROM {$this->table} v
              WHERE v.id = %d AND " . $this->countingDownvote('v') . '
              LIMIT 1',
            $voteId
        ), __FUNCTION__, true);
        if ($row === null) {
            return null;
        }

        $text = trim((string) ($row->explanation ?? ''));
        if ($text === '') {
            $text = trim((string) ($row->reason ?? ''));
        }

        return ['text' => $text !== '' ? $text : null];
    }

    /**
     * The review vote behind a REVIEW activity — the page whose score it
     * feeds and the voter whose trust-graph edge it feeds — or null when the
     * activity is not a review (or PeepSo's table is absent). The reverse of
     * the hiddenReviewExclusion() join: activity → backing wp_post → review
     * sidecar meta → votes row.
     *
     * Status is deliberately not filtered: hiding or restoring a review whose
     * vote has since been removed still warrants a recalculation of its page.
     *
     * @return array{page_id: int, voter_id: int}|null
     * @throws RepositoryException when prepare() produced no statement
     * @throws RepositoryReadFailure when the lookup did not run
     */
    public function findReviewVoteByActivity(int $actId): ?array
    {
        if ($actId <= 0) {
            return null;
        }
        global $wpdb;
        $activities = $wpdb->prefix . 'peepso_activities';
        // Only a CONFIRMED missing table means "not a review". An unknown
        // probe runs the lookup, so a hide still finds its page; a missing
        // table then errors and throws below. Rationale: M7 (private tracker).
        if (\BCC\Trust\Core\Database\TableRegistry::existsOrUnknown($activities) === false) {
            return null;
        }

        $sql = $wpdb->prepare(
            "SELECT v.page_id, v.voter_user_id
               FROM {$activities} a
               INNER JOIN {$wpdb->postmeta} pm_mod
                       ON pm_mod.post_id = a.act_external_id
                      AND pm_mod.meta_key = '_bcc_activity_module'
                      AND pm_mod.meta_value = 'review'
               INNER JOIN {$wpdb->postmeta} pm_sc
                       ON pm_sc.post_id = a.act_external_id
                      AND pm_sc.meta_key = '_bcc_activity_sidecar_id'
               INNER JOIN {$this->table} v
                       ON v.id = CAST(pm_sc.meta_value AS UNSIGNED)
              WHERE a.act_id = %d
              LIMIT 1",
            $actId
        );
        if (!is_string($sql) || $sql === '') {
            throw new RepositoryException('VoteRepository::findReviewVoteByActivity: wpdb::prepare() produced no statement');
        }

        // The answer picks the page to recalculate, so it must be this query's:
        // runRead() throws on a read that did not run, the pre-flush() bail
        // included, rather than handing back an earlier query's row.
        $rows = self::runRead($sql, __FUNCTION__, true);
        if (!isset($rows[0])) {
            return null;
        }
        /** @var object{page_id: int|numeric-string, voter_user_id: int|numeric-string} $row */
        $row = $rows[0];

        return ['page_id' => (int) $row->page_id, 'voter_id' => (int) $row->voter_user_id];
    }

    /**
     * Count total active votes by voter.
     *
     * @param list<int> $excludePageIds pages whose votes this count leaves
     *        out (F-571: on the member's profile, the SECRET pages the viewer
     *        may not see, so the chip agrees with the Reviews list); none by
     *        default, for weight, quests and stats
     */
    public function countByVoter( int $voterId, array $excludePageIds = [] ): int {
        global $wpdb;

        $exclude = self::positiveIds($excludePageIds);
        $notIn   = $exclude === []
            ? ''
            : ' AND page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table}
             WHERE voter_user_id = %d
               AND status        = 1" . $notIn,
            ...[$voterId, ...$exclude]
        ) );
    }

    /**
     * Batched: count of active votes per voter for a list of voter ids.
     * Single GROUP BY replaces N sequential `countByVoter` calls.
     * Voters with no votes are absent from the map; callers default to 0.
     *
     * @param int[] $voterIds Bounded by caller.
     * @param list<int> $excludePageIds pages whose votes these counts leave
     *        out (F-571: on member cards, the SECRET pages the viewer may not
     *        see, so a card's chip agrees with the member's Reviews list);
     *        none by default
     * @return array<int, int> voter_user_id → count
     */
    public function countByVoters( array $voterIds, array $excludePageIds = [] ): array {
        if ($voterIds === []) {
            return [];
        }

        $clean = [];
        foreach ($voterIds as $id) {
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
        $placeholders = implode(',', array_fill(0, count($idList), '%d'));
        $exclude      = self::positiveIds($excludePageIds);
        $notIn        = $exclude === []
            ? ''
            : ' AND page_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')';

        /** @var list<array{voter_user_id: string, c: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT voter_user_id, COUNT(*) AS c
                   FROM {$this->table}
                  WHERE voter_user_id IN ({$placeholders})
                    AND status = 1{$notIn}
                  GROUP BY voter_user_id",
                ...[...$idList, ...$exclude]
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $out[(int) $row['voter_user_id']] = (int) $row['c'];
        }
        return $out;
    }

    /**
     * Count votes by voter cast since a MySQL DATETIME boundary (site-local
     * time, the frame `created_at` is written in).
     *
     * Default: ACTIVE votes only — the §O3 living header's "reviews today".
     * `$activeOnly = false` counts every row cast in the window whatever its
     * status: the rapid-voting detector (F-102) measures how fast a voter
     * CASTS, so a burst that is immediately retracted must still count.
     * (Re-casting a retracted vote resets its created_at, so it counts too.)
     */
    public function countByVoterSince( int $voterId, string $sinceMysql, bool $activeOnly = true ): int {
        return $this->countVoterRowsSince( $voterId, $sinceMysql, $activeOnly, false );
    }

    /**
     * countByVoterSince(), but a FAILED read throws instead of counting 0.
     *
     * For the post-vote fraud analysis (F-208), where 0 means "not rapid
     * voting" and is stored as the user's fraud score. The vote-request gate
     * keeps the fail-open variant on purpose: a database blip must never
     * block a vote.
     *
     * @throws RepositoryReadFailure when the read failed
     */
    public function countByVoterSinceOrFail( int $voterId, string $sinceMysql, bool $activeOnly = true ): int {
        return $this->countVoterRowsSince( $voterId, $sinceMysql, $activeOnly, true );
    }

    /**
     * One query, two failure policies.
     *
     * @throws RepositoryReadFailure when $failClosed and the read failed
     */
    private function countVoterRowsSince( int $voterId, string $sinceMysql, bool $activeOnly, bool $failClosed ): int {
        if ($voterId <= 0 || $sinceMysql === '') {
            return 0;
        }

        global $wpdb;

        $statusClause = $activeOnly ? 'AND status = 1' : '';

        $rows = self::runRead( $wpdb->prepare(
            "SELECT COUNT(*) AS n FROM {$this->table}
             WHERE voter_user_id = %d
               {$statusClause}
               AND created_at   >= %s",
            $voterId,
            $sinceMysql
        ), 'countByVoterSince', $failClosed );

        return isset( $rows[0]->n ) ? (int) $rows[0]->n : 0;
    }

    /**
     * Get vote statistics for a page.
     *
     * Results are cached in the WordPress object cache for 60 seconds.
     * Invalidated by VoteService::invalidateAfterVoteChange() which deletes
     * the cache key on every vote cast/removal.
     *
     * @phpstan-return VotePageStatsRow
     */
    public function getPageStats( int $pageId ): object {
        try {
            return $this->getPageStatsOrFail( $pageId );
        } catch ( RepositoryReadFailure ) {
            // Display fail-open: zero stats for this call, NOT cached (F-101).
            return self::emptyPageStats();
        }
    }

    /**
     * getPageStats() for WRITE paths (RepairService rewrites total_score
     * from these): a failed read THROWS instead of reading as "no votes".
     *
     * @phpstan-return VotePageStatsRow
     * @throws RepositoryReadFailure when the read did not run
     */
    public function getPageStatsOrFail( int $pageId ): object {
        $cacheKey = "page_vote_stats_{$pageId}";
        $cached   = wp_cache_get( $cacheKey, 'bcc_trust_votes' );

        if ( $cached !== false ) {
            return $cached;
        }

        global $wpdb;

        // F-101: a failed read used to fall into the "no row" branch below
        // and cache zero stats for 60s; runRead() throws before that.
        $rows = self::runRead( (string) $wpdb->prepare(
            "SELECT
                COUNT(*) as total_votes,
                SUM(CASE WHEN vote_type > 0 THEN weight ELSE 0 END) as total_positive_weight,
                SUM(CASE WHEN vote_type < 0 THEN weight ELSE 0 END) as total_negative_weight,
                COUNT(DISTINCT voter_user_id) as unique_voters,
                MAX(created_at) as last_vote_at,
                AVG(CASE WHEN vote_type > 0 THEN weight ELSE NULL END) as avg_upvote_weight,
                AVG(CASE WHEN vote_type < 0 THEN weight ELSE NULL END) as avg_downvote_weight
             FROM {$this->table} v
             WHERE v.page_id = %d
               AND v.status  = 1
               AND " . $this->hiddenReviewExclusion('v'),
            $pageId
        ), 'getPageStats', true );

        /** @var VotePageStatsRow|null $stats */
        $stats = $rows[0] ?? null;
        if ( ! $stats ) {
            $stats = self::emptyPageStats();
        }

        wp_cache_set( $cacheKey, $stats, 'bcc_trust_votes', 60 );

        return $stats;
    }

    /** @phpstan-return VotePageStatsRow */
    private static function emptyPageStats(): object {
        return (object) [
            'total_votes'           => 0,
            'total_positive_weight' => 0,
            'total_negative_weight' => 0,
            'unique_voters'         => 0,
            'last_vote_at'          => null,
            'avg_upvote_weight'     => 0,
            'avg_downvote_weight'   => 0,
        ];
    }

    /**
     * Get vote counts by type for a page.
     *
     * @return array<string, int|float>
     */
    public function getVoteCountsByType( int $pageId ): array {
        global $wpdb;

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT vote_type,
                        COUNT(DISTINCT voter_user_id) as count,
                        SUM(weight) as total_weight
                 FROM {$this->table} v
                 WHERE v.page_id = %d
                   AND v.status  = 1
                   AND " . $this->hiddenReviewExclusion('v') . "
                 GROUP BY vote_type",
                $pageId
            )
        );

        $counts = [
            'upvotes'             => 0,
            'downvotes'           => 0,
            'upvote_weight'       => 0,
            'downvote_weight'     => 0,
            'upvote_avg_weight'   => 0,
            'downvote_avg_weight' => 0,
        ];

        foreach ( $results as $row ) {
            if ( $row->vote_type > 0 ) {
                $counts['upvotes']           = (int)   $row->count;
                $counts['upvote_weight']     = (float) $row->total_weight;
                $counts['upvote_avg_weight'] = $row->count > 0 ? $row->total_weight / $row->count : 0;
            } else {
                $counts['downvotes']             = (int)   $row->count;
                $counts['downvote_weight']       = (float) $row->total_weight;
                $counts['downvote_avg_weight']   = $row->count > 0 ? $row->total_weight / $row->count : 0;
            }
        }

        return $counts;
    }

    /**
     * Get votes with fraud indicators using config threshold.
     *
     * @return object[]
     */
    public function getVotesWithFraud( int $pageId, ?float $minFraudScore = null ): array {
        global $wpdb;

        $minFraudScore = $minFraudScore ?? $this->fraudMedium;

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT v.id, v.voter_user_id, v.page_id, v.category_id, v.vote_type, v.weight, v.vested_weight, v.fraud_score_at_vote, v.vesting_stage, v.vesting_started_at, v.fully_vested_at, v.weight_corrected_at, v.reason, v.explanation, v.status, v.ip_address, v.created_at, v.updated_at, u.display_name, ui.fraud_score, ui.risk_level, ui.automation_score
             FROM {$this->table} v
             JOIN " . \BCC\Trust\Core\Database\TableRegistry::userInfo() . " ui ON v.voter_user_id = ui.user_id
             JOIN {$wpdb->users} u ON v.voter_user_id = u.ID
             WHERE v.page_id      = %d
               AND v.status       = 1
               AND ui.fraud_score >= %f
             ORDER BY ui.fraud_score DESC
             LIMIT 500",
            $pageId,
            $minFraudScore
        ) );
    }


    /**
     * Clean up old deleted votes using config.
     *
     * A row with an open dispute stays: when the member votes again the row is
     * used again, and that is how an accepted dispute finds the new downvote.
     * The next run after the dispute ended deletes it.
     *
     * Chunked so a large backlog (first cleanup after an outage, or after a
     * mass soft-delete) does not hold a long table-level write lock and
     * block live vote submissions. Each statement deletes at most
     * BCC_TRUST_VOTE_CLEANUP_BATCH rows; the caller (daily cron) invokes
     * this inside its 120s budget and the short-lived statements release
     * locks between iterations.
     *
     * @return int Total rows deleted across all iterations.
     */
    public function cleanupOldDeleted(): int {
        global $wpdb;

        $batchSize = defined('BCC_TRUST_VOTE_CLEANUP_BATCH')
            ? max(100, (int) BCC_TRUST_VOTE_CLEANUP_BATCH)
            : 5000;

        // Hard ceiling on total iterations so a pathological clock / data
        // state cannot make this loop spin forever inside the cron tick.
        $maxIterations = 20;
        $total         = 0;
        $nowLocal      = SiteClock::now();
        $disputes      = DisputeRepository::disputes_table();

        for ($i = 0; $i < $maxIterations; $i++) {
            $affected = $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$this->table}
                     WHERE ((status = %d AND updated_at < DATE_SUB(%s, INTERVAL %d DAY))
                        OR (status = %d AND updated_at < DATE_SUB(%s, INTERVAL %d DAY)))
                       AND NOT EXISTS (
                           SELECT 1 FROM {$disputes} d
                            WHERE d.vote_id = {$this->table}.id AND d.status IN (" . DisputeStatus::OPEN_SQL . ")
                       )
                     LIMIT %d",
                    // F-87 L3: updated_at is site-local; UTC_TIMESTAMP() is not.
                    self::STATUS_REMOVED,
                    $nowLocal,
                    $this->cleanupDays,
                    // Moderation removals stay restorable for the full
                    // window, independent of the retraction retention.
                    self::STATUS_MODERATION_REMOVED,
                    $nowLocal,
                    self::MODERATION_RESTORE_WINDOW_DAYS,
                    $batchSize
                )
            );

            if ($affected === false) {
                // Fail-loud: don't hide DB errors under a success-shaped return.
                if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] cleanupOldDeleted DB error', [
                        'iteration' => $i,
                        'total'     => $total,
                        'db_error'  => $wpdb->last_error,
                    ]);
                }
                break;
            }

            $total += (int) $affected;

            if ((int) $affected < $batchSize) {
                break;
            }
        }

        return $total;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Execute the INSERT / UPDATE SQL for a vote row.
     *
     * LOCKING ORDER CONTRACT:
     *   ① SELECT … FOR UPDATE on the vote row  (this method)
     *   ② UPDATE on the score row              (ScoreRepository, called by VoteWriter AFTER this returns)
     *
     * This order must be consistent across ALL code paths that touch both
     * tables inside a transaction to prevent deadlocks. VoteWriter::write()
     * enforces this by calling upsertRaw() before any ScoreRepository method.
     *
     * updateVoterStats() has been intentionally removed. It previously issued
     * a COUNT(*) + UPDATE inside the transaction, holding the write lock longer
     * than necessary. Stats are now refreshed by the StatsRefresher async job.
     *
     * @param array<string, mixed> $voteData
     * @return array{vote_id:int,was_inserted:bool,vote_type_changed:bool,weight_changed:bool,previous_vote_type:int|null,previous_weight:float,previous_applied_weight:float}
     */
    private function executeUpsert( array $voteData, string $now ): array {
        global $wpdb;

        // ① Acquire row-level write lock on the vote row (active or soft-deleted).
        //
        // We lock ANY existing row for this (voter, page, category) tuple regardless
        // of status so that concurrent transactions cannot both see "no active row"
        // and both insert. The status is checked AFTER the lock is held.
        //
        // Three outcomes are handled:
        //   A. Active row   (status = 1) → idempotent update or type-change update.
        //   B. Deleted row  (status = 0) → restore as a fresh vote (was_inserted = true).
        //      A dispute-removed row (status = 2) too, but only for an upvote.
        //   C. No row at all             → insert (was_inserted = true).
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, vote_type, weight, vested_weight, status FROM {$this->table}
                 WHERE voter_user_id = %d
                   AND page_id       = %d
                   AND category_id   = %d
                 FOR UPDATE",
                $voteData['voter_user_id'],
                $voteData['page_id'],
                $voteData['category_id']
            )
        );

        // ── Case A: Active row exists ─────────────────────────────────────────
        if ( $existing && (int) $existing->status === 1 ) {
            $voteTypeChanged = (int) $existing->vote_type !== (int) $voteData['vote_type'];
            $weightChanged   = abs( (float) $existing->weight - (float) $voteData['weight'] ) > 0.0001;

            // Idempotent retry: nothing changed — skip the write entirely.
            if ( $voteTypeChanged || $weightChanged ) {
                $result = $wpdb->update(
                    $this->table,
                    $voteData,
                    [ 'id' => $existing->id ],
                    $this->getFormatSpecifiers( $voteData ),
                    [ '%d' ]
                );
                if ( $result === false ) {
                    throw new \Exception( 'Vote update failed: ' . $wpdb->last_error );
                }
            }

            return [
                'vote_id'            => (int)   $existing->id,
                'was_inserted'       => false,
                'vote_type_changed'  => $voteTypeChanged,
                'weight_changed'     => $weightChanged,
                'previous_vote_type' => (int)   $existing->vote_type,
                'previous_weight'    => (float) $existing->weight,
                // F-83: what the previous write actually applied to the score
                // (velocity-capped vested_weight). Reversals must subtract
                // THIS, not the raw `weight`, or a capped vote is over-reversed.
                'previous_applied_weight' => (float) $existing->vested_weight,
            ];
        }

        // ── Case B1: Dispute-removed row (status = 2) ────────────────────────
        // An accepted dispute removed this member's downvote. They can't
        // downvote the page again; VoteWriter already asked the disputes, and
        // this is the same rule for a row whose dispute is not found. An
        // upvote is a new vote and goes on to Case B.
        if ( $existing
            && (int) $existing->status === self::STATUS_DISPUTE_REMOVED
            && (int) $voteData['vote_type'] === -1
        ) {
            throw \BCC\Trust\Core\Exceptions\VoteEligibilityException::downvoteAfterDispute();
        }

        // ── Case B2: Moderation-removed row (status = 3) ─────────────────────
        // Removed by an admin action (clear votes, ring invalidation). The
        // voter must not be able to undo a moderation decision by simply
        // voting again; an admin restore is the only way back (F-104).
        // Without this branch the row also fell through to Case C and the
        // INSERT collided with uq_voter_page_cat.
        if ( $existing && (int) $existing->status === self::STATUS_MODERATION_REMOVED ) {
            throw new \BCC\Trust\Core\Exceptions\VoteEligibilityException(
                'Your previous vote on this page was removed by moderation and cannot be recast.'
            );
        }

        // ── Case B: Soft-deleted row exists (status = 0, or 2 for an upvote) ─
        // Restore it as a brand-new vote. The score delta must be applied as if
        // this were an insertion, so was_inserted = true: what the old vote added
        // to the score was taken off when it was removed. The row's created_at is
        // reset so time-decay starts from now.
        if ( $existing && in_array( (int) $existing->status, [ self::STATUS_REMOVED, self::STATUS_DISPUTE_REMOVED ], true ) ) {
            $voteData['created_at'] = $now;

            $result = $wpdb->update(
                $this->table,
                $voteData,
                [ 'id' => $existing->id ],
                $this->getFormatSpecifiers( $voteData ),
                [ '%d' ]
            );
            if ( $result === false ) {
                throw new \Exception( 'Vote restore failed: ' . $wpdb->last_error );
            }

            return [
                'vote_id'            => (int) $existing->id,
                'was_inserted'       => true,   // treat as new so score delta is applied
                'vote_type_changed'  => false,
                'weight_changed'     => false,
                'previous_vote_type' => null,
                'previous_weight'    => 0.0,
                'previous_applied_weight' => 0.0,
            ];
        }

        // ── Case C: No row exists — insert ────────────────────────────────────
        $voteData['created_at'] = $now;

        $inserted = $wpdb->insert(
            $this->table,
            $voteData,
            $this->getFormatSpecifiers( $voteData )
        );

        if ( $inserted === false ) {
            throw new \Exception( 'Vote insert failed: ' . $wpdb->last_error );
        }

        return [
            'vote_id'            => (int) $wpdb->insert_id,
            'was_inserted'       => true,
            'vote_type_changed'  => false,
            'weight_changed'     => false,
            'previous_vote_type' => null,
            'previous_weight'    => 0.0,
            'previous_applied_weight' => 0.0,
        ];
    }

    /**
     * Normalise and clamp a raw data array into the shape expected by executeUpsert().
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normaliseVoteData( array $data ): array {
        $now = current_time( 'mysql' );

        return [
            'voter_user_id'       => (int)   $data['voter_user_id'],
            'page_id'             => (int)   $data['page_id'],
            'category_id'         => isset( $data['category_id'] )         ? (int)   $data['category_id']         : 0,
            'vote_type'           => (int)   $data['vote_type'],
            'weight'              => max( $this->minVoteWeight, min( $this->maxVoteWeight,
                                        isset( $data['weight'] ) ? (float) $data['weight'] : $this->defaultVoteWeight ) ),
            'vested_weight'       => isset( $data['vested_weight'] )       ? (float) $data['vested_weight']        : 0.0,
            'fraud_score_at_vote' => isset( $data['fraud_score_at_vote'] ) ? (int)   $data['fraud_score_at_vote']  : null,
            'vesting_stage'       => isset( $data['vesting_stage'] )       ? (int)   $data['vesting_stage']        : 0,
            'vesting_started_at'  => $data['vesting_started_at'] ?? null,
            'fully_vested_at'     => $data['fully_vested_at']     ?? null,
            // Schema: reason VARCHAR(100). Cap pre-INSERT so STRICT-mode
            // MySQL does not reject a long string with a hard error (and
            // non-STRICT does not silently truncate, stripping user intent).
            'reason'              => isset( $data['reason'] )
                ? mb_substr( sanitize_text_field( $data['reason'] ), 0, 100 )
                : null,
            'explanation'         => isset( $data['explanation'] ) ? sanitize_textarea_field( $data['explanation'] ) : null,
            'ip_address'          => ( isset( $data['ip_address'] ) && strlen( $data['ip_address'] ) <= 16 )
                                        ? $data['ip_address'] : null,
            'status'              => 1,
            'updated_at'          => $now,
        ];
    }

    /**
     * Get PDO-style format specifiers for wpdb prepared statements.
     *
     * @param array<string, mixed> $data
     * @return string[]
     */
    private function getFormatSpecifiers( array $data ): array {
        $formats = [];

        foreach ( array_keys( $data ) as $field ) {
            switch ( $field ) {
                case 'voter_user_id':
                case 'page_id':
                case 'category_id':
                case 'vote_type':
                case 'status':
                case 'vesting_stage':
                case 'fraud_score_at_vote':
                    $formats[] = '%d';
                    break;
                case 'weight':
                case 'vested_weight':
                    $formats[] = '%f';
                    break;
                default:
                    $formats[] = '%s';
                    break;
            }
        }

        return $formats;
    }

    /**
     * Mark a vote for admin review (does NOT change weight).
     */
    public function markForReview(int $voteId): void
    {
        global $wpdb;

        $wpdb->update(
            $this->table,
            ['reason' => 'flagged_pending_review'],
            ['id' => $voteId],
            ['%s'],
            ['%d']
        );
    }

    // -------------------------------------------------------------------------
    // Behavioral analysis queries
    // -------------------------------------------------------------------------

    /**
     * Get recent votes for a user (vote_type, created_at, page_id, weight).
     *
     * @param int $userId
     * @param int $limit
     * @return object[]
     * @phpstan-return list<object{
     *   vote_type: int|numeric-string,
     *   created_at: string,
     *   page_id: int|numeric-string,
     *   weight: float|numeric-string
     * }>
     * @throws RepositoryReadFailure when the read failed. Its one caller
     *         (BehavioralAnalyzer) PERSISTS a score built from it, so an
     *         empty answer from a failed read must not pass as "no votes".
     */
    public function getRecentVotesForUser( int $userId, int $limit = 100 ): array {
        global $wpdb;

        /** @var list<object{vote_type: int|numeric-string, created_at: string, page_id: int|numeric-string, weight: float|numeric-string}> */
        return self::runRead( $wpdb->prepare(
            "SELECT vote_type, created_at, page_id, weight
             FROM {$this->table}
             WHERE voter_user_id = %d AND status = 1
             ORDER BY created_at DESC
             LIMIT %d",
            $userId,
            $limit
        ), __FUNCTION__, true );
    }

    /**
     * Get distinct pages a user has voted on, along with page_owner_id from scores.
     *
     * @param int $userId
     * @param int $limit
     * @return object[]
     * @throws RepositoryReadFailure when the read failed (one caller,
     *         BehavioralAnalyzer, which persists the score it builds)
     */
    public function getVotedPagesWithOwners( int $userId, int $limit = 500 ): array {
        global $wpdb;

        $scoresTable = \BCC\Trust\Core\Database\TableRegistry::scores();

        return self::runRead( $wpdb->prepare(
            "SELECT DISTINCT v.page_id, s.page_owner_id
             FROM {$this->table} v
             JOIN {$scoresTable} s ON v.page_id = s.page_id AND s.category_id = 0
             WHERE v.voter_user_id = %d AND v.status = 1
               AND s.page_owner_id > 0
             LIMIT %d",
            $userId,
            $limit
        ), __FUNCTION__, true );
    }

    /**
     * Count mutual (reciprocal) vote pages between a user and page owners.
     *
     * Pattern: user A votes on pages owned by B, AND B votes on pages owned by A.
     *
     * @param int $userId
     * @return int
     */
    public function countMutualVotePages( int $userId ): int {
        global $wpdb;

        $scoresTable = \BCC\Trust\Core\Database\TableRegistry::scores();

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT v1.page_id)
             FROM {$this->table} v1
             JOIN {$scoresTable} s1 ON v1.page_id = s1.page_id AND s1.category_id = 0
             JOIN {$this->table} v2 ON v2.voter_user_id = s1.page_owner_id
             JOIN {$scoresTable} s2 ON v2.page_id = s2.page_id AND s2.category_id = 0
             WHERE v1.voter_user_id = %d
               AND v2.voter_user_id = s1.page_owner_id
               AND s2.page_owner_id = %d
               AND v1.status = 1
               AND v2.status = 1",
            $userId,
            $userId
        ) );
    }

    /**
     * Count reciprocal votes for the social pattern analysis.
     *
     * Returns the total mutual vote count (not distinct pages).
     *
     * @param int $userId
     * @return int
     * @throws RepositoryReadFailure when the read failed (one caller,
     *         BehavioralAnalyzer, which persists the score it builds)
     */
    public function countReciprocalVotes( int $userId ): int {
        global $wpdb;

        $scoresTable = \BCC\Trust\Core\Database\TableRegistry::scores();

        $rows = self::runRead( $wpdb->prepare(
            "SELECT COUNT(*) AS n
             FROM {$this->table} v1
             JOIN {$scoresTable} s1 ON v1.page_id = s1.page_id AND s1.category_id = 0
             JOIN {$this->table} v2 ON v2.voter_user_id = s1.page_owner_id
             JOIN {$scoresTable} s2 ON v2.page_id = s2.page_id AND s2.category_id = 0
             WHERE v1.voter_user_id = %d
               AND v2.voter_user_id = s1.page_owner_id
               AND s2.page_owner_id = %d
               AND v1.status = 1
               AND v2.status = 1",
            $userId,
            $userId
        ), __FUNCTION__, true );

        return isset( $rows[0]->n ) ? (int) $rows[0]->n : 0;
    }

    /**
     * Get vote type distribution stats for a user within the last N days.
     *
     * @param int $userId
     * @param int $days
     * @return object|null  { positive, negative, total }
     * @phpstan-return VoteTypeStatsRow|null
     */
    public function getVoteTypeStats( int $userId, int $days = 7 ): ?object {
        global $wpdb;

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT
                SUM(CASE WHEN vote_type > 0 THEN 1 ELSE 0 END) as positive,
                SUM(CASE WHEN vote_type < 0 THEN 1 ELSE 0 END) as negative,
                COUNT(*) as total
             FROM {$this->table}
             WHERE voter_user_id = %d
             AND status = 1
             AND created_at > (%s - INTERVAL %d DAY)",
            $userId,
            SiteClock::now(), // F-87 L3: created_at is site-local
            $days
        ) );
    }

    /**
     * Count vote changes (flip-flops) for a user in the last N minutes.
     *
     * @param int $userId
     * @param int $minutes
     * @return int
     * @throws RepositoryReadFailure when the read failed (F-208). One
     *         caller, the post-vote fraud analysis, where 0 means "no
     *         flip-flopping" and is stored as the fraud score.
     */
    public function countVoteChanges( int $userId, int $minutes = 30 ): int {
        global $wpdb;

        $rows = self::runRead( $wpdb->prepare(
            "SELECT COUNT(*) AS n
             FROM {$this->table} v1
             JOIN {$this->table} v2 ON v1.page_id = v2.page_id
             WHERE v1.voter_user_id = %d
             AND v2.voter_user_id = %d
             AND v1.id != v2.id
             AND v1.vote_type != v2.vote_type
             AND v2.created_at > v1.created_at
             AND v2.created_at > (%s - INTERVAL %d MINUTE)
             AND v1.status = 1
             AND v2.status = 1",
            $userId,
            $userId,
            SiteClock::now(), // F-87 L3: created_at is site-local
            $minutes
        ), __FUNCTION__, true );

        return isset( $rows[0]->n ) ? (int) $rows[0]->n : 0;
    }

    /**
     * Get total_score values for a list of page IDs.
     *
     * @param int[] $pageIds
     * @return string[]
     * @throws RepositoryReadFailure when the read failed (one caller,
     *         BehavioralAnalyzer, which persists the score it builds)
     */
    public function getPageScoresForPageIds( array $pageIds ): array {
        global $wpdb;

        if ( empty( $pageIds ) ) {
            return [];
        }

        $scoresTable   = \BCC\Trust\Core\Database\TableRegistry::scores();
        $placeholders  = implode( ',', array_fill( 0, count( $pageIds ), '%d' ) );

        $rows = self::runRead( $wpdb->prepare(
            "SELECT total_score FROM {$scoresTable}
             WHERE page_id IN ({$placeholders})",
            ...$pageIds
        ), __FUNCTION__, true );

        return array_map( static fn( object $row ): string => (string) ( $row->total_score ?? '0' ), $rows );
    }

    /**
     * Get recent voters for a page within the last N days, joined with user_info.
     *
     * @param int $pageId
     * @param int $days
     * @return object[]
     * @phpstan-return list<object{voter_user_id: int|numeric-string, registered: string|null}>
     */
    public function getRecentVotersWithRegistration( int $pageId, int $days = 1 ): array {
        // (Day-scale window: FraudDetector's async fan-in analysis. The
        // synchronous pre-gate uses countRecentDistinctVoters() below.)
        global $wpdb;

        $userInfoTable = \BCC\Trust\Core\Database\TableRegistry::userInfo();

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT v.voter_user_id, ui.registered
             FROM {$this->table} v
             LEFT JOIN {$userInfoTable} ui ON v.voter_user_id = ui.user_id
             WHERE v.page_id = %d
               AND v.status = 1
               AND v.created_at >= DATE_SUB(%s, INTERVAL %d DAY)
             GROUP BY v.voter_user_id",
            $pageId,
            SiteClock::now(), // F-87 L3: created_at is site-local, not the DB clock
            $days
        ) );
    }

    /**
     * Distinct voters with an ACTIVE vote cast on the page since a DATETIME
     * boundary (site-local, the frame created_at is written in). Used by the
     * synchronous fan-in pre-gate, which only needs the count over a short
     * window (F-105: 5 minutes).
     */
    public function countRecentDistinctVoters( int $pageId, string $sinceMysql ): int {
        if ( $pageId <= 0 || $sinceMysql === '' ) {
            return 0;
        }
        global $wpdb;

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT voter_user_id) FROM {$this->table}
              WHERE page_id = %d
                AND status = 1
                AND created_at >= %s",
            $pageId,
            $sinceMysql
        ) );
    }

    /**
     * Count distinct other pages voted on by a set of voter IDs (excluding a specific page).
     *
     * @param int[] $voterIds
     * @param int   $excludePageId
     * @return int
     * @throws RepositoryReadFailure when the read failed (F-205). One
     *         caller, FraudDetector::detectFanInCoordination(), where 0
     *         means "fewer than 3 other pages" and FIRES the observation.
     *         It catches this and skips.
     */
    public function countOtherPagesVotedByUsers( array $voterIds, int $excludePageId ): int {
        global $wpdb;

        if ( empty( $voterIds ) ) {
            return 0;
        }

        $placeholders = implode( ',', array_fill( 0, count( $voterIds ), '%d' ) );

        $rows = self::runRead( $wpdb->prepare(
            "SELECT COUNT(DISTINCT page_id) AS n FROM {$this->table}
             WHERE voter_user_id IN ({$placeholders})
               AND page_id != %d
               AND status = 1",
            ...array_merge( $voterIds, [ $excludePageId ] )
        ), __FUNCTION__, true );

        return isset( $rows[0]->n ) ? (int) $rows[0]->n : 0;
    }

    /**
     * Get mutual vote pairs for vote ring detection.
     *
     * KEYSET-paginated (F-108): rows come ordered by the pair (user_a,
     * user_b) and the caller passes the last pair it saw. The old LIMIT /
     * OFFSET walk had no ORDER BY over a GROUP BY, so the group order could
     * change between pages and the ring cron skipped some pairs and saw
     * others twice. The scores joins read the canonical category_id = 0 row
     * only — the PK is (page_id, category_id), so a page with category rows
     * used to multiply mutual_count and total_weight (the F-142 family).
     *
     * @param int $minSize    Minimum mutual count threshold.
     * @param int $pageLimit  Maximum rows to return.
     * @param int $afterUserA Keyset cursor: user_a of the last pair seen (0 = start).
     * @param int $afterUserB Keyset cursor: user_b of the last pair seen.
     * @return object[]
     * @phpstan-return list<MutualVotePair>
     */
    public function getMutualVotePairs( int $minSize, int $pageLimit = 500, int $afterUserA = 0, int $afterUserB = 0 ): array {
        global $wpdb;

        $scoresTable = \BCC\Trust\Core\Database\TableRegistry::scores();

        // F-209: FAIL-CLOSED. A failed read used to come back as [] —
        // "no mutual pairs" — which detectVoteRings() then cached for an
        // hour and the daily cron for a day, hiding every ring from every
        // consumer. Throwing keeps a failure from ever being cached.
        /** @var list<MutualVotePair> */
        return self::runRead( $wpdb->prepare(
            "SELECT
                v1.voter_user_id as user_a,
                v2.voter_user_id as user_b,
                COUNT(*) as mutual_count,
                SUM(v1.weight + v2.weight) as total_weight
             FROM {$this->table} v1
             JOIN {$scoresTable} s1 ON v1.page_id = s1.page_id AND s1.category_id = 0
             JOIN {$this->table} v2 ON v2.voter_user_id = s1.page_owner_id
             JOIN {$scoresTable} s2 ON v2.page_id = s2.page_id AND s2.category_id = 0
             WHERE v1.status = 1
               AND v2.status = 1
               AND s2.page_owner_id = v1.voter_user_id
               AND v1.voter_user_id != v2.voter_user_id
               AND (v1.voter_user_id > %d OR (v1.voter_user_id = %d AND v2.voter_user_id > %d))
             GROUP BY v1.voter_user_id, v2.voter_user_id
             HAVING mutual_count >= %d
             ORDER BY v1.voter_user_id ASC, v2.voter_user_id ASC
             LIMIT %d",
            max( 0, $afterUserA ),
            max( 0, $afterUserA ),
            max( 0, $afterUserB ),
            $minSize,
            $pageLimit
        ), __FUNCTION__, true );
    }

    /**
     * Batch-fetch vote data by vote IDs (lightweight: id, vote_type, weight, reason, created_at).
     *
     * @param  int[] $voteIds
     * @return array<int, array{vote_type: int, weight: float, reason: string, created_at: ?string}>
     */
    public function getBatchByIds(array $voteIds): array
    {
        global $wpdb;

        if (empty($voteIds)) {
            return [];
        }

        $voteIds      = array_map('intval', array_unique($voteIds));
        $placeholders = implode(',', array_fill(0, count($voteIds), '%d'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, vote_type, weight, reason, created_at
                 FROM {$this->table}
                 WHERE id IN ({$placeholders})",
                ...$voteIds
            )
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->id] = [
                'vote_type'  => (int) $row->vote_type,
                'weight'     => (float) $row->weight,
                'reason'     => isset($row->reason) ? (string) $row->reason : '',
                'created_at' => isset($row->created_at) ? (string) $row->created_at : null,
            ];
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Admin / moderation bulk operations
    // -------------------------------------------------------------------------

    // The unscoped bulk soft-deletes (softDeleteAllByVoter / softDeleteByVoterIds /
    // softDeleteByPageIds) were removed (F-122/F-104): they set status = 0 with
    // no `status = 1` filter, which turned dispute-removed rows (2) back into
    // ordinary retractions — re-enabling the voter (upsert Case B) and making
    // the rows eligible for cleanupOldDeleted() — and made admin removals
    // indistinguishable from user retractions. All bulk removal now goes
    // through VoteRemovalService, which uses the two helpers below.

    /**
     * Votes in `$status` cast by any of the given voters, as minimal refs,
     * keyset-paginated by id. Read inside the removal/restore transaction.
     *
     * @param list<int> $voterIds
     * @return list<object{id: int, voter_user_id: int, page_id: int}>
     * @throws RepositoryException on database failure (wpdb returns [] on
     *         error, so the error is detected via last_error, not the result)
     */
    public function getVoteRefsByVoters(array $voterIds, int $status, int $afterId, int $limit): array
    {
        $voterIds = array_values(array_unique(array_filter(array_map('intval', $voterIds), static fn (int $v): bool => $v > 0)));
        if ($voterIds === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($voterIds), '%d'));

        $sql = self::preparedOrThrow($wpdb->prepare(
            "SELECT id, voter_user_id, page_id FROM {$this->table}
              WHERE voter_user_id IN ({$placeholders})
                AND status = %d
                AND id > %d
              ORDER BY id ASC
              LIMIT %d",
            ...array_merge($voterIds, [$status, $afterId, max(1, $limit)])
        ), __METHOD__);

        // wpdb resets last_error at the start of every query, so a non-empty
        // value here belongs to THIS read.
        $rows = $wpdb->get_results($sql);
        if ($wpdb->last_error !== '') {
            throw new RepositoryException('VoteRepository::getVoteRefsByVoters failed: ' . $wpdb->last_error);
        }

        $out = [];
        foreach ((array) $rows as $row) {
            $out[] = (object) [
                'id'            => (int) $row->id,
                'voter_user_id' => (int) $row->voter_user_id,
                'page_id'       => (int) $row->page_id,
            ];
        }
        return $out;
    }

    /**
     * Votes with the given ids that are currently in `$status`, as minimal refs.
     *
     * @param list<int> $voteIds
     * @return list<object{id: int, voter_user_id: int, page_id: int}>
     * @throws RepositoryException on database failure
     */
    public function getVoteRefsByIdsAndStatus(array $voteIds, int $status): array
    {
        global $wpdb;
        $out = [];

        foreach (array_chunk(self::positiveIds($voteIds), self::BULK_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            $sql = self::preparedOrThrow($wpdb->prepare(
                "SELECT id, voter_user_id, page_id FROM {$this->table}
                  WHERE id IN ({$placeholders}) AND status = %d
                  ORDER BY id ASC",
                ...array_merge($chunk, [$status])
            ), __METHOD__);

            $rows = $wpdb->get_results($sql);
            if ($wpdb->last_error !== '') {
                throw new RepositoryException('VoteRepository::getVoteRefsByIdsAndStatus failed: ' . $wpdb->last_error);
            }

            foreach ((array) $rows as $row) {
                $out[] = (object) [
                    'id'            => (int) $row->id,
                    'voter_user_id' => (int) $row->voter_user_id,
                    'page_id'       => (int) $row->page_id,
                ];
            }
        }
        return $out;
    }

    /**
     * Move the given votes from `$fromStatus` to `$toStatus`, chunked.
     *
     * The `status = $fromStatus` predicate is load-bearing: a row that is no
     * longer in the expected state (e.g. dispute-removed, or already
     * restored) is never touched.
     *
     * @param list<int> $voteIds
     * @return int Rows changed.
     * @throws RepositoryException on database failure
     */
    public function transitionStatus(array $voteIds, int $fromStatus, int $toStatus): int
    {
        global $wpdb;
        $ids     = self::positiveIds($voteIds);
        $changed = 0;
        $now     = current_time('mysql');

        foreach (array_chunk($ids, self::BULK_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            $sql = self::preparedOrThrow($wpdb->prepare(
                "UPDATE {$this->table}
                    SET status = %d, updated_at = %s
                  WHERE id IN ({$placeholders}) AND status = %d",
                ...array_merge([$toStatus, $now], $chunk, [$fromStatus])
            ), __METHOD__);

            $result = $wpdb->query($sql);
            if ($result === false) {
                throw new RepositoryException('VoteRepository::transitionStatus failed: ' . $wpdb->last_error);
            }
            $changed += (int) $result;
        }

        foreach ($ids as $id) {
            $this->bustVoteCache($id);
        }

        return $changed;
    }

    /**
     * How many of a voter's votes are moderation-removed and not yet purged —
     * exactly what VoteRemovalService::restoreModeratedVotesCastBy() would
     * bring back. (cleanupOldDeleted() purges them once they are older than
     * MODERATION_RESTORE_WINDOW_DAYS.)
     *
     * @throws RepositoryException on database failure
     */
    public function countModeratedByVoter(int $voterId): int
    {
        if ($voterId <= 0) {
            return 0;
        }
        global $wpdb;

        $sql = self::preparedOrThrow($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table}
              WHERE voter_user_id = %d
                AND status = %d",
            $voterId,
            self::STATUS_MODERATION_REMOVED
        ), __METHOD__);

        $count = $wpdb->get_var($sql);
        if ($wpdb->last_error !== '') {
            throw new RepositoryException('VoteRepository::countModeratedByVoter failed: ' . $wpdb->last_error);
        }
        return (int) $count;
    }

    /**
     * F-345: the review a reply attaches to — an ACTIVE (status = 1) vote
     * that is not moderation-hidden (same predicate as the review lists,
     * hiddenReviewExclusion), or null. A removed or hidden review takes no
     * reply, and the caller answers 404 without saying which.
     *
     * FAIL-CLOSED: a failed read throws RepositoryReadFailure rather than
     * reading as "no such review".
     *
     * @return object{id: int|numeric-string, voter_user_id: int|numeric-string, page_id: int|numeric-string}|null
     * @throws RepositoryReadFailure when the read did not run
     */
    public function findReviewForReply(int $voteId): ?object
    {
        if ($voteId <= 0) {
            return null;
        }

        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $wpdb->prepare(
            "SELECT v.id, v.voter_user_id, v.page_id
               FROM {$this->table} v
              WHERE v.id = %d
                AND v.status = 1
                AND " . $this->hiddenReviewExclusion('v') . "
              LIMIT 1",
            $voteId
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $rows = self::runRead((string) $sql, __FUNCTION__, true);

        /** @var object{id: int|numeric-string, voter_user_id: int|numeric-string, page_id: int|numeric-string}|null $row */
        $row = $rows[0] ?? null;

        return $row;
    }

    /**
     * #69 failure class: `$wpdb->prepare()` returns '' (or null) on a
     * placeholder/argument mismatch, after which get_results()/query() run
     * NOTHING and leave last_error empty — a read that "succeeds" with no
     * rows. The removal/restore helpers must never mistake that for "no
     * votes", so it is a hard failure here.
     *
     * @param mixed $prepared
     * @throws RepositoryException
     */
    private static function preparedOrThrow($prepared, string $where): string
    {
        if (!is_string($prepared) || $prepared === '') {
            throw new RepositoryException($where . ': wpdb::prepare() produced no statement');
        }
        return $prepared;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $out[$i] = $i;
            }
        }
        return array_values($out);
    }

    /**
     * Whether disputableForPage() has anything for this page. Feeds the §4.4
     * `can_open_dispute` gate on the owner's own card: the dispute entry
     * point only makes sense when there is a downvote to dispute. Display
     * only, so a read that did not run is "no". Bounded by the existing
     * (page_id, status) index and LIMIT 1.
     */
    public function hasActiveDownvoteForPage(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }

        global $wpdb;

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT v.id FROM {$this->table} v
              WHERE v.page_id = %d AND " . $this->countingDownvote('v') . '
              LIMIT 1',
            $pageId
        ), __FUNCTION__, false) !== null;
    }

    /**
     * Count recent downvotes on a page within a time window.
     */
    public function countRecentDownvotesForPage(int $pageId, string $interval = '1 HOUR'): int
    {
        global $wpdb;

        // Parameterize both the magnitude AND the unit so nothing is
        // interpolated into the SQL string. Unit is still allowlisted
        // belt-and-braces.
        $allowedUnits = ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK'];
        $parts = preg_split('/\s+/', trim(strtoupper($interval)));
        $magnitude = isset($parts[0]) ? (int) $parts[0] : 1;
        $unit      = $parts[1] ?? 'HOUR';
        if ($magnitude <= 0 || !in_array($unit, $allowedUnits, true)) {
            $magnitude = 1;
            $unit      = 'HOUR';
        }

        // INTERVAL's unit keyword (HOUR/DAY/etc.) is a SQL token and
        // cannot be bound as a parameter — switch per allowlisted unit.
        $intervalSql = match ($unit) {
            'SECOND' => 'INTERVAL %d SECOND',
            'MINUTE' => 'INTERVAL %d MINUTE',
            'HOUR'   => 'INTERVAL %d HOUR',
            'DAY'    => 'INTERVAL %d DAY',
            'WEEK'   => 'INTERVAL %d WEEK',
        };

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$this->table}
             WHERE page_id = %d
               AND vote_type = -1
               AND status = 1
               AND created_at >= DATE_SUB(%s, {$intervalSql})",
            $pageId,
            SiteClock::now(), // F-87 L3: created_at is site-local, not the DB clock
            $magnitude
        ));
    }

    // graduateVestingBatch() + flagScoresForFullyVestedVotes() deleted
    // (Rank Phase 2, audit conflict #10): the cron graduation recomputed
    // vested_weight from the RAW weight column, overwriting every
    // velocity-capped correctWeight() value below and letting the next
    // recalc re-sum uncapped. Vote-time vesting followed in Phase 6 —
    // the §16.6 maturity term on the member replaced per-vote stages.

    /**
     * Persist the velocity-capped weight onto the vote row.
     *
     * The score delta applied inside the transaction uses the velocity-capped
     * weight, but upsertRaw stored the raw effective weight on the row.
     * Without this correction SUM(v.weight) in the recalculation cron would
     * diverge strictly upward from the incremental path, silently reversing
     * every velocity-cap clamp on the next recalc tick.
     *
     * Does NOT touch weight_corrected_at — historically consumed by the
     * retired vesting-graduation cron (Rank Phase 2); left NULL-until-set
     * so the column's audit meaning ("a correction was applied") holds
     * until Phase 6 retires the vesting columns wholesale.
     *
     * Called from VoteWriter inside the same transaction as the score delta,
     * so readers never observe the intermediate uncapped value.
     *
     * @throws RepositoryException on database failure
     */
    public function correctWeight(int $voteId, float $cappedWeight): void
    {
        global $wpdb;

        // Write the velocity-capped VESTED contribution onto vested_weight,
        // not onto the canonical `weight` column. Keeping `weight` as the
        // raw effective value preserves the audit trail. The recalc SUM
        // reads vested_weight so the incremental delta (cappedWeight)
        // stays aligned with the authoritative path — and with the
        // graduation cron retired (Phase 2, audit #10), nothing rewrites
        // this value from the raw column anymore.
        $result = $wpdb->update(
            $this->table,
            [
                'vested_weight' => $cappedWeight,
                'updated_at'    => current_time('mysql'),
            ],
            ['id' => $voteId],
            ['%f', '%s'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('VoteRepository::correctWeight failed: ' . $wpdb->last_error);
        }

        // Invalidate the per-row cache — getById() would otherwise serve the
        // pre-cap weight for up to CACHE_TTL, misleading downstream consumers
        // (dispute adjudicator, admin inspector) about the authoritative weight.
        $this->bustVoteCache($voteId);
    }

    // resetVesting() deleted (Rank Phase 6): vote-time vesting is gone —
    // the §16.6 maturity term lives on the MEMBER, not the vote row.

    /**
     * Invalidate the per-row vote cache.
     *
     * Called from every mutation path (correctWeight, deletes) so
     * getById() can never return a stale row for up to CACHE_TTL seconds.
     */
    private function bustVoteCache(int $voteId): void
    {
        wp_cache_delete("vote_{$voteId}", self::CACHE_GROUP);
    }

    // countRecentByActor() retired with §D5 panel-duty affinity ranking
    // (Rank Phase 6 Wave 3, D-7) — its only consumer was panelist selection.
}
