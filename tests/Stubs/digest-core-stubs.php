<?php

declare(strict_types=1);

/**
 * bcc-core collaborators for the digest tests only (separate process).
 * $GLOBALS['__dg_suspended'] list<int> — suspended user ids.
 * $GLOBALS['__dg_log']       list<array{string, string}> — level, message.
 */

namespace {
    if (!function_exists('is_email')) {
        /** @return string|false */
        function is_email(string $email)
        {
            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    // The strict "does this account exist?" read. $GLOBALS['__dg_account']:
    // true, false, or null = the read did not run. Unset: gone.
    if (!class_exists(ClaimRepository::class, false)) {
        final class ClaimRepository
        {
            public static function accountExistsStrict(int $userId): bool
            {
                $answer = array_key_exists('__dg_account', $GLOBALS) ? $GLOBALS['__dg_account'] : false;
                if ($answer === null) {
                    throw new \RuntimeException('the read did not run');
                }
                return $answer;
            }
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        final class Permissions
        {
            public static function is_not_suspended(?int $user_id = null, bool $allowAdminBypass = true): bool
            {
                return !in_array((int) $user_id, $GLOBALS['__dg_suspended'] ?? [], true);
            }
        }
    }
}

namespace BCC\Core\Repositories {
    // F-296/F-331: the notification reads take the block lists from
    // bcc-core's fail-closed readers. No blocks in these digest tests;
    // NotificationBlockedActorTest covers the exclusion and the failure.
    if (!class_exists(__NAMESPACE__ . '\PeepSoBlockRepository', false)) {
        final class PeepSoBlockRepository
        {
            /** @return list<int>|null */
            public static function getBlockedIdsOrUnknown(int $blockerId, int $limit = 500): ?array
            {
                return [];
            }

            /** @return list<int>|null */
            public static function getBlockerIdsOrUnknown(int $blockedId, int $limit = 500): ?array
            {
                return [];
            }
        }
    }
}

namespace BCC\Core\DB {
    // F-618 run lock. $GLOBALS['__dg_lock_held'] is the set of keys a
    // DIFFERENT session holds, so acquire() refuses them; __dg_lock_calls
    // records the acquire/release pairing, which the reentrancy of
    // GET_LOCK makes worth pinning.
    if (!class_exists(AdvisoryLock::class, false)) {
        class AdvisoryLock
        {
            public static function acquire(string $key, int $timeout = 0): bool
            {
                $GLOBALS['__dg_lock_calls'][] = ['acquire', $key];
                return !in_array($key, $GLOBALS['__dg_lock_held'] ?? [], true);
            }

            public static function release(string $key): void
            {
                $GLOBALS['__dg_lock_calls'][] = ['release', $key];
            }
        }
    }
}

namespace BCC\Core\Cron {
    // F-618 background dispatch. __dg_enqueue_ok drives the soft-failure
    // path AsyncDispatcher documents.
    if (!class_exists(AsyncDispatcher::class, false)) {
        class AsyncDispatcher
        {
            /** @param list<mixed> $args */
            public static function enqueueAsync(string $hook, array $args = [], string $group = ''): bool
            {
                $GLOBALS['__dg_enqueued'][] = ['hook' => $hook, 'args' => $args, 'group' => $group];
                if (!($GLOBALS['__dg_enqueue_ok'] ?? true)) {
                    return false;
                }
                $GLOBALS['__dg_cron'][$hook] = time();
                return true;
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $ctx */
            public static function warning(string $msg, array $ctx = []): void
            {
                $GLOBALS['__dg_log'][] = ['warning', $msg, $ctx];
            }

            /** @param array<string, mixed> $ctx */
            public static function info(string $msg, array $ctx = []): void
            {
                $GLOBALS['__dg_log'][] = ['info', $msg, $ctx];
            }

            /** @param array<string, mixed> $ctx */
            public static function error(string $msg, array $ctx = []): void
            {
                $GLOBALS['__dg_log'][] = ['error', $msg, $ctx];
            }
        }
    }
}
