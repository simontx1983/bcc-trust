<?php
/**
 * Doubles for NotificationOpensItsSubjectTest: the two claim reads the bell
 * uses, and get_post(), get_post_status() and get_post_meta().
 *
 *   $GLOBALS['__ncl_claims'] = claim id => ['entity_type' => …, 'entity_id' => …]
 *   $GLOBALS['__ncl_pages']  = 'type:entity id' => list of page ids
 *   $GLOBALS['__ncl_posts']  = page id => ['name' => …, 'type' => …]
 *   $GLOBALS['__ncl_status'] = post id => status, 'publish' unless given
 *   $GLOBALS['__ncl_fail']   = the name of the claim read that fails
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class only.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        class WP_Post
        {
            public int $ID = 0;
            public string $post_name = '';
        }
    }
    if (!function_exists('get_post')) {
        function get_post(int $id): ?WP_Post
        {
            if (!isset($GLOBALS['__ncl_posts'][$id])) {
                return null;
            }
            $post            = new WP_Post();
            $post->ID        = $id;
            $post->post_name = $GLOBALS['__ncl_posts'][$id]['name'];

            return $post;
        }
    }
    if (!function_exists('get_post_status')) {
        function get_post_status(int $id): string
        {
            return $GLOBALS['__ncl_status'][$id] ?? 'publish';
        }
    }
    if (!function_exists('get_post_meta')) {
        function get_post_meta(int $id, string $key = '', bool $single = false): string
        {
            return $key === '_bcc_page_type' ? ($GLOBALS['__ncl_posts'][$id]['type'] ?? '') : '';
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(ClaimRepository::class, false)) {
        final class ClaimRepository
        {
            /** @return array{entity_type: string, entity_id: int}|null */
            public static function claimEntityStrict(int $claimId): ?array
            {
                self::failIfAsked(__FUNCTION__);

                return $GLOBALS['__ncl_claims'][$claimId] ?? null;
            }

            /** @return list<int> */
            public static function boundPagesFor(string $entityType, int $entityId): array
            {
                self::failIfAsked(__FUNCTION__);

                return $GLOBALS['__ncl_pages'][$entityType . ':' . $entityId] ?? [];
            }

            private static function failIfAsked(string $method): void
            {
                if (($GLOBALS['__ncl_fail'] ?? '') === $method) {
                    throw new RepositoryReadFailure(self::class, $method, 'test');
                }
            }
        }
    }
}
