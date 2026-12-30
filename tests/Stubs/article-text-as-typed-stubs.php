<?php
/**
 * Stubs for ArticleTextAsTypedTest: WordPress's post functions over one
 * in-memory table, so an article goes through the REAL createBlog(), bcc-core's
 * REAL PeepSoStatusWriter, updateBlog() and BlogService.
 *
 * wp_kses_post() and sanitize_text_field() do to `<`, `>` and `&` what
 * WordPress's do. Every function is guarded, so the suite also runs over
 * WordPress's own when they are loaded first.
 *
 * World: $GLOBALS['__bcc_rows'] id => WP_Post, $GLOBALS['__bcc_meta'] id => key => value.
 * Subprocess-only.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public int $ID = 0;
            public string $post_type = 'peepso-post';
            public string $post_status = 'draft';
            public string $post_author = '0';
            public string $post_title = '';
            public string $post_excerpt = '';
            public string $post_content = '';
            public string $post_modified_gmt = '2026-12-24 08:00:00';
        }
    }

    if (!function_exists('wp_kses_post')) {
        /** `<` opens a tag, and the tag takes everything up to the next `>`, or to the end. */
        function wp_kses_post($text)
        {
            $text = (string) preg_replace('/&(?!(?:[a-z0-9]+|#[0-9]+|#x[0-9a-f]+);)/i', '&amp;', (string) $text);

            return str_replace('>', '&gt;', (string) preg_replace('/<[^>]*(?:>|$)/', '', $text));
        }
    }

    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field($text)
        {
            $text = (string) preg_replace('/<[^>\s\d][^>]*(?:>|$)/', '', (string) $text);
            $text = str_replace('<', '&lt;', $text);

            $text = trim((string) preg_replace('/[\r\n\t ]+/', ' ', $text));

            // As WordPress: percent codes go, and again for one that this put together.
            $found = false;
            while (preg_match('/%[a-f0-9]{2}/i', $text, $match)) {
                $text  = str_replace($match[0], '', $text);
                $found = true;
            }

            return $found ? trim((string) preg_replace('/ +/', ' ', $text)) : $text;
        }
    }

    if (!function_exists('wp_slash')) {
        function wp_slash($value)
        {
            return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
        }
    }

    if (!function_exists('wp_unslash')) {
        function wp_unslash($value)
        {
            return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
        }
    }

    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing): bool
        {
            return $thing instanceof \WP_Error;
        }
    }

    function get_post($post = null)
    {
        return $GLOBALS['__bcc_rows'][is_object($post) ? $post->ID : (int) $post] ?? null;
    }

    /** The text is cleaned once more on the way in, as for an author who may not post raw HTML. */
    function bcc_test_write_row(int $id, array $fields): int
    {
        $row = $GLOBALS['__bcc_rows'][$id] ?? new \WP_Post();
        foreach (wp_unslash($fields) as $key => $value) {
            $clean     = in_array($key, ['post_title', 'post_excerpt', 'post_content'], true);
            $row->$key = $key === 'ID' ? $id : ($clean ? wp_kses_post($value) : (string) $value);
        }
        $row->ID = $id;
        $GLOBALS['__bcc_rows'][$id] = $row;

        return $id;
    }

    function wp_insert_post($postarr = [], $wpError = false)
    {
        return bcc_test_write_row(count($GLOBALS['__bcc_rows']) + 501, $postarr);
    }

    function wp_update_post($postarr = [], $wpError = false)
    {
        return bcc_test_write_row((int) $postarr['ID'], $postarr);
    }

    function wp_save_post_revision(int $postId): void
    {
    }

    function get_post_meta($postId, $key = '', $single = false)
    {
        return $GLOBALS['__bcc_meta'][(int) $postId][$key] ?? '';
    }

    function update_post_meta($postId, $key, $value): bool
    {
        $GLOBALS['__bcc_meta'][(int) $postId][$key] = (string) $value;

        return true;
    }

    function get_post_thumbnail_id($post = null): int
    {
        return 0;
    }

    function get_the_post_thumbnail_url($post = null, $size = '')
    {
        return false;
    }

    function get_current_user_id(): int
    {
        return $GLOBALS['__bcc_reader'] ?? 0;
    }

    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
        }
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

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $key, int $limit, int $window): bool
        {
            return true;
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
}

namespace BCC\Trust\Core\Support {
    final class ProfileSectionVisibility
    {
        public const SECTION_BLOGS = 'blogs';

        public static function hides(string $section, int $ownerId, int $viewerId): bool
        {
            return false;
        }
    }
}
