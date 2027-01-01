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

    /** Addresses in one read, and far more validators than can have had one of them. */
    private const PER_READ = 200;
    private const HOLDERS  = 50;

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
        return array_keys(self::onceAt($chainId, [$address])[$address] ?? []);
    }

    /**
     * When this validator last gave up this address.
     *
     * @return string|null UTC; null when it never had it before
     * @throws RepositoryReadFailure
     */
    public static function lastLeft(int $validatorId, string $address): ?string
    {
        global $wpdb;

        return self::runReadVar((string) $wpdb->prepare(
            'SELECT changed_at FROM ' . self::table() . '
              WHERE validator_id = %d AND address = %s
              ORDER BY changed_at DESC
              LIMIT 1',
            $validatorId,
            $address
        ), __FUNCTION__, true);
    }

    /**
     * The validatorsOnceAt() question for many addresses, with the validators' names of today.
     *
     * @param list<string> $addresses
     * @return array<string, array<int, string>> address => validator id => name; an address nobody had is absent
     * @throws RepositoryReadFailure
     */
    public static function onceAt(int $chainId, array $addresses): array
    {
        global $wpdb;

        $once = [];
        foreach (array_chunk(array_values(array_unique($addresses)), self::PER_READ) as $chunk) {
            foreach (self::runRead((string) $wpdb->prepare(
                "SELECT f.address, f.validator_id, COALESCE(NULLIF(v.moniker, ''), v.operator_address, CONCAT('validator ', f.validator_id)) AS name
                   FROM " . self::table() . ' f
                   LEFT JOIN ' . ValidatorRepository::table() . ' v ON v.id = f.validator_id
                  WHERE f.chain_id = %d AND f.address IN (' . implode(',', array_fill(0, count($chunk), '%s')) . ')
                  ORDER BY f.validator_id
                  LIMIT ' . self::PER_READ * self::HOLDERS,
                $chainId,
                ...$chunk
            ), __FUNCTION__, true) as $row) {
                $once[(string) ($row->address ?? '')][(int) ($row->validator_id ?? 0)] = (string) ($row->name ?? '');
            }
        }

        return $once;
    }
}
