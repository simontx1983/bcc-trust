<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

use BCC\Core\Crypto\Bech32;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The key behind an address, written so that two addresses of the same key
 * give the same text. Pure.
 *
 *  - cosmos: the 20 key bytes, so an account, a valoper and the same key on
 *    another chain are one key;
 *  - polkadot: the stored address itself;
 *  - solana: a validator is named by its vote account, a wallet by its own
 *    address (the owner key that can prove a vote account).
 *
 * An address that can't be decoded, and an empty one, have no key: null. A
 * null never equals anything, so callers must not compare it.
 *
 * Compare in PHP, never in SQL: the columns ignore case, and Solana and
 * Polkadot addresses don't.
 *
 * @package BCC\Trust\Onchain\Support
 */
final class ClaimKey
{
    /** The key a claim on this validator is proven with, or null. */
    public static function ofValidator(string $chainType, string $operatorAddress, string $voteAccount): ?string
    {
        return strtolower(trim($chainType)) === 'solana'
            ? self::solana('solana-vote:', $voteAccount)
            : self::ofWallet($chainType, $operatorAddress);
    }

    /** The key of a member's wallet, or null. */
    public static function ofWallet(string $chainType, string $address): ?string
    {
        $address = trim($address);

        return match (strtolower(trim($chainType))) {
            'cosmos'   => self::cosmos($address),
            'polkadot' => $address === '' ? null : 'polkadot:' . $address,
            'solana'   => self::solana('solana:', $address),
            default    => null,
        };
    }

    private static function cosmos(string $address): ?string
    {
        $bytes = $address === '' ? null : (Bech32::decode(strtolower($address))['bytes'] ?? null);

        return is_string($bytes) && strlen($bytes) === 20 ? 'cosmos:' . bin2hex($bytes) : null;
    }

    private static function solana(string $kind, string $address): ?string
    {
        $address = trim($address);

        return Base58::decodedLength($address) === 32 ? $kind . $address : null;
    }
}
