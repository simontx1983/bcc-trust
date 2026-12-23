<?php
/**
 * What the reaction endpoints (stoke, comment stoke, helpful mark) need around
 * the gate, on top of group-interaction-gate-stubs.php. Load this file FIRST:
 * the endpoints set a header on the response.
 *
 * Load only from #[RunTestsInSeparateProcesses] classes.
 */

declare(strict_types=1);

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $key, int $limit, int $window): bool
        {
            return true;
        }
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function is_not_suspended(?int $userId = null, bool $allowAdminBypass = true): bool
        {
            return true;
        }

        public static function is_admin(): bool
        {
            return false;
        }
    }
}

namespace BCC\Trust\Core\Support {
    /** The legacy reaction counts beside the stoke fields; not under test. */
    final class ReactionStateComposer
    {
        /** @return array<string, mixed> */
        public static function compose(int $actId, int $viewerId, string $grammar): array
        {
            return [];
        }
    }
}

namespace {
    function get_current_user_id(): int
    {
        return (int) $GLOBALS['__bcc_reactor'];
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return $default;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['__bcc_reaction_events'][] = $hook;
    }

    class WP_REST_Request
    {
        public function __construct(private int $id)
        {
        }

        public function get_param(string $key): mixed
        {
            return $key === 'id' ? $this->id : null;
        }
    }

    class WP_REST_Response
    {
        public function __construct(public mixed $data = null, public int $status = 200)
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

        public function header(string $key, string $value): void
        {
        }
    }
}
