<?php

namespace BCC\Trust\Disputes\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\DTO\RowAssert;
use BCC\Trust\Core\Support\UrgentReportReasons;
use BCC\Trust\Disputes\Domain\ReportStatus;
use BCC\Trust\Disputes\DTO\AdminReportRowDTO;
use BCC\Trust\Disputes\DTO\UserReportDTO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every query against the user-reports table (bcc_user_reports):
 * report creation + abuse ceilings, admin list/count shapes, status
 * transitions, and the reported-user / admin email idempotency claims.
 *
 * Extracted verbatim from DisputeRepository (Phase 3.1 split). Distinct
 * from Core's ContentReportRepository (content reports) — this table
 * stores user-against-user reports. Schema creation remains in
 * DisputeRepository::install() (single activation entry point).
 *
 * `page_id` is where the member was reported from: 0 = their profile, else
 * the validator page they run. The two never count together: "already
 * reported" or "too many reports" would otherwise tell a member who runs a
 * page.
 */
class UserReportRepository
{
    use \BCC\Trust\Onchain\Repositories\GuardsReadFailures;

    /** Cache group for all dispute-related keys. */
    private const CACHE_GROUP = DisputeRepositorySupport::CACHE_GROUP;

    /** TTL for data that changes frequently (counts, active queues). */
    private const TTL_HOT = DisputeRepositorySupport::TTL_HOT;

    /** User reports table columns. */
    private const REPORT_COLUMNS = 'id, reported_id, reporter_id, page_id, reason_key, reason_detail, status, created_at, reviewed_at';

    public static function user_reports_table(): string
    {
        return DB::table('user_reports');
    }

    /**
     * Did $reporterId file a report against $reportedId at or after
     * $sinceMysql? Any status counts — a report that was later
     * withdrawn or resolved still establishes the relationship that
     * makes a subsequent down-review retaliatory. Used by
     * VoteEligibilityChecker's retaliation guard on direct person-
     * reviews. Bounded by LIMIT 1.
     *
     * Only reports from the profile: the guard's answer names the reporter,
     * and a report from a page must not tell its operator who sent it.
     */
    public static function existsRecentReportBetween(int $reporterId, int $reportedId, string $sinceMysql): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE reporter_id = %d AND reported_id = %d AND page_id = 0 AND created_at >= %s
             LIMIT 1",
            $reporterId, $reportedId, $sinceMysql
        ));

        return (bool) $existing;
    }

    /**
     * Check whether an active (open) report already exists from reporter to
     * reported user, from the same place ($pageId, 0 = the profile). For a
     * reason staff must see first only one with that same reason counts.
     */
    public static function hasActiveReport(int $reporterId, int $reportedId, int $pageId, string $reasonKey): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE reporter_id = %d AND reported_id = %d AND page_id = %d AND status IN ('open', 'reviewing')
               AND (%d = 0 OR reason_key = %s)
             LIMIT 1",
            $reporterId, $reportedId, $pageId, (int) UrgentReportReasons::isStaffFirst($reasonKey), $reasonKey
        ));

        return (bool) $existing;
    }

    /**
     * Count reports submitted by a user within the last 24 hours.
     */
    public static function countRecentReportsByReporter(int $reporterId): int
    {
        global $wpdb;
        $table = self::user_reports_table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE reporter_id = %d
               AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)",
            $reporterId
        ));
    }

    /**
     * Insert a user report row. $pageId: the page it was sent from, 0 = the
     * member's profile. A reason staff must see first gets through past the
     * open reports of others, and past the reporter's own with another reason.
     *
     * @return int|null  The new report ID, or null on failure.
     */
    public static function createReport(int $reportedId, int $reporterId, string $reasonKey, string $reasonDetail, int $pageId = 0): ?int
    {
        global $wpdb;
        $table = self::user_reports_table();

        if (!DisputeRepositorySupport::beginTx()) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] START TRANSACTION failed in createReport', [
                'db_error' => (string) $wpdb->last_error,
            ]);
            return null;
        }
        $urgent = UrgentReportReasons::isStaffFirst($reasonKey);

        // Atomic daily limit + duplicate check under FOR UPDATE lock.
        $recentCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE reporter_id = %d
               AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
             FOR UPDATE",
            $reporterId
        ));
        if ($recentCount >= 5) {
            DisputeRepositorySupport::rollbackTx('createReport:daily_limit');
            return null;
        }

        $hasDupe = (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE reporter_id = %d AND reported_id = %d AND page_id = %d AND status IN ('open', 'reviewing')
               AND (%d = 0 OR reason_key = %s)
             LIMIT 1
             FOR UPDATE",
            $reporterId, $reportedId, $pageId, (int) $urgent, $reasonKey
        ));
        if ($hasDupe) {
            DisputeRepositorySupport::rollbackTx('createReport:duplicate');
            return null;
        }

        // Enforce the per-target ceiling atomically inside the transaction.
        // The controller-level check is pre-transaction and subject to TOCTOU.
        // This FOR UPDATE lock serialises concurrent reporters targeting the
        // same user, preventing coordinated ceiling bypass.
        $targetOpenCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE reported_id = %d AND page_id = %d AND status = 'open'
             FOR UPDATE",
            $reportedId, $pageId
        ));
        if ($targetOpenCount >= 10 && !$urgent) {
            DisputeRepositorySupport::rollbackTx('createReport:target_ceiling');
            return null;
        }

        // Stamp created_at explicitly in UTC. The column DEFAULT is
        // CURRENT_TIMESTAMP (MySQL session tz — LOCAL), but every read of
        // this column compares against UTC (`UTC_TIMESTAMP()` daily cap +
        // gmdate() retaliation cutoff). Relying on the local default made
        // the "5 reports / 24h" cap a ~19h window on any non-UTC MySQL.
        $wpdb->insert($table, [
            'reported_id'   => $reportedId,
            'reporter_id'   => $reporterId,
            'page_id'       => $pageId,
            'reason_key'    => $reasonKey,
            'reason_detail' => $reasonDetail,
            'status'        => 'open',
            'created_at'    => current_time('mysql', true),
        ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s']);

        $id = (int) $wpdb->insert_id;
        if (!$id) {
            DisputeRepositorySupport::rollbackTx('createReport:insert_failed');
            return null;
        }

        if (!DisputeRepositorySupport::commitTx('createReport')) {
            // COMMIT failed → insert was rolled back by MySQL.  Return null
            // so the caller treats this as a write failure and the user can retry.
            return null;
        }

        wp_cache_delete('report_status_counts', self::CACHE_GROUP);

        return $id;
    }

    // ── Admin query methods ──────────────────────────────────────────────────

    /**
     * Get report counts grouped by status.
     *
     * @return array<string, int>
     */
    public static function getReportStatusCounts(): array
    {
        $cacheKey = 'report_status_counts';
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        if ($cached !== false) {
            return $cached;
        }

        global $wpdb;
        $table = self::user_reports_table();

        // F-101: a failed read used to cache {} (every status 0) for
        // TTL_HOT. It now answers {} for this call only.
        try {
            /** @var list<object{status: string, cnt: numeric-string}> $rows */
            $rows = self::runRead(
                "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status LIMIT 10",
                __FUNCTION__,
                true
            );
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return [];
        }

        $counts = [];
        foreach ($rows as $r) {
            $counts[$r->status] = (int) $r->cnt;
        }

        wp_cache_set($cacheKey, $counts, self::CACHE_GROUP, self::TTL_HOT);
        return $counts;
    }

    /**
     * Count reports for admin list, optionally filtered by status.
     */
    public static function countReportsForAdminList(?string $status): int
    {
        global $wpdb;
        $table = self::user_reports_table();

        if ($status) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status = %s",
                $status
            ));
        }

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    /**
     * Paginated report list for admin, with joined user display names.
     *
     * @return list<AdminReportRowDTO>
     */
    public static function getReportsForAdminList(?string $status, string $orderBy, string $order, int $limit, int $offset): array
    {
        global $wpdb;
        $table = self::user_reports_table();

        $allowed = ['id', 'status', 'created_at'];
        if (!in_array($orderBy, $allowed, true)) {
            $orderBy = 'id';
        }
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';

        $where  = '1=1';
        $params = [];

        if ($status) {
            $where   .= ' AND r.status = %s';
            $params[] = $status;
        }

        $sql = "SELECT r.id, r.reported_id, r.reporter_id, r.page_id, r.reason_key, r.reason_detail,
                       r.status, r.created_at, r.reviewed_at,
                       reported.display_name AS reported_name,
                       reporter.display_name AS reporter_name
                FROM {$table} r
                LEFT JOIN {$wpdb->users} reported ON r.reported_id = reported.ID
                LEFT JOIN {$wpdb->users} reporter ON r.reporter_id = reporter.ID
                WHERE {$where}
                ORDER BY r.{$orderBy} {$order}
                LIMIT %d OFFSET %d";

        $params[] = $limit;
        $params[] = $offset;

        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $dtos = [];
        foreach ($rows as $row) {
            $dtos[] = new AdminReportRowDTO(
                id:            RowAssert::requireDigitInt($row, 'id'),
                reported_id:   RowAssert::requireDigitInt($row, 'reported_id'),
                reporter_id:   RowAssert::requireDigitInt($row, 'reporter_id'),
                reason_key:    RowAssert::requireString($row, 'reason_key'),
                reason_detail: RowAssert::requireString($row, 'reason_detail'),
                status:        ReportStatus::assert(RowAssert::requireString($row, 'status')),
                created_at:    RowAssert::requireString($row, 'created_at'),
                reviewed_at:   RowAssert::optString($row, 'reviewed_at'),
                reported_name: RowAssert::optString($row, 'reported_name'),
                reporter_name: RowAssert::optString($row, 'reporter_name'),
                page_id:       RowAssert::requireDigitInt($row, 'page_id'),
            );
        }
        return $dtos;
    }

    /**
     * Count open reports against a single target user, sent from one place
     * ($pageId, 0 = the profile). Used to cap coordinated report campaigns.
     */
    public static function countActiveReportsAgainst(int $reportedId, int $pageId = 0): int
    {
        global $wpdb;
        $table = self::user_reports_table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE reported_id = %d AND page_id = %d AND status = 'open'",
            $reportedId,
            $pageId
        ));
    }

    public static function getReportById(int $reportId): ?UserReportDTO
    {
        global $wpdb;
        $table = self::user_reports_table();

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT " . self::REPORT_COLUMNS . " FROM {$table} WHERE id = %d LIMIT 1",
            $reportId
        ), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        return new UserReportDTO(
            id:            RowAssert::requireDigitInt($row, 'id'),
            reported_id:   RowAssert::requireDigitInt($row, 'reported_id'),
            reporter_id:   RowAssert::requireDigitInt($row, 'reporter_id'),
            reason_key:    RowAssert::requireString($row, 'reason_key'),
            reason_detail: RowAssert::requireString($row, 'reason_detail'),
            status:        ReportStatus::assert(RowAssert::requireString($row, 'status')),
            created_at:    RowAssert::requireString($row, 'created_at'),
            reviewed_at:   RowAssert::optString($row, 'reviewed_at'),
            page_id:       RowAssert::requireDigitInt($row, 'page_id'),
        );
    }

    /**
     * Transition a report from 'open' to the given status.
     *
     * The WHERE clause includes `status = 'open'` to prevent invalid
     * state transitions (e.g., dismissed -> reviewed).
     *
     * @return bool True if exactly one row was updated, false otherwise.
     */
    public static function updateReportStatus(int $reportId, string $status): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, reviewed_at = %s WHERE id = %d AND status = 'open'",
            $status,
            gmdate('Y-m-d H:i:s'),
            $reportId
        ));

        if ($result !== false && $result > 0) {
            wp_cache_delete('report_status_counts', self::CACHE_GROUP);
        }

        return $result !== false && $result > 0;
    }

    /**
     * F-310 (M1): give back a claim this request took. Penalize claims the
     * report (open → penalized) BEFORE applying the penalty, so two admins
     * cannot both penalize; when the penalty then does not land, the report
     * returns to `open` instead of reading as penalized. Guarded on the
     * claimed status, so it can only undo this claim.
     */
    public static function reopenReport(int $reportId, string $fromStatus): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'open', reviewed_at = NULL WHERE id = %d AND status = %s",
            $reportId,
            $fromStatus
        ));

        if ($result !== false && $result > 0) {
            wp_cache_delete('report_status_counts', self::CACHE_GROUP);
        }

        return $result !== false && $result > 0;
    }

    // ── Notification idempotency ───────────────────────────────────────────
    //
    // A set marker means "claimed": sent, or the worker died while sending.
    // Nothing tells the two apart, so nothing may clear one by its age.

    /**
     * Atomically claim the right to send the reported-user email.
     * Claim half of claim-before-send; see markResolvedNotified().
     */
    public static function markReportNotified(int $reportId, string $ts): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET notified_at = %s WHERE id = %d AND notified_at IS NULL",
            $ts,
            $reportId
        ));

        return $affected > 0;
    }

    /**
     * Release a tentative reported-user claim when the send failed.
     * Scoped by $ts so only our own claim is cleared.
     */
    public static function clearReportNotified(int $reportId, string $ts): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET notified_at = NULL
             WHERE id = %d AND notified_at = %s",
            $reportId,
            $ts
        ));

        return $affected > 0;
    }

    /**
     * Atomically claim the right to send the admin-report email.
     * Claim half of claim-before-send; see markResolvedNotified().
     * Uses the dedicated admin_notified_at column so admin notifications
     * have their own idempotency slot separate from the user-facing
     * notified_at.
     */
    public static function markAdminReportNotified(int $reportId, string $ts): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET admin_notified_at = %s WHERE id = %d AND admin_notified_at IS NULL",
            $ts,
            $reportId
        ));

        return $affected > 0;
    }

    /**
     * Release a tentative admin-report claim when the send failed.
     * Scoped by $ts so only our own claim is cleared.
     */
    public static function clearAdminReportNotified(int $reportId, string $ts): bool
    {
        global $wpdb;
        $table = self::user_reports_table();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET admin_notified_at = NULL
             WHERE id = %d AND admin_notified_at = %s",
            $reportId,
            $ts
        ));

        return $affected > 0;
    }
}
