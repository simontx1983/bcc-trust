<?php
/**
 * Former Validator Addresses Schema
 *
 * One row for each time a stored validator got a new operator address: the
 * address it had before. The validator (wp_bcc_onchain_validators.id) and its
 * vote account stayed the same; see SolanaIdentityChange.
 *
 *  - address: what it was called until then. The present address is in the
 *    validators table only.
 *  - changed_at: UTC.
 *  - changed_by: 'staff' (the button) or 'run' (the validator index).
 *
 * Kept for good: links, searches and claims from before still name the old
 * address. Public chain data only; nothing in it belongs to a member.
 *
 * @package BCC\Trust\Onchain
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_onchain_create_former_addresses_table(): void {
    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();
    $table           = \BCC\Core\DB\DB::table('onchain_former_addresses');

    $sql = "CREATE TABLE {$table} (
        validator_id BIGINT UNSIGNED NOT NULL,
        address VARCHAR(128) NOT NULL,
        changed_at DATETIME NOT NULL,
        chain_id BIGINT UNSIGNED NOT NULL,
        changed_by VARCHAR(8) NOT NULL,
        PRIMARY KEY (validator_id, address, changed_at),
        KEY idx_chain_address (chain_id, address)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}
