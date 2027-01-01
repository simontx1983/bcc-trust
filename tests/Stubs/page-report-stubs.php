<?php
/**
 * What PageReportIntegrationTest needs beyond attestor-visibility-stubs.php:
 * mail, two addresses and the list table's parent. Subprocess only.
 */

declare(strict_types=1);

if (!defined('BCC_FRONTEND_ORIGIN')) {
    define('BCC_FRONTEND_ORIGIN', 'https://site.example.test');
}

if (!function_exists('wp_mail')) {
    /** @param string|list<string> $headers */
    function wp_mail(string $to, string $subject, string $body, $headers = ''): bool
    {
        $GLOBALS['__bcc_sent'][] = compact('to', 'subject', 'body');

        return true;
    }
}

if (!function_exists('get_bloginfo')) {
    function get_bloginfo(string $show = ''): string
    {
        return 'BCC';
    }
}

if (!function_exists('get_author_posts_url')) {
    function get_author_posts_url(int $userId): string
    {
        return 'https://example.test/author/' . $userId;
    }
}

if (!function_exists('add_query_arg')) {
    /** @param array<string, int|string> $args */
    function add_query_arg(array $args, string $url): string
    {
        return $url . '?' . http_build_query($args);
    }
}

if (!class_exists('WP_List_Table', false)) {
    class WP_List_Table
    {
        /** @var list<object> */
        public array $items = [];

        /** @var array<int, mixed> */
        public array $_column_headers = [];

        /** @param array<string, mixed> $args */
        public function __construct(array $args = [])
        {
        }

        public function get_pagenum(): int
        {
            return 1;
        }

        /** @param array<string, int> $args */
        public function set_pagination_args(array $args): void
        {
        }
    }
}
