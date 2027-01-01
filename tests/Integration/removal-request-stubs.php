<?php

/**
 * RemovalRequestIntegrationTest: the WordPress, the bot check's reply and the
 * mail around a removal request. State lives in $GLOBALS['__rr']. Load only in
 * a separate process.
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    /** Counts per bucket without a clock. */
    final class Throttle
    {
        public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
        {
            $used = $GLOBALS['__rr']['used'][(string) $key] ?? 0;
            if ($used >= $limit) {
                return false;
            }
            $GLOBALS['__rr']['used'][(string) $key] = $used + 1;

            return true;
        }
    }
}

namespace BCC\Core\Http {
    final class SafeHttpClient
    {
        /** @param array<string, mixed> $args */
        public static function post(string $url, array $args = []): mixed
        {
            global $wpdb;
            $GLOBALS['__rr']['asked'][] = $args['body'] + ['saved' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . \BCC\Trust\Core\Database\TableRegistry::removalRequests())];

            return $GLOBALS['__rr']['reply'];
        }
    }
}

namespace {
    function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int
    {
        $GLOBALS['__rr']['jobs'][] = [$hook, $args];

        return 1;
    }

    /** @param list<string> $headers */
    function wp_mail(string $to, string $subject, string $body, array $headers = []): bool
    {
        if (!$GLOBALS['__rr']['mail']) {
            return false;
        }
        $GLOBALS['__rr']['sent'][] = compact('to', 'subject', 'body');

        return true;
    }

    function is_email(string $email): string|false
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    function get_bloginfo(string $show = ''): string
    {
        return 'BCC';
    }

    function wp_hash(string $data): string
    {
        return hash_hmac('md5', $data, 'salt');
    }

    /** @param array<string, mixed> $response */
    function wp_remote_retrieve_response_code(array $response): int
    {
        return $response['code'];
    }

    /** @param array<string, mixed> $response */
    function wp_remote_retrieve_body(array $response): string
    {
        return $response['body'];
    }

    class WP_REST_Server
    {
        public const CREATABLE = 'POST';
    }

    class WP_REST_Request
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

    class WP_REST_Response
    {
        /** @var array<string, string> */
        public array $headers = [];

        public function __construct(public mixed $data = null, public int $status = 200)
        {
        }

        public function header(string $name, string $value): void
        {
            $this->headers[$name] = $value;
        }
    }
}
