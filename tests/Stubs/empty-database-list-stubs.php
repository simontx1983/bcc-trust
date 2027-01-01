<?php
/**
 * What `PageCardPrefetcher::primeFor()` needs to run for a signed-out visitor
 * without a database: a `$wpdb` that answers every query with no rows, and
 * the WordPress cache functions, which keep nothing.
 *
 * SUBPROCESS-ONLY: it declares functions under their WordPress names.
 */

declare(strict_types=1);

namespace BCC\Core\DB {
    if (!class_exists(DB::class, false)) {
        final class DB
        {
            public static function table(string $name): string
            {
                return 'wp_bcc_' . $name;
            }
        }
    }
}

namespace {
    defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);

    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $users = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return $sql;
        }

        /** A query that ran and matched nothing. */
        public function query(string $sql): int
        {
            return 0;
        }

        /** @return list<object> */
        public function get_results(string $sql, string $output = 'OBJECT'): array
        {
            return [];
        }

        /** @return list<string> */
        public function get_col(string $sql, int $column = 0): array
        {
            return [];
        }

        public function get_var(string $sql, int $column = 0, int $row = 0): ?string
        {
            return null;
        }
    };

    if (!function_exists('wp_cache_get')) {
        /** @return false */
        function wp_cache_get(int|string $key, string $group = '', bool $force = false, ?bool &$found = null): bool
        {
            $found = false;

            return false;
        }
    }

    if (!function_exists('wp_cache_set')) {
        function wp_cache_set(int|string $key, mixed $data, string $group = '', int $expire = 0): bool
        {
            return true;
        }
    }

    if (!function_exists('_prime_post_caches')) {
        /** @param list<int> $ids */
        function _prime_post_caches(array $ids, bool $updateTermCache = true, bool $updateMetaCache = true): void
        {
        }
    }

    if (!function_exists('cache_users')) {
        /** @param list<int> $userIds */
        function cache_users(array $userIds): void
        {
        }
    }
}
