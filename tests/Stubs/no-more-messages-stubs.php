<?php

declare(strict_types=1);

/**
 * The world of the NoMoreMessages unit tests. Load it only in a separate
 * process, before anything else.
 *
 *   $GLOBALS['__bcc_nmm']['log']        list of [level, message, context]
 *   $GLOBALS['__bcc_nmm']['asked']      list of [bucket, limit, window, countDenied]
 *   $GLOBALS['__bcc_nmm']['refuse']     buckets (or the start of one) that say no
 *   $GLOBALS['__bcc_nmm']['transients'] name => value
 *   $GLOBALS['__bcc_nmm']['serve']      the last rest_pre_serve_request callback
 */

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
            $GLOBALS['__bcc_nmm']['log'][] = ['info', $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            $GLOBALS['__bcc_nmm']['log'][] = ['warning', $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            $GLOBALS['__bcc_nmm']['log'][] = ['error', $message, $context];
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
        {
            $GLOBALS['__bcc_nmm']['asked'][] = [(string) $key, $limit, $window, $countDenied];
            foreach ($GLOBALS['__bcc_nmm']['refuse'] ?? [] as $start) {
                if (str_starts_with((string) $key, $start)) {
                    return false;
                }
            }
            return true;
        }
    }
}

namespace BCC\Trust\Core\Services {
    function get_transient(string $key): mixed
    {
        return $GLOBALS['__bcc_nmm']['transients'][$key] ?? false;
    }

    function set_transient(string $key, mixed $value, int $ttl = 0): bool
    {
        $GLOBALS['__bcc_nmm']['transients'][$key] = $value;
        return true;
    }
}

namespace BCC\Trust\Core\Support {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        if ($hook === 'rest_pre_serve_request') {
            $GLOBALS['__bcc_nmm']['serve'] = $callback;
        }
        return true;
    }

    function status_header(int $code): void
    {
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return $default;
    }
}

namespace {
    class WP_REST_Request
    {
        /** @var array<string, string> */
        private array $headers = [];
        private string $body = '';
        /** @var array<string, mixed> */
        private array $params = [];

        public function set_header(string $key, string $value): void
        {
            $this->headers[strtolower($key)] = $value;
        }

        public function get_header(string $key): ?string
        {
            return $this->headers[strtolower($key)] ?? null;
        }

        public function set_body(string $body): void
        {
            $this->body = $body;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }

    class WP_REST_Response
    {
        /** @var array<string, string> */
        private array $headers = [];

        public function __construct(private mixed $data = null, private int $status = 200)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }

        /** @return array<string, string> */
        public function get_headers(): array
        {
            return $this->headers;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }
    }
}
