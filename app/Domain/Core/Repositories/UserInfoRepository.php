<?php
/**
 * User Info Repository
 * 
 * Handles database operations for user_info table
 * Uses config constants for thresholds and limits
 * 
 * @package BCC\Trust\Core\Repositories
 * @version 2.1.0
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Exceptions\RepositoryException;

if (!defined('ABSPATH')) exit;

/**
 * Row shape returned by bcc_trust_user_info reads.
 *
 * $wpdb->get_row() returns all scalar columns as string|null unless the
 * repository explicitly casts them. Downstream code treats numeric columns
 * as numbers via loose comparison — we still annotate as int|float|string
 * where a cast is not performed to keep the shape truthful.
 *
 * @phpstan-type UserInfoRow object{
 *   id: int|numeric-string,
 *   user_id: int|numeric-string,
 *   user_login: string,
 *   user_email: string,
 *   display_name: string,
 *   registered: string|null,
 *   usr_last_activity: string|null,
 *   usr_views: int|numeric-string,
 *   usr_likes: int|numeric-string,
 *   usr_role: string|null,
 *   fraud_score: int|numeric-string,
 *   peak_fraud_score: int|numeric-string,
 *   trust_rank: float|numeric-string,
 *   risk_level: string|null,
 *   is_suspended: int|numeric-string,
 *   is_verified: int|numeric-string,
 *   votes_cast: int|numeric-string,
 *   endorsements_given: int|numeric-string,
 *   automation_score: int|numeric-string,
 *   behavior_score: int|numeric-string,
 *   device_fraud_probability: float|numeric-string,
 *   signals_updated_at: string|null,
 *   pages_owned: int|numeric-string,
 *   groups_owned: int|numeric-string,
 *   posts_created: int|numeric-string,
 *   comments_made: int|numeric-string,
 *   last_login: string|null,
 *   last_ip_address: string|null,
 *   device_fingerprint: string|null,
 *   risk_label: string,
 *   risk_color: string,
 *   fraud_triggers: string|null,
 *   page_ids_owned: string|null,
 *   reputation_tier: string,
 *   created_at: string,
 *   updated_at: string
 * }
 */
class UserInfoRepository {

    /** Explicit column list for bcc_trust_user_info table. */
    private const COLUMNS = 'id, user_id, user_login, user_email, display_name, registered, usr_last_activity, usr_views, usr_likes, usr_role, fraud_score, peak_fraud_score, trust_rank, risk_level, is_suspended, is_verified, votes_cast, endorsements_given, automation_score, behavior_score, device_fraud_probability, signals_updated_at, pages_owned, groups_owned, posts_created, comments_made, last_login, last_ip_address, device_fingerprint, risk_label, risk_color, fraud_triggers, page_ids_owned, reputation_tier, created_at, updated_at';

    private string $table;

    private int $fraudHigh;

    public function __construct() {
        $this->table     = \BCC\Trust\Core\Database\TableRegistry::userInfo();
        $this->fraudHigh = BCC_TRUST_FRAUD_HIGH;
    }
    
    /**
     * Get user info by user ID. FAIL-OPEN: a read failure returns null, the
     * same as "no row" (not cached; see below). For callers where an unknown
     * answer must not read as "no row", use getByUserIdOrThrow().
     *
     * @phpstan-return UserInfoRow|null
     */
    public function getByUserId(int $userId): ?object {
        try {
            return $this->getByUserIdOrThrow($userId);
        } catch (RepositoryException) {
            return null; // logged and not cached by getByUserIdOrThrow()
        }
    }

    /**
     * Get user info by user ID, telling "no row" (null) apart from "could not
     * read" (exception). Used by the suspension check, which must fail CLOSED
     * on a read it cannot trust.
     *
     * @phpstan-return UserInfoRow|null
     * @throws RepositoryException when the read failed; nothing is cached
     */
    public function getByUserIdOrThrow(int $userId): ?object {
        $cached = wp_cache_get('user_info_' . $userId, 'bcc_trust');
        if ($cached !== false) {
            return $cached ?: null;
        }

        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$this->table} WHERE user_id = %d",
            $userId
        );

        // ⚠ A FAILED read is never cached. It used to be: get_row() returns
        // null on a database error exactly as it does for "no row", and that
        // null was cached as "no row" for BCC_TRUST_CACHE_USER (5 minutes).
        // One blip therefore made the user read as NOT suspended (and with
        // no trust data) for five minutes, everywhere suspension is checked.
        // A failed read now THROWS and is not cached, so the very next call
        // retries. Same trust test as HiddenActivityRepository::runRead() /
        // bcc-core runProbe(): query() can fail WITHOUT setting last_error,
        // so both signals are checked.
        $this->clearLastError();
        $ok = $wpdb->query($sql);
        if ($ok === false || $this->lastReadFailed()) {
            $error = (string) $wpdb->last_error;
            \BCC\Core\Log\Logger::error('[UserInfoRepository] user_info read failed; not cached', [
                'user_id' => $userId,
                'error'   => $error,
            ]);
            throw new RepositoryException('user_info read failed for user ' . $userId . ($error !== '' ? ': ' . $error : ''));
        }
        // ⚠ NOT get_row(null): real wpdb::get_row() with no query returns
        // null without reading anything. A successful query() leaves the
        // rows in the public $last_result (the same buffer get_var()/
        // get_col() read), so read the first one from there.
        $first = $wpdb->last_result[0] ?? null;
        /** @phpstan-var UserInfoRow|null $result */
        $result = is_object($first) ? $first : null;

        // Cache for 5 minutes; store empty string for null to distinguish from cache miss
        wp_cache_set('user_info_' . $userId, $result ?: '', 'bcc_trust', BCC_TRUST_CACHE_USER);

        return $result;
    }

    /** Members per prime read; a longer list is read in chunks of this size. */
    private const PRIME_CHUNK = 200;

    /** Rows per read of allSuspendedOrUnknown(). */
    public const SUSPENDED_BATCH = 500;

    /**
     * Fill the user_info cache for a list of members in one read, so a list
     * that then asks getByUserIdOrThrow() for each member (the suspension
     * check behind every member's `flags`) is answered from the cache, not
     * with one query per member.
     *
     * Only members with NO cache entry are read. An entry already there (a
     * row, or '' for "no row") is left exactly as it is.
     *
     * ⚠ Caches exactly what getByUserIdOrThrow() caches, and only after a
     * read it can trust (the same check: query() false, or last_error set):
     * the row, or '' for a member with no row, under the same key and TTL,
     * so every existing invalidation of that key applies. A read that fails
     * caches NOTHING and is logged; each member then falls back to its own
     * read, which fails closed as before. wp_cache_set, never wp_cache_add.
     *
     * @param list<int> $userIds
     */
    public function primeByUserIds(array $userIds): void {
        $misses = [];
        foreach ($userIds as $raw) {
            $id = (int) $raw;
            if ($id > 0 && !isset($misses[$id]) && wp_cache_get('user_info_' . $id, 'bcc_trust') === false) {
                $misses[$id] = $id;
            }
        }
        if ($misses === []) {
            return;
        }

        global $wpdb;
        foreach (array_chunk(array_values($misses), self::PRIME_CHUNK) as $chunk) {
            $sql = $wpdb->prepare(
                'SELECT ' . self::COLUMNS . " FROM {$this->table} WHERE user_id IN ("
                    . implode(',', array_fill(0, count($chunk), '%d')) . ')',
                ...$chunk
            );
            if (!is_string($sql) || $sql === '') {
                continue;
            }

            $this->clearLastError();
            $ok = $wpdb->query($sql);
            if ($ok === false || $this->lastReadFailed()) {
                \BCC\Core\Log\Logger::error('[UserInfoRepository] user_info prime read failed; nothing cached', [
                    'user_count' => count($chunk),
                    'error'      => (string) $wpdb->last_error,
                ]);
                continue;
            }

            // The first row per member, as getByUserIdOrThrow() takes it.
            $found = [];
            foreach ((array) $wpdb->last_result as $row) {
                if (is_object($row) && isset($row->user_id)) {
                    $found[(int) $row->user_id] ??= $row;
                }
            }
            foreach ($chunk as $id) {
                wp_cache_set('user_info_' . $id, $found[$id] ?? '', 'bcc_trust', BCC_TRUST_CACHE_USER);
            }
        }
    }

    // Separate helpers so static analysis does not narrow last_error to ''
    // across the query() call that mutates it (bcc-core runProbe()'s shape).
    private function clearLastError(): void
    {
        global $wpdb;
        $wpdb->last_error = '';
    }

    private function lastReadFailed(): bool
    {
        global $wpdb;
        return (string) $wpdb->last_error !== '';
    }

    /**
     * Refresh the display-only last_login column (admin Users tab).
     * Written by RankLoginListener on explicit authentication; NEVER
     * authoritative (§24.2) — the canonical login record is
     * bcc_trust_login_days. No-op when the user has no info row yet.
     */
    public function touchLastLogin(int $userId): void {
        if ($userId <= 0) {
            return;
        }

        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET last_login = %s WHERE user_id = %d",
            current_time('mysql', true),
            $userId
        ));

        $this->invalidateCache($userId);
    }

    public function invalidateCache(int $userId): void {
        wp_cache_delete('user_info_' . $userId, 'bcc_trust');

        // Also invalidate the rate-limiter's cached copy of user_info so
        // that fraud-score changes take effect immediately for rate limiting.
        \BCC\Trust\Core\Security\RateLimiter::invalidateUserCache($userId);
    }
    
    /**
     * Get multiple users by IDs
     *
     * @param int[] $userIds
     * @return array<int, object>
     * @phpstan-return array<int, UserInfoRow>
     */
    public function getBulkByUserIds(array $userIds): array {
        global $wpdb;
        
        if (empty($userIds)) {
            return [];
        }
        
        $placeholders = implode(',', array_fill(0, count($userIds), '%d'));
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT " . self::COLUMNS . " FROM {$this->table} WHERE user_id IN ({$placeholders})",
                $userIds
            )
        );
        
        $indexed = [];
        foreach ($results as $row) {
            $indexed[$row->user_id] = $row;
        }
        
        return $indexed;
    }
    
    /**
     * Update fraud score and trigger retroactive score correction when the
     * user crosses the high-risk threshold for the first time.
     *
     * When a user's fraud score rises to or past BCC_TRUST_FRAUD_HIGH, all
     * page scores they have voted on are flagged for recalculation so that
     * their inflated votes are discounted retroactively.
     */
    /**
     * Update a user's fraud score, risk level, and derived display fields.
     *
     * @param int      $userId
     * @param int      $score       New fraud score (0–100).
     * @param int|null $peakScore   Explicit peak override (null = use $score).
     * @param bool     $monotonic   If true, fraud_score can only INCREASE
     *                              (uses GREATEST). Use for live concurrent
     *                              paths where two parallel analyses may race.
     *                              The cron path (single-threaded under advisory
     *                              lock) passes false to allow score recovery.
     * @throws RepositoryException on database failure
     */
    public function updateFraudScore(int $userId, int $score, ?int $peakScore = null, bool $monotonic = false): void {
        global $wpdb;

        // Ensure score is within valid range
        $score = max(0, min(100, $score));

        // Snapshot current fraud score before the update
        $userInfo     = $this->getByUserId($userId);
        $previousScore = $userInfo ? (int) $userInfo->fraud_score : 0;

        $riskLevel = \BCC\Trust\Core\Security\FraudDetector::getRiskLevel($score);
        $riskLabel = \BCC\Trust\Core\Support\FraudClassification::label($score);
        $riskColor = \BCC\Trust\Core\Support\FraudClassification::color($score);

        $peakValue = $peakScore !== null ? max(0, min(100, $peakScore)) : $score;

        // When $monotonic is true, use GREATEST to prevent a concurrent
        // analysis with stale data from regressing a fraud detection.
        // risk_level/risk_label/risk_color are derived from the score,
        // so they must also be conditional to stay consistent.
        //
        // ORDER MATTERS: MySQL evaluates multi-assignment SET left-to-right.
        // Risk columns must be SET BEFORE fraud_score so their IF(%d > fraud_score, ...)
        // comparisons see the OLD fraud_score value. If fraud_score is updated
        // first, the IF reads the new value and becomes `IF(%d > %d, ...)` →
        // always false → risk_level stays stale even when fraud_score jumps
        // from 40 → 85 (bug: fraud promotions invisible in UI).
        if ($monotonic) {
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table}
                 SET risk_level       = IF(%d > fraud_score, %s, risk_level),
                     risk_label       = IF(%d > fraud_score, %s, risk_label),
                     risk_color       = IF(%d > fraud_score, %s, risk_color),
                     fraud_score      = GREATEST(fraud_score, %d),
                     peak_fraud_score = GREATEST(COALESCE(peak_fraud_score, 0), %d)
                 WHERE user_id = %d",
                $score, $riskLevel,
                $score, $riskLabel,
                $score, $riskColor,
                $score,
                $peakValue,
                $userId
            ));
        } else {
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table}
                 SET fraud_score      = %d,
                     risk_level       = %s,
                     risk_label       = %s,
                     risk_color       = %s,
                     peak_fraud_score = GREATEST(COALESCE(peak_fraud_score, 0), %d)
                 WHERE user_id = %d",
                $score,
                $riskLevel,
                $riskLabel,
                $riskColor,
                $peakValue,
                $userId
            ));
        }

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateFraudScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);

        // Invalidate the rate limiter's separate user_info cache so that the
        // new fraud-score-based rate limits take effect immediately, not after
        // the 5-minute cache TTL. Without this, a user flagged for fraud
        // continues getting the old (higher) rate limits for up to 300 seconds.
        wp_cache_delete('rl_userinfo_' . $userId, 'bcc_trust_rl');

        // Retroactive correction: if user just crossed the high-risk threshold,
        // flag all pages they have voted on OR endorsed for recalculation.
        //
        // Idempotency: two concurrent fraud updates can both detect the
        // crossing (stale previousScore). INSERT IGNORE on a per-user flag
        // key guarantees only the first thread triggers the correction.
        // The flag is cleared when the score drops below threshold so
        // future crossings are not suppressed.
        //
        // DoS defence: an adversarial oscillator (crossing threshold up and
        // down repeatedly) could previously spam `markVotedPagesForRecalc…`
        // inflating the 5-minute recalc queue and starving legitimate work.
        // We track the last-fire timestamp on the flag's option_value and
        // skip the expensive marker calls unless the prior correction ran
        // at least COOLDOWN_SECONDS ago, even if the INSERT-IGNORE flag
        // was deleted in between. COOLDOWN is defensive only; honest
        // crossings are rare and tolerate a short delay.
        if ($previousScore < $this->fraudHigh && $score >= $this->fraudHigh) {
            $this->dispatchFraudCrossingFanout($userId, $previousScore, $score);
        } elseif ($score < $this->fraudHigh) {
            // Score dropped below threshold — clear the crossing flag so
            // future crossings fire correctly.
            $wpdb->delete(
                $wpdb->options,
                ['option_name' => '_bcc_fraud_crossed_' . $userId],
                ['%s']
            );
        }
    }

    /**
     * Dispatch fraud-crossing retroactive correction asynchronously.
     *
     * Shared by updateFraudScore() and incrementFraudScore() so BOTH paths
     * fan-out page flagging off the synchronous user request path. The
     * cooldown-flag dedup logic lives here so the hook is scheduled at most
     * once per 15-minute window per user.
     *
     * Idempotent: two concurrent crossings both compute crossing=true from
     * stale previousScore, but INSERT IGNORE on the cooldown row ensures
     * only one handler runs. Any later writer whose score drops below
     * HIGH in updateFraudScore() clears the flag.
     */
    private function dispatchFraudCrossingFanout(int $userId, int $previousScore, int $newScore): void {
        global $wpdb;

        $flagKey         = '_bcc_fraud_crossed_' . $userId;
        $cooldownSeconds = 15 * MINUTE_IN_SECONDS;
        $now             = time();

        $flagInserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')",
            $flagKey,
            (string) $now
        ));

        $shouldFireCorrection = false;
        if ($flagInserted > 0) {
            $shouldFireCorrection = true;
        } else {
            $lastFired = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                $flagKey
            ));
            if ($lastFired > 0 && ($now - $lastFired) >= $cooldownSeconds) {
                $wpdb->update(
                    $wpdb->options,
                    ['option_value' => (string) $now],
                    ['option_name'  => $flagKey],
                    ['%s'],
                    ['%s']
                );
                $shouldFireCorrection = true;
            }
        }

        if (!$shouldFireCorrection) {
            return;
        }

        \BCC\Trust\Core\Security\AuditLogger::log('retroactive_correction_dispatched', $userId, [
            'previous_fraud_score' => $previousScore,
            'new_fraud_score'      => $newScore,
            'threshold'            => $this->fraudHigh,
        ], 'user');

        // Schedule async — handler is wired in Plugin::registerAsyncHooks().
        // Using wp_next_scheduled + wp_schedule_single_event gives native
        // dedup across concurrent request workers at the cron level.
        if (!wp_next_scheduled('bcc_trust_async_fraud_crossing_fanout', [$userId, $previousScore, $newScore])) {
            wp_schedule_single_event(
                time(),
                'bcc_trust_async_fraud_crossing_fanout',
                [$userId, $previousScore, $newScore]
            );
        }
    }

    /**
     * Mark all page scores that this user has voted on as needing recalculation.
     *
     * Used after fraud is detected so that inflated/deflated votes are
     * discounted during the next scheduled recalculation pass.
     */
    public function markVotedPagesForRecalculation(int $userId): int {
        global $wpdb;

        $votes_table  = \BCC\Trust\Core\Database\TableRegistry::votes();
        $scores_table = \BCC\Trust\Core\Database\TableRegistry::scores();

        // Bounded, batched UPDATE. An UPDATE...JOIN against a highly-
        // active voter would otherwise lock every affected score row in
        // one transaction — even though this now runs in an async handler
        // (post-C2 fix), unbounded page fan-outs can still starve the
        // cron if one voter has 100k+ votes.
        //
        // Batching via a derived-table LIMIT: MySQL rejects LIMIT on a
        // multi-table UPDATE (the previous UPDATE…JOIN…LIMIT shape errored
        // silently and marked nothing — same defect class as the endorsed
        // variant below). The unmarked filter lives INSIDE the derived
        // table so every iteration picks a fresh batch of genuinely
        // unmarked pages; the derived table is materialized, which is what
        // makes selecting from the updated table legal here.
        $batchSize = (int) apply_filters('bcc_trust_fraud_recalc_batch', 2000);
        $maxLoops  = 50;
        $total     = 0;
        for ($i = 0; $i < $maxLoops; $i++) {
            $affected = $wpdb->query($wpdb->prepare(
                "UPDATE {$scores_table} s
                 INNER JOIN (
                     SELECT DISTINCT v.page_id
                     FROM {$votes_table} v
                     INNER JOIN {$scores_table} s2 ON s2.page_id = v.page_id
                     WHERE v.voter_user_id = %d
                       AND v.status = 1
                       AND s2.recalculate_required = 0
                     LIMIT %d
                 ) t ON t.page_id = s.page_id
                 SET s.recalculate_required = 1
                 WHERE s.recalculate_required = 0",
                $userId,
                $batchSize
            ));
            if ($affected === false || (int) $affected === 0) {
                break;
            }
            $total += (int) $affected;
        }
        return $total;
    }
    
    /**
     * Mark all page scores that this user has endorsed (= actively
     * vouched for via the Trust Attestation Layer) as needing
     * recalculation.
     *
     * Used after fraud is detected / suspension flips so the affected
     * targets get re-scored on the next recalculation pass. Attestation-
     * backed since the legacy endorsements-table retirement; the join
     * maps attestation targets onto their score-row page ids per the
     * locked target_id invariant (user_profile → ID_BASE + user id,
     * *_card → page id directly).
     *
     * Bounded via the derived-table LIMIT (MySQL rejects LIMIT on a
     * multi-table UPDATE — the legacy UPDATE…JOIN…LIMIT shape errored
     * silently and marked nothing). A single user's active vouch set is
     * realistically dozens; the cap is a runaway fence, not pagination.
     */
    public function markEndorsedPagesForRecalculation(int $userId): int {
        global $wpdb;

        $attestations_table = \BCC\Trust\Core\Database\TableRegistry::trustAttestations();
        $scores_table       = \BCC\Trust\Core\Database\TableRegistry::scores();
        $idBase             = \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE;

        $batchSize = (int) apply_filters('bcc_trust_fraud_recalc_batch', 2000);

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$scores_table} s
             INNER JOIN (
                 SELECT CASE
                     WHEN a.target_kind = 'user_profile' THEN a.target_id + {$idBase}
                     ELSE a.target_id
                 END AS page_id
                 FROM {$attestations_table} a
                 WHERE a.attestor_user_id = %d
                   AND a.kind = 'vouch'
                   AND a.revoked_at IS NULL
                 LIMIT %d
             ) t ON t.page_id = s.page_id
             SET s.recalculate_required = 1
             WHERE s.recalculate_required = 0",
            $userId,
            $batchSize
        ));

        return $affected === false ? 0 : (int) $affected;
    }

    /**
     * Update trust rank.
     *
     * @throws RepositoryException on database failure
     */
    public function updateTrustRank(int $userId, float $rank): void {
        global $wpdb;

        // Ensure rank is within valid range (0-1)
        $rank = max(0, min(1, $rank));

        $result = $wpdb->update(
            $this->table,
            ['trust_rank' => $rank],
            ['user_id' => $userId],
            ['%f'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateTrustRank failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }
    
    /**
     * Set votes_cast to the authoritative count provided by the caller.
     *
     * Callers (e.g. the async stats refresh and the moderation clear-votes
     * flow) compute the true count from the votes table and pass it in here.
     * Earlier this method incorrectly issued `votes_cast = votes_cast + 1`
     * regardless of `$count`, which caused the counter to drift upward on
     * every Action Scheduler retry and to *increment* when admin moderation
     * intended to reset it to zero.
     *
     * @throws RepositoryException on database failure
     */
    public function updateVotesCast(int $userId, int $count): void {
        global $wpdb;

        $count = max(0, $count);

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET votes_cast = %d WHERE user_id = %d",
            $count,
            $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateVotesCast failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }

    /**
     * Set endorsements_given to the authoritative count provided by the caller.
     *
     * Same rationale as updateVotesCast: callers (e.g. EndorsementService
     * after a successful endorsement) pass the freshly-computed COUNT() from
     * the endorsements table. Earlier this method ignored `$count` and
     * unconditionally incremented by 1, causing drift under retries.
     *
     * @throws RepositoryException on database failure
     */
    public function updateEndorsementsGiven(int $userId, int $count): void {
        global $wpdb;

        $count = max(0, $count);

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET endorsements_given = %d WHERE user_id = %d",
            $count,
            $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateEndorsementsGiven failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }

    
    /**
     * Update automation score.
     *
     * @throws RepositoryException on database failure
     */
    public function updateAutomationScore(int $userId, int $score): void {
        global $wpdb;

        $score = max(0, min(100, $score));

        $result = $wpdb->update(
            $this->table,
            ['automation_score' => $score],
            ['user_id' => $userId],
            ['%d'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateAutomationScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }
    
    /**
     * Update behavior score.
     *
     * @throws RepositoryException on database failure
     */
    public function updateBehaviorScore(int $userId, int $score): void {
        global $wpdb;

        $score = max(0, min(100, $score));

        $result = $wpdb->update(
            $this->table,
            ['behavior_score' => $score],
            ['user_id' => $userId],
            ['%d'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateBehaviorScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }
    
    /**
     * Update verification status.
     *
     * @throws RepositoryException on database failure
     */
    public function updateVerificationStatus(int $userId, bool $verified): void {
        global $wpdb;

        $result = $wpdb->update(
            $this->table,
            ['is_verified' => $verified ? 1 : 0],
            ['user_id' => $userId],
            ['%d'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateVerificationStatus failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }
    
    /**
     * Suspend user.
     *
     * ⚠ FAILS LOUDLY ON A MISSING ROW (F-112). `$wpdb->update()` matching zero
     * rows is not an error, so a user with no user_info row used to "suspend"
     * silently: the flag every enforcement path reads (is_suspended) never
     * landed, yet the caller reported success. Callers ensure the row exists
     * first (ModerationService syncs it via UserSyncService). If it is still
     * absent here, this throws, so the caller's transaction rolls back the
     * suspensions row too.
     *
     * fraud_triggers is MERGED, not overwritten: the reason and timestamp
     * are added to the existing JSON (the same read-merge as unsuspendUser),
     * so earlier fraud evidence on the row is kept.
     *
     * Inside TransactionManager::run() the caches are NOT flushed here; the
     * caller calls notifySuspensionChanged() after the commit (F-114).
     *
     * @throws RepositoryException on database failure or a missing row
     */
    public function suspendUser(int $userId, string $reason): void {
        global $wpdb;

        // Read the CURRENT triggers straight from the table, not the 5-min
        // row cache, so the merge cannot drop a key written since.
        $currentRaw = $wpdb->get_var($wpdb->prepare(
            "SELECT fraud_triggers FROM {$this->table} WHERE user_id = %d",
            $userId
        ));
        if ($currentRaw === null && !$this->exists($userId)) {
            throw new RepositoryException('UserInfoRepository::suspendUser: no user_info row for user ' . $userId);
        }

        $triggers = is_string($currentRaw) && $currentRaw !== '' ? json_decode($currentRaw, true) : [];
        if (!is_array($triggers)) {
            $triggers = [];
        }
        $triggers['suspension_reason'] = $reason;
        $triggers['suspended_at']      = current_time('mysql');

        $result = $wpdb->update(
            $this->table,
            [
                'is_suspended'   => 1,
                'fraud_triggers' => json_encode($triggers),
            ],
            ['user_id' => $userId],
            ['%d', '%s'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::suspendUser failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->notifyUnlessInTransaction($userId);
    }
    
    /**
     * Unsuspend user.
     *
     * @throws RepositoryException on database failure
     */
    public function unsuspendUser(int $userId): void {
        global $wpdb;

        $userInfo = $this->getByUserId($userId);
        $currentTriggers = $userInfo && $userInfo->fraud_triggers ? json_decode($userInfo->fraud_triggers, true) : [];
        $currentTriggers['unsuspended_at'] = current_time('mysql');

        $result = $wpdb->update(
            $this->table,
            [
                'is_suspended' => 0,
                'fraud_triggers' => json_encode($currentTriggers)
            ],
            ['user_id' => $userId],
            ['%d', '%s'],
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::unsuspendUser failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->notifyUnlessInTransaction($userId);
    }

    /**
     * Everything that must follow a COMMITTED suspension change:
     *  - the user_info row cache (and the rate limiter's copy);
     *  - the cross-plugin suspension cache in bcc-core Permissions, through
     *    `bcc_user_suspension_changed` (its listener). Without it,
     *    Permissions::is_not_suspended() serves a stale answer for up to its
     *    60s TTL;
     *  - the async re-score fanout.
     *
     * ⚠ AFTER COMMIT ONLY (F-114). Fired inside the transaction, a read in
     * the window before COMMIT re-caches the OLD state, so a suspension goes
     * unenforced (or a lift does not take effect) for up to the cache TTL,
     * and a rolled-back change still fans out. Callers that write inside
     * TransactionManager::run() call this after it returns.
     */
    public function notifySuspensionChanged(int $userId): void {
        $this->invalidateCache($userId);
        do_action('bcc_user_suspension_changed', $userId);
        $this->dispatchSuspensionFanout($userId);
    }

    /**
     * Outside a run() transaction the write is already committed, so notify
     * now; inside one, the caller must call notifySuspensionChanged() after
     * the commit.
     */
    private function notifyUnlessInTransaction(int $userId): void {
        if (!\BCC\Trust\Core\Security\TransactionManager::isInRunTransaction()) {
            $this->notifySuspensionChanged($userId);
        }
    }

    /**
     * Schedule an async fanout after suspend/unsuspend so pages voted/endorsed
     * by this user get re-scored with the new discount weight.
     *
     * Dedup: wp_next_scheduled with the same args prevents double-scheduling
     * within the same 10-second window. Handler lives in Plugin::registerAsyncJobs
     * under the `bcc_trust_async_suspension_fanout` hook.
     */
    private function dispatchSuspensionFanout(int $userId): void {
        if (!wp_next_scheduled('bcc_trust_async_suspension_fanout', [$userId])) {
            wp_schedule_single_event(time(), 'bcc_trust_async_suspension_fanout', [$userId]);
        }
    }

    /**
     * Increment fraud score atomically — safe under concurrent writers.
     *
     * Concurrency contract:
     *  - Single-statement UPDATE → InnoDB acquires an exclusive row-level
     *    lock on user_info.user_id=%d for the duration of the UPDATE.
     *  - Concurrent incrementFraudScore() calls on the SAME user SERIALISE
     *    on that X-lock. Each one reads the latest committed fraud_score
     *    (post-previous-COMMIT) as the basis for its `+ %d`.
     *  - No PHP-side read-then-write is involved. Lost updates (both writers
     *    computing from the same OLD value then one overwriting the other)
     *    CANNOT occur here.
     *  - Callers MUST NOT wrap a read of user_info with a separate UPDATE
     *    call to mutate fraud_score — always go through this method.
     *
     * @throws RepositoryException on database failure
     */
    public function incrementFraudScore(int $userId, int $increment, string $reason): void {
        global $wpdb;

        // Read the pre-increment score for crossing detection. If the row
        // is missing, previousScore is 0 (a below-HIGH baseline), which
        // means the fresh row created by subsequent writes starts from a
        // known below-threshold state.
        $before        = $this->getByUserId($userId);
        $previousScore = $before ? (int) $before->fraud_score : 0;

        // SECURITY: bump BOTH fraud_score AND peak_fraud_score atomically.
        // Without peak bump, idle fraud decay later drops fraud_score below
        // the peak*0.5 floor (since peak stays 0) and scrubs the user clean
        // — bypassing the anti-oscillation defence for device-sharing /
        // fan-in detection paths, which are the most common signal sources.
        //
        // Both expressions are SELF-CONTAINED and reference fraud_score only
        // as OLD values — we do NOT rely on MySQL's left-to-right SET
        // evaluation order. Engine / optimizer / driver changes cannot
        // silently break this. Increment is bound twice; values are identical.
        //
        // InnoDB's per-row X-lock on this single statement serialises
        // concurrent callers — no lost-update race (see method docblock).
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET fraud_score      = LEAST(100, fraud_score + %d),
                 peak_fraud_score = GREATEST(COALESCE(peak_fraud_score, 0),
                                             LEAST(100, fraud_score + %d)),
                 updated_at       = %s
             WHERE user_id = %d",
            $increment,
            $increment,
            current_time('mysql'),
            $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::incrementFraudScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);

        // Crossing-aware retroactive correction. Without this, fraud score
        // pushed up by device_sharing / fan_in_coordination signals bypasses
        // threshold-crossing page flagging entirely, leaving inflated votes
        // uncorrected until the next full getEnhancedFraudScore pass.
        //
        // Computed crossing is deterministic: previousScore is what the row
        // was before the UPDATE, newScore is clamped(previousScore + increment).
        // Races between concurrent incrementFraudScore callers are dedup'd
        // inside dispatchFraudCrossingFanout() via the INSERT-IGNORE cooldown.
        $newScore = min(100, $previousScore + max(0, $increment));
        if ($previousScore < $this->fraudHigh && $newScore >= $this->fraudHigh) {
            $this->dispatchFraudCrossingFanout($userId, $previousScore, $newScore);
        }
    }
    
    /**
     * Get risk level for user.
     *
     * Delegates to FraudClassification::level() — the single source of truth.
     */
    public function getRiskLevel(int $userId): string {
        $userInfo = $this->getByUserId($userId);
        if (!$userInfo) return 'unknown';

        return \BCC\Trust\Core\Support\FraudClassification::level((int) $userInfo->fraud_score);
    }
    
    /**
     * Increment page count.
     *
     * @throws RepositoryException on database failure
     */
    public function incrementPageCount(int $userId, ?int $pageId = null): void {
        global $wpdb;

        if ($pageId) {
            $this->mutateOwnedPages($userId, (int) $pageId, true);
            return;
        }

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET pages_owned = pages_owned + 1 WHERE user_id = %d",
            $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::incrementPageCount failed for user ' . $userId . ': ' . $wpdb->last_error);
        }
        $this->invalidateCache($userId);
    }
    
    /**
     * Decrement page count.
     *
     * @throws RepositoryException on database failure
     */
    public function decrementPageCount(int $userId, ?int $pageId = null): void {
        global $wpdb;

        if ($pageId) {
            $this->mutateOwnedPages($userId, (int) $pageId, false);
            return;
        }

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET pages_owned = GREATEST(pages_owned - 1, 0) WHERE user_id = %d",
            $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::decrementPageCount failed for user ' . $userId . ': ' . $wpdb->last_error);
        }
        $this->invalidateCache($userId);
    }

    /**
     * F-146 — add or remove one page on a user's owned-pages list and count,
     * without losing a concurrent or recent change.
     *
     * This used to read the row through getByUserId() — a 5-minute OBJECT
     * CACHE the write never invalidated — then write back count+1 and the
     * re-encoded JSON list. Two page creations inside that window (or two
     * concurrent ones) wrote over each other: a page id vanished from
     * page_ids_owned and pages_owned drifted. Adding the same page twice
     * de-duplicated the list but still bumped the count.
     *
     * Now, under a per-user advisory lock: re-read the row UNCACHED, apply
     * the change idempotently (adding a listed page or removing an unlisted
     * one changes nothing), write, invalidate the cache.
     *
     * Legacy rows that carry a count but no list (written by the pageId-less
     * path) keep decrementing on a remove, as before; a row WITH a list only
     * decrements for a page that is actually on it.
     *
     * @throws RepositoryException on database failure or lock contention
     */
    private function mutateOwnedPages(int $userId, int $pageId, bool $add): void
    {
        global $wpdb;

        $lock = 'bcc_user_pages_' . $userId;
        if (!class_exists('\\BCC\\Core\\DB\\AdvisoryLock') || !\BCC\Core\DB\AdvisoryLock::acquire($lock, 5)) {
            throw new RepositoryException('UserInfoRepository: owned-pages lock unavailable for user ' . $userId);
        }

        try {
            // runRead shape: query() can fail WITHOUT setting last_error (the
            // silent !ready path), and get_row($sql) would then hand back the
            // previous statement's row. Check the return AND last_error, then
            // read the row this query left in last_result. ⚠ NOT get_row(null):
            // real wpdb returns null for that without reading last_result, so
            // every add/remove would see "no row" and silently do nothing.
            $sql = $wpdb->prepare(
                "SELECT pages_owned, page_ids_owned FROM {$this->table} WHERE user_id = %d LIMIT 1",
                $userId
            );
            if (!is_string($sql) || $wpdb->query($sql) === false || $wpdb->last_error !== '') {
                throw new RepositoryException('UserInfoRepository: owned-pages read failed for user ' . $userId . ': ' . $wpdb->last_error);
            }
            $row = $wpdb->last_result[0] ?? null;
            if ($row === null) {
                return; // no user_info row: the UPDATE always matched nothing here
            }

            $decoded = is_string($row->page_ids_owned) && $row->page_ids_owned !== ''
                ? json_decode($row->page_ids_owned, true)
                : [];
            $pageIds = is_array($decoded) ? array_values(array_unique(array_map('intval', $decoded))) : [];
            $count   = (int) $row->pages_owned;
            $listed  = in_array($pageId, $pageIds, true);

            if ($add) {
                if ($listed) {
                    return; // idempotent: already counted
                }
                $pageIds[] = $pageId;
                $count++;
            } else {
                if ($listed) {
                    $pageIds = array_values(array_diff($pageIds, [$pageId]));
                    $count   = max(0, $count - 1);
                } elseif ($pageIds === []) {
                    $count = max(0, $count - 1); // legacy row: count without a list
                } else {
                    return; // not on a real list: nothing to remove
                }
            }

            $result = $wpdb->update(
                $this->table,
                [
                    'pages_owned'    => $count,
                    'page_ids_owned' => $pageIds !== [] ? (string) json_encode($pageIds) : null,
                ],
                ['user_id' => $userId],
                ['%d', '%s'],
                ['%d']
            );
            if ($result === false) {
                throw new RepositoryException(
                    'UserInfoRepository: owned-pages write failed for user ' . $userId . ': ' . $wpdb->last_error
                );
            }
            $this->invalidateCache($userId);
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($lock);
        }
    }
    
    /**
     * Transfer page ownership
     */
    public function transferPageOwnership(int $oldOwnerId, int $newOwnerId, int $pageId): bool {
        $this->decrementPageCount($oldOwnerId, $pageId);
        $this->incrementPageCount($newOwnerId, $pageId);
        return true;
    }
    
    /**
     * Count verified users
     */
    public function countVerified(): int {
        global $wpdb;
        
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->table} WHERE is_verified = 1"
        );
    }
    
    /**
     * Write async-computed fraud signals back to the user_info row and
     * invalidate the object cache so the next read reflects the new values.
     *
     * Only the three columns that async jobs update are written; all other
     * columns are left untouched to avoid clobbering concurrent writes from
     * other workers.
     *
     * Accepted keys in $signals:
     *   behavior_score           int   0–100
     *   device_fraud_probability float 0.0–1.0
     *   signals_updated_at       string MySQL datetime (optional, defaults to now)
     *
     * @param int                    $userId
     * @param array<string, mixed>  $signals  Associative array of signal values (unknown keys ignored).
     */
    public function updateCachedSignals(int $userId, array $signals): void {
        global $wpdb;

        $data    = [];
        $formats = [];

        if (isset($signals['behavior_score'])) {
            $data['behavior_score'] = max(0, min(100, (int) $signals['behavior_score']));
            $formats[]              = '%d';
        }

        if (isset($signals['device_fraud_probability'])) {
            $data['device_fraud_probability'] = max(0.0, min(1.0, (float) $signals['device_fraud_probability']));
            $formats[]                        = '%f';
        }

        $data['signals_updated_at'] = $signals['signals_updated_at'] ?? current_time('mysql');
        $formats[]                  = '%s';

        if (count($data) < 2) {
            // Nothing meaningful to write (only signals_updated_at was set)
            return;
        }

        $result = $wpdb->update(
            $this->table,
            $data,
            ['user_id' => $userId],
            $formats,
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::updateCachedSignals failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }

    /**
     * Update multiple user fields at once.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException on database failure
     */
    public function batchUpdate(int $userId, array $data): void {
        global $wpdb;
        
        $allowedFields = [
            'fraud_score', 'trust_rank', 'risk_level', 'automation_score', 
            'behavior_score', 'is_verified', 'is_suspended'
        ];
        
        $updateData = [];
        $formats = [];
        
        foreach ($data as $field => $value) {
            if (in_array($field, $allowedFields)) {
                $updateData[$field] = $value;
                if (in_array($field, ['fraud_score', 'automation_score', 'behavior_score', 'is_verified', 'is_suspended'])) {
                    $formats[] = '%d';
                } elseif ($field === 'trust_rank') {
                    $formats[] = '%f';
                } elseif ($field === 'risk_level') {
                    $formats[] = '%s';
                }
            }
        }
        
        if (empty($updateData)) {
            return;
        }

        // HIGH-2 guardrail: when batchUpdate writes fraud_score directly,
        // peak_fraud_score must rise with it so subsequent decay and the
        // 50%-of-peak floor in FraudDetector::getEnhancedFraudScore
        // remain authoritative.  If the caller allowed fraud to drop
        // without ever having peaked, peak stays at its old value —
        // correct.  We only need to BUMP it up, never down.
        if (isset($updateData['fraud_score'])) {
            $newScore = (int) $updateData['fraud_score'];
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table}
                 SET peak_fraud_score = GREATEST(COALESCE(peak_fraud_score, 0), %d)
                 WHERE user_id = %d",
                $newScore,
                $userId
            ));
            if ($result === false) {
                throw new RepositoryException(
                    'UserInfoRepository::batchUpdate peak bump failed for user '
                    . $userId . ': ' . $wpdb->last_error
                );
            }
        }

        $result = $wpdb->update(
            $this->table,
            $updateData,
            ['user_id' => $userId],
            $formats,
            ['%d']
        );

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::batchUpdate failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);
    }

    /**
     * Increment automation_score and fraud_score atomically (capped at 100).
     */
    public function incrementAutomationAndFraudScore(int $userId, int $increment): void
    {
        global $wpdb;

        // Read pre-increment score for crossing detection + cache bust.
        $before        = $this->getByUserId($userId);
        $previousScore = $before ? (int) $before->fraud_score : 0;

        // SECURITY: also bump peak_fraud_score so idle decay cannot scrub
        // the fraud record clean. See incrementFraudScore() docblock.
        // Expression is self-contained (reads OLD fraud_score) — does NOT
        // depend on MySQL's left-to-right SET evaluation order.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
             SET automation_score = LEAST(100, automation_score + %d),
                 fraud_score      = LEAST(100, fraud_score + %d),
                 peak_fraud_score = GREATEST(COALESCE(peak_fraud_score, 0),
                                             LEAST(100, fraud_score + %d))
             WHERE user_id = %d",
            $increment, $increment, $increment, $userId
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::incrementAutomationAndFraudScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        // Caches must be invalidated — otherwise the RateLimiter's separate
        // rl_userinfo_* cache serves pre-increment fraud_score for up to 300s,
        // letting a newly-flagged bot keep its prior rate-limit multiplier.
        $this->invalidateCache($userId);

        $newScore = min(100, $previousScore + max(0, $increment));
        if ($previousScore < $this->fraudHigh && $newScore >= $this->fraudHigh) {
            $this->dispatchFraudCrossingFanout($userId, $previousScore, $newScore);
        }
    }

    // -------------------------------------------------------------------------
    // Bulk operations for TrustGraph
    // -------------------------------------------------------------------------

    /**
     * Persist trust ranks in bulk using CASE-expression UPDATEs.
     *
     * Builds batched UPDATE ... CASE statements in chunks of 500 to reduce
     * N+1 queries to a handful.
     *
     * @param array<int, float> $ranks  userId => normalized rank
     * @return bool True if all chunks succeeded.
     */
    public function bulkUpdateTrustRanks( array $ranks ): bool {
        global $wpdb;

        $chunks  = array_chunk( $ranks, 500, true );
        $success = true;

        foreach ( $chunks as $chunk ) {
            $cases = '';
            $ids   = [];

            foreach ( $chunk as $userId => $rank ) {
                $cases .= $wpdb->prepare( ' WHEN %d THEN %f', (int) $userId, $rank );
                $ids[]  = (int) $userId;
            }

            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

            $result = $wpdb->query( $wpdb->prepare(
                "UPDATE {$this->table}
                 SET trust_rank = CASE user_id {$cases} ELSE trust_rank END
                 WHERE user_id IN ({$placeholders})",
                ...$ids
            ) );

            if ( $result === false ) {
                \BCC\Core\Log\Logger::error( '[bcc-trust] UserInfoRepository::bulkUpdateTrustRanks failed - ', [ 'detail' => $wpdb->last_error ] );
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Get trust graph statistics from user_info.
     *
     * @param float $highTrustThreshold
     * @param float $lowTrustThreshold
     * @return object|null
     */
    public function getTrustGraphStats( float $highTrustThreshold = 0.8, float $lowTrustThreshold = 0.2 ): ?object {
        global $wpdb;

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT
                COUNT(*) as total_users_tracked,
                AVG(trust_rank) as average_trust_rank,
                SUM(CASE WHEN trust_rank > %f THEN 1 ELSE 0 END) as high_trust_count,
                SUM(CASE WHEN trust_rank < %f THEN 1 ELSE 0 END) as low_trust_count
             FROM {$this->table}
             WHERE trust_rank > %d",
            $highTrustThreshold,
            $lowTrustThreshold,
            0
        ) );
    }

    /**
     * Get behavior score statistics.
     *
     * @param int $highThreshold
     * @param int $mediumThreshold
     * @param int $lowThreshold
     * @return array{total_analyzed: int, avg_score: float, high_risk: int, medium_risk: int, low_risk: int}
     */
    public function getBehaviorStats( int $highThreshold, int $mediumThreshold, int $lowThreshold ): array {
        global $wpdb;

        $totalAnalyzed = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE behavior_score > %d",
            0
        ) );

        $avgScore = (float) $wpdb->get_var( $wpdb->prepare(
            "SELECT AVG(behavior_score) FROM {$this->table} WHERE behavior_score > %d",
            0
        ) );

        $highRisk = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE behavior_score > %d",
            $highThreshold
        ) );

        $mediumRisk = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE behavior_score BETWEEN %d AND %d",
            $mediumThreshold,
            $highThreshold
        ) );

        $lowRisk = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE behavior_score BETWEEN %d AND %d",
            $lowThreshold,
            $mediumThreshold
        ) );

        return [
            'total_analyzed' => $totalAnalyzed,
            'avg_score'      => $avgScore,
            'high_risk'      => $highRisk,
            'medium_risk'    => $mediumRisk,
            'low_risk'       => $lowRisk,
        ];
    }

    /**
     * Count orphaned user_info records (user no longer exists in wp_users).
     */
    public function countOrphaned(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} u
             LEFT JOIN {$wpdb->users} w ON u.user_id = w.ID
             WHERE w.ID IS NULL AND %d",
            1
        ));
    }

    /**
     * Delete orphaned user_info records.
     *
     * @return int Rows actually deleted.
     * @throws RepositoryException when the DELETE fails.
     */
    public function deleteOrphaned(): int
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            "DELETE u FROM {$this->table} u
             LEFT JOIN {$wpdb->users} w ON u.user_id = w.ID
             WHERE w.ID IS NULL AND %d",
            1
        ));

        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::deleteOrphaned failed: ' . $wpdb->last_error);
        }

        return (int) $result;
    }

    /**
     * Get WordPress users missing from the user_info table.
     *
     * @return object[]
     */
    public function getMissingUsers(int $limit = 10): array
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT u.ID, u.user_login, u.user_email
             FROM {$wpdb->users} u
             LEFT JOIN {$this->table} ui ON u.ID = ui.user_id
             WHERE ui.user_id IS NULL
             LIMIT %d",
            $limit
        )) ?: [];
    }

    /**
     * Accounts with activity in the last $days days, by id.
     *
     * The activity log keeps the record of a closed account, so an id counts
     * only while its account exists.
     *
     * @return int[]
     */
    public function getActiveUserIds(int $days, int $limit, int $afterUserId = 0): array
    {
        global $wpdb;

        $activityTable = \BCC\Trust\Core\Database\TableRegistry::activity();

        // Deterministic ordering + cursor pagination so sites with more
        // active users than $limit can rotate through everyone across
        // successive cron runs instead of re-picking the same stable-heap
        // subset forever.
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT a.user_id FROM {$activityTable} a
             INNER JOIN {$wpdb->users} u ON u.ID = a.user_id
             WHERE a.created_at > DATE_SUB(NOW(), INTERVAL %d DAY)
               AND a.user_id > %d
             ORDER BY a.user_id ASC
             LIMIT %d",
            $days, $afterUserId, $limit
        )));
    }

    /**
     * §F-182 — the JOIN and WHERE fragments that exclude suspended
     * members from a `WP_User_Query` listing.
     *
     * Lives here rather than in the caller because this repository owns
     * `user_info`, and the arch guardrail is right to insist: a `$wpdb`
     * in the Support layer is a second place that knows the schema.
     * {@see \BCC\Trust\Core\Support\ProfileAccess::filterSuspendedFromListing}
     * only appends the strings.
     *
     * ⚠ The join is LEFT and the NULL arm is load-bearing: a member with
     * no row here is NOT suspended and must stay listed. An INNER JOIN
     * would silently drop everyone who has never been scored.
     *
     * ⚠ The alias is part of the contract with the caller, which uses it
     * to detect a double append — `pre_user_query` can fire more than
     * once on one query, and a second join would fail the whole listing
     * with "Not unique table/alias".
     *
     * @return array{from: string, where: string, alias: string}
     */
    public function listingSuspensionClause(int $viewerId): array
    {
        global $wpdb;

        $alias = 'bcc_f182';

        return [
            'alias' => $alias,
            'from'  => " LEFT JOIN {$this->table} {$alias}"
                . " ON {$alias}.user_id = {$wpdb->users}.ID",
            // The viewer id is already an int, but it goes through
            // prepare() anyway: the one place a reader checks for
            // interpolation is a string built by hand.
            'where' => (string) $wpdb->prepare(
                " AND ({$alias}.is_suspended IS NULL"
                . " OR {$alias}.is_suspended = 0"
                . " OR {$wpdb->users}.ID = %d)",
                $viewerId
            ),
        ];
    }

    /**
     * Get suspended user IDs from a set of user IDs: suspended by BCC or
     * banned in PeepSo. A failed read counts as nobody.
     *
     * @param int[] $userIds
     * @return int[]
     */
    public function getSuspendedUserIds(array $userIds): array
    {
        global $wpdb;

        if (empty($userIds)) {
            return [];
        }

        $safe = implode(',', array_map('intval', $userIds));

        $suspended = array_map('intval', $wpdb->get_col(
            "SELECT user_id FROM {$this->table}
             WHERE is_suspended = 1
               AND user_id IN ({$safe})"
        ));
        try {
            $banned = (new MemberBanRepository())->bannedAmong(array_map('intval', array_values($userIds)));
        } catch (RepositoryException) {
            $banned = []; // logged there
        }

        return array_values(array_unique(array_merge($suspended, $banned)));
    }

    /**
     * Which of $userIds are suspended by BCC or banned in PeepSo, or NULL when
     * that could not be READ. The same rule as
     * {@see \BCC\Trust\Core\Application\TrustReadService::isSuspended()}, so
     * a list and a profile agree about a member.
     *
     * getSuspendedUserIds() above answers `[]` on a database error
     * (`get_col()` never returns null), which reads as "nobody is suspended";
     * its callers rely on that. This variant is for display paths that must
     * not guess: the feed's reactor faces drop entirely on null (F-90).
     * Same trust test as HiddenActivityRepository::runRead(): query() can fail
     * without setting last_error, so both signals are checked, and the rows
     * come from last_result via get_col(null), which (unlike get_row(null))
     * does read it.
     *
     * Bounded by the caller's id list (the feed passes at most 150).
     *
     * @param list<int> $userIds
     * @return list<int>|null
     */
    public function suspendedAmongOrUnknown(array $userIds): ?array
    {
        global $wpdb;

        $ids = array_values(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        $sql = "SELECT user_id FROM {$this->table}
                 WHERE is_suspended = 1
                   AND user_id IN (" . implode(',', $ids) . ')';

        $this->clearLastError();
        $ok = $wpdb->query($sql);
        if ($ok === false || $this->lastReadFailed()) {
            \BCC\Core\Log\Logger::error('[UserInfoRepository] suspended-ids read failed', [
                'ids'   => count($ids),
                'error' => (string) $wpdb->last_error,
            ]);
            return null;
        }
        $suspended = array_map('intval', $wpdb->get_col(null));

        try {
            $banned = (new MemberBanRepository())->bannedAmong($ids);
        } catch (RepositoryException) {
            return null; // logged there
        }

        return array_values(array_unique(array_merge($suspended, $banned)));
    }

    /**
     * EVERY member who is suspended by BCC or banned in PeepSo, or NULL when
     * that could not be READ: for a count over the whole site, which has no
     * id list to ask about. The same rule as suspendedAmongOrUnknown() above.
     *
     * Read SUSPENDED_BATCH rows at a time until a batch comes back short, so
     * each query is bounded and nobody is cut off. Paged on the row id: the
     * is_suspended index holds it in order, so no batch sorts. One failed
     * batch makes the whole answer NULL, never a partial list. Same trust
     * test as suspendedAmongOrUnknown() above.
     *
     * @return list<int>|null
     */
    public function allSuspendedOrUnknown(): ?array
    {
        global $wpdb;

        $ids  = [];
        $last = 0;
        do {
            $this->clearLastError();
            $ok = $wpdb->query($wpdb->prepare(
                "SELECT id, user_id FROM {$this->table}
                  WHERE is_suspended = 1
                    AND id > %d
                  ORDER BY id ASC
                  LIMIT %d",
                $last,
                self::SUSPENDED_BATCH
            ));
            if ($ok === false || $this->lastReadFailed()) {
                \BCC\Core\Log\Logger::error('[UserInfoRepository] suspended-ids read failed', [
                    'after' => $last,
                    'error' => (string) $wpdb->last_error,
                ]);
                return null;
            }

            $rows   = is_array($wpdb->last_result) ? $wpdb->last_result : [];
            $before = $last;
            foreach ($rows as $row) {
                $last  = max($last, (int) $row->id);
                $ids[] = (int) $row->user_id;
            }
        } while (count($rows) === self::SUSPENDED_BATCH && $last > $before);

        try {
            $banned = (new MemberBanRepository())->allBanned();
        } catch (RepositoryException) {
            return null; // logged there
        }

        return array_values(array_unique([...$ids, ...$banned]));
    }

    /**
     * Update fraud-related fields for a user (admin reanalysis).
     */
    public function updateFraudFields(int $userId, int $fraudScore, string $riskLevel, int $behaviorScore): void
    {
        global $wpdb;

        $wpdb->update(
            $this->table,
            [
                'fraud_score'    => $fraudScore,
                'risk_level'     => $riskLevel,
                'risk_label'     => \BCC\Trust\Core\Support\FraudClassification::label($fraudScore),
                'risk_color'     => \BCC\Trust\Core\Support\FraudClassification::color($fraudScore),
                'behavior_score' => $behaviorScore,
            ],
            ['user_id' => $userId],
            ['%d', '%s', '%s', '%s', '%d'],
            ['%d']
        );

        $this->invalidateCache($userId);
    }

    /**
     * Clear device fingerprint and automation score for a user.
     */
    public function clearFingerprint(int $userId): void
    {
        global $wpdb;

        $wpdb->update(
            $this->table,
            ['device_fingerprint' => null, 'automation_score' => 0],
            ['user_id' => $userId],
            ['%s', '%d'],
            ['%d']
        );

        $this->invalidateCache($userId);
    }

    /**
     * Admin reset: set BOTH fraud_score and peak_fraud_score to 0.
     *
     * The peak is what normally keeps a score from decaying below half its
     * high-water mark (the anti-oscillation floor); a manual reset must clear
     * it too, or the daily decay would put the score straight back. Returns
     * the values that were replaced (for the audit trail), or null when the
     * user has no user_info row.
     *
     * @return array{fraud_score: int, peak_fraud_score: int}|null
     * @throws RepositoryException on database failure
     */
    public function resetFraudScore(int $userId): ?array {
        global $wpdb;

        $before = $this->getByUserId($userId);
        if ($before === null) {
            return null;
        }

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
                SET fraud_score = 0, peak_fraud_score = 0, updated_at = %s
              WHERE user_id = %d",
            current_time('mysql'),
            $userId
        ));
        if ($result === false) {
            throw new RepositoryException('UserInfoRepository::resetFraudScore failed for user ' . $userId . ': ' . $wpdb->last_error);
        }

        $this->invalidateCache($userId);

        return [
            'fraud_score'      => (int) $before->fraud_score,
            'peak_fraud_score' => (int) ($before->peak_fraud_score ?? 0),
        ];
    }

    /**
     * Apply daily fraud score decay for idle non-suspended users.
     *
     * Score can never decay below 50% of peak_fraud_score.
     *
     * Also fans out to `recalculate_required` on pages voted/endorsed by the
     * decayed users so the read-model reflects the new fraud-discount weight.
     * Without the fanout, pages owned by active users who got votes from a
     * decaying voter would show stale positive_score/negative_score until
     * the daily full sync picks them up.
     */
    public function applyDailyFraudDecay(): void
    {
        global $wpdb;

        $idleDays  = BCC_TRUST_FRAUD_DECAY_IDLE_DAYS;
        $batchSize = (int) apply_filters('bcc_trust_fraud_decay_batch', 5000);
        $maxLoops  = 40; // hard ceiling: 200k rows / daily cron / 120s budget

        // Two-step per batch so we know which user_ids to fan out to:
        //   1. SELECT the IDs we're about to decay (same predicate as UPDATE).
        //   2. UPDATE those rows by user_id IN (...).
        //   3. Mark their voted/endorsed pages for recalculation.
        // The formula GREATEST(FLOOR(peak*0.5), fraud_score - 1) is idempotent
        // under concurrent writers — if another writer bumped fraud_score
        // between the SELECT and UPDATE, decaying the new value by 1 is still
        // correct.
        for ($i = 0; $i < $maxLoops; $i++) {
            $userIds = $wpdb->get_col($wpdb->prepare(
                "SELECT user_id FROM {$this->table}
                 WHERE fraud_score > 0
                   AND is_suspended = 0
                   AND updated_at < DATE_SUB(NOW(), INTERVAL %d DAY)
                 ORDER BY user_id ASC
                 LIMIT %d",
                $idleDays,
                $batchSize
            ));

            if (empty($userIds)) {
                break;
            }

            $userIds      = array_map('intval', $userIds);
            $placeholders = implode(',', array_fill(0, count($userIds), '%d'));

            $affected = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table}
                 SET fraud_score = GREATEST(
                     FLOOR(COALESCE(peak_fraud_score, 0) * 0.5),
                     fraud_score - 1
                 )
                 WHERE user_id IN ({$placeholders})",
                $userIds
            ));

            if ($affected === false) {
                if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] applyDailyFraudDecay batch failed', [
                        'iteration' => $i,
                        'db_error'  => $wpdb->last_error,
                    ]);
                }
                break;
            }

            // Fan out: flag every page each decayed user has voted on or
            // endorsed. Each markX method is itself batched (2000 rows/loop),
            // so a high-volume voter won't lock the scores table.
            foreach ($userIds as $uid) {
                $this->markVotedPagesForRecalculation($uid);
                $this->markEndorsedPagesForRecalculation($uid);
                $this->invalidateCache($uid);
            }

            if (count($userIds) < $batchSize) {
                break;
            }
        }
    }

    /**
     * Check if the user_info table exists.
     */
    public function tableExists(): bool
    {
        return \BCC\Trust\Core\Database\TableRegistry::exists($this->table);
    }

    /**
     * Check if a user exists in the user_info table.
     */
    public function exists(int $userId): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$this->table} WHERE user_id = %d",
            $userId
        ));
    }

    /**
     * Insert a new user_info row.
     *
     * @param array<string, mixed> $data
     * @param string[] $formats
     */
    public function insert(array $data, array $formats): bool
    {
        global $wpdb;

        $ok = $wpdb->insert($this->table, $data, $formats) !== false;

        // Reads cache a MISSING row as '' for BCC_TRUST_CACHE_USER, so a
        // user read before their row existed kept reading as "no row" (no
        // trust data; suspension reads take the no-row answer) for up to
        // 5 minutes after this insert created it. Flush, as updateByUserId()
        // already does.
        $userId = (int) ($data['user_id'] ?? 0);
        if ($ok && $userId > 0) {
            $this->invalidateCache($userId);
        }

        return $ok;
    }

    /**
     * Update an existing user_info row by user_id.
     *
     * @param array<string, mixed> $data
     * @param string[] $formats
     */
    public function updateByUserId(int $userId, array $data, array $formats): bool
    {
        global $wpdb;

        $result = $wpdb->update($this->table, $data, ['user_id' => $userId], $formats, ['%d']);
        $this->invalidateCache($userId);

        return $result !== false;
    }

    /**
     * Get the fraud_score for a user.
     */
    public function getFraudScore(int $userId): int
    {
        $userInfo = $this->getByUserId($userId);
        return $userInfo ? (int) $userInfo->fraud_score : 0;
    }

    /**
     * Hard-delete a user's row from the user_info table.
     *
     * Used during user deletion to remove analytics data.
     *
     * @param int $userId
     * @return int|false Number of rows deleted, or false on failure.
     */
    public function deleteByUserId(int $userId)
    {
        global $wpdb;

        $result = $wpdb->delete(
            $this->table,
            ['user_id' => $userId],
            ['%d']
        );

        if ($result !== false) {
            $this->invalidateCache($userId);
        }

        return $result;
    }
}