<?php
/**
 * Stubs for AnnouncementTextAsTypedTest: the article world's in-memory post
 * table (article-text-as-typed-stubs.php), whose writes clean every text field
 * once more, with a filter registry, a database that answers with its rows and
 * the recorder of written bells (mention-audience-stubs.php). Subprocess-only.
 */

declare(strict_types=1);

if (!class_exists('WP_Post', false)) {
    /** The article world's row, with the columns an announcement also has. */
    final class WP_Post
    {
        public int $ID = 0;
        public string $post_type = '';
        public string $post_status = 'draft';
        public string $post_author = '0';
        public string $post_title = '';
        public string $post_excerpt = '';
        public string $post_content = '';
        public string $post_date = '';
        public string $post_date_gmt = '';
        public string $post_modified_gmt = '2026-12-24 12:00:00';
        public string $post_parent = '0';
        public string $post_password = '';
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text)
    {
        return trim(strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text)));
    }
}

require_once __DIR__ . '/article-text-as-typed-stubs.php';
require_once __DIR__ . '/kses-window-hook-stubs.php';
require_once __DIR__ . '/core-post-meta-double.php';
require_once __DIR__ . '/mention-audience-stubs.php';

if (!class_exists('AnnouncementTextWpdb', false)) {
    final class AnnouncementTextWpdb
    {
        public string $prefix     = 'wp_';
        public string $posts      = 'wp_posts';
        public string $postmeta   = 'wp_postmeta';
        public string $last_error = '';

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            return $sql;
        }

        /** The one announcement of the test, as the driver returns it. */
        public function get_row(string $sql): ?\stdClass
        {
            $row = end($GLOBALS['__bcc_rows']);

            return $row === false ? null : (object) get_object_vars($row);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            return [];
        }
    }
}
