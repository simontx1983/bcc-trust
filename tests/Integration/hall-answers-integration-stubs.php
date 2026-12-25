<?php

/**
 * HallAnswersForOutsidersIntegrationTest: the REST request and response (with
 * its headers), and PeepSo's writer over the real membership table. Load only
 * in a separate process.
 */

declare(strict_types=1);

namespace {
    final class WP_REST_Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private array $params = [])
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }

    final class WP_REST_Response
    {
        /** @param array<string, string> $headers */
        public function __construct(private mixed $data = null, private int $status = 200, private array $headers = [])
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

        public function header(string $key, string $value, bool $replace = true): void
        {
            $this->headers[$key] = $value;
        }

        /** @return array<string, string> */
        public function get_headers(): array
        {
            return $this->headers;
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoGroupWriter
    {
        public static function join(int $userId, int $groupId): bool
        {
            global $wpdb;
            return $wpdb->insert($wpdb->prefix . 'peepso_group_members', ['gm_user_id' => $userId, 'gm_group_id' => $groupId, 'gm_user_status' => 'member']) !== false;
        }

        public static function leave(int $userId, int $groupId): bool
        {
            global $wpdb;
            return $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$wpdb->prefix}peepso_group_members` WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status <> 'banned'",
                $userId,
                $groupId
            )) !== false;
        }
    }
}

namespace {
    // Signed-in user, throttle and suspension: $GLOBALS['__bcc_susp_fixture'].
    require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
    // get_post() and the caches over the real rows.
    require_once __DIR__ . '/blog-tab-visibility-integration-stubs.php';

    if (!function_exists('delete_user_meta')) {
        function delete_user_meta(int $userId, string $key, mixed $value = ''): bool
        {
            return true;
        }
    }
}
