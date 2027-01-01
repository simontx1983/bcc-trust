<?php
/**
 * Stubs for UrgentReportMailerTest. Subprocess-only.
 *
 * $GLOBALS['__urm']: allow bool, queue bool|\Throwable, sent bool, origin string|null (what each answers);
 *                    throttle, jobs, mails, logs, hooks (what was asked of each)
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
        {
            $GLOBALS['__urm']['throttle'][] = [$limit, $window, $key];

            return $GLOBALS['__urm']['allow'];
        }
    }
}

namespace BCC\Core\Cron {
    final class AsyncDispatcher
    {
        /** @param list<mixed> $args */
        public static function enqueueAsync(string $hook, array $args, string $group): bool
        {
            if ($GLOBALS['__urm']['queue'] instanceof \Throwable) {
                throw $GLOBALS['__urm']['queue'];
            }
            $GLOBALS['__urm']['jobs'][] = [$hook, $args];

            return $GLOBALS['__urm']['queue'];
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void { $GLOBALS['__urm']['logs'][] = $context; }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void { $GLOBALS['__urm']['counted'][] = $context['type'] ?? ''; }
    }
}

namespace BCC\Core\Support {
    final class FrontendOriginConfig
    {
        public static function canonical(): ?string { return $GLOBALS['__urm']['origin']; }
    }
}

namespace {
    defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__urm']['hooks'][$hook] = [$callback, $priority, $args];

        return true;
    }

    function wp_mail(string $to, string $subject, string $body): bool
    {
        $GLOBALS['__urm']['mails'][] = [$to, $subject, $body];

        return $GLOBALS['__urm']['sent'];
    }

    function get_option(string $name, mixed $default = false): mixed { return $name === 'admin_email' ? 'staff@example.test' : $default; }
    function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . $path; }
    function wp_using_ext_object_cache(): bool { return false; }
    function get_transient(string $key): mixed { return false; }
    function set_transient(string $key, mixed $value, int $ttl = 0): bool { return true; }
}
