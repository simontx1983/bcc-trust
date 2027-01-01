<?php
/**
 * Score Repository
 * 
 * Handles database operations for page trust scores using PageScore value objects
 * Uses config constants for thresholds and limits
 * 
 * @package BCC\Trust\Core\Repositories
 * @version 2.1.0
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\ValueObjects\PageScore;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Support\CacheGeneration;
use BCC\Trust\Core\Support\SiteClock;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use DateTimeImmutable;
use Exception;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Raw row shape returned by bcc_trust_page_scores reads. Values come back
 * from $wpdb->get_row() as string|null for scalar columns — the numeric
 * union with the native type lets existing consumers cast or compare.
 *
 * @phpstan-type ScoreRow object{
 *   page_id: int|numeric-string,
 *   category_id: int|numeric-string,
 *   page_owner_id: int|numeric-string,
 *   total_score: float|numeric-string,
 *   onchain_bonus: float|numeric-string,
 *   contribution_bonus: float|numeric-string,
 *   penalty_adjustment: float|numeric-string,
 *   attestation_bonus: float|numeric-string,
 *   positive_score: float|numeric-string,
 *   negative_score: float|numeric-string,
 *   vote_count: int|numeric-string,
 *   unique_voters: int|numeric-string,
 *   confidence_score: float|numeric-string,
 *   reputation_tier: string,
 *   endorsement_count: int|numeric-string,
 *   last_vote_at: string|null,
 *   last_calculated_at: string,
 *   fraud_metadata: string|null,
 *   recalculate_required: int|numeric-string,
 *   recalc_failures: int|numeric-string,
 *   elite_eligible?: int|numeric-string,
 *   elite_eligible_at?: string|null
 * }
 */
class ScoreRepository {

    use GuardsReadFailures;

    /** Explicit column list for bcc_trust_scores table. */
    private const COLUMNS = 'page_id, category_id, page_owner_id, total_score, onchain_bonus, contribution_bonus, penalty_adjustment, attestation_bonus, positive_score, negative_score, vote_count, unique_voters, confidence_score, reputation_tier, endorsement_count, last_vote_at, last_calculated_at, fraud_metadata, recalculate_required, recalc_failures';

    /** §J.12 gate columns — appended only once dbDelta has added them. */
    private const ELITE_GATE_COLUMNS = 'elite_eligible, elite_eligible_at';

    /**
     * The explicit column list for reads (§2 — never `SELECT *`).
     *
     * Drops the §J.12 gate columns while plugin code is running ahead of its
     * schema; selecting a column that does not exist fails the whole read,
     * which would take down every score lookup during the migration window.
     * PageScore::fromDatabaseRow already treats them as absent-and-optional,
     * so the row degrades to "never evaluated" (grandfathered) rather than
     * erroring.
     */
    private static function columns(): string
    {
        return self::eliteGateAvailable()
            ? self::COLUMNS . ', ' . self::ELITE_GATE_COLUMNS
            : self::COLUMNS;
    }

    private string $table;

    public function __construct() {
        $this->table = \BCC\Trust\Core\Database\TableRegistry::scores();
    }

    /** Cache group for page scores. */
    private const CACHE_GROUP = 'bcc_trust_scores';

    /** Cache TTL in seconds. */
    private const CACHE_TTL = 300;

    /**
     * The canonical SQL expression for computing total_score.
     *
     * ALL writes to total_score MUST use the canonical formula from
     * \BCC\Trust\Core\Services\TrustScoreService::formulaSql(). It includes:
     *   - Vote-based score: BCC_TRUST_NEUTRAL_SCORE + (positive_score - negative_score) * 2
     *   - On-chain bonus: stored in dedicated column, survives recalculation
     *
     * Clamped to [0, 100]. The prior `private const TOTAL_SCORE_SQL` was
     * removed as part of the §A4 single-source consolidation —
     * TrustScoreService is now the only place the formula's PHP and SQL
     * representations live.
     */

    /**
     * Get score for a page+category pair as a PageScore value object.
     * Pass $categoryId = null to fetch the first row for the page (legacy callers).
     *
     * Results are cached in the WordPress object cache for 300 seconds.
     * Invalidated by invalidateCache() on vote/endorsement changes.
     */
    public function getByPageId(int $pageId, ?int $categoryId = null): ?PageScore {
        try {
            return $this->readByPageId($pageId, $categoryId);
        } catch (RepositoryReadFailure) {
            // Fail OPEN for display: no score. Logged by runRead(), and NOT
            // cached, so the next call retries (F-101).
            return null;
        }
    }

    /**
     * getByPageId() for WRITE paths: a failed read THROWS instead of
     * reading as "no score row".
     *
     * A score write that read null would rebuild the row from defaults —
     * the recalc zeroes onchain/contribution/attestation bonuses, the
     * penalty and fraud_metadata; the bonus writer reads its current bonus
     * as 0 — and then SAVE that. Same query as getByPageId(), stricter
     * policy (cf. ChainCheckpointRepository::getAll / getAllOrFail).
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function getByPageIdOrFail(int $pageId, ?int $categoryId = null): ?PageScore {
        return $this->readByPageId($pageId, $categoryId);
    }

    /** @throws RepositoryReadFailure */
    private function readByPageId(int $pageId, ?int $categoryId): ?PageScore {
        global $wpdb;

        // Version-stamped cache key: generation counter is bumped atomically
        // in invalidateCache(). Old entries are orphaned (never read again)
        // rather than deleted, eliminating cache stampedes and the stale-read
        // window between DB commit and cache invalidation.
        $gen      = $this->getCacheGeneration($pageId);
        $cacheKey = 'page_score_' . $pageId . '_' . ($categoryId ?? 'any') . '_g' . $gen;
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);

        if ($cached !== false) {
            return $cached === 'null' ? null : $cached;
        }

        $sql = $categoryId !== null
            ? $wpdb->prepare(
                "SELECT " . self::columns() . " FROM {$this->table} WHERE page_id = %d AND category_id = %d",
                $pageId,
                $categoryId
            )
            : $wpdb->prepare(
                "SELECT " . self::columns() . " FROM {$this->table} WHERE page_id = %d LIMIT 1",
                $pageId
            );

        // F-101: get_row() returns null on a SQL error exactly as for "no
        // row", and that null used to be cached as 'null' for CACHE_TTL. A
        // failed read now throws BEFORE anything is cached.
        $rows = self::runRead((string) $sql, 'getByPageId', true);
        /** @var ScoreRow|null $row */
        $row  = $rows[0] ?? null;

        if (!$row) {
            wp_cache_set($cacheKey, 'null', self::CACHE_GROUP, self::CACHE_TTL);
            return null;
        }

        $score = PageScore::fromDatabaseRow($row);
        wp_cache_set($cacheKey, $score, self::CACHE_GROUP, self::CACHE_TTL);
        return $score;
    }

    /**
     * The stored parts {@see \BCC\Trust\Core\Services\TrustScoreService::earnedPoints()}
     * needs, for several pages in ONE query. Not cached. A page missing from
     * the result has no score row.
     *
     * @param list<int> $pageIds
     * @return array<int, object> by page id
     * @phpstan-return array<int, object{page_id: numeric-string, positive_score: numeric-string, negative_score: numeric-string, attestation_bonus: numeric-string, penalty_adjustment: numeric-string, contribution_bonus: numeric-string}>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function earnedPartsOrFail(array $pageIds): array {
        $ids = array_values(array_unique($pageIds));
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<object{page_id: numeric-string, positive_score: numeric-string, negative_score: numeric-string, attestation_bonus: numeric-string, penalty_adjustment: numeric-string, contribution_bonus: numeric-string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT page_id, positive_score, negative_score, attestation_bonus, penalty_adjustment, contribution_bonus
             FROM {$this->table}
             WHERE page_id IN ({$placeholders}) AND category_id = 0
             LIMIT %d",
            ...[...$ids, count($ids)]
        ), __FUNCTION__, true);

        $byPage = [];
        foreach ($rows as $row) {
            $byPage[(int) $row->page_id] = $row;
        }
        return $byPage;
    }

    /**
     * Invalidate cached page score for a given page.
     *
     * Called by hooks after vote/endorsement changes to ensure
     * subsequent reads see fresh data.
     *
     * When $categoryId is null, ALL cached score keys for the page are
     * cleared — the 'any' key, the uncategorized sentinel (0), and every
     * category_id that exists in the scores table.  This prevents stale
     * reads after endorsement mutations (which don't know the category).
     */
    public function invalidateCache(int $pageId, ?int $categoryId = null): void {
        // Bump the generation counter. All subsequent reads will use a new
        // cache key (page_score_{id}_{cat}_g{N+1}), so stale entries under
        // the old generation are never served — they just expire naturally.
        //
        // This approach:
        // - Eliminates the stale-read window between DB commit and cache clear
        // - Prevents cache stampedes (no mass deletion, old entries still exist)
        // - Works for all category variants at once (single generation per page)
        $this->bumpCacheGeneration($pageId);
    }

    /** @var array<int, int> Request-scoped generation cache to avoid repeated DB hits. */
    private array $generationCache = [];

    /**
     * Get the current cache generation for a page score.
     *
     * With persistent object cache (Redis/Memcached): reads from wp_cache.
     * Without: reads from wp_options via atomic DB counter.
     * This ensures generation-based invalidation works in all environments.
     */
    private function getCacheGeneration(int $pageId): int
    {
        // Request-scoped memoization: avoids repeated DB/cache hits for the
        // same page within a single PHP request (e.g. category loops).
        if (isset($this->generationCache[$pageId])) {
            return $this->generationCache[$pageId];
        }

        if (wp_using_ext_object_cache()) {
            // F-87 L2: a MISSING key is seeded, never read as 0. Reading it as
            // 0 cached fresh entries under g0, and the next eviction of the
            // key sent readers back to g0 — and to whatever was cached there
            // before (up to CACHE_TTL old).
            $result = CacheGeneration::get('score_gen_' . $pageId, self::CACHE_GROUP);
            $this->generationCache[$pageId] = $result;
            return $result;
        }

        // DB fallback: read from wp_options.
        global $wpdb;
        $optionName = '_bcc_score_gen_' . $pageId;
        /** @var string|null $val */
        $val = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $optionName
        ));
        $result = $val !== null ? (int) $val : 0;
        $this->generationCache[$pageId] = $result;
        return $result;
    }

    /**
     * Bump the cache generation for a page score.
     *
     * With persistent object cache: CacheGeneration::bump() (a new number
     * from the clock).
     * Without: INSERT ... ON DUPLICATE KEY UPDATE gen = gen + 1 in wp_options.
     * Neither loses a change when two requests bump at the same moment.
     */
    private function bumpCacheGeneration(int $pageId): void
    {
        // Reset request-scoped cache so subsequent reads see the new generation
        unset($this->generationCache[$pageId]);

        if (wp_using_ext_object_cache()) {
            // F-87 L2: a missing key used to be re-created as 1 with a
            // one-hour expiry, so every eviction restarted the counter at 1
            // and an entry cached under an earlier g1 — up to CACHE_TTL old —
            // was served again as current. CacheGeneration re-seeds past
            // every value the counter can have held, with no expiry.
            CacheGeneration::bump('score_gen_' . $pageId, self::CACHE_GROUP);
            return;
        }

        // DB fallback: atomic increment via INSERT ON DUPLICATE KEY UPDATE.
        global $wpdb;
        $optionName = '_bcc_score_gen_' . $pageId;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, '1', 'no')
             ON DUPLICATE KEY UPDATE option_value = option_value + 1",
            $optionName
        ));
    }


    /**
     * @deprecated Use saveRecalculated() inside a transaction with lockForUpdate().
     *             This method uses REPLACE INTO (DELETE+INSERT) which races with
     *             concurrent applyVoteDelta() increments. Only safe when the
     *             caller holds a FOR UPDATE lock (as recalculateScore() does).
     */
    public function save(PageScore $score): void {
        global $wpdb;

        // Guard: warn if called outside a transaction (no row lock held).
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            \BCC\Core\Log\Logger::error(
                '[bcc-trust] ScoreRepository::save() called outside transaction — '
                . 'INSERT ON DUPLICATE KEY UPDATE may race with concurrent vote deltas. Use saveRecalculated() instead.',
                ['page_id' => $score->getPageId()]
            );
        }

        $data    = $score->toDatabaseArray();
        // F-222: stamped HERE, in the frame every other score writer uses.
        // PageScore carries a PHP DateTimeImmutable, which WordPress pins to
        // UTC, so the recalc wrote UTC while every incremental writer wrote
        // site-local — see SiteClock.
        $data['last_calculated_at'] = SiteClock::now();
        $formats = $this->getFormatSpecifiers($data);

        // Build INSERT ... ON DUPLICATE KEY UPDATE instead of REPLACE INTO.
        // REPLACE INTO performs DELETE + INSERT which races with concurrent
        // applyVoteDelta() increments that land between the two operations.
        $columns      = implode(', ', array_keys($data));
        $placeholders = implode(', ', $formats);
        $updateParts  = [];
        foreach (array_keys($data) as $col) {
            if ($col === 'page_id') {
                continue; // Primary key — not in SET clause
            }
            $updateParts[] = "{$col} = VALUES({$col})";
        }
        $updateClause = implode(', ', $updateParts);

        $sql = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders})
                ON DUPLICATE KEY UPDATE {$updateClause}";

        $result = $wpdb->query($wpdb->prepare($sql, array_values($data)));

        if ($result === false) {
            throw new Exception('Failed to save page score to database');
        }

        // Self-page tier change → refresh the user_info denorm (RateLimiter).
        $this->afterSelfPageTierWrite($score->getPageId());
    }

    /**
     * The owner's FIRST page: their oldest owned entity page, else their
     * member self-page; 0 when they have no score row at all.
     *
     * The person-level on-chain bonus (signals + claims, contract §J.12) is
     * on every entity page they own, and on the self-page only while there is
     * none (BonusService::carriesOnchainBonus). This read used to be
     * `LIMIT 1` with no ORDER, which in practice returned the owner's
     * LOWEST-SCORING row (idx_owner_scores), so the page it named could flip.
     */
    public function getPageIdForOwner(int $userId): int {
        return $this->getOwnedPageIds($userId, 1)[0] ?? 0;
    }

    /**
     * {@see getPageIdForOwner()} for a caller that must know the difference
     * between "no page" (0) and "could not read".
     *
     * @throws RepositoryReadFailure
     */
    public function getPageIdForOwnerOrThrow(int $userId): int {
        return $this->getOwnedPageIdsOrThrow($userId, 1)[0] ?? 0;
    }

    /**
     * Pages this owner's score rows belong to, in bonus-page order: entity
     * pages oldest first, then the self-page. Bounded by $limit (1–200).
     * A read failure answers [], like a missing owner.
     *
     * @return list<int>
     */
    public function getOwnedPageIds(int $ownerId, int $limit): array {
        try {
            return $this->getOwnedPageIdsOrThrow($ownerId, $limit);
        } catch (RepositoryReadFailure) {
            return [];
        }
    }

    /**
     * {@see getOwnedPageIds()} for a caller that must know the difference
     * between "no pages" and "could not read".
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public function getOwnedPageIdsOrThrow(int $ownerId, int $limit): array {
        if ($ownerId <= 0) {
            return [];
        }
        global $wpdb;
        $limit = max(1, min(200, $limit));

        // page_id ASC is the whole bonus-page order: a member self-page id
        // is MemberSelfPageService::ID_BASE + user id, above every real post
        // id, so entity pages (oldest first) always come before it. DISTINCT:
        // a legacy page can hold several category rows.
        return array_map(
            static fn (object $row): int => (int) ($row->page_id ?? 0),
            self::runRead((string) $wpdb->prepare(
                "SELECT DISTINCT page_id
                   FROM {$this->table}
                  WHERE page_owner_id = %d
               ORDER BY page_id ASC
                  LIMIT %d",
                $ownerId,
                $limit
            ), __FUNCTION__, true)
        );
    }

    /**
     * Overwrite a recalculated score row using UPDATE (not REPLACE INTO).
     *
     * Must only be called from inside a TransactionManager::run() closure where
     * the row has already been locked with SELECT … FOR UPDATE.  Using UPDATE
     * instead of REPLACE INTO avoids the implicit DELETE + INSERT that REPLACE
     * performs, which would otherwise race with concurrent applyVoteDelta()
     * increments that run between the DELETE and INSERT.
     *
     * @param PageScore $score          The newly recalculated score object.
     * @param int       $categoryId     The category_id of the locked row.  Must
     *                                  be passed explicitly because toDatabaseArray()
     *                                  does not include category_id.
     * @throws Exception
     */
    public function saveRecalculated(PageScore $score, int $categoryId): void {
        global $wpdb;

        $data = $score->toDatabaseArray();
        // F-222: site-local, like every other score writer (see save()).
        $data['last_calculated_at'] = SiteClock::now();

        // page_id is part of the WHERE clause, not the SET clause.
        $pageId = $data['page_id'];
        unset($data['page_id']);

        $result = $wpdb->update(
            $this->table,
            $data,
            ['page_id' => $pageId, 'category_id' => $categoryId],
            $this->getFormatSpecifiers($data),
            ['%d', '%d']
        );

        if ($result === false) {
            throw new Exception(
                'Failed to update recalculated score for page ' . $pageId
            );
        }

        // Self-page tier change (cron recompute) → refresh user_info denorm.
        $this->afterSelfPageTierWrite((int) $pageId);
    }

    /**
     * Get format specifiers for database operations
     *
     * @param array<string, mixed> $data
     * @return string[]
     */
    private function getFormatSpecifiers(array $data): array {
        $formats = [];
        
        foreach (array_keys($data) as $field) {
            switch ($field) {
                case 'page_id':
                case 'page_owner_id':
                case 'vote_count':
                case 'unique_voters':
                case 'endorsement_count':
                case 'elite_eligible':
                    $formats[] = '%d';
                    break;
                case 'total_score':
                case 'positive_score':
                case 'negative_score':
                case 'confidence_score':
                case 'onchain_bonus':
                    $formats[] = '%f';
                    break;
                case 'reputation_tier':
                case 'last_vote_at':
                case 'last_calculated_at':
                case 'fraud_metadata':
                    $formats[] = '%s';
                    break;
                default:
                    $formats[] = '%s';
            }
        }
        
        return $formats;
    }

    /**
     * Acquire a row-level exclusive lock on a score row.
     *
     * MUST be called inside a TransactionManager::run() closure.
     * Returns the locked row or null if the row does not exist.
     *
     * @param int $pageId
     * @param int $categoryId
     * @return object|null  The locked row.
     */
    public function lockForUpdate( int $pageId, int $categoryId ): ?object {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT " . self::columns() . " FROM {$this->table}
                 WHERE page_id     = %d
                   AND category_id = %d
                 FOR UPDATE",
                $pageId,
                $categoryId
            )
        );

        return $row ?: null;
    }

    // applyVoteDelta() REMOVED — replaced by applyVoteDeltaUpsert() which
    // uses INSERT … ON DUPLICATE KEY UPDATE for atomic create-or-update.
    // The old method required a pre-existing row and separate lockForUpdate().

    /**
     * Apply a vote delta, creating the score row if it does not yet exist.
     *
     * Uses INSERT … ON DUPLICATE KEY UPDATE so the entire operation is a single
     * atomic SQL statement. Safe to call concurrently for new pages without a
     * prior createIfNotExists() call.
     *
     * @param int   $pageId      Target page.
     * @param int   $ownerId     Page owner — only used when inserting a new row.
     * @param float $delta       Effective weight magnitude (always positive).
     * @param bool  $isUpvote    true = upvote (+), false = downvote (−).
     * @param bool  $isNewVoter  true if this is the voter's first vote on this page.
     * @throws Exception  On DB failure.
     */
    /**
     * @param int   $pageId
     * @param int   $categoryId  Pass 0 for uncategorised pages (sentinel).
     * @param int   $ownerId
     * @param float $delta
     * @param bool  $isUpvote
     * @param bool  $isNewVoter
     * @param bool  $incrementUniqueVoter Whether to increment unique_voters. Should be true
     *                                    only for the FIRST category in a multi-category vote
     *                                    to prevent over-counting. Defaults to matching $isNewVoter
     *                                    for backward compat with single-category callers.
     */
    public function applyVoteDeltaUpsert(
        int   $pageId,
        int   $categoryId,
        int   $ownerId,
        float $delta,
        bool  $isUpvote,
        bool  $isNewVoter,
        ?bool $incrementUniqueVoter = null
    ): void {
        global $wpdb;

        $positiveDelta = $isUpvote  ? $delta : 0.0;
        $negativeDelta = !$isUpvote ? $delta : 0.0;
        $voterDelta    = ($incrementUniqueVoter ?? $isNewVoter) ? 1 : 0;
        $now           = current_time('mysql');

        // ON DUPLICATE KEY UPDATE targets the composite PK (page_id, category_id).
        // INSERT path: new page gets onchain_bonus=0.
        // UPDATE path: onchain_bonus is preserved (not in SET).
        //
        // NOTE: The INSERT total_score formula must mirror
        // TrustScoreService::formulaSql(). It uses literal 0.0 for
        // onchain_bonus because column references are unavailable inside
        // VALUES on a new row.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        // Recompute reputation_tier inline on the delta path so it never lags
        // total_score (the cron recalc would otherwise be the only fixer). The
        // self-page facade reads reputation_tier directly, so it must track the
        // score immediately — same rule Stage 1 applied to the bonus writers.
        $tierSql = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->table}
                    (page_id, category_id, page_owner_id,
                     positive_score, negative_score, total_score,
                     vote_count, unique_voters,
                     confidence_score, reputation_tier, endorsement_count,
                     onchain_bonus,
                     last_vote_at, last_calculated_at)
                 VALUES (%d, %d, %d, %f, %f,
                     LEAST(100, GREATEST(0, 50 + (%f - %f) * " . \BCC\Trust\Core\Services\TrustScoreService::weightScoreScale() . " + 0.0)),
                     1, %d,
                     0.0, 'neutral', 0,
                     0.0,
                     %s, %s)
                 ON DUPLICATE KEY UPDATE
                     positive_score     = positive_score  + VALUES(positive_score),
                     negative_score     = negative_score  + VALUES(negative_score),
                     total_score        = {$totalScoreSql},
                     reputation_tier    = {$tierSql},
                     vote_count         = vote_count + 1,
                     unique_voters      = unique_voters + VALUES(unique_voters),
                     last_vote_at       = VALUES(last_vote_at),
                     last_calculated_at = VALUES(last_calculated_at)",
                $pageId,
                $categoryId,
                $ownerId,
                $positiveDelta,
                $negativeDelta,
                $positiveDelta,
                $negativeDelta,
                $voterDelta,
                $now,
                $now
            )
        );

        if ($result === false) {
            throw new Exception('Failed to upsert vote delta for page ' . $pageId);
        }

        // Keep the user_info.reputation_tier denorm fresh for self-pages
        // (RateLimiter reads it every request); no-op for entity pages.
        $this->afterSelfPageTierWrite($pageId);
    }

    /**
     * Reverse a previous vote delta and apply a new one atomically.
     *
     * Used when a voter changes their vote type (upvote → downvote or vice versa).
     * Both the reversal and the new application happen in a single SQL UPDATE so
     * there is no window where the score is in an inconsistent intermediate state.
     *
     * GREATEST(0, …) guards prevent floating-point drift from pushing scores below 0.
     *
     * @param int   $pageId
     * @param int   $categoryId
     * @param float $previousDelta    Magnitude of the vote being reversed (always positive).
     * @param bool  $previousWasUpvote true if the original vote was an upvote.
     * @param float $newDelta          Magnitude of the new vote (always positive).
     * @param bool  $newIsUpvote       true if the new vote is an upvote.
     * @throws Exception On DB failure.
     */
    public function reverseAndReapplyDelta(
        int   $pageId,
        int   $categoryId,
        float $previousDelta,
        bool  $previousWasUpvote,
        float $newDelta,
        bool  $newIsUpvote
    ): void {
        global $wpdb;

        $positiveDelta = ($newIsUpvote      ? $newDelta      : 0.0)
                       - ($previousWasUpvote ? $previousDelta : 0.0);
        $negativeDelta = (!$newIsUpvote      ? $newDelta      : 0.0)
                       - (!$previousWasUpvote ? $previousDelta : 0.0);
        $now           = current_time('mysql');

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // MySQL evaluates multi-assignment SET left-to-right: by the time
        // total_score is evaluated, positive_score / negative_score already
        // hold the NEW post-GREATEST values, and reputation_tier (last) reads
        // the new total_score. Use the canonical formulaSql()/tierSql() rather
        // than a hand-inlined subset — the previous literal omitted
        // contribution_bonus + penalty_adjustment (harmless on entity pages
        // where both are 0, but wrong on member self-pages that carry them).
        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $result = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table}
                 SET
                   positive_score     = GREATEST(0, positive_score + %f),
                   negative_score     = GREATEST(0, negative_score + %f),
                   total_score        = {$totalScoreSql},
                   reputation_tier    = {$tierSql},
                   last_calculated_at = %s
                 WHERE page_id = %d
                   AND category_id = %d",
                $positiveDelta,
                $negativeDelta,
                $now,
                $pageId,
                $categoryId
            )
        );

        if ($result === false) {
            throw new Exception('Failed to reverse-and-reapply vote delta for page ' . $pageId);
        }

        // Keep the user_info.reputation_tier denorm fresh for self-pages
        // (RateLimiter reads it every request); no-op for entity pages.
        $this->afterSelfPageTierWrite($pageId);
    }

    /**
     * Check whether a vote landed on this page within the last $secondsAgo seconds.
     *
     * Used by drift-correction paths that must skip pages currently being
     * written to — otherwise the resync races with the in-flight vote's
     * post-commit sync and can flicker the read-model backward for up to
     * 30 s. Existence query (LIMIT 1) is intentional.
     */
    public function hasVoteSince(int $pageId, int $secondsAgo): bool {
        global $wpdb;

        // F-87 L3: last_vote_at is written site-local (current_time('mysql'));
        // a gmdate() cutoff was off by the site's UTC offset — hours, against
        // a 30 s window.
        $cutoff = SiteClock::secondsAgo($secondsAgo);

        $row = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$this->table}
              WHERE page_id = %d
                AND last_vote_at IS NOT NULL
                AND last_vote_at > %s
              LIMIT 1",
            $pageId,
            $cutoff
        ));

        return $row !== null;
    }

    /**
     * Flag a page for authoritative recalculation by the 5-minute cron.
     *
     * Called after delta-based score writes (vote add, remove, flip) to ensure
     * the full recalculation path corrects any drift caused by the delta using
     * raw stored weights while the score row may contain fraud-adjusted or
     * time-decayed values from a prior recalculation.
     *
     * The delta gives instant feedback (user sees the score change immediately).
     * The recalculation corrects the precise value within ≤5 minutes.
     *
     * Safe to call outside a transaction — it's a single atomic UPDATE.
     *
     * @param int $pageId
     */
    /**
     * Does any score row for this page currently have recalculate_required = 1?
     *
     * Used by PageReadModelSync::correctDrift to avoid the feedback loop
     * where unconditional flagForRecalculation after a successful resync
     * re-flagged already-authoritative pages (audit HIGH-8).
     */
    public function needsRecalculation(int $pageId): bool
    {
        global $wpdb;

        $val = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$this->table}
             WHERE page_id = %d AND recalculate_required = 1
             LIMIT 1",
            $pageId
        ));

        return $val !== null;
    }

    public function flagForRecalculation(int $pageId): void {
        global $wpdb;

        // Audit LOW-5: unconditional SET.  The prior predicate
        // `AND recalculate_required = 0` was an optimisation that saved
        // zero work and complicated the failure-signalling semantics of
        // `$result === 0`.  MySQL short-circuits `SET col = col`, so an
        // unconditional UPDATE on an already-flagged row is effectively
        // a no-op at the storage layer.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET recalculate_required = 1
             WHERE page_id = %d",
            $pageId
        ));

        if ($result === false) {
            // The flag is the sole mechanism that triggers the 5-minute
            // authoritative recalculation after a delta-based score write.
            // Throwing here rolls back the enclosing transaction (VoteWriter
            // calls this inside TransactionManager::run) so the caller
            // retries instead of leaving the page unflagged and silently
            // drifting. Previously this only logged, which produced
            // unobservable score drift.
            $dbError = $wpdb->last_error;
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-trust] flagForRecalculation failed', [
                    'page_id'  => $pageId,
                    'db_error' => $dbError,
                ]);
            }
            throw new \RuntimeException(
                'flagForRecalculation UPDATE failed for page ' . $pageId . ': ' . $dbError
            );
        }
    }

    /**
     * Flag many pages for the recalculation cron in chunked UPDATEs.
     *
     * Bulk counterpart of flagForRecalculation() for paths that change many
     * pages' votes at once (VoteRemovalService). Throws on a DB error so the
     * enclosing transaction rolls back rather than leaving removed votes
     * behind unflagged pages.
     *
     * @param list<int> $pageIds
     * @throws RepositoryException
     */
    public function flagPagesForRecalculation(array $pageIds): void {
        global $wpdb;

        $ids = [];
        foreach ($pageIds as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $ids[$i] = $i;
            }
        }

        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table} SET recalculate_required = 1 WHERE page_id IN ({$placeholders})",
                ...$chunk
            ));
            if ($result === false) {
                throw new RepositoryException('ScoreRepository::flagPagesForRecalculation failed: ' . $wpdb->last_error);
            }
        }
    }

    /**
     * Flag all pages owned by a user for deferred score recalculation.
     *
     * Issues a single atomic UPDATE instead of N per-page queries.
     * The bcc_trust_process_recalculations cron picks up flagged pages
     * and recalculates scores in batch every 5 minutes.
     *
     * @param int $userId Page owner's WordPress user ID.
     */
    public function flagOwnerPagesForRecalculation(int $userId): void {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET recalculate_required = 1
             WHERE page_owner_id = %d",
            $userId
        ));

        // Fail-loud: a dropped flag means owner-level actions (suspension,
        // moderation, fraud-score crossing) leave scores uncorrected until
        // a future unrelated write re-flags them. Matches the contract on
        // the sibling flagForRecalculation() which also throws.
        if ($result === false) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-trust] flagOwnerPagesForRecalculation failed', [
                    'user_id'  => $userId,
                    'db_error' => $wpdb->last_error,
                ]);
            }
            throw new \RuntimeException(
                'flagOwnerPagesForRecalculation failed: ' . $wpdb->last_error
            );
        }
    }

    /**
     * Reverse a previous vote delta (used when a vote is removed entirely).
     *
     * Decrements the appropriate score column by $previousDelta and rebuilds
     * total_score.  GREATEST(0, …) prevents negative values from floating-point
     * rounding errors. The two counts are UNSIGNED, so they are clamped
     * before the subtraction, not after it.
     *
     * @param int   $pageId
     * @param int   $categoryId
     * @param float $previousDelta       Magnitude of the vote being removed (always positive).
     * @param bool  $previousWasUpvote   true if the vote being removed was an upvote.
     * @param bool  $decrementUniqueVoter Whether to decrement unique_voters. Should be true
     *                                    only for the FIRST category in a multi-category removal
     *                                    to prevent over-decrementing. Defaults to true for
     *                                    backward compatibility with single-category callers.
     * @throws Exception On DB failure.
     */
    public function reverseVoteDelta(
        int   $pageId,
        int   $categoryId,
        float $previousDelta,
        bool  $previousWasUpvote,
        bool  $decrementUniqueVoter = true
    ): void {
        global $wpdb;

        $positiveDelta = $previousWasUpvote  ? -$previousDelta : 0.0;
        $negativeDelta = !$previousWasUpvote ? -$previousDelta : 0.0;
        $now           = current_time('mysql');
        $uniqueDelta   = $decrementUniqueVoter ? 1 : 0;

        // Canonical formula (single owner) — NOT a hand-rolled inline copy.
        // The previous inline version summed only endorsement_bonus +
        // onchain_bonus, silently dropping contribution_bonus,
        // penalty_adjustment, and attestation_bonus on every un-vote (a
        // score-clobber, same class as the Slice-E VoteService fix), and
        // never refreshed reputation_tier. formulaSql()/tierSql() both
        // recompute from the base columns; MySQL SET is left-to-right so
        // positive_score / negative_score hold their post-GREATEST values
        // by the time these expressions evaluate.
        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table}
                 SET
                   positive_score     = GREATEST(0, positive_score + %f),
                   negative_score     = GREATEST(0, negative_score + %f),
                   total_score        = {$totalScoreSql},
                   reputation_tier    = {$tierSql},
                   vote_count         = GREATEST(vote_count, 1) - 1,
                   unique_voters      = GREATEST(unique_voters, %d) - %d,
                   last_calculated_at = %s
                 WHERE page_id = %d
                   AND category_id = %d",
                $positiveDelta,
                $negativeDelta,
                $uniqueDelta,
                $uniqueDelta,
                $now,
                $pageId,
                $categoryId
            )
        );

        if ($result === false) {
            throw new Exception('Failed to reverse vote delta for page ' . $pageId);
        }

        // zero rows matched = score row missing (e.g. deleted concurrently).
        // We must not silently succeed — the vote was soft-deleted but the
        // score was never decremented, leaving a permanent +1 drift until
        // the next recalc. Log so the reconciliation cron can pick it up.
        if ((int) $result === 0 && class_exists('\\BCC\\Core\\Log\\Logger')) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] reverseVoteDelta no-op: score row missing', [
                'page_id'      => $pageId,
                'category_id'  => $categoryId,
                'delta'        => $previousDelta,
                'was_upvote'   => $previousWasUpvote,
            ]);
        }

        // The UPDATE above recomputes reputation_tier: keep the user_info
        // denorm and the caution list in step, as applyVoteDeltaUpsert does.
        $this->afterSelfPageTierWrite($pageId);
    }

    /**
     * Create default score for a new page.
     *
     * Delegates to createIfNotExists() which uses INSERT IGNORE — the
     * correct pattern for concurrent first-score creation. Previously
     * used save() whose docblock self-describes as "@deprecated — races
     * with concurrent applyVoteDelta() increments" unless wrapped in a
     * transaction that holds FOR UPDATE. Every caller of createDefault
     * runs outside such a transaction, so the safer INSERT IGNORE path
     * is strictly better.
     */
    public function createDefault(int $pageId, int $ownerId): PageScore {
        return $this->createIfNotExists($pageId, $ownerId);
    }

    /**
     * Create if not exists.
     *
     * Uses INSERT IGNORE to avoid the TOCTOU race where two concurrent
     * callers both see "not exists" and both attempt to INSERT via
     * createDefault()'s REPLACE INTO — the second REPLACE deletes the
     * first row (and any concurrent vote deltas applied to it).
     *
     * INSERT IGNORE is a no-op on duplicate key, so the row created by
     * the first caller is preserved intact.
     *
     * The self-page of a deleted account gets no row: the answer is then the
     * default score, not stored.
     */
    public function createIfNotExists(int $pageId, ?int $ownerId = null): PageScore {
        global $wpdb;

        // Get page owner if not provided
        if (!$ownerId) {
            $ownerId = \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->getPageOwner($pageId);
        }

        if (!$ownerId) {
            // A RELEASED page (F-334 owner-0: its claim was revoked and
            // nobody owns it) keeps its score row at page_owner_id 0. Writers
            // that only need the row to exist — a bonus write of 0 — get it;
            // an ownerless row is still never CREATED.
            $existing = $this->getByPageId($pageId);
            if ($existing) {
                return $existing;
            }
            throw new Exception('Cannot create score: No owner ID found for page ' . $pageId);
        }

        if (\BCC\Trust\Core\Services\MemberSelfPageService::belongsToDeletedAccount($pageId)) {
            return $this->getByPageId($pageId) ?? PageScore::createDefault($pageId, $ownerId);
        }

        $now = current_time('mysql');
        $neutralScore = (float) BCC_TRUST_NEUTRAL_SCORE;

        // INSERT IGNORE: no-op if the row already exists (duplicate key).
        $created = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$this->table}
                (page_id, category_id, page_owner_id, total_score,
                 positive_score, negative_score, vote_count, unique_voters,
                 confidence_score, reputation_tier, endorsement_count,
                 onchain_bonus, contribution_bonus, penalty_adjustment, last_calculated_at)
             VALUES (%d, 0, %d, %f,
                     0.0, 0.0, 0, 0,
                     0.0, 'neutral', 0,
                     0.0, 0.0, 0.0, %s)",
            $pageId,
            $ownerId,
            $neutralScore,
            $now
        ));
        if ($created === false) {
            // Carries the database's own words: TransactionManager runs the
            // whole transaction again after a deadlock, a lock timeout, or,
            // on MariaDB, when another request stored the row after this
            // transaction took its view of the table.
            throw new Exception('Failed to create score for page ' . $pageId . ': ' . $wpdb->last_error);
        }

        // The row exists now, so it is read from the table and never from the
        // cache: "no row" may be stored there for up to CACHE_TTL. In share
        // mode, so a row another request has just committed is seen as well.
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT " . self::columns() . " FROM {$this->table} WHERE page_id = %d LIMIT 1 LOCK IN SHARE MODE",
            $pageId
        ), __FUNCTION__, true);
        /** @var ScoreRow|null $row */
        $row = $rows[0] ?? null;
        if (!$row) {
            throw new Exception('Failed to create or retrieve score for page ' . $pageId);
        }
        if ($created) {
            $this->invalidateCache($pageId); // no later read answers "no row"
        }

        return PageScore::fromDatabaseRow($row);
    }

    /**
     * A page somebody owns has a score row afterwards. A page nobody owns
     * gets none, and that is no failure.
     */
    public function ensureRowForOwnedPage(int $pageId): void
    {
        if ($this->existsForPage($pageId)) {
            return;
        }
        $ownerId = \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->getPageOwner($pageId);
        if ($ownerId > 0) {
            $this->createIfNotExists($pageId, $ownerId);
        }
    }

    /**
     * Get scores for multiple pages
     *
     * @param int[] $pageIds
     * @return array<int, PageScore>
     */
    public function getBulk(array $pageIds): array {
        global $wpdb;

        if (empty($pageIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT " . self::columns() . " FROM {$this->table}
                 WHERE page_id IN ({$placeholders})",
                $pageIds
            )
        );

        // Convert to PageScore objects indexed by page_id
        $indexed = [];
        foreach ($results as $row) {
            $indexed[$row->page_id] = PageScore::fromDatabaseRow($row);
        }

        return $indexed;
    }

    /**
     * Batch-fetch lightweight score data (total_score, reputation_tier) for multiple pages.
     *
     * @param  int[] $pageIds
     * @return array<int, array{total_score: float, reputation_tier: string}>
     */
    public function getBatchScoreData(array $pageIds): array
    {
        global $wpdb;

        if (empty($pageIds)) {
            return [];
        }

        $pageIds      = array_map('intval', array_unique($pageIds));
        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_id, total_score, reputation_tier
                 FROM {$this->table}
                 WHERE page_id IN ({$placeholders})",
                ...$pageIds
            )
        );

        $result = [];
        foreach ($rows as $row) {
            $pid = (int) $row->page_id;
            if (!isset($result[$pid])) {
                $result[$pid] = [
                    'total_score'     => (float) $row->total_score,
                    'reputation_tier' => (string) $row->reputation_tier,
                ];
            }
        }

        return $result;
    }

    /**
     * The END of every method that may change a member self-page's
     * reputation_tier: mirror the tier onto user_info, and move the
     * caution/risky list's cache generation, so the feeds' excluding
     * reader (ReputationRepository::getCautionAndRiskyUserIdsForExclusion)
     * reads the new tier. Both steps are no-ops for entity pages.
     *
     * A new method that writes reputation_tier must end with this call.
     */
    private function afterSelfPageTierWrite(int $pageId): void {
        $this->mirrorSelfPageTierToUserInfo($pageId);
        self::bumpCautionListIfSelfPage($pageId);
    }

    /**
     * Move the caution/risky list's cache generation when $pageId is a
     * member self-page. Also called on its own by the writes that change
     * which member a self-page row names (owner moves, deletes), which have
     * no tier to mirror.
     */
    private static function bumpCautionListIfSelfPage(int $pageId): void {
        if (\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            ReputationRepository::bumpCautionListGeneration();
        }
    }

    /**
     * Mirror a member self-page's reputation_tier onto the denormalised
     * `bcc_trust_user_info.reputation_tier` column (Architecture A).
     *
     * DISPLAY-ONLY DENORM (§24.2). The Phase 2 census (2026-07-31) found
     * ZERO readers of this column — the last behavioral consumer
     * (RateLimiter) moved to ReputationRepository::getTier in Phase 0.
     * Never read it for authorization, gating, or scoring; every
     * behavioral tier read routes through ReputationRepository against
     * the self-page score row. Called, through afterSelfPageTierWrite(), at
     * the END of each ScoreRepository method that changes a self-page's
     * reputation_tier.
     *
     * No-op for entity pages (only self-page ids map to a member user_id).
     * Bounded by the single page_id → single owner user_id.
     */
    private function mirrorSelfPageTierToUserInfo(int $pageId): void {
        if (!\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            return;
        }

        $userId = \BCC\Trust\Core\Services\MemberSelfPageService::ownerOfSelfPage($pageId);
        if ($userId <= 0) {
            return;
        }

        global $wpdb;
        $userInfoTable = \BCC\Trust\Core\Database\TableRegistry::userInfo();

        // Single UPDATE…JOIN: copy the self-page's freshly-written tier onto
        // the member's user_info denorm. category_id = 0 selects the canonical
        // self-page row.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$userInfoTable} ui
             INNER JOIN {$this->table} s
                     ON s.page_id = %d AND s.category_id = 0
             SET ui.reputation_tier = s.reputation_tier
             WHERE ui.user_id = %d",
            $pageId,
            $userId
        ));
    }

    /**
     * Write a member self-page's `contribution_bonus` (the "Trust Recovery
     * Through Contribution" term, Architecture A) and recompute total_score
     * via the canonical formula. This is an absolute
     * value computed upstream (ContributionRecoveryEvaluator) and clamped
     * before it reaches here. Locks the score row FOR UPDATE to serialise with
     * concurrent vote/endorsement deltas; safe inside an existing transaction.
     *
     * @throws Exception on database failure
     */
    public function applyContributionBonus(int $pageId, float $bonus): void {
        global $wpdb;

        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $now           = current_time('mysql');

        $wpdb->get_results($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_id = %d FOR UPDATE",
            $pageId
        ));

        // contribution_bonus is SET before total_score/reputation_tier so the
        // formula + tier CASE read the NEW value (MySQL evaluates SET clauses
        // left-to-right) — same pattern as deriveAndWriteEndorsementBonus.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET contribution_bonus = %f,
                 total_score         = {$totalScoreSql},
                 reputation_tier     = {$tierSql},
                 last_calculated_at  = %s
             WHERE page_id = %d",
            $bonus,
            $now,
            $pageId
        ));

        if ($result === false) {
            throw new Exception(
                'Failed to apply contribution bonus for page ' . $pageId . ': ' . $wpdb->last_error
            );
        }

        $this->afterSelfPageTierWrite($pageId);

        // Bump the score-cache generation like every other score writer —
        // without this the bonus served a stale getByPageId() score for up
        // to CACHE_TTL (the generation-counter invariant, ScoreRepository:141).
        $this->invalidateCache($pageId);
    }

    /**
     * Write a page's `attestation_bonus` (the Trust Attestation Layer synthesis
     * term — vouch/stand_behind folded into the score, Slice E) and recompute
     * total_score via the canonical formula. Like contribution_bonus this is an
     * absolute value computed upstream (AttestationScoreSynthesis — decay + the
     * §J.4 elite-source cap / diversity multiplier / velocity cap / ceiling) and
     * already bounded before it reaches here. Locks the score row FOR UPDATE to
     * serialise with concurrent vote/endorsement deltas; safe inside an existing
     * transaction. For a member self-page the caller MUST pass
     * MemberSelfPageService::selfPageId($userId), never the raw user id.
     *
     * @throws Exception on database failure
     */
    public function applyAttestationBonus(int $pageId, float $bonus): void {
        global $wpdb;

        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $now           = current_time('mysql');

        $wpdb->get_results($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_id = %d FOR UPDATE",
            $pageId
        ));

        // attestation_bonus is SET before total_score/reputation_tier so the
        // formula + tier CASE read the NEW value (MySQL evaluates SET clauses
        // left-to-right) — same pattern as applyContributionBonus.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET attestation_bonus = %f,
                 total_score        = {$totalScoreSql},
                 reputation_tier    = {$tierSql},
                 last_calculated_at = %s
             WHERE page_id = %d",
            $bonus,
            $now,
            $pageId
        ));

        if ($result === false) {
            throw new Exception(
                'Failed to apply attestation bonus for page ' . $pageId . ': ' . $wpdb->last_error
            );
        }

        $this->afterSelfPageTierWrite($pageId);

        // Bump the score-cache generation like every other score writer
        // (F-87). The caller used to do it only AFTER its next write, so a
        // throw from updateEndorsementCount() left this new bonus behind a
        // stale cached score for up to CACHE_TTL.
        $this->invalidateCache($pageId);
    }

    /**
     * Refresh a page's `endorsement_count` display denorm to an absolute
     * value (the active vouch-attestation count computed upstream). This is
     * what keeps the denorm LIVE on cast/revoke/reaffirm now that the
     * legacy endorsements table is retired: AttestationScoreSynthesis::
     * recomputeFor() calls this alongside applyAttestationBonus on every
     * attestation event, and VoteService::recalculateFromVotes rewrites the
     * same value on full recalcs. Display-only — endorsement_count is not a
     * formula term, so total_score / reputation_tier are untouched. Updates
     * every category row for the page (same WHERE scope as the bonus
     * writers).
     *
     * @throws Exception on database failure
     */
    public function updateEndorsementCount(int $pageId, int $count): void {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET endorsement_count = %d
             WHERE page_id = %d",
            max(0, $count),
            $pageId
        ));

        if ($result === false) {
            throw new Exception(
                'Failed to update endorsement count for page ' . $pageId . ': ' . $wpdb->last_error
            );
        }

        // endorsement_count is part of the cached PageScore (COLUMNS), so
        // this writer invalidates too (F-87).
        $this->invalidateCache($pageId);
    }

    /**
     * Apply a dispute/admin penalty to a member self-page (Architecture A).
     * `$delta` is the score change (negative for a penalty, e.g. -5) and
     * ACCUMULATES into `penalty_adjustment` — the clobber-safe home for
     * non-vote signals, so Slice-2 vote recalcs (which rewrite positive/
     * negative_score) never wipe it. total_score + reputation_tier are
     * recomputed inline via the canonical formula. Replaces the legacy
     * ReputationRepository::adjustScore path. Locks the row FOR UPDATE.
     *
     * @throws Exception on database failure
     */
    /**
     * @return int rows updated. 0 means the page has no score row, so no
     *         penalty landed (F-310: the admin Penalize path refuses that).
     * @throws Exception on a failed UPDATE
     */
    public function applyPenalty(int $pageId, float $delta): int {
        global $wpdb;

        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $now           = current_time('mysql');

        $wpdb->get_results($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_id = %d FOR UPDATE",
            $pageId
        ));

        // penalty_adjustment accumulates (+= delta) and is SET before
        // total_score/reputation_tier so the formula + tier CASE read the
        // NEW value (MySQL evaluates SET clauses left-to-right).
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET penalty_adjustment = penalty_adjustment + %f,
                 total_score         = {$totalScoreSql},
                 reputation_tier     = {$tierSql},
                 last_calculated_at  = %s
             WHERE page_id = %d",
            $delta,
            $now,
            $pageId
        ));

        if ($result === false) {
            throw new Exception(
                'Failed to apply penalty for page ' . $pageId . ': ' . $wpdb->last_error
            );
        }

        $this->afterSelfPageTierWrite($pageId);
        $updated = (int) $result;

        // Bump the score-cache generation like every other score writer —
        // without this a penalty served a stale getByPageId() score for up
        // to CACHE_TTL (the generation-counter invariant, ScoreRepository:141).
        $this->invalidateCache($pageId);

        return $updated;
    }

    /**
     * One-time cutover seed (Architecture A): relocate a member's legacy
     * `bcc_trust_reputation.reputation_score` onto their self-page so the
     * tier is preserved when reads cut over. Ensures the self-page exists,
     * then sets positive/negative_score so the canonical formula reproduces
     * the old score (`pos=(R-50)/2` or `neg=(50-R)/2`), recomputing
     * total_score + reputation_tier inline.
     *
     * Idempotent + safe: only seeds a PRISTINE self-page (no votes, no
     * bonuses) — never clobbers a self-page that has already accrued real
     * reviews/endorsements. Returns true if it seeded, false if skipped.
     */
    public function seedSelfPageFromReputation(int $userId, float $reputationScore): bool {
        $pageId = \BCC\Trust\Core\Services\MemberSelfPageService::selfPageId($userId);
        if ($pageId <= 0) {
            return false;
        }
        $this->createIfNotExists($pageId, $userId);

        $scale    = \BCC\Trust\Core\Services\TrustScoreService::weightScoreScale();
        $delta    = $reputationScore - (float) BCC_TRUST_NEUTRAL_SCORE;
        $positive = $delta >= 0 ? $delta / $scale : 0.0;
        $negative = $delta < 0 ? (-$delta) / $scale : 0.0;

        global $wpdb;
        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $now           = current_time('mysql');

        // positive/negative are SET before total_score/reputation_tier so the
        // formula + tier CASE read the NEW values (MySQL left-to-right SET).
        // The pristine guard makes this a no-op on an already-active self-page.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET positive_score    = %f,
                 negative_score    = %f,
                 total_score       = {$totalScoreSql},
                 reputation_tier   = {$tierSql},
                 last_calculated_at = %s
             WHERE page_id = %d
               AND vote_count = 0 AND positive_score = 0 AND negative_score = 0
               AND contribution_bonus = 0 AND penalty_adjustment = 0",
            $positive,
            $negative,
            $now,
            $pageId
        ));

        $seeded = is_int($result) && $result > 0;
        if ($seeded) {
            // Only mirror when the pristine-guard actually wrote a new tier.
            $this->afterSelfPageTierWrite($pageId);
        }

        return $seeded;
    }

    /**
     * Increment endorsement count atomically.
     */
    public function incrementEndorsementCount(int $pageId): void {
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table}
                 SET endorsement_count = endorsement_count + 1,
                     last_calculated_at = %s
                 WHERE page_id = %d",
                current_time('mysql'),
                $pageId
            )
        );
        $this->invalidateCache($pageId);
    }

    /**
     * Decrement endorsement count atomically, clamped to zero. The column is
     * UNSIGNED, so the clamp comes before the subtraction.
     */
    public function decrementEndorsementCount(int $pageId): void {
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table}
                 SET endorsement_count = GREATEST(endorsement_count, 1) - 1,
                     last_calculated_at = %s
                 WHERE page_id = %d",
                current_time('mysql'),
                $pageId
            )
        );
        $this->invalidateCache($pageId);
    }

    /**
     * Update fraud metadata.
     *
     * @param array<string, mixed> $fraudMetadata
     * @throws RepositoryException on database failure
     */
    public function updateFraudMetadata(int $pageId, array $fraudMetadata): void {
        global $wpdb;

        $result = $wpdb->update(
            $this->table,
            [
                'fraud_metadata' => json_encode($fraudMetadata),
                'last_calculated_at' => current_time('mysql')
            ],
            ['page_id' => $pageId],
            ['%s', '%s'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('ScoreRepository::updateFraudMetadata failed for page ' . $pageId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($pageId);
    }

    /**
     * Delete score (for page deletion).
     *
     * @throws RepositoryException on database failure
     */
    public function delete(int $pageId): void {
        global $wpdb;

        $result = $wpdb->delete(
            $this->table,
            ['page_id' => $pageId],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('ScoreRepository::delete failed for page ' . $pageId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($pageId);
        // A removed self-page row drops its member off the caution list.
        self::bumpCautionListIfSelfPage($pageId);
    }

    /**
     * Delete a member's self-page score row (Architecture A) on user deletion.
     *
     * Scoped to the synthetic self-page row (page_id + category_id = 0) rather
     * than the generic delete(page_id) so it can never touch an entity page.
     * No-op for a non-self-page id (defence-in-depth — onUserDelete always
     * passes MemberSelfPageService::selfPageId()). Bounded by the single
     * page_id + category_id composite key.
     *
     * @throws RepositoryException on database failure
     */
    public function deleteSelfPage(int $pageId): void {
        global $wpdb;

        if (!\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            return;
        }

        $result = $wpdb->delete(
            $this->table,
            ['page_id' => $pageId, 'category_id' => 0],
            ['%d', '%d']
        );

        if ($result === false) {
            throw new RepositoryException('ScoreRepository::deleteSelfPage failed for page ' . $pageId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($pageId);
        // The member's row is gone: drop them off the caution list now. No
        // tier was written, so there is nothing to mirror. (The isSelfPage
        // guard above already ran.)
        ReputationRepository::bumpCautionListGeneration();
    }

    /**
     * Get score distribution by tier.
     *
     * READ MODEL ONLY — DO NOT BYPASS. Counts are aggregated from
     * bcc_page_read_model (single source of truth for tier) and cached
     * for 60s so admin pageloads no longer trigger a full-table scan
     * on every render. Write-path cache invalidation happens via
     * invalidateTierDistributionCache(), fired from read-model sync.
     *
     * @return array<string, int>
     */
    public function getTierDistribution(): array {
        $tiers = ['elite' => 0, 'trusted' => 0, 'neutral' => 0, 'caution' => 0, 'risky' => 0];

        $cacheKey   = 'tier_distribution_v1';
        $cacheGroup = 'bcc_trust_admin';
        $cached = wp_cache_get($cacheKey, $cacheGroup);
        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;
        $readModelTable = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();

        // READ MODEL ONLY — DO NOT BYPASS.
        // F-101: a failed read used to cache all-zero tiers for 60s; it now
        // returns them for this request only.
        try {
            /** @var list<object{reputation_tier: string, cnt: numeric-string}> $rows */
            $rows = self::runRead(
                "SELECT reputation_tier, COUNT(*) as cnt FROM {$readModelTable} GROUP BY reputation_tier",
                __FUNCTION__,
                true
            );
        } catch (RepositoryReadFailure) {
            return $tiers;
        }

        foreach ($rows as $row) {
            if (isset($tiers[$row->reputation_tier])) {
                $tiers[$row->reputation_tier] = (int) $row->cnt;
            }
        }

        wp_cache_set($cacheKey, $tiers, $cacheGroup, 60);
        return $tiers;
    }

    /**
     * Check whether a page's score is changing suspiciously fast.
     *
     * Alerts if the score has moved more than 10 points in a single hour
     * (positive or negative).  The threshold is hard-coded because it is a
     * security parameter, not a UX preference.
     *
     * @param  int   $pageId
     * @return array{alert: bool, points_per_hour: float, direction: string}
     */
    public function checkScoreVelocity(int $pageId): array {
        global $wpdb;

        $votes_table = \BCC\Trust\Core\Database\TableRegistry::votes();

        // Sum of weighted votes cast in the last hour (up = positive, down = negative).
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(CASE WHEN vote_type = 1 THEN weight ELSE 0 END) AS up_weight,
                SUM(CASE WHEN vote_type = -1 THEN weight ELSE 0 END) AS down_weight
             FROM {$votes_table}
             WHERE page_id = %d
               AND status = 1
               AND created_at >= %s",
            $pageId,
            SiteClock::secondsAgo(3600) // F-87 L3: created_at is site-local
        ));

        $netWeight     = (float) ($row->up_weight ?? 0) - (float) ($row->down_weight ?? 0);
        // Mirrors the score formula's weight→score scale (config-sourced).
        $pointsPerHour = abs($netWeight) * \BCC\Trust\Core\Services\TrustScoreService::weightScoreScale();

        $alert     = $pointsPerHour >= 10;
        $direction = $netWeight >= 0 ? 'upward' : 'downward';

        if ($alert) {
            \BCC\Trust\Core\Security\AuditLogger::log('score_velocity_alert', $pageId, [
                'points_per_hour' => $pointsPerHour,
                'direction'       => $direction,
                'net_weight'      => $netWeight,
            ], 'page');
        }

        return [
            'alert'          => $alert,
            'points_per_hour' => $pointsPerHour,
            'direction'      => $direction,
        ];
    }

    /**
     * Analyse voter diversity for a page and return alerts where the
     * distribution looks like coordinated manipulation.
     *
     * Checks:
     *  - IP diversity: >50 % of voters share the same /24 subnet.
     *  - Cohort detection: >60 % of voters registered within the same
     *    7-day window.
     *  - Tier concentration: >70 % of votes come from a single tier.
     *
     * @param  int   $pageId
     * @return string[]  List of alert strings (empty = no issues found).
     */
    public function getVoterDiversityAlerts(int $pageId): array {
        global $wpdb;

        $votes_table = \BCC\Trust\Core\Database\TableRegistry::votes();
        $alerts      = [];

        // ── IP diversity ────────────────────────────────────────────────────
        // Sample-bound: heuristic only needs a representative sample. Without
        // LIMIT a popular page (10k+ votes) would load every row into PHP on
        // every vote-change event, degrading vote-cast latency O(votes_on_page).
        $voterIps = $wpdb->get_results($wpdb->prepare(
            "SELECT voter_user_id, ip_address
             FROM {$votes_table}
             WHERE page_id = %d AND status = 1 AND ip_address IS NOT NULL
             ORDER BY id DESC
             LIMIT 1000",
            $pageId
        ));

        if (count($voterIps) >= 5) {
            $subnetCounts = [];
            foreach ($voterIps as $row) {
                $ip = @inet_ntop($row->ip_address);
                if ($ip && strpos($ip, ':') === false) {
                    // IPv4 — bucket by /24
                    $parts  = explode('.', $ip);
                    $subnet = $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
                } elseif ($ip) {
                    // IPv6 — bucket by first 48 bits (6 hex groups)
                    $packed   = inet_pton($ip);
                    $expanded = $packed !== false ? (inet_ntop($packed) ?: '') : '';
                    $subnet   = substr($expanded, 0, 14) . '::/48';
                } else {
                    continue;
                }
                $subnetCounts[$subnet] = ($subnetCounts[$subnet] ?? 0) + 1;
            }

            if (!empty($subnetCounts)) {
                $maxSubnet      = max($subnetCounts);
                $concentrationRate = $maxSubnet / count($voterIps);
                if ($concentrationRate > 0.50) {
                    $alerts[] = sprintf(
                        'ip_concentration: %.0f%% of voters share the same /24 subnet.',
                        $concentrationRate * 100
                    );
                }
            }
        }

        // ── Registration cohort ─────────────────────────────────────────────
        $voterIds = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT voter_user_id FROM {$votes_table}
             WHERE page_id = %d AND status = 1
             LIMIT 500",
            $pageId
        ));

        if (count($voterIds) >= 5) {
            $placeholders = implode(',', array_fill(0, count($voterIds), '%d'));
            $regDates     = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT user_registered FROM {$wpdb->users}
                     WHERE ID IN ({$placeholders})",
                    $voterIds
                )
            );

            // Bucket by ISO week
            $weekCounts = [];
            foreach ($regDates as $date) {
                $week              = date('o-W', strtotime($date));
                $weekCounts[$week] = ($weekCounts[$week] ?? 0) + 1;
            }

            if (!empty($weekCounts)) {
                $maxWeek = max($weekCounts);
                if ($maxWeek / count($voterIds) > 0.60) {
                    $alerts[] = sprintf(
                        'registration_cohort: %.0f%% of voters registered in the same 7-day window.',
                        ($maxWeek / count($voterIds)) * 100
                    );
                }
            }
        }

        // ── Tier concentration ──────────────────────────────────────────────
        // Architecture A: voters' tiers live on their self-pages
        // (page_id = ID_BASE + voter_user_id), not the retired reputation table.
        if (!empty($voterIds)) {
            $pageIds      = array_map(
                static fn($u): int => \BCC\Trust\Core\Services\MemberSelfPageService::selfPageId((int) $u),
                $voterIds
            );
            $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));
            $tierRows     = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT reputation_tier, COUNT(*) as cnt
                     FROM {$this->table}
                     WHERE page_id IN ({$placeholders}) AND category_id = 0
                     GROUP BY reputation_tier",
                    $pageIds
                )
            );

            if (!empty($tierRows)) {
                $totalTierVoters = array_sum(array_column($tierRows, 'cnt'));
                foreach ($tierRows as $tierRow) {
                    if ($tierRow->cnt / $totalTierVoters > 0.70) {
                        $alerts[] = sprintf(
                            'tier_concentration: %.0f%% of voters are in the "%s" tier.',
                            ($tierRow->cnt / $totalTierVoters) * 100,
                            $tierRow->reputation_tier
                        );
                    }
                }
            }
        }

        if (!empty($alerts)) {
            \BCC\Trust\Core\Security\AuditLogger::log('voter_diversity_alert', $pageId, [
                'alerts' => $alerts,
            ], 'page');
        }

        return $alerts;
    }

    // ======================================================
    // DEFENSE: Score Velocity Cap
    // ======================================================

    /**
     * Track and enforce daily score velocity cap for a page.
     *
     * Records the vote delta for the day and returns the clamped delta
     * if the daily cap would be exceeded.
     *
     * Uses INSERT … ON DUPLICATE KEY UPDATE for atomicity — no
     * read-modify-write race conditions.
     *
     * @param  int   $pageId  Target page.
     * @param  float $delta   Proposed weight delta (always positive).
     * @return float Clamped delta (may be less than $delta if cap is hit).
     */
    public function applyVelocityCap(int $pageId, float $delta): float {
        global $wpdb;

        // Runtime assertion: the FOR UPDATE below is only race-safe inside
        // an outer transaction. Autocommit would release the row lock
        // immediately, letting two concurrent voters both read the same
        // score_delta and both apply a cap-eligible delta, bypassing
        // BCC_TRUST_MAX_SCORE_CHANGE_PER_DAY.
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException(
                'ScoreRepository::applyVelocityCap() must be called inside TransactionManager::run(). '
                . 'Its SELECT ... FOR UPDATE is a no-op under autocommit.'
            );
        }

        $velocityTable = \BCC\Trust\Core\Database\TableRegistry::scoreVelocity();
        $today         = SiteClock::today(); // site-local day, the vote tables' frame
        $maxDaily      = (float) BCC_TRUST_MAX_SCORE_CHANGE_PER_DAY;

        // Ensure the row exists so FOR UPDATE can lock it.
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$velocityTable} (page_id, track_date, score_delta)
             VALUES (%d, %s, 0.0)",
            $pageId,
            $today
        ));

        // Lock the row for the duration of the enclosing transaction to
        // prevent concurrent voters from both reading the same delta and
        // bypassing the cap.
        $currentDelta = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT score_delta FROM {$velocityTable}
             WHERE page_id = %d AND track_date = %s
             FOR UPDATE",
            $pageId,
            $today
        ));

        // Weight→score scale mirrors the canonical formula (config-sourced;
        // 0.6 since Rank Phase 6 — the legacy ×2 died with the old formula).
        $scale       = \BCC\Trust\Core\Services\TrustScoreService::weightScoreScale();
        $scoreImpact = $delta * $scale;
        $remaining   = max(0.0, $maxDaily - ($currentDelta * $scale));

        if ($scoreImpact > $remaining && $remaining > 0) {
            $clampedDelta = $remaining / $scale;

            AuditLogger::log('score_velocity_capped', $pageId, [
                'original_delta'  => round($delta, 4),
                'clamped_delta'   => round($clampedDelta, 4),
                'daily_used'      => round($currentDelta, 4),
                'daily_cap'       => $maxDaily,
            ], 'page');

            $delta = $clampedDelta;
        } elseif ($remaining <= 0) {
            AuditLogger::log('score_velocity_blocked', $pageId, [
                'blocked_delta' => round($delta, 4),
                'daily_used'    => round($currentDelta, 4),
                'daily_cap'     => $maxDaily,
            ], 'page');

            return 0.0;
        }

        // Record the delta — row is guaranteed to exist from INSERT IGNORE above.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$velocityTable}
             SET score_delta = score_delta + %f
             WHERE page_id = %d AND track_date = %s",
            $delta,
            $pageId,
            $today
        ));

        return $delta;
    }

    /**
     * Get page IDs with stale scores (not recalculated within the given interval).
     *
     * OLDEST FIRST, ONE ENTRY PER PAGE (F-86). The hourly sweep runs every
     * hour with a one-hour staleness window and this LIMIT, and the query had
     * no ORDER BY: every page it recalculated was stale again by the next
     * run, so the same lowest-key pages filled every batch and pages past
     * them waited indefinitely. It also returned one row per CATEGORY row,
     * so a multi-category page took several slots and was recalculated more
     * than once per batch (recalculateScore() already rewrites every
     * category row). Grouping by page and ordering by its OLDEST category
     * row (never-calculated first) turns the sweep into a round-robin.
     *
     * Filesort over the stale set, not an index walk: idx_recalculate leads
     * with recalculate_required. The table is one row per page/category, so
     * this stays cheap; an index would be a schema change.
     *
     * @return int[]
     */
    public function getStalePageIds(int $limit = 100): array
    {
        global $wpdb;

        // F-87 L3 / F-222: last_calculated_at is site-local (SiteClock); the
        // boundary is bound from the same frame, not the DB session's NOW().
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT page_id FROM {$this->table}
             WHERE last_calculated_at IS NULL
                OR last_calculated_at < %s
             GROUP BY page_id
             ORDER BY MAX(last_calculated_at IS NULL) DESC, MIN(last_calculated_at) ASC, page_id ASC
             LIMIT %d",
            SiteClock::secondsAgo(3600),
            $limit
        )) ?: []);
    }

    /**
     * Initialize a default score row for a newly created page.
     */
    public function initializeForPage(int $pageId, int $ownerId): bool
    {
        global $wpdb;

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_id = %d",
            $pageId
        ));

        if ($exists) {
            return false;
        }

        $result = $wpdb->insert($this->table, [
            'page_id'          => $pageId,
            'page_owner_id'    => $ownerId,
            'total_score'      => (float) BCC_TRUST_NEUTRAL_SCORE,
            'positive_score'   => 0.0,
            'negative_score'   => 0.0,
            'vote_count'       => 0,
            'unique_voters'    => 0,
            'confidence_score' => 0.0,
            'reputation_tier'  => 'neutral',
        ], ['%d', '%d', '%f', '%f', '%f', '%d', '%d', '%f', '%s']);

        return $result !== false;
    }

    /**
     * Get the owner user ID for a page from the scores table.
     */
    public function getPageOwnerId(int $pageId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT page_owner_id FROM {$this->table} WHERE page_id = %d",
            $pageId
        ));
    }

    // -------------------------------------------------------------------------
    // Admin / repair / moderation operations
    // -------------------------------------------------------------------------

    /**
     * Get page IDs owned by a user.
     *
     * @return int[]
     */
    public function getPageIdsByOwner(int $ownerId): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_owner_id = %d",
            $ownerId
        )));
    }

    /**
     * Get page IDs owned by any of the given users — single query.
     *
     * Replaces the N+1 pattern of calling getPageIdsByOwner() inside a loop
     * (see CronService::dailyFraudRefresh). Chunks the IN list to stay under
     * max_allowed_packet on very large inputs.
     *
     * @param int[] $ownerIds
     * @return int[] Deduplicated list of page IDs.
     */
    public function getPageIdsByOwners(array $ownerIds): array
    {
        if (empty($ownerIds)) {
            return [];
        }

        global $wpdb;

        $clean = array_values(array_unique(array_map('intval', $ownerIds)));
        $pageIds = [];

        foreach (array_chunk($clean, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT page_id FROM {$this->table} WHERE page_owner_id IN ($placeholders)",
                ...$chunk
            ));
            foreach ($rows as $pid) {
                $pageIds[(int) $pid] = true;
            }
        }

        return array_keys($pageIds);
    }

    // overrideScoreByOwner() deleted (Rank Phase 2, audit conflict #11):
    // it wrote the total_score/reputation_tier OUTPUT columns directly,
    // which every recalc recomputes from inputs — the override reverted
    // itself. ModerationService::overrideScore now persists the override
    // as a penalty_adjustment delta (applyPenalty above), a formula input
    // every recalc reproduces.

    /**
     * Get page_ids from the scores table with pagination.
     *
     * @param int $limit  Maximum rows to return (default 1000).
     * @param int $offset Offset for pagination (default 0).
     * @return int[]
     */
    public function getAllPageIds(int $limit = 1000, int $offset = 0): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT page_id FROM {$this->table} ORDER BY page_id ASC LIMIT %d OFFSET %d",
            $limit,
            $offset
        )));
    }

    /**
     * Get score row (raw DB row) for a page.
     *
     * @phpstan-return ScoreRow|null
     */
    public function getRawRow(int $pageId): ?object
    {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT " . self::columns() . " FROM {$this->table} WHERE page_id = %d",
            $pageId
        ));
    }

    /**
     * Update a score row with pre-calculated values (admin repair).
     *
     * Defence-in-depth: clamps total_score / positive_score / negative_score
     * and validates reputation_tier against the whitelist so a bad admin
     * payload cannot persist out-of-range values.
     *
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException on invalid tier.
     */
    public function updateCalculatedScore(int $pageId, array $data): void
    {
        global $wpdb;

        if (isset($data['total_score'])) {
            $data['total_score'] = max(0.0, min(100.0, (float) $data['total_score']));
        }
        if (isset($data['positive_score'])) {
            $data['positive_score'] = max(0.0, (float) $data['positive_score']);
        }
        if (isset($data['negative_score'])) {
            $data['negative_score'] = max(0.0, (float) $data['negative_score']);
        }
        if (isset($data['reputation_tier'])
            && !in_array($data['reputation_tier'], \BCC\Trust\Core\ValueObjects\PageScore::validTiers(), true)
        ) {
            throw new \InvalidArgumentException(
                'Invalid reputation tier: ' . (string) $data['reputation_tier']
            );
        }

        $data['last_calculated_at'] = current_time('mysql');

        $formats = [];
        foreach (array_keys($data) as $field) {
            $formats[] = match ($field) {
                'total_score', 'positive_score', 'negative_score',
                'confidence_score', 'onchain_bonus' => '%f',
                'vote_count', 'unique_voters', 'endorsement_count' => '%d',
                default => '%s',
            };
        }

        $result = $wpdb->update(
            $this->table,
            $data,
            ['page_id' => $pageId],
            $formats,
            ['%d']
        );

        if ($result !== false && $result > 0) {
            $this->invalidateCache($pageId);
            // The admin repair passes reputation_tier here. Unconditional:
            // the mirror copies the stored tier (always correct), and the
            // caution list's order reads total_score too.
            $this->afterSelfPageTierWrite($pageId);
        }
    }

    /**
     * Update page owner in the scores table.
     */
    public function updateOwner(int $pageId, int $ownerId): void
    {
        global $wpdb;

        $wpdb->update(
            $this->table,
            ['page_owner_id' => $ownerId],
            ['page_id' => $pageId],
            ['%d'],
            ['%d']
        );

        $this->invalidateCache($pageId);
        // The caution list is keyed by page_owner_id: a moved self-page row
        // changes which member it names. No tier changed, so no mirror.
        self::bumpCautionListIfSelfPage($pageId);
    }

    /**
     * F-334 owner-0: move a released page's score rows off the owner who
     * lost it — only rows STILL keyed to $fromOwner, so a concurrent claim or
     * admin reassignment that already moved them is never undone.
     *
     * $toOwner is the page's owner after the release: 0 when nobody owns it,
     * or the owner an admin reassigned it to. Returns the rows moved.
     *
     * @throws Exception when the UPDATE did not run
     */
    public function releaseOwner(int $pageId, int $fromOwner, int $toOwner): int
    {
        global $wpdb;

        $moved = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET page_owner_id = %d WHERE page_id = %d AND page_owner_id = %d",
            $toOwner,
            $pageId,
            $fromOwner
        ));
        if ($moved === false) {
            throw new Exception('Failed to release score rows for page ' . $pageId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($pageId);
        if ((int) $moved > 0) {
            // Same reason as updateOwner(): the named member changed.
            self::bumpCautionListIfSelfPage($pageId);
        }

        return (int) $moved;
    }

    /**
     * Do a page's score rows name somebody else than its author? A page
     * without score rows, and one that is gone, has nothing to differ.
     *
     * @throws RepositoryReadFailure when it can't be read
     */
    public function namesAnotherThanTheAuthor(int $pageId): bool
    {
        global $wpdb;

        return self::runReadVar((string) $wpdb->prepare(
            "SELECT s.page_id
               FROM {$this->table} s
               JOIN {$wpdb->posts} p ON p.ID = s.page_id AND p.post_type = 'peepso-page'
              WHERE s.page_id = %d AND s.page_owner_id <> p.post_author
              LIMIT 1",
            $pageId
        ), __FUNCTION__, true) !== null;
    }

    /**
     * Bring a page's score rows to whoever is its author now (0 = nobody).
     *
     * One statement reads the author and writes the rows, so an author who
     * arrives meanwhile is never overwritten by an older answer.
     *
     * @throws RepositoryException when the UPDATE did not run
     */
    public function followTheAuthor(int $pageId): void
    {
        global $wpdb;

        $moved = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} s
               JOIN {$wpdb->posts} p ON p.ID = s.page_id AND p.post_type = 'peepso-page'
                SET s.page_owner_id = p.post_author
              WHERE s.page_id = %d AND s.page_owner_id <> p.post_author",
            $pageId
        ));
        if ($moved === false) {
            throw new RepositoryException('Score rows of page ' . $pageId . ' could not follow its author: ' . $wpdb->last_error);
        }
        $this->invalidateCache($pageId);
    }

    /**
     * Insert a default score row for a page (admin repair).
     *
     * @return bool True on success.
     */
    public function insertDefaultScore(int $pageId, int $ownerId): bool
    {
        global $wpdb;

        $result = $wpdb->insert(
            $this->table,
            [
                'page_id'            => $pageId,
                'page_owner_id'      => $ownerId,
                'total_score'        => (float) BCC_TRUST_NEUTRAL_SCORE,
                'positive_score'     => 0,
                'negative_score'     => 0,
                'vote_count'         => 0,
                'unique_voters'      => 0,
                'confidence_score'   => 0,
                'reputation_tier'    => 'neutral',
                'endorsement_count'  => 0,
                'last_calculated_at' => current_time('mysql'),
            ],
            ['%d', '%d', '%f', '%f', '%f', '%d', '%d', '%f', '%s', '%d', '%s']
        );

        return $result !== false;
    }

    /**
     * Check if a score row exists for a page.
     */
    public function existsForPage(int $pageId): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT page_id FROM {$this->table} WHERE page_id = %d",
            $pageId
        ));
    }

    /**
     * Delete orphaned score rows: PAGE rows whose post no longer exists.
     *
     * ⚠ Member self-page rows (page_id > MemberSelfPageService::ID_BASE —
     * a member's trust row, keyed ID_BASE + user_id) are NEVER posts, so a
     * plain "no matching wp_posts row" test matches EVERY member. They are
     * excluded here; a deleted member's row is removed by deleteSelfPage()
     * on user deletion.
     *
     * Bounded: up to $limit orphaned page ids, all their category rows.
     * MySQL / MariaDB reject LIMIT on a multi-table DELETE (the previous
     * `DELETE s … JOIN … LIMIT` form was a syntax error that deleted
     * nothing and reported 0), so the ids are picked in a materialised
     * derived table — which also lifts the same-table subquery restriction.
     *
     * @return int Rows actually deleted.
     * @throws RepositoryException when the DELETE fails.
     */
    public function deleteOrphaned(int $limit = 1000): int
    {
        global $wpdb;

        $limit  = max(1, min(10000, $limit));
        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table}
             WHERE page_id IN (
                 SELECT page_id FROM (
                     SELECT DISTINCT s.page_id
                     FROM {$this->table} s
                     LEFT JOIN {$wpdb->posts} p ON s.page_id = p.ID
                     WHERE p.ID IS NULL AND s.page_id <= %d
                     LIMIT %d
                 ) orphan_ids
             )",
            \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE,
            $limit
        ));

        if ($result === false) {
            throw new RepositoryException('ScoreRepository::deleteOrphaned failed: ' . $wpdb->last_error);
        }

        return (int) $result;
    }

    /**
     * Count orphaned PAGE score rows (bounded). Same definition as
     * deleteOrphaned(): member self-page rows are never counted.
     */
    public function countOrphaned(int $limit = 10000): int
    {
        global $wpdb;

        $limit = max(1, min(100000, $limit));
        // Use a bounded subquery so the COUNT cannot runaway on a huge
        // table. Returns up to $limit — callers treat "== $limit" as
        // "at least this many" for display purposes.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (
                SELECT s.page_id
                FROM {$this->table} s
                LEFT JOIN {$wpdb->posts} p ON s.page_id = p.ID
                WHERE p.ID IS NULL AND s.page_id <= %d
                LIMIT %d
             ) t",
            \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE,
            $limit
        ));
    }

    /**
     * Check if the scores table exists.
     */
    public function tableExists(): bool
    {
        return \BCC\Trust\Core\Database\TableRegistry::exists($this->table);
    }

    /**
     * Get pages with mismatched owners (scores vs posts table).
     *
     * @return object[]
     */
    public function getMismatchedOwners(int $limit = 500): array
    {
        global $wpdb;

        // Bounded admin-invoked read so the dashboard cannot drag every
        // mismatched row into PHP memory on a large install. 500 is the
        // default surface area; callers may widen within the hard cap.
        $limit = max(1, min(5000, $limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT s.page_id, p.post_title, s.page_owner_id as score_owner, p.post_author as post_author
             FROM {$this->table} s
             JOIN {$wpdb->posts} p ON s.page_id = p.ID
             WHERE s.page_owner_id != p.post_author
             LIMIT %d",
            $limit
        )) ?: [];
    }

    /**
     * Get PeepSo pages missing from the scores table — cursor paginated.
     *
     * SAFETY: previously unbounded LEFT JOIN scan across wp_posts. On bulk
     * imports this OOMs PHP and locks MySQL during the join. Always call
     * with $afterId looped.
     *
     * @param int $afterId Return rows with p.ID > this. Pass 0 to start.
     * @param int $limit   Max rows per page (default 200, capped at 1000).
     * @return object[]
     * @phpstan-return list<object{
     *   ID: int|numeric-string,
     *   post_title: string,
     *   post_author: int|numeric-string
     * }>
     */
    public function getMissingPages(int $afterId = 0, int $limit = 200): array
    {
        global $wpdb;

        $limit = max(1, min($limit, 1000));

        return $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, p.post_author
             FROM {$wpdb->posts} p
             LEFT JOIN {$this->table} s ON p.ID = s.page_id
             WHERE p.post_type = %s
               AND s.page_id IS NULL
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            'peepso-page',
            $afterId,
            $limit
        )) ?: [];
    }

    /**
     * Reset quarantined pages for retry.
     *
     * @return int Number of rows reset.
     */
    public function resetQuarantinedPages(int $maxFailures): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET recalc_failures = 0,
                 recalculate_required = 1
             WHERE recalc_failures >= %d",
            $maxFailures
        ));
    }

    /**
     * Get page IDs flagged for recalculation.
     *
     * @return int[]
     */
    public function getFlaggedPageIds(int $maxFailures, int $limit): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT page_id FROM {$this->table}
             WHERE recalculate_required = 1
               AND recalc_failures < %d
             ORDER BY last_calculated_at ASC
             LIMIT %d",
            $maxFailures,
            $limit
        )));
    }

    /**
     * Total rows currently flagged for authoritative recalculation.
     *
     * Used by the bcc-core health dashboard to surface queue depth.
     * Bounded by a single aggregate COUNT over the dedicated
     * idx_recalculate index, so it is safe to call synchronously on
     * admin-dashboard requests. Returns 0 on DB error — the caller
     * (RecalcQueueReadService) is documented as non-throwing.
     */
    public function countPendingRecalc(): int
    {
        global $wpdb;

        $count = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->table} WHERE recalculate_required = 1"
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Increment recalculation failure counter for a page.
     */
    public function incrementRecalcFailures(int $pageId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET recalc_failures = recalc_failures + 1
             WHERE page_id = %d",
            $pageId
        ));
    }

    /**
     * Get the current recalc_failures count for a page.
     */
    public function getRecalcFailures(int $pageId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT recalc_failures FROM {$this->table} WHERE page_id = %d LIMIT 1",
            $pageId
        ));
    }

    /**
     * Set a bonus column and recompute total_score atomically.
     *
     * @param int    $pageId  Target page.
     * @param string $column  Bonus column name (must be 'onchain_bonus').
     * @param float  $value   New value for the bonus column.
     * @return bool True when the page's rows hold the value; false on failure or without a row.
     */
    public function applyBonusColumn(int $pageId, string $column, float $value): bool
    {
        global $wpdb;

        // Whitelist columns to prevent SQL injection
        $allowed = ['onchain_bonus'];
        if (!in_array($column, $allowed, true)) {
            return false;
        }

        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());
        $roundedValue  = round($value, 2);
        $now           = current_time('mysql');

        // SET semantics: the caller (ScoreContributorService) receives a
        // final authoritative value from the external contributor (e.g.
        // BonusService::recomputeAndApply, which sums signals + claims and
        // passes the total). The earlier additive form caused monotonic
        // inflation because every sync re-added the same combined total —
        // see the onchain contract comment that explicitly documents SET
        // semantics. Aggregation of multiple sources is now the caller's
        // responsibility, not the repository's.
        //
        // reputation_tier is recomputed inline alongside total_score (same as
        // applyAttestationBonus / applyPenalty). Without it an onchain bonus
        // could lift total_score past a tier threshold while the tier denorm
        // stayed stale — the zero-vote recalc fast path never recomputes it,
        // so the stale tier would persist to disk + the read model. The bonus
        // column is SET first so the formula + tier CASE read the NEW value
        // (MySQL evaluates SET clauses left-to-right). [audit M-B3]
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET {$column}         = %f,
                 total_score       = {$totalScoreSql},
                 reputation_tier   = {$tierSql},
                 last_calculated_at = %s
             WHERE page_id = %d",
            $roundedValue,
            $now,
            $pageId
        ));

        // SECURITY: distinguish a DB error (false) from "no row changed" (0).
        // 0 is one of two things. The page has no score row: the bonus would
        // be silently lost, so return false and let the caller create the row
        // and retry (see ScoreContributorService). Or the rows already hold
        // exactly these values, as when the same bonus is written twice within
        // one second (last_calculated_at counts whole seconds): that is done.
        if ($result === false) {
            return false;
        }

        if ($result > 0 || $this->holdsBonus($pageId, $column, $roundedValue)) {
            // Mirror the (possibly changed) self-page tier into user_info, as
            // applyAttestationBonus / applyPenalty do — otherwise an onchain
            // bonus on a member self-page leaves the user_info tier denorm
            // stale. No-op for non-self-pages. [audit M-B3]
            $this->afterSelfPageTierWrite($pageId);
            $this->invalidateCache($pageId);
            return true;
        }
        return false;
    }

    /**
     * Has the page a score row, and does every one of its rows hold $value in
     * $column? A read that failed answers false: not known to be written.
     *
     * LOCK IN SHARE MODE, so a value another request has just committed is
     * seen as well: a plain read inside the caller's transaction may answer
     * from an older snapshot than the UPDATE saw.
     *
     * @param string $column A column {@see applyBonusColumn()} has already checked.
     */
    private function holdsBonus(int $pageId, string $column, float $value): bool
    {
        global $wpdb;

        try {
            // MIN over no row is NULL.
            $all = self::runReadVar(
                (string) $wpdb->prepare(
                    "SELECT MIN({$column} = %f) FROM {$this->table} WHERE page_id = %d LOCK IN SHARE MODE",
                    $value,
                    $pageId
                ),
                __FUNCTION__,
                true
            );
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return false; // logged by runReadVar()
        }

        return (string) $all === '1';
    }

    /**
     * Is the §J.12 elite-eligibility gate usable on THIS database?
     *
     * False while plugin code is running ahead of its schema — the window
     * documented on TableRegistry::columnExists(). Callers use it to drop the
     * gate from their SQL rather than fail the write.
     *
     * Cheap: one SHOW COLUMNS per request at worst, nothing once the positive
     * answer is object-cached, and never per-write — each write reads the
     * memoized boolean once while building its statement.
     */
    public static function eliteGateAvailable(): bool
    {
        return \BCC\Trust\Core\Database\TableRegistry::columnExists(
            \BCC\Trust\Core\Database\TableRegistry::scores(),
            'elite_eligible'
        );
    }

    /**
     * Persist the §J.12 elite-eligibility gate for a page.
     *
     * Writes to ALL category rows (`WHERE page_id = %d`, no category filter),
     * matching applyPenalty / applyAttestationBonus. Eligibility is a
     * page-level property; scoping this to category_id = 0 would let the
     * per-category rows resolve a different tier from the same gate.
     *
     * Stamping `elite_eligible_at` also retires that row from the grandfather
     * clause in TrustScoreService::tierSql() — an unevaluated row counts as
     * eligible so that deploying the column is not itself a mass demotion.
     *
     * Does NOT recompute reputation_tier: flipping the flag only changes what
     * the NEXT write computes. Callers that need the tier to reflect the new
     * gate immediately must follow with refreshTier().
     *
     * @param string $nowMysql UTC 'Y-m-d H:i:s' evaluation timestamp.
     * @return bool True when the row now holds the intended verdict — whether
     *              or not this call was the one that changed it. False ONLY on
     *              a genuine persistence failure (schema missing, SQL error).
     */
    public function setEliteEligibility(int $pageId, bool $eligible, string $nowMysql): bool
    {
        global $wpdb;

        // Schema not migrated yet — report FAILURE rather than claim a write
        // that did not happen. Callers (EliteEligibilityService, the backfill)
        // treat false as "retry later", so the gate is populated by the first
        // evaluation after dbDelta lands instead of being silently skipped.
        if (!self::eliteGateAvailable()) {
            return false;
        }

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET elite_eligible    = %d,
                 elite_eligible_at = %s
             WHERE page_id = %d",
            $eligible ? 1 : 0,
            $nowMysql,
            $pageId
        ));

        // $wpdb->query returns false on a real SQL error, otherwise the number
        // of CHANGED rows (WordPress does not set CLIENT_FOUND_ROWS). Only the
        // former is a failure.
        if ($result === false) {
            return false;
        }

        // Zero changed rows means the row already held this exact verdict and
        // timestamp — an idempotent re-affirmation, which is SUCCESS. Treating
        // it as failure (as this did until #130) made every same-second
        // re-evaluation report a bogus `schema_unavailable` degradation and
        // aborted the backfill loop mid-drain.
        if ($result > 0) {
            $this->invalidateCache($pageId);
        }
        return true;
    }

    /**
     * Recompute total_score + reputation_tier in place, without changing any
     * score component.
     *
     * Exists because a gate DOWNGRADE is otherwise invisible: setting
     * elite_eligible to 0 changes what the tier CASE would produce, but no
     * write happens until something else touches the row, so a dormant page
     * stays elite indefinitely. This is the eligibility sweep's write
     * primitive.
     *
     * @return bool True when a row was updated.
     */
    public function refreshTier(int $pageId): bool
    {
        global $wpdb;

        $totalScoreSql = \BCC\Trust\Core\Services\TrustScoreService::formulaSql();
        $tierSql       = \BCC\Trust\Core\Services\TrustScoreService::tierSql($totalScoreSql, null, self::eliteGateAvailable());

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET total_score        = {$totalScoreSql},
                 reputation_tier    = {$tierSql},
                 last_calculated_at = %s
             WHERE page_id = %d",
            current_time('mysql'),
            $pageId
        ));

        if ($result === false) {
            return false;
        }

        if ($result > 0) {
            $this->afterSelfPageTierWrite($pageId);
            $this->invalidateCache($pageId);
            return true;
        }
        return false;
    }

    /**
     * Work-list for the nightly elite-eligibility sweep.
     *
     * Only rows at or above the elite score threshold are worth evaluating —
     * below it the gate cannot change the tier, so evaluating them would burn
     * the whole sweep budget on pages whose answer is irrelevant. Ordered by
     * staleness (never-evaluated first) so the backfill and the steady-state
     * sweep share one query shape.
     *
     * @param string $staleBefore UTC 'Y-m-d H:i:s'; rows evaluated before this
     *                            (or never) are returned.
     * @return int[] Distinct page IDs.
     */
    public function listPagesForEliteSweep(int $minScore, string $staleBefore, int $limit, int $offset = 0): array
    {
        global $wpdb;

        // Pre-migration the staleness column does not exist, so there is
        // nothing to sweep and the query itself would be invalid. An empty
        // work-list makes the sweep a clean no-op until dbDelta lands.
        if (!self::eliteGateAvailable()) {
            return [];
        }

        $limit  = max(1, min(1000, $limit));
        $offset = max(0, $offset);

        /** @var list<int|numeric-string>|null $rows */
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT page_id
             FROM {$this->table}
             WHERE total_score >= %d
               AND (elite_eligible_at IS NULL OR elite_eligible_at < %s)
             ORDER BY page_id ASC
             LIMIT %d OFFSET %d",
            $minScore,
            $staleBefore,
            $limit,
            $offset
        ));

        if (!is_array($rows)) {
            return [];
        }

        return array_map('intval', $rows);
    }

    /**
     * Clear the recalculation flag for a page (quarantine).
     */
    public function clearRecalcFlag(int $pageId): void
    {
        global $wpdb;

        $wpdb->update(
            $this->table,
            ['recalculate_required' => 0],
            ['page_id' => $pageId],
            ['%d'],
            ['%d']
        );
    }

    /**
     * Acquire row-level locks on ALL score rows for a page.
     *
     * Used by recalculateScore() to serialize with concurrent applyVoteDelta()
     * calls that target any category row for this page.
     *
     * MUST be called inside a TransactionManager::run() closure.
     *
     * FAIL-CLOSED. The old `get_results() ?: []` turned a failed lock read
     * (a lock-wait timeout or deadlock is the likely one here) into "this
     * page has no score rows". recalculateScore() then skipped the locked
     * UPDATE path and REPLACEd the row rebuilt from defaults, without the
     * lock it believed it held. A failed read now throws, so the caller's
     * transaction rolls back and nothing is written.
     *
     * @param int $pageId
     * @return object[]  Array of locked row objects (page_id, category_id).
     * @phpstan-return list<object{page_id: int|numeric-string, category_id: int|numeric-string}>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function lockAllForPage( int $pageId ): array {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT page_id, category_id FROM {$this->table} WHERE page_id = %d FOR UPDATE",
            $pageId
        );

        /** @var list<object{page_id: int|numeric-string, category_id: int|numeric-string}> $rows */
        $rows = self::runRead((string) $sql, __FUNCTION__, true);

        return $rows;
    }

    /**
     * Clear the recalculation flag AND reset recalc_failures atomically.
     *
     * Used inside a FOR UPDATE transaction after a successful recalculation
     * to prevent the race where a live vote sets the flag between COMMIT
     * and an external flag-clear.
     *
     * @param int $pageId
     */
    public function clearRecalcFlagAndFailures( int $pageId ): void {
        global $wpdb;

        $wpdb->update(
            $this->table,
            ['recalculate_required' => 0, 'recalc_failures' => 0],
            ['page_id' => $pageId],
            ['%d', '%d'],
            ['%d']
        );
    }
}