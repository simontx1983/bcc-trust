<?php

/**
 * MemberErasureIntegrationTest: WordPress's users, from the real tables, and
 * its deletion with the two events around it. Load only in a separate
 * process.
 */

declare(strict_types=1);

namespace {
    // bcc-core's MemberFolders asks the database only through a real wpdb.
    if (!class_exists('wpdb', false)) {
        class_alias(\BCC\Trust\Tests\Integration\MysqliWpdb::class, 'wpdb');
    }

    if (!class_exists('WP_User')) {
        final class WP_User
        {
            public int $ID = 0;
            public string $user_login = '';
            public string $user_nicename = '';
        }
    }

    // bcc-core only believes "no such member" from WordPress's own class.
    if (!class_exists('wpdb', false)) {
        class_alias($GLOBALS['wpdb']::class, 'wpdb');
    }

    function wp_delete_post(int $postId, bool $force = false): bool
    {
        global $wpdb;

        return (bool) $wpdb->delete($wpdb->posts, ['ID' => $postId]);
    }

    function get_userdata(int $userId): \WP_User|false
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT ID, user_login FROM {$wpdb->users} WHERE ID = %d", $userId));
        if (!is_object($row)) {
            return false;
        }
        $user             = new \WP_User();
        $user->ID         = (int) $row->ID;
        $user->user_login = (string) $row->user_login;

        return $user;
    }

    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $userId, $key));

        return $single ? (string) $value : ($value === null ? [] : [$value]);
    }

    function user_can(int|\WP_User $user, string $capability): bool
    {
        return false;
    }

    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['__bcc_current_user'] ?? 0);
    }

    function rest_url(string $path): string
    {
        return $path;
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__erasure_hooks'][$hook][$priority][] = $callback;

        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = $GLOBALS['__erasure_hooks'][$hook] ?? [];
        ksort($byPriority);
        foreach (array_merge([], ...$byPriority) as $callback) {
            $callback(...$args);
        }
    }

    /** As WordPress: its own tables between the two events, and "true". */
    function wp_delete_user(int $userId): bool
    {
        global $wpdb;
        do_action('delete_user', $userId);
        $wpdb->delete($wpdb->usermeta, ['user_id' => $userId]);
        $wpdb->delete($wpdb->users, ['ID' => $userId]);
        do_action('deleted_user', $userId);

        return true;
    }
}
