<?php
/**
 * The activity read behind `FeedItemReportVisibility::audienceAllows()`.
 *
 * §F-02's per-post audience rule is bcc-core's SQL predicate, reached by
 * re-reading the row with `enforcePostVisibility: true`. A unit process has
 * no database, so this doubles the READ and models its observable contract:
 * with enforcement on, an act whose audience excludes the viewer does not
 * come back.
 *
 * ⚠ MODELLED, NOT REAL. The predicate itself — the STRICTER of the post's
 * `act_access` and its author's `usr_profile_acc`, evaluated over ranges so
 * a stray PeepSo level lands on the nearest stricter rung — lives in
 * bcc-core and is tested there against rendered SQL
 * (`ActivityPerPostVisibilityTest`). Restating it here would be the second
 * ladder §11 forbids, and it would drift.
 *
 * ⚠⚠ SUBPROCESS-ONLY, and declared at the real FQN. A class declaration
 * cannot be undone, and the first one wins for the rest of the process, so
 * every consuming suite must be `#[RunTestsInSeparateProcesses]` +
 * `#[PreserveGlobalState(false)]`. It is a separate file rather than a
 * file-level block inside a test, because a stub declared in a test file is
 * loaded during DISCOVERY and leaks into the whole unit run.
 *
 * ⛔ Never load this alongside another stub file that declares
 * `BCC\Core\Repositories\PeepSoActivityRepository` (e.g.
 * `comment-delete-stubs.php`).
 *
 * Fixture ($GLOBALS['__bcc_aud']):
 *   hidden => list<int>   act ids the predicate refuses when enforcing
 *   comments => list<int> act ids a top-level-only read leaves out
 *   missing => list<int>  act ids with no row at all
 *   post   => int         the backing post id of every row (default: the act id)
 *   posts  => array<int, int>  the backing post id of ONE row, by act id
 *   modules => array<int, string>  the module of ONE row, by act id
 *   unreadable => bool    the read for several ids fails (null)
 *   module => string      the module of every row (default '1', a status post)
 *   author => int         the author of every row (default: none)
 *   admins => list<int>   the site admins, for user_can() (default: none)
 *   calls  => list<array> every getById() read, in order, with its arguments
 *   batches => list<array> every getByIds() read, in order, with its arguments
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace {
    /** @return array{hidden: list<int>, calls: list<array<string, mixed>>} */
    function bcc_aud_fixture(): array
    {
        $f = $GLOBALS['__bcc_aud'] ?? [];

        return [
            'hidden' => is_array($f['hidden'] ?? null) ? $f['hidden'] : [],
            'calls'  => is_array($f['calls'] ?? null) ? $f['calls'] : [],
        ];
    }

    if (!function_exists('get_current_user_id')) {
        /** Nobody: the rules ask about the member they are given, never the request's user. */
        function get_current_user_id(): int
        {
            return 0;
        }
    }

    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return $capability === 'manage_options'
                && in_array($userId, $GLOBALS['__bcc_aud']['admins'] ?? [], true);
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoActivityRepository::class, false)) {
        final class PeepSoActivityRepository
        {
            /**
             * ⚠ THE FULL SIGNATURE IS LOAD-BEARING. PHP silently discards
             * extra positional arguments to a user-defined method, so a
             * stub declared with fewer parameters would ACCEPT the
             * enforced read and throw the enforcement away — the gate
             * would be inert and every refusal test would pass for the
             * wrong reason.
             *
             * @param list<int>|null $allowedModuleIds
             * @param list<int>|null $viewerFriendIds
             */
            public static function getById(
                int $actId,
                ?array $allowedModuleIds = null,
                ?array $viewerFriendIds = null,
                bool $enforcePostVisibility = false,
                int $viewerId = 0,
                bool $throwOnReadFailure = false,
                ?bool $topLevelOnly = null
            ): ?object {
                $GLOBALS['__bcc_aud']['calls'][] = [
                    'act_id'  => $actId,
                    'enforce' => $enforcePostVisibility,
                    'viewer'  => $viewerId,
                    'friends' => $viewerFriendIds,
                    'modules' => $allowedModuleIds,
                ];

                return self::row($actId, $enforcePostVisibility, $topLevelOnly);
            }

            /**
             * Several ids, by the same model: null = the read failed.
             *
             * @param list<int> $actIds
             * @param list<int>|null $allowedModuleIds
             * @param list<int>|null $viewerFriendIds
             * @return array<int, object>|null
             */
            public static function getByIds(
                array $actIds,
                ?array $allowedModuleIds = null,
                ?array $viewerFriendIds = null,
                bool $enforcePostVisibility = false,
                int $viewerId = 0,
                ?bool $topLevelOnly = null
            ): ?array {
                $GLOBALS['__bcc_aud']['batches'][] = [
                    'act_ids' => $actIds,
                    'enforce' => $enforcePostVisibility,
                    'viewer'  => $viewerId,
                    'friends' => $viewerFriendIds,
                    'modules' => $allowedModuleIds,
                ];
                if (!empty($GLOBALS['__bcc_aud']['unreadable'])) {
                    return null;
                }

                $rows = [];
                foreach ($actIds as $actId) {
                    $row = $actId > 0 ? self::row($actId, $enforcePostVisibility, $topLevelOnly) : null;
                    if ($row !== null) {
                        $rows[$actId] = $row;
                    }
                }

                return $rows;
            }

            private static function row(int $actId, bool $enforcePostVisibility, ?bool $topLevelOnly): ?object
            {
                $fixture = $GLOBALS['__bcc_aud'];
                if (in_array($actId, $fixture['missing'] ?? [], true)
                    || ($topLevelOnly === true && in_array($actId, $fixture['comments'] ?? [], true))
                ) {
                    return null;
                }

                if ($enforcePostVisibility
                    && in_array($actId, \bcc_aud_fixture()['hidden'], true)
                ) {
                    return null;
                }

                return (object) [
                    'act_id'          => $actId,
                    'act_module_id'   => $fixture['modules'][$actId] ?? $fixture['module'] ?? '1',
                    'act_status'      => 'publish',
                    'act_external_id' => $fixture['posts'][$actId] ?? $fixture['post'] ?? $actId,
                    'act_user_id'     => $fixture['author'] ?? 0,
                ];
            }
        }
    }
}
