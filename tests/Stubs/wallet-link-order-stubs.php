<?php
/**
 * Stubs for WalletLinkSignatureFirstTest, loaded BEFORE
 * account-prehijack-stubs.php and the real bcc-core WalletIdentityService.
 *
 * Subprocess-only. State in $GLOBALS['__bcc_lo']:
 *   - challenges  array<string key, array>  the stored challenges; consume()
 *                 hands each out once. on_consume runs right before it does
 *                 (another request that comes in between);
 *   - links       list<array{int, int, string}>  user, chain, address;
 *   - valid       list<string>  "<chainType>|<message>|<signature>" that verify;
 *   - verified, linked, audit   what was called.
 */

declare(strict_types=1);

namespace BCC\Core\Wallet {
    if (!class_exists(ChallengeRepository::class, false)) {
        final class ChallengeRepository
        {
            /** @param array<string, mixed> $payload */
            public static function store(string $key, array $payload, int $ttl): void
            {
                $GLOBALS['__bcc_lo']['challenges'][$key] = $payload;
            }

            /** @return array<string, mixed>|null */
            public static function peek(string $key): ?array
            {
                return $GLOBALS['__bcc_lo']['challenges'][$key] ?? null;
            }

            /** @return array<string, mixed>|null */
            public static function consume(string $key): ?array
            {
                if (is_callable($GLOBALS['__bcc_lo']['on_consume'] ?? null)) {
                    ($GLOBALS['__bcc_lo']['on_consume'])($key);
                }
                $challenge = $GLOBALS['__bcc_lo']['challenges'][$key] ?? null;
                unset($GLOBALS['__bcc_lo']['challenges'][$key]);
                return $challenge;
            }
        }
    }
}

namespace BCC\Core {
    if (!class_exists(ServiceLocator::class, false)) {
        final class ServiceLocator
        {
            public static function resolveChainRead(): object
            {
                return new class {
                    public function getById(int $id): ?object
                    {
                        return [
                            7 => (object) ['id' => 7, 'slug' => 'ethereum', 'name' => 'Ethereum', 'chain_type' => 'evm'],
                            8 => (object) ['id' => 8, 'slug' => 'base', 'name' => 'Base', 'chain_type' => 'evm'],
                            9 => (object) ['id' => 9, 'slug' => 'osmosis', 'name' => 'Osmosis', 'chain_type' => 'cosmos', 'bech32_prefix' => 'osmo'],
                        ][$id] ?? null;
                    }
                };
            }

            public static function resolveWalletLinkWrite(): object
            {
                return new class {
                    public function linkWallet(int $userId, string $chainSlug, string $address, int $postId = 0, string $type = 'user', string $label = ''): int
                    {
                        $GLOBALS['__bcc_lo']['linked'][] = [$userId, $chainSlug, $address];
                        return 501;
                    }
                };
            }
        }
    }
}

namespace BCC\Core\Crypto {
    if (!class_exists(WalletVerifier::class, false)) {
        final class WalletVerifier
        {
            /** @param array<string, mixed> $extra */
            public static function verify(string $chainType, string $message, string $signature, string $address, array $extra = []): bool
            {
                $call = $chainType . '|' . $message . '|' . $signature;
                $GLOBALS['__bcc_lo']['verified'][] = $call;
                return in_array($call, $GLOBALS['__bcc_lo']['valid'] ?? [], true);
            }
        }
    }
}

namespace BCC\Core\DB {
    if (!class_exists(DB::class, false)) {
        final class DB
        {
            public static function table(string $name): string
            {
                return 'wp_bcc_' . $name;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $context */
            public static function log(string $action, ?int $targetId = null, array $context = [], ?string $targetType = null, ?int $userId = null): void
            {
                $GLOBALS['__bcc_lo']['audit'][] = $action;
            }
        }
    }
}

namespace {
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 42;
        }
    }
    if (!function_exists('wp_strip_all_tags')) {
        function wp_strip_all_tags(string $s): string
        {
            return strip_tags($s);
        }
    }
    if (!function_exists('wp_unslash')) {
        /** @param mixed $v @return mixed */
        function wp_unslash($v)
        {
            return is_string($v) ? stripslashes($v) : $v;
        }
    }
}
