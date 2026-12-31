<?php

declare(strict_types=1);

/**
 * Harness for BadgesCarryCelebrationTest. Load only in a separate process.
 *
 * On top of badges-disputes-open-stubs.php (object cache, $wpdb and bcc-core
 * doubles for the real BadgesService):
 *
 *  - user meta in $GLOBALS['__bcc_bc_meta'], with WordPress's slashing:
 *    update and delete UNSLASH the value they are given, and delete with a
 *    value removes only a row that holds exactly that value;
 *  - $GLOBALS['__bcc_bc'] = ['viewer' => int, 'meta_throws' => bool,
 *    'before_delete' => ?callable, run after the read and before the delete];
 *  - $GLOBALS['__bcc_bc_cached'][userId] = [key => value], a cached copy of a
 *    member's meta: reads prefer it, and only a write, a delete that found
 *    its row, or wp_cache_delete() drops it;
 *  - REST request and response doubles that keep params and headers;
 *  - Plugin::instance()->badgesService(), the real service.
 */

namespace {
    require_once __DIR__ . '/badges-disputes-open-stubs.php';

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) $GLOBALS['__bcc_bc']['viewer'];
        }
    }

    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
        {
            if ($GLOBALS['__bcc_bc']['meta_throws']) {
                throw new \RuntimeException('user meta unreadable');
            }

            return $GLOBALS['__bcc_bc_cached'][$userId][$key] ?? $GLOBALS['__bcc_bc_meta'][$userId][$key] ?? '';
        }
    }

    if (!function_exists('update_user_meta')) {
        function update_user_meta(int $userId, string $key, mixed $value): bool
        {
            $GLOBALS['__bcc_bc_meta'][$userId][$key] = is_string($value) ? stripslashes($value) : $value;
            unset($GLOBALS['__bcc_bc_cached'][$userId]);

            return true;
        }
    }

    if (!function_exists('delete_user_meta')) {
        function delete_user_meta(int $userId, string $key, mixed $value = ''): bool
        {
            $before = $GLOBALS['__bcc_bc']['before_delete'];
            if ($before !== null) {
                $GLOBALS['__bcc_bc']['before_delete'] = null;
                $before();
            }
            $stored = $GLOBALS['__bcc_bc_meta'][$userId][$key] ?? null;
            if ($stored === null || ($value !== '' && $stored !== stripslashes((string) $value))) {
                return false;
            }
            unset($GLOBALS['__bcc_bc_meta'][$userId][$key], $GLOBALS['__bcc_bc_cached'][$userId]);

            return true;
        }
    }

    if (!function_exists('wp_cache_delete')) {
        function wp_cache_delete(int|string $key, string $group = ''): bool
        {
            if ($group === 'user_meta') {
                unset($GLOBALS['__bcc_bc_cached'][$key]);
            }

            return true;
        }
    }

    if (!function_exists('wp_slash')) {
        function wp_slash(string $value): string
        {
            return addslashes($value);
        }
    }

    if (!function_exists('wp_json_encode')) {
        function wp_json_encode(mixed $data): string|false
        {
            return json_encode($data);
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            return $default;
        }
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = [])
            {
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }
        }
    }

    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var array<string, string> */
            public array $headers = [];

            public function __construct(private mixed $data = null, private int $status = 200)
            {
            }

            public function get_data(): mixed
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function header(string $name, string $value): void
            {
                $this->headers[$name] = $value;
            }
        }
    }
}

namespace BCC\Core\Security {
    if (!class_exists(Throttle::class, false)) {
        final class Throttle
        {
            public static function allow(string $action, int $limit = 0, int $window = 0, ?string $key = null): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            public static function instance(): self
            {
                return new self();
            }

            public function badgesService(): Services\BadgesService
            {
                $svc = (new \ReflectionClass(Services\BadgesService::class))->newInstanceWithoutConstructor();
                $o   = new \ReflectionObject($svc);
                $o->getProperty('notificationRepo')->setValue($svc, (new \ReflectionClass(Repositories\NotificationRepository::class))->newInstanceWithoutConstructor());
                $o->getProperty('messagesService')->setValue($svc, (new \ReflectionClass(Services\MessagesService::class))->newInstanceWithoutConstructor());

                return $svc;
            }
        }
    }
}
