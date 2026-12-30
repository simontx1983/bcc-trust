<?php
/**
 * Attestor Reliability Cache Repository — §J.3.2 self-mirror memoization
 * (Slice 3).
 *
 * DB access layer for bcc_attestor_reliability_cache. One other file reads
 * the table: AttestationRepository::listDistinctAttestorIdsAfter(), the
 * sweep's work list. The daily `bcc_attestor_reliability_sweep` cron is the
 * only one that saves rows (upsert); deleting an account deletes its row
 * (deleteForUser). The read paths (/me/reliability,
 * ReliabilityStandingComputer) call getByUserId() read-only and fall back to
 * a live compute on cache miss.
 *
 * §5 cache invalidation: getByUserId is generation-keyed (the generation
 * counter is bumped atomically on every upsert), mirroring
 * ScoreRepository — old entries are orphaned rather than deleted, so
 * there is no stale-read window and no cache stampede.
 *
 * @package BCC\Trust\Core\Repositories
 * @since V2 Trust Attestation Layer (Slice 3, 2026-06-28)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ReliabilityCacheRow object{
 *   user_id: int|numeric-string,
 *   operator_reliability: float|numeric-string,
 *   reliability_standing: string,
 *   consensus_reliability: float|numeric-string,
 *   early_read_accuracy: float|numeric-string,
 *   attestation_count: int|numeric-string,
 *   trend: string,
 *   reliability_baseline: float|numeric-string,
 *   baseline_at: string|null,
 *   targets_disputed_and_upheld: int|numeric-string,
 *   targets_disputed_and_dismissed: int|numeric-string,
 *   targets_received_further_attestations: int|numeric-string,
 *   targets_clean_and_active: int|numeric-string,
 *   computed_at: string
 * }
 */
final class AttestorReliabilityCacheRepository
{
    use \BCC\Trust\Onchain\Repositories\GuardsReadFailures;

    /** Explicit column list for bcc_attestor_reliability_cache (no SELECT *). */
    private const COLUMNS = 'user_id, operator_reliability, reliability_standing, consensus_reliability, early_read_accuracy, attestation_count, trend, reliability_baseline, baseline_at, targets_disputed_and_upheld, targets_disputed_and_dismissed, targets_received_further_attestations, targets_clean_and_active, computed_at';

    /** Cache group for reliability-cache reads. */
    private const CACHE_GROUP = 'bcc_trust_reliability_cache';

    /** Cache TTL in seconds. */
    private const CACHE_TTL = 300;

    private string $table;

    public function __construct()
    {
        $this->table = TableRegistry::attestorReliabilityCache();
    }

    /** @var array<int, int> Request-scoped generation memo to avoid repeated DB hits. */
    private array $generationCache = [];

    /**
     * Read the cached reliability row for an attestor. Generation-keyed
     * (§5): the cron's upsert bumps the generation, so a read after a
     * write always lands on a fresh cache key. Returns null when no row
     * exists yet (operator not yet swept) — the caller falls back to a
     * live compute.
     *
     * @param bool $throwOnReadFailure false: a failed read answers null, like
     *     "no row yet". The sweep passes true: it carries the comparison
     *     figure over from this row, so it must not mistake one for the other.
     * @return object|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure only with $throwOnReadFailure
     */
    public function getByUserId(int $userId, bool $throwOnReadFailure = false): ?object
    {
        if ($userId <= 0) {
            return null;
        }

        global $wpdb;

        $gen      = $this->getCacheGeneration($userId);
        $cacheKey = 'reliability_' . $userId . '_g' . $gen;
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);

        if ($cached !== false) {
            return $cached === 'null' ? null : $cached;
        }

        // F-101: a failed read used to be cached as 'null' (no reliability
        // row) for CACHE_TTL; it now reads as null for this call only.
        try {
            $rows = self::runRead((string) $wpdb->prepare(
                "SELECT " . self::COLUMNS . " FROM {$this->table} WHERE user_id = %d LIMIT 1",
                $userId
            ), __FUNCTION__, true);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            if ($throwOnReadFailure) {
                throw $e;
            }
            return null;
        }
        $row = $rows[0] ?? null;

        if (!is_object($row)) {
            wp_cache_set($cacheKey, 'null', self::CACHE_GROUP, self::CACHE_TTL);
            return null;
        }

        wp_cache_set($cacheKey, $row, self::CACHE_GROUP, self::CACHE_TTL);
        return $row;
    }

    /**
     * Upsert one attestor's recomputed reliability snapshot. Called by
     * the daily sweep only. INSERT … ON DUPLICATE KEY UPDATE on the
     * user_id PRIMARY KEY.
     *
     * The four `$outcomes` counts are the classifier's
     * track_record['outcomes'] breakdown — persisted so a cache HIT on
     * the read path serves the same track_record as a cache MISS.
     * $consensusReliability / $earlyReadAccuracy are the §J.3.2.1 Early
     * Read sub-tracks (Slice 4) — written to the existing columns so a
     * SELF-ONLY cache HIT serves the same sub-track values as a MISS.
     *
     * Bumps the cache generation after the write so the next getByUserId
     * for this user re-reads from the DB.
     *
     * Answers whether the row was saved. False: the row they had stays, and
     * the caller must not count the member as done.
     *
     * @param array{
     *   targets_disputed_and_upheld: int,
     *   targets_disputed_and_dismissed: int,
     *   targets_received_further_attestations: int,
     *   targets_clean_and_active: int
     * } $outcomes
     */
    public function upsert(
        int $userId,
        float $reliability,
        string $standing,
        int $attestationCount,
        string $trend,
        float $baseline,
        ?string $baselineAt,
        array $outcomes,
        string $computedAtMysqlUtc,
        float $consensusReliability,
        float $earlyReadAccuracy
    ): bool {
        if ($userId <= 0) {
            return false;
        }

        global $wpdb;

        $saved = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->table}
                    (user_id, operator_reliability, reliability_standing,
                     consensus_reliability, early_read_accuracy,
                     attestation_count, trend, reliability_baseline,
                     baseline_at,
                     targets_disputed_and_upheld, targets_disputed_and_dismissed,
                     targets_received_further_attestations, targets_clean_and_active,
                     computed_at)
                 VALUES (%d, %f, %s, %f, %f, %d, %s, %f, %s, %d, %d, %d, %d, %s)
                 ON DUPLICATE KEY UPDATE
                     operator_reliability  = VALUES(operator_reliability),
                     reliability_standing  = VALUES(reliability_standing),
                     consensus_reliability = VALUES(consensus_reliability),
                     early_read_accuracy   = VALUES(early_read_accuracy),
                     attestation_count     = VALUES(attestation_count),
                     trend                 = VALUES(trend),
                     reliability_baseline  = VALUES(reliability_baseline),
                     baseline_at           = VALUES(baseline_at),
                     targets_disputed_and_upheld           = VALUES(targets_disputed_and_upheld),
                     targets_disputed_and_dismissed        = VALUES(targets_disputed_and_dismissed),
                     targets_received_further_attestations = VALUES(targets_received_further_attestations),
                     targets_clean_and_active              = VALUES(targets_clean_and_active),
                     computed_at           = VALUES(computed_at)",
                $userId,
                $reliability,
                $standing,
                $consensusReliability,
                $earlyReadAccuracy,
                $attestationCount,
                $trend,
                $baseline,
                $baselineAt,
                (int) ($outcomes['targets_disputed_and_upheld'] ?? 0),
                (int) ($outcomes['targets_disputed_and_dismissed'] ?? 0),
                (int) ($outcomes['targets_received_further_attestations'] ?? 0),
                (int) ($outcomes['targets_clean_and_active'] ?? 0),
                $computedAtMysqlUtc
            )
        );
        if ($saved === false) {
            return false;
        }

        $this->bumpCacheGeneration($userId);
        return true;
    }

    /**
     * Delete the row of an account that is being (or has been) deleted.
     *
     * Leaves the cache generation alone: without an object cache a bump
     * writes an option row named after the account, and nobody reads the
     * figures of a deleted one.
     *
     * @return bool whether the DELETE ran; no row to delete is true as well
     */
    public function deleteForUser(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }

        global $wpdb;

        return $wpdb->delete($this->table, ['user_id' => $userId], ['%d']) !== false;
    }

    /**
     * List the stalest-by-computed_at user_ids already present in the
     * cache. Bounded (§4) by $limit. Stale-first ordering uses the
     * idx_computed key. Used to refresh existing rows oldest-first; the
     * cron's primary work-list is the DISTINCT attestor cursor in
     * AttestationRepository (which also discovers never-swept operators).
     *
     * @return list<int>
     */
    public function listStalestUserIds(int $limit): array
    {
        $limit = max(1, min(5000, $limit));

        global $wpdb;

        $rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT user_id FROM {$this->table}
                 ORDER BY computed_at ASC
                 LIMIT %d",
                $limit
            )
        );

        $out = [];
        foreach ($rows as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $out[] = $intId;
            }
        }
        return $out;
    }

    // ── Generation-counter cache helpers (§5) ──────────────────────────

    /**
     * Current cache generation for an attestor. Persistent object cache
     * reads from wp_cache; otherwise from wp_options via the atomic
     * counter. Request-scoped memo avoids repeated lookups.
     */
    private function getCacheGeneration(int $userId): int
    {
        if (isset($this->generationCache[$userId])) {
            return $this->generationCache[$userId];
        }

        if (wp_using_ext_object_cache()) {
            // Seeds an evicted key from the clock, never 0 (F-87 pattern).
            // The wp_options counter below doesn't evict and stays as is.
            $result = \BCC\Trust\Core\Support\CacheGeneration::get('reliability_gen_' . $userId, self::CACHE_GROUP);
            $this->generationCache[$userId] = $result;
            return $result;
        }

        global $wpdb;
        $optionName = '_bcc_reliability_gen_' . $userId;
        /** @var string|null $val */
        $val = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $optionName
        ));
        $result = $val !== null ? (int) $val : 0;
        $this->generationCache[$userId] = $result;
        return $result;
    }

    /**
     * Bump the cache generation for an attestor. Persistent object cache:
     * CacheGeneration::bump(). Otherwise: INSERT … ON DUPLICATE KEY UPDATE
     * in wp_options.
     */
    private function bumpCacheGeneration(int $userId): void
    {
        unset($this->generationCache[$userId]);

        if (wp_using_ext_object_cache()) {
            \BCC\Trust\Core\Support\CacheGeneration::bump('reliability_gen_' . $userId, self::CACHE_GROUP);
            return;
        }

        global $wpdb;
        $optionName = '_bcc_reliability_gen_' . $userId;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, '1', 'no')
             ON DUPLICATE KEY UPDATE option_value = option_value + 1",
            $optionName
        ));
    }
}
