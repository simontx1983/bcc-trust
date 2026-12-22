<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Networks that have stopped for good, kept BY HAND.
 *
 * ⚠⚠ NEVER DERIVE AN ENTRY FROM A FAILED READ. A chain that stops answering
 * may answer again; that is {@see ValidatorStatusProjection}'s job. A network
 * goes on this list only with a public source saying it has stopped:
 *
 *   - Stargaze: the Cosmos chain registry gives it status "killed".
 *   - Kujira: THORChain's blog of 6 August 2026 reports that Kujira's team
 *     stopped the chain. (The chain registry still said "live" on
 *     2026-12-16.)
 *
 * A validator is matched by its operator address prefix, which holds even
 * where the chain's own row is missing; a chain-level read is matched by the
 * chain's slug.
 *
 * What a stopped network means for a page: its stored figures are not current
 * and are not sent, and search does not index the page. The page itself stays.
 *
 * @phpstan-type Network array{slug: string, name: string, reason: string, year: int|null}
 *
 * @package BCC\Trust\Onchain\Support
 */
final class StoppedNetworks
{
    public const LISTED_AS_SHUT_DOWN = 'listed_as_shut_down';
    public const STOPPED_BY_TEAM     = 'stopped_by_team';

    /**
     * Slug => facts. Prefixes are [a-z0-9] constants: {@see self::stoppedSql()}
     * quotes them into SQL.
     *
     * @var array<string, array{name: string, reason: string, year: int|null, prefix: string}>
     */
    private const NETWORKS = [
        'stargaze' => ['name' => 'Stargaze', 'reason' => self::LISTED_AS_SHUT_DOWN, 'year' => null, 'prefix' => 'starsvaloper1'],
        'kujira'   => ['name' => 'Kujira', 'reason' => self::STOPPED_BY_TEAM, 'year' => 2026, 'prefix' => 'kujiravaloper1'],
    ];

    public static function isStoppedSlug(?string $slug): bool
    {
        return $slug !== null && isset(self::NETWORKS[$slug]);
    }

    /**
     * The stopped network an operator address belongs to, or null.
     *
     * @return Network|null
     */
    public static function forOperator(?string $operatorAddress): ?array
    {
        if ($operatorAddress === null || $operatorAddress === '') {
            return null;
        }
        $address = strtolower($operatorAddress);
        foreach (self::NETWORKS as $slug => $network) {
            if (str_starts_with($address, $network['prefix'])) {
                return ['slug' => $slug, 'name' => $network['name'], 'reason' => $network['reason'], 'year' => $network['year']];
            }
        }

        return null;
    }

    /**
     * Is this validator row on a stopped network? By whichever of
     * `chain_slug` and `operator_address` the row carries.
     */
    public static function isStoppedRow(object $row): bool
    {
        $slug     = isset($row->chain_slug) ? (string) $row->chain_slug : null;
        $operator = isset($row->operator_address) ? (string) $row->operator_address : null;

        return self::isStoppedSlug($slug) || self::forOperator($operator) !== null;
    }

    /**
     * The same rule as SQL over an operator-address column: true (1) for a
     * validator on a stopped network. No placeholders and no `%`, so it can
     * sit inside a prepared statement.
     */
    public static function stoppedSql(string $column): string
    {
        $tests = [];
        foreach (self::NETWORKS as $network) {
            $tests[] = 'LEFT(' . $column . ', ' . strlen($network['prefix']) . ") = '" . $network['prefix'] . "'";
        }

        return '(' . implode(' OR ', $tests) . ')';
    }
}
