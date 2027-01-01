<?php
/**
 * Requests to remove a picture, from the public form.
 *
 * One row per request. RemovalRequestRepository is the only reader and writer.
 *
 * - `details` holds everything that was typed (place, words, contact, name),
 *   encrypted. The other columns hold nothing typed.
 * - `client_key`: the form makes one random id per request, so the same
 *   request sent twice stays one row.
 * - `number` is what the person who asked gets to name the request by.
 * - `checked`: 1 = the bot check passed, 0 = it did not, NULL = it was not
 *   asked or could not answer. It sorts requests and refuses none.
 * - No IP address, device or member number. A row does not go with an account.
 *
 * Every time is UTC.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_removal_requests_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_removal_requests';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        client_key CHAR(36) NOT NULL,
        number CHAR(9) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        details MEDIUMTEXT NOT NULL,
        good_faith TINYINT(1) NOT NULL DEFAULT 0,
        checked TINYINT(1) NULL,
        received_at DATETIME NOT NULL,
        mailed_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY client_key (client_key),
        KEY idx_number (number),
        KEY idx_received (received_at)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Removal requests table installed', []);
}
