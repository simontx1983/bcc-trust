<?php

declare(strict_types=1);

/**
 * get_users() in the one shape OAuthIdentity::holders() uses: meta_key +
 * meta_value, ordered by ID, capped. Required from setUp(), never at file scope.
 */
if (!function_exists('get_users')) {
    /**
     * @param array<string, mixed> $args
     * @return list<int>
     */
    function get_users(array $args = []): array
    {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s ORDER BY user_id ASC LIMIT %d",
            (string) ($args['meta_key'] ?? ''),
            (string) ($args['meta_value'] ?? ''),
            (int) ($args['number'] ?? 100)
        )));
    }
}
