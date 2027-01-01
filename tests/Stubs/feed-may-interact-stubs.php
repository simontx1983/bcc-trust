<?php
/**
 * Stand-ins for FeedItemCanInteractTest: the group stage of the feed
 * pipeline and the engagement gates behind it, without WordPress or PeepSo.
 *
 * Subprocess-only. $GLOBALS['__bcc_ci']:
 *   groups    array<int, int>          post id => peepso_group_id
 *   statuses  array<int, string>       group id => the reader's gm_user_status (absent = no row)
 *   fails     bool                     the membership read does not run
 *   reads     list<string>             every membership read, in order
 */

declare(strict_types=1);

namespace BCC\Core\Feed {
    class ReactionGrammarMap
    {
        public const GRAMMAR_NONE = 'none';

        public static function grammarFor(string $postKind): string
        {
            return $postKind === 'announcement' ? self::GRAMMAR_NONE : 'social';
        }

        /** @param array<string, int> $counts @return array<string, int>|\stdClass */
        public static function countsForWire(array $counts)
        {
            return $counts === [] ? new \stdClass() : $counts;
        }
    }
}

namespace BCC\Core\Repositories {
    class PeepSoGroupRepository
    {
        public const PENDING_REQUEST = 'pending_admin';
        public const PENDING_INVITE  = 'pending_user';

        /** @param int[] $groupIds @return array<int, string>|null */
        public static function findUserMembershipStatuses(int $userId, array $groupIds): ?array
        {
            $GLOBALS['__bcc_ci']['reads'][] = 'batch:' . implode(',', $groupIds);
            if ($GLOBALS['__bcc_ci']['fails']) {
                return null;
            }

            return array_intersect_key($GLOBALS['__bcc_ci']['statuses'], array_flip($groupIds));
        }

        public static function getMembershipStatus(int $userId, int $groupId): ?string
        {
            $GLOBALS['__bcc_ci']['reads'][] = 'one:' . $groupId;

            return $GLOBALS['__bcc_ci']['fails'] ? null : ($GLOBALS['__bcc_ci']['statuses'][$groupId] ?? null);
        }

        /** @param int[] $groupIds @return array<int, object> */
        public static function findManyByIds(array $groupIds): array
        {
            $out = [];
            foreach ($groupIds as $id) {
                $out[$id] = (object) ['post_title' => 'Group ' . $id, 'post_name' => 'group-' . $id];
            }

            return $out;
        }
    }
}

namespace BCC\Trust\Core\Services\Feed {
    /** @param int[] $ids */
    function update_meta_cache(string $type, array $ids): void
    {
    }

    function get_post_meta(int $postId, string $key, bool $single = false): string
    {
        return $key === 'peepso_group_id' ? (string) ($GLOBALS['__bcc_ci']['groups'][$postId] ?? '') : '';
    }
}

namespace BCC\Trust\Core\Repositories {
    class CommentRepository
    {
        /** @param list<int> $parentPostIds @return array<int, int> */
        public function countsByParentPostIds(array $parentPostIds, int $hideBlockedFor = 0): array
        {
            return array_fill_keys($parentPostIds, 7);
        }
    }
}

namespace {
    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return false;
        }
    }
}
