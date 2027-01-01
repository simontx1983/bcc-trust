<?php

namespace BCC\Trust\Onchain\Fetchers;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Trust\Onchain\Contracts\FetcherInterface;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;
use BCC\Trust\Onchain\Support\StakeAmount;

/**
 * NEAR Protocol Validator Fetcher
 *
 * Uses the NEAR JSON-RPC `validators` method to fetch all active validators.
 * Endpoint: the chain row's `rpc_url`, else {@see self::DEFAULT_RPC_URL}.
 *
 * Stake amounts are in yoctoNEAR (1 NEAR = 1e24 yoctoNEAR).
 * Validator names are readable pool IDs (e.g. "astro-stakers.poolv1.near").
 *
 * @phpstan-import-type ChainRow from ChainRepository
 */
class NearFetcher implements FetcherInterface
{
    /** Keyless public RPC, one of the providers NEAR's own docs list. */
    public const DEFAULT_RPC_URL = 'https://rpc.mainnet.fastnear.com';

    /**
     * Earlier seeded values that are moved to the default. NEAR deprecated its
     * own public endpoint in 2025 and limits it to stop production use.
     */
    public const RETIRED_RPC_URLS = ['https://rpc.mainnet.near.org'];

    /** @var ChainRow */
    private object $chain;
    private string $rpc_url;
    private int    $timeout = 20;
    private ?string $lastError = null;

    /**
     * Enrichment shares one network snapshot across instances in this process.
     * Failures remain failures, so later rows defer without another RPC call.
     * The chain and configured endpoint both belong in the cache key.
     * No receipt or breaker settlement is stored or replayed here.
     *
     * @var array<string, array{validators: array<int, array<string, mixed>>, error: ?string}>
     */
    private static array $validatorListCache = [];

    /**
     * Staking-pool fee reads (enrichment only). The public RPC is free and can
     * be slow, so the reads are bounded three ways per PHP process (one cron
     * run): a count, a total of seconds spent, and a stop after a rate limit
     * or repeated failures. One attempt each, no retry. A fee not read keeps
     * the stored one and is read at the validator's next enrichment. These
     * reads are not in the scheduler's request count, so these limits are the
     * only cap on them.
     */
    private const FEE_READ_TIMEOUT     = 5;
    private const FEE_READS_PER_RUN    = 100;
    private const FEE_SECONDS_PER_RUN  = 30.0;
    private const FEE_FAILURES_TO_STOP = 3;

    /**
     * How old a NEAR period (epoch) must be, in blocks, before "no work yet"
     * is read as "does no work": about an hour. The work counts start at zero
     * with every period, so a younger one says nothing. It must stay well
     * under a period less the 4 hours between two index runs, or some periods
     * would never be judged.
     */
    private const IDLE_AFTER_BLOCKS = 6000;

    private static int $feeReads = 0;
    private static float $feeSeconds = 0.0;
    private static int $feeFailuresInARow = 0;

    /** @param ChainRow $chain */
    public function __construct(object $chain)
    {
        $this->chain   = $chain;
        $this->rpc_url = $chain->rpc_url ?? self::DEFAULT_RPC_URL;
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
        // The figures come from the one list. The reward fee is a request per
        // row on top, bounded by the FEE_ limits above.
        return in_array($feature, ['validator', 'validator_list_read'], true);
    }

    /**
     * Fetch a single validator by account ID.
     *
     * @return array<string, mixed>
     */
    public function fetch_validator(string $address): array
    {
        $validators = $this->getCurrentValidators(null, true);

        foreach ($validators as $v) {
            if (($v['account_id'] ?? '') === $address) {
                // ⚠ NO RANK FROM A SINGLE VALIDATOR. A rank is a position in
                // the whole list sorted by stake; mapped alone it read as
                // rank 1. Both writers of this answer (enrichment's
                // enrichByOperator() and the wallet seed's upsert()) write
                // only the fields present, so leaving it out keeps the rank
                // the index run stored. Same rule as ThorchainFetcher.
                $mapped = $this->mapValidator($v, 0, self::periodBlocks($validators));
                unset($mapped['voting_power_rank']);

                return $mapped;
            }
        }

        return [];
    }

    /** @return array<int, array{validator_address: string, shares?: string|null, amount?: float|null}> */
    public function fetch_delegations(string $delegatorAddress): array
    {
        return []; // NEAR delegation discovery is per-pool and not implemented yet.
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
     * Fetch all active validators sorted by stake descending.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch_all_validators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $validators = $this->getCurrentValidators($outcome);

        if (empty($validators)) {
            return [];
        }

        // Sort by stake descending for rank.
        // Never a raw provider value into bccomp(): see StakeAmount::sortable().
        usort($validators, static function (array $a, array $b): int {
            return StakeAmount::compareDesc($a, $b, 'stake');
        });

        $periodBlocks = self::periodBlocks($validators);

        $results = [];
        foreach ($validators as $rank => $v) {
            $results[] = $this->mapValidator($v, $rank, $periodBlocks);
        }

        return $results;
    }

    /**
     * Enrich a validator: the list row, plus its staking pool's reward fee,
     * which the validator list does not carry (one extra view call).
     *
     * `commission_rate` is present only when the fee was read this call, and
     * `commission_read` when the pool answered, readable or not.
     *
     * A validator the list was read without is passed on as `retired`, without
     * figures: the write takes it off only when the index left it out too
     * ({@see \BCC\Trust\Onchain\Repositories\ValidatorRepository::enrichByOperator()}).
     * A failed or empty read stays empty, which is a failure to the scheduler.
     *
     * @return array<string, mixed>
     */
    public function enrich_validator(string $address, ?object $existingRow = null): array
    {
        $validator = $this->fetch_validator($address);
        if ($validator === []) {
            return $this->getCurrentValidators(null, true) !== []
                ? ['operator_address' => $address, 'chain_id' => (int) $this->chain->id, 'retired' => true]
                : [];
        }

        $answered = false;
        $fee      = $this->rewardFeePercent($address, $answered);
        if ($answered) {
            $validator['commission_read'] = true;
        }
        if ($fee !== null) {
            $validator['commission_rate'] = $fee;
        }

        return $validator;
    }

    /**
     * Not supported.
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
     * Fetch current_validators from the NEAR RPC.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCurrentValidators(?ProviderOutcomeReceipt $outcome = null, bool $reuseEnrichmentSnapshot = false): array
    {
        $cacheKey = (int) $this->chain->id . ':' . hash('sha256', $this->rpc_url);
        if ($reuseEnrichmentSnapshot && isset(self::$validatorListCache[$cacheKey])) {
            $snapshot = self::$validatorListCache[$cacheKey];
            $this->lastError = $snapshot['error'];
            return $snapshot['validators'];
        }

        // Every bulk refresh, including admin calls without a receipt, observes
        // the provider again. It can replace an earlier enrichment failure or
        // success, but its caller-owned receipt is never reused by a cache hit.
        $validators = $this->requestCurrentValidators($outcome);
        self::$validatorListCache[$cacheKey] = [
            'validators' => $validators,
            'error' => $this->lastError,
        ];

        return $validators;
    }

    /** @return array<int, array<string, mixed>> */
    private function requestCurrentValidators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $this->lastError = null;
        $result = $this->rpcCall('validators', [null], $outcome);

        if (!is_array($result) || !isset($result['current_validators'])) {
            $this->lastError ??= 'Unreadable validators response';
            return [];
        }

        // ⚠ F-66: COMPLETE OR EMPTY. A list that is not validator objects
        // with an `account_id` is unreadable as a whole; reading it item by
        // item threw a TypeError (mapValidator(array)) — an Error, which used
        // to escape the index run's per-chain catch. `[]` is the run's
        // partial signal.
        $list = $result['current_validators'];
        if (!is_array($list) || !array_is_list($list)) {
            $this->lastError = 'Unreadable validators response';
            return [];
        }
        foreach ($list as $v) {
            if (!is_array($v) || !is_string($v['account_id'] ?? null) || $v['account_id'] === '') {
                $this->lastError = 'Unreadable validators response';
                \BCC\Core\Log\Logger::warning('[NEAR Fetcher] unreadable validators response; index treated as incomplete');
                return [];
            }
        }

        return $list;
    }

    /**
     * The age of the current period in blocks: every block was due from one
     * validator, so the due blocks of the whole list add up to it. A count
     * that cannot be read makes the period look younger, never older.
     *
     * @param array<int, array<string, mixed>> $validators
     */
    private static function periodBlocks(array $validators): int
    {
        $blocks = 0;
        foreach ($validators as $v) {
            $due = $v['num_expected_blocks'] ?? null;
            if (is_int($due) && $due > 0) {
                $blocks += $due;
            }
        }

        return $blocks;
    }

    /**
     * What a listed validator's own work record says about its status.
     *
     * Most validators are given no blocks in a period, only chunks or
     * endorsements, so all three count as work and one of any is enough. Null
     * is "too early to say": nothing done yet in a young period. The caller
     * then sends no status, and the stored one stays.
     *
     * @param array<string, mixed> $v
     */
    private static function statusFromWork(array $v, int $periodBlocks): ?string
    {
        $due = 0;
        foreach (['blocks', 'chunks', 'endorsements'] as $work) {
            $done     = $v["num_produced_{$work}"] ?? null;
            $expected = $v["num_expected_{$work}"] ?? null;
            // A record that cannot be read whole says nothing against it.
            if ($done !== 0 || !is_int($expected)) {
                return 'active';
            }
            $due += $expected;
        }

        if ($periodBlocks < self::IDLE_AFTER_BLOCKS) {
            return null;
        }

        return $due > 0 ? 'inactive' : 'active';
    }

    /**
     * Map a NEAR validator to the standard schema.
     *
     * @param array<string, mixed> $v
     * @param int $periodBlocks {@see self::periodBlocks()} of the whole list
     * @return array<string, mixed>
     */
    private function mapValidator(array $v, int $rank, int $periodBlocks): array
    {
        $accountId = is_string($v['account_id'] ?? null) ? $v['account_id'] : '';
        $stake     = $this->toDisplay(StakeAmount::sortable($v['stake'] ?? '0'));

        // Uptime: blocks produced / blocks expected, rounded DOWN to two
        // decimals, so one missed block never reads as 100.00.
        $produced = (int) ($v['num_produced_blocks'] ?? 0);
        $expected = (int) ($v['num_expected_blocks'] ?? 0);
        $uptime   = $expected > 0 ? intdiv($produced * 10000, $expected) / 100 : null;

        // Moniker: NEAR pool names are already readable (e.g. "astro-stakers.poolv1.near").
        // Strip the ".poolv1.near" suffix for cleaner display.
        $moniker = $accountId;
        $moniker = preg_replace('/\.pool(v1)?\.near$/', '', $moniker);

        $mapped = [
            'operator_address'  => $accountId,
            'chain_id'          => (int) $this->chain->id,
            'moniker'           => $moniker,
            // No `commission_rate`: the list has no fees. Leaving the key out
            // keeps the fee enrichment stored (bulkUpsert and enrichByOperator
            // write only what is present).
            'total_stake'       => $stake,
            'self_stake'        => null, // Not available from validators RPC
            'delegator_count'   => null, // Would need separate contract query
            'uptime_30d'        => $uptime,
            'jailed_count'      => 0,
            'voting_power_rank' => $rank + 1,
        ];

        $status = self::statusFromWork($v, $periodBlocks);
        if ($status !== null) {
            $mapped['status'] = $status;
        }

        // The chain says no block is due this epoch: there is nothing to
        // measure, so the figure of an earlier epoch is cleared, not kept
        // (ValidatorRepository::uptimeColumns()). A missing or unreadable
        // count says nothing, and clears nothing.
        if (($v['num_expected_blocks'] ?? null) === 0) {
            $mapped['uptime_clear'] = true;
        }

        return $mapped;
    }

    /**
     * Convert yoctoNEAR to NEAR.
     * 1 NEAR = 1e24 yoctoNEAR. Using string math to avoid float precision loss.
     */
    private function toDisplay(string $yocto): float
    {
        if (strlen($yocto) <= 24) {
            return round((float) $yocto / 1e24, 6);
        }

        // For large numbers, split to avoid float overflow.
        $whole    = substr($yocto, 0, -24) ?: '0';
        $fraction = str_pad(substr($yocto, -24), 24, '0', STR_PAD_LEFT);
        $fraction = substr($fraction, 0, 6); // 6 decimal places

        return (float) "{$whole}.{$fraction}";
    }

    /**
     * The pool's reward fee as a percent, from its `get_reward_fee_fraction`
     * view, or null when it was not read: over this run's bounds, the chain's
     * breaker resting, a failed request, or an account that does not answer
     * with a sane fraction. Never guessed, and a failure never fails the row.
     *
     * @param bool $answered Set when the request got a 200, so a pool that
     *        cannot be read takes its turn and a rate limit or timeout does not.
     */
    private function rewardFeePercent(string $account, bool &$answered): ?float
    {
        $chainId = (int) $this->chain->id;
        if (self::$feeReads >= self::FEE_READS_PER_RUN
            || self::$feeSeconds >= self::FEE_SECONDS_PER_RUN
            || self::$feeFailuresInARow >= self::FEE_FAILURES_TO_STOP
            || OnchainCircuitBreaker::isResting($chainId)
        ) {
            return null;
        }

        // Built before the request: the RPC address and the JSON encoder stay
        // in separate statements (scripts/endpoint-exposure-guard.php).
        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'bcc',
            'method'  => 'query',
            'params'  => [
                'request_type' => 'call_function',
                'finality'     => 'final',
                'account_id'   => $account,
                'method_name'  => 'get_reward_fee_fraction',
                'args_base64'  => base64_encode('{}'),
            ],
        ]);

        self::$feeReads++;
        $started  = microtime(true);
        $response = ApiRetry::post($this->rpc_url, [
            'timeout' => self::FEE_READ_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $body,
        ], [
            'label'       => 'NEAR RPC get_reward_fee_fraction',
            'chain_id'    => $chainId,
            'max_retries' => 0,
        ]);
        self::$feeSeconds += microtime(true) - $started;

        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if (is_wp_error($response) || $code !== 200) {
            // A rate limit ends this run's fee reads at once.
            self::$feeFailuresInARow = $code === 429 ? self::FEE_FAILURES_TO_STOP : self::$feeFailuresInARow + 1;

            return null;
        }
        self::$feeFailuresInARow = 0;
        $answered = true;

        // The view's return value arrives as a list of bytes of its JSON.
        $json  = json_decode(wp_remote_retrieve_body($response), true);
        $bytes = is_array($json) && is_array($json['result']['result'] ?? null) ? $json['result']['result'] : [];
        $text  = '';
        foreach ($bytes as $byte) {
            if (!is_int($byte) || $byte < 0 || $byte > 255) {
                return null;
            }
            $text .= chr($byte);
        }
        $fraction    = json_decode($text, true);
        $numerator   = is_array($fraction) ? ($fraction['numerator'] ?? null) : null;
        $denominator = is_array($fraction) ? ($fraction['denominator'] ?? null) : null;
        if (!is_int($numerator) || !is_int($denominator) || $denominator <= 0 || $numerator < 0 || $numerator > $denominator) {
            return null;
        }

        return $numerator / $denominator * 100.0;
    }

    /**
     * Make a JSON-RPC call to the NEAR RPC endpoint.
     *
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    private function rpcCall(string $method, array $params, ?ProviderOutcomeReceipt $outcome = null): ?array
    {
        $chainId = (int) $this->chain->id;
        $body    = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'bcc',
            'method'  => $method,
            'params'  => $params,
        ]);

        $response = ApiRetry::post($this->rpc_url, [
            'timeout' => $this->timeout,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $body,
        ], [
            'label'    => 'NEAR RPC ' . $method,
            'chain_id' => $chainId,
            'outcome'  => $outcome,
        ]);

        if (is_wp_error($response)) {
            $this->lastError = 'Transport error for ' . $method;
            \BCC\Core\Log\Logger::error('[NEAR Fetcher] RPC error for ' . $method . ': ' . $response->get_error_message());
            return null;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $this->lastError = 'HTTP ' . $code . ' for ' . $method;
            \BCC\Core\Log\Logger::error('[NEAR Fetcher] HTTP ' . $code . ' for ' . $method);
            return null;
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($json) || isset($json['error']) || !is_array($json['result'] ?? null)) {
            $this->lastError = 'Unusable RPC response for ' . $method;
            \BCC\Core\Log\Logger::error('[NEAR Fetcher] ' . $this->lastError);
            return null;
        }

        return $json['result'];
    }
}
