<?php
/**
 * The two WordPress names PhotoBodyHydrator::resolvePhotoCaption() touches.
 *
 * Fixture: $GLOBALS['__bcc_caption_posts'], array<int, string|array{string,
 * string}>, post id => the stored post_content, or post_content and
 * post_excerpt. An id that is not listed has no post.
 *
 * Loaded from setUp() in a separate process, never at file level: a shared
 * get_post() would answer for other suites.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public function __construct(public int $ID = 0, public string $post_content = '', public string $post_excerpt = '')
            {
            }
        }
    }

    if (!function_exists('get_post')) {
        function get_post(int $postId): ?WP_Post
        {
            $stored = $GLOBALS['__bcc_caption_posts'][$postId] ?? null;

            return $stored === null ? null : new WP_Post($postId, ...(array) $stored);
        }
    }
}
