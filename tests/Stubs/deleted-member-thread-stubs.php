<?php

declare(strict_types=1);

/**
 * DeletedMemberThreadTest: what the inbox and thread reads need on top of
 * the DmWorld stubs. Load in a separate process, before MessagesService.
 */

namespace {
    require_once __DIR__ . '/dm-thread-stubs.php';

    if (!function_exists('wp_strip_all_tags')) {
        function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
        {
            return trim(strip_tags($text));
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoMediaCache
    {
        /**
         * @param list<int> $userIds
         * @return array<int, string>
         */
        public static function avatarUrlBulk(array $userIds): array
        {
            return [];
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    /** A row for everyone who has an account; a deleted member has none. */
    final class UserMiniRepository
    {
        /**
         * @param list<int> $userIds
         * @return array<int, array{handle: string, display_name: string, user_login: string}>
         */
        public function getRowsByIds(array $userIds): array
        {
            $rows = [];
            foreach ($userIds as $id) {
                if ($id > 0 && !isset(\DmWorld::$noAccount[$id])) {
                    $rows[$id] = ['handle' => "member{$id}", 'display_name' => "Member {$id}", 'user_login' => "member{$id}"];
                }
            }
            return $rows;
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class PublicIdentity
    {
        public static function handle(int $userId, mixed $handle): string
        {
            return (string) $handle;
        }

        public static function visibleName(int $userId, mixed $displayName, mixed $login, string $handle): string
        {
            return (string) $displayName;
        }
    }

    final class CacheGeneration
    {
        public static function bump(string $key, string $group): void {}
    }
}
