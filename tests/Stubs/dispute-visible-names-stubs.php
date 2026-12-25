<?php
/**
 * Stubs for DisputeVisibleNamesTest ONLY: what DisputeController's two list
 * routes call, apart from the name rule itself.
 *
 * ⚠ SUBPROCESS-ONLY, required from setUp(): the classes below stand in for
 * production ones for the rest of the process.
 *
 * Fixture: $GLOBALS['__bcc_dvn'] = [
 *   'viewer'   => int,
 *   'votes'    => list<array<string, mixed>>   VoteRepository::disputableForPage() rows
 *   'disputes' => list<DisputeDetailDTO>
 *   'owns'     => ?bool   PageOwnerResolver::isOwner()'s answer, true when left out
 *   'admin'    => bool
 *   'members'  => [id => ['login' => , 'name' => , 'handle' => , 'hidden' => ?'1']]
 * ].
 */

declare(strict_types=1);

namespace {
    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) $GLOBALS['__bcc_dvn']['viewer'];
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            unset($name);

            return $default;
        }
    }

    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $id, string $key = '', bool $single = false): mixed
        {
            unset($single);

            return $key === 'bcc_privacy_real_name_hidden' ? ($GLOBALS['__bcc_dvn']['members'][$id]['hidden'] ?? '') : '';
        }
    }

    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool
        {
            unset($capability);

            return $GLOBALS['__bcc_dvn']['admin'] ?? false;
        }
    }

    /** Answers UserMiniRepository's one batched read and counts statements. */
    final class BccDisputeNamesWpdb
    {
        public string $users    = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        /** @var list<string> */
        public array $queries = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf($sql, $args);
        }

        /** @return list<array<string, string|null>> */
        public function get_results(string $sql, string $output = 'OBJECT'): array
        {
            unset($output);
            $this->queries[] = $sql;
            preg_match('/u\.ID IN \(([\d,\s]+)\)/', $sql, $m);
            $rows = [];
            foreach (array_map('intval', explode(',', $m[1] ?? '')) as $id) {
                $member = $GLOBALS['__bcc_dvn']['members'][$id] ?? null;
                if ($member !== null) {
                    $rows[] = ['ID' => (string) $id, 'user_login' => $member['login'], 'display_name' => $member['name'], 'handle' => $member['handle']];
                }
            }

            return $rows;
        }
    }
}

namespace BCC\Core {
    final class ServiceLocator
    {
        public static function hasRealService(string $contract): bool
        {
            unset($contract);

            return true;
        }

        public static function resolveTrustReadService(): object
        {
            return new class {
                /** An upvote: opening a dispute about it is refused right after the owner check. */
                public function getVoteById(int $voteId): array
                {
                    return ['id' => $voteId, 'page_id' => 10, 'voter_user_id' => 7, 'vote_type' => 1, 'status' => 1];
                }
            };
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit, int $window, string $key): bool
        {
            unset($action, $limit, $window, $key);

            return true;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    class VoteRepository
    {
        public function countDisputableForPage(int $pageId): int
        {
            unset($pageId);

            return count($GLOBALS['__bcc_dvn']['votes']);
        }

        /** @return list<array<string, mixed>> */
        public function disputableForPage(int $pageId, int $limit, int $offset): array
        {
            unset($pageId, $limit, $offset);

            return $GLOBALS['__bcc_dvn']['votes'];
        }
    }
}

namespace BCC\Trust\Disputes\Repositories {
    final class DisputeRepository
    {
        /**
         * @param list<int> $voteIds
         * @return array<int, true>
         */
        public static function getDisputedVoteIds(array $voteIds): array
        {
            unset($voteIds);

            return [];
        }

        public static function countByReporter(int $userId, ?int $pageId = null): int
        {
            unset($userId, $pageId);

            return count($GLOBALS['__bcc_dvn']['disputes']);
        }

        /** @return list<\BCC\Trust\Disputes\DTO\DisputeDetailDTO> */
        public static function getByReporterPaginated(int $userId, int $limit, int $offset, ?int $pageId = null): array
        {
            unset($userId, $limit, $offset, $pageId);

            return $GLOBALS['__bcc_dvn']['disputes'];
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

        public function userMiniRepository(): Repositories\UserMiniRepository
        {
            return new Repositories\UserMiniRepository();
        }

        public function pageOwnerResolver(): object
        {
            return new class {
                public function isOwner(int $pageId, int $userId): ?bool
                {
                    unset($pageId, $userId);
                    $world = $GLOBALS['__bcc_dvn'];

                    return array_key_exists('owns', $world) ? $world['owns'] : true;
                }
            };
        }

        public function voteRepository(): Repositories\VoteRepository
        {
            return new Repositories\VoteRepository();
        }
    }
}
