<?php

declare(strict_types=1);

/**
 * F-521 WalletDisconnectRevokesClaimsTest: recording collaborators for the
 * real BonusService::handleWalletDisconnect(). Load only in a separate
 * process, from setUp(), BEFORE BonusService's collaborators are autoloaded,
 * so these declarations win over the real classes. Never declare them at a
 * test file's top level: that runs in the PARENT process and leaks into the
 * whole unit run.
 *
 * State lives in $GLOBALS['__f521']: `calls` (the recorded calls in order),
 * `revoke_throws` and `chain_id`; W-M1: `wallet_link_id` (what
 * WalletRepository::findIdByUserChainAddress() answers) and `wallet_address`
 * (the address of that link); C1b-2: `current_user` (what
 * get_current_user_id() answers), `initiator` (what initiatorFor() answers),
 * `initiator_reads` and `actors` (the actor each revoke was given).
 */

namespace BCC\Trust\Onchain\Services {
    if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__f521']['current_user'] ?? 0);
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\ClaimService', false)) {
        final class ClaimService
        {
            /** @return array{0: string, 1: int|null} */
            public static function initiatorFor(int $subjectUserId, int $currentUserId): array
            {
                $GLOBALS['__f521']['initiator_reads'][] = [$subjectUserId, $currentUserId];

                return $GLOBALS['__f521']['initiator'] ?? ['system', null];
            }

            public static function revokeAllForUser(int $userId, string $reason, ?string $walletAddress = null, ?int $chainId = null, string $actorKind = 'system', ?int $actorId = null): int
            {
                $GLOBALS['__f521']['calls'][] = ['revokeAllForUser', $userId, $reason, $walletAddress, $chainId];
                $GLOBALS['__f521']['actors'][] = [$actorKind, $actorId];
                if ($GLOBALS['__f521']['revoke_throws']) {
                    throw new \RuntimeException('revoke failed');
                }

                return 1;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\ChainRepository', false)) {
        final class ChainRepository
        {
            public static function resolveId(string $slug): ?int
            {
                return $GLOBALS['__f521']['chain_id'];
            }

            public static function resolveIdAnyState(string $slug): ?int
            {
                return $GLOBALS['__f521']['chain_id_any'] ?? null;
            }

            /** W-M1: WalletLinkWriteService::unlinkWallet() resolves the chain by slug. */
            public static function getBySlug(string $slug): ?object
            {
                $id = $GLOBALS['__f521']['chain_id'];
                return $id === null ? null : (object) ['id' => $id, 'slug' => $slug];
            }
        }
    }
    // W-M1: only what WalletLinkWriteService::unlinkWallet() calls. The link
    // is unverified, so the "last way in" check (which reads the account) is
    // not part of these tests: see WalletRemovalKeepsAWayInTest.
    if (!class_exists(__NAMESPACE__ . '\\WalletRepository', false)) {
        final class WalletRepository
        {
            public static function table(): string
            {
                return 'wp_bcc_wallet_links';
            }

            public static function getByIdOrThrow(int $walletLinkId): ?object
            {
                return (object) [
                    'id'             => $walletLinkId,
                    'user_id'        => 5,
                    'chain_id'       => $GLOBALS['__f521']['chain_id'],
                    'wallet_address' => $GLOBALS['__f521']['wallet_address'] ?? 'cosmos1abc',
                    'verified_at'    => null,
                ];
            }

            public static function findIdByUserChainAddress(int $userId, int $chainId, string $walletAddress): int
            {
                return (int) ($GLOBALS['__f521']['wallet_link_id'] ?? 0);
            }

            public static function delete(int $walletLinkId, int $userId): bool
            {
                $GLOBALS['__f521']['calls'][] = ['delete', $walletLinkId, $userId];

                return true;
            }
        }
    }
    if (!class_exists(__NAMESPACE__ . '\\SignalRepository', false)) {
        final class SignalRepository
        {
            /** @return list<int> */
            public static function idsForWalletOrThrow(int $userId, string $address, string $chain): array
            {
                if (!empty($GLOBALS['__f521']['points_unreadable'])) {
                    throw new \RuntimeException('read did not run');
                }

                return [77];
            }
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\ClaimRepository', false)) {
        final class ClaimRepository
        {
            public static function purgeDisconnectedWallet(int $userId, string $walletAddress, ?int $chainId, string $chainSlug): int
            {
                $GLOBALS['__f521']['calls'][] = ['purgeDisconnectedWallet', $userId, $walletAddress, $chainId, $chainSlug];

                return 1;
            }
        }
    }
}

namespace BCC\Core {
    if (!class_exists(__NAMESPACE__ . '\\ServiceLocator', false)) {
        final class ServiceLocator
        {
            public static function resolvePageOwnerResolver(): object
            {
                return new class {
                    public function getPageForOwner(int $userId): ?int
                    {
                        return null; // no own page: the recompute is skipped
                    }
                };
            }
        }
    }
}

namespace {
    if (!defined('DB_NAME')) {
        define('DB_NAME', 'bcc_unit');
    }

    // The clean-up job: AsyncDispatcher (bcc-core's own) ends in these two.
    if (!function_exists('wp_schedule_single_event')) {
        /** @param array<int, mixed> $args */
        function wp_schedule_single_event(int $at, string $hook, array $args = []): bool
        {
            if (!empty($GLOBALS['__f521']['job_refused'])) {
                return false;
            }
            $GLOBALS['__f521']['jobs'][] = $args;

            return true;
        }
    }
    if (!function_exists('wp_next_scheduled')) {
        /** @param array<int, mixed> $args */
        function wp_next_scheduled(string $hook, array $args = []): int|false
        {
            return empty($GLOBALS['__f521']['job_waiting']) ? false : 1;
        }
    }
}

namespace BCC\Core\DB {
    if (!class_exists(__NAMESPACE__ . '\\AdvisoryLock', false)) {
        class AdvisoryLock
        {
            public static function acquire(string $key, int $timeout = 0): bool
            {
                return true;
            }

            public static function release(string $key): void {}
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function audit(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function debug(string $m, array $c = []): void {}
        }
    }
}
