<?php
/**
 * Object-cache doubles for the hot-feed cache-isolation test.
 *
 * ⚠⚠ WHY THIS IS ITS OWN FILE AND NOT AN ADDITION TO AN EXISTING STUB.
 * `wp_cache_get()` / `wp_cache_set()` are already declared by two other
 * harnesses in this repository — the integration bootstrap and
 * `breaker-real-stubs.php`. A `function_exists`-guarded function definition
 * is PROCESS-GLOBAL and `setUp()` cannot undo it, so whichever file loads
 * first wins for the rest of the process. This repository has been bitten by
 * that twice: a competing `WP_Post` stub, and an `add_action()` no-op that
 * silently emptied another suite's recorded subscriber list.
 *
 * So this file is loaded only by tests that run
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`, which
 * is the one thing that makes a process-global declaration safe:
 * `HotFeedCacheIsolationTest` (which also PROVES the isolation is in force
 * rather than assuming it) and `HotFeedAuthoredVariantTest`. ⚠ Keep that
 * condition, not the count: a third caller is fine, a caller without both
 * attributes is not.
 *
 * The store is deliberately dumb: a flat array keyed by "group\0key", so a
 * test can read back exactly what the production code wrote and nothing is
 * normalised on the way through.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('BccHotFeedCacheStore', false)) {
        final class BccHotFeedCacheStore
        {
            /** @var array<string, mixed> */
            public static array $store = [];

            /** Every set() call, in order, as "group\0key". */
            public static array $writes = [];

            /** Every delete() call (F-294), as "group\0key". */
            public static array $deletes = [];

            public static function reset(): void
            {
                self::$store   = [];
                self::$writes  = [];
                self::$deletes = [];
            }

            public static function id(string $key, string $group): string
            {
                return $group . "\0" . $key;
            }
        }
    }

    if (!function_exists('wp_cache_get')) {
        /**
         * @param  string $key
         * @return mixed
         */
        function wp_cache_get($key, string $group = '', bool $force = false, &$found = null)
        {
            $id    = BccHotFeedCacheStore::id((string) $key, $group);
            $found = array_key_exists($id, BccHotFeedCacheStore::$store);

            return $found ? BccHotFeedCacheStore::$store[$id] : false;
        }
    }

    if (!function_exists('wp_cache_set')) {
        /**
         * @param string $key
         * @param mixed  $value
         */
        function wp_cache_set($key, $value, string $group = '', int $expire = 0): bool
        {
            $id = BccHotFeedCacheStore::id((string) $key, $group);

            BccHotFeedCacheStore::$store[$id]  = $value;
            BccHotFeedCacheStore::$writes[]    = $id;

            return true;
        }
    }

    if (!function_exists('wp_cache_delete')) {
        /** F-294: forgetHotFeed() drops pages. Recorded in $deletes. */
        function wp_cache_delete($key, string $group = ''): bool
        {
            $id = \BccHotFeedCacheStore::id((string) $key, $group);
            \BccHotFeedCacheStore::$deletes[] = $id;
            $had = array_key_exists($id, \BccHotFeedCacheStore::$store);
            unset(\BccHotFeedCacheStore::$store[$id]);
            return $had;
        }
    }
    if (!function_exists('wp_cache_incr')) {
        /**
         * CacheGeneration::bump() increments a generation counter with this.
         *
         * ⚠ Answers FALSE for a missing key, exactly as WordPress's own
         * fallback cache does — that is the branch bump() has a fallback for
         * (it re-seeds from the clock), so a stub that helpfully created the
         * key would hide it.
         *
         * @param  string $key
         * @return int|false
         */
        function wp_cache_incr($key, int $offset = 1, string $group = '')
        {
            $id = \BccHotFeedCacheStore::id((string) $key, $group);
            if (!array_key_exists($id, \BccHotFeedCacheStore::$store)) {
                return false;
            }

            $next = (int) \BccHotFeedCacheStore::$store[$id] + $offset;
            \BccHotFeedCacheStore::$store[$id] = $next;

            return $next;
        }
    }
    if (!function_exists('wp_cache_add')) {
        /**
         * Set-if-absent; CacheGeneration seeds a missing generation with it.
         *
         * @param string $key
         * @param mixed  $value
         */
        function wp_cache_add($key, $value, string $group = '', int $expire = 0): bool
        {
            if (array_key_exists(BccHotFeedCacheStore::id((string) $key, $group), BccHotFeedCacheStore::$store)) {
                return false;
            }

            return wp_cache_set($key, $value, $group, $expire);
        }
    }
}
