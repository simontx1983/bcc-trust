<?php

declare(strict_types=1);

/**
 * Collaborator fakes for WalletRemovalCleanupTest. Load only in a separate
 * process, before any of these classes is autoloaded. WalletRemovalCleanup
 * and bcc-core's AsyncDispatcher are the real ones; the SQL behind the fakes
 * is pinned by tests/Integration/WalletRemovalCleanupIntegrationTest.php.
 */

namespace {
    final class CleanupWorld
    {
        /** Every call that reads or writes, in order. @var list<string> */
        public static array $steps = [];

        /** Steps that throw. @var list<string> */
        public static array $failing = [];

        /** Steps after which something is still there. @var list<string> */
        public static array $left = [];

        public static bool $linked = false;
        public static bool $accountExists = true;
        public static int $bonusPage = 70;
        public static string $bonus = 'written';
        /** @var list<object> the member's verified wallets */
        public static array $wallets = [];

        /** Waiting events: "hook json(args)" => time. @var array<string, int> */
        public static array $jobs = [];
        public static bool $refuseJobs = false;

        /** @var list<string> */
        public static array $errors = [];

        /** Record a call; false when this step leaves something behind. */
        public static function step(string $name): bool
        {
            self::$steps[] = $name;
            if (in_array($name, self::$failing, true)) {
                throw new \RuntimeException($name . ' did not run');
            }

            return !in_array($name, self::$left, true);
        }

        /** @param array<int, mixed> $args */
        public static function key(string $hook, array $args): string
        {
            return $hook . ' ' . json_encode($args);
        }
    }

    /** As in WordPress: an identical event within ten minutes is refused. @param array<int, mixed> $args */
    function wp_schedule_single_event(int $at, string $hook, array $args = []): bool
    {
        $key = CleanupWorld::key($hook, $args);
        if (CleanupWorld::$refuseJobs || isset(CleanupWorld::$jobs[$key])) {
            return false;
        }
        CleanupWorld::$jobs[$key] = $at;
        CleanupWorld::$steps[]    = 'stored';

        return true;
    }

    /** @param array<int, mixed> $args */
    function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        return CleanupWorld::$jobs[CleanupWorld::key($hook, $args)] ?? false;
    }

    /** @param array<int, mixed> $args */
    function wp_clear_scheduled_hook(string $hook, array $args = []): int
    {
        unset(CleanupWorld::$jobs[CleanupWorld::key($hook, $args)]);

        return 1;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        CleanupWorld::$steps[] = $hook . ':' . implode(':', $args);
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            \CleanupWorld::$errors[] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function info(string $message, array $context = []): void
        {
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class WalletRepository
    {
        public static function linkExistsOrThrow(int $id): bool
        {
            \CleanupWorld::step('link');

            return \CleanupWorld::$linked;
        }

        public static function linkDataLeftOrThrow(int $id): bool
        {
            return !\CleanupWorld::step('data-read-back');
        }

        /** @return list<object> */
        public static function getForUserOrThrow(int $userId, ?string $type = null, bool $verifiedOnly = false): array
        {
            \CleanupWorld::step('wallets');

            return \CleanupWorld::$wallets;
        }
    }

    final class NftHoldingsRepository
    {
        public static function deleteForWalletLink(int $id): int
        {
            \CleanupWorld::step('holdings:' . $id);

            return 0;
        }
    }

    final class NftSelectionRepository
    {
        public static function deleteForWalletLink(int $id, int $userId): int
        {
            \CleanupWorld::step('selections:' . $id . ':' . $userId);

            return 0;
        }
    }

    final class DelegationRepository
    {
        public static function deleteForWalletLink(int $id): void
        {
            \CleanupWorld::step('delegations:' . $id);
        }
    }

    final class CollectionRepository
    {
        public static function forgetWalletLink(int $id): void
        {
            \CleanupWorld::step('collections:' . $id);
        }
    }

    final class ValidatorRepository
    {
        public static function forgetWalletLink(int $id): void
        {
            \CleanupWorld::step('validators:' . $id);
        }
    }

    final class SignalRepository
    {
        public static function deleteUnlinkedRow(int $id, int $userId): void
        {
            \CleanupWorld::step('points:' . $id . ':' . $userId);
        }

        public static function unlinkedRowLeftOrThrow(int $id, int $userId): bool
        {
            return !\CleanupWorld::step('points-read-back');
        }
    }

    final class ClaimRepository
    {
        public static function accountExistsStrict(int $userId): bool
        {
            \CleanupWorld::step('account');

            return \CleanupWorld::$accountExists;
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    final class QuestProgressRepository
    {
        public function hasCompletionOrThrow(int $userId, string $slug): bool
        {
            return !\CleanupWorld::step('quest-read-back');
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self
        {
            return new self();
        }

        public function scoreRepository(): object
        {
            return new class {
                public function getPageIdForOwnerOrThrow(int $userId): int
                {
                    \CleanupWorld::step('page');

                    return \CleanupWorld::$bonusPage;
                }
            };
        }
    }
}

namespace BCC\Trust\Core\Services {
    final class MemberSelfPageService
    {
        public static function isSelfPage(int $pageId): bool
        {
            return $pageId > 1000;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class WalletRemovalCommunityCheck
    {
        public static function bookFor(int $userId, int $chainId): bool
        {
            return \CleanupWorld::step('groups:' . $userId . ':' . $chainId);
        }
    }

    final class BonusService
    {
        public const FAILED = 'failed';

        public static function recomputeAndApply(int $pageId, int $userId): string
        {
            \CleanupWorld::step('bonus:' . $pageId . ':' . $userId);

            return \CleanupWorld::$bonus;
        }
    }
}
