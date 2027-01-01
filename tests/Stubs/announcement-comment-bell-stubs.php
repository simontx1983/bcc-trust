<?php
/**
 * Stubs for AnnouncementCommentBellTest. Subprocess-only.
 *
 * Real: AnnouncementCommentService::create(), NotificationDispatcher,
 * NotificationRepository's unread read, NotificationPrefs. Doubled, in
 * $GLOBALS['__bcc_acb']:
 *   operators  array<int, array{state: string, user_id: int|null}>  page id => who operates it now
 *   events     list<list<mixed>>  every bcc_announcement_comment_created, its arguments
 *   listener   callable           what hears that event
 *   read_fails bool               the unread read fails
 *   blocked    list<int>          members the operator blocked
 *   read       list<int>          positions in $GLOBALS['__bcc_mna']['bells'] that were read
 */

declare(strict_types=1);

namespace {
    function do_action(string $hook, mixed ...$args): void
    {
        if ($hook === 'bcc_announcement_comment_created') {
            $GLOBALS['__bcc_acb']['events'][] = $args;
            ($GLOBALS['__bcc_acb']['listener'])(...array_slice($args, 0, 3));
        }
    }

    /** Answers hasUnreadAbout() from the bells written so far. */
    final class AnnouncementCommentBellWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';

        public function prepare(string $sql, mixed ...$args): string
        {
            if (preg_match_all('/%[ds]/', $sql) !== count($args)) {
                throw new \LogicException('one argument per placeholder: ' . $sql);
            }

            return (string) json_encode([$sql, $args]);
        }

        public function get_var(string $prepared): ?string
        {
            if ($GLOBALS['__bcc_acb']['read_fails']) {
                $this->last_error = 'MySQL server has gone away';

                return null;
            }
            [, $args] = json_decode($prepared, true);
            [$userId, , $type, $externalId] = $args;
            foreach ($GLOBALS['__bcc_mna']['bells'] as $i => $bell) {
                if ($bell['to'] === $userId && $bell['type'] === $type && $bell['external_id'] === $externalId
                    && !in_array($i, $GLOBALS['__bcc_acb']['read'], true)
                    && !in_array($bell['from'], array_slice($args, 4), true)) {
                    return (string) ($i + 1);
                }
            }

            return null;
        }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoBlockRepository
    {
        public static function isMutuallyBlockedOrUnknown(int $a, int $b): ?bool
        {
            return false;
        }

        /** @return list<int> */
        public static function getBlockedIdsOrUnknown(int $blockerId, int $limit = 500): array
        {
            return $GLOBALS['__bcc_acb']['blocked'];
        }

        /** @return list<int> */
        public static function getBlockerIdsOrUnknown(int $blockedId, int $limit = 500): array
        {
            return [];
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        public const OPERATOR_UNCLAIMED = 'UNCLAIMED';
        public const OPERATOR_RESOLVED  = 'RESOLVED';
        public const OPERATOR_AMBIGUOUS = 'AMBIGUOUS';

        /** @return array{state: string, user_id: int|null} */
        public static function resolveVerifiedOperatorForPage(int $pageId): array
        {
            return $GLOBALS['__bcc_acb']['operators'][$pageId] ?? ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class AnnouncementCommentRepository
    {
        public function commentsEnabled(int $announcementId, string $metaKey): bool
        {
            return true;
        }

        public function create(int $announcementId, int $userId, string $body, string $nowUtc): int
        {
            return 77;
        }

        public function findOne(int $commentId): \stdClass
        {
            return (object) ['comment_ID' => '77', 'comment_post_ID' => '5002', 'user_id' => '5', 'comment_content' => 'hello', 'comment_date_gmt' => '2026-12-29 10:00:00'];
        }
    }
}
