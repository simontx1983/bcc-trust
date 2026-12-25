<?php
/**
 * What CronHeartbeatOtherJobsTest needs next to cron-heartbeat-stubs.php: a
 * lock that can be held, and the services behind the callbacks in
 * bcc-trust.php. Each service ends as HeartbeatWorld::$ending says. Load only
 * in a separate process.
 */

declare(strict_types=1);

namespace {
    final class JobsWorld
    {
        public static bool $lockFree = true;
        /** The table size a COUNT(*) answers; null = the count fails. */
        public static ?int $rows = 7;
    }

    function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): bool
    {
        return true;
    }

    function wp_schedule_event(int $at, string $schedule, string $hook): bool
    {
        return true;
    }

    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('UTC');
    }

    function wp_clear_scheduled_hook(string $hook): int
    {
        return 0;
    }

    /** Empty tables, and a Helius table whose size can be unreadable. */
    final class JobsWpdb
    {
        public string $prefix     = 'wp_';
        public string $usermeta   = 'wp_usermeta';
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            return $sql;
        }

        /** Every table is empty; a COUNT(*) answers JobsWorld::$rows. */
        public function query(string $sql): int|false
        {
            $count             = str_contains($sql, 'COUNT(*)');
            $failed            = $count && JobsWorld::$rows === null;
            $this->last_error  = $failed ? 'failed' : '';
            $this->last_result = $count && !$failed ? [(object) ['n' => (string) JobsWorld::$rows]] : [];
            return $failed ? false : count($this->last_result);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $this->query($sql);
            return $this->last_result;
        }

        public function get_var(string $sql): string
        {
            return '2026-01-01 00:00:00.000000';
        }

        /** The digest's opted-in members: nobody. @return list<string> */
        public function get_col(string $sql): array
        {
            return [];
        }
    }
}

namespace BCC\Core\DB {
    final class DB
    {
        public static function table(string $name): string
        {
            return 'wp_bcc_' . $name;
        }
    }

    final class AdvisoryLock
    {
        public static function acquire(string $key, int $timeout = 0): bool
        {
            return \JobsWorld::$lockFree;
        }

        public static function release(string $key): void
        {
        }
    }
}

namespace BCC\Trust\Onchain {
    final class OnchainPlugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function gatedGroupProvisioningService(): self
        {
            return $this;
        }

        public function processRequested(): mixed
        {
            return \HeartbeatWorld::finish();
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorStepUpService
    {
        public static function purgeExpired(): mixed
        {
            return \HeartbeatWorld::finish();
        }
    }

    final class RelationshipLogHealthCheck
    {
        public const HOOK = 'bcc_validator_relationship_log_health';

        public static function run(): mixed
        {
            return \HeartbeatWorld::finish();
        }
    }
}
