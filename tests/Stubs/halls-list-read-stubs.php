<?php
/**
 * bcc-core's Halls reads and the chain lookup for HallsListReadFailureTest.
 * SUBPROCESS-ONLY: it declares classes other tests load for real.
 *
 * `$rows` / `$total` / `$names` are what the reads answer; null = the read
 * did not run. `$chain` is the chain table: 'ok', 'fails' (no read runs) or
 * 'recovers' (the first lookup fails, the strict one runs).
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
        public static function listHallsOrUnknown(?int $chainId, int $offset, int $limit, string $query = '', ?string $hallKind = null, bool $includeSecret = false): ?array
        {
            self::$calls[] = ['list', [$chainId, $offset, $limit, $query, $hallKind, $includeSecret]];

            return self::$rows;
        }

        public static function countHallsOrUnknown(?int $chainId = null, string $query = '', ?string $hallKind = null, bool $includeSecret = false): ?int
        {
            self::$calls[] = ['count', [$chainId, $query, $hallKind, $includeSecret]];

            return self::$total;
        }

        /** @var array<int, object>|null */
        public static ?array $names = [];

        /** @return array<int, object>|null */
        public static function findManyByIdsOrUnknown(array $ids): ?array
        {
            self::$calls[] = ['names', [$ids]];

            return self::$names;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ChainRepository
    {
        public static string $chain = 'ok';

        public static function resolveIdAnyState(string $slug): ?int
        {
            return $slug === 'cosmos' && self::$chain === 'ok' ? 7 : null;
        }

        public static function findBySlugAnyStateStrict(string $slug): ?object
        {
            if (self::$chain === 'fails') {
                throw new RepositoryReadFailure('ChainRepository', __FUNCTION__, 'test');
            }

            return $slug === 'cosmos' ? (object) ['id' => '7', 'slug' => 'cosmos'] : null;
        }
    }

    final class HallRepository
    {
        /** @param list<int> $ids  @return array<int, string> */
        public static function postStatuses(array $ids): array
        {
            return array_fill_keys($ids, 'publish');
        }
    }
}
