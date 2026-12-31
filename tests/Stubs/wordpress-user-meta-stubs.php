<?php
/**
 * A WordPress user + user-meta double that behaves as core does where it
 * matters for the has-a-password record, as checked against WordPress core:
 *
 *   - wp_insert_user() for a NEW user fires `wp_set_password` BEFORE it saves
 *     `meta_input`, and saves it with add_user_meta() (one more row), not
 *     update_user_meta();
 *   - update_user_meta() without a previous value rewrites EVERY row of the
 *     key, and adds one when there is none;
 *   - get_user_meta($id, $key, false) lists every row in order; true gives
 *     the first.
 *
 * State: $GLOBALS['__bcc_um'] = ['rows' => [userId => [key => [values…]]],
 * 'hooks' => [name => [callable…]], 'next' => int].
 */

declare(strict_types=1);

namespace BCC\Core\DB {
    // Creating an account with a real address takes that address's lock.
    if (!class_exists(AdvisoryLock::class, false)) {
        final class AdvisoryLock
        {
            public static function acquire(string $key, int $timeout = 0): bool
            {
                return true;
            }

            public static function release(string $key): void
            {
            }
        }
    }
}

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__ . '/');
    }
    $GLOBALS['__bcc_um'] = $GLOBALS['__bcc_um'] ?? ['rows' => [], 'hooks' => [], 'next' => 100, 'users' => []];

    if (!class_exists('WP_Error', false)) {
        class WP_Error
        {
            public function __construct(public string $code = '', public string $message = '')
            {
            }
        }
    }
    if (!class_exists('WP_User', false)) {
        class WP_User
        {
            public string $user_email = '';
            public function __construct(public int $ID = 0)
            {
            }
        }
    }
    if (!function_exists('is_email')) {
        function is_email(string $email): string|false
        {
            return str_contains($email, '@') ? $email : false;
        }
    }
    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing): bool
        {
            return $thing instanceof WP_Error;
        }
    }
    if (!function_exists('add_action')) {
        function add_action(string $name, callable $fn, int $priority = 10, int $args = 1): void
        {
            $GLOBALS['__bcc_um']['hooks'][$name][] = $fn;
        }
    }
    if (!function_exists('do_action')) {
        function do_action(string $name, ...$args): void
        {
            foreach ($GLOBALS['__bcc_um']['hooks'][$name] ?? [] as $fn) {
                $fn(...$args);
            }
        }
    }
    if (!function_exists('add_user_meta')) {
        function add_user_meta(int $userId, string $key, $value, bool $unique = false)
        {
            if ($unique && isset($GLOBALS['__bcc_um']['rows'][$userId][$key])) {
                return false;
            }
            $GLOBALS['__bcc_um']['rows'][$userId][$key][] = $value;

            return 1;
        }
    }
    if (!function_exists('update_user_meta')) {
        function update_user_meta(int $userId, string $key, $value)
        {
            $rows = $GLOBALS['__bcc_um']['rows'][$userId][$key] ?? [];
            if ($rows === []) {
                return add_user_meta($userId, $key, $value);
            }
            $GLOBALS['__bcc_um']['rows'][$userId][$key] = array_fill(0, count($rows), $value);

            return true;
        }
    }
    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            $rows = $GLOBALS['__bcc_um']['rows'][$userId][$key] ?? [];
            if ($single) {
                return $rows[0] ?? '';
            }

            return $rows;
        }
    }
    if (!function_exists('get_userdata')) {
        function get_userdata(int $userId)
        {
            $u = $GLOBALS['__bcc_um']['users'][$userId] ?? null;
            if ($u === null) {
                return false;
            }
            $user             = new WP_User($userId);
            $user->user_email = (string) $u['email'];

            return $user;
        }
    }
    if (!function_exists('wp_insert_user')) {
        function wp_insert_user(array $data)
        {
            if (!empty($GLOBALS['__bcc_um']['throw'])) {
                throw new \RuntimeException('insert failed');
            }
            $id = ++$GLOBALS['__bcc_um']['next'];
            $GLOBALS['__bcc_um']['users'][$id] = ['email' => (string) ($data['user_email'] ?? '')];
            // New user: core fires wp_set_password BEFORE saving meta_input…
            do_action('wp_set_password', (string) ($data['user_pass'] ?? ''), $id, new WP_User($id));
            // …and saves meta_input with add_user_meta().
            foreach ((array) ($data['meta_input'] ?? []) as $k => $v) {
                add_user_meta($id, (string) $k, $v);
            }

            return $id;
        }
    }
    if (!function_exists('wp_set_password')) {
        /** A later password change: core fires the hook and rewrites through the hook's update_user_meta. */
        function wp_set_password(string $password, int $userId): void
        {
            do_action('wp_set_password', $password, $userId, new WP_User($userId));
        }
    }
}
