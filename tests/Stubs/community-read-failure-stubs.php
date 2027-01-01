<?php
/**
 * The WordPress post reads GroupContextResolver makes, for
 * CommunityReadFailureTest. SUBPROCESS-ONLY, like the two files it loads.
 *
 * Every id is a published peepso-group.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/groups-discovery-cache-stubs.php';

    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public int $ID = 0;
            public string $post_type = 'peepso-group';
            public string $post_status = 'publish';
        }
    }
}

namespace BCC\Trust\Core\Services {
    function get_post(int $id): \WP_Post
    {
        $post     = new \WP_Post();
        $post->ID = $id;

        return $post;
    }

    function get_post_meta(int $id, string $key = '', bool $single = false): mixed
    {
        return $single ? '' : [];
    }

    function _prime_post_caches(array $ids, bool $updateTermCache = true, bool $updateMetaCache = true): void
    {
    }
}
