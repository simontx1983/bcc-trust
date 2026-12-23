<?php
/**
 * Gone handles: the handles of deleted accounts, so that nobody else can
 * take one.
 *
 * One row per handle and nothing else: its fingerprint (GoneHandles::
 * fingerprint(), SHA-256 in hex). No handle, no user id, no date. Rows are
 * only ever added.
 *
 * The primary key serves the one read (is this handle on the list?) and
 * makes adding the same handle twice harmless.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_gone_handles_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_gone_handles';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        fingerprint CHAR(64) NOT NULL,
        PRIMARY KEY (fingerprint)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Gone handles table installed', []);
}
