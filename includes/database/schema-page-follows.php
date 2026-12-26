<?php
/**
 * Page watches: who watches which page.
 *
 * One row per member and page, whether or not the page has an owner. A
 * claim leaves the rows as they are: watching a page never follows the
 * person who runs it. Following a member is a PeepSo follow
 * (`peepso_user_followers` + `bcc_watch_meta`), which is user→user and
 * cannot say "this page".
 *
 * A row goes when its member stops watching, when the member or the page is
 * deleted, when the member becomes the page's owner, and when a block arises
 * between the member and the page's owner.
 *
 * UNIQUE KEY (user_id, page_id) — a viewer can only follow a given
 * page once. `INSERT … ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)`
 * gives the repository an atomic insert-or-find without a SELECT
 * round-trip.
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since V1.6 (validator directory backfill, 2026-05-13)
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_page_follows_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_page_follows';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        page_id BIGINT UNSIGNED NOT NULL,
        card_kind VARCHAR(32) NOT NULL,
        tier_at_watch VARCHAR(20) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_user_page (user_id, page_id),
        KEY idx_user_id (user_id),
        KEY idx_page_id (page_id),
        KEY idx_card_kind (card_kind),
        KEY idx_created_at (created_at)
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if (class_exists('\\BCC\\Core\\Log\\Logger')) {
        \BCC\Core\Log\Logger::info('[bcc-trust] Page follows table installed', []);
    }
}
