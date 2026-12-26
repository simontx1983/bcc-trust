<?php
/**
 * Doubles for the getSuggestions()-level tests in SuggestionVisibilityTest:
 * the candidate sources, the block lists, the exact follow check and the
 * row hydration, so the REAL pool build, ranking, reason choice and
 * cold-start top-up run end to end. Loaded on top of
 * suggestion-visibility-stubs.php and filter-visible-stubs.php (the real
 * ProfileAccess::filterVisible and PrivacySettings run over those).
 *
 * ⚠⚠ SUBPROCESS-ONLY, and required only from inside the tests that drive
 * getSuggestions(), never from setUp(): it declares fakes for real classes,
 * which cannot be undone in a process. Each is guarded with
 * class_exists(…, false), so checking never autoloads the real class.
 *
 * Fixture ($GLOBALS['__bcc_sp'], reset by the test's setUp/tearDown):
 *   followers         => list<int>                             members who follow the viewer
 *   shared_validators => array<int, array{shared_count: int}>  members backing a validator the viewer backs
 *   watches           => array<int, list<int>>                 optional: the viewer's followees => whom each of them
 *                                                              watches; newest first
 *   through           => list<list<int>|null>                  filled: the list each second-degree read was given
 * Every other source is empty and nobody is blocked.
 *
 * Suggestions never read shared validators (owner ruling, 2026-12-18). The
 * DelegationRepository fake is how a test says "this member shares a
 * validator with the viewer": if the read ever comes back, it answers from
 * `shared_validators` and the tests that hold the ruling fail.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoFollowerRepository::class, false)) {
        final class PeepSoFollowerRepository
        {
            /** @return list<int> */
            public static function getFollowing(int $userId, int $limit = 200): array
            {
                return array_slice(array_keys($GLOBALS['__bcc_sp']['watches'] ?? []), 0, $limit);
            }

            /** @return list<int> */
            public static function getFollowers(int $userId, int $limit = 200): array
            {
                return $GLOBALS['__bcc_sp']['followers'];
            }

            /**
             * As the real one: nobody outside $throughIds counts for anything,
             * and a list of more than 500 answers nobody.
             *
             * @param list<int>|null $throughIds
             * @return array<int, array{count: int, sample_ids: list<int>}>
             */
            public static function getSecondDegreeCandidatesWithSamples(
                int $viewerId,
                int $limit = 200,
                int $followCap = 200,
                ?array $throughIds = null
            ): array {
                unset($viewerId, $followCap);
                $GLOBALS['__bcc_sp']['through'][] = $throughIds;

                if ($throughIds !== null && count($throughIds) > 500) {
                    return [];
                }
                $out = [];
                foreach ($GLOBALS['__bcc_sp']['watches'] ?? [] as $followee => $watched) {
                    if ($throughIds !== null && !in_array($followee, $throughIds, true)) {
                        continue;
                    }
                    foreach ($watched as $candidate) {
                        $out[$candidate]['count']        = ($out[$candidate]['count'] ?? 0) + 1;
                        $out[$candidate]['sample_ids'] ??= [];
                        if (count($out[$candidate]['sample_ids']) < 3) {
                            $out[$candidate]['sample_ids'][] = $followee;
                        }
                    }
                }

                return array_slice($out, 0, $limit, true);
            }
        }
    }

    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            /** @return list<int> */
            public static function getUserMemberGroupIds(int $userId, int $limit = 200): array
            {
                return [];
            }
        }
    }

    if (!class_exists(PeepSoBlockRepository::class, false)) {
        final class PeepSoBlockRepository
        {
            /** @return list<int> */
            public static function getBlockedIdsOrUnknown(int $blockerId, int $limit = 500): ?array
            {
                return [];
            }

            /** @return list<int> */
            public static function getBlockerIdsOrUnknown(int $blockedId, int $limit = 500): ?array
            {
                return [];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(DelegationRepository::class, false)) {
        final class DelegationRepository
        {
            /** @return array<int, array{shared_count: int}> */
            public static function getSharedValidatorBackers(int $viewerId, int $limit = 200): array
            {
                return $GLOBALS['__bcc_sp']['shared_validators'];
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(WatchingRepository::class, false)) {
        final class WatchingRepository
        {
            /**
             * @param list<int> $followeeIds
             * @return array<int, int>
             */
            public function findActiveFollowIdsForFollowees(int $viewerId, array $followeeIds): array
            {
                return [];
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    if (!class_exists(MemberSummaryPrefetcher::class, false)) {
        final class MemberSummaryPrefetcher
        {
            /**
             * @param list<int> $userIds
             * @return array<string, mixed>
             */
            public static function primeFor(array $userIds, int $viewerId): array
            {
                return [];
            }
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!class_exists(UserViewService::class, false)) {
        /** Every member hydrates to a plain row keyed by its id. */
        final class UserViewService
        {
            /**
             * @param array<string, mixed>|null $prefetched
             * @return array<string, mixed>
             */
            public function getSummary(int $userId, int $viewerId, ?array $prefetched = null): array
            {
                return [
                    'id'                    => $userId,
                    'handle'                => 'h' . $userId,
                    'display_name'          => 'Member ' . $userId,
                    'avatar_url'            => '',
                    'reputation_tier'       => 'neutral',
                    'reputation_tier_label' => 'Neutral',
                    'rank_label'            => null,
                    'is_in_good_standing'   => true,
                ];
            }
        }
    }
}
