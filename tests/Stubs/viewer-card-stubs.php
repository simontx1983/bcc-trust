<?php

declare(strict_types=1);

/**
 * Harness for ViewerCardTest. Load only in a separate process.
 *
 * Real: both endpoints, ViewerCardService, BadgesService, LivingService, the
 * repositories, and bcc-core's PeepSoMediaCache. Doubles, on top of
 * badges-celebration-stubs.php (object cache, user meta, REST):
 *
 *  - $GLOBALS['__bcc_vc_users'][id] = user row (ID, user_login, display_name);
 *  - a member's picture is get_avatar_url() of their `peepso_avatar_hash`;
 *    writing that meta busts the picture cache, as bcc-core.php wires it;
 *  - $GLOBALS['__bcc_vc'] = ['tier' => [id => ?string], 'rank' => [id => ?string],
 *    'fail' => list of 'tier'|'rank'];
 *  - ViewerCardWpdb::$reads: every statement that ran, named by its table.
 */

namespace {
    use BCC\Core\PeepSo\PeepSoMediaCache;

    function get_userdata(int $userId): \WP_User|false
    {
        return $GLOBALS['__bcc_vc_users'][$userId] ?? false;
    }

    final class WP_User
    {
        public function __construct(public int $ID, public string $user_login, public string $display_name)
        {
        }
    }

    function get_avatar_url(int $userId): string
    {
        $hash = $GLOBALS['__bcc_bc_meta'][$userId]['peepso_avatar_hash'] ?? '';

        return $hash === '' ? '' : 'https://cms.example.test/avatars/' . $userId . '-' . $hash . '.jpg';
    }

    function home_url(): string
    {
        return 'https://example.test';
    }

    function site_url(): string
    {
        return 'https://cms.example.test';
    }

    function wp_parse_url(string $url, int $component = -1): mixed
    {
        return parse_url($url, $component);
    }

    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        $GLOBALS['__bcc_bc_meta'][$userId][$key] = is_string($value) ? stripslashes($value) : $value;
        if (PeepSoMediaCache::isBustMetaKey($key)) {
            PeepSoMediaCache::bust($userId);
        }

        return true;
    }

    function wp_cache_delete(int|string $key, string $group = ''): bool
    {
        unset($GLOBALS['__bcc_bd_cache'][$group . ':' . $key]);

        return true;
    }

    require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Support/HeadlessOrigin.php');
    require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/PeepSo/PeepSoMediaCache.php');

    final class ViewerCardWpdb
    {
        public string $prefix = 'wp_';

        public string $usermeta = 'wp_usermeta';

        public string $last_error = '';

        /** @var list<object> */
        public array $last_result = [];

        /** @var list<string> */
        public array $reads = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        }

        public function query(string $sql): int|false
        {
            $this->last_error  = '';
            $this->last_result = [];
            $rows = $this->rows($sql);
            if ($rows === null) {
                $this->last_error = 'MySQL server has gone away';

                return false;
            }
            $this->last_result = $rows;

            return count($rows);
        }

        public function get_var(?string $sql = null): ?string
        {
            $rows = $this->rows((string) $sql);

            return $rows === null || $rows === [] ? null : (string) array_values(get_object_vars($rows[0]))[0];
        }

        public function get_row(string $sql): ?object
        {
            return $this->rows($sql)[0] ?? null;
        }

        /** @return list<object>|null null = the read failed */
        private function rows(string $sql): ?array
        {
            $what = match (true) {
                str_contains($sql, 'wp_usermeta')           => 'settings',
                str_contains($sql, 'bcc_trust_page_scores') => 'tier',
                str_contains($sql, 'bcc_trust_rank_state')  => 'rank',
                str_contains($sql, 'disputes')              => 'disputes',
                str_contains($sql, 'votes')                 => 'votes',
                default                                     => 'other',
            };
            $this->reads[] = $what;
            if (in_array($what, $GLOBALS['__bcc_vc']['fail'], true)) {
                return null;
            }
            if ($what === 'tier' || $what === 'rank') {
                preg_match('/(?:page_id|user_id) = (\d+)/', $sql, $m);
                $id    = (int) $m[1] % 1000; // self-page ids are a large base + the member's id
                $value = $GLOBALS['__bcc_vc'][$what][$id] ?? null;
                if ($value === null) {
                    return [];
                }

                return [(object) ($what === 'rank' ? ['user_id' => (string) $id, 'rank_slug' => $value] : [
                    'page_owner_id'      => (string) $id,
                    'total_score'        => '70',
                    'reputation_tier'    => $value,
                    'contribution_bonus' => '0',
                    'vote_count'         => '0',
                    'last_calculated_at' => '2026-12-01 00:00:00',
                ])];
            }

            if ($what === 'settings') { // everybody hides their real name
                preg_match('/user_id IN \((\d+)/', $sql, $m);

                return [(object) ['user_id' => $m[1], 'meta_key' => 'bcc_privacy_real_name_hidden', 'meta_value' => '1']];
            }

            return [(object) ['n' => '3']];
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoActivityRepository
    {
        /** @return array<string, int> */
        public static function aggregateByDay(int $userId, string $since, int $limit): array
        {
            $GLOBALS['wpdb']->reads[] = 'streak';

            return [];
        }

        /** @return array{percentile_from_top: int}|null */
        public static function getNetworkPercentile(int $userId, string $since): ?array
        {
            if (in_array('comparison', $GLOBALS['__bcc_vc']['fail'], true)) {
                throw new \RuntimeException('unreadable');
            }

            return ['percentile_from_top' => 12];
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

        public function viewerCardService(): Services\ViewerCardService
        {
            if ($GLOBALS['__bcc_vc']['broken'] ?? false) {
                throw new \RuntimeException('broken');
            }
            $rank = (new \ReflectionClass(\BCC\Trust\Rank\Services\RankStateService::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty($rank, 'rankState'))->setValue($rank, new \BCC\Trust\Rank\Repositories\RankStateRepository());

            return new Services\ViewerCardService(new Repositories\ReputationRepository(), $rank);
        }

        public function livingService(): Services\LivingService
        {
            return new Services\LivingService(
                new Repositories\VoteRepository(),
                (new \ReflectionClass(Repositories\PeepSoReactionRepository::class))->newInstanceWithoutConstructor()
            );
        }

        public function badgesService(): Services\BadgesService
        {
            return new Services\BadgesService(
                (new \ReflectionClass(Repositories\NotificationRepository::class))->newInstanceWithoutConstructor(),
                (new \ReflectionClass(Services\MessagesService::class))->newInstanceWithoutConstructor()
            );
        }
    }
}

namespace {
    require_once __DIR__ . '/badges-celebration-stubs.php';
}
