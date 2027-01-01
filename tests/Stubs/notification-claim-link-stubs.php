<?php
/**
 * Doubles for NotificationOpensItsSubjectTest: the two claim reads the bell
 * uses, get_post(), get_post_status() and get_post_meta(), and the Plugin
 * with the real GroupsService over a group resolver answering from the
 * fixture. The groups themselves: notification-join-request-link-stubs.php.
 *
 *   $GLOBALS['__ncl_claims'] = claim id => ['entity_type' => …, 'entity_id' => …]
 *   $GLOBALS['__ncl_pages']  = 'type:entity id' => list of page ids
 *   $GLOBALS['__ncl_posts']  = page id => ['name' => …, 'type' => …], and for an
 *                              announcement 'post_type' and 'parent'
 *   $GLOBALS['__ncl_primed'] = the id lists _prime_post_caches() was asked for
 *   $GLOBALS['__ncl_privacy'] = group id => stored privacy, 0 unless given;
 *                              null = it could not be read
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
            public int $post_author = 0;
            public string $post_type = '';
            public string $post_status = '';
            public int $post_parent = 0;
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

            $post->post_type   = $GLOBALS['__ncl_posts'][$id]['post_type'] ?? 'peepso-page';
            $post->post_status = get_post_status($id);
            $post->post_parent = $GLOBALS['__ncl_posts'][$id]['parent'] ?? 0;

            return $post;
        }
    }
    if (!function_exists('_prime_post_caches')) {
        /** @param list<int> $ids */
        function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
        {
            $GLOBALS['__ncl_primed'][] = $ids;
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

namespace BCC\Trust\Core\Services {
    use BCC\Trust\Core\ValueObjects\GroupContext;
    use BCC\Trust\Core\ValueObjects\GroupType;
    use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;

    if (!class_exists(GroupContextResolver::class, false)) {
        final class GroupContextResolver
        {
            /** Null for a group that is gone or not published, as the real one. */
            public function forGroup(int $groupId): ?GroupContext
            {
                if (!isset($GLOBALS['__njr_groups'][$groupId]) || get_post_status($groupId) !== 'publish') {
                    return null;
                }
                $privacy = $GLOBALS['__ncl_privacy'] ?? [];

                return new GroupContext(
                    $groupId,
                    GroupType::Nft,
                    PeepSoPrivacy::fromStoredValue(array_key_exists($groupId, $privacy) ? $privacy[$groupId] : 0),
                    false,
                    null,
                    null,
                    null
                );
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            public static function instance(): self
            {
                return new self();
            }

            public function groupContextResolver(): Services\GroupContextResolver
            {
                return new Services\GroupContextResolver();
            }

            public function groupsService(): Services\GroupsService
            {
                $scores = (new \ReflectionClass(Repositories\ReputationRepository::class))->newInstanceWithoutConstructor();

                return new Services\GroupsService($scores, $this->groupContextResolver());
            }
        }
    }
}
