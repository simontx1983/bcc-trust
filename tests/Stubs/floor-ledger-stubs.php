<?php
/**
 * Doubles for FloorLedgerServiceTest — the A2 landing ledger.
 *
 * ⭐ WHAT IS REAL HERE, because that is the point of keeping this file
 * narrow: the service's own candidate normalisation, ordering, gate
 * COMPOSITION and hydration; `ReviewBodyHydrator::voteTypeToGrade()` (the
 * shared converter, exercised rather than restated);
 * `MemberSelfPageService`'s id arithmetic; `SiteClock`'s window boundary;
 * `CardUrlMap`, `PageTypeMap` and `PublicIdentity`. Only the I/O edges and
 * the gate CLASSES themselves are doubled.
 *
 * ⚠⚠ WHY THE GATES ARE DOUBLED RATHER THAN RUN. They are doubled as SPIES,
 * because the property under test is not what each gate decides — each has
 * its own suite — but WHAT THE SERVICE ASKS THEM. The viewer-invariance
 * rule lives entirely in the arguments: `PageAccess::visibleAmong($ids, 0,
 * false)` and `ProfileSectionVisibility::hides(..., 0)`. A test that only
 * read the returned list would pass with the request's user substituted for
 * that `0`, which is exactly the regression that would publish a secret
 * page to the world the first time an admin warmed the cache.
 *
 * ⚠ Every `class_exists` guard passes `false`. The default AUTOLOADS the
 * real class and then skips the double, so the suite would silently
 * exercise production collaborators it believed it had replaced.
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope: these doubles replace REAL class names.
 *
 * Fixture ($GLOBALS['__bcc_floor']):
 *   reviews         => list<object>   raw rows the vote reader answers
 *   attestations    => list<object>   raw rows the attestation reader answers
 *   reviews_throw   => bool           the vote reader did not run
 *   atts_throw      => bool           the attestation reader did not run
 *   suspended       => list<int>|null null = the read could not answer
 *   public_profile  => list<int>      ids ProfileAccess admits
 *   shadow_limited  => list<int>      §O4.1 exclusion list
 *   public_excluded => list<int>|null staff not-for-public accounts;
 *                                     null = the read could not answer
 *   visible_pages   => list<int>      ids PageAccess admits
 *   hides_reviews   => array<int,bool> actor id => hid their Reviews section
 *   members         => array<int, array{id,user_login,display_name,handle}>
 *   posts           => array<int, array{post_name,post_title,page_type}>
 *   real_name_hidden=> array<int,bool>
 *   unread_reads    => int            PrivacySettings::unreadReads()
 *   now             => string         current_time('mysql')
 *   cache           => array<string,mixed>
 *   calls           => array<string,list<mixed>> spy log
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Stubs {
    final class FloorLedgerFakes
    {
        public static function reset(string $now = '2026-12-02 12:00:00'): void
        {
            $GLOBALS['__bcc_floor'] = [
                'reviews'          => [],
                'attestations'     => [],
                'reviews_throw'    => false,
                'atts_throw'       => false,
                'suspended'        => [],
                'public_profile'   => [],
                'shadow_limited'   => [],
                'public_excluded'  => [],
                'visible_pages'    => [],
                'hides_reviews'    => [],
                'members'          => [],
                'posts'            => [],
                'real_name_hidden' => [],
                'listing_optout'   => [],
                'bump_unread'      => false,
                'unread_reads'     => 0,
                'now'              => $now,
                'cache'            => [],
                'calls'            => [],
            ];
        }

        /** @return array<string, mixed> */
        public static function fixture(): array
        {
            return $GLOBALS['__bcc_floor'] ?? [];
        }

        /** @param mixed $payload */
        public static function record(string $what, $payload): void
        {
            $GLOBALS['__bcc_floor']['calls'][$what][] = $payload;
        }

        /** @return list<mixed> */
        public static function calls(string $what): array
        {
            return $GLOBALS['__bcc_floor']['calls'][$what] ?? [];
        }

        /**
         * A raw review row, in the shape
         * VoteRepository::listRecentActiveReviews() returns.
         */
        public static function review(int $id, int $voterId, int $pageId, int $voteType, string $createdAt): object
        {
            return (object) [
                'id'            => $id,
                'voter_user_id' => $voterId,
                'page_id'       => $pageId,
                'vote_type'     => $voteType,
                'created_at'    => $createdAt,
            ];
        }

        /** A raw attestation row, as AttestationRepository::listRecentActive() returns. */
        public static function attestation(
            int $id,
            int $actorId,
            string $targetKind,
            int $targetId,
            string $kind,
            string $createdAt
        ): object {
            return (object) [
                'id'               => $id,
                'attestor_user_id' => $actorId,
                'target_kind'      => $targetKind,
                'target_id'        => $targetId,
                'kind'             => $kind,
                'created_at'       => $createdAt,
            ];
        }
    }
}

namespace BCC\Core\Log {
    if (!\class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                \BCC\Trust\Tests\Stubs\FloorLedgerFakes::record('log_error', $message);
            }

            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public static function info(string $message, array $context = []): void
            {
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
    use BCC\Trust\Tests\Stubs\FloorLedgerFakes;

    if (!\class_exists(__NAMESPACE__ . '\\VoteRepository', false)) {
        final class VoteRepository
        {
            public const RECENT_WINDOW_MAX_ROWS = 200;

            /** @return list<object> */
            public function listRecentActiveReviews(string $sinceMysqlLocal, int $limit): array
            {
                FloorLedgerFakes::record('reviews_read', ['since' => $sinceMysqlLocal, 'limit' => $limit]);
                if (FloorLedgerFakes::fixture()['reviews_throw'] === true) {
                    throw new RepositoryReadFailure(self::class, 'listRecentActiveReviews', 'injected');
                }

                return FloorLedgerFakes::fixture()['reviews'];
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\AttestationRepository', false)) {
        final class AttestationRepository
        {
            public const RECENT_WINDOW_MAX_ROWS = 200;

            /** ⚠ The REAL list, so a test cannot pass against a shorter one. */
            public const PAGE_TARGET_KINDS = ['validator_card', 'project_card', 'creator_card'];

            /** @return list<object> */
            public function listRecentActive(string $sinceMysqlLocal, int $limit): array
            {
                FloorLedgerFakes::record('atts_read', ['since' => $sinceMysqlLocal, 'limit' => $limit]);
                if (FloorLedgerFakes::fixture()['atts_throw'] === true) {
                    throw new RepositoryReadFailure(self::class, 'listRecentActive', 'injected');
                }

                return FloorLedgerFakes::fixture()['attestations'];
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\UserInfoRepository', false)) {
        final class UserInfoRepository
        {
            /**
             * @param list<int> $userIds
             * @return list<int>|null null = the read could not answer
             */
            public function suspendedAmongOrUnknown(array $userIds): ?array
            {
                FloorLedgerFakes::record('suspended_read', $userIds);

                return FloorLedgerFakes::fixture()['suspended'];
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\ReputationRepository', false)) {
        final class ReputationRepository
        {
            /** @return list<int> */
            public function getCautionAndRiskyUserIdsForExclusion(): array
            {
                FloorLedgerFakes::record('shadow_read', true);

                return FloorLedgerFakes::fixture()['shadow_limited'];
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\PublicExclusionRepository', false)) {
        final class PublicExclusionRepository
        {
            /**
             * ⚠ `?array` like the real one. `null` is "the read could not
             * be trusted, or the list is past its cap" and NEVER "nobody
             * is flagged"; a double that answered `[]` for a failure would
             * make the fail-closed branch untestable.
             *
             * @return list<int>|null
             */
            public static function excludedAuthorIds(): ?array
            {
                FloorLedgerFakes::record('public_exclusion_read', true);

                return FloorLedgerFakes::fixture()['public_excluded'];
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\UserMiniRepository', false)) {
        final class UserMiniRepository
        {
            /**
             * @param list<int> $userIds
             * @return array<int, array{id: int, user_login: string, display_name: string, handle: string|null}>
             */
            public function getRowsByIds(array $userIds): array
            {
                FloorLedgerFakes::record('mini_read', $userIds);

                $out = [];
                foreach ($userIds as $id) {
                    $row = FloorLedgerFakes::fixture()['members'][$id] ?? null;
                    if ($row !== null) {
                        $out[(int) $id] = $row;
                    }
                }

                return $out;
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    use BCC\Trust\Tests\Stubs\FloorLedgerFakes;

    if (!\class_exists(__NAMESPACE__ . '\\ProfileAccess', false)) {
        final class ProfileAccess
        {
            public const LEVEL_PUBLIC = 10;

            /**
             * @param list<int> $ownerIds
             * @return list<int>
             */
            public static function publicProfileAmong(array $ownerIds): array
            {
                FloorLedgerFakes::record('public_profile_read', $ownerIds);
                $allowed = FloorLedgerFakes::fixture()['public_profile'];

                return \array_values(\array_filter(
                    \array_map('intval', $ownerIds),
                    static fn (int $id): bool => \in_array($id, $allowed, true)
                ));
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\PageAccess', false)) {
        final class PageAccess
        {
            /**
             * ⚠ SPY on all THREE arguments. The viewer and the exemption
             * are the viewer-invariance contract, not incidental.
             *
             * @param list<int> $pageIds
             * @return list<int>
             */
            public static function visibleAmong(array $pageIds, int $viewerId, ?bool $viewerIsExempt = null): array
            {
                FloorLedgerFakes::record('page_gate', [
                    'ids'    => \array_values(\array_map('intval', $pageIds)),
                    'viewer' => $viewerId,
                    'exempt' => $viewerIsExempt,
                ]);
                $allowed = FloorLedgerFakes::fixture()['visible_pages'];

                return \array_values(\array_filter(
                    \array_map('intval', $pageIds),
                    static fn (int $id): bool => \in_array($id, $allowed, true)
                ));
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\ProfileSectionVisibility', false)) {
        final class ProfileSectionVisibility
        {
            public const SECTION_REVIEWS       = 'reviews';
            public const SECTION_VERIFICATIONS = 'verifications';

            /** @param list<int> $ownerIds */
            public static function prime(array $ownerIds): void
            {
                FloorLedgerFakes::record('section_prime', \array_values(\array_map('intval', $ownerIds)));
            }

            public static function hides(string $section, int $ownerId, int $viewerId): bool
            {
                FloorLedgerFakes::record('section_gate', [
                    'section' => $section,
                    'owner'   => $ownerId,
                    'viewer'  => $viewerId,
                ]);

                return (bool) (FloorLedgerFakes::fixture()['hides_reviews'][$ownerId] ?? false);
            }
        }
    }

    if (!\class_exists(__NAMESPACE__ . '\\PrivacySettings', false)) {
        final class PrivacySettings
        {
            /** @param list<int> $userIds */
            public static function primeWithSearchOptOut(array $userIds): void
            {
                FloorLedgerFakes::record('optout_prime', \array_values(\array_map('intval', $userIds)));
            }

            public static function flag(int $userId, string $key): bool
            {
                if ($key === 'discovery_optout') {
                    $f = FloorLedgerFakes::fixture();
                    $v = $f['listing_optout'][$userId] ?? false;

                    // 'unknown' models a read that could not be trusted:
                    // the REAL flag() answers ON (hidden) and increments
                    // unreadReads(), and both halves matter here — the row
                    // drops AND the payload stops being cacheable.
                    if ($v === 'unknown') {
                        $GLOBALS['__bcc_floor']['unread_reads'] = (int) $f['unread_reads'] + 1;

                        return true;
                    }

                    return (bool) $v;
                }

                if ($key !== 'real_name_hidden') {
                    return false;
                }

                $f = FloorLedgerFakes::fixture();

                // `bump_unread` models an UNREADABLE flag, which is the
                // case the cache rule exists for: the real
                // PrivacySettings masks the name (ON is the closed
                // answer) AND increments its unread counter, and it is
                // that COUNTER MOVING DURING THE BUILD which must block
                // the shared-cache write.
                if (($f['bump_unread'] ?? false) === true) {
                    $GLOBALS['__bcc_floor']['unread_reads'] = (int) $f['unread_reads'] + 1;

                    return true;
                }

                return (bool) ($f['real_name_hidden'][$userId] ?? false);
            }

            public static function unreadReads(): int
            {
                return (int) FloorLedgerFakes::fixture()['unread_reads'];
            }
        }
    }

    // SiteClock itself runs for real; only the site clock is pinned, so
    // the window boundary it computes is the real arithmetic.
    if (!\function_exists(__NAMESPACE__ . '\\current_time')) {
        /** @return mixed */
        function current_time(string $type, int $gmt = 0)
        {
            return FloorLedgerFakes::fixture()['now'];
        }
    }
}

namespace BCC\Trust\Core\Services {
    use BCC\Trust\Tests\Stubs\FloorLedgerFakes;

    if (!\function_exists(__NAMESPACE__ . '\\get_posts')) {
        /**
         * @param array<string, mixed> $args
         * @return list<object>
         */
        function get_posts(array $args): array
        {
            FloorLedgerFakes::record('get_posts', $args);

            $wanted = $args['post__in'] ?? [];
            $out    = [];
            foreach (\is_array($wanted) ? $wanted : [] as $id) {
                $row = FloorLedgerFakes::fixture()['posts'][(int) $id] ?? null;
                if ($row === null) {
                    // Models WordPress: an unpublished or missing page is
                    // simply absent from the result.
                    continue;
                }
                $out[] = (object) [
                    'ID'         => (int) $id,
                    'post_name'  => $row['post_name'],
                    'post_title' => $row['post_title'],
                ];
            }

            return $out;
        }
    }

    if (!\function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key, bool $single = false)
        {
            if ($key !== '_bcc_page_type') {
                return $single ? '' : [];
            }
            $row = FloorLedgerFakes::fixture()['posts'][$postId] ?? null;

            return $row === null ? '' : ($row['page_type'] ?? '');
        }
    }

    if (!\function_exists(__NAMESPACE__ . '\\wp_cache_get')) {
        /** @return mixed */
        function wp_cache_get(string $key, string $group = '', bool $force = false, ?bool &$found = null)
        {
            $cache = FloorLedgerFakes::fixture()['cache'];
            $full  = $group . ':' . $key;
            $found = \array_key_exists($full, $cache);

            return $found ? $cache[$full] : false;
        }
    }

    if (!\function_exists(__NAMESPACE__ . '\\wp_cache_set')) {
        /** @param mixed $value */
        function wp_cache_set(string $key, $value, string $group = '', int $expire = 0): bool
        {
            FloorLedgerFakes::record('cache_set', ['key' => $group . ':' . $key, 'ttl' => $expire]);
            $GLOBALS['__bcc_floor']['cache'][$group . ':' . $key] = $value;

            return true;
        }
    }
}

namespace BCC\Trust\Core\Support {
    // PublicIdentity::handle() reads bcc_handle itself; the ledger passes
    // the handle in, so this only has to exist.
    if (!\function_exists(__NAMESPACE__ . '\\get_user_meta')) {
        /** @return mixed */
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            return $single ? '' : [];
        }
    }
}
