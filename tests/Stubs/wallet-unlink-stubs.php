<?php
/**
 * Stubs for WalletUnlinkSessionTest and WalletRemovalKeepsAWayInTest,
 * loaded BEFORE account-prehijack-stubs.php
 * so these fake FQN classes win over the autoloader.
 *
 * Subprocess-only (RunTestsInSeparateProcesses). In-memory wallet links in
 * $GLOBALS['__bcc_wu']:
 *   wallets      array<int, object{id, user_id, chain_id, chain_slug, wallet_address, verified_at}>
 *   current_user int    get_current_user_id()
 *   read_fails   bool   getForUserOrThrow() throws
 *   get_fails    bool   getByIdOrThrow() throws, as a failed read does
 *   revoke_throws bool  ClaimService::revokeAllForUser() throws
 *   during_revoke callable|null  runs once inside revokeAllForUser(): the
 *                       moment between the check and the delete
 *   inactive_chains list<int>  switched-off chains: no wallet sign-in there
 *   count_fails  bool   countOtherSignInWallets() answers null
 *   delete_fails bool   delete() removes nothing
 *   during_delete callable|null  runs once in delete(), before the wallet goes
 *   job_refused  bool   WordPress doesn't take the clean-up job
 *   job_waiting  bool   the same job is already waiting
 *   points_unreadable bool  the wallet's points rows can't be read
 *   locks        array<string, true>  held advisory locks
 *   lock_log     list<string>  acquire / busy / release, in order
 *   side_effects list<string>  clean-up job / claim revoke / delete / NFT cleanup / audit / mail, in order
 *
 * The real WalletRepository against a real table is covered by
 * tests/Integration/WalletUnlinkLoginLookupIntegrationTest.php.
 */

declare(strict_types=1);

namespace {
    if (!defined('DB_NAME')) {
        define('DB_NAME', 'bcc_unit');
    }

    // The clean-up job: AsyncDispatcher (bcc-core's own) ends in these two.
    if (!function_exists('wp_schedule_single_event')) {
        /** @param array<int, mixed> $args */
        function wp_schedule_single_event(int $at, string $hook, array $args = []): bool
        {
            if (!empty($GLOBALS['__bcc_wu']['job_refused'])) {
                return false;
            }
            $GLOBALS['__bcc_wu']['side_effects'][] = 'job:' . $hook . ':' . json_encode($args);

            return true;
        }
    }
    if (!function_exists('wp_next_scheduled')) {
        /** @param array<int, mixed> $args */
        function wp_next_scheduled(string $hook, array $args = []): int|false
        {
            return empty($GLOBALS['__bcc_wu']['job_waiting']) ? false : 1;
        }
    }
}

namespace BCC\Core\DB {
    /**
     * One holder at a time, whoever asks. MySQL lets the SAME connection in
     * twice; this one does not, so a removal started inside another one
     * behaves like a removal on another connection.
     */
    if (!class_exists(AdvisoryLock::class, false)) {
        class AdvisoryLock
        {
            public static function acquire(string $key, int $timeout = 0): bool
            {
                if (isset($GLOBALS['__bcc_wu']['locks'][$key])) {
                    $GLOBALS['__bcc_wu']['lock_log'][] = 'busy:' . $key;
                    return false;
                }
                $GLOBALS['__bcc_wu']['locks'][$key] = true;
                $GLOBALS['__bcc_wu']['lock_log'][]  = 'acquire:' . $key;
                return true;
            }

            public static function release(string $key): void
            {
                unset($GLOBALS['__bcc_wu']['locks'][$key]);
                $GLOBALS['__bcc_wu']['lock_log'][] = 'release:' . $key;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(WalletRepository::class, false)) {
        final class WalletRepository
        {
            public static function table(): string
            {
                return 'wp_bcc_wallet_links';
            }

            public static function countOtherSignInWallets(int $userId, int $exceptWalletLinkId): ?int
            {
                if (!empty($GLOBALS['__bcc_wu']['count_fails'])) {
                    return null;
                }
                $off = $GLOBALS['__bcc_wu']['inactive_chains'] ?? [];
                return count(array_filter(
                    $GLOBALS['__bcc_wu']['wallets'],
                    static fn(object $w): bool => (int) $w->user_id === $userId
                        && (int) $w->id !== $exceptWalletLinkId
                        && !empty($w->verified_at)
                        && !in_array((int) $w->chain_id, $off, true)
                ));
            }

            public static function getByIdOrThrow(int $id): ?object
            {
                if (!empty($GLOBALS['__bcc_wu']['get_fails'])) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'fixture');
                }
                return $GLOBALS['__bcc_wu']['wallets'][$id] ?? null;
            }

            public static function delete(int $id, int $userId): bool
            {
                $w = $GLOBALS['__bcc_wu']['wallets'][$id] ?? null;
                if ($w === null || (int) $w->user_id !== $userId || !empty($GLOBALS['__bcc_wu']['delete_fails'])) {
                    return false;
                }
                $during = $GLOBALS['__bcc_wu']['during_delete'] ?? null;
                if ($during !== null) {
                    $GLOBALS['__bcc_wu']['during_delete'] = null;
                    $during();
                }
                unset($GLOBALS['__bcc_wu']['wallets'][$id]);
                $GLOBALS['__bcc_wu']['side_effects'][] = 'delete:' . $id;
                return true;
            }

            /**
             * @param list<int> $userIds
             * @return array<int, int>
             */
            public static function getVerifiedCountsForUsers(array $userIds): array
            {
                $out = [];
                foreach ($GLOBALS['__bcc_wu']['wallets'] as $w) {
                    if (in_array((int) $w->user_id, $userIds, true) && !empty($w->verified_at)) {
                        $out[(int) $w->user_id] = ($out[(int) $w->user_id] ?? 0) + 1;
                    }
                }
                return $out;
            }

            /** @return list<object> */
            public static function getForUserOrThrow(int $userId): array
            {
                if (!empty($GLOBALS['__bcc_wu']['read_fails'])) {
                    throw new \RuntimeException('read did not run');
                }
                return array_values(array_filter(
                    $GLOBALS['__bcc_wu']['wallets'],
                    static fn(object $w): bool => (int) $w->user_id === $userId
                ));
            }

            public static function findUserIdByAddress(int $chainId, string $address): int
            {
                foreach ($GLOBALS['__bcc_wu']['wallets'] as $w) {
                    if ((int) $w->chain_id === $chainId && $w->wallet_address === $address) {
                        return (int) $w->user_id;
                    }
                }
                return 0;
            }
        }
    }

    if (!class_exists(SignalRepository::class, false)) {
        final class SignalRepository
        {
            /** @return list<int> */
            public static function idsForWalletOrThrow(int $userId, string $address, string $chain): array
            {
                if (!empty($GLOBALS['__bcc_wu']['points_unreadable'])) {
                    throw new \RuntimeException('read did not run');
                }

                return [77];
            }
        }
    }

    if (!class_exists(NftHoldingsRepository::class, false)) {
        final class NftHoldingsRepository
        {
            public static function deleteForWalletLink(int $id): void
            {
                $GLOBALS['__bcc_wu']['side_effects'][] = 'holdings:' . $id;
            }
        }
    }

    if (!class_exists(NftSelectionRepository::class, false)) {
        final class NftSelectionRepository
        {
            public static function deleteForWalletLink(int $id, int $userId): void
            {
                $GLOBALS['__bcc_wu']['side_effects'][] = 'selection:' . $id;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    // W-M1: the unlink revokes the wallet's claims before the delete.
    if (!class_exists(ClaimService::class, false)) {
        final class ClaimService
        {
            /** @return array{0: string, 1: int|null} */
            public static function initiatorFor(int $subjectUserId, int $currentUserId): array
            {
                return ['member', $subjectUserId];
            }

            public static function revokeAllForUser(int $userId, string $reason, ?string $walletAddress = null, ?int $chainId = null, string $actorKind = 'system', ?int $actorId = null): int
            {
                $GLOBALS['__bcc_wu']['side_effects'][] = 'revoke:' . $reason . ':' . $walletAddress . ':' . $chainId;
                if (!empty($GLOBALS['__bcc_wu']['revoke_throws'])) {
                    throw new \RuntimeException('revoke failed');
                }
                $during = $GLOBALS['__bcc_wu']['during_revoke'] ?? null;
                if ($during !== null) {
                    $GLOBALS['__bcc_wu']['during_revoke'] = null;
                    $during();
                }
                return 1;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function log(string $event, int $objectId, array $meta = [], string $type = '', int $actor = 0): void
            {
                $GLOBALS['__bcc_wu']['side_effects'][] = 'audit:' . $event;
            }
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!class_exists(AccountSecurityMailer::class, false)) {
        final class AccountSecurityMailer
        {
            public static function walletUnlinked(int $userId, string $chain, string $address): void
            {
                $GLOBALS['__bcc_wu']['side_effects'][] = 'mail:wallet_unlinked';
            }
        }
    }
}

namespace {
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['__bcc_wu']['current_user'] ?? 0);
        }
    }
}
