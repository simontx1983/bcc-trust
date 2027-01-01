<?php

namespace BCC\Trust\Onchain\Fetchers;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Trust\Onchain\Contracts\FetcherInterface;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\LogText;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;
use BCC\Trust\Onchain\Support\StakeAmount;

/**
 * THORChain Node Fetcher
 *
 * THORChain uses a custom node API (thornode), not standard Cosmos SDK LCD.
 * Endpoints:
 *   GET /thorchain/nodes        — all nodes
 *   GET /thorchain/node/{addr}  — single node
 *
 * Bond amounts are in 1e8 base units (1 RUNE = 100,000,000).
 *
 * @phpstan-import-type ChainRow from ChainRepository
 */
class ThorchainFetcher implements FetcherInterface
{
    /**
     * The thornode API the validator index reads when the chain row names
     * none: Liquify's gateway, the THORChain registry's listed REST API
     * (verified 2026-11-24: `/thorchain/nodes` answers 200 with the full
     * node list, no redirect). Also the seed's value (schema-chains.php).
     */
    public const DEFAULT_REST_URL = 'https://gateway.liquify.com/chain/thorchain_api';

    /**
     * Earlier SEEDED values that no longer serve: thornode.ninerealms.com no
     * longer resolves, and thornode.thorchain.liquify.com answers with an
     * expired TLS certificate (Liquify moved to its gateway). A chain row
     * still holding EXACTLY one of these is repointed once
     * (includes/database/repoint-validator-feed-endpoints.php); any other value is
     * an operator's choice and is never touched.
     *
     * @var list<string>
     */
    public const RETIRED_REST_URLS = [
        'https://thornode.ninerealms.com',
        'https://thornode.thorchain.liquify.com',
    ];

    /**
     * The statuses the network gives a node. Its sixth, `Unknown`, says there
     * is no node record behind the address.
     *
     * @var list<string>
     */
    private const NODE_STATUSES = ['Active', 'Ready', 'Standby', 'Whitelisted', 'Disabled'];

    /** @var ChainRow */
    private object $chain;
    private string $base_url;
    private int    $timeout = 20;

    /**
     * Most-recent transport error from apiGet(), or null when the last
     * call succeeded. Exposes per-call failure mode to ChainsPage and
     * the cron refresh handler so they can distinguish "API succeeded
     * with empty result" from "request never returned anything usable."
     */
    private ?string $lastError = null;

    /** @param ChainRow $chain */
    public function __construct(object $chain)
    {
        $this->chain    = $chain;
        $restUrl        = trim((string) ($chain->rest_url ?? ''));
        $this->base_url = rtrim($restUrl !== '' ? $restUrl : self::DEFAULT_REST_URL, '/');
    }

    /** @return ChainRow */
    public function get_chain(): object
    {
        return $this->chain;
    }

    public function last_fetch_error(): ?string
    {
        return $this->lastError;
    }

    public function supports_feature(string $feature): bool
    {
        return $feature === 'validator';
    }

    /**
     * Fetch a single node by address.
     *
     * An address counts as a node only when the network reports it as one
     * (NODE_STATUSES), under the address that was asked for; anything else is
     * an empty answer.
     *
     * @return array<string, mixed>
     */
    public function fetch_validator(string $address): array
    {
        $node = $this->apiGet("/thorchain/node/{$address}");

        return $node !== null && self::isNode($node, $address) ? $this->mapSingleNode($node) : [];
    }

    /**
     * Is this single answer the node behind the address we asked about?
     *
     * @param array<string, mixed> $node
     */
    private static function isNode(array $node, string $address): bool
    {
        return self::isAnswerFor($node, $address)
            && in_array($node['status'] ?? null, self::NODE_STATUSES, true);
    }

    /**
     * Does this single answer speak about the address we asked about?
     *
     * Without case: an address in capitals is the same address, and the
     * network answers in small letters.
     *
     * @param array<string, mixed> $node
     */
    private static function isAnswerFor(array $node, string $address): bool
    {
        $answered = $node['node_address'] ?? null;

        return is_string($answered) && strcasecmp($answered, $address) === 0;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function mapSingleNode(array $node): array
    {
        // ⚠ NO RANK FROM A SINGLE NODE. A rank is a node's position in the
        // whole bonded list, and one node's answer cannot know it: mapped
        // like a list row at position 0 it read as rank 1. Both writers of
        // this answer write only the fields present (enrichment's
        // enrichByOperator() and the wallet seed's upsert()), so leaving it
        // out keeps the rank the list walk stored. Same rule as
        // PolkadotFetcher::mapSingleValidator().
        $mapped = $this->mapNode($node, 0);
        unset($mapped['voting_power_rank']);

        return $mapped;
    }

    /** @return array<int, array{validator_address: string, shares?: string|null, amount?: float|null}> */
    public function fetch_delegations(string $delegatorAddress): array
    {
        return []; // THORChain uses a bond-provider model — no per-account delegation set.
    }

    public function count_holdings(string $wallet, string $contract): ?int
    {
        return 0; // No NFT ownership model — definite "no holdings," not an outage.
    }

    /**
     * `complete: true` — no NFT ownership model on this chain, so the empty
     * list is definitional and contacts no provider. It is never an outage.
     *
     * @return array{items: list<array{contract_address: string, token_id: string, chain_id: int, collection_name: ?string, name: ?string, image_url: ?string, metadata_uri: ?string, token_standard: ?string}>, truncated: bool, cursor: ?string, complete: bool}
     */
    public function list_holdings(string $wallet, ?string $cursor = null): array
    {
        return ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => true];
    }

    /**
     * Fetch all active and standby nodes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch_all_validators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $nodes = $this->apiGet('/thorchain/nodes', $outcome);
        if (!is_array($nodes)) {
            return [];
        }

        // ⚠ F-66: COMPLETE OR EMPTY. A node list that is not a list of node
        // objects is unreadable as a whole, and `[]` is the index run's
        // partial signal (no upsert, no baseline, no dead-marking). Reading
        // it item by item threw a TypeError on the first non-array node — an
        // Error, which used to escape the run's per-chain catch and abort
        // every chain after this one.
        if (!array_is_list($nodes)) {
            return [];
        }
        $valid   = [];
        $skipped = 0;
        foreach ($nodes as $index => $node) {
            // An empty placeholder record is not a node, so it is left out
            // rather than voiding the list. Only that exact shape is: see
            // isEmptyPlaceholder(). Anything else unreadable still makes the
            // whole list unreadable.
            if (self::isEmptyPlaceholder($node)) {
                $skipped++;
                continue;
            }
            if (!is_array($node) || !is_string($node['node_address'] ?? null) || $node['node_address'] === '') {
                \BCC\Core\Log\Logger::warning(sprintf(
                    '[THORChain Fetcher] unreadable node in /thorchain/nodes at index %d (%s); index treated as incomplete',
                    $index,
                    self::describeUnreadable($node)
                ));
                return [];
            }
            $valid[] = $node;
        }
        if ($skipped > 0) {
            \BCC\Core\Log\Logger::info(sprintf(
                '[THORChain Fetcher] skipped %d empty placeholder record(s) in /thorchain/nodes',
                $skipped
            ));
        }

        // Sort by total_bond descending for rank assignment. Never a raw
        // provider value into bccomp(): see StakeAmount::sortable().
        usort($valid, static function (array $a, array $b): int {
            return StakeAmount::compareDesc($a, $b, 'total_bond');
        });

        $results = [];
        foreach ($valid as $rank => $node) {
            // Skip disabled nodes — they've left the network — and records
            // the network itself gives as no node (`Unknown`).
            $status = $node['status'] ?? '';
            if ($status === 'Disabled' || $status === 'Unknown') {
                continue;
            }

            $results[] = $this->mapNode($node, $rank);
        }

        return $results;
    }

    /**
     * Enrich a single node. THORChain returns all data in one call,
     * so this just re-fetches the node — no separate enrichment needed.
     *
     * A stored address the network no longer reports as a node (`Unknown`) is
     * passed on as `retired`, without figures: the read worked, and the write
     * takes a validator off only when the index left it out too
     * ({@see \BCC\Trust\Onchain\Repositories\ValidatorRepository::enrichByOperator()}).
     * A failed read stays empty, which is a failure to the scheduler.
     *
     * @return array<string, mixed>
     */
    public function enrich_validator(string $address, ?object $existingRow = null): array
    {
        $node = $this->apiGet("/thorchain/node/{$address}");
        if ($node === null) {
            return [];
        }
        if (self::isNode($node, $address)) {
            return $this->mapSingleNode($node);
        }
        if (($node['status'] ?? null) !== 'Unknown' || !self::isAnswerFor($node, $address)) {
            return [];
        }

        return [
            'operator_address' => $address,
            'chain_id'         => (int) $this->chain->id,
            'retired'          => true,
        ];
    }

    /**
     * Not supported — THORChain doesn't have NFT collections.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch_collections(string $walletAddress, int $chainId = 0): array
    {
        return [];
    }

    /** @return array<int, array<string, mixed>> */
    public function fetch_top_collections(int $limit = 100): array
    {
        return [];
    }

    // ── Internal ────────────────────────────────────────────────────

    /**
     * Is this list item an empty placeholder record rather than a node?
     *
     * The node list can carry records with every field at its zero value: an
     * empty `node_address`, status `Unknown`, and a zero `total_bond`. There
     * is no node behind one. It has no address to store, so it can never
     * become a row, and its bond is zero, so leaving it out cannot hide stake.
     *
     * ⚠ ALL THREE MUST HOLD, and the bond must be a literal zero. A missing or
     * non-numeric bond is NOT zero here (StakeAmount::sortable() reads it as
     * 0 for sorting, which is the wrong question for this one). A record with
     * an empty address and any other status, or any bond, is still an
     * unreadable node, and the list stays complete-or-empty (F-66).
     */
    private static function isEmptyPlaceholder(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        $bond = $node['total_bond'] ?? null;

        return ($node['node_address'] ?? null) === ''
            && ($node['status'] ?? null) === 'Unknown'
            && ($bond === '0' || $bond === 0);
    }

    /**
     * What made a list item unreadable, for the log: its type, or its
     * status and key count. Never a value from the item: the status is
     * logged only when it is a short plain word.
     */
    private static function describeUnreadable(mixed $node): string
    {
        if (!is_array($node)) {
            return 'not an object: ' . gettype($node);
        }
        $status = $node['status'] ?? null;
        if (!is_string($status)) {
            $status = $status === null ? 'no status' : 'non-string status';
        } elseif (preg_match('/^[A-Za-z]{1,20}$/', $status) !== 1) {
            $status = 'unrecognised status';
        } else {
            $status = 'status ' . $status;
        }

        return sprintf('%s, %d keys', $status, count($node));
    }

    /**
     * Map a THORChain node response to the standard validator schema.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function mapNode(array $node, int $rank): array
    {
        $chainId    = (int) $this->chain->id;
        $nodeAddr   = is_string($node['node_address'] ?? null) ? $node['node_address'] : '';
        $totalBond  = $this->toDisplay(StakeAmount::sortable($node['total_bond'] ?? '0'));
        $status     = $this->mapStatus(is_string($node['status'] ?? null) ? $node['status'] : '');
        $slashPts   = (int) ($node['slash_points'] ?? 0);
        $operatorAddr = $node['node_operator_address'] ?? '';

        // Self-bond: find the bond provider matching the node operator.
        $selfBond = null;
        $providers = $node['bond_providers']['providers'] ?? [];
        if (!is_array($providers)) {
            $providers = [];
        }
        foreach ($providers as $provider) {
            if (is_array($provider) && ($provider['bond_address'] ?? '') === $operatorAddr) {
                $selfBond = $this->toDisplay(StakeAmount::sortable($provider['bond'] ?? '0'));
                break;
            }
        }

        // Delegator count: number of bond providers (including operator).
        $delegatorCount = count($providers);

        // Moniker: THORChain nodes don't have monikers, use truncated address.
        $moniker = $nodeAddr;
        if (strlen($moniker) > 16) {
            $moniker = substr($moniker, 0, 8) . '...' . substr($moniker, -4);
        }

        return [
            'operator_address'  => $nodeAddr,
            'chain_id'          => $chainId,
            'moniker'           => $moniker,
            'status'            => $status,
            'commission_rate'   => null, // THORChain has no commission concept
            'total_stake'       => $totalBond,
            'self_stake'        => $selfBond,
            'delegator_count'   => $delegatorCount,
            'uptime_30d'        => null, // THORChain uses slash_points instead
            'jailed_count'      => $slashPts,
            'voting_power_rank' => $rank + 1,
        ];
    }

    /**
     * Convert base units (1e8) to display units.
     */
    private function toDisplay(string $amount): float
    {
        return round((float) $amount / 1e8, 6);
    }

    /**
     * Map THORChain status to our standard status.
     */
    private function mapStatus(string $status): string
    {
        return match ($status) {
            'Active'  => 'active',
            'Ready'   => 'active',
            default   => 'inactive',
        };
    }

    /**
     * Make an HTTP GET request to the THORNode API.
     *
     * @return array<string, mixed>|null
     */
    private function apiGet(string $path, ?ProviderOutcomeReceipt $outcome = null): ?array
    {
        $url      = $this->base_url . $path;
        $chainId  = (int) $this->chain->id;
        $safePath = LogText::clean($path); // for every text below

        $response = ApiRetry::get($url, [
            'timeout' => $this->timeout,
            'headers' => [
                'Accept'      => 'application/json',
                'x-client-id' => 'bcc-onchain',
            ],
        ], [
            'label'    => 'THORNode ' . $path,
            'chain_id' => $chainId,
            'outcome'  => $outcome,
        ]);

        if (is_wp_error($response)) {
            $msg = $response->get_error_message();
            $this->lastError = "transport error for {$safePath}: {$msg}";
            \BCC\Core\Log\Logger::error('[THORChain Fetcher] error for ' . $safePath . ': ' . $msg);
            return null;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $this->lastError = "HTTP {$code} for {$safePath}";
            \BCC\Core\Log\Logger::error('[THORChain Fetcher] HTTP ' . $code . ' for ' . $safePath);
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            $this->lastError = "malformed response body for {$safePath} (not a JSON array)";
            return null;
        }

        $this->lastError = null;
        return $data;
    }
}
