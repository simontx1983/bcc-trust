<?php
/**
 * ArticleTextPicturesIntegrationTest ONLY: the WordPress functions an article's
 * edit and deletion go through, over the REAL harness tables, plus a small hook
 * registry so the real listeners run in WordPress's order.
 *
 * ⚠ Loaded from setUp() of a suite that runs in separate processes; the first
 * definition of a function wins.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post')) {
        class WP_Post
        {
            public int $ID = 0;
            public int $post_author = 0;
            public int $post_parent = 0;
            public string $post_type = '';
            public string $post_status = '';
            public string $post_title = '';
            public string $post_excerpt = '';
            public string $post_content = '';
            public string $post_name = '';
            public string $post_date_gmt = '';
        }
    }

    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['__bcc_current_user'] ?? 0);
    }

    // ── Hooks ────────────────────────────────────────────────────────────

    function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['__bcc_listeners'][$hook][$priority][] = [$callback, $acceptedArgs];

        return true;
    }

    function do_action(string $hook, ...$args): void
    {
        $GLOBALS['__bcc_actions'][] = $hook;
        $GLOBALS['__bcc_running'][] = $hook;
        $listeners = $GLOBALS['__bcc_listeners'][$hook] ?? [];
        ksort($listeners);
        foreach ($listeners as $group) {
            foreach ($group as [$callback, $accepted]) {
                $callback(...array_slice($args, 0, $accepted));
            }
        }
        array_pop($GLOBALS['__bcc_running']);
    }

    function doing_action(?string $hook = null): bool
    {
        return in_array($hook, $GLOBALS['__bcc_running'] ?? [], true);
    }

    // ── Posts: always the real row ───────────────────────────────────────

    function get_post($post = null)
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = $wpdb->get_row($wpdb->prepare(
            "SELECT ID, post_author, post_parent, post_type, post_status, post_title,
                    post_excerpt, post_content, post_name, post_date_gmt
               FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
            is_object($post) ? $post->ID : (int) $post
        ));
        if ($row === null) {
            return null;
        }
        $out = new WP_Post();
        foreach (get_object_vars($row) as $key => $value) {
            $out->$key = in_array($key, ['ID', 'post_author', 'post_parent'], true) ? (int) $value : (string) $value;
        }

        return $out;
    }

    function get_post_field(string $field, $post)
    {
        return get_post($post)->$field ?? '';
    }

    function get_post_type($post = null)
    {
        return get_post($post)->post_type ?? false;
    }

    /** Writes the fields it is given and fires the transition, as WordPress does. */
    function wp_update_post($postarr = [], $wpError = false)
    {
        $wpdb   = $GLOBALS['wpdb'];
        $before = get_post($postarr['ID'] ?? 0);
        if ($before === null) {
            return 0;
        }
        // As wp_insert_post() does with everything it is given.
        $fields = wp_unslash($postarr);
        unset($fields['ID']);
        if ($wpdb->update($wpdb->posts, $fields, ['ID' => $before->ID]) === false) {
            return $wpError ? new WP_Error('db_update_error', 'Could not update post in the database.') : 0;
        }
        $after = get_post($before->ID);
        do_action('transition_post_status', $after->post_status, $before->post_status, $after);

        return $before->ID;
    }

    /** @return int|WP_Error */
    function wp_insert_post($postarr = [], $wpError = false)
    {
        $wpdb = $GLOBALS['wpdb'];

        return $wpdb->insert($wpdb->posts, wp_unslash($postarr)) === false ? 0 : (int) $wpdb->insert_id;
    }

    function wp_trash_post(int $postId)
    {
        wp_update_post(['ID' => $postId, 'post_status' => 'trash']);

        return get_post($postId) ?? false;
    }

    /** WordPress's order: `before_delete_post` first, then the meta and the row. */
    function wp_delete_post(int $postId, bool $force = false)
    {
        $post = get_post($postId);
        if ($post === null) {
            return false;
        }
        do_action('before_delete_post', $postId, $post);
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->delete($wpdb->postmeta, ['post_id' => $postId]);

        return $wpdb->delete($wpdb->posts, ['ID' => $postId]) ? $post : false;
    }

    function wp_delete_attachment(int $id, bool $force = false)
    {
        $GLOBALS['__bcc_deleted_attachments'][] = $id;

        return wp_delete_post($id, $force);
    }

    // ── Meta: always the real row ────────────────────────────────────────

    function delete_post_meta(int $postId, string $key, $value = ''): bool
    {
        $wpdb = $GLOBALS['wpdb'];

        return $wpdb->delete($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => $key]) !== false;
    }

    function get_attached_file(int $id)
    {
        $file = (string) get_post_meta($id, '_wp_attached_file', true);

        return $file === '' ? false : '/var/www/uploads/' . $file;
    }

    function get_post_thumbnail_id($post = null)
    {
        return (int) get_post_meta(is_object($post) ? $post->ID : (int) $post, '_thumbnail_id', true);
    }

    function set_post_thumbnail(int $postId, int $attachmentId): bool
    {
        return update_post_meta($postId, '_thumbnail_id', (string) $attachmentId);
    }

    function delete_post_thumbnail(int $postId): bool
    {
        return delete_post_meta($postId, '_thumbnail_id');
    }

    function wp_slash($value)
    {
        return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
    }

    function wp_unslash($value)
    {
        return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
    }

    function wp_kses_post(string $text): string
    {
        return $text;
    }
}

namespace BCC\Trust\Core\Services {
    /** WordPress's update_post_meta() unslashes the value; the harness's does not. */
    function update_post_meta(int $postId, string $key, $value): bool
    {
        return \update_post_meta($postId, $key, \wp_unslash($value));
    }
}
