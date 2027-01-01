<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stored names of one chain's validators, for
 * {@see \BCC\Trust\Onchain\Services\LeftValidatorNames}.
 *
 * @phpstan-type NameRow array{id: int, operator_address: string, moniker: string|null, listed: bool}
 */
final class ValidatorNameRepository
{
    use GuardsReadFailures;

    /** Rows read for one chain. A chain over it is a failed read, never a cut-off one. */
    public const MAX_CHAIN_ROWS = 5000;

    /**
     * Every validator stored for a chain. `listed`: a run at or after
     * $listedSince (UTC) found it on the chain's list.
     *
     * @return list<NameRow>
     * @throws RepositoryReadFailure
     */
    public static function forChain(int $chainId, string $listedSince): array
    {
        global $wpdb;
        $table = ValidatorRepository::table();

        /** @var list<object{id: string, operator_address: string, moniker: string|null, listed: string}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT id, operator_address, moniker,
                        CASE WHEN last_indexed_at >= %s THEN 1 ELSE 0 END AS listed
                   FROM {$table}
                  WHERE chain_id = %d
                  ORDER BY id ASC
                  LIMIT %d",
                $listedSince,
                $chainId,
                self::MAX_CHAIN_ROWS + 1
            ),
            __FUNCTION__,
            true
        );
        if (count($rows) > self::MAX_CHAIN_ROWS) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'more validators than one read holds');
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'               => (int) $row->id,
                'operator_address' => (string) $row->operator_address,
                'moniker'          => $row->moniker,
                'listed'           => (int) $row->listed === 1,
            ];
        }

        return $out;
    }

    /**
     * Set a validator's name ONLY while it is still exactly $from.
     *
     * @return bool|null true = written; false = it changed meanwhile; null = the write failed
     */
    public static function compareAndSet(int $id, ?string $from, string $to): ?bool
    {
        global $wpdb;
        $table = ValidatorRepository::table();
        $still = $from === null ? 'moniker IS NULL' : (string) $wpdb->prepare('BINARY moniker = BINARY %s', $from);

        $changed = $wpdb->query(
            $wpdb->prepare("UPDATE {$table} SET moniker = %s WHERE id = %d", $to, $id) . " AND {$still}"
        );

        return $changed === false ? null : (int) $changed === 1;
    }
}
