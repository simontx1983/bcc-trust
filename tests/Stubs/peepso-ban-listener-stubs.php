<?php

declare(strict_types=1);

/** WordPress's hooks in memory, a database in which nobody is banned, and a JwtToken that writes down who was signed out. */

namespace {
    $GLOBALS['__bcc_hooks'] = [];
    $GLOBALS['__bcc_fired'] = [];

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__bcc_hooks'][$hook][] = [$callback, $args];
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['__bcc_fired'][$hook][] = $args;
        foreach ($GLOBALS['__bcc_hooks'][$hook] ?? [] as [$callback, $count]) {
            $callback(...array_slice($args, 0, $count));
        }
    }

    $GLOBALS['wpdb'] = new class {
        public string $prefix     = 'wp_';
        public string $usermeta   = 'wp_usermeta';
        public string $last_error = '';
        public int $queries       = 0;

        public function query(string $sql): int
        {
            $this->queries++;
            return 0;
        }

        /** @return list<string> */
        public function get_col(?string $sql = null): array
        {
            return [];
        }
    };
}

namespace BCC\Trust\Core\Support {
    final class JwtToken
    {
        /** @var list<int> */
        public static array $revoked = [];

        public static function revokeAllForUser(int $userId): ?int
        {
            self::$revoked[] = $userId;
            return 2;
        }
    }
}
