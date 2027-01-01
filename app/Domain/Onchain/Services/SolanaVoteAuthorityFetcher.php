<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\HeliusEndpoint;
use BCC\Trust\Onchain\Support\SolanaEndpoints;
use BCC\Trust\Onchain\Support\VoteCreditHistory;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WHO CONTROLS A SOLANA VALIDATOR'S VOTE ACCOUNT: its withdraw authority
 * (the owner key) and its node identity, asked of TWO independent
 * endpoints that must agree (F-591, design rev 3.13 §3).
 *
 * It reads the chain and decides nothing. The Solana owner-key claim and
 * the weekly re-check decide, from the answer here. It is called only from
 * those two paths, never on a page view.
 *
 * ── THE TWO ENDPOINTS ───────────────────────────────────────────────────
 * Helius (the configured BCC_HELIUS_RPC_URL / BCC_HELIUS_API_KEY) and the
 * public mainnet-beta endpoint. A missing Helius configuration, or both
 * resolving to the same host, is `unconfigured`: one source never passes as
 * two.
 *
 * ── WHAT COUNTS AS AN ANSWER ────────────────────────────────────────────
 * Each endpoint is asked `getAccountInfo(<vote account>, jsonParsed,
 * finalized)`. An answer counts only when the account is owned by the vote
 * program and parses as a vote account with a well-formed withdrawer and
 * node key. Both must give the same withdrawer and node key, and the node
 * key must be the identity BCC stores for the validator. Anything else
 * refuses, and nothing is decided against the member: a failed read, a
 * disagreement, or an endpoint answering something else is `unavailable`
 * or `disagreement`, which a claim treats as "not now".
 *
 * ── THE CREDIT HISTORY ──────────────────────────────────────────────────
 * Each endpoint's `epochCredits` is handed over as its own answer
 * (`histories`, one per endpoint, as VoteCreditHistory reads them; null when
 * unreadable). They are never compared with each other: the running epoch
 * changes between two reads. The caller compares each with what is stored.
 *
 * ── BOUNDED, AND OFF THE CHAIN-WIDE BREAKER ─────────────────────────────
 * Both reads share ONE deadline ({@see DEADLINE} seconds from the call), so
 * the whole answer is bounded, not each read. A caller fetches before it
 * takes any lock or opens a transaction. The reads charge no breaker
 * (`chain_id` 0): they are already bounded, and a failing endpoint here must
 * never open the Solana breaker that every other Solana read shares.
 *
 * ── NO URL OR KEY LEAVES THIS CLASS ─────────────────────────────────────
 * The Helius URL carries the API key. No URL or key is logged, returned, or
 * put in an error: the endpoints are named `helius` and `public` instead.
 */
final class SolanaVoteAuthorityFetcher
{
    /** The Solana vote program, the only owner a vote account can have. */
    public const VOTE_PROGRAM_ID = 'Vote111111111111111111111111111111111111111';

    /** A base58 ed25519 public key. */
    private const PUBKEY = '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/';

    /** Per attempt, in seconds; the claim waits on this. */
    private const TIMEOUT = 8;

    /** One retry per endpoint: a member waits on the claim. */
    private const MAX_RETRIES = 1;

    /** Seconds for BOTH reads together, retries included. */
    public const DEADLINE = 20;

    /**
     * The vote account's withdraw authority and node key, when both
     * endpoints agree and the node key is $identity. Pass the STORED vote
     * account and identity, never a request value.
     *
     * @return array{ok: true, withdrawer: string, node: string, histories: list<list<array{0: int, 1: int, 2: int}>|null>}|array{ok: false, reason: 'invalid_input'|'unconfigured'|'unavailable'|'disagreement'|'not_a_vote_account'|'identity_mismatch'}
     */
    public static function fetch(string $voteAccount, string $identity): array
    {
        $endpoints = self::endpoints();
        if ($endpoints === null) {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }

        return self::fetchFrom($endpoints, $voteAccount, $identity, time() + self::DEADLINE);
    }

    /**
     * The same read against the given endpoints (named => URL), with both
     * reads bounded by the one instant $deadlineAt. Public for the tests;
     * production code calls fetch().
     *
     * @param array<string, string> $endpoints exactly two, on different hosts
     * @return array{ok: true, withdrawer: string, node: string, histories: list<list<array{0: int, 1: int, 2: int}>|null>}|array{ok: false, reason: 'invalid_input'|'unconfigured'|'unavailable'|'disagreement'|'not_a_vote_account'|'identity_mismatch'}
     */
    public static function fetchFrom(array $endpoints, string $voteAccount, string $identity, int $deadlineAt): array
    {
        if (preg_match(self::PUBKEY, $voteAccount) !== 1 || preg_match(self::PUBKEY, $identity) !== 1) {
            return ['ok' => false, 'reason' => 'invalid_input'];
        }
        if (count($endpoints) !== 2 || !self::distinctHosts(array_values($endpoints))) {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }

        $answers   = [];
        $histories = [];
        foreach ($endpoints as $name => $url) {
            $answer = self::read($name, $url, $voteAccount, $deadlineAt);
            if ($answer === null) {
                return ['ok' => false, 'reason' => 'unavailable'];
            }
            if ($answer !== 'absent') {
                $histories[] = $answer['history'];
                unset($answer['history']);
            }
            $answers[$name] = $answer;
        }

        [$first, $second] = array_values($answers);
        if ($first !== $second) {
            self::warn('the endpoints disagree', array_keys($answers));
            \BCC\Core\Observability\DegradationMetrics::record('solana_vote_authority', 'disagreement');

            return ['ok' => false, 'reason' => 'disagreement'];
        }
        if ($first === 'absent') {
            return ['ok' => false, 'reason' => 'not_a_vote_account'];
        }
        if (!hash_equals($identity, $first['node'])) {
            return ['ok' => false, 'reason' => 'identity_mismatch'];
        }

        return ['ok' => true, 'withdrawer' => $first['withdrawer'], 'node' => $first['node'], 'histories' => $histories];
    }

    /**
     * Helius and the public default, or null when Helius is not configured
     * or both resolve to the same host.
     *
     * @return array{helius: string, public: string}|null
     */
    public static function endpoints(): ?array
    {
        $helius = HeliusEndpoint::resolveRpcUrl();
        if ($helius === null) {
            return null;
        }
        $pair = ['helius' => $helius, 'public' => SolanaEndpoints::PUBLIC_MAINNET_RPC];

        return self::distinctHosts(array_values($pair)) ? $pair : null;
    }

    /**
     * Are the two URLs on different hosts? A URL without a host never is.
     *
     * @param list<string> $urls
     */
    private static function distinctHosts(array $urls): bool
    {
        $hosts = [];
        foreach ($urls as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                return false;
            }
            $hosts[] = strtolower(rtrim($host, '.'));
        }

        return count($hosts) === 2 && $hosts[0] !== $hosts[1];
    }

    /**
     * One endpoint's answer: the parsed vote account, 'absent' when the
     * account does not exist, or null when the endpoint gave no usable
     * answer (a transport or RPC error, or an account that is not a vote
     * account as this class reads one).
     *
     * @return array{withdrawer: string, node: string, history: list<array{0: int, 1: int, 2: int}>|null}|'absent'|null
     */
    private static function read(string $name, string $url, string $voteAccount, int $deadlineAt): array|string|null
    {
        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'getAccountInfo',
            'params'  => [$voteAccount, ['encoding' => 'jsonParsed', 'commitment' => 'finalized']],
        ]);
        $response = ApiRetry::post($url, [
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'headers'     => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'        => (string) $body,
            'sslverify'   => true,
        ], [
            'label'       => 'Solana vote authority (' . $name . ')',
            'chain_id'    => 0, // no breaker: see the class docblock
            'max_retries' => self::MAX_RETRIES,
            'deadline_at' => $deadlineAt,
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            self::warn('an endpoint did not answer', [$name]);

            return null;
        }
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($json) || isset($json['error']) || !is_array($json['result'] ?? null) || !array_key_exists('value', $json['result'])) {
            self::warn('an endpoint gave no usable answer', [$name]);

            return null;
        }
        $value = $json['result']['value'];
        if ($value === null) {
            return 'absent';
        }

        return self::voteAccount($value, $name);
    }

    /**
     * The withdrawer, node key and credit history of a parsed vote account,
     * or null when $value is not one.
     *
     * @return array{withdrawer: string, node: string, history: list<array{0: int, 1: int, 2: int}>|null}|null
     */
    private static function voteAccount(mixed $value, string $name): ?array
    {
        $parsed = is_array($value) && is_array($value['data'] ?? null) ? ($value['data']['parsed'] ?? null) : null;
        $info   = is_array($parsed) ? ($parsed['info'] ?? null) : null;
        if (!is_array($value) || ($value['owner'] ?? null) !== self::VOTE_PROGRAM_ID
            || ($value['data']['program'] ?? null) !== 'vote'
            || !is_array($parsed) || ($parsed['type'] ?? null) !== 'vote' || !is_array($info)
        ) {
            self::warn('an endpoint answered with an account that is not a vote account', [$name]);

            return null;
        }
        $withdrawer = $info['authorizedWithdrawer'] ?? null;
        $node       = $info['nodePubkey'] ?? null;
        if (!is_string($withdrawer) || !is_string($node)
            || preg_match(self::PUBKEY, $withdrawer) !== 1 || preg_match(self::PUBKEY, $node) !== 1
        ) {
            self::warn('an endpoint answered a vote account without usable keys', [$name]);

            return null;
        }

        return [
            'withdrawer' => $withdrawer,
            'node'       => $node,
            'history'    => VoteCreditHistory::from($info['epochCredits'] ?? null)->entries(),
        ];
    }

    /** @param list<string> $endpoints endpoint NAMES, never URLs */
    private static function warn(string $what, array $endpoints): void
    {
        \BCC\Core\Log\Logger::warning('[bcc-trust] solana vote authority: ' . $what, ['endpoints' => $endpoints]);
    }
}
