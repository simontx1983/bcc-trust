<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The addresses stored validators had before (see schema-former-addresses.php).
 */
final class FormerAddressRepository
{
    use GuardsReadFailures;

    /** One address belongs to one validator at a time; far more than can have had it. */
    private const LIMIT = 50;

    public static function table(): string
    {
        return DB::table('onchain_former_addresses');
    }

    /**
     * Write down the address a validator had until now. Belongs into the
     * transaction that gives it the new one.
     *
     * @param 'staff'|'run' $by
     * @throws \RuntimeException when it was not written; the change must not stand then
     */
    public static function add(int $validatorId, int $chainId, string $address, string $by): void
    {
        global $wpdb;

        $written = $wpdb->insert(self::table(), [
            'validator_id' => $validatorId,
            'address'      => $address,
            'changed_at'   => gmdate('Y-m-d H:i:s'),
            'chain_id'     => $chainId,
            'changed_by'   => $by,
        ], ['%d', '%s', '%s', '%d', '%s']);
        if ($written !== 1) {
            throw new \RuntimeException('The former address could not be written down.');
        }
    }

    /**
     * The validators that had this address before.
     *
     * @return list<int>
     * @throws RepositoryReadFailure "nobody had it" decides who may take it
     */
    public static function validatorsOnceAt(int $chainId, string $address): array
    {
        global $wpdb;

        return array_map(static fn (object $row): int => (int) ($row->validator_id ?? 0), self::runRead((string) $wpdb->prepare(
            'SELECT DISTINCT validator_id FROM ' . self::table() . ' WHERE chain_id = %d AND address = %s ORDER BY validator_id LIMIT ' . self::LIMIT,
            $chainId,
            $address
        ), __FUNCTION__, true));
    }
}
