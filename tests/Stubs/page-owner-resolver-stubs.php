<?php
/**
 * PageOwnerResolverTest ONLY: posts, and the owner tables behind the real
 * PeepSoQueryRepository. Load only in a separate process.
 */

declare(strict_types=1);

namespace {
    if (!defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
    }

    final class WP_Post
    {
        public function __construct(public int $ID, public int $post_author)
        {
        }
    }

    final class OwnerWorld
    {
        /** @var list<string> tables that exist */
        public static array $tables = [];
        /** @var array<string, list<array{int, int}>> table => [page id, member id] rows, in order */
        public static array $rows = [];
        /** @var array<int, int> page id => author, as the database has it */
        public static array $authors = [];
        /** @var list<int> posts WordPress says it did not find */
        public static array $notFound = [];
        /** A query that contains this fails. */
        public static ?string $fails = null;
        /** @var list<string> */
        public static array $queries = [];
        /** @var list<string> */
        public static array $logged = [];

        public static function reset(): void
        {
            self::$tables  = ['wp_peepso_page_members'];
            self::$rows    = self::$authors = self::$notFound = self::$queries = self::$logged = [];
            self::$fails   = null;
        }
    }

    final class OwnerWpdb
    {
        public string $prefix     = 'wp_';
        public string $posts      = 'wp_posts';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf($sql, $args);
        }

        public function query(string $sql): int|false
        {
            OwnerWorld::$queries[] = $sql;
            if (OwnerWorld::$fails !== null && str_contains($sql, OwnerWorld::$fails)) {
                $this->last_error = 'test failure';

                return false;
            }
            $rows = [];
            if (preg_match('/^SHOW TABLES LIKE (\S+)/', $sql, $m) === 1) {
                $rows = in_array($m[1], OwnerWorld::$tables, true) ? [(object) ['t' => $m[1]]] : [];
            } elseif (preg_match('/FROM (\S+)\s+WHERE \S+ IN \(([\d,]+)\).*LIMIT (\d+)/s', $sql, $m) === 1) {
                $ids = array_map('intval', explode(',', $m[2]));
                if ($m[1] === $this->posts) {
                    foreach (array_intersect_key(OwnerWorld::$authors, array_flip($ids)) as $id => $author) {
                        $rows[] = (object) ['ID' => (string) $id, 'post_author' => (string) $author];
                    }
                } else {
                    foreach (OwnerWorld::$rows[$m[1]] ?? [] as [$pageId, $userId]) {
                        if (in_array($pageId, $ids, true)) {
                            $rows[] = (object) ['page_id' => (string) $pageId, 'user_id' => (string) $userId];
                        }
                    }
                }
                $rows = array_slice($rows, 0, (int) $m[3]);
            }
            $this->last_result = $rows;

            return count($rows);
        }
    }

    function get_post(int $id): ?WP_Post
    {
        return isset(OwnerWorld::$authors[$id]) && !in_array($id, OwnerWorld::$notFound, true)
            ? new WP_Post($id, OwnerWorld::$authors[$id])
            : null;
    }

    /** @param list<int> $ids */
    function _prime_post_caches(array $ids, bool $terms, bool $meta): void
    {
    }

    function wp_cache_get(string $key, string $group = ''): mixed
    {
        return false;
    }

    function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool
    {
        return true;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            if (!str_contains($message, 'read failed')) {
                \OwnerWorld::$logged[] = $message . ' ' . json_encode($context);
            }
        }
    }
}
