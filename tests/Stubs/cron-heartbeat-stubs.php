<?php
/**
 * A small hook runner, options, and the services behind Plugin, for
 * CronHeartbeatTest and CronHeartbeatOtherJobsTest. Load only in a separate
 * process.
 */

declare(strict_types=1);

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', '/');
    }

    final class HeartbeatWorld
    {
        /** @var array<string, array<int, list<callable>>> */
        public static array $hooks = [];
        /** @var list<string> */
        public static array $firing = [];
        /** @var array<string, mixed> */
        public static array $options = [];
        /** @var list<list<string>> */
        public static array $primed = [];
        /** @var list<string> */
        public static array $logs = [];
        /** @var list<string> */
        public static array $metrics = [];
        /** What the rank service of the job answers; a Throwable is thrown, a Closure is run. */
        public static mixed $ending = null;

        public static function finish(): mixed
        {
            if (self::$ending instanceof \Throwable) {
                throw self::$ending;
            }
            if (self::$ending instanceof \Closure) {
                return (self::$ending)();
            }
            return self::$ending;
        }
    }

    function add_action(string $hook, callable $cb, int $priority = 10, int $args = 1): bool
    {
        HeartbeatWorld::$hooks[$hook][$priority][] = $cb;
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $byPriority = HeartbeatWorld::$hooks[$hook] ?? [];
        ksort($byPriority);
        HeartbeatWorld::$firing[] = $hook;
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as $cb) {
                $cb(...$args);
            }
        }
        // Like WordPress: a callback that throws leaves its hook on the stack.
        array_pop(HeartbeatWorld::$firing);
    }

    function current_action(): string|false
    {
        return end(HeartbeatWorld::$firing);
    }

    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        if ($hook !== 'bcc_expected_cron_hooks') {
            return $value;
        }
        $registry = require dirname(__DIR__, 2) . '/includes/cron-hooks.php';
        return $registry['recurring'];
    }

    function update_option(string $name, mixed $value, mixed $autoload = null): bool
    {
        HeartbeatWorld::$options[$name] = $value;
        return true;
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return HeartbeatWorld::$options[$name] ?? $default;
    }

    function delete_option(string $name): bool
    {
        unset(HeartbeatWorld::$options[$name]);
        return true;
    }

    /** @param list<string> $names */
    function wp_prime_option_caches(array $names): void
    {
        HeartbeatWorld::$primed[] = $names;
    }

    /** @return array<string, array{interval: int}> */
    function wp_get_schedules(): array
    {
        return ['daily' => ['interval' => 86400]];
    }

    function wp_next_scheduled(string $hook): int
    {
        return 1;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            \HeartbeatWorld::$logs[] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            \HeartbeatWorld::$logs[] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
        }
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics
    {
        public static function record(string $subsystem, string $event): void
        {
            \HeartbeatWorld::$metrics[] = $subsystem . '.' . $event;
        }
    }
}

namespace BCC\Trust\Core {
    /** Every service is this one object: the job's own method ends as scripted. */
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        /** @param array<int, mixed> $args */
        public function __call(string $name, array $args): mixed
        {
            return match ($name) {
                'apprenticeReadinessService', 'rankPromotionEngine', 'pollService',
                'stewardshipSweepService', 'tierSnapshotService',
                'attestationScoreSynthesis', 'pageReadModelRepository',
                'readModelHealthRepository' => $this,
                'getDriftedPageIds' => [],
                'runConfirmationSweep', 'runDailyEvaluate', 'closeDuePolls',
                'run', 'runDailySnapshot',
                'runDecaySweep', 'runFullSync' => \HeartbeatWorld::finish(),
                'notificationRepository' => new \BCC\Trust\Core\Repositories\NotificationRepository(),
                'digestService' => new \BCC\Trust\Core\Services\DigestService(
                    new \BCC\Trust\Core\Repositories\NotificationRepository()
                ),
            };
        }
    }
}
