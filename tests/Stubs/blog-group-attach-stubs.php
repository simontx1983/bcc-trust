<?php
/**
 * Stubs for BlogGroupAttachFailureTest: PostsService::createBlog() and
 * updateBlog() publishing a blog into a group, with bcc-core's
 * PeepSoStatusWriter::attachToGroup() answering true, false, or nothing at
 * all (a bcc-core from before it returned bool).
 *
 * Subprocess-only. Loaded BEFORE public-all-stubs.php on purpose: its
 * get_post / get_post_meta in BCC\Trust\Core\Services are guarded, so the
 * ones below win, and they serve BOTH the group fixture (so the REAL group
 * gate runs, exactly as in WriterVisibilityParityTest) and the blog posts
 * under test.
 *
 * World:
 *   $GLOBALS['__bcc_puball_fixture']  groups + membership (public-all-stubs.php)
 *   $GLOBALS['__bcc_blog_posts']      id => WP_Post
 *   $GLOBALS['__bcc_blog_meta']       id => key => value
 *   $GLOBALS['__bcc_attach_answer']   what attachToGroup() returns: true, false or null
 *   $GLOBALS['__bcc_hook_outcome']    what the transition hook (attachParkedBlogGroup,
 *                                     exercised for real by the integration suite)
 *                                     leaves after an updateBlog() publish:
 *                                       'attached'   (default) published, marker set
 *                                                    from the sidecar, sidecar removed;
 *                                       'reverted'   back to draft;
 *                                       'unattached' the attach failed AND the revert
 *                                                    failed: published, no marker,
 *                                                    sidecar kept
 *   $GLOBALS['__bcc_revert_fails']    wp_update_post() to draft fails
 *   $GLOBALS['__bcc_meta_write_fails'] keys whose update_post_meta() fails
 * Recorders: __bcc_attach_calls, __bcc_post_updates, __bcc_actions, __bcc_logs,
 *   __bcc_repair_calls ([post id, reverting flag set?] per OrphanedPostRepair::afterFailedRevert()).
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public int $ID = 0;
            public string $post_type = 'peepso-group';
            public string $post_title = '';
            public string $post_status = 'publish';
            public string $post_author = '0';
            public string $post_excerpt = '';
            public string $post_content = '';
        }
    }

    if (!function_exists('wp_slash')) {
        function wp_slash($value)
        {
            return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
        }
    }

    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing): bool
        {
            return $thing instanceof \WP_Error;
        }
    }

    if (!defined('BCC_TRUST_RATE_LIMIT_STATUS_POST')) {
        define('BCC_TRUST_RATE_LIMIT_STATUS_POST', 5);
    }
    if (!defined('BCC_TRUST_RATE_WINDOW_STATUS_POST')) {
        define('BCC_TRUST_RATE_WINDOW_STATUS_POST', 120);
    }
}

namespace BCC\Trust\Core\Services {
    if (!function_exists('BCC\\Trust\\Core\\Services\\get_post')) {
        function get_post($post = null)
        {
            $id = is_object($post) ? (int) ($post->ID ?? 0) : (int) $post;
            if (isset($GLOBALS['__bcc_blog_posts'][$id])) {
                return $GLOBALS['__bcc_blog_posts'][$id];
            }
            $group = $GLOBALS['__bcc_puball_fixture']['groups'][$id] ?? null;
            if ($group === null) {
                return null;
            }
            $out            = new \WP_Post();
            $out->ID        = $id;
            $out->post_type = (string) ($group['post_type'] ?? 'peepso-group');

            return $out;
        }
    }

    if (!function_exists('BCC\\Trust\\Core\\Services\\get_post_meta')) {
        function get_post_meta($id, $key = '', $single = false)
        {
            if (isset($GLOBALS['__bcc_blog_posts'][(int) $id])) {
                return $GLOBALS['__bcc_blog_meta'][(int) $id][(string) $key] ?? '';
            }

            return \bcc_puball_meta((int) $id, (string) $key);
        }
    }

    if (!function_exists('BCC\\Trust\\Core\\Services\\update_post_meta')) {
        function update_post_meta($id, $key, $value, $prev = ''): bool
        {
            if (in_array((string) $key, $GLOBALS['__bcc_meta_write_fails'] ?? [], true)) {
                return false;
            }
            $GLOBALS['__bcc_blog_meta'][(int) $id][(string) $key] = (string) $value;

            return true;
        }
    }

    if (!function_exists('BCC\\Trust\\Core\\Services\\delete_post_meta')) {
        function delete_post_meta($id, $key, $value = ''): bool
        {
            unset($GLOBALS['__bcc_blog_meta'][(int) $id][(string) $key]);

            return true;
        }
    }

    if (!function_exists('BCC\\Trust\\Core\\Services\\do_action')) {
        function do_action($hook, ...$args): void
        {
            $GLOBALS['__bcc_actions'][] = (string) $hook;
        }
    }

    /**
     * Writes the status, and on a publish stands in for what the transition
     * hook leaves behind (`__bcc_hook_outcome`, see the header).
     */
    if (!function_exists('BCC\\Trust\\Core\\Services\\wp_update_post')) {
        function wp_update_post($postarr = [], $wpError = false, $fireAfterHooks = true)
        {
            $GLOBALS['__bcc_post_updates'][] = ['postarr' => $postarr, 'wp_error' => $wpError];

            $id     = (int) ($postarr['ID'] ?? 0);
            $status = $postarr['post_status'] ?? null;
            if ($id <= 0 || !isset($GLOBALS['__bcc_blog_posts'][$id])) {
                return 0;
            }
            if ($status === 'draft' && !empty($GLOBALS['__bcc_revert_fails'])) {
                return 0;
            }
            if (is_string($status)) {
                $GLOBALS['__bcc_blog_posts'][$id]->post_status = $status;
                if ($status === 'publish') {
                    $outcome = $GLOBALS['__bcc_hook_outcome'] ?? 'attached';
                    $meta    = &$GLOBALS['__bcc_blog_meta'][$id];
                    if ($outcome === 'reverted') {
                        $GLOBALS['__bcc_blog_posts'][$id]->post_status = 'draft';
                    } elseif ($outcome === 'attached' && isset($meta['_bcc_blog_pending_group_id'])) {
                        $meta['peepso_group_id'] = $meta['_bcc_blog_pending_group_id'];
                        unset($meta['_bcc_blog_pending_group_id'], $meta['_bcc_blog_pending_visibility']);
                    }
                    unset($meta);
                }
            }

            return $id;
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            private static ?Plugin $inst = null;
            private ?\BCC\Trust\Core\Services\GroupsService $gs = null;

            public static function instance(): self
            {
                return self::$inst ??= new self();
            }

            public function groupsService(): \BCC\Trust\Core\Services\GroupsService
            {
                return $this->gs ??= new \BCC\Trust\Core\Services\GroupsService(
                    new \BCC\Trust\Core\Repositories\ReputationRepository(),
                    new \BCC\Trust\Core\Services\GroupContextResolver()
                );
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(BlogChainTagRepository::class, false)) {
        final class BlogChainTagRepository
        {
            /** @param list<int> $chainIds */
            public function replace(int $postId, array $chainIds): void
            {
            }
        }
    }
}

namespace BCC\Core\Security {
    if (!class_exists(Throttle::class, false)) {
        class Throttle
        {
            public static function allow(string $key, int $limit, int $window, ?string $bucketKey = null): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        class Logger
        {
            /** @param array<string,mixed> $c */
            public static function info(string $m, array $c = []): void
            {
                $GLOBALS['__bcc_logs'][] = ['info', $m];
            }
            /** @param array<string,mixed> $c */
            public static function warning(string $m, array $c = []): void
            {
                $GLOBALS['__bcc_logs'][] = ['warning', $m];
            }
            /** @param array<string,mixed> $c */
            public static function error(string $m, array $c = []): void
            {
                // The context too, third: the failed-revert line's `repair` field.
                $GLOBALS['__bcc_logs'][] = ['error', $m, $c];
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoStatusWriter::class, false)) {
        class PeepSoStatusWriter
        {
            public const FAKE_POST_ID = 555;

            public static function createSelfBlogPost(
                int $authorId,
                string $excerpt,
                string $fullText,
                ?string $title,
                string $status
            ): int {
                $post              = new \WP_Post();
                $post->ID          = self::FAKE_POST_ID;
                $post->post_type   = 'peepso-post';
                $post->post_status = $status;
                $post->post_author = (string) $authorId;
                $GLOBALS['__bcc_blog_posts'][self::FAKE_POST_ID] = $post;

                return self::FAKE_POST_ID;
            }

            /**
             * No return type on purpose: a bcc-core from before the bool
             * return answers null, and `__bcc_attach_answer` = null is that.
             *
             * @return mixed
             */
            public static function attachToGroup(int $postId, int $groupId, string $visibility = 'members_only')
            {
                $GLOBALS['__bcc_attach_calls'][] = [$postId, $groupId, $visibility];

                return array_key_exists('__bcc_attach_answer', $GLOBALS) ? $GLOBALS['__bcc_attach_answer'] : true;
            }
        }
    }

    if (!class_exists(PeepSoAddPostGuard::class, false)) {
        class PeepSoAddPostGuard
        {
            /** @return mixed */
            public static function pinOnly(array $intended, callable $write)
            {
                return $write();
            }
        }
    }

    // bcc-core's repair (core #205), as a spy. It records each post handed to
    // it, and whether PostsService's reverting flag was still set at that
    // moment: the repair's own draft write must not re-enter the publish
    // gate. A test can define an older-core OrphanedPostRepair (no
    // afterFailedRevert) BEFORE this file loads; then this one is skipped.
    if (!class_exists(OrphanedPostRepair::class, false)) {
        class OrphanedPostRepair
        {
            public static function afterFailedRevert(int $postId): void
            {
                $flags = (new \ReflectionProperty(\BCC\Trust\Core\Services\PostsService::class, 'revertingParkedBlog'))->getValue();
                $GLOBALS['__bcc_repair_calls'][] = [$postId, isset($flags[$postId])];
            }
        }
    }
}

namespace {
    require_once __DIR__ . '/public-all-stubs.php';
}
