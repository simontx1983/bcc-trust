<?php

declare(strict_types=1);

/**
 * MemberReviewAccessTest: the world around a review of a member, on top of
 * the vouch world (attestation-target-stubs.php: who exists, whose profile
 * the viewer may open, who has a block with them).
 *
 * Load only in a separate process, BEFORE the real classes autoload. What is
 * declared here must come before the vouch world is required, because its
 * versions of Plugin, ProfileAccess and PeepSoBlockRepository are guarded and
 * the first declaration wins.
 */

namespace {
    final class MemberReviewWorld
    {
        public static int $viewer = 0;
        /** @var list<array{int, int, string}> author, page id, grade of each createReview() */
        public static array $created = [];
        /** @var list<array{int, int}> author, page id of each removeReview() */
        public static array $removed = [];
        /** @var list<int> members a self-page was provisioned for */
        public static array $provisioned = [];
        /** One block read per entry: 'one' (a pair) or 'many' (a page of cards). @var list<string> */
        public static array $blockReads = [];
        /** One batched profile read per entry. @var list<string> */
        public static array $profileBatches = [];
        /** @var list<int> profiles asked about one at a time */
        public static array $profileReads = [];
        /** The batched block read fails. */
        public static bool $batchUnreadable = false;
        /** @var array<string, mixed> the object cache, "group/key" => value */
        public static array $cache = [];

        public static function reset(): void
        {
            self::$viewer = 0;
            self::$created = self::$removed = self::$provisioned = self::$blockReads = [];
            self::$profileBatches = self::$profileReads = self::$cache = [];
            self::$batchUnreadable = false;
        }
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return MemberReviewWorld::$viewer;
        }
    }
    if (!function_exists('wp_cache_get')) {
        /** @return mixed */
        function wp_cache_get(string $key, string $group = '')
        {
            return MemberReviewWorld::$cache[$group . '/' . $key] ?? false;
        }
    }
    if (!function_exists('wp_cache_set')) {
        function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool
        {
            MemberReviewWorld::$cache[$group . '/' . $key] = $value;

            return true;
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            return $default;
        }
    }

    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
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
    }
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            public function __construct(private mixed $data = null, private int $status = 200)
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
            }
        }
    }
}

namespace BCC\Core\Security {
    final class Throttle
    {
        public static function allow(string $action, int $limit, int $window, string $key = ''): bool
        {
            return true;
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoBlockRepository
    {
        public static function isMutuallyBlockedOrUnknown(int $userA, int $userB): ?bool
        {
            \MemberReviewWorld::$blockReads[] = 'one';

            return array_key_exists($userB, \AttestTargetWorld::$blocked) ? \AttestTargetWorld::$blocked[$userB] : false;
        }

        /**
         * @param list<int> $otherIds
         * @return array<int, true>|null
         */
        public static function getMutuallyBlockedSetOrUnknown(int $userId, array $otherIds): ?array
        {
            \MemberReviewWorld::$blockReads[] = 'many';
            if (\MemberReviewWorld::$batchUnreadable) {
                return null;
            }

            return array_fill_keys(array_filter($otherIds, static fn (int $id): bool => (\AttestTargetWorld::$blocked[$id] ?? false) === true), true);
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class ProfileAccess
    {
        public static function canViewProfile(int $ownerId): bool
        {
            \MemberReviewWorld::$profileReads[] = $ownerId;

            return \AttestTargetWorld::$viewable[$ownerId] ?? true;
        }

        /**
         * @param list<int> $userIds
         * @return list<int>
         */
        public static function filterVisible(array $userIds, bool $applySearchOptOut = true): array
        {
            \MemberReviewWorld::$profileBatches[] = $applySearchOptOut ? 'search' : 'list';

            return array_values(array_filter($userIds, static fn (int $id): bool => \AttestTargetWorld::$viewable[$id] ?? true));
        }

        public static function viewerIsExemptFromVisibility(): bool
        {
            return \AttestTargetWorld::$admin;
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        private static ?self $instance = null;

        public static function instance(): self
        {
            return self::$instance ??= new self();
        }

        /** Every voter is an Apprentice or higher. */
        public function rankStateRepository(): object
        {
            return new class {
                public function getForUser(int $userId): object
                {
                    return (object) ['user_id' => $userId];
                }
            };
        }

        /** A self-page belongs to its member; any other page to member 42. */
        public function pageOwnerResolver(): object
        {
            return new class {
                /** @return list<int> */
                public function ownersOrFail(int $pageId): array
                {
                    return [Services\MemberSelfPageService::ownerOfSelfPage($pageId) ?: 42];
                }
            };
        }

        public function memberSelfPageService(): object
        {
            return new class {
                public function ensureSelfPage(int $userId): int
                {
                    \MemberReviewWorld::$provisioned[] = $userId;

                    return Services\MemberSelfPageService::selfPageId($userId);
                }
            };
        }

        public function postsService(): object
        {
            return new class {
                /** @return array<string, mixed> */
                public function createReview(int $authorId, int $pageId, string $grade, string $body): array
                {
                    \MemberReviewWorld::$created[] = [$authorId, $pageId, $grade];

                    return ['ok' => true, 'page_id' => $pageId];
                }

                /** @return array<string, mixed> */
                public function removeReview(int $authorId, int $pageId): array
                {
                    \MemberReviewWorld::$removed[] = [$authorId, $pageId];

                    return ['ok' => true, 'page_id' => $pageId];
                }
            };
        }
    }
}

namespace {
    require_once __DIR__ . '/attestation-target-stubs.php';
}
