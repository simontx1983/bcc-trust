<?php
/**
 * Doubles for AnnouncementFeedCardTest: the WordPress reads
 * FeedHydrationPipeline makes for an announcement's card. The pipeline calls
 * them unqualified, so PHP resolves them in its own namespace first.
 *
 * ⚠ Required from setUp() of a #[RunTestsInSeparateProcesses] class only.
 *
 * Fixture ($GLOBALS['__bcc_afc']):
 *   posts  => array<int, WP_Post>
 *   meta   => array<int, array<string, string>>
 *   primed => list<list<int>>  the ids of each batched post read
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public int $ID = 0;
            public string $post_type = '';
            public string $post_status = '';
            public string $post_name = '';
            public string $post_title = '';
            public string $post_excerpt = '';
            public string $post_content = '';
            public string $post_date_gmt = '';
            public int $post_parent = 0;
            public int $post_author = 0;
        }
    }
}

namespace BCC\Trust\Core\Services\Feed {
    if (!function_exists(__NAMESPACE__ . '\\get_post')) {
        function get_post(int $id): ?\WP_Post
        {
            return $GLOBALS['__bcc_afc']['posts'][$id] ?? null;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        function get_post_meta(int $postId, string $key, bool $single = false): string
        {
            return $GLOBALS['__bcc_afc']['meta'][$postId][$key] ?? '';
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\_prime_post_caches')) {
        /** @param list<int> $ids */
        function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
        {
            $GLOBALS['__bcc_afc']['primed'][] = $ids;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\update_meta_cache')) {
        /** @param list<int> $ids */
        function update_meta_cache(string $type, array $ids): void
        {
        }
    }
}
