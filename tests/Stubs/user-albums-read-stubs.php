<?php
/**
 * What UserAlbumsEndpoint::getList() asks before and at the album read, for
 * UserAlbumsReadFailureTest. SUBPROCESS-ONLY: it declares classes other
 * tests load for real. Needs push-delete-and-list-cache-stubs.php first.
 *
 * $GLOBALS['__bcc_albums'] is the album read's answer; null = it did not run.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    final class PeepSoAlbumRepository
    {
        /** @return list<object>|null */
        public static function getAlbumsByOwnerOrUnknown(int $userId, int $limit = 50): ?array
        {
            $GLOBALS['__bcc_albums_asked'][] = $userId;

            return $GLOBALS['__bcc_albums'];
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            $GLOBALS['__bcc_albums_log'][] = [$message, $context];
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class UserSlugResolver
    {
        public static function resolve(string $slug): int
        {
            return $slug === 'pat' ? 41 : 0;
        }
    }

    final class ProfileAccess
    {
        public static function canViewProfile(int $ownerId): bool
        {
            return $GLOBALS['__bcc_albums_profile_open'];
        }

        public static function forbidden(): \WP_REST_Response
        {
            return ApiResponse::error('bcc_forbidden', 'x', 403);
        }
    }

    final class PeepSoFriendGate
    {
        public static function areFriends(int $a, int $b): bool
        {
            return false;
        }
    }
}
