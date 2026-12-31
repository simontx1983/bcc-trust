<?php
/**
 * Claim Holds Schema
 *
 * One row per hold staff put on wallet claims with one validator key. While
 * ended_at is NULL, nobody can claim a validator with that key.
 *
 *  - claim_key: the validator's key as ClaimKey writes it. It covers every
 *    validator with the same key, on every chain, also ones listed later.
 *  - owner_key: Solana only, an owner key the announcement names; it stops
 *    every proof made with that key.
 *  - page_id / validator_id: where the hold was set.
 *  - source, named_address, note, owner_yes, end_reason: what staff wrote.
 *  - last_try_at / last_try_by: the last member refused while a wallet with
 *    the held key was connected.
 *
 * Rows are never deleted: an ended hold stays as a record. The history of
 * each change is in the validator relationship log.
 *
 * @package BCC\Trust\Onchain
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_onchain_create_claim_holds_table(): void {
    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();
    $table           = \BCC\Core\DB\DB::table('onchain_claim_holds');

    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        page_id BIGINT UNSIGNED NOT NULL,
        validator_id BIGINT UNSIGNED NOT NULL,
        claim_key VARCHAR(160) NOT NULL,
        owner_key VARCHAR(160) DEFAULT NULL,
        source VARCHAR(500) NOT NULL,
        named_address VARCHAR(128) NOT NULL DEFAULT '',
        note TEXT NOT NULL,
        owner_yes TEXT NOT NULL,
        set_by BIGINT UNSIGNED NOT NULL,
        set_at DATETIME NOT NULL,
        last_try_at DATETIME DEFAULT NULL,
        last_try_by BIGINT UNSIGNED DEFAULT NULL,
        ended_by BIGINT UNSIGNED DEFAULT NULL,
        ended_at DATETIME DEFAULT NULL,
        end_reason TEXT DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_ended (ended_at)
    ) ENGINE=InnoDB {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}
