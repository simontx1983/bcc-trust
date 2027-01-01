<?php

/**
 * Stubs for the profile Blog tab's group-visibility gate.
 *
 * What these pin is NOT whether a row is filtered — that is SQL, and it is
 * pinned in bcc-core's own suite. What they pin is WHICH GATE INPUTS this
 * caller hands the repository, because that is the whole of bcc-trust's
 * responsibility here and the place a leak would originate:
 *
 *   - null, never [], when the non-open set cannot be proven;
 *   - the author-scoped mode only for the signed-in owner of the profile;
 *   - the viewer taken from the SESSION, never from the argument.
 *
 * Every class below is also stubbed by other Stubs/ files, so any suite
 * using these MUST run in a separate process. The guards are
 * `class_exists(..., false)` so a stub already declared in this process
 * wins and nothing is redeclared.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists('BCC\Core\Repositories\PeepSoActivityRepository', false)) {
        final class PeepSoActivityRepository
        {
            public const GROUP_GATE_VIEWER_ACCESS = 'viewer_access';
            public const GROUP_GATE_AUTHOR_SCOPED = 'author_scoped';
            public const RESTRICTED_GROUP_IDS_MAX = 500;

            /**
             * Every getActivities() call, in order, with just the args this
             * gate is about.
             *
             * @var list<array<string, mixed>>
             */
            public static array $calls = [];

            /** Rows to hand back. @var list<object> */
            public static array $rows = [];

            public static function reset(): void
            {
                self::$calls = [];
                self::$rows  = [];
            }

            /**
             * @param list<int>|null $authorIds
             * @param list<string>|null $moduleIds
             * @param list<int>|null $excludedAuthorIds
             * @param list<int>|null $excludedActIds
             * @param list<int>|null $excludedGroupIds
             * @param list<string>|null $groupVisibilityIn
             * @param list<int>|null $restrictedGroupIds
             * @param list<int>|null $viewerMemberGroupIds
             * @return list<object>
             */
            public static function getActivities(
                ?array $authorIds = null,
                ?array $moduleIds = null,
                ?string $cursorTime = null,
                ?int $cursorActId = null,
                int $limit = 20,
                ?array $excludedAuthorIds = null,
                ?array $excludedActIds = null,
                ?int $onlyForGroupId = null,
                ?array $excludedGroupIds = null,
                ?array $groupVisibilityIn = null,
                ?string $hashtag = null,
                ?string $hallFeed = null,
                ?int $onlyForPageId = null,
                ?array $restrictedGroupIds = null,
                ?string $groupGateMode = null,
                ?array $viewerMemberGroupIds = null,
                int $viewerId = 0,
                // §F-02 per-post visibility, present so this stub still
                // matches the real signature. BlogService used to pass these
                // two BY NAME, and a stub missing them made every test in
                // this file ERROR with "Unknown named parameter" instead
                // of failing an assertion — which is how the whole class
                // went red when the gate was wired. Since F-275 it passes
                // them, and the appended `throwOnReadFailure`, positionally
                // (BlogTabPostVisibilityWiringTest pins the flag).
                //
                // Recorded, because the group gate and the profile gate
                // STACK and a reader here benefits from seeing both, but
                // nothing in this file asserts on them:
                // BlogTabPostVisibilityWiringTest owns that.
                ?array $viewerFriendIds = null,
                bool $enforcePostVisibility = false,
                bool $throwOnReadFailure = false
            ): array {
                unset($throwOnReadFailure);
                self::$calls[] = [
                    'authorIds'             => $authorIds,
                    'moduleIds'             => $moduleIds,
                    'limit'                 => $limit,
                    'onlyForGroupId'        => $onlyForGroupId,
                    'excludedGroupIds'      => $excludedGroupIds,
                    'restrictedGroupIds'    => $restrictedGroupIds,
                    'groupGateMode'         => $groupGateMode,
                    'viewerMemberGroupIds'  => $viewerMemberGroupIds,
                    'viewerId'              => $viewerId,
                    'viewerFriendIds'       => $viewerFriendIds,
                    'enforcePostVisibility' => $enforcePostVisibility,
                ];

                return self::$rows;
            }
        }
    }

    if (!class_exists('BCC\Core\Repositories\PeepSoBlockRepository', false)) {
        final class PeepSoBlockRepository
        {
            /** The answer for the pair; null = the read did not run. */
            public static ?bool $blocked = false;

            /** @var list<array{int, int}> */
            public static array $asked = [];

            public static function reset(): void
            {
                self::$blocked = false;
                self::$asked   = [];
            }

            public static function isMutuallyBlockedOrUnknown(int $userA, int $userB): ?bool
            {
                self::$asked[] = [$userA, $userB];

                // As in bcc-core: nobody, or the same member, is never asked.
                return $userA <= 0 || $userA === $userB ? false : self::$blocked;
            }
        }
    }

    if (!class_exists('BCC\Core\Repositories\PeepSoGroupRepository', false)) {
        final class PeepSoGroupRepository
        {
            /**
             * What the STRICT lookup answers. null models "cannot prove" —
             * a failed or truncated query.
             *
             * @var list<int>|null
             */
            public static ?array $strictNonOpen = [];

            /**
             * The groups the RANKED read proves, null when it did not run.
             *
             * @var list<int>|null
             */
            public static ?array $memberships = [];

            /** @var list<int> groups only a stale member row still names */
            public static array $staleMemberships = [];

            public static int $strictCalls = 0;

            public static function reset(): void
            {
                self::$strictNonOpen = [];
                self::$memberships   = [];
                self::$staleMemberships = [];
                self::$strictCalls   = 0;
            }

            /** @return list<int>|null */
            public static function getNonOpenGroupIdsStrict(int $limit = 500): ?array
            {
                ++self::$strictCalls;

                return self::$strictNonOpen;
            }

            /** @return list<int>|null */
            public static function getActiveMemberGroupIdsOrFail(int $userId, int $limit = 200): ?array
            {
                return self::$memberships;
            }

            /**
             * The plain read: any member row counts, and a failed read is [].
             *
             * @return list<int>
             */
            public static function getUserMemberGroupIds(int $userId, int $limit = 200): array
            {
                return [...(self::$memberships ?? []), ...self::$staleMemberships];
            }
        }
    }

    if (!class_exists('BCC\Trust\Core\Repositories\HiddenActivityRepository', false)) {
        // Declared in this namespace block for brevity; the real class
        // lives in BCC\Trust\Core\Repositories and is final, so it cannot
        // be subclassed in a test.
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists('BCC\Trust\Core\Repositories\HiddenActivityRepository', false)) {
        final class HiddenActivityRepository
        {
            /** @var list<int> */
            public static array $hidden = [];

            /** @return list<int> */
            public function getAllHiddenIds(): array
            {
                return self::$hidden;
            }
        }
    }
}

namespace BCC\Core\Feed {
    if (!class_exists('BCC\Core\Feed\FeedItemNormalizer', false)) {
        final class FeedItemNormalizer
        {
            public const PROFILE_POST_MODULE_ID = 209;

            /** @param mixed ...$args */
            public static function normalize(...$args): array
            {
                return ['id' => 'feed_stub'];
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    // ⚠ F-341: BlogService::getUserBlog() now asks
    // ProfileSectionVisibility whether the owner shows their Blogs section,
    // and that class reads user_meta with an UNQUALIFIED call from THIS
    // namespace. Without this shim the whole suite fatals with "Call to
    // undefined function BCC\Trust\Core\Support\get_user_meta()" — a FATAL,
    // not an assertion failure, so the first symptom is a dead test class.
    //
    // ⭐ ProfileAccess::viewerIsExemptFromVisibility() needs no stub here:
    // it guards the admin check with class_exists(), so an absent
    // Permissions class simply means "not an admin".
    //
    // Fixture: $GLOBALS['__bcc_blog_user_meta'][<uid>][<key>].
    // Absent reads as '' — which for a `bcc_show_*` key means SHOWN, the
    // permissive default every existing test in this file relies on.
    // F-341's accessor resolves the admin exemption for the VIEWER being
    // served, not for the request's user, so it reaches two more
    // functions from this namespace. Shadowed here so nothing in it
    // touches WordPress.
    //
    // Minimal on purpose: no request user, and user_can() DEFERS to a
    // global one when a suite defined it. No world gains an admin viewer
    // it did not already have.
    if (!\function_exists('BCC\Trust\Core\Support\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 0;
        }
    }

    if (!\function_exists('BCC\Trust\Core\Support\user_can')) {
        function user_can($user, string $capability, ...$args): bool
        {
            return \function_exists('user_can')
                && \user_can($user, $capability, ...$args);
        }
    }
    if (!\function_exists('BCC\Trust\Core\Support\get_user_meta')) {
        /** @return mixed */
        function get_user_meta($userId, $key = '', $single = false)
        {
            unset($single);

            return $GLOBALS['__bcc_blog_user_meta'][(int) $userId][$key] ?? '';
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists('BCC\Core\Log\Logger', false)) {
        final class Logger
        {
            /** @var list<array{string, array<string, mixed>}> */
            public static array $warnings = [];

            public static function reset(): void
            {
                self::$warnings = [];
            }

            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
                self::$warnings[] = [$message, $context];
            }

            /** @param array<string, mixed> $context */
            public static function info(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public static function debug(string $message, array $context = []): void
            {
            }
        }
    }
}

// Topic Halls 3b: RestrictedGroups asks which of the viewer's denied groups
// are unpublished (archived) Halls, which stay restricted for their members.
namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists('BCC\Trust\Onchain\Repositories\HallRepository', false)) {
        final class HallRepository
        {
            /** @var list<int> the archived (unpublished) Halls */
            public static array $unpublished = [];

            /**
             * @param list<int> $groupIds
             * @return list<int>
             */
            public static function unpublishedHallIdsAmong(array $groupIds): array
            {
                return array_values(array_intersect($groupIds, self::$unpublished));
            }

            public static function reset(): void
            {
                self::$unpublished = [];
            }
        }
    }
}

namespace {
    // The session viewer. This is the value BlogService must trust, and
    // the tests move it independently of the argument it is passed.
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return isset($GLOBALS['bcc_test_session_user']) ? (int) $GLOBALS['bcc_test_session_user'] : 0;
        }
    }

    // hydrateAuthor() runs even for an empty page; false takes its early
    // exit, so no further user plumbing is needed.
    if (!function_exists('get_userdata')) {
        function get_userdata(int $userId)
        {
            return false;
        }
    }
}
