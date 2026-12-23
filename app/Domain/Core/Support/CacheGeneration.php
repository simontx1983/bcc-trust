<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Generation counter in the object cache that a lost key can NOT rewind
 * (F-87 L2).
 *
 * The §5 pattern keys cached reads on a generation number and bumps it on
 * write, so stale entries become unreachable instead of being deleted. That
 * only holds while the number never repeats. A counter that restarts from a
 * fixed value (0 on a missing read, 1 on a failed incr) after its key is
 * evicted, expires or the cache restarts points readers back at whatever is
 * still cached under that old generation, and serves it as current.
 *
 * Here every number is SEEDED from the clock in microseconds, with no
 * expiry: a missing key on read, and any key on bump. A seed T' can only equal
 * an earlier number if that one was taken in the same microsecond.
 *
 * ⚠ No wp_cache_incr: not every drop-in adds to the STORED number (LiteSpeed's
 * adds to the copy the request already holds, Redis Object Cache's creates a
 * missing key at 1). bump() stores a new number instead.
 *
 * Any value below SEED_FLOOR is a pre-F-87 counter: get() never keys a read
 * on it, and the next bump() moves past it.
 *
 * Use it for the external-object-cache branch. Without a persistent cache the
 * built-in cache is per-request, so the key cannot outlive the entries it
 * guards (and a DB-backed counter in wp_options does not evict).
 */
final class CacheGeneration
{
    /**
     * 1e15 µs ≈ 2001-09-09. Every seed is above it (the clock is ~1.7e15);
     * no counter that started small can reach it.
     */
    public const SEED_FLOOR = 1_000_000_000_000_000;

    /** Current generation for $key, seeding a missing key. Never 0. */
    public static function get(string $key, string $group): int
    {
        $gen = wp_cache_get($key, $group);
        if ($gen === false) {
            wp_cache_add($key, self::seed(), $group, 0);
            $gen = wp_cache_get($key, $group);
        }

        // Below the floor = a pre-F-87 small counter, which can equal a
        // generation already used, so never key a read on it. Same when the
        // cache refused the write: a fresh value never lands on an old
        // generation (it just never hits). bump() heals the key.
        return $gen !== false && (int) $gen >= self::SEED_FLOOR ? (int) $gen : self::seed();
    }

    /**
     * Give $key a number it has not held. Call it after the change is stored.
     *
     * Normally that is the clock. `stored + 1` takes over while the clock is
     * behind the stored number (it was set back); `true` reads past the copy
     * this request may hold. Two bumps at the same moment may store the same
     * number: both changes are in the database by then, so a reader keyed on
     * it sees both.
     */
    public static function bump(string $key, string $group): void
    {
        $stored = (int) wp_cache_get($key, $group, true);
        wp_cache_set($key, max(self::seed(), $stored + 1), $group, 0);
    }

    /** A seed past any value an earlier counter for the key can hold. */
    public static function seed(): int
    {
        return (int) floor(microtime(true) * 1_000_000);
    }
}
