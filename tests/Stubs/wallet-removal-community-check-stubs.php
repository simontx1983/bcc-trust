<?php

declare(strict_types=1);

/**
 * WalletRemovalCommunityCheckTest: both kinds of wallet community in one
 * world. The holder side, PeepSo and WordPress are those of
 * revocation-fail-safe-stubs.php; this adds the delegator side, the account
 * and an event store that can refuse. Load only in a separate process.
 *
 * REAL: WalletRemovalCommunityCheck, both revoke services, HoldingsService,
 * MissingWalletStop and bcc-core's AsyncDispatcher.
 */

namespace {
    final class CommunityCheckWorld
    {
        /** @var list<int> accounts that are gone; null: can't be read */
        public static ?array $goneAccounts = [];

        /** What the delegator communities need can't be read. */
        public static bool $failDelegatorGates = false;

        /** @var array<int, float> wallet link => what it delegates; none: nothing */
        public static array $stakes = [];

        /** The chain gives no answer. */
        public static bool $chainDown = false;

        /** @var list<?int> the end each question to the chain was given, as seconds from then */
        public static array $chainAsked = [];

        public static bool $refuseEvents = false;

        public static function reset(): void
        {
            self::$goneAccounts       = self::$stakes = self::$chainAsked = [];
            self::$failDelegatorGates = self::$chainDown = self::$refuseEvents = false;
        }
    }

    /** @param array<int, mixed> $args */
    function wp_schedule_single_event(int $at, string $hook, array $args = []): bool
    {
        if (CommunityCheckWorld::$refuseEvents) {
            return false;
        }
        $GLOBALS['__bcc_sched'][] = [$at, $hook, $args];

        return true;
    }

    require_once __DIR__ . '/revocation-fail-safe-stubs.php';
}

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        public static function accountExistsStrict(int $userId): bool
        {
            if (\CommunityCheckWorld::$goneAccounts === null) {
                throw new \RuntimeException('injected fault');
            }

            return !in_array($userId, \CommunityCheckWorld::$goneAccounts, true);
        }
    }

    final class ValidatorGroupRepository
    {
        public static function getGateConfig(int $groupId): ?\BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig
        {
            $chainId = \BccRevokeWorld::$delegatorChains[$groupId] ?? null;

            return $chainId === null
                ? null
                : new \BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig($groupId, $chainId, 4242, 'cosmosvaloper1fixture', 1.0);
        }

        /**
         * @param list<int> $groupIds
         * @return array<int, \BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig>|null
         */
        public static function findManyByGroupIdsOrUnknown(array $groupIds): ?array
        {
            if (\CommunityCheckWorld::$failDelegatorGates) {
                return null;
            }
            $out = [];
            foreach ($groupIds as $groupId) {
                $out[$groupId] = self::getGateConfig($groupId);
            }

            return array_filter($out);
        }

        /** @return list<int> */
        public static function listValidatorGroupIdsAfter(int $afterId, int $limit): array
        {
            return array_values(array_filter(
                array_keys(\BccRevokeWorld::$delegatorChains),
                static fn (int $id): bool => $id > $afterId
            ));
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
    use BCC\Trust\Onchain\Repositories\WalletRepository;
    use BCC\Trust\Onchain\ValueObjects\DelegationVerdict;
    use BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig;

    /** The real one's answers: a wallet read that failed is "unknown", no wallet is a no without asking. */
    final class DelegationEligibilityService
    {
        public function verdictFor(int $userId, ValidatorGatedGroupConfig $config, ?int $deadlineAt = null): DelegationVerdict
        {
            try {
                $wallets = array_filter(
                    WalletRepository::getForUserOrThrow($userId, null, true),
                    static fn (object $wallet): bool => (int) $wallet->chain_id === $config->chainId
                );
            } catch (RepositoryReadFailure) {
                return DelegationVerdict::unknown($config->minStake, null);
            }
            if ($wallets === []) {
                return DelegationVerdict::noWallet($config->minStake);
            }

            \CommunityCheckWorld::$chainAsked[] = $deadlineAt === null ? null : $deadlineAt - time();
            if (\CommunityCheckWorld::$chainDown) {
                return DelegationVerdict::unknown($config->minStake, null);
            }
            $stake = 0.0;
            foreach ($wallets as $wallet) {
                $stake += \CommunityCheckWorld::$stakes[(int) $wallet->id] ?? 0.0;
            }

            return $stake >= $config->minStake
                ? DelegationVerdict::eligible($config->minStake, $stake)
                : DelegationVerdict::ineligible($config->minStake, $stake);
        }
    }
}
