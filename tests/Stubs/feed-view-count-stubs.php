<?php
/**
 * The ONE double FeedViewCountHydrationTest adds: the reach repository.
 *
 * ⭐ Everything else is borrowed. The stage's group gate is
 * `unreadableGroupExternalIds()`, which the comment-count gate also uses, so
 * this suite requires `feed-comment-gating-stubs.php` as well and takes its
 * `PeepSoGroupRepository` double and its `$GLOBALS['__bcc_gate_fixture']`
 * from there rather than declaring a second one. `CommentService` is REAL in
 * both, so `READ_ALLOWED_STATUSES` is the production list.
 *
 * ⚠ The guard passes `false`. The default autoloads the real repository and
 * then skips the double, so the suite would quietly reach `$wpdb`.
 *
 * Fixture ($GLOBALS['__bcc_views']):
 *   enabled => bool                 the switch `bcc_post_views_enabled`; absent
 *                                   = the option is not there, which is OFF
 *   views  => array<int, int>|null  act_id => total views; NULL = the read
 *                                   could not answer (what the real method
 *                                   returns on a failure or past its cap)
 *   calls  => list<list<int>>       one entry per viewsForPosts() call, so a
 *                                   test can assert ONE batched read
 */

declare(strict_types=1);

namespace {
    // Global: the bootstrap's own shim in BCC\Trust\Core\Services asks this one.
    if (!\function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            return $name === 'bcc_post_views_enabled' ? ($GLOBALS['__bcc_views']['enabled'] ?? $default) : $default;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!\class_exists(__NAMESPACE__ . '\\PostReachRepository', false)) {
        final class PostReachRepository
        {
            /** The real cap, so a test cannot pass against a kinder one. */
            public const MAX_BATCH_POSTS = 200;

            /**
             * ⚠ `?array` like the real reader: null is "could not answer",
             * never "no views". A double that returned `[]` for a failure
             * would make the fail-closed branch untestable.
             *
             * @param  list<int> $actIds
             * @return array<int, int>|null
             */
            public static function viewsForPosts(array $actIds): ?array
            {
                $GLOBALS['__bcc_views']['calls'][] = $actIds;

                $views = $GLOBALS['__bcc_views']['views'] ?? [];
                if ($views === null) {
                    return null;
                }

                $out = [];
                foreach ($actIds as $id) {
                    if (isset($views[$id])) {
                        $out[(int) $id] = (int) $views[$id];
                    }
                }

                return $out;
            }
        }
    }
}
