<?php

/**
 * TransactionGuardTest's doubles: recording Logger and DegradationMetrics,
 * and a $wpdb double that answers the connection probe (TxProbeAnswers) and
 * records every other statement.
 *
 * Loaded ONLY from #[RunTestsInSeparateProcesses] tests, before anything
 * autoloads Logger or DegradationMetrics, so these doubles win in that
 * process.
 */

declare(strict_types=1);

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public static array $lines = [];

            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'error', 'message' => $m, 'context' => $c];
            }

            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'warning', 'message' => $m, 'context' => $c];
            }

            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'info', 'message' => $m, 'context' => $c];
            }
        }
    }
}

namespace BCC\Core\Observability {
    if (!class_exists(DegradationMetrics::class, false)) {
        final class DegradationMetrics
        {
            /** @var list<string> 'subsystem.event' */
            public static array $recorded = [];

            public static function record(string $subsystem, string $event): void
            {
                self::$recorded[] = $subsystem . '.' . $event;
            }
        }
    }
}

namespace {
    if (!class_exists('BccTxGuardWpdb', false)) {
        final class BccTxGuardWpdb
        {
            use \BCC\Trust\Tests\Support\TxProbeAnswers;

            /** @var list<string> every statement except the probe's own */
            public array $sent = [];

            /** START TRANSACTION fails (a driver error). */
            public bool $startFails = false;

            public function query(string $sql): int|false
            {
                $probe = $this->answerTxProbe($sql);
                if ($probe !== null) {
                    return $probe;
                }
                $this->sent[] = $sql;
                if ($sql === 'START TRANSACTION' && $this->startFails) {
                    $this->txOpen     = false;
                    $this->last_error = 'Lost connection to MySQL server during query';
                    return false;
                }
                return 0;
            }
        }
    }
}
