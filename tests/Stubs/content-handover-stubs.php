<?php

declare(strict_types=1);

/**
 * WordPress around ContentHandoverGate, for ContentHandoverGateTest and its
 * integration twin: the hooks, and how the Users screen and wp_delete_user()
 * go on (as in WordPress 7.0 to 7.2: `delete_user` fires before the first read,
 * and anything but null moves the content). wp_die() and WP_CLI::error() end the
 * request; here they throw. Load only in a separate process.
 */

namespace {
    final class HandoverStopped extends \Exception
    {
        /** @param array<string, mixed> $args */
        public function __construct(string $message, public readonly array $args = [], public readonly bool $inWpCli = false)
        {
            parent::__construct($message);
        }
    }

    final class HandoverWorld
    {
        /** @var array<string, array<int, list<array{callable, int}>>> */
        public static array $hooks = [];
        /** @var list<int> */
        public static array $admins = [];
        public static bool $mayDelete = true;
        /** Since 7.1 the Users screen takes one choice per account, before that one for all. */
        public static bool $choicePerAccount = true;
        /** @var list<string> what happened, in order */
        public static array $done = [];

        public static function fire(string $hook, mixed ...$args): void
        {
            $byPriority = self::$hooks[$hook] ?? [];
            ksort($byPriority);
            foreach ($byPriority as $callbacks) {
                foreach ($callbacks as [$callback, $accepted]) {
                    $callback(...array_slice($args, 0, $accepted));
                }
            }
        }

        /** wp_delete_user(), as far as the content goes. */
        public static function deleteUser(int $id, mixed $reassign = null): void
        {
            $reassign = $reassign === null ? null : (int) $reassign;
            self::fire('delete_user', $id, $reassign, null);
            self::$done[] = $reassign === null ? "content of {$id} deleted" : "content of {$id} to {$reassign}";
            self::$done[] = "account {$id} deleted";
        }

        /** wp-admin/users.php with this request: the load hook, then its loop. */
        public static function usersScreen(): void
        {
            self::fire('load-users.php');
            if ($_REQUEST['action'] !== 'dodelete' || !self::$mayDelete) {
                return;
            }
            if (empty($_REQUEST['users']) || empty($_REQUEST['delete_option'])) {
                return; // back to the list, or asks again
            }
            foreach (array_map('intval', (array) $_REQUEST['users']) as $id) {
                $choice = $_REQUEST['delete_option'];
                $to     = $_REQUEST['reassign_user'] ?? '';
                if (self::$choicePerAccount) {
                    $choice = is_array($choice) ? ($choice[$id] ?? null) : null;
                    $to     = is_array($to) ? ($to[$id] ?? '') : '';
                    if ($choice === 'reassign' && empty($to)) {
                        continue; // nobody chosen: this account stays
                    }
                }
                match ($choice) {
                    'delete'   => self::deleteUser($id),
                    'reassign' => self::deleteUser($id, $to),
                    default    => null,
                };
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    function add_action(string $hook, callable $callback, int $priority = 10, int $accepted = 1): bool
    {
        \HandoverWorld::$hooks[$hook][$priority][] = [$callback, $accepted];

        return true;
    }

    function current_user_can(string $capability): bool
    {
        return $capability === 'delete_users' && \HandoverWorld::$mayDelete;
    }

    /** @param array<string, mixed> $args */
    function wp_die(string $message, string $title = '', array $args = []): never
    {
        throw new \HandoverStopped($message, $args);
    }
}

namespace BCC\Trust\Core\Support {
    function user_can(int $userId, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($userId, \HandoverWorld::$admins, true);
    }
}
