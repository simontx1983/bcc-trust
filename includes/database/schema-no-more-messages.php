<?php
/**
 * The page "Do not contact me again": one row per code whose button was
 * pressed.
 *
 * A code and the time, and nothing else: no address, no IP address, no
 * browser. Rows are only ever added, about
 * 100,000 at most (NoMoreMessagesService::MOST_CODES).
 *
 * `id` gives the owner's list a fixed order to page through; the unique key
 * makes a second press harmless.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_no_more_messages_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_no_more_messages';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        code CHAR(12) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY code (code)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] No more messages table installed', []);
}
