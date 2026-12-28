<?php
/**
 * What HighlightsService needs beyond secret-page-list-stubs.php to build one
 * EXTERNAL highlight: the page's stored kind, for its link.
 *
 * ⚠ Required from a test's setUp(), inside its separate process.
 *
 *   $GLOBALS['__bcc_highlights']['kinds'][pageId] => the page's `_bcc_page_type`
 */

declare(strict_types=1);

namespace {
    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }

    if (!function_exists('get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return $key === '_bcc_page_type' ? ($GLOBALS['__bcc_highlights']['kinds'][$postId] ?? '') : '';
        }
    }

    if (!function_exists('get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            return $key === 'bcc_handle' ? 'member-' . $userId : '';
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function scoreRepository(): object
            {
                return new class () {
                    public function getPageOwnerId(int $pageId): int
                    {
                        return (int) ($GLOBALS['__bcc_highlights']['owners'][$pageId] ?? 0);
                    }
                };
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
            }
        }
    }
}
