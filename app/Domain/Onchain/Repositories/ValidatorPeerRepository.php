<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The reads behind a validator page's chain facts: the other validators on
 * its chain (for the chain's figures and its neighbours), the same operator's
 * validators on other chains, and the published page each one resolves to.
 *
 * Every read is bounded, names its columns and FAILS CLOSED: a failed read
 * throws {@see RepositoryReadFailure} and is never answered as an empty list.
 *
 * This class holds NO visibility rule. Whether a validator row is SHOWN is
 * {@see \BCC\Trust\Onchain\Support\ValidatorStatusProjection::hidesStoredRow()},
 * asked by the caller, row by row, so there is one copy of that rule.
 *
 * @package BCC\Trust\Onchain\Repositories
 */
final class ValidatorPeerRepository
{
    use GuardsReadFailures;

    /** Active validators read for one chain. A chain over it is a failed read, never a cut-off one. */
    public const MAX_CHAIN_ROWS = 3000;

    /** Same-name validators read for one operator. */
    public const MAX_SAME_NAME = 50;

    /** Validators with a name and an identity code, read for the operators list. */
    public const MAX_IDENTITY_ROWS = 6000;

    /** Validator ids resolved to pages per statement. */
    public const MAX_PAGE_LOOKUP = 100;

    private const META_VALIDATOR = '_bcc_onchain_validator_id';

    /**
     * One validator, with its chain and whether its moniker is a placeholder.
     *
     * @return object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, voting_power_rank: string|null, last_indexed_at: string|null, chain_slug: string|null, chain_name: string|null, chain_type: string|null, unnamed: string}|null
     * @throws RepositoryReadFailure
     */
    public static function findOne(int $validatorId): ?object
    {
        if ($validatorId <= 0) {
            return null;
        }

        global $wpdb;
        $table  = DB::table('onchain_validators');
        $chains = DB::table('chains');
        $unnamed = PageDiscoveryRepository::unnamedMonikerSql('v');

        /** @var list<object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, voting_power_rank: string|null, last_indexed_at: string|null, chain_slug: string|null, chain_name: string|null, chain_type: string|null, unnamed: string}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT v.id, v.chain_id, v.moniker, v.identity, v.status,
                        v.voting_power_rank, v.last_indexed_at,
                        c.slug AS chain_slug, c.name AS chain_name, c.chain_type AS chain_type,
                        CASE WHEN {$unnamed} THEN 1 ELSE 0 END AS unnamed
                   FROM {$table} v
                   LEFT JOIN {$chains} c ON c.id = v.chain_id
                  WHERE v.id = %d
                  LIMIT 1",
                $validatorId
            ),
            __FUNCTION__,
            true
        );

        return $rows[0] ?? null;
    }

    /**
     * The active validators of one chain, with the columns the chain's
     * figures and neighbours need. The caller drops the rows the projection
     * hides.
     *
     * @return list<object{id: string, moniker: string|null, status: string, commission_rate: string|null, delegator_count: string|null, voting_power_rank: string|null, last_indexed_at: string|null}>
     * @throws RepositoryReadFailure
     */
    public static function activeOnChain(int $chainId): array
    {
        if ($chainId <= 0) {
            return [];
        }

        global $wpdb;
        $table = DB::table('onchain_validators');

        /** @var list<object{id: string, moniker: string|null, status: string, commission_rate: string|null, delegator_count: string|null, voting_power_rank: string|null, last_indexed_at: string|null}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT id, moniker, status, commission_rate, delegator_count,
                        voting_power_rank, last_indexed_at
                   FROM {$table}
                  WHERE chain_id = %d
                    AND status = 'active'
                  LIMIT %d",
                $chainId,
                self::MAX_CHAIN_ROWS + 1
            ),
            __FUNCTION__,
            true
        );

        if (count($rows) > self::MAX_CHAIN_ROWS) {
            // More rows than the bound: a cut-off list would give a wrong
            // middle value and wrong neighbours, so it is not an answer.
            throw new RepositoryReadFailure(static::class, __FUNCTION__, 'chain has more active validators than the read bound');
        }

        return $rows;
    }

    /**
     * Validators on OTHER chains with the same moniker and the same
     * non-empty identity code, real names only. The caller checks the name
     * again in PHP (the database compares names loosely) and drops the rows
     * the projection hides.
     *
     * Matches on the identity index.
     *
     * @return list<object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, voting_power_rank: string|null, last_indexed_at: string|null, chain_slug: string, chain_name: string}>
     * @throws RepositoryReadFailure
     */
    public static function sameOperator(string $moniker, string $identity, int $exceptChainId): array
    {
        if ($moniker === '' || $identity === '') {
            return [];
        }

        global $wpdb;
        $table   = DB::table('onchain_validators');
        $chains  = DB::table('chains');
        $unnamed = PageDiscoveryRepository::unnamedMonikerSql('v');

        /** @var list<object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, voting_power_rank: string|null, last_indexed_at: string|null, chain_slug: string, chain_name: string}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT v.id, v.chain_id, v.moniker, v.identity, v.status,
                        v.voting_power_rank, v.last_indexed_at,
                        c.slug AS chain_slug, c.name AS chain_name
                   FROM {$table} v
                  INNER JOIN {$chains} c ON c.id = v.chain_id
                  WHERE v.identity = %s
                    AND v.moniker  = %s
                    AND v.chain_id <> %d
                    AND NOT ({$unnamed})
                  ORDER BY c.name ASC, v.id ASC
                  LIMIT %d",
                $identity,
                $moniker,
                $exceptChainId,
                self::MAX_SAME_NAME
            ),
            __FUNCTION__,
            true
        );

        return $rows;
    }

    /**
     * Every active validator with a real name and a non-empty identity code,
     * with its chain: the input to "on several chains". The caller drops the
     * rows the projection hides and groups the rest.
     *
     * @return list<object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, last_indexed_at: string|null, chain_slug: string, chain_name: string}>
     * @throws RepositoryReadFailure
     */
    public static function namedWithIdentity(): array
    {
        global $wpdb;
        $table   = DB::table('onchain_validators');
        $chains  = DB::table('chains');
        $unnamed = PageDiscoveryRepository::unnamedMonikerSql('v');

        /** @var list<object{id: string, chain_id: string, moniker: string|null, identity: string|null, status: string, last_indexed_at: string|null, chain_slug: string, chain_name: string}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT v.id, v.chain_id, v.moniker, v.identity, v.status,
                        v.last_indexed_at, c.slug AS chain_slug, c.name AS chain_name
                   FROM {$table} v
                  INNER JOIN {$chains} c ON c.id = v.chain_id
                  WHERE v.identity IS NOT NULL
                    AND v.identity <> ''
                    AND v.status = 'active'
                    AND NOT ({$unnamed})
                  LIMIT %d",
                self::MAX_IDENTITY_ROWS + 1
            ),
            __FUNCTION__,
            true
        );

        if (count($rows) > self::MAX_IDENTITY_ROWS) {
            throw new RepositoryReadFailure(static::class, __FUNCTION__, 'more named validators than the read bound');
        }

        return $rows;
    }

    /**
     * The published page a signed-out visitor can open, for each validator.
     * A validator with no such page is absent from the map. "Listable" is
     * bcc-core's rule, the one the sitemap and every page count use.
     *
     * @param list<int> $validatorIds at most MAX_PAGE_LOOKUP
     * @return array<int, array{page_id: int, slug: string}> validator id => page
     * @throws RepositoryReadFailure
     */
    public static function pagesForValidators(array $validatorIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $validatorIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        $ids = array_slice($ids, 0, self::MAX_PAGE_LOOKUP);

        global $wpdb;
        $listable = PeepSoPageRepository::listablePageSql('p.ID');
        $ph       = implode(',', array_fill(0, count($ids), '%s'));
        $params   = array_merge([self::META_VALIDATOR], array_map('strval', $ids), [self::MAX_PAGE_LOOKUP * 2]);

        /** @var list<object{validator_id: string, page_id: string, slug: string}> $rows */
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT CAST(pm.meta_value AS UNSIGNED) AS validator_id,
                        p.ID AS page_id,
                        p.post_name AS slug
                   FROM {$wpdb->postmeta} pm
                  INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE pm.meta_key = %s
                    AND pm.meta_value IN ({$ph})
                    AND p.post_type   = 'peepso-page'
                    AND p.post_status = 'publish'
                    AND p.post_name  <> ''
                    AND {$listable}
                  ORDER BY p.ID ASC
                  LIMIT %d",
                ...$params
            ),
            __FUNCTION__,
            true
        );

        $out = [];
        foreach ($rows as $row) {
            $validatorId = (int) $row->validator_id;
            if ($validatorId > 0 && !isset($out[$validatorId])) {
                $out[$validatorId] = ['page_id' => (int) $row->page_id, 'slug' => (string) $row->slug];
            }
        }

        return $out;
    }
}
