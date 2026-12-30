<?php

declare(strict_types=1);

/**
 * Collaborator fakes for WalletLeftoverCheckTest. Load only in a separate
 * process, before any of these classes is autoloaded. WalletLeftoverCheck is
 * the real one; the SQL behind the fakes is pinned by
 * tests/Integration/WalletLeftoverIntegrationTest.php.
 */

namespace {
    final class LeftoverWorld
    {
        /** What each part's table holds: id => is it a leftover. @var array<string, array<int, bool>> */
        public static array $rows = ['link_data' => [], 'points' => [], 'claims' => [], 'quest' => []];

        /** Pages: id => [stored bonus, owner, bonus that comes out now (null: can't be read)]. @var array<int, array{float, int, ?float}> */
        public static array $pages = [];

        public static bool $anyLink = true;
        public static bool $lockFree = true;

        /** Reads that throw. @var list<string> */
        public static array $failing = [];

        /** Reads that ran, "part:after". @var list<string> */
        public static array $reads = [];

        /** Every repair. @var list<string> */
        public static array $writes = [];

        /** @var array<string, array<string, mixed>> the line of each part */
        public static array $lines = [];

        /** @var list<string> */
        public static array $errors = [];

        /** @var array<string, mixed> */
        public static array $options = [];

        /** Seconds each look at the clock takes. */
        public static float $tick = 0.0;
        public static float $now = 1000.0;

        /** @return list<array{id: int, user_id: int, left: bool}> */
        public static function read(string $part, int $after, int $limit): array
        {
            self::$reads[] = $part . ':' . $after;
            if (in_array($part, self::$failing, true)) {
                throw new \RuntimeException($part . ' did not run');
            }
            $out = [];
            foreach (self::$rows[$part] as $id => $left) {
                if ($id > $after && count($out) < $limit) {
                    $out[] = ['id' => $id, 'user_id' => $id + 1000, 'left' => $left];
                }
            }

            return $out;
        }
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return LeftoverWorld::$options[$name] ?? $default;
    }

    function update_option(string $name, mixed $value, mixed $autoload = null): bool
    {
        LeftoverWorld::$options[$name] = $value;

        return true;
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            \LeftoverWorld::$errors[] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            \LeftoverWorld::$errors[] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
            $part = $context['part'];
            unset($context['part']);
            \LeftoverWorld::$lines[$part] = $context;
        }
    }
}

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $name, int $timeout = 0): bool
        {
            return \LeftoverWorld::$lockFree;
        }

        public static function release(string $name): void
        {
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSo
    {
        public static function get_page_owner(int $pageId): ?int
        {
            return \LeftoverWorld::$pages[$pageId][1] ?: null;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class WalletLeftoverRepository
    {
        public static function anyLinkOrThrow(): bool
        {
            if (in_array('links', \LeftoverWorld::$failing, true)) {
                throw new \RuntimeException('links did not run');
            }

            return \LeftoverWorld::$anyLink;
        }

        /** @return list<array{id: int, user_id: int, left: bool}> */
        public static function linkIdsAfterOrThrow(int $after, int $limit): array
        {
            return \LeftoverWorld::read('link_data', $after, $limit);
        }

        /** @return list<array{id: int, user_id: int, left: bool}> */
        public static function pointsAfterOrThrow(int $after, int $limit): array
        {
            return \LeftoverWorld::read('points', $after, $limit);
        }

        /** @return list<array{id: int, user_id: int, left: bool}> */
        public static function claimsAfterOrThrow(int $after, int $limit): array
        {
            return \LeftoverWorld::read('claims', $after, $limit);
        }

        /** @return list<array{id: int, user_id: int, left: bool}> */
        public static function questsAfterOrThrow(int $after, int $limit): array
        {
            return \LeftoverWorld::read('quest', $after, $limit);
        }

        /** @return array<int, float> */
        public static function bonusPagesAfterOrThrow(int $after, int $limit): array
        {
            \LeftoverWorld::$reads[] = 'bonus:' . $after;
            $later = array_filter(\LeftoverWorld::$pages, static fn (int $id): bool => $id > $after, ARRAY_FILTER_USE_KEY);

            return array_map(static fn (array $page): float => $page[0], array_slice($later, 0, $limit, true));
        }
    }

    final class SignalRepository
    {
        public static function deleteUnlinkedRow(int $id, int $userId): void
        {
            \LeftoverWorld::$writes[] = "points:{$id}:{$userId}";
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    function microtime(bool $asFloat = false): float
    {
        return \LeftoverWorld::$now += \LeftoverWorld::$tick;
    }

    final class WalletRemovalCleanup
    {
        public static function removeDeadLinkData(int $linkId): void
        {
            \LeftoverWorld::$writes[] = "link_data:{$linkId}";
        }

        public static function settleQuest(int $userId): bool
        {
            \LeftoverWorld::$writes[] = "quest:{$userId}";

            return true;
        }
    }

    final class BonusService
    {
        public static function computeBonus(int $pageId, int $userId): float
        {
            return \LeftoverWorld::$pages[$pageId][2] ?? throw new \RuntimeException('signals did not run');
        }

        public static function recomputeAndApply(int $pageId, int $userId): string
        {
            \LeftoverWorld::$writes[] = "bonus:{$pageId}:{$userId}";

            return 'written';
        }
    }
}
