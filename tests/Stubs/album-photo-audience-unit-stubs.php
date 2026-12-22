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
            $answers = &$GLOBALS['__album_reads']['nonOpen'];

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        }

        /**
         * 'members' holds one answer per call, in the order groupGates() asks:
         * the restricted list's, then its own. The last one repeats.
         * '__album_member_reads' counts the calls.
         *
         * @return list<int>|null
         */
        public static function getActiveMemberGroupIdsOrFail(int $userId, int $limit = 200): ?array
        {
            $GLOBALS['__album_member_reads'] = ($GLOBALS['__album_member_reads'] ?? 0) + 1;
            $answers = &$GLOBALS['__album_reads']['members'];

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        }
    }
}
