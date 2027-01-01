<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\QuietReads;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The validator pages behind a whole public validator address: the operator
 * address on every network, on Solana the vote account as well.
 *
 * It reads the validator table and the page's own mark, nothing else: no
 * wallet link, no claim, no member. So the answer is the same whether or not
 * somebody claimed the page, and an address that is only a member's wallet
 * finds nothing.
 *
 * Whole addresses only. Part of one, and every ordinary search text, costs
 * no read. A failed read is reported without what was typed (QuietReads).
 */
final class ValidatorAddressRepository
{
    /** Solana, Polkadot: upper and lower case are different characters. */
    private const BASE58 = '/^[1-9A-HJ-NP-Za-km-z]{32,50}$/D';

    /**
     * The Cosmos family and THORChain (prefix, "1", 38 or more), and NEAR (a
     * name, or 64 hex characters). Their addresses are in small letters.
     */
    private const SMALL_LETTERS = '/^(?:[a-z]{1,20}1[a-z0-9]{38,75}|[a-z0-9._-]{1,59}\.near|[a-f0-9]{64})$/D';

    /** Rows read for one address. Two rows can name the same vote account. */
    private const MAX_ROWS = 20;

    /**
     * @return list<int>|null page ids; none when $text is no whole address or
     *                        nothing carries it, null when a read failed (logged)
     */
    public static function pageIdsFor(string $text): ?array
    {
        $text  = trim($text);
        $small = strtolower($text);
        $names = [];
        if (preg_match(self::BASE58, $text) === 1) {
            $names[] = $text;
        }
        if (preg_match(self::SMALL_LETTERS, $small) === 1) {
            $names[] = $small;
        }
        if ($names === []) {
            return [];
        }

        try {
            $ids = self::validatorIds($text, $names);
            if ($ids === null) {
                return null;
            }

            return array_values(array_column(ValidatorPeerRepository::pagesForValidators($ids), 'page_id'));
        } catch (RepositoryReadFailure) {
            return null;
        }
    }

    /**
     * The column compares without case, so each row is compared again here.
     *
     * @param  list<string> $names the text as an address may be stored
     * @return list<int>|null null when the read failed
     */
    private static function validatorIds(string $text, array $names): ?array
    {
        global $wpdb;
        $table  = DB::table('onchain_validators');
        $chains = DB::table('chains');

        /** @var list<object{id: string, address: string}>|null $rows */
        $rows = QuietReads::rows(
            (string) $wpdb->prepare(
                "(SELECT v.id, v.operator_address AS address
                    FROM {$table} v
                   WHERE v.operator_address = %s
                   LIMIT %d)
                  UNION ALL
                 (SELECT v.id, v.vote_account AS address
                    FROM {$chains} c
                   INNER JOIN {$table} v ON v.chain_id = c.id
                   WHERE c.chain_type = 'solana'
                     AND v.vote_account = %s
                   LIMIT %d)",
                $text,
                self::MAX_ROWS,
                $text,
                self::MAX_ROWS
            )
        );
        if ($rows === null) {
            Logger::error('[ValidatorAddressRepository] the address lookup failed', ['db_error' => (string) $wpdb->last_error]);

            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (in_array($row->address, $names, true)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }
}
