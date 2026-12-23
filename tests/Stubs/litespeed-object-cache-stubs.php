<?php

/**
 * An object cache that counts the way LiteSpeed Cache 7.9.4's drop-in does.
 * {@see object-cache-stubs.php} follows Redis; this one differs in three ways:
 *
 *   - incr and decr store the new number WITHOUT a lifetime;
 *   - a request that already touched a key goes on from its own copy;
 *   - incr answers false for a missing key instead of creating it.
 *
 * add() asks the shared store, so only one request can win a key.
 *
 * newRequest() forgets the request's own copies; $now is the clock, also for
 * time() inside the onchain services, which also get plain options. Load it in a separate process, before
 * any other cache stub.
 */

declare(strict_types=1);

namespace {
    final class LiteSpeedLikeCache
    {
        public static int $now = 0;
        /** @var array<string, mixed> */
        public static array $options = [];
        /** @var array<string, array{mixed, int}> id => value, end of its lifetime (0: none) */
        private static array $shared = [];
        /** @var array<string, mixed> */
        private static array $own = [];
        /** @var array<string, true> */
        private static array $missed = [];

        public static function reset(int $now): void
        {
            self::$now    = $now;
            self::$shared = [];
            self::newRequest();
        }

        public static function newRequest(): void
        {
            self::$own    = [];
            self::$missed = [];
        }

        public static function get(string $id): mixed
        {
            if (array_key_exists($id, self::$own)) {
                return self::$own[$id];
            }
            if (isset(self::$missed[$id]) || !self::isLive($id)) {
                self::$missed[$id] = true;
                return false;
            }

            return self::$own[$id] = self::$shared[$id][0];
        }

        public static function set(string $id, mixed $value, int $ttl): bool
        {
            self::$own[$id]    = $value;
            self::$shared[$id] = [$value, $ttl > 0 ? self::$now + $ttl : 0];
            unset(self::$missed[$id]);

            return true;
        }

        public static function add(string $id, mixed $value, int $ttl): bool
        {
            if (self::isLive($id)) {
                unset(self::$missed[$id]);
                return false;
            }

            return self::set($id, $value, $ttl);
        }

        public static function step(string $id, int $by): int|false
        {
            $value = self::get($id);
            if ($value === false) {
                return false;
            }
            $value = max(0, (is_numeric($value) ? (int) $value : 0) + $by);
            self::set($id, $value, 0);

            return $value;
        }

        public static function delete(string $id): bool
        {
            $was = self::isLive($id);
            unset(self::$own[$id], self::$shared[$id]);

            return $was;
        }

        private static function isLive(string $id): bool
        {
            return isset(self::$shared[$id])
                && (self::$shared[$id][1] === 0 || self::$shared[$id][1] > self::$now);
        }
    }

    function wp_cache_get(string $key, string $group = ''): mixed { return LiteSpeedLikeCache::get("{$group}.{$key}"); }
    function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool { return LiteSpeedLikeCache::set("{$group}.{$key}", $value, $ttl); }
    function wp_cache_add(string $key, mixed $value, string $group = '', int $ttl = 0): bool { return LiteSpeedLikeCache::add("{$group}.{$key}", $value, $ttl); }
    function wp_cache_incr(string $key, int $by = 1, string $group = ''): int|false { return LiteSpeedLikeCache::step("{$group}.{$key}", $by); }
    function wp_cache_decr(string $key, int $by = 1, string $group = ''): int|false { return LiteSpeedLikeCache::step("{$group}.{$key}", -$by); }
    function wp_cache_delete(string $key, string $group = ''): bool { return LiteSpeedLikeCache::delete("{$group}.{$key}"); }
}

namespace BCC\Trust\Onchain\Services {
    function time(): int { return \LiteSpeedLikeCache::$now; }
    function get_option(string $name, mixed $default = false): mixed { return \LiteSpeedLikeCache::$options[$name] ?? $default; }
    function update_option(string $name, mixed $value, bool $autoload = true): bool { \LiteSpeedLikeCache::$options[$name] = $value; return true; }
}
