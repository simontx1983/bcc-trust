<?php
/**
 * Member erasures: one row per deleted member, with what still has to be
 * removed after them. MemberErasure writes it before anything is touched
 * and MemberErasureJob works through it.
 *
 * Holds no name, handle, email, address or IP: the member's number, when
 * the deletion was asked for, who started it, whether they were staff, and
 * the names of the steps still open with the last answer of each.
 *
 * `next_run_at` is all the job searches on. It is NULL once nothing is open:
 * such a row costs the job nothing and stays for the later rounds, which
 * count from `requested_at`.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_member_erasures_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_member_erasures';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        user_id BIGINT(20) UNSIGNED NOT NULL,
        requested_at DATETIME NOT NULL,
        started_by VARCHAR(10) NOT NULL,
        was_staff TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
        open_steps TEXT NOT NULL,
        tries SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
        next_run_at DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (user_id),
        KEY idx_next_run (next_run_at)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Member erasures table installed', []);
}
