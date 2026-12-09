<?php
/**
 * A Plugin double for HallsJoinEndpointReasonCodeTest: its hallsService()
 * answers joinHall() from a fixture, so the test reaches the endpoint's
 * forwarding of a service refusal without the real service graph.
 *
 * ⚠ Loaded ONLY inside a PHPUnit subprocess, AFTER
 * tests/Stubs/suspension-gate-stubs.php (which supplies the throttle,
 * Permissions, get_current_user_id and the WP_REST_* doubles).
 *
 * Fixture ($GLOBALS['__bcc_halls_join_endpoint']):
 *   result  array<string, mixed>  what joinHall() returns
 */

declare(strict_types=1);

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function hallsService(): object
            {
                return new class () {
                    /** @return array<string, mixed> */
                    public function joinHall(int $viewerId, int $groupId): array
                    {
                        /** @var array<string, mixed> $result */
                        $result = $GLOBALS['__bcc_halls_join_endpoint']['result'] ?? [];
                        return $result;
                    }
                };
            }
        }
    }
}
