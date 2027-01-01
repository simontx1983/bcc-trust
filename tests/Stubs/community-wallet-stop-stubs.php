<?php
/**
 * revocation-fail-safe-stubs plus a WP-CLI that records what it was told.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses).
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/revocation-fail-safe-stubs.php';

    /** What WP-CLI does when a command ends early. */
    final class BccCliHalt extends \RuntimeException
    {
    }

    if (!class_exists('WP_CLI', false)) {
        final class WP_CLI
        {
            /** @var list<string> */
            public static array $out = [];
            /** @var (\Closure(): void)|null runs while the question is open; null: nobody says yes */
            public static ?\Closure $onConfirm = null;

            public static function log(string $m): void
            {
                self::$out[] = $m;
            }

            public static function success(string $m): void
            {
                self::$out[] = 'Success: ' . $m;
            }

            public static function error(string $m): void
            {
                self::$out[] = 'Error: ' . $m;
                throw new \BccCliHalt($m);
            }

            /** @param array<string, string> $assoc */
            public static function confirm(string $question, array $assoc = []): void
            {
                self::$out[] = $question;
                if (self::$onConfirm === null) {
                    throw new \BccCliHalt('no');
                }
                (self::$onConfirm)();
            }
        }
    }
}
