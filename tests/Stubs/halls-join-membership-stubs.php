<?php
/**
 * Doubles of bcc-core's Hall look-up, membership reads and writer for
 * HallsJoinGateTest.
 *
 * ⚠ Required from that test's setUp() only (its own subprocess), after
 * tests/Stubs/halls-gate-stubs.php. ValidatorGroupResolverTest shares
 * halls-gate-stubs and must not see a fake bcc-core repository.
 *
 * The look-up answers from the groups the test registered. That a secret Hall
 * is found for its members only is bcc-core's rule; HallAnswersForOutsiders-
 * IntegrationTest runs the real one.
 *
 * Fixture ($GLOBALS['__bcc_halls_join']):
 *   lookup_fails bool    findHallByIdOrUnknown() did not run
 *   status  string|null  what getMembershipStatus() answers ('banned', …)
 *   writes  list<array{int,int}>  [userId, groupId] per writer call
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            public static function findHallByIdOrUnknown(int $groupId, ?int $visibleTo = null): object|null|false
            {
                if (!empty($GLOBALS['__bcc_halls_join']['lookup_fails'])) {
                    return false;
                }
                $meta   = $GLOBALS['__bcc_halls_gate_fixture'][$groupId]['meta'] ?? [];
                $status = (string) ($GLOBALS['__bcc_halls_join']['status'] ?? '');
                $hidden = ($meta['peepso_group_privacy'] ?? '0') === '2' && $visibleTo !== null && !str_starts_with($status, 'member');

                return ($meta['_bcc_group_kind'] ?? '') === 'hall' && !$hidden ? (object) ['id' => (string) $groupId] : null;
            }

            /**
             * @param list<int> $groupIds
             * @return array<int, object>
             */
            public static function findUserMemberships(int $userId, array $groupIds): array
            {
                return [];
            }

            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                $status = $GLOBALS['__bcc_halls_join']['status'] ?? null;
                return is_string($status) ? $status : null;
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoGroupWriter::class, false)) {
        final class PeepSoGroupWriter
        {
            // Answers false: a refusal that is skipped shows as
            // bcc_unavailable plus a recorded write, never as a join.
            public static function join(int $userId, int $groupId): bool
            {
                $GLOBALS['__bcc_halls_join']['writes'][] = [$userId, $groupId];
                return false;
            }
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!function_exists(__NAMESPACE__ . '\\_prime_post_caches')) {
        /** @param list<int> $ids */
        function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
        {
        }
    }
}
