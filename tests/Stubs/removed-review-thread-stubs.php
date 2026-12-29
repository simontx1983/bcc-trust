<?php
/**
 * WordPress' post functions on the test database's own `wp_posts`, for
 * RemovedReviewThreadIntegrationTest and ReviewCardDeleteIntegrationTest ONLY
 * (they run in separate processes).
 *
 * As in WordPress: get_posts() with status 'any' leaves the trash out,
 * wp_trash_post() answers false for a post that is there already, and
 * wp_untrash_post() makes a draft unless a filter says otherwise.
 */

declare(strict_types=1);

if (!class_exists('WP_Post', false)) {
    final class WP_Post
    {
        public int $ID = 0;
        public int $post_author = 0;
        public string $post_type = '';
        public string $post_status = '';
        public string $post_content = '';
        public string $post_excerpt = '';
        public string $post_date = '';
    }
}

if (!function_exists('do_action')) {
    /** Recorded like in moderation-integration-stubs.php; run only when a suite asks for it. */
    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['__bcc_test_actions'][] = [$hook, $args];
        if (empty($GLOBALS['__rrt_run_hooks'])) {
            return;
        }
        $listeners = $GLOBALS['__rrt_hooks'][$hook] ?? [];
        ksort($listeners);
        foreach (array_merge(...array_values($listeners)) as [$callback, $count]) {
            $callback(...array_slice($args, 0, $count));
        }
    }
}

if (!function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__rrt_filters'][$hook][] = $callback;

        return true;
    }

    function remove_filter(string $hook, callable $callback, int $priority = 10): bool
    {
        $GLOBALS['__rrt_filters'][$hook] = array_values(array_filter(
            $GLOBALS['__rrt_filters'][$hook] ?? [],
            static fn (callable $known): bool => $known !== $callback
        ));

        return true;
    }
}

if (!function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__rrt_hooks'][$hook][$priority][] = [$callback, $args];

        return true;
    }
}

if (!function_exists('get_post')) {
    function get_post(int $id): ?WP_Post
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT ID, post_author, post_type, post_status, post_content, post_date FROM {$wpdb->posts} WHERE ID = %d", $id));
        if (!is_object($row)) {
            return null;
        }
        $post = new WP_Post();
        foreach (get_object_vars($row) as $key => $value) {
            $post->$key = is_int($post->$key) ? (int) $value : (string) $value;
        }

        return $post;
    }

    function get_post_status(int $id): string|false
    {
        return get_post($id)->post_status ?? false;
    }

    /** @param array<string, mixed> $args @return list<int> */
    function get_posts(array $args): array
    {
        global $wpdb;
        $meta = '';
        foreach ($args['meta_query'] as $key => $clause) {
            if ($key !== 'relation') {
                $meta .= $wpdb->prepare(" AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s)", $clause['key'], $clause['value']);
            }
        }
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status " . ($args['post_status'] === 'trash' ? '=' : '<>') . " 'trash' AND p.post_author = %d" . $meta . ' ORDER BY p.post_date DESC, p.ID DESC LIMIT %d',
            $args['post_type'],
            $args['author'],
            $args['posts_per_page']
        )));
        if (isset($GLOBALS['__rrt_after_lookup'])) {
            $then = $GLOBALS['__rrt_after_lookup'];
            unset($GLOBALS['__rrt_after_lookup']);
            $then();
        }

        return $ids;
    }

    /** @param array<string, mixed> $post */
    function wp_insert_post(array $post, bool $wpError = false): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->posts, $post + ['post_date' => current_time('mysql'), 'post_date_gmt' => current_time('mysql', true)]);

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $post */
    function wp_update_post(array $post, bool $wpError = false): int
    {
        global $wpdb;
        $id = (int) $post['ID'];
        unset($post['ID']);

        return $wpdb->update($wpdb->posts, $post, ['ID' => $id]) === false ? 0 : $id;
    }

    /** @param array<string, mixed> $value */
    function wp_slash(array $value): array
    {
        return $value;
    }

    function wp_trash_post(int $id): WP_Post|false|null
    {
        global $wpdb;
        $post = get_post($id);
        if ($post === null || $post->post_status === 'trash' || in_array($id, $GLOBALS['__rrt_no_trash'] ?? [], true)) {
            return $post === null ? null : false;
        }
        $wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => $id]);

        return $post;
    }

    function wp_untrash_post(int $id): WP_Post|false|null
    {
        global $wpdb;
        $post = get_post($id);
        if ($post === null || $post->post_status !== 'trash' || in_array($id, $GLOBALS['__rrt_no_untrash'] ?? [], true)) {
            return $post === null ? null : false;
        }
        $status = 'draft';
        foreach ($GLOBALS['__rrt_filters']['wp_untrash_post_status'] ?? [] as $callback) {
            $status = $callback($status, $id, 'publish');
        }
        $wpdb->update($wpdb->posts, ['post_status' => $status], ['ID' => $id]);

        return $post;
    }

    function delete_post_meta(int $postId, string $key): bool
    {
        global $wpdb;
        if (in_array($postId, $GLOBALS['__rrt_no_release'] ?? [], true)) {
            return false;
        }

        return (int) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $postId, $key)) > 0;
    }

    /** @param array<string, mixed> $args @return list<object> */
    function get_users(array $args): array
    {
        return array_map(
            static fn (int $id): object => (object) ['ID' => $id, 'display_name' => 'Member ' . $id, 'user_login' => 'member' . $id],
            array_values($args['include'] ?? [])
        );
    }

    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        return $key === 'bcc_handle' ? 'member' . $userId : '';
    }
}

require_once __DIR__ . '/moderation-integration-stubs.php';
