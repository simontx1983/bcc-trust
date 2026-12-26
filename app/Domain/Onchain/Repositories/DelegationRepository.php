<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type DelegationRow object{
 *     id: string,
 *     wallet_link_id: string,
 *     chain_id: string,
 *     validator_address: string,
 *     shares: string|null,
 *     amount: string|null,
 *     fetched_at: string,
 *     expires_at: string
 * }
 *
 * @phpstan-type DelegationWithValidator object{
 *     id: string,
 *     wallet_link_id: string,
 *     chain_id: string,
 *     validator_address: string,
 *     shares: string|null,
 *     amount: string|null,
 *     fetched_at: string,
 *     moniker: string|null,
 *     status: string|null,
 *     commission_rate: string|null,
 *     voting_power_rank: string|null
 * }
 */
final class DelegationRepository
{
    public static function table(): string
    {
        return DB::table('onchain_delegations');
    }

    /**
     * Replace the delegation set for a wallet link. Delete-then-insert
     * inside a transaction because delegations mutate — a plain upsert
     * would leak rows for validators the user has undelegated from.
     *
     * Safe to call with an empty $delegations array: clears any existing
     * rows for the wallet link.
     *
     * @param array<int, array{validator_address: string, shares?: string|null, amount?: float|null}> $delegations
     * @return int Number of rows inserted.
     */
    public static function replaceForWalletLink(
        int $walletLinkId,
        int $chainId,
        array $delegations,
        int $ttlSeconds = 6 * HOUR_IN_SECONDS
    ): int {
        global $wpdb;
        $table = self::table();

        $now       = current_time('mysql', true);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);

        // Asked, and answered, BEFORE the try: its catch rolls back, which
        // must never reach a transaction this method did not start.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);
        if ($startToken === null) {
            throw new \RuntimeException('START TRANSACTION failed');
        }
        try {
            // Fail closed if the transaction never opened (DB failover): a
            // no-op START leaves the delete+insert in autocommit with no
            // rollback on partial failure.
            if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
                throw new \RuntimeException('START TRANSACTION failed');
            }
            // F-145: every write is checked. A failure used to be counted as
            // a success, and the transaction COMMITTED after the DELETE —
            // losing the previous delegation set behind a "success" count.
            // Throwing lands in the catch below, which ROLLS BACK, so the
            // previous set survives intact.
            if ($wpdb->delete($table, ['wallet_link_id' => $walletLinkId], ['%d']) === false) {
                throw new \RuntimeException('delete of the previous delegation set failed: ' . $wpdb->last_error);
            }

            $inserted = 0;
            $seen     = [];
            foreach ($delegations as $d) {
                $validator = $d['validator_address'] ?? '';
                if ($validator === '') {
                    continue;
                }
                // uq_wallet_validator (wallet_link_id, validator_address):
                // a provider list naming the same validator twice must not
                // turn into a unique-key failure that rolls back a good set.
                // First occurrence wins.
                if (isset($seen[$validator])) {
                    continue;
                }
                $seen[$validator] = true;

                $shares = isset($d['shares']) ? (string) $d['shares'] : null;
                $amount = isset($d['amount']) ? (float) $d['amount'] : null;

                $row = [
                    'wallet_link_id'    => $walletLinkId,
                    'chain_id'          => $chainId,
                    'validator_address' => $validator,
                    'fetched_at'        => $now,
                    'expires_at'        => $expiresAt,
                ];
                $format = ['%d', '%d', '%s', '%s', '%s'];

                if ($shares !== null) {
                    $row['shares'] = $shares;
                    $format[]      = '%s';
                }
                if ($amount !== null) {
                    $row['amount'] = $amount;
                    $format[]      = '%f';
                }

                if ($wpdb->insert($table, $row, $format) === false) {
                    throw new \RuntimeException('delegation insert failed: ' . $wpdb->last_error);
                }
                $inserted++;
            }

            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('COMMIT failed: ' . $wpdb->last_error);
            }
            return $inserted;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Delete a removed wallet's delegations. Whether they are gone is for
     * the caller to read back ({@see WalletRepository::linkDataLeftOrThrow()}).
     */
    public static function deleteForWalletLink(int $walletLinkId): void
    {
        global $wpdb;
        $wpdb->delete(self::table(), ['wallet_link_id' => $walletLinkId], ['%d']);
    }

    public static function existsForWalletLink(int $walletLinkId): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE wallet_link_id = %d LIMIT 1",
            $walletLinkId
        ));
    }

    /**
     * Load delegations for a wallet link, joined with validator metadata
     * (moniker, status, commission, rank) when the validator is indexed.
     *
     * @return list<DelegationWithValidator>
     */
    public static function getForWalletLink(int $walletLinkId, int $limit = 500): array
    {
        global $wpdb;
        $table      = self::table();
        $validators = ValidatorRepository::table();

        /** @var list<DelegationWithValidator>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id, d.wallet_link_id, d.chain_id, d.validator_address,
                    d.shares, d.amount, d.fetched_at,
                    v.moniker, v.status, v.commission_rate, v.voting_power_rank
             FROM {$table} d
             LEFT JOIN {$validators} v
               ON v.chain_id = d.chain_id
              AND v.operator_address = d.validator_address
             WHERE d.wallet_link_id = %d
             ORDER BY d.amount DESC
             LIMIT %d",
            $walletLinkId,
            $limit
        ));

        return $rows ?: [];
    }
}
