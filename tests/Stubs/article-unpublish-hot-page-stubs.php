<?php
/**
 * ArticleUnpublishHotPageTest ONLY: the container, the activity lookup and the
 * two WordPress functions the status handler asks. The hot page and its
 * clean-up are the real FeedRankingService over hot-feed-cache-stubs.php.
 *
 * ⚠ Loaded from setUp() of a suite that runs in separate processes.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return $GLOBALS['__bcc_unpublish']['module'][$postId] ?? '';
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function info(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_unpublish']['warnings'][] = $message;
            }

            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_unpublish']['warnings'][] = $message;
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class PeepSoActivityWriter
    {
        public function findActIdForExternal(string $moduleId, int $externalId): int
        {
            return $moduleId === 'blog' ? ($GLOBALS['__bcc_unpublish']['acts'][$externalId] ?? 0) : 0;
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        private static ?self $instance = null;

        public static function instance(): self
        {
            return self::$instance ??= new self();
        }

        public function feedRankingService(): Services\Feed\FeedRankingService
        {
            if ($GLOBALS['__bcc_unpublish']['feed_fails'] ?? false) {
                throw new \RuntimeException('simulated failure');
            }

            return (new \ReflectionClass(Services\Feed\FeedRankingService::class))->newInstanceWithoutConstructor();
        }
    }
}
