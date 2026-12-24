<?php
/**
 * The world for DeletedMemberMentionTest (subprocess-only).
 *
 * MentionOverlayService, MentionExtractor, UserMiniRepository, PublicIdentity
 * and PrivacySettings are the REAL classes. Doubled here: WordPress's user
 * cache (cache_users() fills it, get_user_by() asks the database once per
 * person it does not hold), bcc-core's avatar reader, and a `$wpdb` that
 * answers the wp_users existence read and the comment gate's group-facts read
 * and refuses any other statement.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Stubs {
    final class MentionWorld
    {
        /** @var array<int, array{name: string, meta: array<string, string>}> wp_users: the accounts that exist */
        public static array $accounts = [];

        /** cache_users() cannot read: it fills nothing and says nothing, as in WordPress. */
        public static bool $primeFails = false;

        /** @var array<int, true> the ids WordPress's user cache holds */
        public static array $cached = [];

        /** @var list<list<int>> */
        public static array $primes = [];

        /** @var list<int> ids get_user_by() had to ask the database for, one query each */
        public static array $perPersonReads = [];

        /** @var list<list<int>> */
        public static array $avatarReads = [];

        public static function reset(): MentionWpdb
        {
            self::$accounts       = [];
            self::$primeFails     = false;
            self::$cached         = [];
            self::$primes         = [];
            self::$perPersonReads = [];
            self::$avatarReads    = [];

            return $GLOBALS['wpdb'] = new MentionWpdb();
        }

        /** @param array<string, string> $meta */
        public static function account(int $id, string $handle, string $name, array $meta = []): void
        {
            self::$accounts[$id] = ['name' => $name, 'meta' => ['bcc_handle' => $handle] + $meta];
        }
    }

    final class MentionWpdb
    {
        public string $prefix     = 'wp_';
        public string $users      = 'wp_users';
        public string $postmeta   = 'wp_postmeta';
        public string $last_error = '';

        /** @var mixed */
        public $last_result = [];

        /** 'ok', 'error' (last_error set) or 'bail' (false before the flush: the previous rows stay, no last_error). */
        public string $existenceRead = 'ok';

        /** @var list<string> every existence read that was sent */
        public array $existenceReads = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function query(string $sql): int|false
        {
            if (\BCC\Trust\Tests\Support\PostGroupFactsWpdb::isFactsRead($sql)) {
                $this->last_result = [];
                return 0;
            }
            if (preg_match('/\ASELECT ID FROM wp_users WHERE ID IN \(([\d,]+)\) LIMIT (\d+)\z/', $sql, $m) !== 1) {
                throw new \LogicException('unexpected statement: ' . $sql);
            }
            $this->existenceReads[] = $sql;
            if ($this->existenceRead === 'bail') {
                return false;
            }
            $this->last_result = [];
            if ($this->existenceRead === 'error') {
                $this->last_error = 'gone away';
                return false;
            }
            $ids               = array_intersect(array_map('intval', explode(',', $m[1])), array_keys(MentionWorld::$accounts));
            $this->last_result = array_map(
                static fn (int $id): object => (object) ['ID' => (string) $id],
                array_slice(array_values($ids), 0, (int) $m[2])
            );

            return count($this->last_result);
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoMediaCache
    {
        /**
         * @param list<int> $userIds
         * @return array<int, string>
         */
        public static function avatarUrlBulk(array $userIds): array
        {
            \BCC\Trust\Tests\Stubs\MentionWorld::$avatarReads[] = $userIds;

            return array_combine($userIds, array_map(static fn (int $id): string => 'https://cms.test/a' . $id, $userIds));
        }

        public static function avatarUrl(int $userId): string
        {
            return self::avatarUrlBulk([$userId])[$userId];
        }
    }
}

namespace {
    use BCC\Trust\Tests\Stubs\MentionWorld;

    class WP_User
    {
        public string $user_login;

        public function __construct(public int $ID, public string $display_name)
        {
            $this->user_login = 'u_login' . $ID;
        }
    }

    /** @param list<int> $ids */
    function cache_users(array $ids): void
    {
        MentionWorld::$primes[] = $ids;
        if (MentionWorld::$primeFails) {
            return;
        }
        foreach ($ids as $id) {
            if (isset(MentionWorld::$accounts[$id])) {
                MentionWorld::$cached[$id] = true;
            }
        }
    }

    function wp_cache_get(int|string $key, string $group = ''): mixed
    {
        return $group === 'users' && isset(MentionWorld::$cached[$key]) ? (object) ['ID' => $key] : false;
    }

    /** @param list<int> $ids */
    function update_meta_cache(string $type, array $ids): bool
    {
        return true;
    }

    function get_user_by(string $field, int $id): WP_User|false
    {
        if (!isset(MentionWorld::$cached[$id])) {
            MentionWorld::$perPersonReads[] = $id;
        }

        return isset(MentionWorld::$accounts[$id]) ? new WP_User($id, MentionWorld::$accounts[$id]['name']) : false;
    }

    function get_user_meta(int $id, string $key = '', bool $single = false): mixed
    {
        return MentionWorld::$accounts[$id]['meta'][$key] ?? '';
    }
}
