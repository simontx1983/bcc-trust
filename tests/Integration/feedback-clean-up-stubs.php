<?php

/**
 * FeedbackIntegrationTest: the parts of the daily clean-up and of account
 * deletion that belong to others answer "nothing to do", and actions run in
 * the order of their priority. Load only in a separate process.
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    use BCC\Trust\Core\Repositories\UserInfoRepository;

    /** Hands out the same quiet stand-in for every service but one. */
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        /** Of the real type, for a step that asks for it, and without anybody to lower. */
        public function userInfoRepository(): UserInfoRepository
        {
            return new class () extends UserInfoRepository {
                public function tableExists(): bool
                {
                    return false;
                }

                /** @return array<int, int> */
                public function getDecayCandidates(int $afterUserId, int $limit): array
                {
                    return [];
                }
            };
        }

        /** @param array<int, mixed> $args */
        public function __call(string $name, array $args): object
        {
            return new class () {
                /** @param array<int, mixed> $args */
                public function __call(string $name, array $args): bool
                {
                    return false;
                }
            };
        }
    }
}

namespace {
    // bcc-core's MemberFolders asks the database only through a real wpdb.
    if (!class_exists('wpdb', false)) {
        class_alias(\BCC\Trust\Tests\Integration\MysqliWpdb::class, 'wpdb');
    }

    function get_userdata(int $userId): object|false
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $userId));

        return is_object($row) ? $row : false;
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__feedback_hooks'][$hook][$priority][] = $callback;

        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = $GLOBALS['__feedback_hooks'][$hook] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as $callback) {
                $callback(...$args);
            }
        }
    }
}
