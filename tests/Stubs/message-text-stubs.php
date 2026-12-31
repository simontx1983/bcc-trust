<?php

declare(strict_types=1);

/**
 * MessageTextAsTypedTest: the sender's own waiting messages, on top of the
 * inbox and thread stand-ins. Load in a separate process, before
 * MessagesService.
 */

namespace {
    require_once __DIR__ . '/deleted-member-thread-stubs.php';

    function get_post(mixed $id = null): mixed
    {
        return null;
    }

    /** @param list<int> $ids */
    function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
    {
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorMsgQueueRepository
    {
        /** @var list<string> the waiting texts, as typed */
        public static array $bodies = [];

        public static function countPendingBySender(int $senderId): int
        {
            return count(self::$bodies);
        }

        /** @return list<object> */
        public static function findPendingBySender(int $senderId, int $limit, int $offset): array
        {
            return array_map(
                static fn (string $body): object => (object) [
                    'id'         => '51',
                    'page_id'    => '300',
                    'body'       => $body,
                    'created_at' => '2026-12-28 12:00:00',
                ],
                self::$bodies
            );
        }
    }
}
