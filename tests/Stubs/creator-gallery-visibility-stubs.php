<?php
/**
 * Stubs for CreatorGalleryVisibilityTest ONLY: the WordPress reads
 * resolveCreatorPost() makes, and the two onchain readers behind it.
 *
 * ⚠ SUBPROCESS-ONLY, required from setUp(), after secret-page-list-stubs.php
 * (WP_Post, get_post() and the `$wpdb` double come from there).
 *
 * Fixture: $GLOBALS['__bcc_spl']['posts'], and
 * $GLOBALS['__bcc_gallery'] = ['types' => [pageId => string], 'reads' => list<int>].
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            unset($name);

            return $default;
        }
    }

    if (!function_exists('get_posts')) {
        /**
         * As in WordPress, an empty name asks for no name at all: any page fits.
         *
         * @param array<string, mixed> $args
         * @return list<int>
         */
        function get_posts(array $args = []): array
        {
            $ids = [];
            foreach ($GLOBALS['__bcc_spl']['posts'] ?? [] as $id => $post) {
                if (in_array($args['name'], [null, '', $post->post_name], true) && $post->post_type === $args['post_type'] && $post->post_status === $args['post_status']) {
                    $ids[] = (int) $id;
                }
            }

            return $ids;
        }
    }
}

namespace BCC\Trust\Core\REST {
    /** Shadows the global for this endpoint only. */
    function get_post_meta(int $postId, string $key, bool $single = false): mixed
    {
        unset($single);

        return $key === '_bcc_page_type' ? ($GLOBALS['__bcc_gallery']['types'][$postId] ?? '') : '';
    }
}

namespace BCC\Trust\Onchain\Services {
    final class CollectionService
    {
        /** @return array{items: list<object>, total: int, pages: int} */
        public static function getForProject(int $postId, int $page, int $perPage, string $sort, bool $fresh): array
        {
            unset($page, $perPage, $sort, $fresh);
            $GLOBALS['__bcc_gallery']['reads'][] = $postId;

            return [
                'items' => [(object) ['id' => 88, 'contract_address' => '0xabc', 'chain_slug' => 'ethereum', 'collection_name' => 'Example']],
                'total' => 1,
                'pages' => 1,
            ];
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class WalletRepository
    {
        /** @return list<object> */
        public static function getForProject(int $postId): array
        {
            unset($postId);

            return [];
        }
    }
}
