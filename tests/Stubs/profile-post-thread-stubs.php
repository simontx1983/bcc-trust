<?php
/**
 * ProfilePostThreadIntegrationTest ONLY: PeepSo's two member classes over its
 * own tables (level and blocks), and members with a handle.
 *
 * ⚠ Loaded from setUp() of a suite that runs in separate processes, and
 * BEFORE blog-activity-row-stubs.php: the first definition wins.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            $value = $key === 'bcc_handle' ? 'm' . $userId : '';

            return $single ? $value : ($value === '' ? [] : [$value]);
        }
    }

    if (!function_exists('get_userdata')) {
        function get_userdata(int $userId)
        {
            return $userId > 0 ? (object) [
                'ID' => $userId, 'display_name' => 'U' . $userId, 'user_login' => 'u' . $userId,
                'user_nicename' => 'u' . $userId, 'user_registered' => '2026-01-01 00:00:00', 'roles' => ['subscriber'],
            ] : false;
        }
    }

    if (!class_exists('PeepSoUser', false)) {
        final class PeepSoUser
        {
            private function __construct(private readonly int $userId)
            {
            }

            public static function get_instance(int $userId): self
            {
                return new self($userId);
            }

            public function get_profile_accessibility(): string
            {
                global $wpdb;

                return (string) ($wpdb->get_var($wpdb->prepare("SELECT usr_profile_acc FROM {$wpdb->prefix}peepso_users WHERE usr_id = %d", $this->userId)) ?? '10');
            }

            public function get_user_role(): string
            {
                return 'member';
            }
        }
    }

    if (!class_exists('PeepSoUserSearch', false)) {
        /** PeepSo's own rule: "Members" and wider, or oneself, and no block either way. */
        final class PeepSoUserSearch
        {
            /** @var list<int> */
            public array $results = [];

            /** @param array{include?: list<int>} $args */
            public function __construct(array $args = [], ?int $userId = null, string $search = '')
            {
                global $wpdb;
                $viewer = get_current_user_id();
                foreach ($args['include'] ?? [] as $id) {
                    $level   = (int) PeepSoUser::get_instance($id)->get_profile_accessibility();
                    $blocked = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT COUNT(*) FROM {$wpdb->prefix}peepso_blocks WHERE (blk_user_id = %d AND blk_blocked_id = %d) OR (blk_user_id = %d AND blk_blocked_id = %d)",
                        $viewer,
                        $id,
                        $id,
                        $viewer
                    ));
                    if ($id === $viewer || ($level <= 20 && $blocked === 0)) {
                        $this->results[] = $id;
                    }
                }
            }
        }
    }

    require_once __DIR__ . '/blog-activity-row-stubs.php';
}
