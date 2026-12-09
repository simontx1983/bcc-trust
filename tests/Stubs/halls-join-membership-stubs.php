<?php
/**
 * Membership doubles for the HallsJoinGateTest cases that get PAST the type
 * and privacy gate (an open Hall), so joinHall() reaches the membership
 * reads and the writer.
 *
 * ⚠ Required from inside ONE test method (its own subprocess), after
 * tests/Stubs/halls-gate-stubs.php — never from setUp() or file level. The
 * suite's other cases are refused before any membership read, and
 * ValidatorGroupResolverTest shares halls-gate-stubs, so neither must see a
 * fake bcc-core repository.
 *
 * Fixture ($GLOBALS['__bcc_halls_join']):
 *   status  string|null  what getMembershipStatus() answers ('banned', …)
 *   writes  list<array{int,int}>  [userId, groupId] per writer call
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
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
