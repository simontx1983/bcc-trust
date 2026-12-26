<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Support\CacheGeneration;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorPeerRepository;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The facts a single validator page links out to: its chain, the chain's
 * figures, the validators just above and below it by stake, and the same
 * operator's pages on other chains.
 *
 * Every fact is a PUBLIC chain figure or a link to a page a signed-out
 * visitor can open. Nothing here reads the viewer.
 *
 * ── What counts as SHOWN ─────────────────────────────────────────────────
 * A validator row the card hides ({@see ValidatorStatusProjection::hidesStoredRow()},
 * asked row by row; there is no second copy of that rule) is not counted
 * towards a middle value, is not a neighbour and is not listed. Never the
 * status on its own: a chain that stops answering makes every one of its
 * validators read `unknown`, and that is the chain's state, not a verdict
 * on them.
 *
 * ── Stopped networks ─────────────────────────────────────────────────────
 * A validator on a network in {@see StoppedNetworks} names that network
 * (from the list, even where its chain row is missing), says why it stopped,
 * and carries no chain figures and no neighbours. A stopped row is never
 * listed on another page.
 *
 * ── Failed reads ─────────────────────────────────────────────────────────
 * A failed read leaves its fact out: `chain_context` null, `neighbours` and
 * `also_listed` empty. Nothing is guessed, and nothing is cached.
 *
 * ── Cost ─────────────────────────────────────────────────────────────────
 * The chain's rows are the same for every page on the chain, so they are read
 * once per chain and cached for an hour, keyed on a generation the validator
 * index bumps after each clean run ({@see self::bumpGeneration()}). The
 * neighbours and the same-name pages are one bounded query each. This class
 * is called for a SINGLE card only, never from a list.
 *
 * @phpstan-type ChainRef array{slug: string, name: string}
 * @phpstan-type ChainContext array{active_count: int, median_commission: float|null, median_delegators: int|null}
 * @phpstan-type Neighbour array{name: string, rank: int, url: string}
 * @phpstan-type Listed array{chain: ChainRef, name: string, rank: int|null, url: string}
 * @phpstan-type Stopped array{reason: string, year: int|null}
 * @phpstan-type Facts array{chain: ChainRef|null, chain_stopped: Stopped|null, chain_context: ChainContext|null, neighbours: list<Neighbour>, also_listed: list<Listed>}
 * @phpstan-type ShownRow array{id: int, name: string, rank: int|null, commission: float|null}
 *
 * @package BCC\Trust\Onchain\Services
 */
final class ValidatorPageFacts
{
    /** Neighbours kept on each side of the page's own rank. */
    public const NEIGHBOURS_PER_SIDE = 2;

    /** Candidates read on each side, so a neighbour with no public page can be skipped. */
    private const CANDIDATES_PER_SIDE = 6;

    /** Pages of the same name listed at most. */
    public const ALSO_LISTED_MAX = 12;

    /** Chains where a stake rank means little: no neighbours there. */
    private const NO_NEIGHBOUR_CHAIN_TYPES = ['polkadot'];

    private const CACHE_GROUP = 'bcc_validator_peers';
    private const GEN_KEY     = 'validator_peers_gen';
    private const CACHE_TTL   = HOUR_IN_SECONDS;

    /**
     * @return Facts
     */
    public static function forValidator(int $validatorId): array
    {
        $empty = ['chain' => null, 'chain_stopped' => null, 'chain_context' => null, 'neighbours' => [], 'also_listed' => []];

        try {
            $self = ValidatorPeerRepository::findOne($validatorId);
        } catch (RepositoryReadFailure) {
            return $empty;
        }
        if ($self === null) {
            return $empty;
        }

        $chainId = (int) $self->chain_id;
        $chain   = $self->chain_slug !== null && $self->chain_slug !== ''
            ? ['slug' => (string) $self->chain_slug, 'name' => (string) ($self->chain_name ?? '')]
            : null;

        $out = $empty;
        $out['chain'] = $chain;

        $stopped = StoppedNetworks::forOperator((string) ($self->operator_address ?? ''));
        if ($stopped !== null) {
            $out['chain']         = ['slug' => $stopped['slug'], 'name' => $stopped['name']];
            $out['chain_stopped'] = ['reason' => $stopped['reason'], 'year' => $stopped['year']];
        } elseif ($chain !== null) {
            $rows = self::shownRowsOnChain($chainId);
            if ($rows !== null) {
                $out['chain_context'] = self::chainContext($rows);
                if (!in_array((string) ($self->chain_type ?? ''), self::NO_NEIGHBOUR_CHAIN_TYPES, true)) {
                    $out['neighbours'] = self::neighbours($rows, $validatorId);
                }
            }
        }

        $moniker  = trim((string) ($self->moniker ?? ''));
        $identity = trim((string) ($self->identity ?? ''));
        if ((string) $self->unnamed === '0' && $moniker !== '' && $identity !== '') {
            $out['also_listed'] = self::alsoListed($moniker, $identity, $chainId);
        }

        return $out;
    }

    /**
     * The chain's shown active validators, as compact rows. Null when the
     * read failed (never cached).
     *
     * @return list<ShownRow>|null
     */
    public static function shownRowsOnChain(int $chainId): ?array
    {
        $key    = 'chain:' . $chainId . ':g' . CacheGeneration::get(self::GEN_KEY, self::CACHE_GROUP);
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached)) {
            /** @var list<ShownRow> $cached */
            return $cached;
        }

        try {
            $raw = ValidatorPeerRepository::activeOnChain($chainId);
        } catch (RepositoryReadFailure) {
            return null;
        }

        $rows = [];
        foreach ($raw as $row) {
            if (ValidatorStatusProjection::hidesStoredRow((string) $row->status, $chainId, $row->last_indexed_at)) {
                continue;
            }
            $rows[] = [
                'id'         => (int) $row->id,
                'name'       => ValidatorDisplayName::shown($row->moniker, $row->operator_address),
                'rank'       => $row->voting_power_rank !== null && (int) $row->voting_power_rank > 0 ? (int) $row->voting_power_rank : null,
                // DECIMAL(5,2) percent as stored; the same 0..1 scale as onchain_signals.commission_rate.
                'commission' => $row->commission_rate !== null ? (float) $row->commission_rate / 100.0 : null,
            ];
        }

        wp_cache_set($key, $rows, self::CACHE_GROUP, self::CACHE_TTL);

        return $rows;
    }

    /**
     * The chain's figures over its shown active validators. Null when there
     * are none: a figure over nothing is not 0.
     *
     * `median_delegators` is always null for now: the stored delegator counts
     * are stale on some chains until the delegator-count fix is released and
     * the counts have been refreshed. The key is in the shape so it can be
     * filled in without a contract change.
     *
     * @param list<ShownRow> $rows
     * @return ChainContext|null
     */
    public static function chainContext(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }

        $commissions = [];
        foreach ($rows as $row) {
            if ($row['commission'] !== null) {
                $commissions[] = $row['commission'];
            }
        }

        $medianCommission = self::median($commissions);

        return [
            'active_count'      => count($rows),
            'median_commission' => $medianCommission !== null ? round($medianCommission, 4) : null,
            'median_delegators' => null,
        ];
    }

    /**
     * The middle value: the middle one of an odd count, the mean of the two
     * middle ones of an even count, null for none.
     *
     * @param list<float> $values
     */
    public static function median(array $values): ?float
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }

    /**
     * Up to NEIGHBOURS_PER_SIDE shown validators just above and just below the
     * page's own stake rank on its chain, each with a page a signed-out
     * visitor can open. Above first, nearest to the page's own rank last on
     * that side, then below nearest first (ascending rank overall).
     *
     * Empty when the page has no rank, or is not itself among the chain's
     * shown rows (its rank is then as old as a status the projection hides).
     *
     * @param list<ShownRow> $rows
     * @return list<Neighbour>
     */
    public static function neighbours(array $rows, int $validatorId): array
    {
        $ranked = [];
        $self   = null;
        foreach ($rows as $row) {
            if ($row['rank'] === null) {
                continue;
            }
            if ($row['id'] === $validatorId) {
                $self = $row;
            }
            $ranked[] = $row;
        }
        if ($self === null) {
            return [];
        }

        usort($ranked, static fn (array $a, array $b): int => [$a['rank'], $a['id']] <=> [$b['rank'], $b['id']]);

        $at = null;
        foreach ($ranked as $i => $row) {
            if ($row['id'] === $validatorId) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            return [];
        }

        $above = array_slice($ranked, max(0, $at - self::CANDIDATES_PER_SIDE), min($at, self::CANDIDATES_PER_SIDE));
        $below = array_slice($ranked, $at + 1, self::CANDIDATES_PER_SIDE);
        $above = array_reverse($above);

        $candidates = array_values(array_filter(
            array_merge($above, $below),
            static fn (array $row): bool => $row['name'] !== ''
        ));
        try {
            $pages = ValidatorPeerRepository::pagesForValidators(array_map(static fn (array $r): int => $r['id'], $candidates));
        } catch (RepositoryReadFailure) {
            return [];
        }

        $pick = static function (array $side) use ($pages): array {
            $kept = [];
            foreach ($side as $row) {
                if (!isset($pages[$row['id']])) {
                    continue;
                }
                $kept[] = $row;
                if (count($kept) === self::NEIGHBOURS_PER_SIDE) {
                    break;
                }
            }
            return $kept;
        };

        $out = [];
        foreach (array_merge(array_reverse($pick($above)), $pick($below)) as $row) {
            $out[] = [
                'name' => $row['name'],
                'rank' => (int) $row['rank'],
                'url'  => CardUrlMap::frontendUrl('validator', $pages[$row['id']]['slug']),
            ];
        }

        return $out;
    }

    /**
     * Pages of the SAME operator on other chains: the same name AND the same
     * non-empty identity code. Never the name alone, since anyone can copy a
     * name. The code itself is never returned.
     *
     * @return list<Listed>
     */
    public static function alsoListed(string $moniker, string $identity, int $exceptChainId): array
    {
        try {
            $raw = ValidatorPeerRepository::sameOperator($moniker, $identity, $exceptChainId);
        } catch (RepositoryReadFailure) {
            return [];
        }

        $same = [];
        foreach ($raw as $row) {
            // A stopped network is not somewhere the operator is now.
            if (StoppedNetworks::isStoppedSlug((string) $row->chain_slug)) {
                continue;
            }
            // The database compares names loosely (case, accents). A match
            // here is the same name, case aside, and the identical code.
            if (mb_strtolower(trim((string) $row->moniker)) !== mb_strtolower($moniker)
                || (string) $row->identity !== $identity
            ) {
                continue;
            }
            if (ValidatorStatusProjection::hidesStoredRow((string) $row->status, (int) $row->chain_id, $row->last_indexed_at)) {
                continue;
            }
            $same[] = $row;
        }
        if ($same === []) {
            return [];
        }

        try {
            $pages = ValidatorPeerRepository::pagesForValidators(array_map(static fn (object $r): int => (int) $r->id, $same));
        } catch (RepositoryReadFailure) {
            return [];
        }

        $out = [];
        foreach ($same as $row) {
            $page = $pages[(int) $row->id] ?? null;
            if ($page === null) {
                continue;
            }
            // Only an active validator has a stake rank: a stored one on any
            // other status is left over from when it was active.
            $ranked = (string) $row->status === 'active' && $row->voting_power_rank !== null && (int) $row->voting_power_rank > 0;
            $out[] = [
                'chain' => ['slug' => (string) $row->chain_slug, 'name' => (string) $row->chain_name],
                'name'  => trim((string) $row->moniker),
                'rank'  => $ranked ? (int) $row->voting_power_rank : null,
                'url'   => CardUrlMap::frontendUrl('validator', $page['slug']),
            ];
            if (count($out) === self::ALSO_LISTED_MAX) {
                break;
            }
        }

        return $out;
    }

    /** The validator index calls this after a clean run, so the chain's cached rows are read again. */
    public static function bumpGeneration(): void
    {
        CacheGeneration::bump(self::GEN_KEY, self::CACHE_GROUP);
    }
}
