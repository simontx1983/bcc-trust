<?php

declare(strict_types=1);

namespace BCC\Core\Repositories;

final class PostMetaRepository
{
    /** @var array<int,array<string,list<string>>> */
    public static array $rows = [];
    public static bool $unavailable = false;
    /** @var list<array{int,string,string}> */
    public static array $writes = [];

    /** @param list<int> $ids @param list<string> $keys @return array<int,array<string,list<string>>>|null */
    public static function valuesOrUnknown(array $ids, array $keys): ?array
    {
        return self::$unavailable ? null : array_intersect_key(self::$rows, array_flip($ids));
    }

    public static function replaceWithOneRow(int $id, string $key, string $value): bool
    {
        self::$writes[] = [$id, $key, $value];
        if (self::$unavailable) {
            return false;
        }
        self::$rows[$id][$key] = [$value];
        return true;
    }
}
