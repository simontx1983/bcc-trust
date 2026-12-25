<?php

declare(strict_types=1);

/**
 * For LiftBanIntegrationTest: the staff action's own WordPress calls, and what
 * was written to the admin log. The listeners and the actions fired are those
 * of peepso-ban-expiry-stubs.php. Load only in a separate process.
 */

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $data */
        public static function log(string $action, ?int $targetId = null, array $data = [], ?string $targetType = null): void
        {
            $GLOBALS['bcc_itest_audit'][] = [$action, $targetId, $data['admin_id'] ?? null, $targetType];
        }
    }
}

namespace BCC\Trust\Core\Services\Admin {
    function do_action(string $hook, mixed ...$args): void
    {
        \BCC\Trust\Core\Integration\do_action($hook, ...$args);
    }
    function get_current_user_id(): int
    {
        return 99;
    }
    function wp_get_current_user(): object
    {
        return (object) ['display_name' => 'A Staff Member'];
    }
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

namespace BCC\Trust\Core\Admin {
    function user_can(int $userId, string $capability): bool
    {
        return false;
    }
    function get_user_meta(int $userId, string $key, bool $single): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $userId, $key));
    }
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
