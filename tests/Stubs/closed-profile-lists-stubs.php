<?php
/**
 * Doubles for ClosedProfilesInListsTest: the REAL CardReviewsService,
 * GroupMembersService, GroupJoinRequestService, UserViewService::basicSummary()
 * and ProfileAccess::filterVisible() (over filter-visible-stubs.php), with the
 * reads around them faked at their names.
 *
 * Fixture ($GLOBALS['__bcc_cpl']):
 *   people    list<int> the people in the list, in order
 *   gone      list<int> accounts that no longer exist (no summary)
 *   privacy   PeepSoPrivacy of the community
 *   admins    list<int> ids with manage_options
 *   owner     int the community's owner
 *
 * Safe only inside #[RunTestsInSeparateProcesses]. Required from setUp().
 */

declare(strict_types=1);

namespace {
    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }

    if (!function_exists('apply_filters')) {
        /** @param mixed $value @param mixed ...$args @return mixed */
        function apply_filters(string $hook, $value, ...$args)
        {
            return $value;
        }
    }

    if (!function_exists('user_can')) {
        function user_can(int $userId, string $cap): bool
        {
            return $cap === 'manage_options' && in_array($userId, $GLOBALS['__bcc_cpl']['admins'], true);
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        class Permissions
        {
            public static function is_admin(): bool
            {
                return in_array($GLOBALS['__bcc_fv_viewer'], $GLOBALS['__bcc_cpl']['admins'], true);
            }

            public static function is_not_suspended(?int $user_id = null, bool $allowAdminBypass = true): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            public const PENDING_REQUEST = 'pending_admin';
            public const PENDING_INVITE  = 'pending_user';

            /** @return list<object> */
            public static function listGroupMembers(int $groupId, int $offset, int $limit): array
            {
                return array_map(
                    static fn (int $id): object => (object) ['user_id' => (string) $id, 'role' => 'member', 'joined_at' => '2026-02-03 04:05:06'],
                    $GLOBALS['__bcc_cpl']['people']
                );
            }

            public static function countGroupMembers(int $groupId): int
            {
                return count($GLOBALS['__bcc_cpl']['people']);
            }

            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                return $userId === $GLOBALS['__bcc_cpl']['owner'] ? 'member_owner' : 'member';
            }

            /** @return list<object> */
            public static function listPendingMembers(int $groupId, string $status, int $offset, int $limit): array
            {
                return array_map(
                    static fn (int $id): object => (object) ['user_id' => (string) $id, 'invited_by_id' => null, 'requested_utc' => '1700000000'],
                    $GLOBALS['__bcc_cpl']['people']
                );
            }

            public static function countPendingMembers(int $groupId, string $status): int
            {
                return count($GLOBALS['__bcc_cpl']['people']);
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(VoteRepository::class, false)) {
        final class VoteRepository
        {
            public function countByPageId(int $pageId): int
            {
                return count($GLOBALS['__bcc_cpl']['people']);
            }

            /** @return list<object> */
            public function findByPageIdPaginated(int $pageId, int $perPage, int $offset): array
            {
                $rows = [];
                foreach ($GLOBALS['__bcc_cpl']['people'] as $id) {
                    $rows[] = (object) [
                        'id'            => (string) (7000 + $id),
                        'voter_user_id' => (string) $id,
                        'vote_type'     => '1',
                        'explanation'   => 'Review by ' . $id,
                        'reason'        => null,
                        'created_at'    => '2026-02-03 04:05:06',
                    ];
                }
                return $rows;
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    if (!class_exists(MemberSummaryPrefetcher::class, false)) {
        final class MemberSummaryPrefetcher
        {
            /** @param list<int> $ids @return array<string, mixed> */
            public static function primeFor(array $ids, int $viewerId): array
            {
                return ['primed' => $ids];
            }
        }
    }
    if (!class_exists(MemberCardPrefetcher::class, false)) {
        final class MemberCardPrefetcher
        {
            /** @param list<int> $ids @return array<string, mixed> */
            public static function primeFor(array $ids, int $viewerId): array
            {
                return ['primed' => $ids];
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function reviewReplyService(): object
            {
                return new class {
                    /** @return array<int, mixed> */
                    public function forReviews(int $viewerId, array $reviews, bool $pageMayAnswer = false): array
                    {
                        return [];
                    }
                };
            }

            public function userViewService(): object
            {
                return new class {
                    /** @return array<string, mixed>|null a summary with every field filled */
                    public function getSummary(int $userId, int $viewerId, ?array $prefetched = null): ?array
                    {
                        return in_array($userId, $GLOBALS['__bcc_cpl']['gone'], true) ? null : bcc_cpl_summary($userId);
                    }
                };
            }

            public function groupsService(): object
            {
                return new class {
                    /** @return array{ctx: object, isMember: bool} */
                    public function resolveGroupAccess(int $viewerId, int $groupId): array
                    {
                        return [
                            'ctx' => new \BCC\Trust\Core\ValueObjects\GroupContext(
                                $groupId,
                                \BCC\Trust\Core\ValueObjects\GroupType::User,
                                $GLOBALS['__bcc_cpl']['privacy'],
                                false,
                                null,
                                null,
                                null
                            ),
                            'isMember' => true,
                        ];
                    }
                };
            }

            public function cardViewService(): object
            {
                return new class {
                    /** @return array<string, mixed> */
                    public function getMemberCardForList(int $userId, int $viewerId, ?array $prefetched): array
                    {
                        return ['id' => $userId, 'card_kind' => 'member'];
                    }
                };
            }

            public function mentorListingService(): object
            {
                return new class {
                    /** @return array<int, true> */
                    public function listedAmong(array $ids): array
                    {
                        return [];
                    }
                };
            }
        }

        /** @return array<string, mixed> UserViewService::getSummary()'s shape, no field empty */
        function bcc_cpl_summary(int $userId): array
        {
            return [
                'id'                    => $userId,
                'handle'                => 'member' . $userId,
                'display_name'          => 'Member ' . $userId,
                'avatar_url'            => 'https://example.test/a/' . $userId . '.png',
                'cover_photo_url'       => 'https://example.test/c/' . $userId . '.png',
                'joined_at'             => '2026-02-01T00:00:00Z',
                'reputation_tier'       => 'trusted',
                'reputation_tier_label' => 'Trusted',
                'member_state'          => 'ranked',
                'rank_label'            => 'Journeyman',
                'current_rank_label'    => 'Journeyman',
                'is_in_good_standing'   => true,
                'flags'                 => ['suspended'],
                'trust_score'           => 71,
                'followers_count'       => 12,
                'following_count'       => 13,
                'primary_hall'          => ['id' => 5, 'slug' => 'a-hall', 'name' => 'A Hall'],
                'owned_pages_count'     => 3,
                'owned_pages_by_type'   => ['validator' => 1, 'project' => 1, 'nft' => 1, 'dao' => 1],
                'verifications'         => [
                    'x_verified'       => true,
                    'x_username'       => 'x' . $userId,
                    'github_verified'  => true,
                    'github_username'  => 'gh' . $userId,
                    'wallets_verified' => 2,
                ],
                'engagement'            => [
                    'endorsements_received' => 4,
                    'solids_received'       => 5,
                    'reviews_written'       => 6,
                    'disputes_signed'       => 7,
                ],
            ];
        }
    }
}
