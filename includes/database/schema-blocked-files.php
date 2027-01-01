<?php
/**
 * Pictures taken offline, one row per file.
 *
 * BlockedFileRepository is the only reader and writer. The files themselves lie
 * in bcc-core's ClosedFolder as `<block>/<part>`.
 *
 * - `block`: what was taken offline together, one picture in all its sizes or
 *   all pictures of one post. Its files share this key and come back together.
 * - `picture`: the picture without its size, `path`: this file's place. Both
 *   start with `users/`, `groups/` or `uploads/`.
 * - `request_id`: the removal request that asked for it, 0 = none.
 * - `blocked_by`: the person who pressed, 0 = the server.
 * - `gone`: 1 = the member removed the picture while it was blocked. It does
 *   not come back.
 *
 * A row does not go with an account. Every time is UTC.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_blocked_files_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_blocked_files';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        block CHAR(32) NOT NULL,
        part SMALLINT UNSIGNED NOT NULL,
        request_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        picture VARCHAR(150) NOT NULL,
        path VARCHAR(190) NOT NULL,
        bytes BIGINT UNSIGNED NOT NULL,
        sha256 CHAR(64) NOT NULL,
        blocked_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        blocked_at DATETIME NOT NULL,
        restored_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        restored_at DATETIME NULL,
        gone TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY block_part (block, part),
        KEY idx_picture (picture),
        KEY idx_request (request_id),
        KEY idx_sha256 (sha256)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Blocked files table installed', []);
}
