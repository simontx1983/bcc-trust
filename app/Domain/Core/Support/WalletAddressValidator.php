<?php
/**
 * WalletAddressValidator — shared address validation + display
 * helpers used across REST endpoints and AJAX handlers.
 *
 * Replaces three identical copies of the chain-type → regex match:
 *   - WalletController::validateAddressFormat (legacy AJAX path)
 *   - AuthEndpoint::validateAddressFormat (V1 REST path)
 *   - any future caller (third one would have triggered extraction
 *     under the audit rule; we extract proactively here as part of
 *     the contract-correction batch)
 *
 * Validation is format-only (regex). Cryptographic verification of
 * a signed challenge lives in BCC\Core\Crypto\WalletVerifier and is
 * not the concern of this validator.
 *
 * @package BCC\Trust\Core\Support
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Support;

use BCC\Trust\Onchain\ValueObjects\CosmosEndpointPolicy;

if (!defined('ABSPATH')) {
    exit;
}

final class WalletAddressValidator
{
    /** chainForm(): the address is written the way this chain writes it. */
    public const FORM_OWN = 'own';
    /** chainForm(): the address is written the way another chain writes it. */
    public const FORM_FOREIGN = 'foreign';
    /** chainForm(): the chain's own prefix is not known, so nobody can say. */
    public const FORM_UNKNOWN = 'unknown';

    /** Chain types whose addresses start with a prefix of the chain. */
    private const PREFIXED_CHAIN_TYPES = ['cosmos', 'thorchain'];

    /**
     * True when the address string syntactically matches the chain's
     * address format. Returns true for unknown chain_types provided
     * the length is plausible — better to accept and let the verifier
     * reject than to hard-code rejection of new chains.
     */
    public static function validate(string $address, string $chainType): bool
    {
        return match ($chainType) {
            'evm'    => (bool) preg_match('/^0x[a-fA-F0-9]{40}$/', $address),
            'solana' => (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address),
            'cosmos' => (bool) preg_match('/^[a-z]{1,20}1[a-z0-9]{38,58}$/', $address),
            // SS58: base58check over (network_prefix || pubkey || checksum).
            // Polkadot mainnet (prefix 0) yields 47–48 char addresses;
            // wider Substrate prefixes (Kusama 2, Astar 5, Acala 10,
            // etc.) round out the 46–50 range. Format-only — the
            // checksum + cryptographic validity are verified by
            // @polkadot/util-crypto on the Next.js verifier route.
            'polkadot' => (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{46,50}$/', $address),
            default  => strlen($address) >= 10 && strlen($address) <= 128,
        };
    }

    /**
     * Is $address written in this chain's own form?
     *
     * On Cosmos-type chains one key has a different address on every chain:
     * the same bytes behind the chain's own prefix (`cosmos1…`, `osmo1…`).
     * A wallet belongs on a chain only in that chain's form: the chain's
     * servers know no other. The signature check proves the key, not this.
     *
     * The prefix is the one stored with the chain. FORM_UNKNOWN when it is
     * missing or malformed, or differs from the one pinned for the chain
     * (CosmosEndpointPolicy). Every other chain type answers FORM_OWN: their
     * addresses carry no such prefix (Polkadot is stored in one canonical
     * form by the verifier).
     *
     * This says nothing about length or checksum: see validate(), and the
     * signature check.
     *
     * @param object $chain a chains row
     */
    public static function chainForm(string $address, object $chain): string
    {
        if (!in_array((string) ($chain->chain_type ?? ''), self::PREFIXED_CHAIN_TYPES, true)) {
            return self::FORM_OWN;
        }

        $start = self::ownStart($chain);
        if ($start === null) {
            return self::FORM_UNKNOWN;
        }

        return str_starts_with($address, $start) ? self::FORM_OWN : self::FORM_FOREIGN;
    }

    /**
     * What every address of this chain starts with (`cosmos1`), or null when
     * the chain has no such rule or its prefix is not known. With null no
     * address may be called foreign.
     *
     * For a query that has to leave out what chainForm() calls FORM_FOREIGN.
     *
     * @param object $chain a chains row
     */
    public static function ownStart(object $chain): ?string
    {
        if (!in_array((string) ($chain->chain_type ?? ''), self::PREFIXED_CHAIN_TYPES, true)) {
            return null;
        }

        $prefix = (string) ($chain->bech32_prefix ?? '');
        $pinned = CosmosEndpointPolicy::pinnedAccountPrefix((string) ($chain->slug ?? ''));

        return preg_match('/^[a-z]{1,20}$/D', $prefix) === 1 && ($pinned === null || $pinned === $prefix)
            ? $prefix . '1'
            : null;
    }

    /**
     * Display-friendly truncation: "0xabcdef…1234" / "cosmos1abc…wxyz".
     * Used in API responses (`address_short`) so the frontend can render
     * a shortened identifier without re-implementing the rule.
     */
    public static function shorten(string $address): string
    {
        $len = strlen($address);
        if ($len <= 14) {
            return $address;
        }
        return substr($address, 0, 8) . '…' . substr($address, -4);
    }
}
