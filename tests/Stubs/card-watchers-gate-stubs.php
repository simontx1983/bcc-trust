<?php
/**
 * Doubles for CardWatchersProfileGateTest (F-26) and HiddenWatcherNumberTest:
 * the REAL CardWatchersService::listWatchers() and the REAL ProfileAccess gate.
 *
 * Builds on profile-access-stubs.php (PeepSoUser + Permissions doubles and
 * the __bcc_profile_access fixture). Adds:
 *   $GLOBALS['__bcc_cw']['posts'][id] => object{post_type, post_status, post_author}
 *   $GLOBALS['__bcc_cw']['meta'][id]  => _bcc_page_type
 *   $GLOBALS['__bcc_cw']['follower_reads'] => list<int> owner ids whose followers were read
 *
 *   $GLOBALS['__bcc_cw']['followers'] => list<int> who follows the owner (default: nobody)
 *
 * With nobody following, an ALLOWED call returns before member-card
 * hydration. With followers, a card is just its member's id: these tests are
 * about who and how many, not about the cards.
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope (profile-access-stubs.php is subprocess-only).
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/profile-access-stubs.php';
}

namespace BCC\Trust\Core\Services {
    if (!function_exists(__NAMESPACE__ . '\\get_post')) {
        function get_post(int $postId): ?object
        {
            return $GLOBALS['__bcc_cw']['posts'][$postId] ?? null;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return $GLOBALS['__bcc_cw']['meta'][$postId] ?? '';
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoFollowerRepository::class, false)) {
        final class PeepSoFollowerRepository
        {
            /** @return array{followers: int, following: int} */
            public static function getCounts(int $userId): array
            {
                $GLOBALS['__bcc_cw']['follower_reads'][] = $userId;
                return ['followers' => count($GLOBALS['__bcc_cw']['followers'] ?? []), 'following' => 0];
            }

            /** @return list<int> */
            public static function getFollowers(int $userId, int $limit, int $offset): array
            {
                return array_slice($GLOBALS['__bcc_cw']['followers'] ?? [], $offset, $limit);
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    if (!class_exists(MemberCardPrefetcher::class, false)) {
        final class MemberCardPrefetcher
        {
            /** @param list<int> $ids @return array<string, mixed> */
            public static function primeFor(array $ids, int $viewerId): array
            {
                return [];
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            public static function instance(): self
            {
                return new self();
            }

            public function cardViewService(): object
            {
                return new class {
                    /** @return array<string, mixed> */
                    public function getMemberCardForList(int $userId, int $viewerId, ?array $prefetched): array
                    {
                        return ['id' => $userId];
                    }
                };
            }
        }
    }
}
