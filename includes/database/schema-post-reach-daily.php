<?php
/**
 * Post Reach Daily Table Schema
 *
 * F-324 post analytics, REACH half. One row per
 * (post, UTC day, distribution source) holding an additive counter,
 * `views`. Written on the request path by
 * PostReachRepository::incrementViews(), one statement for all the posts of
 * a request: `INSERT … ON DUPLICATE KEY UPDATE views = views + 1`.
 *
 * ── WHY (post, day, source) AND NOT A LIFETIME ROW ──────────────────
 * Keying per day is what bounds write contention. A lifetime-per-post row
 * would be a single hot row for a popular post, serialising every view
 * behind one row lock. Per (post, day, source) the writes spread across
 * source buckets and roll to a fresh row every UTC day, so no row stays
 * hot. The (entity, day, source) shape mirrors
 * `schema-login-days.php`; `source` is in the PRIMARY KEY here (not a
 * plain column as it is there) because one post legitimately accrues
 * views from several surfaces on the same day.
 *
 * ── THE COUNTERS ─────────────────────────────────────────────────────
 *   views           every counted view. Nothing about a reader is kept, so a
 *                   reader who loads the post again counts again.
 *   unique_viewers  RETIRED, not written and not read (owner decision,
 *   profile_visits  2027-01-01). Both needed a code per reader. The columns
 *                   stay so that a step back to an older release works.
 *
 * ── SOURCE VALUES ────────────────────────────────────────────────────
 * 'feed' | 'hot' | 'tag' | 'profile' | 'group' | 'direct'
 *
 * ⛔ There is deliberately NO 'cold-start' source. `FeedColdStartService`
 * carries a standing "Deliberately NOT tracked (do not add analytics
 * here)" list which includes per-block performance comparison; a
 * cold-start source would let an author compare the cold-start surface
 * against the feed, which is exactly that. Cold-start views are recorded
 * as 'feed'. This is a hard constraint, not a simplification — do not add
 * the value "for completeness".
 *
 * ── RETENTION: NONE, DELIBERATELY ────────────────────
 * Daily rows are kept INDEFINITELY. There is no collapse and no prune.
 *
 * An earlier draft planned a 90-day window collapsed into a lifetime
 * totals row. Measured rather than assumed, the rows are too small to earn
 * that complexity: ~70 bytes each with overhead, and a row exists only for
 * a (day, source) pair that actually delivered a view. Modelled at a modest
 * posting rate that is on the order of ~11 MB/year; even a pathological
 * post viewed every single day through all six sources contributes ~2,200
 * rows — well under a megabyte — per year.
 *
 * ⭐ Not collapsing is the SAFER design, not merely the cheaper one. A
 * collapse would have to be archive-then-delete inside one guarded method,
 * because docs/pattern-registry.md records that a standalone
 * `AuditLogger::cleanOldLogs()` once preempted an archive path and silently
 * emptied the archive table in production. Keeping the rows means that
 * entire class of defect cannot arise here, and it preserves the per-day
 * history, which is more useful than a collapsed total anyway.
 *
 * Growth is not unwatched: this table is registered in
 * `RetentionHealthRepository`, so if the estimate above is wrong the row
 * count surfaces in the overgrown-table alarm instead of being discovered
 * as a disk problem.
 *
 * `idx_day` stays: it serves day-ranged reads, and would serve a prune if
 * one is ever added. Reads by post use the PRIMARY KEY prefix.
 *
 * ── PRIVACY ──────────────────────────────────────────────────────────
 * This table holds counts only. No viewer identity, no viewer list, and
 * nothing derived from a viewer beyond an increment. It is post-keyed, so
 * it is removed with the post. The view beacon that drives these counters
 * must NEVER write to the audit log — `docs/pattern-registry.md` forbids
 * auditing read paths outright ("Audit is for state transitions, not
 * request volume").
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since F-324 post analytics V1 (2026-11-12)
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_post_reach_daily_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_trust_post_reach_daily';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        post_id BIGINT UNSIGNED NOT NULL,
        day DATE NOT NULL,
        source VARCHAR(20) NOT NULL,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        unique_viewers INT UNSIGNED NOT NULL DEFAULT 0,
        profile_visits INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (post_id, day, source),
        KEY idx_day (day)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Post reach daily table installed', []);
}
