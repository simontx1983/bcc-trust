<?php

declare(strict_types=1);

/**
 * The world of GoneHandlesTest. Load it FIRST, in a separate process: it
 * brings the REAL GoneHandleRepository before account-prehijack-stubs.php
 * can put its stand-in there, and a Logger that keeps the context.
 *
 *   $GLOBALS['__bcc_gh']['log']     list of [level, message, context]
 *   $GLOBALS['__bcc_gh']['created'] how often the table was created
 *   $GLOBALS['__bcc_gh']['create_fails'] the creation leaves no table
 *   $GLOBALS['wpdb']                a GoneHandlesWpdb
 */

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        private static function keep(string $level, string $message, array $context): void
        {
            $GLOBALS['__bcc_gh']['log'][] = [$level, $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function audit(string $message, array $context = []): void
        {
            self::keep('audit', $message, $context);
        }

        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
            self::keep('info', $message, $context);
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            self::keep('warning', $message, $context);
        }

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            self::keep('error', $message, $context);
        }
    }
}

namespace {
    /**
     * wpdb over one table and the user meta of account-prehijack-stubs.php.
     * As the real one: query() answers the number of rows or false, a failed
     * statement sets last_error, and a bail before the flush sets nothing and
     * leaves the previous rows behind.
     */
    final class GoneHandlesWpdb
    {
        public string $prefix     = 'wp_';
        public string $usermeta   = 'wp_usermeta';
        public string $last_error = '';
        /** @var mixed */
        public $last_result = [];

        /** @var array<string, true>|null null = the table doesn't exist */
        public ?array $gone = [];
        public int $failInserts = 0;
        public bool $failList = false;
        public bool $failDeletes = false;
        public bool $failMeta = false;
        public bool $bail = false;
        /** @var list<string> */
        public array $statements = [];
        /** @var list<mixed> */
        private array $args = [];

        public function prepare(string $sql, mixed ...$args): string
        {
            $this->args = $args;
            return $sql;
        }

        public function query(string $sql): int|false
        {
            $this->statements[] = $sql;
            if ($this->bail) {
                return false;
            }
            $this->last_error  = '';
            $this->last_result = [];

            if (str_contains($sql, 'FROM wp_usermeta')) {
                if ($this->failMeta) {
                    return $this->fail('Lost connection to MySQL server during query');
                }
                [$userId, $current, $retired] = $this->args;
                $rows = [];
                foreach ([$current, $retired] as $key) {
                    foreach (bcc_hri_values((int) $userId, (string) $key) as $value) {
                        $rows[] = (object) ['meta_value' => $value];
                    }
                }
                $this->last_result = $rows;
                return count($rows);
            }

            if (!str_contains($sql, 'wp_bcc_gone_handles')) {
                throw new \LogicException('unexpected statement: ' . $sql);
            }
            if ($this->gone === null) {
                return $this->fail("Table 'site.wp_bcc_gone_handles' doesn't exist");
            }
            if (str_starts_with($sql, 'INSERT IGNORE')) {
                if ($this->failInserts > 0) {
                    $this->failInserts--;
                    return $this->fail('Lock wait timeout exceeded');
                }
                foreach ($this->args as $fingerprint) {
                    $this->gone[(string) $fingerprint] = true;
                }
                return count($this->args);
            }
            if (str_starts_with($sql, 'DELETE FROM')) {
                if ($this->failDeletes) {
                    return $this->fail('Lock wait timeout exceeded');
                }
                foreach ($this->args as $fingerprint) {
                    unset($this->gone[(string) $fingerprint]);
                }
                return count($this->args);
            }
            if ($this->failList) {
                return $this->fail('Lost connection to MySQL server during query');
            }
            if (isset($this->gone[(string) $this->args[0]])) {
                $this->last_result = [(object) ['fingerprint' => $this->args[0]]];
            }
            return count($this->last_result);
        }

        private function fail(string $error): false
        {
            $this->last_error = $error;
            return false;
        }
    }

    function bcc_trust_create_gone_handles_table(): void
    {
        $GLOBALS['__bcc_gh']['created']++;
        if (empty($GLOBALS['__bcc_gh']['create_fails'])) {
            $GLOBALS['wpdb']->gone = [];
        }
    }

    class_exists(\BCC\Trust\Core\Repositories\GoneHandleRepository::class);
}
