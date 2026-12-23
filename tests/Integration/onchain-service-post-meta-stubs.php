<?php
/**
 * WordPress's post-meta slash handling and clean_post_cache() for services in
 * BCC\Trust\Onchain\Services, over the bootstrap's post-meta shims, which write
 * the real `wp_postmeta` table. Shared by the title-sync and the NFT community
 * name suites: they run in one process, so there can be only one definition.
 *
 * Cleared caches are recorded in $GLOBALS['__onchain_posts_cleaned'].
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

// Real WordPress strips one level of slashes on the way into post meta.
if (!function_exists(__NAMESPACE__ . '\wp_slash')) {
    function wp_slash(string $value): string
    {
        return addslashes($value);
    }
}
if (!function_exists(__NAMESPACE__ . '\update_post_meta')) {
    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        return \update_post_meta($postId, $key, is_string($value) ? stripslashes($value) : $value);
    }
}
if (!function_exists(__NAMESPACE__ . '\delete_post_meta')) {
    function delete_post_meta(int $postId, string $key): bool
    {
        global $wpdb;

        return (bool) $wpdb->delete($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => $key]);
    }
}
if (!function_exists(__NAMESPACE__ . '\clean_post_cache')) {
    function clean_post_cache(int $postId): void
    {
        $GLOBALS['__onchain_posts_cleaned'][] = $postId;
    }
}
