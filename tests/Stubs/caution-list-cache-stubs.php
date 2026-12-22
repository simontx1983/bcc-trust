<?php
/**
 * The persistent object cache for CautionListCacheTest: an in-memory store
 * behind the wp_cache_* calls of ReputationRepository (the list) and of
 * CacheGeneration (its generation), which resolve in their own namespaces
 * first. Load it AFTER caution-list-stubs.php, and ONLY from a
 * #[RunTestsInSeparateProcesses] suite (hidden-activity-stubs.php declares
 * the same namespaced functions).
 *
 * As core's fallback cache does, wp_cache_incr on a missing key fails
 * (CacheGeneration then seeds it). Expiry is not modelled: each write's TTL
 * is recorded so a test can assert it.
 *
 * Reads and writes:
 *   $GLOBALS['__caution_cache']       "group:key" => array{v: mixed, ttl: int}
 *   $GLOBALS['__caution_cache_down']  true = every read misses, every write is refused
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories {
    function wp_cache_get(string $key, string $group = '', bool $force = false, mixed &$found = null): mixed
    {
        $k     = $group . ':' . $key;
        $found = empty($GLOBALS['__caution_cache_down']) && array_key_exists($k, $GLOBALS['__caution_cache'] ?? []);
        return $found ? $GLOBALS['__caution_cache'][$k]['v'] : false;
    }

    function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool
    {
        if (!empty($GLOBALS['__caution_cache_down'])) {
            return false;
        }
        $GLOBALS['__caution_cache'][$group . ':' . $key] = ['v' => $value, 'ttl' => $expire];
        return true;
    }
}

namespace BCC\Trust\Core\Support {
    function wp_cache_get(string $key, string $group = '', bool $force = false, mixed &$found = null): mixed
    {
        return \BCC\Trust\Core\Repositories\wp_cache_get($key, $group, $force, $found);
    }

    function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool
    {
        return \BCC\Trust\Core\Repositories\wp_cache_set($key, $value, $group, $expire);
    }

    function wp_cache_add(string $key, mixed $value, string $group = '', int $expire = 0): bool
    {
        if (array_key_exists($group . ':' . $key, $GLOBALS['__caution_cache'] ?? [])) {
            return false;
        }
        return \BCC\Trust\Core\Repositories\wp_cache_set($key, $value, $group, $expire);
    }

    function wp_cache_incr(string $key, int $offset = 1, string $group = ''): int|false
    {
        $k = $group . ':' . $key;
        if (!empty($GLOBALS['__caution_cache_down']) || !array_key_exists($k, $GLOBALS['__caution_cache'] ?? [])) {
            return false;
        }
        $GLOBALS['__caution_cache'][$k]['v'] = (int) $GLOBALS['__caution_cache'][$k]['v'] + $offset;
        return $GLOBALS['__caution_cache'][$k]['v'];
    }
}
