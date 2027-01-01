<?php
/**
 * What NotificationDispatcher::onCommentReceived() needs beyond
 * mention-audience-stubs.php: the commented post, the comment being replied
 * to, and the liveness read. Doubles, in $GLOBALS['__bcc_cbl']:
 *   post_author    int   author of the commented post
 *   act_status     string  status of the post's activity row
 *   reply_to       int   author of the comment replied to; 0 = a top-level comment
 *   hidden         bool  the post is hidden by moderation
 *
 * ⚠ SUBPROCESS-ONLY, like the file it goes with.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public function __construct(public int $ID, public string $post_author)
            {
            }
        }
    }

    function get_post(int $postId): ?\WP_Post
    {
        return new \WP_Post($postId, (string) $GLOBALS['__bcc_cbl']['post_author']);
    }

    /** @return mixed */
    function get_post_meta(int $postId, string $key = '', bool $single = false)
    {
        return $key === \BCC\Trust\Core\Repositories\CommentRepository::PARENT_META_KEY
            && $GLOBALS['__bcc_cbl']['reply_to'] > 0 ? '777' : '';
    }

    $GLOBALS['wpdb'] = new class {
        public string $prefix     = 'wp_';
        public string $posts      = 'wp_posts';
        public string $last_error = '';

        public function prepare(string $sql, mixed ...$args): string
        {
            return $sql;
        }

        /** The one row CommentRepository::getCommentMeta() reads. */
        public function get_row(string $sql): object
        {
            return (object) ['act_id' => '777', 'author_id' => (string) $GLOBALS['__bcc_cbl']['reply_to']];
        }
    };
}

namespace BCC\Core\Repositories {
    final class PeepSoActivityRepository
    {
        public static function getById(int $actId): object
        {
            return (object) [
                'act_id'          => (string) $actId,
                'act_external_id' => '500',
                'act_status'      => $GLOBALS['__bcc_cbl']['act_status'],
                'act_module_id'   => $GLOBALS['__bcc_cbl']['module'] ?? '1',
                'act_owner_id'    => '30',
            ];
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class HiddenActivityRepository
    {
        public function exists(int $actId): bool
        {
            return $GLOBALS['__bcc_cbl']['hidden'];
        }
    }
}

namespace BCC\Core\Feed {
    final class FeedItemNormalizer
    {
        public const PROFILE_POST_MODULE_ID = 209;
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function hiddenActivityRepository(): Repositories\HiddenActivityRepository
        {
            return new Repositories\HiddenActivityRepository();
        }
    }
}
