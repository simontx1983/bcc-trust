<?php
/**
 * Doubles for `wp bcc-trust nft-community-names` (NftCommunityNamesCommandTest):
 * the repository over an array, post meta with WordPress's slash handling,
 * WP_CLI, the audit log and the hot feed. The SQL itself is covered by
 * NftCommunityRenameIntegrationTest.
 *
 * SUBPROCESS ONLY: required from setUp() of a #[RunTestsInSeparateProcesses]
 * class, never at file scope.
 */

declare(strict_types=1);

namespace {
    final class NamesWorld
    {
        /** @var array<int, array{id: int, name: string, slug: string, status: string, description: string, kind: string, collection_name: string|null}> */
        public static array $communities = [];

        /** @var array<int, string> group id => saved JSON, as stored */
        public static array $saved = [];

        /** Which read call fails (1-based); 0 = none. */
        public static int $readFailsAt = 0;
        public static int $reads = 0;

        /** @var list<int> ids whose name write fails */
        public static array $writeFails = [];

        /** @var list<int> ids whose saved name never lands */
        public static array $saveFails = [];

        /** @var list<int> ids whose cache clearing throws */
        public static array $throws = [];

        /** @var array<int, string> a name somebody writes just before ours */
        public static array $changedMeanwhile = [];

        /** @var list<string> what happened, in order */
        public static array $steps = [];

        /** @var list<string> */
        public static array $out = [];

        /** @var list<array{string, ?int, array<string, mixed>, ?string, ?int}> */
        public static array $audit = [];

        /** @var list<int> */
        public static array $admins = [];

        public static function add(int $id, string $name, string $kind = 'holders', ?string $collection = null, string $description = '', string $status = 'publish'): void
        {
            self::$communities[$id] = [
                'id' => $id, 'name' => $name, 'slug' => 'address-' . $id, 'status' => $status,
                'description' => $description, 'kind' => $kind, 'collection_name' => $collection,
            ];
        }

        /** @return array<int, string> */
        public static function names(): array
        {
            return array_map(static fn (array $c): string => $c['name'], self::$communities);
        }

        /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>>|null */
        public static function page(array $rows, int $afterId, int $limit): ?array
        {
            if (++self::$reads === self::$readFailsAt) {
                return null;
            }
            usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

            return array_slice(array_values(array_filter($rows, static fn (array $r): bool => $r['id'] > $afterId)), 0, $limit);
        }
    }

    final class NamesHalt extends \Exception
    {
    }

    final class WP_CLI
    {
        public static function log(string $m): void { \NamesWorld::$out[] = $m; }
        public static function success(string $m): void { \NamesWorld::$out[] = 'success: ' . $m; }
        public static function error(string $m, bool $exit = true): void { \NamesWorld::$out[] = 'error: ' . $m; }
        public static function halt(int $code): void { throw new \NamesHalt('halt', $code); }
    }

    if (!function_exists('get_userdata')) {
        function get_userdata(int $userId): object|false
        {
            return $userId < 1000 ? (object) ['ID' => $userId] : false;
        }
    }
    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return $capability === 'manage_options' && in_array($userId, \NamesWorld::$admins, true);
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class NftCommunityNameRepository
    {
        public const SAVED_META = '_bcc_nft_community_saved_name';
        public const PAGE_MAX   = 3;

        public static function communitiesAfter(int $afterId, int $limit): ?array
        {
            return \NamesWorld::page(array_values(\NamesWorld::$communities), $afterId, $limit);
        }

        public static function savedAfter(int $afterId, int $limit): ?array
        {
            $rows = [];
            foreach (\NamesWorld::$saved as $id => $json) {
                $c      = \NamesWorld::$communities[$id];
                $rows[] = ['id' => $id, 'name' => $c['name'], 'slug' => $c['slug'], 'status' => $c['status'], 'saved' => $json];
            }

            return \NamesWorld::page($rows, $afterId, $limit);
        }

        public static function compareAndSetName(int $groupId, string $from, string $to): ?bool
        {
            \NamesWorld::$steps[] = 'write:' . $groupId;
            if (isset(\NamesWorld::$changedMeanwhile[$groupId])) {
                \NamesWorld::$communities[$groupId]['name'] = \NamesWorld::$changedMeanwhile[$groupId];
            }
            if (in_array($groupId, \NamesWorld::$writeFails, true)) {
                return null;
            }
            if (\NamesWorld::$communities[$groupId]['name'] !== $from) {
                return false;
            }
            \NamesWorld::$communities[$groupId]['name'] = $to;

            return true;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    // As WordPress: one level of slashes comes off on the way into post meta.
    function wp_slash(string $value): string
    {
        return addslashes($value);
    }

    function update_post_meta(int $postId, string $key, string $value): bool
    {
        \NamesWorld::$steps[] = 'save:' . $postId;
        if ($key !== '_bcc_nft_community_saved_name' || in_array($postId, \NamesWorld::$saveFails, true)) {
            return false;
        }
        \NamesWorld::$saved[$postId] = stripslashes($value);

        return true;
    }

    function get_post_meta(int $postId, string $key, bool $single = false): string
    {
        return \NamesWorld::$saved[$postId] ?? '';
    }

    function delete_post_meta(int $postId, string $key): bool
    {
        \NamesWorld::$steps[] = 'forget:' . $postId;
        unset(\NamesWorld::$saved[$postId]);

        return true;
    }

    function clean_post_cache(int $postId): void
    {
        \NamesWorld::$steps[] = 'cache:' . $postId;
        if (in_array($postId, \NamesWorld::$throws, true)) {
            throw new \RuntimeException('a listener failed');
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): void
        {
            \NamesWorld::$audit[] = [$action, $targetId, $meta, $targetType, $userId];
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            public static function __callStatic(string $level, array $args): void
            {
            }
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function feedRankingService(): object
        {
            return new class {
                public function forgetHotFeed(): void
                {
                    \NamesWorld::$steps[] = 'hot-feed';
                }
            };
        }
    }
}
