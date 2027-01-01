<?php
/**
 * Doubles for HallsLeaveTest (F-667, F-668): the REAL HallsEndpoint::leave,
 * HallsService::leaveHall and GroupLeaveGuard, with bcc-core faked.
 *
 * Builds on group-leave-guard-stubs.php (the writer double, the
 * GroupContextResolver double) and, through it, suspension-gate-stubs.php
 * (Throttle, get_current_user_id, get_user_meta, the REST doubles).
 *
 * Fixture ($GLOBALS['__bcc_lg'], shared with group-leave-guard-stubs.php):
 *   halls        list<int> ids that are Halls this caller may see (findHallByIdOrUnknown)
 *   lookup_failed findHallByIdOrUnknown did not run
 *   status       the caller's gm_user_status (null = no row)
 *   read_failed  getMembershipStatusOrFail returns false
 *   reads        how many membership reads ran
 *   leave_result what PeepSoGroupWriter::leave returns (default true)
 *   leaves       list<[user, group]> leave() calls
 *   meta_deletes list<[user, key]> delete_user_meta() calls
 * Plus $GLOBALS['__bcc_susp_fixture']: user_id, throttled, throttle_calls,
 * user_meta[user][key].
 *
 * ⚠ Subprocess-only. The repository double is declared BEFORE
 * group-leave-guard-stubs.php so it wins: it adds the Hall look-up and counts
 * reads. `class_exists($x, false)`, so the guard never autoloads the real
 * class.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!\class_exists('BCC\Core\Repositories\PeepSoGroupRepository', false)) {
        final class PeepSoGroupRepository
        {
            public static function findHallByIdOrUnknown(int $groupId, ?int $visibleTo = null): object|null|false
            {
                $GLOBALS['__bcc_lg']['asked_for'][] = $visibleTo;
                if (!empty($GLOBALS['__bcc_lg']['lookup_failed'])) {
                    return false;
                }

                return \in_array($groupId, $GLOBALS['__bcc_lg']['halls'] ?? [], true)
                    ? (object) ['id' => $groupId, 'post_name' => 'hall-' . $groupId, 'post_title' => 'Hall', 'member_count' => 1]
                    : null;
            }

            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                $status = $GLOBALS['__bcc_lg']['status'] ?? null;
                return \is_string($status) ? $status : null;
            }

            public static function getMembershipStatusOrFail(int $userId, int $groupId): string|null|false
            {
                $GLOBALS['__bcc_lg']['reads'] = (int) ($GLOBALS['__bcc_lg']['reads'] ?? 0) + 1;
                if (!empty($GLOBALS['__bcc_lg']['read_failed'])) {
                    return false;
                }
                return self::getMembershipStatus($userId, $groupId);
            }
        }
    }
}

namespace {
    require_once __DIR__ . '/group-leave-guard-stubs.php';

    if (!function_exists('delete_user_meta')) {
        /** @param mixed $value */
        function delete_user_meta(int $userId, string $key, $value = ''): bool
        {
            unset($GLOBALS['__bcc_susp_fixture']['user_meta'][$userId][$key]);
            $GLOBALS['__bcc_lg']['meta_deletes'][] = [$userId, $key];
            return true;
        }
    }
}
