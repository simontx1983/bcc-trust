<?php
/**
 * Feedback: what signed-in members tell the team from the feedback form.
 *
 * One row per message. FeedbackRepository is the only reader and writer.
 *
 * - `kind`, `page_kind`, `device`, `browser` and `theme` are short words from
 *   lists in the code, not ENUMs: a new word needs no table change.
 * - `page_path` holds an address only for public pages that belong to no
 *   person. NULL everywhere else, and `page_kind` says what kind of page it was.
 * - NULL in a context column means "unknown".
 * - No IP address, location, wallet, email address or full browser string.
 *
 * `member_key` (user_id, client_key): the form makes one random id per message,
 * so the same message sent twice stays one row. It also serves the deletion of
 * a member's rows.
 *
 * Every time is UTC. A row goes with its member's account, or
 * FeedbackRepository::KEEP_MONTHS after it was sent.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_feedback_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_feedback';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        client_key CHAR(36) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        message TEXT NOT NULL,
        follow_up TEXT NULL,
        may_message TINYINT(1) NOT NULL DEFAULT 0,
        page_kind VARCHAR(40) NOT NULL,
        page_path VARCHAR(191) NULL,
        device VARCHAR(20) NULL,
        browser VARCHAR(20) NULL,
        browser_version SMALLINT UNSIGNED NULL,
        window_width SMALLINT UNSIGNED NULL,
        window_height SMALLINT UNSIGNED NULL,
        theme VARCHAR(10) NULL,
        site_version VARCHAR(40) NULL,
        runs_validator_page TINYINT(1) NULL,
        sent_at DATETIME NOT NULL,
        mailed_at DATETIME NULL,
        done_at DATETIME NULL,
        done_by BIGINT UNSIGNED NULL,
        PRIMARY KEY (id),
        UNIQUE KEY member_key (user_id, client_key),
        KEY idx_kind_done (kind, done_at),
        KEY idx_done (done_at),
        KEY idx_sent (sent_at)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Feedback table installed', []);
}
