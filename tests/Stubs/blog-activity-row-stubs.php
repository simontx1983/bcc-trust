<?php
/**
 * BlogKeepsActivityRowIntegrationTest ONLY: a small hook registry, so the
 * real listeners run, plus the few WordPress functions the shared stubs lack.
 *
 * ⚠ Loaded from setUp() of a suite that runs in separate processes, and
 * BEFORE the feed and Blog-tab stubs: their `do_action` only records, and the
 * first definition wins.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('add_action')) {
        function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
        {
            $GLOBALS['__bcc_listeners'][$hook][$priority][] = [$callback, $acceptedArgs];

            return true;
        }
    }

    // bcc-core puts one on PeepSo's length limit around a comment write. The
    // PeepSo double cuts nothing, so nothing has to run.
    if (!function_exists('add_filter')) {
        function add_filter(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): bool
        {
            return true;
        }
    }

    if (!function_exists('remove_filter')) {
        function remove_filter(string $hook, mixed $callback, int $priority = 10): bool
        {
            return true;
        }
    }

    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
            $GLOBALS['__bcc_actions'][] = [$hook, ...$args];

            $listeners = $GLOBALS['__bcc_listeners'][$hook] ?? [];
            ksort($listeners);
            foreach ($listeners as $group) {
                foreach ($group as [$callback, $accepted]) {
                    $callback(...array_slice($args, 0, $accepted));
                }
            }
        }
    }

    if (!function_exists('get_post_type')) {
        function get_post_type($post = null)
        {
            $row = get_post(is_object($post) ? $post->ID : $post);

            return $row === null ? false : $row->post_type;
        }
    }

    if (!function_exists('get_post_status')) {
        function get_post_status($post = null)
        {
            $row = get_post(is_object($post) ? $post->ID : $post);

            return $row === null ? false : $row->post_status;
        }
    }

    /**
     * WordPress's order: `before_delete_post` first, then the meta and the
     * row. No status transition fires on a permanent deletion.
     */
    if (!function_exists('wp_delete_post')) {
        function wp_delete_post(int $postId, bool $force = false)
        {
            $post = get_post($postId);
            if ($post === null) {
                return false;
            }

            do_action('before_delete_post', $postId, $post);

            $wpdb = $GLOBALS['wpdb'];
            $wpdb->delete($wpdb->postmeta, ['post_id' => $postId], ['%d']);

            return $wpdb->delete($wpdb->posts, ['ID' => $postId], ['%d']) ? $post : false;
        }
    }

    require_once __DIR__ . '/page-posts-stubs.php';
    require_once dirname(__DIR__) . '/Integration/blog-tab-visibility-integration-stubs.php';
}
