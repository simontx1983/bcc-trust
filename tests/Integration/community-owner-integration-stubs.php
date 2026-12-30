<?php

/**
 * CommunityOwnerAppointmentIntegrationTest: PeepSo's two group models on the real tables, and the
 * session, password and audit collaborators. Load only in a separate process, after
 * community-cover-integration-stubs.php (get_post() on the real row).
 */

declare(strict_types=1);

namespace {
    function get_userdata(int $userId): object|false
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT ID, user_login, display_name FROM {$wpdb->users} WHERE ID = %d", $userId)) ?? false;
    }

    function user_can(int $userId, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($userId, $GLOBALS['__owner_admins'] ?? [], true);
    }

    function get_avatar_url(int $userId): string
    {
        return '';
    }

    if (!function_exists('clean_post_cache')) {
        // bcc-core forgets the cached community before it moves the owner. There
        // is no post cache here: every read asks the database.
        function clean_post_cache(int $postId): void
        {
        }
    }

    if (!function_exists('do_action')) {
        function do_action(string $hook, mixed ...$args): void
        {
            $GLOBALS['__owner_actions'][] = [$hook, ...$args];
        }
    }

    final class PeepSoGroup
    {
        private ?object $row;

        public function __construct(private int $groupId)
        {
            global $wpdb;
            $this->row = $wpdb->get_row($wpdb->prepare("SELECT ID, post_author FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'peepso-group'", $groupId));
        }

        public function get(string $property): int
        {
            return (int) ($property === 'id' ? $this->row?->ID : $this->row?->post_author);
        }

        /** @param array{owner_id: int} $data */
        public function update(array $data): void
        {
            global $wpdb;
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_author = %d WHERE ID = %d", $data['owner_id'], $this->groupId));
        }
    }

    final class PeepSoGroupUsers
    {
        public function __construct(private int $groupId)
        {
        }

        public function update_members_count(): int
        {
            global $wpdb;

            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}peepso_group_members WHERE gm_group_id = %d AND gm_user_status LIKE 'member%%'",
                $this->groupId
            ));
        }
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
        {
            return false;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class AdminPasswordCheck
    {
        /** @param \WP_REST_Request<array<string, mixed>> $request */
        public static function refusal(\WP_REST_Request $request, int $adminId, string $limitName, string $message): ?array
        {
            return null; // CommunityOwnerAppointmentServiceTest runs the real one
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function logChecked(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): ?int
        {
            $GLOBALS['__owner_audits'][] = [$action, $targetId, $meta['removed_owner_ids'] ?? null];
            return 1;
        }
    }
}
