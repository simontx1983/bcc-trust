<?php

/**
 * DegradationMetrics as a request sees it while another one counts at the
 * same moment: each record() moves the counter by two.
 */

declare(strict_types=1);

namespace BCC\Core\Observability;

if (!class_exists(DegradationMetrics::class, false)) {
    final class DegradationMetrics
    {
        public static function record(string $subsystem, string $event = 'activation'): void
        {
            $GLOBALS['__bcc_two_at_once'][$subsystem][$event] = self::readEvent($subsystem, $event, 0) + 2;
        }

        public static function readEvent(string $subsystem, string $event, int $timestamp): int
        {
            return (int) ($GLOBALS['__bcc_two_at_once'][$subsystem][$event] ?? 0);
        }
    }
}
