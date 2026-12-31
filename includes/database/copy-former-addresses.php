<?php
/**
 * One-off: copy the address changes staff confirmed before the table of
 * former addresses existed out of the staff log, the archived part included.
 *
 * Safe to run again: a change that is there already is skipped.
 *
 * Status contract: a failed read or write → INCOMPLETE; else COMPLETE.
 *
 * @package BCC\Trust\Onchain
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bcc_onchain_copy_former_addresses')) {

    function bcc_onchain_copy_former_addresses(): string
    {
        global $wpdb;

        $table      = \BCC\Trust\Onchain\Repositories\FormerAddressRepository::table();
        $validators = \BCC\Trust\Onchain\Repositories\ValidatorRepository::table();
        $registry   = \BCC\Trust\Core\Database\TableRegistry::class;

        foreach ([$registry::activity(), $registry::activityArchive()] as $log) {
            $entries = $wpdb->get_results($wpdb->prepare(
                "SELECT v.id, v.chain_id, a.created_at, a.meta
                   FROM {$log} a
                   JOIN {$validators} v ON v.id = a.target_id
                  WHERE a.action = %s
                  ORDER BY a.id ASC
                  LIMIT 5000",
                \BCC\Trust\Onchain\Services\SolanaIdentityChange::AUDIT_ACTION
            ));
            if ($wpdb->last_error !== '') {
                return BCC_TRUST_MIGRATION_INCOMPLETE;
            }
            foreach ($entries as $entry) {
                $meta = json_decode((string) $entry->meta, true);
                $from = is_array($meta) ? ($meta['previous_identity'] ?? null) : null;
                if (!is_string($from) || $from === '') {
                    continue;
                }
                if ($wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$table} (validator_id, address, changed_at, chain_id, changed_by) VALUES (%d, %s, %s, %d, 'staff')",
                    (int) $entry->id,
                    $from,
                    (string) $entry->created_at,
                    (int) $entry->chain_id
                )) === false) {
                    return BCC_TRUST_MIGRATION_INCOMPLETE;
                }
            }
        }

        return BCC_TRUST_MIGRATION_COMPLETE;
    }
}
