<?php
/**
 * MemberDirectoryTypeCounts — the /members filter-chip counts
 * (`type_counts`, `VALIDATORS · 5`), counted for one viewer.
 *
 * Each chip is the number of members THIS viewer could page through under
 * that type: the owners of a published, non-secret page of the type who
 * show the pages they run ({@see self::ownersOrUnknown()}, the same set the
 * list starts from), put through the same `PeepSoUserSearch` privacy filter
 * the directory list itself uses (`UsersEndpoint::members()`). So a chip
 * always equals the list's `pagination.total` for `?type=<that type>` with no
 * other filter.
 * The chips stay independent of `q` and of the active `type` filter, so
 * they don't move while a viewer types.
 * Rationale: F-428 (private tracker).
 *
 * ⚠ An empty owner set is 0 WITHOUT a search: `include => []` is no
 * constraint to WP_User_Query, so it would count every listable member.
 *
 * ⚠ No PeepSo, no counts (all four 0): fail closed, as the list does. The
 * same for a type whose owners' switches can't be read: its chip is 0, and
 * those counts are not kept.
 *
 * Kept in the object cache for CACHE_TTL seconds, one entry per signed-in
 * viewer and ONE shared entry for every signed-out visitor (the signed-out
 * filter is the same for all of them). The key is built from the same
 * viewer value the search is run for, so a signed-in viewer's counts can
 * never land in the shared entry. Entries hold four numbers and no ids.
 * There is no invalidation: the events that move a count (a page published
 * or hidden, an owner change, a profile switch or privacy setting, a block,
 * a suspension) reach the chips within CACHE_TTL. The chip of the type a
 * viewer is listing is kept exact by {@see self::withListedTotal()}. Object cache
 * only, never a transient: without a persistent object cache the entry
 * lives for one request and nothing is written to the database.
 *
 * Collaborators are injected so a unit test can model them; production
 * uses {@see self::live()}.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberDirectoryTypeCounts
{
    /** The chip types, in wire order (the contract's `type_counts` keys). */
    public const TYPES = ['validator', 'project', 'nft', 'dao'];

    /** Seconds a viewer's counts are kept (the contract's chip lag). */
    public const CACHE_TTL = 60;

    /** Object-cache group of the counts. */
    public const CACHE_GROUP = 'bcc_trust:member_type_counts';

    /** Key prefix; the viewer id (0 = every signed-out visitor) follows. */
    private const CACHE_KEY_PREFIX = 'counts:v1:';

    /**
     * @param \Closure(string): (list<int>|null) $ownersOf the members a type
     *        may list; null when that can't be read
     * @param (\Closure(array<string, mixed>, int|null, string): object)|null $newSearch
     *        builds a `PeepSoUserSearch` (args, viewer or null, search term)
     *        and returns it; null when PeepSo is not loaded
     * @param (\Closure(string): mixed)|null $cacheGet reads a cache key
     *        (anything but four counts is a miss); null = no cache
     * @param (\Closure(string, array{validator: int, project: int, nft: int, dao: int}, int): void)|null $cacheSet
     *        writes a cache key for the given seconds; null = no cache
     */
    public function __construct(
        private readonly \Closure $ownersOf,
        private readonly ?\Closure $newSearch,
        private readonly ?\Closure $cacheGet = null,
        private readonly ?\Closure $cacheSet = null,
    ) {
    }

    /**
     * The members `?type=<$type>` may list: the owners of a published,
     * non-secret page of the type who show the pages they run. The answer is
     * the same for every viewer, the member and administrators included, and
     * it is applied before the search, so rows, totals and chips agree. The
     * switch is on unless the member turned it off.
     *
     * NULL = the switches can't be read. List nobody then.
     *
     * One owner read, then the switches in batches (never one by one).
     *
     * @return list<int>|null
     */
    public static function ownersOrUnknown(string $type): ?array
    {
        $owners = \BCC\Core\Repositories\PeepSoPageRepository::getUserIdsOwningPagesOfType($type);
        $hidden = ProfileSectionVisibility::switchedOffAmongOrUnknown(
            ProfileSectionVisibility::SECTION_OPERATOR,
            $owners
        );

        return $hidden === null ? null : array_values(array_diff($owners, $hidden));
    }

    /** The production wiring: the list's own owner set, PeepSo's search, the object cache. */
    public static function live(): self
    {
        return new self(
            self::ownersOrUnknown(...),
            class_exists('\\PeepSoUserSearch')
                ? static fn (array $args, ?int $viewer, string $term): object =>
                    new \PeepSoUserSearch($args, $viewer, $term)
                : null,
            static fn (string $key): mixed => wp_cache_get($key, self::CACHE_GROUP),
            static function (string $key, array $counts, int $ttl): void {
                wp_cache_set($key, $counts, self::CACHE_GROUP, $ttl);
            }
        );
    }

    /**
     * The counts as sent on one /members response: the chip of the listed
     * type is set to that type's live total when the caller knows it, so
     * that chip never disagrees with the list beside it, whatever the age
     * of the cached counts.
     *
     * The caller passes the total of `?type=<$type>` with NO other filter
     * (no `q`, `verified` or `mentors`), or null when it does not know it
     * (no type, or other filters narrowed the list). An unknown type, or a
     * null total, changes nothing.
     *
     * @param array{validator: int, project: int, nft: int, dao: int} $counts
     * @return array{validator: int, project: int, nft: int, dao: int}
     */
    public static function withListedTotal(array $counts, string $type, ?int $unfilteredTotal): array
    {
        if ($unfilteredTotal === null || !in_array($type, self::TYPES, true)) {
            return $counts;
        }
        $counts[$type] = max(0, $unfilteredTotal);
        return $counts;
    }

    /**
     * @return array{validator: int, project: int, nft: int, dao: int}
     */
    public function forViewer(int $viewerId): array
    {
        $counts = ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0];
        if ($this->newSearch === null) {
            return $counts; // fail closed, and never cached
        }

        // ONE value decides both the cache key and the filter the search
        // runs: 0 is the signed-out filter, shared by every signed-out
        // visitor, and no signed-in viewer ever maps to it.
        $viewer = $viewerId > 0 ? $viewerId : 0;
        $key    = self::CACHE_KEY_PREFIX . $viewer;
        if ($this->cacheGet !== null) {
            $cached = self::countsFrom(($this->cacheGet)($key));
            if ($cached !== null) {
                return $cached;
            }
        }

        $readable = true;
        foreach (self::TYPES as $type) {
            $owners = ($this->ownersOf)($type);
            if ($owners === null) {
                $readable = false;
                continue;
            }
            if ($owners === []) {
                continue;
            }

            // The list's own args, minus paging: one id row, and the exact
            // privacy-filtered total WP reads back through FOUND_ROWS(). The
            // search term stays EMPTY, exactly as in members(). WordPress
            // keeps no result of its own, so CACHE_TTL is the whole delay.
            // Ordered by username for speed (see ProfileAccess::filterVisible()).
            $search = ($this->newSearch)(
                [
                    'number'        => 1,
                    'offset'        => 0,
                    'fields'        => 'ID',
                    'count_total'   => true,
                    'cache_results' => false,
                    'orderby'       => 'username',
                    'order'         => 'ASC',
                    'include'       => $owners,
                ],
                $viewer > 0 ? $viewer : null,
                ''
            );

            $total         = property_exists($search, 'total') ? $search->total : 0;
            $counts[$type] = is_numeric($total) ? max(0, (int) $total) : 0;
        }

        if ($readable && $this->cacheSet !== null) {
            ($this->cacheSet)($key, $counts, self::CACHE_TTL);
        }
        return $counts;
    }

    /**
     * A cached entry, if it is four non-negative counts under the wire keys.
     *
     * @return array{validator: int, project: int, nft: int, dao: int}|null
     */
    private static function countsFrom(mixed $cached): ?array
    {
        if (!is_array($cached) || array_keys($cached) !== self::TYPES) {
            return null;
        }
        foreach ($cached as $count) {
            if (!is_int($count) || $count < 0) {
                return null;
            }
        }
        /** @var array{validator: int, project: int, nft: int, dao: int} $cached */
        return $cached;
    }
}
