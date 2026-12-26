<?php

declare(strict_types=1);

/**
 * Collaborator fakes for PointsMoveWithTheWalletTest. Load only in a separate
 * process, before any of these classes is autoloaded. The services under test
 * (SignalRefreshService, WalletSignalWriteService, CronService) are the real
 * ones; the SQL behind SignalRepository's answers is pinned by
 * PointsFollowTheWalletLinkIntegrationTest.
 */

namespace {
    final class PointsWorld
    {
        /** What the next write answers. @var array{stored: bool, moved_from: int} */
        public static array $written = ['stored' => true, 'moved_from' => 0];

        /** @var list<string> writes and recomputes, in order */
        public static array $steps = [];

        /** Whose rows were asked for. @var list<int> */
        public static array $cacheAskedFor = [];

        /** The member's wallets to refresh. @var array<string, list<string>> */
        public static array $wallets = ['ethereum' => ['0xabc']];

        /** false = the provider doesn't answer */
        public static bool $providerAnswers = true;

        /** The member who has a fresh row, 0 for nobody. */
        public static int $cachedFor = 0;

        /** The member's rows with a linked wallet, by chain. @var array<string, object> */
        public static array $linkedSignals = [];

        /** @var array<string, \Closure> */
        public static array $listeners = [];
    }
}

namespace BCC\Core\Contracts {
    if (!interface_exists(__NAMESPACE__ . '\\WalletSignalWriteInterface')) {
        interface WalletSignalWriteInterface
        {
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSo
    {
        public static function get_page_owner(int $pageId): ?int
        {
            return $pageId === 70 ? 7 : null;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class SignalRepository
    {
        /** @return array<string, mixed>|null */
        public static function get_cached(int $userId, string $address, string $chain): ?array
        {
            \PointsWorld::$cacheAskedFor[] = $userId;

            return $userId === \PointsWorld::$cachedFor ? ['user_id' => $userId, 'score_contribution' => 1.0] : null;
        }

        /**
         * @param array<string, mixed> $data
         * @return array{stored: bool, moved_from: int}
         */
        public static function upsert(array $data): array
        {
            \PointsWorld::$steps[] = 'write:' . $data['user_id'];

            return \PointsWorld::$written;
        }

        /**
         * @param array<string, mixed> $extra
         * @return array{stored: bool, moved_from: int}
         */
        public static function upsertTrustSignal(int $userId, string $chain, string $address, string $role, string $contract = '', array $extra = []): array
        {
            \PointsWorld::$steps[] = 'write:' . $userId;

            return \PointsWorld::$written;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class SignalFetcher
    {
        /** @return array<string, list<string>> */
        public static function get_connected_wallets(int $userId): array
        {
            return \PointsWorld::$wallets;
        }

        /** @return array<string, mixed>|null */
        public static function fetch(string $address, string $chain, bool $force = false): ?array
        {
            return \PointsWorld::$providerAnswers ? ['tx_count' => 10] : null;
        }
    }

    final class SignalScorer
    {
        /** @param array<string, mixed> $signals */
        public static function score(array $signals): float
        {
            return 5.0;
        }
    }

    final class BonusService
    {
        public static function recomputeForMember(int $userId): void
        {
            \PointsWorld::$steps[] = 'member:' . $userId;
        }

        public static function recomputeAndApply(int $pageId, int $userId): string
        {
            \PointsWorld::$steps[] = 'page:' . $pageId . ':' . $userId;

            return 'written';
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class WalletSignalRepository
    {
        /** @param array<int, mixed> $args */
        public static function __callStatic(string $name, array $args): mixed
        {
            \PointsWorld::$steps[] = 'signals:' . $name;

            return $name === 'getAllForUser' ? \PointsWorld::$linkedSignals : null;
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class PageDataLoader
    {
        public static function bustForUser(int $userId): void
        {
            \PointsWorld::$steps[] = 'bust:' . $userId;
        }
    }

    function add_action(string $hook, \Closure $callback, int $priority = 10, int $args = 1): void
    {
        \PointsWorld::$listeners[$hook] = static fn (mixed ...$all): mixed => $callback(...array_slice($all, 0, $args));
    }
}
