<?php
/**
 * Who did what with a removal request, one row per step.
 *
 * RemovalRequestLogRepository is the only reader and writer. Only the people
 * who answer requests see it. A step is written down before it happens, so no
 * step is missing here.
 *
 * - `user_id`: the person. `step`: what they did ({@see RemovalRequestDesk}).
 * - `note`: what they wrote or named with it, encrypted. NULL = nothing.
 *
 * Every time is UTC.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_removal_request_log_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_removal_request_log';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        request_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        step VARCHAR(20) NOT NULL,
        note TEXT NULL,
        done_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_request (request_id, id)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Removal request log table installed', []);
}
