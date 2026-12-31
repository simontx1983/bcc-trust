<?php
/**
 * Doubles for WatchPostNamesNoCardTest (subprocess-only), at the real names.
 *
 * Fixture ($GLOBALS['__bcc_wpn']):
 *   batches array<int, object>  bcc_watch_batches rows by id
 *   open    list<object>        the member's watch_meta rows without a batch
 *   log     list<array>         what happened, in order
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories {
    final class WatchBatchRepository
    {
        /**
         * @param list<int> $ids
         * @return array<int, object>
         */
        public function findManyByIds(array $ids): array
        {
            return array_intersect_key($GLOBALS['__bcc_wpn']['batches'], array_flip($ids));
        }
    }

    final class WatchingRepository
    {
        /** @return list<object> */
        public function findOpenWatchMetaForUser(int $userId): array
        {
            unset($userId);

            return $GLOBALS['__bcc_wpn']['open'];
        }
    }

    final class WatchMetaRepository
    {
        /** @param list<int> $followIds */
        public function stampBatch(array $followIds, string $batchId): int
        {
            $GLOBALS['__bcc_wpn']['log'][] = ['stamp', $followIds, $batchId];

            return count($followIds);
        }
    }
}

namespace BCC\Trust\Core\Services {
    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['__bcc_wpn']['log'][] = [$hook, $args];
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<mixed> $args */
            public static function __callStatic(string $level, array $args): void
            {
            }
        }
    }
}
