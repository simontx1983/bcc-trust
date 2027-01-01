<?php
/**
 * Audit Log Repository
 *
 * Handles all database operations for the activity (audit log) table.
 *
 * @package BCC\Trust\Core\Repositories
 * @version 1.0.0
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Row shapes returned by bcc_trust_activity behavioural queries.
 *
 * @phpstan-type ActivityBreakdownRow object{
 *   hour: int|numeric-string,
 *   day_of_week: int|numeric-string,
 *   count: int|numeric-string,
 *   date: string
 * }
 * @phpstan-type ActivityActionRow object{
 *   created_at: string,
 *   action: string
 * }
 * @phpstan-type ActivityBrowsingRow object{
 *   action: string,
 *   target_id: int|numeric-string,
 *   created_at: string
 * }
 * @phpstan-type WeeklyActivityRow object{
 *   week_start: string,
 *   action_count: int|numeric-string,
 *   active_days: int|numeric-string
 * }
 */
class AuditLogRepository {

    use GuardsReadFailures;

    /**
     * Actions whose rows stay after BCC_TRUST_CLEANUP_ACTIVITY_MONTHS, see
     * applyRetention(). Every staff action has this prefix.
     *
     * A new action belongs either here or on the list of deleted ones in
     * AuditLogRetentionListTest, which fails until it is on one of them.
     */
    public const KEPT_PREFIX = 'admin_';

    /**
     * Settings of the fraud checks. Their details hold what was put on the
     * list, which can be a network or a device, so they go like other rows.
     *
     * @var list<string>
     */
    public const DELETED_DESPITE_PREFIX = [ 'admin_whitelist_add', 'admin_whitelist_remove' ];

    /** @var list<string> */
    public const KEPT_ACTIONS = [
        // Who owned a page, and why a change did or did not happen.
        'page_created',
        'page_owner_changed',
        'page_owner_released',
        'page_owner_swapped',
        'page_owner_release_skipped',
        'page_owner_swap_skipped',
        'page_owner_membership_skipped',
        'claim_revoked',
        'claim_revoke_would_apply',
        'claims_purged_without_revoke',
        'validator_operator_ambiguous',
        'validator_owner_linked',
        'validator_owner_revoked',
        'validator_owner_link_cancelled',
        'validator_owner_superseded',
        'group_ownership_transferred',
        'delegator_group_owner_appointed',
        'delegator_group_owner_released',
        'delegator_group_owner_banned',
        // Votes and vouches: how much one counted, why it was refused, when it went.
        'attestation_vouch_created',
        'attestation_stand_behind_created',
        'attestation_revoked',
        'vote_removed',
        'user_deleted_votes',
        'score_velocity_capped',
        'score_velocity_blocked',
        'fraud_rapid_voting',
        'new_account_device_block',
        'new_account_ip_block',
        'fan_in_pre_gate_blocked',
        'coordination_block',
        'fan_in_coordination_detected',
        // Disputes.
        'dispute_submitted',
        'dispute_vote_cast',
        'dispute_vote_withdrawn',
        'dispute_rejection_penalty',
        'dispute_staff_decision',
        'dispute_review_deleted',
        // Staff, or a page's team, acting without the prefix.
        'public_exclusion_changed',
        'announcement_archived_not_author',
        'announcement_comment_removed_by_validator',
        'announcement_comment_restored_by_admin',
        'nft_collection_identity_repaired',
        'sessions_cut_off_all',
        'attestation_orphans_pruned',
        'block_follows_backfill',
        'community_wallet_stop_allowed',
        'nft_community_names_rename',
        'nft_community_names_undo',
        // Names the code no longer writes; older rows can have them. An
        // endorsement is a vouch under its old name. Not kept: vote_attempt
        // (logged before each vote), vote_error (a try that failed), and the
        // alerts and batch reports about endorsements.
        'dispute_panel_vote_cast',
        'vote_cast',
        'vote_pending_review',
        'vouch_added',
        'vouch_removed',
        'endorse_general',
        'endorse_revoked_general',
    ];

    private string $table;

    public function __construct() {
        $this->table = \BCC\Trust\Core\Database\TableRegistry::activity();
    }

    // -------------------------------------------------------------------------
    // Read methods
    // -------------------------------------------------------------------------

    /**
     * Check if the activity table exists.
     */
    public function tableExists(): bool {
        return \BCC\Trust\Core\Database\TableRegistry::exists( $this->table );
    }

    /**
     * Insert a new audit log entry and return its id.
     *
     * Returns the id rather than a bool so a caller that treats the audit row
     * as part of its deliverable (the repair runner) can CONFIRM the row
     * landed and roll its own transaction back if it did not.
     * {@see \BCC\Trust\Core\Security\AuditLogger::logChecked()}. Ordinary
     * callers keep ignoring the result, which is the §VIII.30 behaviour.
     *
     * @param array<string, mixed> $data    Column => value pairs.
     * @param string[]             $formats wpdb format specifiers.
     * @return int|null Inserted id, or null on failure.
     */
    public function insertLogReturningId( array $data, array $formats ): ?int {
        global $wpdb;

        $result = $wpdb->insert( $this->table, $data, $formats );

        if ( $result === false ) {
            return null;
        }

        $id = (int) $wpdb->insert_id;

        // A successful insert with no usable id would let a caller "confirm" a
        // row it cannot point at. Treat that as a failure rather than hand
        // back a meaningless zero.
        return $id > 0 ? $id : null;
    }

    /**
     * The members refused on this page because of a claiming hold, newest
     * first, since $sinceUtc ({@see \BCC\Trust\Onchain\Services\ClaimHolds::noteTry()}).
     *
     * @return list<array{user_id: int, hold_id: int}>
     * @throws RepositoryReadFailure
     */
    public function claimHoldTries( int $pageId, string $sinceUtc, int $limit ): array {
        global $wpdb;
        $rows = self::runRead( $wpdb->prepare(
            "SELECT user_id, meta FROM {$this->table}
              WHERE target_type = 'page' AND target_id = %d AND action = 'claim_hold_try' AND created_at >= %s
              ORDER BY id DESC LIMIT %d",
            $pageId,
            $sinceUtc,
            max( 1, $limit )
        ), __FUNCTION__, true );

        return array_map( static function ( object $row ): array {
            $v    = get_object_vars( $row );
            $meta = json_decode( (string) ( $v['meta'] ?? '' ), true );

            return [
                'user_id' => (int) ( $v['user_id'] ?? 0 ),
                'hold_id' => is_array( $meta ) ? (int) ( $meta['hold_id'] ?? 0 ) : 0,
            ];
        }, $rows );
    }

    /**
     * Get the last error from the underlying wpdb instance.
     */
    public function getLastError(): string {
        global $wpdb;
        return $wpdb->last_error;
    }

    /**
     * What is kept of the log after BCC_TRUST_CLEANUP_ACTIVITY_MONTHS, in the
     * archive and in the live table:
     *
     *   - records of staff actions, page owners, votes and disputes stay
     *     (KEPT_PREFIX, KEPT_ACTIONS), without their IP address;
     *   - every other row is deleted, also one whose action is in no list.
     *
     * Each row is judged by its own `created_at` only. The live table normally
     * holds nothing that old, because archiveBatch() moves rows out after 90
     * days; it is swept too, so a row that could not be archived is covered.
     *
     * Per table and step at most $maxBatches statements of $batchSize rows,
     * oldest first (idx_archive_created / idx_created). When that is not
     * enough, a warning says so and the next daily run goes on.
     *
     * AuditLogger writes created_at in UTC, so the limit uses UTC_TIMESTAMP().
     * NOW() is the database session's zone: ahead of UTC, a row would go some
     * hours before its 12 months are over.
     *
     * @return int|null Rows deleted or emptied, or null when a statement
     *                  failed. A failure is logged as an error and never reads
     *                  as "nothing to do"; the other steps still run.
     */
    public function applyRetention( int $batchSize = 5000, int $maxBatches = 20 ): ?int {
        global $wpdb;

        $old  = 'created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d MONTH)';
        $kept = '((action LIKE %s OR action IN (' . self::placeholders( self::KEPT_ACTIONS ) . '))'
              . ' AND action NOT IN (' . self::placeholders( self::DELETED_DESPITE_PREFIX ) . '))';

        $months = [ BCC_TRUST_CLEANUP_ACTIVITY_MONTHS ];
        $names  = [ $wpdb->esc_like( self::KEPT_PREFIX ) . '%', ...self::KEPT_ACTIONS, ...self::DELETED_DESPITE_PREFIX ];

        $total  = 0;
        $failed = false;
        foreach ( [ TableRegistry::activityArchive(), $this->table ] as $table ) {
            $steps = [
                'delete'        => [ "DELETE FROM {$table} WHERE {$old} AND NOT {$kept}", [ ...$months, ...$names ] ],
                'empty address' => [ "UPDATE {$table} SET ip_address = NULL WHERE {$old} AND ip_address IS NOT NULL", $months ],
            ];
            foreach ( $steps as $step => [ $sql, $args ] ) {
                $rows    = $this->runInBatches( $table, $step, $sql, $args, max( 1, $batchSize ), max( 1, $maxBatches ) );
                $failed  = $failed || $rows === null;
                $total  += (int) $rows;
            }
        }

        return $failed ? null : $total;
    }

    /**
     * @param  string           $sql  A DELETE or UPDATE without ORDER BY and LIMIT.
     * @param  list<int|string> $args
     * @return int|null Rows changed, or null when a statement failed.
     */
    private function runInBatches( string $table, string $step, string $sql, array $args, int $batchSize, int $maxBatches ): ?int {
        global $wpdb;

        $total = 0;
        for ( $batch = 1; $batch <= $maxBatches; $batch++ ) {
            $affected = $wpdb->query( $wpdb->prepare( $sql . ' ORDER BY created_at ASC LIMIT %d', ...[ ...$args, $batchSize ] ) );

            if ( $affected === false ) {
                \BCC\Core\Log\Logger::error( '[bcc-trust] audit log: a retention step failed', [
                    'table'    => $table,
                    'step'     => $step,
                    'batch'    => $batch,
                    'rows'     => $total,
                    'db_error' => $wpdb->last_error,
                ] );
                return null;
            }

            $total += (int) $affected;
            if ( (int) $affected < $batchSize ) {
                return $total;
            }
        }

        \BCC\Core\Log\Logger::warning( '[bcc-trust] audit log: the daily limit of a retention step is used up; the next run goes on', [
            'table' => $table,
            'step'  => $step,
            'rows'  => $total,
        ] );

        return $total;
    }

    /** @param list<string> $values */
    private static function placeholders( array $values ): string {
        return implode( ',', array_fill( 0, count( $values ), '%s' ) );
    }

    // -------------------------------------------------------------------------
    // Behavioral analysis queries
    // -------------------------------------------------------------------------

    /**
     * Get hourly/daily activity breakdown for a user over the last N days.
     *
     * @param int $userId
     * @param int $days
     * @return object[]
     * @phpstan-return list<ActivityBreakdownRow>
     * @throws RepositoryReadFailure when the read failed. Its one caller
     *         (BehavioralAnalyzer) PERSISTS a score built from it, so an
     *         empty answer from a failed read must not pass as "no activity".
     *
     * ⚠ ORDER BY MAX(created_at), not created_at: a bare ungrouped column is
     * rejected under MySQL's ONLY_FULL_GROUP_BY (MariaDB accepts it). The
     * old form therefore FAILED on every MySQL host — silently, since the
     * empty result scored "not suspicious". The caller only aggregates the
     * rows, so the order is cosmetic.
     */
    public function getActivityBreakdown( int $userId, int $days = 30 ): array {
        global $wpdb;

        /** @var list<ActivityBreakdownRow> */
        return self::runRead( $wpdb->prepare(
            "SELECT
                HOUR(created_at) as hour,
                DAYOFWEEK(created_at) as day_of_week,
                COUNT(*) as count,
                DATE(created_at) as date
             FROM {$this->table}
             WHERE user_id = %d
               AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY DATE(created_at), HOUR(created_at), DAYOFWEEK(created_at)
             ORDER BY MAX(created_at) DESC",
            $userId,
            $days
        ), __FUNCTION__, true );
    }

    /**
     * Get recent actions for a user within the last N days.
     *
     * @param int $userId
     * @param int $days
     * @return object[]
     * @phpstan-return list<ActivityActionRow>
     * @throws RepositoryReadFailure when the read failed (one caller,
     *         BehavioralAnalyzer, which persists the score it builds)
     */
    public function getRecentActions( int $userId, int $days = 30 ): array {
        global $wpdb;

        // Bounded (F-128): this had no LIMIT, so a very active account
        // loaded its whole month of audit rows into PHP on every behaviour
        // analysis. Keep the MOST RECENT rows (DESC + LIMIT), then return
        // them oldest-first as before — callers walk them chronologically.
        /** @var list<ActivityActionRow> $rows */
        $rows = self::runRead( $wpdb->prepare(
            "SELECT created_at, action
             FROM {$this->table}
             WHERE user_id = %d
               AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY)
             ORDER BY created_at DESC
             LIMIT %d",
            $userId,
            $days,
            self::RECENT_ACTIONS_CAP
        ), __FUNCTION__, true );

        return array_reverse( $rows );
    }

    /** Max audit rows one behaviour analysis reads (most recent first). */
    public const RECENT_ACTIONS_CAP = 5000;

    /**
     * Get weekly activity summary for a user over the last N days.
     *
     * @param int $userId
     * @param int $days
     * @return object[]
     * @throws RepositoryReadFailure when the read failed (one caller,
     *         BehavioralAnalyzer, which persists the score it builds)
     */
    public function getWeeklyActivitySummary( int $userId, int $days = 90 ): array {
        global $wpdb;

        return self::runRead( $wpdb->prepare(
            "SELECT
                WEEK(created_at) as week,
                YEAR(created_at) as year,
                COUNT(*) as action_count
             FROM {$this->table}
             WHERE user_id = %d
               AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY YEAR(created_at), WEEK(created_at)
             ORDER BY year DESC, week DESC",
            $userId,
            $days
        ), __FUNCTION__, true );
    }

    // countRecentVoteActions() removed (F-102): it counted 'vote_up' /
    // 'vote_down' audit rows, which nothing writes, so rapid-vote detection
    // was always 0. FraudDetector::detectRapidVoting() now counts the votes
    // table via VoteRepository::countByVoterSince().

    /**
     * Count distinct users on the same network as an IP (excluding a given
     * user) within a time window.
     *
     * "Same network" (F-108, user decision): IPv4 is the exact address;
     * IPv6 is the /64 the address sits in. One IPv6 client rotates through
     * its /64 (privacy extensions, RFC 8981), so an exact IPv6 match let a
     * single person look like many networks AND split one household into
     * strangers. The stored ip_address stays the full address; the /64 is
     * applied here, at comparison time.
     *
     * The IPv6 match is a byte range over the first 8 bytes, so it still
     * walks idx_ip_lookup (ip_address, created_at). Only 16-byte values can
     * fall inside a range whose two bounds share an 8-byte prefix, so IPv4
     * rows never match an IPv6 query.
     *
     * Only real accounts count. Activity without a signed-in member is stored
     * as account 0, which is nobody's account.
     *
     * @param string $ipBinary Binary IP address (inet_pton: 4 or 16 bytes).
     * @param int    $excludeUserId
     * @param int    $days Lookback window in days.
     * @return int
     */
    public function countDistinctUsersForIp( string $ipBinary, int $excludeUserId, int $days ): int {
        return $this->countUsersOnNetwork( $ipBinary, $excludeUserId, $days, false );
    }

    /**
     * countDistinctUsersForIp(), but a FAILED read throws instead of
     * counting 0.
     *
     * For the post-vote fraud analysis (F-208), where 0 means "no other
     * accounts on this network" and is stored as the fraud score. The
     * new-account vote gate keeps the fail-open variant on purpose: a
     * database blip must never block a vote.
     *
     * @throws RepositoryReadFailure when the read failed
     */
    public function countDistinctUsersForIpOrFail( string $ipBinary, int $excludeUserId, int $days ): int {
        return $this->countUsersOnNetwork( $ipBinary, $excludeUserId, $days, true );
    }

    /**
     * One query, two failure policies.
     *
     * @throws RepositoryReadFailure when $failClosed and the read failed
     */
    private function countUsersOnNetwork( string $ipBinary, int $excludeUserId, int $days, bool $failClosed ): int {
        global $wpdb;

        if ( strlen( $ipBinary ) === 16 ) {
            $prefix = substr( $ipBinary, 0, 8 );
            $sql    = $wpdb->prepare(
                "SELECT COUNT(DISTINCT user_id) AS n
                 FROM {$this->table}
                 WHERE ip_address BETWEEN %s AND %s
                 AND user_id != %d
                 AND user_id > 0
                 AND created_at > (UTC_TIMESTAMP() - INTERVAL %d DAY)",
                $prefix . str_repeat( "\x00", 8 ),
                $prefix . str_repeat( "\xff", 8 ),
                $excludeUserId,
                $days
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT COUNT(DISTINCT user_id) AS n
                 FROM {$this->table}
                 WHERE ip_address = %s
                 AND user_id != %d
                 AND user_id > 0
                 AND created_at > (UTC_TIMESTAMP() - INTERVAL %d DAY)",
                $ipBinary,
                $excludeUserId,
                $days
            );
        }

        $rows = self::runRead( $sql, 'countDistinctUsersForIp', $failClosed );

        return isset( $rows[0]->n ) ? (int) $rows[0]->n : 0;
    }

    /**
     * Get the most recent IP address for a user.
     *
     * @param int $userId
     * @return string|null Binary IP or null.
     * @throws RepositoryReadFailure when the read failed (F-208). One
     *         caller, the post-vote fraud analysis, where null means "no IP
     *         on record" and skips the multi-account signal.
     */
    public function getLastIpForUser( int $userId ): ?string {
        global $wpdb;

        $rows = self::runRead( $wpdb->prepare(
            "SELECT ip_address
             FROM {$this->table}
             WHERE user_id = %d
             AND ip_address IS NOT NULL
             ORDER BY created_at DESC
             LIMIT 1",
            $userId
        ), __FUNCTION__, true );

        $ipBinary = isset( $rows[0]->ip_address ) ? (string) $rows[0]->ip_address : '';

        return $ipBinary !== '' ? $ipBinary : null;
    }

    /**
     * Paginated read of a single user's audit-log rows, optionally
     * filtered to an action allowlist. Powers `/me/account-activity`
     * — the in-app half of the §J / Track-F security trail.
     *
     * Bounded query: explicit columns (no SELECT *), per-user index
     * (`idx_user_action_date` covers user_id + action + created_at),
     * LIMIT enforced (perPage capped by the REST args schema).
     *
     * @param int                         $userId          Self-only read; caller MUST pass the current user id.
     * @param int                         $page            1-based.
     * @param int                         $perPage         Capped by caller (1..50 per the endpoint).
     * @param list<string>|null           $actionAllowlist When provided, restricts the result set to these
     *                                                    action strings (server-side enforcement). NULL = all.
     * @return object[]
     * @phpstan-return list<object{
     *   id: int|numeric-string,
     *   action: string,
     *   target_type: string,
     *   target_id: int|numeric-string,
     *   ip_address: string|null,
     *   created_at: string
     * }>
     */
    public function getByUserIdPaginated(
        int $userId,
        int $page,
        int $perPage,
        ?array $actionAllowlist = null
    ): array {
        global $wpdb;

        $page    = max(1, $page);
        $perPage = max(1, $perPage);
        $offset  = ($page - 1) * $perPage;

        if ($actionAllowlist !== null && $actionAllowlist !== []) {
            // Bounded IN-list: per CLAUDE.md §4 every SELECT has a
            // bounded filter; the caller's allowlist is a small fixed
            // set (6 user-facing security actions).
            $placeholders = implode(',', array_fill(0, count($actionAllowlist), '%s'));
            $sql = "SELECT id, action, target_type, target_id, ip_address, created_at
                    FROM {$this->table}
                    WHERE user_id = %d
                      AND action IN ({$placeholders})
                    ORDER BY created_at DESC, id DESC
                    LIMIT %d OFFSET %d";
            $params = array_merge([$userId], array_values($actionAllowlist), [$perPage, $offset]);
            return $wpdb->get_results($wpdb->prepare($sql, ...$params));
        }

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, action, target_type, target_id, ip_address, created_at
             FROM {$this->table}
             WHERE user_id = %d
             ORDER BY created_at DESC, id DESC
             LIMIT %d OFFSET %d",
            $userId,
            $perPage,
            $offset
        ));
    }

    /**
     * Count audit-log rows for a single user, optionally filtered to
     * an action allowlist. Companion to getByUserIdPaginated for
     * `total` + `total_pages` in the REST response.
     *
     * @param int                $userId
     * @param list<string>|null  $actionAllowlist
     */
    public function countByUserId(int $userId, ?array $actionAllowlist = null): int {
        global $wpdb;

        if ($actionAllowlist !== null && $actionAllowlist !== []) {
            $placeholders = implode(',', array_fill(0, count($actionAllowlist), '%s'));
            $sql = "SELECT COUNT(*) FROM {$this->table}
                    WHERE user_id = %d
                      AND action IN ({$placeholders})";
            $params = array_merge([$userId], array_values($actionAllowlist));
            return (int) $wpdb->get_var($wpdb->prepare($sql, ...$params));
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE user_id = %d",
            $userId
        ));
    }

    /**
     * Mask a VARBINARY ip_address column value for display.
     *
     *   IPv4  →  "192.168.1.***"      (last octet hidden)
     *   IPv6  →  "2001:db8:abcd:1234::***"   (last 64 bits hidden)
     *   null  →  ""                   (no IP recorded)
     *
     * Mirrors the IPv4/IPv6 branching shape of
     * `\BCC\Trust\Core\Security\RateLimiter::normalizeIpToSubnet` but
     * substitutes "***" for the zeroed octet/bytes so the output is
     * legibly a redaction rather than a canonical subnet string.
     * Kept here (rather than on IpResolver) because IpResolver's
     * single responsibility is resolution — masking is a presentation
     * concern paired with this repository's reads.
     *
     * Operates on the binary input directly for IPv6 so canonical
     * `::` zero-compression doesn't break the slice — `inet_ntop`
     * collapses zero runs, which would mangle a string-based split.
     * We take the first 8 bytes (4 hextets), format as hex pairs,
     * then append `::***` for the masked tail.
     */
    public static function maskIpBinary(?string $ipBinary): string {
        if ($ipBinary === null || $ipBinary === '') {
            return '';
        }
        $len = strlen($ipBinary);
        if ($len === 4) {
            // IPv4 — 4 bytes; mask the last octet.
            $bytes = unpack('C4', $ipBinary);
            if ($bytes === false) {
                return '';
            }
            return sprintf('%d.%d.%d.***', $bytes[1], $bytes[2], $bytes[3]);
        }
        if ($len === 16) {
            // IPv6 — 16 bytes / 8 hextets. Keep the first 4 hextets
            // (8 bytes = /64 network prefix), mask the rest. Operate
            // on the binary directly to avoid canonical-form pitfalls
            // (`::` zero compression in inet_ntop output).
            $bytes = unpack('n8', $ipBinary);
            if ($bytes === false) {
                return '';
            }
            return sprintf(
                '%x:%x:%x:%x::***',
                $bytes[1], $bytes[2], $bytes[3], $bytes[4]
            );
        }
        // Unknown length — fall through with empty rather than emit a
        // malformed marker.
        return '';
    }

    /**
     * Count activity records older than a given cutoff date.
     *
     * @param string $cutoff MySQL datetime string.
     * @return int
     */
    public function countOlderThan(string $cutoff): int {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE created_at < %s",
            $cutoff
        ));
    }

    /**
     * Archive old activity records: copy them to the archive table, then
     * delete from the live table only the rows whose copy the archive holds.
     *
     * One batch per call, chosen by primary key, so the copy and the delete
     * act on the SAME rows:
     *   1. read the ids of up to $batchSize rows older than 90 days, lowest
     *      id first;
     *   2. copy exactly those ids into the archive (INSERT IGNORE: an id the
     *      archive already holds is left as it is);
     *   3. delete from the live table only those ids whose archive row
     *      matches the live row, so no row is removed without its copy.
     * Steps 2 and 3 run in one transaction. On any failure nothing is
     * deleted: the error is logged, 0 is returned, and the next run starts
     * again from the same rows.
     *
     * Before this, the copy and the delete each took "any $batchSize old
     * rows" with no ORDER BY and no transaction. That only worked while a
     * single batch held every old row. With more old rows than one batch,
     * or after a delete that failed once the copy had succeeded, the delete
     * could remove rows that were never copied, and a batch made up of
     * already-copied rows copied 0 and skipped the delete on every later run.
     *
     * A row an earlier interrupted run already copied is deleted by step 3
     * (its copy is proven), so such rows never hold up the batch. A live row
     * whose id the archive holds with DIFFERENT content, in any column, stays
     * in the live table; the warning names up to 10 such ids, lowest first.
     *
     * A failed step logs the database's own error. It is taken inside the
     * transaction, before the rollback clears it. A deadlock or lock timeout
     * in step 2 or 3 is therefore recognised and retried by TransactionManager;
     * running the batch again is safe, because the copy skips ids the archive
     * already holds and the delete removes only proven copies.
     *
     * @param int $batchSize Maximum rows to process per call.
     * @return int Rows newly copied to the archive by this call.
     */
    public function archiveBatch(int $batchSize = 5000): int {
        global $wpdb;

        $batchSize    = max(1, $batchSize);
        $archiveTable = TableRegistry::activityArchive();

        // Step 1. A read that did not run is not "nothing to archive": the
        // guarded read throws, and this run does nothing.
        try {
            $rows = self::runRead(
                (string) $wpdb->prepare(
                    "SELECT id FROM {$this->table}
                     WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)
                     ORDER BY id ASC
                     LIMIT %d",
                    $batchSize
                ),
                __FUNCTION__,
                true
            );
        } catch (RepositoryReadFailure $e) {
            return 0; // runRead() logged it; nothing copied, nothing deleted.
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // Step 2. The column list is EXPLICIT on both sides, so a new column
        // on the live table is not carried across automatically — it is
        // silently dropped at the 90-day boundary instead. `meta` is listed
        // here for exactly that reason: without it, audit metadata would
        // appear to work for 90 days and then vanish on archive, which is the
        // worst possible shape for a data-loss bug. A column added to
        // bcc_trust_activity in future MUST be added to both lists below, and
        // to the match in step 3.
        // The age test is repeated so that only old rows can ever be touched.
        $copySql = (string) $wpdb->prepare(
            "INSERT IGNORE INTO {$archiveTable} (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
             SELECT id, user_id, action, target_type, target_id, ip_address, created_at, meta FROM {$this->table}
             WHERE id IN ({$placeholders})
               AND created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)",
            ...$ids
        );

        // Step 3. Delete a live row only when the archive holds a row with the
        // same id AND the same content in every copied column, so a copy that
        // did not happen (or an archive id that belongs to some other row)
        // never costs a live row. The two nullable columns use `<=>`, so two
        // NULLs match.
        $deleteSql = (string) $wpdb->prepare(
            "DELETE l FROM {$this->table} l
             INNER JOIN {$archiveTable} a
                ON a.id = l.id
               AND a.user_id = l.user_id
               AND a.action = l.action
               AND a.target_type = l.target_type
               AND a.target_id = l.target_id
               AND a.created_at = l.created_at
               AND a.ip_address <=> l.ip_address
               AND a.meta <=> l.meta
             WHERE l.id IN ({$placeholders})
               AND l.created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)",
            ...$ids
        );

        try {
            // The database's error goes into the exception HERE: once
            // TransactionManager has run its ROLLBACK, `last_error` describes
            // that statement instead (empty when it succeeded).
            /** @var array{0: int, 1: int} $counts */
            $counts = TransactionManager::run(static function () use ($wpdb, $copySql, $deleteSql): array {
                $copied = $wpdb->query($copySql);
                if ($copied === false) {
                    throw new RepositoryException('audit archive: the copy did not run: ' . $wpdb->last_error);
                }
                $deleted = $wpdb->query($deleteSql);
                if ($deleted === false) {
                    throw new RepositoryException('audit archive: the delete did not run: ' . $wpdb->last_error);
                }
                return [(int) $copied, (int) $deleted];
            });
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] audit archive batch failed; rolled back, nothing deleted', [
                'error' => $e->getMessage(),
                'batch' => count($ids),
            ]);
            return 0;
        }

        [$copied, $deleted] = $counts;
        if ($deleted < count($ids)) {
            // Which rows stayed: up to 10 ids, lowest first, so the log
            // points at them. These rows are picked again on every later run,
            // so they need a look. A read that fails here is logged by
            // runRead() and leaves the sample empty; the warning still goes out.
            $keptIds = [];
            $kept    = self::runRead(
                (string) $wpdb->prepare(
                    "SELECT id FROM {$this->table} WHERE id IN ({$placeholders}) ORDER BY id ASC LIMIT %d",
                    ...[...$ids, 10]
                ),
                __FUNCTION__,
                false
            );
            foreach ($kept as $row) {
                $keptIds[] = (int) ($row->id ?? 0);
            }
            \BCC\Core\Log\Logger::warning('[bcc-trust] audit archive: some rows of the batch stay in the live table (no matching archive copy)', [
                'batch'    => count($ids),
                'deleted'  => $deleted,
                'kept_ids' => $keptIds,
            ]);
        }

        return $copied;
    }

    /**
     * Check whether a specific table exists in the database.
     *
     * Generic helper used by admin repair tools that iterate over
     * TableRegistry entries.
     *
     * Intentionally NOT routed through TableRegistry::exists() — repair
     * surfaces must see ground truth, never a cached answer.
     *
     * @param string $tableName Fully-qualified table name.
     * @return bool
     */
    public static function rawTableExists(string $tableName): bool {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tableName)) === $tableName;
    }
}
