<?php
/**
 * Post View Dedupe Table Schema
 *
 * F-324 post analytics. RETIRED (owner decision, 2027-01-01): nothing
 * writes to this table any more. It held one keyed one-way hash per reader,
 * post and UTC day, for a count of different readers that is no longer made.
 *
 * ⛔ Do not write to it again. No code, hash or record of a reader may be
 * made or kept for view counts: only totals per post, day and place
 * (`schema-post-reach-daily.php`).
 *
 * The table and its hourly sweep stay until a later release drops both, so
 * that what was stored is deleted within the 48 hours the privacy copy
 * promises, and so that a step back to the release before still finds its
 * table. `RetentionHealthRepository` keeps watching it.
 *
 * `idx_seen_at` serves both the age cutoff (`WHERE seen_at < %s`) and the
 * row-cap trim (`ORDER BY seen_at ASC LIMIT %d`).
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since F-324 post analytics V1 (2026-11-12)
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_post_view_dedupe_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_trust_post_view_dedupe';
    $charset = $wpdb->get_charset_collate();

    // viewer_hash is BINARY(16), not VARBINARY: it is always exactly 16
    // bytes, and a fixed-width column keeps the PRIMARY KEY compact.
    $sql = "CREATE TABLE {$table} (
        post_id BIGINT UNSIGNED NOT NULL,
        day DATE NOT NULL,
        viewer_hash BINARY(16) NOT NULL,
        seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (post_id, day, viewer_hash),
        KEY idx_seen_at (seen_at)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Post view dedupe table installed', []);
}
