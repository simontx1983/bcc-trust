<?php
/**
 * Stand-ins for ValidatorRevokeSweepPlaceTest: the REAL
 * ValidatorGroupRevokeService walks member lists held in memory.
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses).
 *
 * Fixture shape ($GLOBALS['__bcc_vsweep']):
 *   groups     array<int, list<array{int, string}>>  group id => [user id, role] in list order
 *   leaves     list<int>              members who no longer qualify
 *   unknown    list<int>              members the chain gives no answer for
 *   no_wallet  list<int>              members without a wallet on the chain
 *   refused    list<int>              members whose leave() is refused
 *   checked    list<int>              every member checked, in order
 *   no_gate    list<int>              groups that are no delegator community any more
 *   on_check   (\Closure(int): void)|null   runs during one member's check
 *   guard      list<bool>             the "ours" mark at each leave()
 *   options    array<string, mixed>   the options table
 *   locks      list<array{string, int}>  every lock asked for, and how long it may take
 */

declare(strict_types=1);

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', sys_get_temp_dir() . '/');
    }
    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }
    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value): mixed
        {
            return $GLOBALS['__bcc_vsweep']['filters'][$hook] ?? $value;
        }
    }
    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed
        {
            return $GLOBALS['__bcc_vsweep']['options'][$name] ?? $default;
        }
    }
    if (!function_exists('wp_cache_delete')) {
        function wp_cache_delete(int|string $key, string $group = ''): bool
        {
            return true;
        }
        function wp_cache_get(int|string $key, string $group = ''): mixed
        {
            return false;
        }
        function wp_cache_set(int|string $key, mixed $data, string $group = '', int $expire = 0): bool
        {
            return true;
        }
    }
    if (!function_exists('update_option')) {
        function update_option(string $name, mixed $value, mixed $autoload = null): bool
        {
            $GLOBALS['__bcc_vsweep']['options'][$name] = $value;
            return true;
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void {}
        }
    }
}

namespace BCC\Core\DB {
    if (!class_exists(AdvisoryLock::class, false)) {
        final class AdvisoryLock
        {
            public static function acquire(string $name, int $timeout = 0): bool
            {
                $GLOBALS['__bcc_vsweep']['locks'][] = [$name, $timeout];
                return true;
            }

            public static function release(string $name): void {}
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            /** @return list<object> OFFSET-paged over the list as it is NOW, as the real one. */
            public static function listGroupMembers(int $groupId, int $offset, int $limit): array
            {
                return array_map(
                    static fn (array $m): object => (object) ['user_id' => (string) $m[0], 'role' => $m[1]],
                    array_slice($GLOBALS['__bcc_vsweep']['groups'][$groupId] ?? [], $offset, $limit)
                );
            }

            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                foreach ($GLOBALS['__bcc_vsweep']['groups'][$groupId] ?? [] as $m) {
                    if ($m[0] === $userId) {
                        return $m[1];
                    }
                }
                return null;
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoGroupWriter::class, false)) {
        final class PeepSoGroupWriter
        {
            public static function leave(int $userId, int $groupId): bool
            {
                $GLOBALS['__bcc_vsweep']['guard'][] = \BCC\Trust\Onchain\Services\NftGroupRevokeService::$systemRevokeInProgress;
                if (in_array($userId, $GLOBALS['__bcc_vsweep']['refused'], true)) {
                    return false;
                }
                $GLOBALS['__bcc_vsweep']['groups'][$groupId] = array_values(array_filter(
                    $GLOBALS['__bcc_vsweep']['groups'][$groupId] ?? [],
                    static fn (array $m): bool => $m[0] !== $userId
                ));
                return true;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function log(string $action, int $targetId, array $meta = [], string $type = '', int $userId = 0): void
            {
                $GLOBALS['__bcc_vsweep']['audit'][] = [$action, $userId, $meta['reason'] ?? null];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(ChainRepository::class, false)) {
        final class ChainRepository
        {
            public static function findByIdAnyStateStrict(int $chainId): ?object
            {
                return null;
            }
        }
    }

    if (!class_exists(WalletRepository::class, false)) {
        final class WalletRepository
        {
            public const MEMBERS_WITHOUT_WALLET_MAX = 5000;

            /**
             * @param array<int, object|null> $chains
             * @return list<array{chain_id: int, group_id: int, user_id: int}>
             */
            public static function removableWithoutWalletOnChainsOrThrow(string $kind, array $chains): array
            {
                $rows = [];
                foreach (array_keys($GLOBALS['__bcc_vsweep']['groups']) as $groupId) {
                    foreach (self::removableMembersWithoutWalletOrThrow($groupId, 8, null) as $user) {
                        $rows[] = ['chain_id' => 8, 'group_id' => $groupId, 'user_id' => $user];
                    }
                }
                return $rows;
            }

            /** @return array{all: int, chains: array<int, int>} */
            public static function countRemovablePeopleByChainOrThrow(string $kind): array
            {
                $people = count(array_unique(array_merge(...array_map(
                    self::removable(...),
                    array_keys($GLOBALS['__bcc_vsweep']['groups'])
                ))));
                return ['all' => $people, 'chains' => [8 => $people]];
            }

            /** @return list<int> */
            public static function removableMembersWithoutWalletOrThrow(int $groupId, int $chainId, ?object $chain): array
            {
                return array_values(array_intersect(self::removable($groupId), $GLOBALS['__bcc_vsweep']['no_wallet']));
            }

            public static function countRemovableMembersOrThrow(int $groupId): int
            {
                return count(self::removable($groupId));
            }

            /** @return list<int> */
            private static function removable(int $groupId): array
            {
                return array_column(array_filter(
                    $GLOBALS['__bcc_vsweep']['groups'][$groupId] ?? [],
                    static fn (array $m): bool => $m[1] !== 'member_owner'
                ), 0);
            }
        }
    }

    if (!class_exists(ValidatorGroupRepository::class, false)) {
        final class ValidatorGroupRepository
        {
            /** @return list<int> */
            public static function listValidatorGroupIdsAfter(int $afterId, int $limit): array
            {
                $ids = array_filter(array_keys($GLOBALS['__bcc_vsweep']['groups']), static fn (int $id): bool => $id > $afterId);
                sort($ids);
                return array_slice($ids, 0, $limit);
            }

            public static function getGateConfig(int $groupId): ?\BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig
            {
                if (in_array($groupId, $GLOBALS['__bcc_vsweep']['no_gate'] ?? [], true)) {
                    return null;
                }
                return new \BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig($groupId, 8, 4242, 'cosmosvaloper1fixture', 1.0);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    if (!class_exists(NftGroupRevokeService::class, false)) {
        final class NftGroupRevokeService
        {
            public const SWEEP_LOCK = 'bcc_gated_group_revoke_sweep';
            public static bool $systemRevokeInProgress = false;
        }
    }

    if (!class_exists(DelegationEligibilityService::class, false)) {
        final class DelegationEligibilityService
        {
            public function verdictFor(
                int $userId,
                \BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig $config,
                ?int $deadlineAt = null
            ): \BCC\Trust\Onchain\ValueObjects\DelegationVerdict {
                $GLOBALS['__bcc_vsweep']['checked'][] = $userId;
                if (($GLOBALS['__bcc_vsweep']['on_check'] ?? null) !== null) {
                    ($GLOBALS['__bcc_vsweep']['on_check'])($userId);
                }
                if (in_array($userId, $GLOBALS['__bcc_vsweep']['unknown'], true)) {
                    return \BCC\Trust\Onchain\ValueObjects\DelegationVerdict::unknown($config->minStake, null);
                }
                if (in_array($userId, $GLOBALS['__bcc_vsweep']['no_wallet'], true)) {
                    return \BCC\Trust\Onchain\ValueObjects\DelegationVerdict::noWallet($config->minStake);
                }
                return in_array($userId, $GLOBALS['__bcc_vsweep']['leaves'], true)
                    ? \BCC\Trust\Onchain\ValueObjects\DelegationVerdict::ineligible($config->minStake, 0.0)
                    : \BCC\Trust\Onchain\ValueObjects\DelegationVerdict::eligible($config->minStake, 5.0);
            }
        }
    }
}
