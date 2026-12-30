<?php

declare(strict_types=1);

/**
 * WordPress' hooks and WP-Cron for VouchGrowthIntegrationTest, kept in
 * $GLOBALS so a test can fire what the plugin has hooked up. Loaded only from
 * that suite, which runs every test in its own process.
 */

namespace {
    $GLOBALS['bcc_vg'] = ['hooks' => [], 'jobs' => [], 'posts' => []];

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['bcc_vg']['hooks'][$hook][$priority][] = [$callback, $args];

        return true;
    }

    function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = $GLOBALS['bcc_vg']['hooks'][$hook] ?? [];
        ksort($byPriority);
        foreach (array_merge(...array_values($byPriority)) as [$callback, $count]) {
            $callback(...array_slice($args, 0, $count));
        }
    }

    /** @param list<mixed> $args */
    function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        return in_array([$hook, $args], $GLOBALS['bcc_vg']['jobs'], true) ? 1 : false;
    }

    /** @return list<string> */
    function get_user_meta(int $userId, string $key): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $userId, $key));
    }

    /** Ending the member's sessions is not under test. */
    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        return true;
    }

    function delete_user_meta(int $userId, string $key, mixed $value = ''): bool
    {
        return true;
    }

    /** The plugin's repeating jobs are not under test. */
    function wp_schedule_event(int $time, string $recurrence, string $hook): bool
    {
        return true;
    }

    function wp_clear_scheduled_hook(string $hook): int
    {
        return 0;
    }
}

namespace BCC\Trust\Core\Services {
    /** @param list<mixed> $args */
    function wp_schedule_single_event(int $time, string $hook, array $args = []): bool
    {
        $GLOBALS['bcc_vg']['jobs'][] = [$hook, $args];

        return true;
    }

    /** Every page is old enough for Elite, and past the first weeks. */
    function get_post_field(string $field, mixed $post = null): string
    {
        return '2025-01-01 00:00:00';
    }

    function get_userdata(int $userId): object
    {
        return (object) ['ID' => $userId, 'user_registered' => '2025-01-01 00:00:00'];
    }
}
