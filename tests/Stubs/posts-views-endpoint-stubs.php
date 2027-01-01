<?php
/**
 * What PostViewsEndpointTest adds to feed-item-gate-stubs.php and
 * announcement-page-access-stub.php: the REST classes, the throttle, the
 * switch and the counter's write. The endpoint, the recorder and the
 * visibility rule are the real ones.
 *
 * ⚠ Load it FIRST (its WP_REST_Response knows header()), and only in a
 * separate process.
 *
 * Fixture ($GLOBALS['__bcc_pv']):
 *   options   array<string, mixed>   the site's options; default: none
 *   allow     bool                   what the throttle answers; default true
 *   throttle  list<list<mixed>>      every allow() call's arguments
 *   written   list<array{string, array<int, string>}>  every incrementViews() call
 *   routes    list<array{string, string, array<string, mixed>}>
 *   logged    list<array{string, array<string, mixed>}>  every error line
 *   explode   bool                   the write throws
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(mixed ...$args): bool
        {
            $GLOBALS['__bcc_pv']['throttle'][] = $args;

            return $GLOBALS['__bcc_pv']['allow'] ?? true;
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            $GLOBALS['__bcc_pv']['logged'][] = [$message, $context];
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class PostReachRepository
    {
        public const SOURCES = ['feed', 'hot', 'tag', 'profile', 'group', 'direct'];

        /** @param array<int, string> $sourceOf */
        public static function incrementViews(string $day, array $sourceOf): bool
        {
            if (!empty($GLOBALS['__bcc_pv']['explode'])) {
                throw new \RuntimeException('no database');
            }
            $GLOBALS['__bcc_pv']['written'][] = [$day, $sourceOf];

            return $sourceOf !== [];
        }
    }
}

namespace {
    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            return $GLOBALS['__bcc_pv']['options'][$name] ?? $default;
        }
    }

    function register_rest_route(string $namespace, string $route, array $args = []): bool
    {
        $GLOBALS['__bcc_pv']['routes'][] = [$namespace, $route, $args];

        return true;
    }

    final class WP_REST_Server
    {
        public const CREATABLE = 'POST';
    }

    final class WP_REST_Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private array $params)
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }

    final class WP_REST_Response
    {
        /** @var array<string, string> */
        public array $headers = [];

        public function __construct(public mixed $data = null, public int $status = 200)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }
    }
}
