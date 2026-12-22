<?php
/**
 * Scriptable bcc-core reads for AlbumPhotoAudienceFailClosedTest. Each answers
 * $GLOBALS['__album_reads'][name]; an exception there is thrown.
 *
 * ⚠ Required from setUp() of a #[RunTestsInSeparateProcesses] class only.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    final class PeepSoActivityRepository
    {
        public const GROUP_GATE_VIEWER_ACCESS = 'viewer_access';

        /** @return list<object> */
        public static function getActivities(mixed ...$args): array
        {
            $GLOBALS['__album_feed_calls'][] = $args;
            $answer = $GLOBALS['__album_reads']['feed'];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        }
    }

    final class PeepSoBlockRepository
    {
        /**
         * @param list<int> $otherIds
         * @return array<int, true>|null
         */
        public static function getMutuallyBlockedSetOrUnknown(int $userId, array $otherIds): ?array
        {
            return $GLOBALS['__album_reads']['blocks'];
        }
    }

    final class PeepSoGroupRepository
    {
        /** @return list<int>|null */
        public static function getNonOpenGroupIdsStrict(int $limit = 500): ?array
        {
            return $GLOBALS['__album_reads']['nonOpen'];
        }

        /** @return list<int>|null */
        public static function getActiveMemberGroupIdsOrFail(int $userId, int $limit = 200): ?array
        {
            return $GLOBALS['__album_reads']['active'];
        }

        /** @return list<int> */
        public static function getUserMemberGroupIds(int $userId, int $limit = 200): array
        {
            $claimed = $GLOBALS['__album_reads']['claimed'];
            if (is_array($claimed[0] ?? null)) {
                // One answer per call.
                return array_shift($GLOBALS['__album_reads']['claimed']);
            }

            return $claimed;
        }
    }
}
