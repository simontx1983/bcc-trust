<?php
/**
 * Content Report Repository — read/write access to bcc_content_reports.
 *
 * Phase B: writes a single report row per (reporter, target) pair.
 * Phase C will add reads for the admin queue + threshold-counting.
 *
 * Schema column ref (see schema-content-reports.php):
 *   id, target_kind, target_id, reporter_user_id, reason_code,
 *   comment, status, resolved_by, resolved_at, created_at
 *
 * @package BCC\Trust\Core\Repositories
 * @since V1 (2026-04, §K1 Phase B)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Services\ContentReportService;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentReportRepository
{
    use GuardsReadFailures;

    /**
     * The comment of the report that a staff member's Delete on a review's
     * card adds in their own name, so that Restore has a report to hang on.
     * Staff see it in the reports list. Such a report earns nothing: nobody
     * reported anything.
     */
    public const STAFF_DELETE_COMMENT = 'Deleted from its card in the feed.';

    /**
     * Insert a new report row. Returns the inserted id, or 0 when the
     * UNIQUE constraint blocked a duplicate (reporter already filed a
     * report for this target).
     *
     * Idempotency: the unique key on (reporter, target_kind, target_id)
     * is what enforces "one report per pair." Callers don't need to
     * SELECT first — the INSERT itself is the check.
     */
    public function create(
        int $reporterUserId,
        string $targetKind,
        int $targetId,
        string $reasonCode,
        string $comment
    ): int {
        if ($reporterUserId <= 0 || $targetId <= 0 || $targetKind === '' || $reasonCode === '') {
            return 0;
        }

        global $wpdb;
        $table = TableRegistry::contentReports();

        $inserted = $wpdb->insert(
            $table,
            [
                'target_kind'      => $targetKind,
                'target_id'        => $targetId,
                'reporter_user_id' => $reporterUserId,
                'reason_code'      => $reasonCode,
                // wp's $wpdb->insert handles null fine via the explicit
                // null-typed value when comment is empty, but storing
                // empty string keeps the comment column simpler to read.
                'comment'          => $comment !== '' ? $comment : null,
                'status'           => 0,
                'created_at'       => current_time('mysql'),
            ],
            ['%s', '%d', '%d', '%s', '%s', '%d', '%s']
        );

        if ($inserted === false) {
            // Most-likely cause: UNIQUE constraint violation. Treat as
            // no-op (idempotent retry) rather than surfacing as error.
            return 0;
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * The one report this reporter has about this target takes another reason
     * and counts as filed now: open again, whatever staff decided about it
     * before. One UPDATE, so two requests at once change it once. Its id is
     * read first: nothing is written that couldn't be announced afterwards.
     *
     * @return int|null the report's id; 0 when it already has this reason (or
     *                  there is none); null when the read or the write failed
     */
    public function refile(int $reporterUserId, string $targetKind, int $targetId, string $reasonCode, string $comment): ?int
    {
        $id = $this->idOfReporterOrUnknown($reporterUserId, $targetKind, $targetId);
        if ($id === null || $id === 0) {
            return $id;
        }

        global $wpdb;
        $table = TableRegistry::contentReports();

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET reason_code = %s, comment = NULLIF(%s, ''), status = 0, resolved_by = NULL, resolved_at = NULL, created_at = %s
              WHERE id = %d
                AND reason_code <> %s",
            $reasonCode,
            $comment,
            current_time('mysql'),
            $id,
            $reasonCode
        ));
        if (!is_int($changed)) {
            return null;
        }

        return $changed === 0 ? 0 : $id;
    }

    /**
     * Has this reporter already filed against this target?
     */
    public function exists(int $reporterUserId, string $targetKind, int $targetId): bool
    {
        if ($reporterUserId <= 0 || $targetId <= 0 || $targetKind === '') {
            return false;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE reporter_user_id = %d
                AND target_kind      = %s
                AND target_id        = %d
              LIMIT 1",
            $reporterUserId,
            $targetKind,
            $targetId
        ));
        return $count > 0;
    }

    /** The report this reporter filed against this target, or 0. */
    public function idOfReporter(int $reporterUserId, string $targetKind, int $targetId): int
    {
        return $this->idOfReporterOrUnknown($reporterUserId, $targetKind, $targetId) ?? 0;
    }

    /** The same, and null when it could not be read. */
    private function idOfReporterOrUnknown(int $reporterUserId, string $targetKind, int $targetId): ?int
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        $sql = (string) $wpdb->prepare(
            "SELECT id FROM {$table}
              WHERE reporter_user_id = %d
                AND target_kind      = %s
                AND target_id        = %d
              LIMIT 1",
            $reporterUserId,
            $targetKind,
            $targetId
        );

        try {
            return (int) self::runReadVar($sql, __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }
    }

    /**
     * Count UPHELD (status = 1, resolved) reports filed by a user since a
     * MySQL DATETIME boundary. A contribution-recovery signal ("reporting
     * scams"). Only upheld reports count — dismissed (status = 2) and
     * still-pending (status = 0) reports earn nothing, so spam/false
     * reporting can't farm recovery. Nor does a report that a staff member's
     * Delete added ({@see self::STAFF_DELETE_COMMENT}). Aggregate COUNT —
     * bounded.
     */
    public function countUpheldByReporterSince(int $reporterUserId, string $sinceMysql): int
    {
        if ($reporterUserId <= 0 || $sinceMysql === '') {
            return 0;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE reporter_user_id = %d
                AND status           = 1
                AND (comment IS NULL OR comment <> %s)
                AND created_at      >= %s",
            $reporterUserId,
            self::STAFF_DELETE_COMMENT,
            $sinceMysql
        ));
    }

    /**
     * How many reports a member filed in the last 24 hours, whatever became
     * of them. Null when the read did not run, never a "0".
     */
    public function countFiledInLastDayOrUnknown(int $reporterUserId): ?int
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        // created_at is written in site time, so it is compared in site time.
        $sql = (string) $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE reporter_user_id = %d
                AND created_at > DATE_SUB(%s, INTERVAL 24 HOUR)",
            $reporterUserId,
            current_time('mysql')
        );

        try {
            return (int) self::runReadVar($sql, __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null;
        }
    }

    /**
     * Single-row read by id — used by the admin resolve endpoint.
     *
     * @return object{
     *   id: int|numeric-string,
     *   target_kind: string,
     *   target_id: int|numeric-string,
     *   reporter_user_id: int|numeric-string,
     *   reason_code: string,
     *   comment: string|null,
     *   status: int|numeric-string,
     *   resolved_by: int|numeric-string|null,
     *   resolved_at: string|null,
     *   created_at: string
     * }|null
     */
    public function findById(int $id): ?object
    {
        if ($id <= 0) {
            return null;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, target_kind, target_id, reporter_user_id, reason_code,
                    comment, status, resolved_by, resolved_at, created_at
               FROM {$table}
              WHERE id = %d
              LIMIT 1",
            $id
        ));
        if (!is_object($row)) {
            return null;
        }
        /** @var object{
         *   id: int|numeric-string,
         *   target_kind: string,
         *   target_id: int|numeric-string,
         *   reporter_user_id: int|numeric-string,
         *   reason_code: string,
         *   comment: string|null,
         *   status: int|numeric-string,
         *   resolved_by: int|numeric-string|null,
         *   resolved_at: string|null,
         *   created_at: string
         * } $row
         */
        return $row;
    }

    /**
     * Hard ceiling on the reporter_user_ids IN-clause. Mirrors the
     * `number => 50` used by the service when resolving a handle to user
     * ids. Repo refuses to run the query past this ceiling so any
     * accidental unbounded array surfaces immediately rather than
     * generating a runaway IN-list.
     */
    public const REPORTER_IDS_MAX = 50;

    /**
     * Allowed post_kind filter values — the V1 admin UI's chip enum.
     *
     * @var list<string>
     */
    private const ALLOWED_POST_KINDS = ['status', 'blog', 'review', 'photo', 'gif', 'announcement', 'review_reply', 'comment'];

    /**
     * Queue kind → numeric `peepso_activities.act_module_id`.
     *
     * `act_module_id` is a SMALLINT — the pre-2026-07-21 filter compared
     * it against the semantic string ('status'), which never matched, so
     * every POST KIND chip returned an empty queue. Values must stay in
     * lockstep with FeedItemNormalizer::MODULE_TO_KIND (bcc-core) and
     * PeepSoActivityWriter::MODULE_ID_BY_NAME:
     *   1 = PeepSo status (also GIF posts — discriminated by the
     *       `peepso_giphy` post-meta, see buildAdminFilterClauses),
     *   4 = PeepSo photo, 202 = BCC review, 204 = BCC blog.
     *
     * @var array<string, int>
     */
    private const KIND_TO_MODULE_ID = [
        'status' => 1,
        'gif'    => 1,
        'photo'  => 4,
        'review' => 202,
        'blog'   => 204,
        // §4.32.16 — announcement reports are filterable in the admin
        // queue. Display already worked (post_kind passes through the
        // canonical module->kind map); the FILTER did not, because both
        // this map and ALLOWED_POST_KINDS are closed sets. A report that
        // is visible but unfilterable gets lost in a busy queue.
        'announcement' => 205,
        // F-345 — review replies (PeepSoActivityWriter 'review_reply').
        'review_reply' => 206,
    ];

    /**
     * Paginated admin queue read. `$status` filters: 0 = pending,
     * 1 = resolved, 2 = dismissed; null = all. Newest first.
     *
     * `$filters` is an optional cleaned filter bag (the service is the
     * only producer of this bag — it has already validated the inputs
     * and resolved any reporter handle to a list of user ids):
     *
     *   - reason            string|null   one of ContentReportService::REASON_CODES
     *   - reporter_user_ids list<int>|null bounded at REPORTER_IDS_MAX
     *   - post_kind         string|null   one of ALLOWED_POST_KINDS
     *   - since_mysql       string|null   'Y-m-d H:i:s' UTC
     *   - until_mysql       string|null   'Y-m-d H:i:s' UTC
     *
     * Unknown filter values are ignored defensively (the service is
     * still the canonical validator).
     *
     * @param array{
     *   reason?: string|null,
     *   reporter_user_ids?: list<int>|null,
     *   post_kind?: string|null,
     *   since_mysql?: string|null,
     *   until_mysql?: string|null
     * }|null $filters
     * @return list<object{
     *   id: int|numeric-string,
     *   target_kind: string,
     *   target_id: int|numeric-string,
     *   reporter_user_id: int|numeric-string,
     *   reason_code: string,
     *   comment: string|null,
     *   status: int|numeric-string,
     *   created_at: string
     * }>
     */
    public function findForAdmin(?int $status, int $limit, int $offset, ?array $filters = null): array
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        [$conditions, $params, $joinSql] = self::buildAdminFilterClauses($status, $filters);

        $params[] = $limit;
        $params[] = $offset;

        $whereSql = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);

        $sql = "SELECT r.id, r.target_kind, r.target_id, r.reporter_user_id, r.reason_code,
                       r.comment, r.status, r.created_at
                  FROM {$table} r
                  {$joinSql}
                  {$whereSql}
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT %d OFFSET %d";

        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params));
        /** @var list<object{
         *   id: int|numeric-string,
         *   target_kind: string,
         *   target_id: int|numeric-string,
         *   reporter_user_id: int|numeric-string,
         *   reason_code: string,
         *   comment: string|null,
         *   status: int|numeric-string,
         *   created_at: string
         * }> $rows
         */
        return $rows ?: [];
    }

    /**
     * Total count for the admin queue's pagination block. Same filter
     * semantics as findForAdmin().
     *
     * @param array{
     *   reason?: string|null,
     *   reporter_user_ids?: list<int>|null,
     *   post_kind?: string|null,
     *   since_mysql?: string|null,
     *   until_mysql?: string|null
     * }|null $filters
     */
    public function countForAdmin(?int $status, ?array $filters = null): int
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        [$conditions, $params, $joinSql] = self::buildAdminFilterClauses($status, $filters);

        // Fast-path: no filters at all. Avoids prepare() with zero args
        // (which $wpdb tolerates but warns about in some configurations).
        if ($status === null && $conditions === [] && $joinSql === '') {
            return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        }

        $whereSql = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $sql = "SELECT COUNT(*) FROM {$table} r {$joinSql} {$whereSql}";

        if ($params === []) {
            return (int) $wpdb->get_var($sql);
        }
        return (int) $wpdb->get_var($wpdb->prepare($sql, ...$params));
    }

    /**
     * Build the WHERE/JOIN/params triple shared by findForAdmin and
     * countForAdmin. Keeps the two queries in lockstep — any future
     * filter is wired in one place.
     *
     * Returns: [conditions, params, joinSql]
     *
     * @param array{
     *   reason?: string|null,
     *   reporter_user_ids?: list<int>|null,
     *   post_kind?: string|null,
     *   since_mysql?: string|null,
     *   until_mysql?: string|null
     * }|null $filters
     * @return array{0: list<string>, 1: list<int|string>, 2: string}
     */
    private static function buildAdminFilterClauses(?int $status, ?array $filters): array
    {
        /** @var list<string> $conditions */
        $conditions = [];
        /** @var list<int|string> $params */
        $params     = [];
        $joinSql    = '';

        if ($status !== null) {
            $conditions[] = 'r.status = %d';
            $params[]     = $status;
        }

        if ($filters === null) {
            return [$conditions, $params, $joinSql];
        }

        $reason = isset($filters['reason']) && is_string($filters['reason']) ? $filters['reason'] : null;
        if ($reason !== null && in_array($reason, ContentReportService::REASON_CODES, true)) {
            $conditions[] = 'r.reason_code = %s';
            $params[]     = $reason;
        }

        $reporterIds = $filters['reporter_user_ids'] ?? null;
        if (is_array($reporterIds) && $reporterIds !== []) {
            $count = count($reporterIds);
            if ($count > self::REPORTER_IDS_MAX) {
                // Defense-in-depth: the service is supposed to cap at 50
                // (matches the get_users number). If it didn't, error
                // early rather than fan out a runaway IN-list.
                if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::warning(
                        '[ContentReportRepository] reporter_user_ids exceeds cap; truncating',
                        ['count' => $count, 'cap' => self::REPORTER_IDS_MAX]
                    );
                }
                $reporterIds = array_slice($reporterIds, 0, self::REPORTER_IDS_MAX);
            }
            $placeholders = implode(',', array_fill(0, count($reporterIds), '%d'));
            $conditions[] = "r.reporter_user_id IN ({$placeholders})";
            foreach ($reporterIds as $rid) {
                $params[] = (int) $rid;
            }
        }

        $postKind = isset($filters['post_kind']) && is_string($filters['post_kind']) ? $filters['post_kind'] : null;
        if ($postKind !== null && in_array($postKind, self::ALLOWED_POST_KINDS, true)) {
            global $wpdb;
            $activities = $wpdb->prefix . 'peepso_activities';
            // LEFT JOIN by design: rows whose target_kind is not
            // feed_item have no matching pa row, but we still want the
            // act_module_id filter below to exclude them. NULL never
            // equals a literal, so the WHERE silently drops non-matches
            // (deleted activities, non-feed_item kinds, mismatched module).
            $joinSql .= " LEFT JOIN {$activities} pa
                            ON pa.act_id = r.target_id
                           AND r.target_kind = 'feed_item' ";
            // PeepSo gives a comment the module of a status post, so only the
            // post it hangs under tells the two apart.
            if ($postKind === 'comment') {
                $conditions[] = 'pa.act_comment_object_id > 0';
            } else {
                $conditions[] = 'pa.act_module_id = %d';
                $params[]     = self::KIND_TO_MODULE_ID[$postKind];
            }

            // status and gif share module 1 — a `peepso_giphy` post-meta
            // on the backing wp_post marks the GIF ones (same layer-2
            // discrimination as FeedHydrationPipeline / GifRepository).
            if ($postKind === 'status' || $postKind === 'gif') {
                $conditions[] = 'pa.act_comment_object_id = 0';
                $joinSql .= " LEFT JOIN {$wpdb->postmeta} gifmeta
                                ON gifmeta.post_id  = pa.act_external_id
                               AND gifmeta.meta_key = %s ";
                // Join params render before condition params in the
                // final statement; keep ordering by prepending.
                array_unshift($params, GifRepository::POST_META_KEY);
                $conditions[] = $postKind === 'gif'
                    ? 'gifmeta.meta_id IS NOT NULL'
                    : 'gifmeta.meta_id IS NULL';
            }
        }

        $sinceMysql = isset($filters['since_mysql']) && is_string($filters['since_mysql']) ? $filters['since_mysql'] : null;
        if ($sinceMysql !== null && $sinceMysql !== '') {
            $conditions[] = 'r.created_at >= %s';
            $params[]     = $sinceMysql;
        }

        $untilMysql = isset($filters['until_mysql']) && is_string($filters['until_mysql']) ? $filters['until_mysql'] : null;
        if ($untilMysql !== null && $untilMysql !== '') {
            $conditions[] = 'r.created_at <= %s';
            $params[]     = $untilMysql;
        }

        return [$conditions, $params, $joinSql];
    }

    /**
     * Update a report's status + record who resolved it. Returns true
     * when the row existed and was updated.
     *
     * Do NOT call this with `$status = STATUS_PENDING` to "un-resolve"
     * a report — that would stamp `resolved_at` with the un-resolution
     * time, which is semantically wrong. Use `setPending()` instead.
     */
    public function updateStatus(int $id, int $status, int $resolvedByUserId): bool
    {
        if ($id <= 0) {
            return false;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $updated = $wpdb->update(
            $table,
            [
                'status'      => $status,
                'resolved_by' => $resolvedByUserId > 0 ? $resolvedByUserId : null,
                'resolved_at' => current_time('mysql'),
            ],
            ['id' => $id],
            ['%d', '%d', '%s'],
            ['%d']
        );

        return $updated !== false && $updated > 0;
    }

    /**
     * Ids of the reports against one target that sit at `$status`.
     * Bounded — a target with more reports than this is a moderation
     * incident, not a queue row; the cap keeps the IN-list below finite.
     *
     * @return list<int>
     */
    public function listIdsForTargetByStatus(string $targetKind, int $targetId, int $status, int $limit = 500): array
    {
        if ($targetId <= 0) {
            return [];
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$table}
              WHERE target_kind = %s AND target_id = %d AND status = %d
              ORDER BY id ASC
              LIMIT %d",
            $targetKind,
            $targetId,
            $status,
            max(1, min(500, $limit))
        ));

        $ids = [];
        foreach ((array) $rows as $raw) {
            if (is_numeric($raw) && (int) $raw > 0) {
                $ids[] = (int) $raw;
            }
        }
        return $ids;
    }

    /**
     * Reporter ids of the PENDING reports against one target, oldest
     * first, bounded. Feeds the F-73 credible-reporter count for auto-hide
     * (one report per reporter per target is a UNIQUE key, so ids are
     * already distinct).
     *
     * @return list<int>
     */
    public function listPendingReporterIdsForTarget(string $targetKind, int $targetId, int $limit = 500): array
    {
        if ($targetId <= 0) {
            return [];
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT reporter_user_id FROM {$table}
              WHERE target_kind = %s AND target_id = %d AND status = 0
              ORDER BY id ASC
              LIMIT %d",
            $targetKind,
            $targetId,
            max(1, min(500, $limit))
        ));

        $ids = [];
        foreach ((array) $rows as $raw) {
            if (is_numeric($raw) && (int) $raw > 0) {
                $ids[] = (int) $raw;
            }
        }
        return $ids;
    }

    /**
     * Move a set of reports from one status to another, GUARDED on the
     * expected current status so a row another moderator has since acted
     * on is left alone. Moving to PENDING clears the resolution columns
     * (same rule as setPending()); any other target stamps the resolver.
     *
     * @param list<int> $ids
     * @return int Rows moved (0 for an empty list), or -1 on DB error.
     */
    public function transitionStatus(array $ids, int $fromStatus, int $toStatus, int $resolvedByUserId): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return 0;
        }
        $ids = array_slice($ids, 0, 500);

        global $wpdb;
        $table        = TableRegistry::contentReports();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        if ($toStatus === 0) {
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET status = 0, resolved_by = NULL, resolved_at = NULL
                  WHERE status = %d AND id IN ({$placeholders})",
                $fromStatus,
                ...$ids
            );
        } else {
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET status = %d, resolved_by = %d, resolved_at = %s
                  WHERE status = %d AND id IN ({$placeholders})",
                $toStatus,
                max(0, $resolvedByUserId),
                current_time('mysql'),
                $fromStatus,
                ...$ids
            );
        }

        $result = $wpdb->query($sql);
        return $result === false ? -1 : (int) $result;
    }

    /**
     * Flip a report back to PENDING and clear the resolution columns.
     *
     * The bounded recovery path (§K1 admin-queue undo affordance —
     * see pattern-registry.md "Moderation recovery affordances")
     * uses this to return a report to the queue after a moderator
     * reverses a hide/dismiss/restore within the 30-second window.
     *
     * `resolved_at` and `resolved_by` are explicitly set to NULL so a
     * future audit / list query reading those columns sees an un-acted
     * report rather than a misleading "resolved at T-5s by admin A"
     * stamp. The audit trail of the round-trip lives in
     * `bcc_trust_audit_log` (`admin_undo_*`), not in column drift.
     */
    public function setPending(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        $updated = $wpdb->update(
            $table,
            [
                'status'      => 0,    // STATUS_PENDING — kept literal to avoid
                'resolved_by' => null, // a cross-namespace const dep here.
                'resolved_at' => null,
            ],
            ['id' => $id],
            ['%d', '%d', '%s'],
            ['%d']
        );

        return $updated !== false && $updated > 0;
    }

    /**
     * Does any report against this target sit at STATUS 1
     * (resolved-action_taken)? The R1 Apprentice-confirmation predicate
     * consults exactly this — pending reports (status 0) deliberately
     * do not count (raw accusations never block Rank).
     *
     * F-489: tri-state. Null when the read did not run (a VERIFIED read,
     * {@see GuardsReadFailures::runReadVar()}: query()'s own return and
     * last_error), never a "0" the caller would read as "nothing upheld".
     * The predicate leaves the confirmation pending on null and re-checks
     * next sweep.
     */
    public function hasUpheldForTargetOrUnknown(string $targetKind, int $targetId): ?bool
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        $sql = (string) $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE target_kind = %s AND target_id = %d AND status = 1
              LIMIT 1",
            $targetKind,
            $targetId
        );

        try {
            $count = self::runReadVar($sql, __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null;
        }

        return (int) $count > 0;
    }

    /**
     * Count of pending (status=0) reports against a target: the auto-hide
     * threshold's cheap pre-filter and the queue's "has more" flag.
     */
    public function countPendingForTarget(string $targetKind, int $targetId): int
    {
        if ($targetId <= 0 || $targetKind === '') {
            return 0;
        }
        global $wpdb;
        $table = TableRegistry::contentReports();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
              WHERE target_kind = %s
                AND target_id   = %d
                AND status      = 0",
            $targetKind,
            $targetId
        ));
    }

    /**
     * Retention sweep: hard-delete CLOSED reports (resolved or dismissed)
     * whose resolution is older than the configured horizon, in bounded
     * batches. PENDING reports (status = 0) are NEVER deleted — the admin
     * queue still needs them — and the delete keys on resolved_at, so a
     * row is only eligible once it has actually been acted on.
     *
     * Mirrors VoteRepository::cleanupOldDeleted (batched, capped, fail-loud).
     * resolved_at is written in site time (current_time('mysql')); NOW() is
     * close enough at a 90-day horizon (a sub-day tz skew is immaterial and
     * never risks deleting an un-resolved row — the status guard does that).
     *
     * @return int rows deleted
     */
    public function cleanupResolved(): int
    {
        global $wpdb;
        $table = TableRegistry::contentReports();

        $days = defined('BCC_TRUST_CLEANUP_CONTENT_REPORTS')
            ? max(1, (int) BCC_TRUST_CLEANUP_CONTENT_REPORTS)
            : 90;

        $batchSize     = 5000;
        $maxIterations = 20;
        $total         = 0;

        for ($i = 0; $i < $maxIterations; $i++) {
            $affected = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table}
                  WHERE status      <> 0
                    AND resolved_at IS NOT NULL
                    AND resolved_at < DATE_SUB(NOW(), INTERVAL %d DAY)
                  LIMIT %d",
                $days,
                $batchSize
            ));

            if ($affected === false) {
                if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] content_reports cleanup DB error', [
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
}
