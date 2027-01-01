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
            ($GLOBALS['__rr']['before'][(string) $key] ?? static fn () => null)();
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

        /** @param array<string, mixed> $args */
        public static function get(string $url, array $args = []): mixed
        {
            $GLOBALS['__rr']['told'][] = $url;

            return ['code' => $GLOBALS['__rr']['monitor'] ?? 202, 'body' => ''];
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class PushDispatcher
    {
        public function __construct(mixed ...$parts)
        {
        }

        /** @param array<string, string> $body */
        public function sendNow(int $recipientId, string $eventType, array $body): void
        {
            $GLOBALS['__rr']['pushed'][] = [$recipientId, $body];
        }
    }
}

namespace {
    /** Numbers 3, 4 and 5 are administrators, unless a test says otherwise. */
    function user_can(int $userId, string $capability): bool
    {
        return in_array($userId, $GLOBALS['__rr']['admins'] ?? [3, 4, 5], true);
    }

    function get_current_user_id(): int
    {
        return $GLOBALS['__rr']['me'] ?? 0;
    }

    function get_userdata(int $userId): object|false
    {
        return (object) ['display_name' => "Person {$userId}", 'user_email' => "person{$userId}@example.test"];
    }

    function add_query_arg(string $key, string $value, string $url): string
    {
        return $url . '?' . $key . '=' . $value;
    }

    function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int
    {
        ($GLOBALS['__rr']['before'][$hook] ?? static fn () => null)();
        $GLOBALS['__rr']['jobs'][] = [$hook, $args];

        return 1;
    }

    /** @param list<string> $headers */
    function wp_mail(string $to, string $subject, string $body, array $headers = []): bool
    {
        if (isset($GLOBALS['__rr']['during'])) {
            $GLOBALS['__rr']['during']();
        }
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
        public const READABLE  = 'GET';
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
