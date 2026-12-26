<?php

/**
 * What SendOnce needs from WordPress and bcc-core, for a separate process.
 *
 * The cache is deliberately the weakest one the guard has to work with: add()
 * always says yes, and a request that once missed a key goes on missing it,
 * also with $force. Without $force only this request's own memory answers,
 * and it knows nothing. A guard that relies on any of these fails here.
 */

declare(strict_types=1);

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static bool $free = true;
        /** @var (\Closure(): void)|null runs once, while the caller waits for the lock */
        public static ?\Closure $whileWaiting = null;
        /** @var list<array{string, int}> */
        public static array $asked = [];
        /** @var array<string, true> */
        public static array $held = [];

        public static function acquire(string $key, int $timeout = 0): bool
        {
            self::$asked[] = [$key, $timeout];
            if ($during = self::$whileWaiting) {
                self::$whileWaiting = null;
                $during();
            }
            if (!self::$free || isset(self::$held[$key])) {
                return false;
            }
            return self::$held[$key] = true;
        }

        public static function release(string $key): void
        {
            unset(self::$held[$key]);
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static bool $allows = true;
        /** @var list<array{string, int, int, int}> the last number: locks asked for by then */
        public static array $asked = [];

        public static function allow(string $action, int $limit = 10, int $window = 60): bool
        {
            self::$asked[] = [$action, $limit, $window, count(\BCC\Core\DB\AdvisoryLock::$asked)];
            return self::$allows && count(self::$asked) <= $limit; // one minute, one member
        }
    }
}

namespace {
    final class SendOnceWorld
    {
        public static int $user = 7;
        public static bool $sharedCache = true;
        public static int $now = 1000;
        /** @var array<string, array{mixed, int}> */
        public static array $store = [];
        /** @var array<string, true> */
        public static array $missed = [];
        /** @var list<array{string, mixed, int, int}> */
        public static array $filters = [];
    }

    function get_current_user_id(): int { return SendOnceWorld::$user; }
    function wp_using_ext_object_cache(): bool { return SendOnceWorld::$sharedCache; }
    function add_filter(string $hook, mixed $callback, int $priority = 10, int $args = 1): bool { SendOnceWorld::$filters[] = [$hook, $callback, $priority, $args]; return true; }
    function wp_cache_get(string $key, string $group = '', bool $force = false): mixed
    {
        $entry = SendOnceWorld::$store["{$group}.{$key}"] ?? null;
        if (!$force || isset(SendOnceWorld::$missed["{$group}.{$key}"]) || $entry === null || $entry[1] <= SendOnceWorld::$now) {
            SendOnceWorld::$missed["{$group}.{$key}"] = true;
            return false;
        }
        return unserialize(serialize($entry[0]));
    }
    function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool
    {
        SendOnceWorld::$store["{$group}.{$key}"] = [$value, SendOnceWorld::$now + $ttl];
        unset(SendOnceWorld::$missed["{$group}.{$key}"]);
        return true;
    }
    function wp_cache_add(string $key, mixed $value, string $group = '', int $ttl = 0): bool { return wp_cache_set($key, $value, $group, $ttl); }

    final class WP_Error {}
    class WP_REST_Response
    {
        /** @param array<string, string> $headers */
        public function __construct(private mixed $data = null, private int $status = 200, private array $headers = []) {}
        public function get_data(): mixed { return $this->data; }
        public function get_status(): int { return $this->status; }
        /** @return array<string, string> */
        public function get_headers(): array { return $this->headers; }
        public function header(string $key, string $value): void { $this->headers[$key] = $value; }
    }
    function rest_ensure_response(mixed $response): mixed
    {
        return $response instanceof WP_Error || $response instanceof WP_REST_Response ? $response : new WP_REST_Response($response);
    }
    final class WP_REST_Request
    {
        /**
         * @param array<string, mixed> $params
         * @param array<string, mixed> $files
         */
        public function __construct(private string $method, private string $route, private array $params = [], private array $files = []) {}
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
        public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
        /** @return array<string, mixed> */
        public function get_params(): array { return $this->params; }
        /** @return array<string, mixed> */
        public function get_file_params(): array { return $this->files; }
    }
}
