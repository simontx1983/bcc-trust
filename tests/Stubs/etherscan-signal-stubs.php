<?php

declare(strict_types=1);

/**
 * Collaborator fakes for SignalFetcher's Ethereum reads: queued provider
 * answers, the requested addresses and every log line. Load only in a separate
 * process; every fake sits behind class_exists(…, false) or function_exists().
 * The service's WordPress calls are unqualified inside
 * BCC\Trust\Onchain\Services, so they are faked in that namespace.
 */

namespace {
    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }
    if (!defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
    }
    if (!class_exists('WP_Error', false)) {
        class WP_Error
        {
            public function __construct(private string $code = '', private string $message = '')
            {
            }

            public function get_error_code(): string
            {
                return $this->code;
            }

            public function get_error_message(): string
            {
                return $this->message;
            }
        }
    }

    /** Etherscan response bodies, FIFO. */
    final class EtherscanWorld
    {
        /** @var list<string|\WP_Error> */
        public static array $responses = [];

        /** @var list<string> requested addresses, in order */
        public static array $urls = [];

        /** @var list<array{level: string, line: string}> log lines with their context, in order */
        public static array $log = [];

        public static function reset(): void
        {
            self::$responses = [];
            self::$urls      = [];
            self::$log       = [];
        }

        /** @param array<string, mixed> $context */
        public static function log(string $level, string $message, array $context): void
        {
            self::$log[] = ['level' => $level, 'line' => $message . ' ' . json_encode($context)];
        }

        /** @param mixed $result */
        public static function respond(string $status, string $message, mixed $result): void
        {
            self::$responses[] = (string) json_encode(['status' => $status, 'message' => $message, 'result' => $result]);
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void
            {
                \EtherscanWorld::log('error', $m, $c);
            }
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void
            {
                \EtherscanWorld::log('warning', $m, $c);
            }
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void
            {
                \EtherscanWorld::log('info', $m, $c);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\ChainRepository', false)) {
        final class ChainRepository
        {
            public static function resolveId(string $slug): ?int
            {
                return 1;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Support {
    if (!class_exists(__NAMESPACE__ . '\\ApiRetry', false)) {
        final class ApiRetry
        {
            /**
             * @param array<string, mixed> $args
             * @param array<string, mixed> $options
             * @return array{body: string}|\WP_Error
             */
            public static function get(string $url, array $args = [], array $options = [])
            {
                \EtherscanWorld::$urls[] = $url;
                if (\EtherscanWorld::$responses === []) {
                    return new \WP_Error('down', 'no response queued');
                }
                $next = array_shift(\EtherscanWorld::$responses);
                return $next instanceof \WP_Error ? $next : ['body' => $next];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    // No stored answer in these tests: every fetch() reaches the provider.
    if (!function_exists(__NAMESPACE__ . '\\get_transient')) {
        function get_transient(string $key): mixed
        {
            return false;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\set_transient')) {
        function set_transient(string $key, mixed $value, int $ttl = 0): bool
        {
            return true;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\add_query_arg')) {
        /** @param array<string, mixed> $args */
        function add_query_arg(array $args, string $url): string
        {
            return $url . '?' . http_build_query($args);
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\is_wp_error')) {
        function is_wp_error(mixed $thing): bool
        {
            return $thing instanceof \WP_Error;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body(mixed $response): string
        {
            return is_array($response) ? (string) ($response['body'] ?? '') : '';
        }
    }
}
