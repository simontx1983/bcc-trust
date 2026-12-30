<?php
/**
 * bcc-core's PeepSoBlockRepository at its FQN (bcc-core is not autoloadable
 * in the unit suite), answering from Support/BlockedPairs.
 *
 * As the real one: a signed-out viewer, the viewer's own id and 0 are never
 * asked about, and with nobody left to ask no read runs.
 */

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__) . '/Support/BlockedPairs.php';
}

namespace BCC\Core\Repositories {
    use BCC\Trust\Tests\Support\BlockedPairs;

    if (!class_exists(PeepSoBlockRepository::class, false)) {
        final class PeepSoBlockRepository
        {
            /**
             * @param list<int> $otherIds
             * @return array<int, true>|null
             */
            public static function getMutuallyBlockedSetOrUnknown(int $userId, array $otherIds): ?array
            {
                $others = array_values(array_unique(array_filter(
                    $otherIds,
                    static fn (int $id): bool => $id > 0 && $id !== $userId
                )));
                if ($userId <= 0 || $others === []) {
                    return [];
                }
                BlockedPairs::$reads[] = [$userId, $others];
                if (BlockedPairs::$unreadable) {
                    return null;
                }

                $out = [];
                foreach ($others as $other) {
                    if (in_array([$userId, $other], BlockedPairs::$pairs, true) || in_array([$other, $userId], BlockedPairs::$pairs, true)) {
                        $out[$other] = true;
                    }
                }

                return $out;
            }
        }
    }
}
