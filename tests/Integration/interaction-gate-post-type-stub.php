<?php

/**
 * MyGroupsFeedIntegrationTest: a post's type, read from the real row, for the
 * gate the reaction routes ask. Load only in a separate process.
 */

declare(strict_types=1);

if (!function_exists('get_post_type')) {
    /** @return string|false */
    function get_post_type($post = null)
    {
        global $wpdb;
        $type = $wpdb->get_var($wpdb->prepare("SELECT post_type FROM {$wpdb->posts} WHERE ID = %d", (int) $post));

        return is_string($type) ? $type : false;
    }
}
