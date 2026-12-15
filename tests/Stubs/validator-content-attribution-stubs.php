<?php

declare(strict_types=1);

namespace {
    final class AttributionWpdb
    {
        public string $posts = 'wp_posts';
        public string $last_error = '';
        /** @var list<object>|null */
        public ?array $last_result = [];
        /** @var array<int,array{author:int,body:string}> */
        public array $bodies = [];
        public bool $unavailable = false;
        private int $id = 0;

        public function prepare(string $sql, int $id): string
        {
            $this->id = $id;
            return $sql;
        }

        public function query(string $sql): int|false
        {
            if ($this->unavailable) {
                return false;
            }
            $row = $this->bodies[$this->id] ?? null;
            $this->last_result = $row === null ? [] : [(object) [
                'ID' => (string) $this->id,
                'post_author' => (string) $row['author'],
                'post_content' => $row['body'],
            ]];
            return count($this->last_result);
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string,mixed> $context */
        public static function error(string $message, array $context = []): void {}
        /** @param array<string,mixed> $context */
        public static function warning(string $message, array $context = []): void {}
    }
}

namespace BCC\Core\Repositories {

final class PostMetaRepository
{
    /** @var array<int,array<string,list<string>>> */
    public static array $rows = [];
    public static bool $unavailable = false;
    /** @var list<string> */
    public static array $unavailableKeys = [];
    public static bool $failWrites = false;
    /** @var list<array{int,string,string}> */
    public static array $writes = [];

    /** @param list<int> $ids @param list<string> $keys @return array<int,array<string,list<string>>>|null */
    public static function valuesOrUnknown(array $ids, array $keys): ?array
    {
        return self::$unavailable || array_intersect($keys, self::$unavailableKeys) !== []
            ? null : array_intersect_key(self::$rows, array_flip($ids));
    }

    public static function replaceWithOneRow(int $id, string $key, string $value): bool
    {
        self::$writes[] = [$id, $key, $value];
        if (self::$unavailable || self::$failWrites) {
            return false;
        }
        self::$rows[$id][$key] = [$value];
        return true;
    }
}
}
