<?php

declare(strict_types=1);

/**
 * Collaborator fakes for the operator-profile take-down: the two REST fields,
 * the staff action's log entry and the wp-admin panel.
 *
 * ⚠ LOAD ONLY IN A SEPARATE PROCESS, BEFORE ANY OF THESE CLASSES IS
 * AUTOLOADED.
 */

namespace {
    final class TakedownWorld
    {
        public static bool $suspended = false;
        public static bool $writeFails = false;
        /** @var array<string, mixed>|null */
        public static ?array $profile = null;
        /** @var list<object> */
        public static array $claims = [];
        /** @var list<array{0: string, 1: int}> */
        public static array $writes = [];
        /** @var list<array{action: string, target: int, meta: array<string, mixed>, type: string}> */
        public static array $audit = [];
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
        }
    }
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            public function __construct(public mixed $data = null, public int $status = 200)
            {
            }

            public function header(string $key, string $value): void
            {
            }
        }
    }
    if (!function_exists('esc_html')) {
        function esc_html(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
    }
    if (!function_exists('esc_url')) {
        function esc_url(string $url): string
        {
            return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        }
    }
    if (!function_exists('wp_nonce_field')) {
        function wp_nonce_field(string $action): void
        {
            echo '<input type="hidden" name="_wpnonce" value="' . $action . '">';
        }
    }
    if (!function_exists('wp_get_attachment_image_url')) {
        function wp_get_attachment_image_url(int $id, string $size = 'thumbnail'): string
        {
            return 'https://bcc.test/logo-' . $id . '.png';
        }
    }
}

namespace BCC\Trust\Core {
    /** Only what the moderation router needs before it picks a view. */
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function moderationService(): object
        {
            return new class {
                public function setOperatorProfileHidden(int $userId, bool $hidden): void
                {
                    \TakedownWorld::$writes[] = [$hidden ? 'hide' : 'unhide', $userId];
                }
            };
        }
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function is_not_suspended(int $userId, bool $adminBypass = true): bool
        {
            return !\TakedownWorld::$suspended;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class ApiResponse
    {
        /** @param mixed $data */
        public static function ok($data, int $status = 200): \WP_REST_Response
        {
            return new \WP_REST_Response($data, $status);
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null): void
        {
            \TakedownWorld::$audit[] = ['action' => $action, 'target' => (int) $targetId, 'meta' => $meta, 'type' => (string) $targetType];
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        /** @return list<object> */
        public static function listVerifiedValidatorPagesForUser(int $userId, int $limit): array
        {
            return \TakedownWorld::$claims;
        }
    }

    final class OperatorProfileRepository
    {
        public const PROFILE_FIELDS = ['brand_name', 'bio', 'website_url', 'x_url', 'discord_url', 'telegram_url'];

        /** @param array<string, mixed> $profile */
        public static function hasContent(array $profile): bool
        {
            foreach (self::PROFILE_FIELDS as $field) {
                if (($profile[$field] ?? '') !== '') {
                    return true;
                }
            }

            return ($profile['logo_attachment_id'] ?? null) !== null;
        }

        /** @return array<string, mixed>|null */
        public function findProfileForUser(int $userId): ?array
        {
            return \TakedownWorld::$profile;
        }

        /**
         * @param list<int> $pageIds
         * @return array<int, array<string, string|null>>
         */
        public function findOverridesForUser(int $userId, array $pageIds): array
        {
            return [];
        }

        public function hide(int $userId): bool
        {
            \TakedownWorld::$writes[] = ['hide', $userId];
            return !\TakedownWorld::$writeFails;
        }

        public function unhide(int $userId): bool
        {
            \TakedownWorld::$writes[] = ['unhide', $userId];
            return !\TakedownWorld::$writeFails;
        }
    }
}

namespace BCC\Trust\Onchain\REST {
    function get_current_user_id(): int
    {
        return 7;
    }
}

namespace BCC\Trust\Core\Services\Admin {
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
