<?php

/**
 * DeletedMemberWatchDetailsIntegrationTest: accounts from the real users
 * table, and actions that run in the order of their priority. Load only in a
 * separate process.
 */

declare(strict_types=1);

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
        $GLOBALS['__watch_details_hooks'][$hook][$priority][] = $callback;

        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = $GLOBALS['__watch_details_hooks'][$hook] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as $callback) {
                $callback(...$args);
            }
        }
    }
}
