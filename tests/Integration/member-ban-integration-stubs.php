<?php

declare(strict_types=1);

/**
 * What the REAL bcc-core Permissions and the REAL SuspendedWriteGate need
 * besides the harness: who is an administrator, and WordPress's response
 * object. Required from setUp() of a separate-process class, never at file
 * scope.
 */

namespace BCC\Core\Permissions {
    if (!function_exists(__NAMESPACE__ . '\\user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return $capability === 'manage_options' && in_array($userId, $GLOBALS['bcc_itest_admins'] ?? [], true);
        }
    }
}

namespace {
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @param mixed $data */
            public function __construct(private $data = null, private int $status = 200)
            {
            }

            /** @return mixed */
            public function get_data()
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
}
