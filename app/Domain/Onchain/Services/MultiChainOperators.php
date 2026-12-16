<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorPeerRepository;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The homepage's "On several chains" list: operators whose validators are
 * listed on more than one chain, each with a link to its page on every chain.
 *
 * An operator is the same NAME with the same non-empty IDENTITY CODE (never
 * the name alone, since anyone can copy a name), the rule of
 * {@see ValidatorPageFacts::alsoListed()}. Only active, named validators that
 * the card shows ({@see ValidatorStatusProjection::hidesStoredRow()}) and that
 * have a page a signed-out visitor can open are counted. The most chains
 * first, ties in alphabetical order.
 *
 * It is a FACT, not a ranking: no score, no "best", and no figure is sent.
 *
 * Cached for an hour as a transient (so it holds without a persistent object
 * cache), cleared by {@see ValidatorPageFacts::bumpGeneration()} after each
 * clean index run. A failed read is `null` and is never cached: the caller
 * answers an error, not an empty list.
 *
 * @phpstan-type Operator array{name: string, pages: list<array{chain: array{slug: string, name: string}, url: string}>}
 *
 * @package BCC\Trust\Onchain\Services
 */
final class MultiChainOperators
{
    /** Operators sent. */
    public const LIMIT = 6;

    /** An operator needs pages on at least this many chains to be listed. */
    public const MIN_CHAINS = 2;

    private const TRANSIENT = 'bcc_multi_chain_operators_v1';
    private const TTL       = HOUR_IN_SECONDS;

    /**
     * @return list<Operator>|null null = the read failed
     */
    public static function list(): ?array
    {
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached)) {
            /** @var list<Operator> $cached */
            return $cached;
        }

        $operators = self::compute();
        if ($operators === null) {
            return null;
        }

        set_transient(self::TRANSIENT, $operators, self::TTL);

        return $operators;
    }

    public static function forget(): void
    {
        delete_transient(self::TRANSIENT);
    }

    /**
     * @return list<Operator>|null
     */
    private static function compute(): ?array
    {
        try {
            $rows = ValidatorPeerRepository::namedWithIdentity();
        } catch (RepositoryReadFailure) {
            return null;
        }

        // Group by lower-cased name and the identical code. Rows the card
        // hides never join a group.
        $groups = [];
        foreach ($rows as $row) {
            if (ValidatorStatusProjection::hidesStoredRow((string) $row->status, (int) $row->chain_id, $row->last_indexed_at)) {
                continue;
            }
            $name     = trim((string) $row->moniker);
            $identity = (string) $row->identity;
            if ($name === '' || $identity === '') {
                continue;
            }
            $key = mb_strtolower($name) . "\0" . $identity;
            $groups[$key][] = $row;
        }

        // At least two chains before any page is looked up.
        $groups = array_filter($groups, static function (array $members): bool {
            $chains = [];
            foreach ($members as $m) {
                $chains[(int) $m->chain_id] = true;
            }
            return count($chains) >= self::MIN_CHAINS;
        });
        if ($groups === []) {
            return [];
        }

        $ids = [];
        foreach ($groups as $members) {
            foreach ($members as $m) {
                $ids[] = (int) $m->id;
            }
        }
        sort($ids);

        $pages = [];
        try {
            foreach (array_chunk($ids, ValidatorPeerRepository::MAX_PAGE_LOOKUP) as $chunk) {
                $pages += ValidatorPeerRepository::pagesForValidators($chunk);
            }
        } catch (RepositoryReadFailure) {
            return null;
        }

        $operators = [];
        foreach ($groups as $members) {
            usort($members, static fn (object $a, object $b): int => (int) $a->id <=> (int) $b->id);

            // One page per chain: the lowest validator id on it that has a page.
            $byChain = [];
            foreach ($members as $m) {
                $chainId = (int) $m->chain_id;
                if (isset($byChain[$chainId]) || !isset($pages[(int) $m->id])) {
                    continue;
                }
                $byChain[$chainId] = [
                    'chain' => ['slug' => (string) $m->chain_slug, 'name' => (string) $m->chain_name],
                    'url'   => CardUrlMap::frontendUrl('validator', $pages[(int) $m->id]['slug']),
                ];
            }
            if (count($byChain) < self::MIN_CHAINS) {
                continue;
            }

            $list = array_values($byChain);
            usort($list, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['chain']['name']), mb_strtolower($b['chain']['name'])));

            $operators[] = ['name' => trim((string) $members[0]->moniker), 'pages' => $list];
        }

        usort($operators, static function (array $a, array $b): int {
            return [count($b['pages']), mb_strtolower($a['name'])] <=> [count($a['pages']), mb_strtolower($b['name'])];
        });

        return array_slice($operators, 0, self::LIMIT);
    }
}
