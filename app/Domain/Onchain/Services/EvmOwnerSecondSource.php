<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Support\AlchemyCredential;
use BCC\Trust\Onchain\Support\ApiRetry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WHO OWNS AN EVM CONTRACT, ASKED OF A SECOND, INDEPENDENT ENDPOINT.
 *
 * The weekly claim re-verify ends a creator claim only when two sources name
 * the same other owner. The first is the chain's own endpoint
 * ({@see \BCC\Trust\Core\Services\wallet\BlockchainQueryService::evmContractOwner()});
 * this class is the second. It is the EVM counterpart of the two-endpoint
 * rule in {@see SolanaVoteAuthorityFetcher}. It reads the chain and decides
 * nothing, and only the weekly re-verify calls it, never a page view.
 *
 * ── THE ENDPOINTS ───────────────────────────────────────────────────────
 * One public endpoint per chain, keyed on the EIP-155 chain id, fixed in
 * code: no setting, filter or database row can change where the question
 * goes. A chain that is not listed has no second source. If the chain's own
 * endpoint is on the same provider, this would be the same source twice, so
 * it is refused before anything is asked.
 *
 * ── WHAT IS SENT ────────────────────────────────────────────────────────
 * The contract address, and nothing else. Wallets are compared here, by the
 * caller, and never leave the server.
 *
 * ── WHAT COUNTS AS AN ANSWER ────────────────────────────────────────────
 * One request holding `eth_chainId` and `owner()`. It counts only when the
 * endpoint names the right chain and owner() is one non-zero address word.
 * Everything else is `ok: false` with a reason, and never a "no".
 *
 * ── BOUNDED, AND OFF THE CHAIN'S BREAKER ────────────────────────────────
 * A short time-out, one repeat, one deadline for both, no redirect. The
 * request charges no breaker (`chain_id` 0): trouble at the second source
 * must not stop the reads that use the chain's own endpoint.
 */
final class EvmOwnerSecondSource
{
    /** @var array<string, string> chain id (lowercase hex) => endpoint */
    public const ENDPOINTS = [
        '0x1'    => 'https://ethereum-rpc.publicnode.com',
        '0x2105' => 'https://base-rpc.publicnode.com',
    ];

    /** The provider behind every endpoint above. */
    private const PROVIDER_DOMAIN = 'publicnode.com';

    /** Per attempt, in seconds. */
    private const TIMEOUT = 5;

    private const MAX_RETRIES = 1;

    /** Seconds for the whole question, the repeat included. */
    public const DEADLINE = 8;

    /** owner() */
    private const OWNER_SELECTOR = '0x8da5cb5b';

    /**
     * The contract's current owner, as the second endpoint names it.
     *
     * @param object $chain a `wp_bcc_chains` row
     * @return array{ok: true, owner: string}|array{ok: false, reason: 'none'|'same_provider'|'unavailable'|'no_owner'}
     */
    public static function owner(object $chain, string $contract): array
    {
        $contract = strtolower(trim($contract));
        $chainId  = strtolower(trim((string) ($chain->chain_id_hex ?? '')));
        $url      = (string) ($chain->chain_type ?? '') === 'evm' ? (self::ENDPOINTS[$chainId] ?? null) : null;
        if ($url === null || preg_match('/^0x[a-f0-9]{40}$/', $contract) !== 1) {
            return ['ok' => false, 'reason' => 'none'];
        }
        if (self::sameProvider(AlchemyCredential::jsonRpcUrlFor($chain))) {
            return ['ok' => false, 'reason' => 'same_provider'];
        }

        $response = ApiRetry::post($url, [
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'headers'     => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'        => (string) wp_json_encode([
                ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_chainId', 'params' => []],
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'eth_call', 'params' => [['to' => $contract, 'data' => self::OWNER_SELECTOR], 'latest']],
            ]),
            'sslverify'   => true,
        ], [
            'label'       => 'EVM owner, second source',
            'chain_id'    => 0, // no breaker: see the class docblock
            'max_retries' => self::MAX_RETRIES,
            'deadline_at' => time() + self::DEADLINE,
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $answers = self::answersById(json_decode((string) wp_remote_retrieve_body($response), true));
        if (strtolower((string) ($answers[1] ?? '')) !== $chainId || !isset($answers[2])) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }
        if (preg_match('/^0x0{24}([0-9a-f]{40})$/D', strtolower($answers[2]), $m) !== 1 || $m[1] === str_repeat('0', 40)) {
            return ['ok' => false, 'reason' => 'no_owner'];
        }

        return ['ok' => true, 'owner' => '0x' . $m[1]];
    }

    /** Is the chain's own endpoint on the second source's provider? */
    private static function sameProvider(?string $firstUrl): bool
    {
        $host = parse_url((string) $firstUrl, PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }
        $host = strtolower(rtrim($host, '.'));

        return $host === self::PROVIDER_DOMAIN || str_ends_with($host, '.' . self::PROVIDER_DOMAIN);
    }

    /**
     * The string results of a JSON-RPC batch by request id: a batch may be
     * answered in any order. An entry with an error, no result or an id seen
     * before is no answer.
     *
     * @return array<int, string>
     */
    private static function answersById(mixed $batch): array
    {
        $answers = [];
        $seen    = [];
        foreach (is_array($batch) ? $batch : [] as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (!is_array($entry) || !is_int($id)) {
                continue;
            }
            if (isset($seen[$id])) {
                unset($answers[$id]);
                continue;
            }
            $seen[$id] = true;
            if (!isset($entry['error']) && is_string($entry['result'] ?? null)) {
                $answers[$id] = $entry['result'];
            }
        }

        return $answers;
    }
}
