<?php
/**
 * Doubles for the tests of a bell's link (NotificationPlaces): the two claim
 * reads, get_post(), get_post_status(), get_post_meta() and
 * _prime_post_caches(), and the Plugin with a group resolver answering from
 * the fixture. The communities: notification-join-request-link-stubs.php.
 *
 *   $GLOBALS['__ncl_claims'] = claim id => ['entity_type' => …, 'entity_id' => …]
 *   $GLOBALS['__ncl_pages']  = 'type:entity id' => list of page ids
 *   $GLOBALS['__ncl_posts']  = page id => ['name' => …, 'type' => …, 'title' => …],
 *                              and for an announcement 'post_type' and 'parent'
 *   $GLOBALS['__ncl_privacy'] = group id => stored privacy, 0 unless given;
 *                              null = it could not be read
 *   $GLOBALS['__ncl_kinds']  = group id => GroupType, Nft unless given
 *   $GLOBALS['__ncl_reads']  = list of [what, ids]: one entry per read of a list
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
            public string $post_title = '';
            public int $post_author = 0;
            public string $post_type = '';
            public string $post_status = '';
            public int $post_parent = 0;
        }
    }
    if (!function_exists('get_post')) {
        function get_post(int $id): ?WP_Post
        {
            $page  = $GLOBALS['__ncl_posts'][$id] ?? null;
            $group = $GLOBALS['__njr_groups'][$id] ?? null;
            if ($page === null && $group === null) {
                return null;
            }
            $post             = new WP_Post();
            $post->ID         = $id;
            $post->post_name  = $page['name'] ?? $group->post_name;
            $post->post_title = $page['title'] ?? '';

            $post->post_type   = $page['post_type'] ?? 'peepso-page';
            $post->post_status = get_post_status($id);
            $post->post_parent = $page['parent'] ?? 0;

            return $post;
        }
    }
    if (!function_exists('get_post_status')) {
        function get_post_status(int $id): string
        {
            return $GLOBALS['__ncl_status'][$id] ?? 'publish';
        }
    }
    if (!function_exists('_prime_post_caches')) {
        /** @param list<int> $ids */
        function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
        {
            $GLOBALS['__ncl_reads'][] = ['posts', $ids];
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
                $GLOBALS['__ncl_reads'][] = ['claim', [$claimId]];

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
            /**
             * Without a group that is gone or not published, as the real one.
             *
             * @param list<int> $groupIds
             * @return array<int, GroupContext>
             */
            public function forManyGroups(array $groupIds): array
            {
                $GLOBALS['__ncl_reads'][] = ['groups', $groupIds];
                $out = [];
                foreach ($groupIds as $groupId) {
                    $context = self::contextOf($groupId);
                    if ($context !== null) {
                        $out[$groupId] = $context;
                    }
                }

                return $out;
            }

            private static function contextOf(int $groupId): ?GroupContext
            {
                if (!isset($GLOBALS['__njr_groups'][$groupId]) || get_post_status($groupId) !== 'publish') {
                    return null;
                }
                $privacy = $GLOBALS['__ncl_privacy'] ?? [];

                return new GroupContext(
                    $groupId,
                    $GLOBALS['__ncl_kinds'][$groupId] ?? GroupType::Nft,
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
        }
    }
}
