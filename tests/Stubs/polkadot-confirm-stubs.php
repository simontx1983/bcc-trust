<?php
/**
 * Doubles for AccountConfirmPolkadotKeyTest. Load BEFORE
 * wallet-confirm-stubs.php, whose own classes are guarded and then stand
 * back: a chain list with Polkadot in it, and a verifier that knows keys.
 *
 * One Polkadot key has several written forms (SS58 prefixes). The table
 * below maps each form to the key's prefix-0 form, as the real route does.
 * A signature is "sig-by:<prefix-0 form of the signing key>:<message>" and
 * verifies only for an address of that same key.
 *
 * $GLOBALS['__bcc_dot']:
 *   verified  list<array{address: string, message: string}>  verify() calls
 *   no_canonical  bool  the route answers without `canonical_address`
 */

declare(strict_types=1);

namespace BCC\Core\Crypto {
    if (!class_exists(__NAMESPACE__ . '\\PolkadotSignatureVerifier', false)) {
        final class PolkadotSignatureVerifier
        {
            public static ?string $lastCanonicalAddress = null;

            /** Public example addresses from the Polkadot documentation. */
            private const PREFIX_0 = [
                '1NthTCKurNHLW52mMa6iA8Gz7UFYW5UnM3yTSpVdGu4Th7h'  => '1NthTCKurNHLW52mMa6iA8Gz7UFYW5UnM3yTSpVdGu4Th7h',
                '5CSbZ7wG456oty4WoiX6a1J88VUbrCXLhrKVJ9q95BsYH4TZ' => '1NthTCKurNHLW52mMa6iA8Gz7UFYW5UnM3yTSpVdGu4Th7h',
                'CxDDSH8gS7jecsxaRL9Txf8H5kqesLXAEAEgp76Yz632J9M'  => '1NthTCKurNHLW52mMa6iA8Gz7UFYW5UnM3yTSpVdGu4Th7h',
                '15oF4uVJwmo4TdGW7VfQxNLavjCXviqxT9S1MgbjMNHr6Sp5' => '15oF4uVJwmo4TdGW7VfQxNLavjCXviqxT9S1MgbjMNHr6Sp5',
                '5GrwvaEF5zXb26Fz9rcQpDWS57CtERHpNehXCPcNoHGKutQY' => '15oF4uVJwmo4TdGW7VfQxNLavjCXviqxT9S1MgbjMNHr6Sp5',
            ];

            public static function verify(string $message, string $signature, string $address): bool
            {
                self::$lastCanonicalAddress = null;
                $GLOBALS['__bcc_dot']['verified'][] = ['address' => $address, 'message' => $message];

                $canonical = self::PREFIX_0[$address] ?? null;
                if ($canonical === null || $signature !== 'sig-by:' . $canonical . ':' . $message) {
                    return false;
                }
                if (($GLOBALS['__bcc_dot']['no_canonical'] ?? false) !== true) {
                    self::$lastCanonicalAddress = $canonical;
                }
                return true;
            }
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\WalletVerifier', false)) {
        final class WalletVerifier
        {
            /** @param array<string, mixed> $extra */
            public static function verify(string $chainType, string $message, string $signature, string $address, array $extra = []): bool
            {
                return $chainType === 'polkadot' && PolkadotSignatureVerifier::verify($message, $signature, $address);
            }
        }
    }
}

namespace BCC\Core {
    if (!class_exists(__NAMESPACE__ . '\\ServiceLocator', false)) {
        final class ServiceLocator
        {
            public static function resolveChainRead(): object
            {
                return new class {
                    public function getBySlug(string $slug): ?object
                    {
                        return $slug === 'polkadot' ? (object) ['id' => 7, 'slug' => 'polkadot', 'chain_type' => 'polkadot'] : null;
                    }
                };
            }
        }
    }
}
