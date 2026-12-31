<?php
/**
 * Doubles for `MemberProfileComposer::buildLiveShift()`.
 *
 * ⚠⚠ WHY A DEDICATED FILE. Nine stub files already declare a
 * `BCC\Core\Repositories\PeepSoActivityRepository`, and not one of them has
 * `getActivities()` — they all stub `getById()`. A
 * `function_exists`/`class_exists`-guarded declaration is PROCESS-GLOBAL, so
 * adding the method to one of those would change what every suite loading it
 * sees. This file is loaded only by `LiveShiftClaimPrivacyTest`, which runs
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`.
 *
 * ⭐ `FeedItemNormalizer` is NOT stubbed. The code under test resolves a
 * row's kind through bcc-core's canonical `MODULE_TO_KIND`, and the whole
 * point of reusing that map is that the module numbers are not restated in
 * bcc-trust — a stubbed map would let the test pass while production read a
 * different one. The real class is required from the core sibling.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\PeepSoActivityRepository', false)) {
        final class PeepSoActivityRepository
        {
            /**
             * ⚠ THE FULL SIGNATURE IS LOAD-BEARING — the same reason
             * `activity-audience-stubs.php` spells out `getById()`'s. PHP
             * silently discards extra positional arguments to a
             * user-defined method, so a stub with fewer parameters would
             * accept a call that passed a viewer or a module filter and
             * throw it away, and a test over it would pass for the wrong
             * reason.
             *
             * Rows come from `$GLOBALS['__bcc_live_shift']['rows']`, and
             * every argument is recorded so a test can assert what was
             * asked for.
             *
             * @param  list<int>|null    $authorIds
             * @param  list<string>|null $moduleIds
             * @param  list<int>|null    $excludedAuthorIds
             * @param  list<int>|null    $excludedActIds
             * @param  list<int>|null    $excludedGroupIds
             * @param  list<string>|null $groupVisibilityIn
             * @param  list<int>|null    $restrictedGroupIds
             * @param  list<int>|null    $viewerMemberGroupIds
             * @param  list<int>|null    $viewerFriendIds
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
                ?array $viewerFriendIds = null,
                bool $enforcePostVisibility = false,
                bool $throwOnReadFailure = false
            ): array {
                $GLOBALS['__bcc_live_shift']['calls'][] = [
                    'authorIds' => $authorIds,
                    'moduleIds' => $moduleIds,
                    'limit'     => $limit,
                    'viewerId'  => $viewerId,
                    'enforce'   => $enforcePostVisibility,
                ];

                $rows = $GLOBALS['__bcc_live_shift']['rows'] ?? [];

                return is_array($rows) ? array_values($rows) : [];
            }
        }
    }
}

namespace {
    /** For the switch rules: nobody is signed in, and nobody is an admin. */
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 0;
        }
    }

    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            unset($userId, $capability);

            return false;
        }
    }
}
