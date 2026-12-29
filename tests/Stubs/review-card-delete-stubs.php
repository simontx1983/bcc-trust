<?php
/**
 * What ReviewCardDeleteIntegrationTest needs on top of
 * removed-review-thread-stubs.php: the signed-in member, and an open throttle.
 * It runs in separate processes.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/removed-review-thread-stubs.php';

    if (!function_exists('wp_next_scheduled')) {
        function wp_next_scheduled(string $hook, array $args = []): int
        {
            return 1;
        }
    }
}

namespace BCC\Trust\Core\Services {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['__rcd_member'] ?? 0);
    }
}

namespace BCC\Trust\Core\Security {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['__rcd_member'] ?? 0);
    }
}

namespace BCC\Core\Security {
    if (!class_exists(Throttle::class, false)) {
        final class Throttle
        {
            public static function allow(string $key, int $limit = 0, int $window = 0, ?string $bucketKey = null): bool
            {
                return true;
            }
        }
    }
}
