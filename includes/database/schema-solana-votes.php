<?php
/**
 * Solana Vote Accounts Schema
 *
 * One row per Solana validator (wp_bcc_onchain_validators.id): the last
 * finished epoch BCC saw on its vote account with the credit total at its
 * end, and the one open case, if there is one. The history proves that a vote
 * account is still the same one; see SolanaRowDecision.
 *
 *  - vote_account, epoch, credits: whose history it is, and the finished
 *    epoch and total to look for.
 *  - case_kind / case_state: what happened, and whether it waits for staff
 *    (waiting), is being checked (suspected) or is stopped (held). NULL = no
 *    open case.
 *  - seen_identity / seen_vote: what the validator list showed for the case.
 *  - case_since, unclear_since, checked_at: UTC, computed in PHP.
 *  - keep_name: the stored name stays until the identity publishes one.
 *
 * Public chain data only; nothing in it belongs to a member.
 *
 * @package BCC\Trust\Onchain
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_onchain_create_solana_votes_table(): void {
    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();
    $table           = \BCC\Core\DB\DB::table('onchain_solana_votes');

    $sql = "CREATE TABLE {$table} (
        validator_id BIGINT UNSIGNED NOT NULL,
        vote_account VARCHAR(64) DEFAULT NULL,
        epoch BIGINT UNSIGNED DEFAULT NULL,
        credits BIGINT UNSIGNED DEFAULT NULL,
        case_kind VARCHAR(20) DEFAULT NULL,
        case_state VARCHAR(12) DEFAULT NULL,
        seen_identity VARCHAR(64) DEFAULT NULL,
        seen_vote VARCHAR(64) DEFAULT NULL,
        case_since DATETIME DEFAULT NULL,
        unclear_since DATETIME DEFAULT NULL,
        checked_at DATETIME DEFAULT NULL,
        keep_name TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (validator_id),
        KEY idx_case (case_state, case_since)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}
