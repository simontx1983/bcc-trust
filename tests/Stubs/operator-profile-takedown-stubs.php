<?php

declare(strict_types=1);

/**
 * Collaborator fakes for the operator-profile take-down: the two REST fields,
 * the staff action's log entry and the wp-admin panel. Also the operator's
 * own saves ({@see \BCC\Trust\Onchain\Tests\Unit\OperatorLinksTest}).
 *
 * ⚠ LOAD ONLY IN A SEPARATE PROCESS, BEFORE ANY OF THESE CLASSES IS
 * AUTOLOADED.
 */

namespace {
    final class TakedownWorld
    {
        public static bool $suspended = false;
        public static bool $writeFails = false;
        /** The read that does not run: 'profile', 'overrides' or ''. */
        public static string $unreadable = '';
        /** @var list<int> */
        public static array $deletedPictures = [];
        /** @var array<string, mixed>|null */
        public static ?array $profile = null;
        /** @var array<int, array<string, string|null>> the operator's page overrides, by page id */
        public static array $overrides = [];
        /** @var list<object> */
        public static array $claims = [];
        /** @var list<array{0: string, 1: int, 2?: array<string, string|null>}> */
        public static array $writes = [];
        /** @var list<array{action: string, target: int, meta: array<string, mixed>, type: string, user?: int}> */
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

        /** @param array<string, mixed>|null $data */
        public static function error(string $code, string $message, int $status, ?array $data = null): \WP_REST_Response
        {
            return new \WP_REST_Response(['code' => $code, 'data' => $data], $status);
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): void
        {
            \TakedownWorld::$audit[] = ['action' => $action, 'target' => (int) $targetId, 'meta' => $meta, 'type' => (string) $targetType]
                + ($userId === null ? [] : ['user' => $userId]);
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
        public const PROFILE_FIELDS = ['brand_name', 'bio', 'website_url', 'x_url', 'discord_url', 'telegram_url', 'youtube_url', 'links'];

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
            if (\TakedownWorld::$unreadable === 'profile') {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'planted');
            }
            return \TakedownWorld::$profile;
        }

        /**
         * @param list<int> $pageIds
         * @return array<int, array<string, string|null>>
         */
        public function findOverridesForUser(int $userId, array $pageIds): array
        {
            if (\TakedownWorld::$unreadable === 'overrides') {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'planted');
            }
            return array_intersect_key(\TakedownWorld::$overrides, array_flip($pageIds));
        }

        /** @param array<string, string> $fields */
        public function updateProfile(int $userId, array $fields): bool
        {
            \TakedownWorld::$writes[] = ['shared', $userId, $fields];
            return !\TakedownWorld::$writeFails;
        }

        /** @param array<string, string|null> $fields */
        public function updatePageOverrides(int $userId, int $pageId, array $fields): bool
        {
            \TakedownWorld::$writes[] = ['page', $pageId, $fields];
            return !\TakedownWorld::$writeFails;
        }

        public function setLogoAttachment(int $userId, ?int $attachmentId): bool
        {
            \TakedownWorld::$writes[] = ['logo', $userId];
            return !\TakedownWorld::$writeFails;
        }

        public function deletePageOverrides(int $pageId): bool
        {
            \TakedownWorld::$writes[] = ['reset', $pageId];
            return !\TakedownWorld::$writeFails;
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

namespace BCC\Trust\Onchain\Services {
    final class ValidatorPageOperatorAuthority
    {
        public const DECISION_OPERATOR = 'operator';

        /** @return array{decision: string} */
        public static function decide(int $pageId, int $userId): array
        {
            return ['decision' => self::DECISION_OPERATOR];
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit, int $window, ?string $key = null): bool
        {
            return true;
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function audit(string $event, array $context = []): void
        {
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class BlogCoverImageWriter
    {
        /**
         * @param  array<string, mixed> $file
         * @return array{ok: true, attachment_id: int, url: string}
         */
        public function upload(int $userId, array $file): array
        {
            return ['ok' => true, 'attachment_id' => 4343, 'url' => 'https://bcc.test/logo-4343.png'];
        }
    }
}

namespace BCC\Trust\Onchain\REST {
    function wp_delete_attachment(int $id, bool $force = false): void
    {
        \TakedownWorld::$deletedPictures[] = $id;
    }
    function sanitize_text_field(string $text): string
    {
        return strip_tags($text);
    }
    function sanitize_textarea_field(string $text): string
    {
        return strip_tags($text);
    }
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
