<?php
/**
 * The world of ArticleDailyLimitTest and DeletedArticleStaysDeletedTest: WordPress's posts and post meta in
 * memory, and the limiter's counter rows in memory.
 *
 * What is real there: both routes, PostsService, BlogService, the publish
 * hook (BlogStatusTransitionHandler), ActivityStreamWriter, bcc-core's
 * Throttle and article writer, and RateLimiter. A status change and a publish
 * event run their real listeners, so the proof that an article was published
 * is written by the code that writes it on the site.
 *
 * $GLOBALS['__bcc_adl']: rows, meta, counters, viewer, fail_update,
 * fail_insert, unreadable, during_update, answer (a stand-in service's answer).
 * Subprocess-only.
 */

declare(strict_types=1);

namespace {
    final class WP_Post
    {
        public int $ID = 0;
        public string $post_type = 'peepso-post';
        public string $post_status = 'draft';
        public string $post_author = '0';
        public string $post_title = '';
        public string $post_excerpt = '';
        public string $post_content = '';
    }

    final class WP_Error
    {
        public function get_error_message(): string
        {
            return 'write failed';
        }
    }

    final class WP_REST_Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private array $params = [])
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function has_param(string $key): bool
        {
            return array_key_exists($key, $this->params);
        }

        public function get_route(): string
        {
            return '/bcc/v1/posts';
        }

        public function get_method(): string
        {
            return 'POST';
        }
    }

    final class WP_REST_Server
    {
    }

    final class WP_REST_Response
    {
        /** @var array<string, string> */
        private array $headers = [];

        public function __construct(private mixed $data = null, private int $status = 200)
        {
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function set_data(mixed $data): void
        {
            $this->data = $data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function header(string $key, string $value, bool $replace = true): void
        {
            $this->headers[$key] = $value;
        }

        /** @return array<string, string> */
        public function get_headers(): array
        {
            return $this->headers;
        }
    }

    function get_current_user_id(): int
    {
        return $GLOBALS['__bcc_adl']['viewer'];
    }

    function get_post($post = null)
    {
        $row = $GLOBALS['__bcc_adl']['rows'][is_object($post) ? $post->ID : (int) $post] ?? null;

        return $row === null ? null : clone $row;
    }

    function wp_insert_post($postarr = [], $wpError = false)
    {
        if ($GLOBALS['__bcc_adl']['fail_insert']) {
            return new \WP_Error();
        }
        $id  = count($GLOBALS['__bcc_adl']['rows']) + 501;
        $row = new \WP_Post();
        foreach (['ID' => $id] + $postarr as $key => $value) {
            $row->$key = is_int($row->$key) ? (int) $value : (string) $value;
        }
        $GLOBALS['__bcc_adl']['rows'][$id] = $row;

        return $id;
    }

    /** The write, then WordPress's transition_post_status with the plugin's own listener on it. */
    function wp_update_post($postarr = [], $wpError = false)
    {
        if ($GLOBALS['__bcc_adl']['fail_update']) {
            return new \WP_Error();
        }
        $during = $GLOBALS['__bcc_adl']['during_update'];
        if ($during !== null) {
            $GLOBALS['__bcc_adl']['during_update'] = null;
            $during();
        }
        $row = $GLOBALS['__bcc_adl']['rows'][(int) $postarr['ID']];
        $old = $row->post_status;
        foreach ($postarr as $key => $value) {
            $row->$key = is_int($row->$key) ? (int) $value : (string) $value;
        }
        (new \BCC\Trust\Core\Services\Feed\BlogStatusTransitionHandler(new \BCC\Trust\Core\Repositories\PeepSoActivityWriter()))
            ->handle($row->post_status, $old, clone $row);

        return $row->ID;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        if ($hook === 'bcc_blog_post_created') {
            \BCC\Trust\Core\Plugin::instance()->activityStreamWriter()->handleBlogPostCreated(...$args);
        }
    }

    function wp_save_post_revision(int $postId): void
    {
    }

    function get_post_meta($postId, $key = '', $single = false)
    {
        return $GLOBALS['__bcc_adl']['meta'][(int) $postId][$key] ?? '';
    }

    function update_post_meta($postId, $key, $value): bool
    {
        $GLOBALS['__bcc_adl']['meta'][(int) $postId][$key] = (string) $value;

        return true;
    }

    function get_the_post_thumbnail_url($post = null, $size = 'post-thumbnail'): bool
    {
        return false;
    }

    function get_post_thumbnail_id($post = null): int
    {
        return 0;
    }

    function wp_slash($value)
    {
        return $value;
    }

    function wp_kses_post($text)
    {
        return (string) $text;
    }

    function sanitize_text_field($text)
    {
        return trim((string) $text);
    }

    function is_wp_error($thing): bool
    {
        return $thing instanceof \WP_Error;
    }

    function get_option($name, $default = false)
    {
        return $default;
    }

    function update_option($name, $value, $autoload = null): bool
    {
        return true;
    }

    function wp_using_ext_object_cache(): bool
    {
        return false;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<mixed> $arguments */
        public static function __callStatic(string $name, array $arguments): void
        {
        }
    }
}

namespace BCC\Core\Repositories {
    /** bcc-core's trusted post-meta read: null when the read failed. */
    final class PostMetaRepository
    {
        public static function valuesOrUnknown(array $postIds, array $keys): ?array
        {
            if ($GLOBALS['__bcc_adl']['unreadable']) {
                return null;
            }
            $read = [];
            foreach ($postIds as $id) {
                foreach ($keys as $key) {
                    $value           = $GLOBALS['__bcc_adl']['meta'][$id][$key] ?? null;
                    $read[$id][$key] = $value === null ? [] : [$value];
                }
            }

            return $read;
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function postsService(): object
        {
            $answer = $GLOBALS['__bcc_adl']['answer'];
            if ($answer === null) {
                return (new \ReflectionClass(Services\PostsService::class))->newInstanceWithoutConstructor();
            }

            return new class ($answer) {
                public function __construct(private \Closure $answer)
                {
                }

                public function createBlog(mixed ...$args): array
                {
                    return ($this->answer)();
                }

                public function updateBlog(mixed ...$args): array
                {
                    return ($this->answer)();
                }
            };
        }

        public function blogService(): Services\BlogService
        {
            return (new \ReflectionClass(Services\BlogService::class))->newInstanceWithoutConstructor();
        }

        public function activityStreamWriter(): Services\Feed\ActivityStreamWriter
        {
            return new Services\Feed\ActivityStreamWriter(
                (new \ReflectionClass(Repositories\WatchBatchRepository::class))->newInstanceWithoutConstructor(),
                new Repositories\PeepSoActivityWriter()
            );
        }

        public function storedPictureRemovalService(): self
        {
            return $this;
        }

        public function onArticleTextChanged(int $postId, string $before, int $authorId): void
        {
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class BlogChainTagRepository
    {
        /** @param list<int> $chainIds */
        public function replace(int $postId, array $chainIds): void
        {
        }

        /** @return list<int> */
        public function findByPostId(int $postId): array
        {
            return [];
        }
    }

    final class PeepSoActivityWriter
    {
        public function findActIdForExternal(string $moduleId, int $externalId): int
        {
            return 0;
        }

        public function insert(int $actorId, int $ownerId, string $moduleId, int $externalId): int
        {
            return 9000 + $externalId;
        }
    }

    /** The counter rows of RateLimiter: one number per key and window. */
    final class RateLimitRepository
    {
        public static function incrementBucket(string $optionKey, string $freshValue): ?int
        {
            return $GLOBALS['__bcc_adl']['counters'][$optionKey] = ($GLOBALS['__bcc_adl']['counters'][$optionKey] ?? 0) + 1;
        }

        public static function decrementBucket(string $optionKey): bool
        {
            $GLOBALS['__bcc_adl']['counters'][$optionKey] = max(0, ($GLOBALS['__bcc_adl']['counters'][$optionKey] ?? 0) - 1);

            return true;
        }

        public static function getBucketCount(string $optionKey): ?int
        {
            return $GLOBALS['__bcc_adl']['counters'][$optionKey] ?? 0;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class ReactionTypeRegistry
    {
        /** @return array<string, int> */
        public static function all(): array
        {
            return [];
        }
    }
}
