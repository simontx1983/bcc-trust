<?php
/**
 * Stubs for PerIdentityThrottleTest and WalletSignInVerifyBeforeConsumeTest —
 * loaded BEFORE account-prehijack-stubs.php.
 *
 * Subprocess-only. Fakes the bcc-core collaborators WalletAuthController::
 * walletLogin / walletSignup need, in $GLOBALS['__bcc_wl']:
 *   - WalletIdentityService live anonymous challenges, either
 *       challenges  array<string address, list<array{chain_id: int, message: string}>>
 *     or (PerIdentityThrottleTest's shorthand)
 *       nonces      array<string address, int>  — that many uses of one
 *                   chain-4 challenge "sign me <address>";
 *     peekAnonymousChallenges() never consumes; consumeAnonymousChallenge()
 *     records 'consumed' => "<address>#<chainId>" and removes the challenge
 *     (consume_fails makes it lose the race: returns null);
 *     own texts, by code, in 'own' (address, chain_id, message, tries): the
 *     three methods answer as bcc-core's do, 'own_calls' records them, and
 *     issue_fails makes the store fail;
 *   - WP_REST_Request with what a code is read from: the JSON body, or
 *     (withQuery()) the address line;
 *   - ServiceLocator::resolveChainRead()->getById — chains 4 (cosmos),
 *     5 (thorchain), 6 (injective), 7 (ethereum, evm), 8 (base, evm) and
 *     9 (jackal; no address prefix stored);
 *   - WalletVerifier::verify — true only for a "<chainType>|<message>|<sig>"
 *     listed in 'valid'; every call is recorded in 'verified'.
 */

declare(strict_types=1);

namespace BCC\Core\Wallet {
    if (!class_exists(WalletIdentityService::class, false)) {
        final class WalletIdentityService
        {
            /** @return list<array<string, mixed>> */
            public static function peekAnonymousChallenges(string $address): array
            {
                $wl = $GLOBALS['__bcc_wl'] ?? [];
                if (isset($wl['challenges'][$address])) {
                    return array_values($wl['challenges'][$address]);
                }
                return empty($wl['nonces'][$address]) ? [] : [['chain_id' => 4, 'message' => 'sign me ' . $address]];
            }

            /** @return array<string, mixed>|null */
            public static function issueOwnSignInText(string $chainSlug, int $chainId, string $address): ?array
            {
                if (!empty($GLOBALS['__bcc_wl']['issue_fails'])) {
                    return null;
                }
                $code = str_pad((string) (count($GLOBALS['__bcc_wl']['own'] ?? []) + 1), 32, '0', STR_PAD_LEFT);
                $text = ['nonce' => $code, 'message' => 'own ' . $code, 'chain_slug' => $chainSlug, 'chain_id' => $chainId, 'wallet_address' => strtolower($address), 'expires_at' => 1800000000];
                $GLOBALS['__bcc_wl']['own'][$code] = $text + ['tries' => 0];
                return $text;
            }

            /** @return array<string, mixed>|null */
            public static function countOwnSignInTry(string $code, string $address, int $maxTries): ?array
            {
                $GLOBALS['__bcc_wl']['own_calls'][] = 'count';
                $text = $GLOBALS['__bcc_wl']['own'][$code] ?? null;
                if ($text === null || $text['wallet_address'] !== strtolower($address) || $text['tries'] >= $maxTries) {
                    return null;
                }
                $GLOBALS['__bcc_wl']['own'][$code]['tries']++;
                return $GLOBALS['__bcc_wl']['own'][$code];
            }

            /** @return array<string, mixed>|null */
            public static function consumeOwnSignInText(string $code, string $address, int $chainId): ?array
            {
                $GLOBALS['__bcc_wl']['own_calls'][] = 'consume#' . $chainId;
                $text = $GLOBALS['__bcc_wl']['own'][$code] ?? null;
                unset($GLOBALS['__bcc_wl']['own'][$code]);
                return !empty($GLOBALS['__bcc_wl']['consume_fails']) || $text === null || $text['wallet_address'] !== strtolower($address) || $text['chain_id'] !== $chainId ? null : $text;
            }

            /** @return array<string, mixed> */
            public static function generateAnonymousChallenge(string $chainSlug, int $chainId, string $address): array
            {
                return ['nonce' => 'shared', 'message' => 'shared text', 'chain_slug' => $chainSlug, 'chain_id' => $chainId, 'wallet_address' => strtolower($address), 'expires_at' => 1800000000];
            }

            /** @return array<string, mixed>|null */
            public static function consumeAnonymousChallenge(string $address, ?int $chainId = null): ?array
            {
                $GLOBALS['__bcc_wl']['consumed'][] = $address . '#' . ($chainId ?? 'any');
                if (!empty($GLOBALS['__bcc_wl']['consume_fails'])) {
                    return null;
                }
                if (isset($GLOBALS['__bcc_wl']['challenges'][$address])) {
                    foreach ($GLOBALS['__bcc_wl']['challenges'][$address] as $i => $c) {
                        if ($chainId === null || (int) $c['chain_id'] === $chainId) {
                            unset($GLOBALS['__bcc_wl']['challenges'][$address][$i]);
                            return $c;
                        }
                    }
                    return null;
                }
                $n = &$GLOBALS['__bcc_wl']['nonces'];
                if (empty($n[$address])) {
                    return null;
                }
                $n[$address]--;
                return ['chain_id' => 4, 'message' => 'sign me ' . $address];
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
                    public function resolveId(string $slug): ?int
                    {
                        return ['cosmos' => 4, 'ethereum' => 7, 'base' => 8][$slug] ?? null;
                    }

                    public function getById(int $id): ?object
                    {
                        return [
                            4 => (object) ['id' => 4, 'slug' => 'cosmos', 'chain_type' => 'cosmos', 'bech32_prefix' => 'cosmos'],
                            5 => (object) ['id' => 5, 'slug' => 'thorchain', 'chain_type' => 'thorchain', 'bech32_prefix' => 'thor'],
                            6 => (object) ['id' => 6, 'slug' => 'injective', 'chain_type' => 'cosmos', 'bech32_prefix' => 'inj'],
                            7 => (object) ['id' => 7, 'slug' => 'ethereum', 'chain_type' => 'evm'],
                            8 => (object) ['id' => 8, 'slug' => 'base', 'chain_type' => 'evm'],
                            9 => (object) ['id' => 9, 'slug' => 'jackal', 'chain_type' => 'cosmos', 'bech32_prefix' => null],
                        ][$id] ?? null;
                    }
                };
            }

            /** F-294: the link write; answers $GLOBALS['__bcc_wl']['link_result'] (default 0 = failed). */
            public static function resolveWalletLinkWrite(): object
            {
                return new class {
                    public function linkWallet(int $userId, string $chainSlug, string $address, int $a = 0, string $b = 'user', string $c = ''): int
                    {
                        return (int) ($GLOBALS['__bcc_wl']['link_result'] ?? 0);
                    }
                };
            }
        }
    }
}

namespace BCC\Core\Observability {
    if (!class_exists(DegradationMetrics::class, false)) {
        final class DegradationMetrics
        {
            public static function record(string $subsystem, string $event = 'activation'): void
            {
                $GLOBALS['__bcc_ph']['metrics'][] = $subsystem . ':' . $event;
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
                $GLOBALS['__bcc_wl']['verified'][] = $call;
                return in_array($call, $GLOBALS['__bcc_wl']['valid'] ?? [], true);
            }
        }
    }
}

namespace {
    if (!class_exists('WP_REST_Request', false)) {
        /** As WordPress reads it: a JSON body, then the address line. */
        class WP_REST_Request
        {
            /** @var array<string, string> */
            private array $headers = [];
            /** @var array<string, mixed> */
            private array $query = [];

            /** @param array<string, mixed> $params the JSON body */
            public function __construct(private array $params = [])
            {
            }

            /** @param array<string, mixed> $query */
            public function withQuery(array $query): self
            {
                $this->query = $query;
                return $this;
            }

            public function has_param(string $key): bool
            {
                return array_key_exists($key, $this->params) || array_key_exists($key, $this->query);
            }

            /** @return mixed */
            public function get_param(string $key)
            {
                return $this->params[$key] ?? $this->query[$key] ?? null;
            }

            /** @return array<string, mixed>|null */
            public function get_json_params(): ?array
            {
                return $this->params;
            }

            /** @return array<string, mixed> */
            public function get_body_params(): array
            {
                return [];
            }

            public function set_header(string $key, string $value): void
            {
                $this->headers[strtolower($key)] = $value;
            }

            public function get_header(string $key): ?string
            {
                return $this->headers[strtolower($key)] ?? null;
            }

            public function get_body(): string
            {
                return (string) json_encode($this->params);
            }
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
