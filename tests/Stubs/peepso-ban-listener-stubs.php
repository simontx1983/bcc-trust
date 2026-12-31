<?php

declare(strict_types=1);

/**
 * WordPress's hooks and user meta in memory, a database in which nobody is
 * banned, a JwtToken that writes down who was signed out, and PeepSo's two
 * ways to change a role, in PeepSo's order.
 */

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

    /** @var array<int, array<string, list<mixed>>> $GLOBALS['__bcc_meta'] user id => key => rows */
    $GLOBALS['__bcc_meta']             = [];
    $GLOBALS['__bcc_meta_delete_fails'] = false;

    /** @return mixed */
    function get_user_meta(int $userId, string $key, bool $single = false)
    {
        $rows = $GLOBALS['__bcc_meta'][$userId][$key] ?? [];
        return $single ? ($rows[0] ?? '') : $rows;
    }

    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        $GLOBALS['__bcc_meta'][$userId][$key] = [(string) $value];
        return true;
    }

    /** As in WordPress: an empty value means "every row of this key", and nothing deleted answers false. */
    function delete_user_meta(int $userId, string $key, mixed $value = ''): bool
    {
        $rows = $GLOBALS['__bcc_meta'][$userId][$key] ?? [];
        $keep = $value === '' ? [] : array_values(array_filter($rows, static fn (mixed $row): bool => $row !== $value));
        if ($GLOBALS['__bcc_meta_delete_fails'] || count($keep) === count($rows)) {
            return false;
        }
        $GLOBALS['__bcc_meta'][$userId][$key] = $keep;
        return true;
    }

    /** PeepSo 9.0.5.5, classes/user.php: set_user_role() and ban(), without the table and the sessions. */
    final class PeepSoUser
    {
        /** @var array<int, string> */
        public static array $roles = [];

        public function __construct(private int $id)
        {
        }

        public function set_user_role(string $role): void
        {
            if ((self::$roles[$this->id] ?? 'member') !== $role) { // $wpdb->update() changed a row
                self::$roles[$this->id] = $role;
                do_action('peepso_action_user_role_change', $this->id, $role);
            }
        }

        public function ban(mixed $banUntil = 0): bool
        {
            if (intval($banUntil) > 0) {
                update_user_meta($this->id, 'peepso_ban_user_date', intval($banUntil));
            } else {
                delete_user_meta($this->id, 'peepso_ban_user_date');
            }
            $this->set_user_role('ban');
            return true;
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

namespace BCC\Core\Log {
    final class Logger
    {
        /** @var list<array{message: string}> */
        public static array $lines = [];

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            self::$lines[] = ['message' => $message];
        }
    }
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
