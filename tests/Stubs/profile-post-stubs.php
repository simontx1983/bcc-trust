<?php

declare(strict_types=1);

/**
 * A driven world for ProfilePostService and ProfilePostAccess: posts,
 * accounts, blocks and settings in memory. ProfileAccess, the activity
 * writer and the add-post guard are the REAL classes.
 *
 * ⚠ SUBPROCESS-ONLY, and before the tested classes are loaded: it declares
 * classes and WordPress functions that other suites stub differently.
 */

namespace {
    require_once __DIR__ . '/filter-visible-stubs.php';
    require_once __DIR__ . '/profile-access-stubs.php';
    require_once __DIR__ . '/peepso-add-post-guard-real.php';

    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }

    final class ProfilePostWorld
    {
        /** @var array<int, array{author: int, body: string, title: string, type: string, status: string, at: string}> by post id */
        public static array $posts = [];
        /** @var array<int, array<string, int>> activity rows by act id, as the writer stored them */
        public static array $acts = [];
        /** @var array<int, true> act ids moderation has hidden */
        public static array $hidden = [];
        /** @var array<int, true> */
        public static array $accounts = [];
        /** @var list<array{int, int}> */
        public static array $blocks = [];
        /** @var array<int, string> the owner's stored "Who can post on my profile" */
        public static array $ownerSetting = [];
        /** @var array<string, mixed> */
        public static array $options = [];
        /** @var list<string> reads and writes that fail: posts, accounts, blocks, setting, post_write, act_write, trash */
        public static array $fails = [];
        public static bool $throttled = false;
        public static bool $lockBusy = false;
        /** @var list<string> locks, writes and account looks in the order they happened */
        public static array $log = [];
        /** @var list<array{string, array<int, mixed>}> */
        public static array $actions = [];
        /** @var list<array{string, array<string, mixed>}> */
        public static array $audits = [];
        /** @var list<array{get: array<mixed>, post: array<mixed>}> the request as each post write saw it */
        public static array $requestAtWrite = [];
        /** @var list<list<int>> */
        public static array $prefetches = [];
        /** @var array<int, int> comments by post id */
        public static array $commentCounts = [];
        /** @var array<int, list<int>> who stoked, by act id */
        public static array $stokes = [];
        /** @var list<array{string, mixed}> each read of a count, with what it was asked */
        public static array $counted = [];
        /** Runs right after a post is written. */
        public static ?\Closure $afterPostWrite = null;

        private static int $nextId = 5000;

        /** @param list<int> $accounts */
        public static function reset(array $accounts): void
        {
            foreach (['posts', 'acts', 'hidden', 'blocks', 'ownerSetting', 'fails', 'log', 'actions', 'audits', 'requestAtWrite', 'prefetches', 'commentCounts', 'stokes', 'counted'] as $p) {
                self::${$p} = [];
            }
            self::$accounts       = array_fill_keys($accounts, true);
            self::$options        = ['bcc_trust_profile_posts_enabled' => '1'];
            self::$throttled      = false;
            self::$lockBusy       = false;
            self::$afterPostWrite = null;
            self::$nextId         = 5000;

            $GLOBALS['wpdb']                 = new ProfilePostWpdb();
            $GLOBALS['__bcc_fv']             = ['visible' => self::$accounts, 'admin' => false, 'constructed' => []];
            $GLOBALS['__bcc_profile_access'] = ['verdicts' => [10 => true, 20 => true, 40 => false]];
        }

        /** The signed-in member of this request, in every place that asks. */
        public static function actAs(int $userId, bool $admin = false): void
        {
            $GLOBALS['__bcc_fv_viewer']                    = $userId;
            $GLOBALS['__bcc_fv']['admin']                  = $admin;
            $GLOBALS['__bcc_profile_access']['viewer_id']  = $userId;
            $GLOBALS['__bcc_profile_access']['is_admin']   = $admin;
        }

        public static function fails(string $what): bool
        {
            return in_array($what, self::$fails, true);
        }

        public static function failRead(string $what): void
        {
            if (self::fails($what)) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', $what, 'injected');
            }
        }

        public static function nextId(): int
        {
            return ++self::$nextId;
        }

        /** Puts a post on a profile. Returns its act id. */
        public static function seed(int $author, int $owner, string $body = 'hello', int $secondsAgo = 60, string $status = 'publish'): int
        {
            $postId = self::nextId();
            $actId  = self::nextId();
            self::$posts[$postId] = [
                'author' => $author, 'body' => $body, 'title' => '', 'type' => 'peepso-post', 'status' => $status,
                'at' => gmdate('Y-m-d H:i:s', time() - $secondsAgo),
            ];
            self::$acts[$actId] = ['act_id' => $actId, 'act_owner_id' => $owner, 'act_module_id' => 209, 'act_external_id' => $postId, 'act_access' => 20];
            return $actId;
        }

        /** @return list<array{act_id: int, post_id: int, author_id: int, owner_id: int, body: string, posted_at: string}> newest first, trashed ones too */
        public static function rows(): array
        {
            $out = [];
            foreach (array_reverse(self::$acts, true) as $actId => $act) {
                $post = self::$posts[$act['act_external_id']] ?? null;
                if ($post !== null && $act['act_module_id'] === 209) {
                    $out[] = [
                        'act_id' => $actId, 'post_id' => $act['act_external_id'], 'author_id' => $post['author'],
                        'owner_id' => $act['act_owner_id'], 'body' => $post['body'], 'posted_at' => $post['at'],
                    ];
                }
            }
            return $out;
        }

        public static function statusOf(int $actId): ?string
        {
            return self::$posts[self::$acts[$actId]['act_external_id'] ?? 0]['status'] ?? null;
        }
    }

    /** What PeepSoActivityWriter needs of the database. */
    final class ProfilePostWpdb
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        public int $insert_id     = 0;

        /** @param array<string, int> $data */
        public function insert(string $table, array $data): int|false
        {
            ProfilePostWorld::$log[] = 'insert:' . $table;
            if (ProfilePostWorld::fails('act_write')) {
                return false;
            }
            $this->insert_id = ProfilePostWorld::nextId();
            ProfilePostWorld::$acts[$this->insert_id] = ['act_id' => $this->insert_id] + $data;
            return 1;
        }

        /** @param array<string, int> $where */
        public function delete(string $table, array $where): int
        {
            unset(ProfilePostWorld::$acts[$where['act_id']]);
            return 1;
        }
    }

    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public int $ID = 0;
        }
    }
    if (!class_exists('WP_Error', false)) {
        final class WP_Error
        {
        }
    }

    /** @param mixed ...$args */
    function do_action(string $hook, ...$args): void
    {
        ProfilePostWorld::$actions[] = [$hook, $args];
    }

    /** As WordPress: nothing at all for a text that is no UTF-8. */
    function wp_check_invalid_utf8(string $s): string
    {
        return preg_match('//u', $s) === 1 ? $s : '';
    }

    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof \WP_Error;
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    function wp_slash(array $value): array
    {
        return array_map(static fn ($v) => is_string($v) ? addslashes($v) : $v, $value);
    }

    /** @param array<string, mixed> $post */
    function wp_insert_post(array $post, bool $wpError = false): int|\WP_Error
    {
        ProfilePostWorld::$log[]            = 'wp_insert_post';
        ProfilePostWorld::$requestAtWrite[] = ['get' => $_GET, 'post' => $_POST];
        if (ProfilePostWorld::fails('post_write')) {
            return new \WP_Error();
        }
        $id = ProfilePostWorld::nextId();
        ProfilePostWorld::$posts[$id] = [
            'author' => (int) $post['post_author'],
            // As WordPress's cleaning does for a member: tags go.
            'body'   => strip_tags(stripslashes((string) $post['post_content'])),
            'title'  => (string) $post['post_title'],
            'type'   => (string) $post['post_type'],
            'status' => (string) $post['post_status'],
            'at'     => gmdate('Y-m-d H:i:s'),
        ];
        if (ProfilePostWorld::$afterPostWrite !== null) {
            (ProfilePostWorld::$afterPostWrite)();
        }
        return $id;
    }

    function wp_trash_post(int $postId): \WP_Post|false|null
    {
        ProfilePostWorld::$requestAtWrite[] = ['get' => $_GET, 'post' => $_POST];
        if (ProfilePostWorld::fails('trash')) {
            return false;
        }
        ProfilePostWorld::$posts[$postId]['status'] = 'trash';
        return new \WP_Post();
    }

    function wp_delete_post(int $postId, bool $force): \WP_Post
    {
        unset(ProfilePostWorld::$posts[$postId]);
        return new \WP_Post();
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return ProfilePostWorld::$options[$name] ?? $default;
    }

    function update_option(string $name, mixed $value, ?bool $autoload = null): bool
    {
        ProfilePostWorld::$options[$name] = $value;
        return true;
    }

    function current_user_can(string $capability): bool
    {
        return $capability === 'manage_options' && (bool) $GLOBALS['__bcc_profile_access']['is_admin'];
    }

    function user_can(int $userId, string $capability): bool
    {
        return $userId === $GLOBALS['__bcc_profile_access']['viewer_id'] && current_user_can($capability);
    }

    function get_userdata(int $userId): object|false
    {
        return isset(ProfilePostWorld::$accounts[$userId]) ? (object) ['ID' => $userId] : false;
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null): bool
        {
            \ProfilePostWorld::$log[] = 'throttle:' . $action;
            return !\ProfilePostWorld::$throttled;
        }
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            \ProfilePostWorld::$log[] = 'acquire:' . $key;
            return !\ProfilePostWorld::$lockBusy;
        }

        public static function release(string $key): void
        {
            \ProfilePostWorld::$log[] = 'release:' . $key;
        }
    }
}

namespace BCC\Core\Feed {
    final class FeedItemNormalizer
    {
        public const PROFILE_POST_MODULE_ID = 209;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function audit(string $message, array $context = []): void
        {
            \ProfilePostWorld::$audits[] = [$message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoBlockRepository
    {
        /**
         * @param list<int> $otherIds
         * @return array<int, true>|null
         */
        public static function getMutuallyBlockedSetOrUnknown(int $userId, array $otherIds): ?array
        {
            if (\ProfilePostWorld::fails('blocks')) {
                return null;
            }
            $out = [];
            foreach (\ProfilePostWorld::$blocks as [$from, $to]) {
                $other = $from === $userId ? $to : ($to === $userId ? $from : 0);
                if (in_array($other, $otherIds, true)) {
                    $out[$other] = true;
                }
            }
            return $out;
        }
    }

    final class UserMetaRepository
    {
        /**
         * @param list<int>    $userIds
         * @param list<string> $keys
         * @return array<int, array<string, string>>|null
         */
        public static function firstValuesOrUnknown(array $userIds, array $keys, bool $fresh = false): ?array
        {
            \ProfilePostWorld::$log[] = 'setting:' . ($fresh ? 'fresh' : 'kept');
            if (\ProfilePostWorld::fails('setting')) {
                return null;
            }
            $out = [];
            foreach ($userIds as $id) {
                if ($keys === ['peepso_profile_post_acc'] && isset(\ProfilePostWorld::$ownerSetting[$id])) {
                    $out[$id][$keys[0]] = \ProfilePostWorld::$ownerSetting[$id];
                }
            }
            return $out;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class ProfilePostRepository
    {
        public const MODULE_NAME = 'profile_post';

        /** @return list<array{act_id: int, post_id: int, author_id: int, owner_id: int, body: string, posted_at: string}> */
        public function pageOn(int $ownerId, int $limit, int $beforeActId = 0): array
        {
            \ProfilePostWorld::failRead('posts');
            \ProfilePostWorld::$log[] = 'page';
            return array_slice(array_values(array_filter(
                \ProfilePostWorld::rows(),
                static fn (array $r): bool => $r['owner_id'] === $ownerId && self::isShown($r['act_id'])
                    && ($beforeActId === 0 || $r['act_id'] < $beforeActId)
            )), 0, $limit);
        }

        /** @return array{act_id: int, post_id: int, author_id: int, owner_id: int, body: string, posted_at: string}|null */
        public function findShown(int $actId): ?array
        {
            return self::isShown($actId) ? $this->findUndeleted($actId) : null;
        }

        /** @return array{act_id: int, post_id: int, author_id: int, owner_id: int, body: string, posted_at: string}|null */
        public function findUndeleted(int $actId): ?array
        {
            \ProfilePostWorld::failRead('posts');
            foreach (\ProfilePostWorld::rows() as $row) {
                if ($row['act_id'] === $actId && \ProfilePostWorld::statusOf($actId) === 'publish') {
                    return $row;
                }
            }
            return null;
        }

        /** @return array{on_profile: int, total: int} */
        public function writtenSince(int $authorId, int $ownerId, string $sinceGmt): array
        {
            \ProfilePostWorld::failRead('posts');
            $mine = array_filter(
                \ProfilePostWorld::rows(),
                static fn (array $r): bool => $r['author_id'] === $authorId && $r['posted_at'] >= $sinceGmt
            );
            return [
                'on_profile' => count(array_filter($mine, static fn (array $r): bool => $r['owner_id'] === $ownerId)),
                'total'      => count($mine),
            ];
        }

        private static function isShown(int $actId): bool
        {
            return \ProfilePostWorld::statusOf($actId) === 'publish' && !isset(\ProfilePostWorld::$hidden[$actId]);
        }
    }

    final class CommentRepository
    {
        /**
         * @param list<int> $postIds
         * @return array<int, int>
         */
        public function countsByParentPostIds(array $postIds, int $hideBlockedFor, int $profileOwnerId = 0): array
        {
            \ProfilePostWorld::$counted[] = ['comments', [count($postIds), $hideBlockedFor, $profileOwnerId]];
            return array_intersect_key(\ProfilePostWorld::$commentCounts, array_flip($postIds));
        }
    }

    final class StokeRepository
    {
        /**
         * @param list<int> $actIds
         * @return array<int, int>
         */
        public function countsByActIds(array $actIds): array
        {
            \ProfilePostWorld::$counted[] = ['stokes', count($actIds)];
            return array_map('count', array_intersect_key(\ProfilePostWorld::$stokes, array_flip($actIds)));
        }

        /**
         * @param list<int> $actIds
         * @return array<int, bool>
         */
        public function viewerStokedActIds(int $viewerId, array $actIds): array
        {
            \ProfilePostWorld::$counted[] = ['stoked', count($actIds)];
            return array_map(
                static fn (array $who): bool => in_array($viewerId, $who, true),
                array_intersect_key(\ProfilePostWorld::$stokes, array_flip($actIds))
            );
        }
    }

    final class UserMiniRepository
    {
        /**
         * @param list<int> $userIds
         * @return array<int, true>
         */
        public function existingIdsStrict(array $userIds): array
        {
            \ProfilePostWorld::$log[] = 'accounts';
            \ProfilePostWorld::failRead('accounts');
            return array_intersect_key(\ProfilePostWorld::$accounts, array_flip($userIds));
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class UserViewService
    {
        /**
         * @param array<string, mixed>|null $prefetched
         * @return array<string, mixed>|null
         */
        public function getSummary(int $userId, int $viewerId, ?array $prefetched = null): ?array
        {
            return isset(\ProfilePostWorld::$accounts[$userId]) ? ['id' => $userId, 'handle' => 'm' . $userId] : null;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class MemberSummaryPrefetcher
    {
        /**
         * @param list<int> $userIds
         * @return array<string, mixed>
         */
        public static function primeFor(array $userIds, int $viewerId): array
        {
            \ProfilePostWorld::$prefetches[] = $userIds;
            return [];
        }
    }

    final class PublicIdentity
    {
        /** @return array{handle: string, display_name: string} */
        public static function forUser(object $user, int $viewerId = 0): array
        {
            return ['handle' => 'mara', 'display_name' => 'Mara'];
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

        public function userInfoRepository(): object
        {
            return new class () {
                /**
                 * @param list<int> $userIds
                 * @return list<int>
                 */
                public function suspendedAmongOrUnknown(array $userIds): array
                {
                    $suspended = $GLOBALS['__bcc_profile_access']['suspended'] ?? [];
                    return array_values(array_filter($userIds, static fn (int $id): bool => ($suspended[$id] ?? false) === true));
                }
            };
        }
    }
}
