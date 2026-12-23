<?php
/**
 * bcc-core's Halls reads and the chain lookup for HallsListReadFailureTest.
 * SUBPROCESS-ONLY: it declares classes other tests load for real.
 *
 * `$rows` / `$total` are what the reads answer; null = the read did not run.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    final class PeepSoGroupRepository
    {
        /** @var list<object>|null */
        public static ?array $rows = [];
        public static ?int $total = 0;
        /** @var list<array{string, list<mixed>}> */
        public static array $calls = [];

        /** @return list<object>|null */
        public static function listHallsOrUnknown(?int $chainId, int $offset, int $limit, string $query = '', ?string $hallKind = null): ?array
        {
            self::$calls[] = ['list', [$chainId, $offset, $limit, $query, $hallKind]];

            return self::$rows;
        }

        public static function countHallsOrUnknown(?int $chainId = null, string $query = '', ?string $hallKind = null): ?int
        {
            self::$calls[] = ['count', [$chainId, $query, $hallKind]];

            return self::$total;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ChainRepository
    {
        public static function resolveIdAnyState(string $slug): ?int
        {
            return $slug === 'cosmos' ? 7 : null;
        }
    }
}
