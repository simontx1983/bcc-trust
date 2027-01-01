<?php

namespace BCC\Trust\Onchain\Fetchers;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Trust\Onchain\Contracts\CountsHoldingsWithCompleteness;
use BCC\Trust\Onchain\Contracts\FetcherInterface;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\LogText;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Core\Crypto\Bech32;
use BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules;
use BCC\Trust\Onchain\ValueObjects\CosmosEndpointPolicy;
use BCC\Trust\Onchain\ValueObjects\DelegatorCount;
use BCC\Trust\Onchain\ValueObjects\HoldingsCount;

/**
 * Cosmos Chain Fetcher
 *
 * Fetches validator and DAO data from Cosmos SDK chains via LCD REST API.
 * Supports any Cosmos SDK chain (cosmoshub, osmosis, akash, juno, etc.).
 *
 * NFT collections: Cosmos SDK chains may have CW-721 NFTs (e.g. the
 * Cosmos Hub post-Stargaze-migration, Injective). Discovery is
 * chain-native — Injective enumerates the Talis whitelist contract, every
 * other chain enumerates contracts by CW-721 wasm code ID over the same
 * LCD (`/cosmwasm/wasm/v1/code/{id}/contracts`). No third-party indexer.
 *
 * @phpstan-import-type ChainRow from ChainRepository
 */
class CosmosFetcher implements FetcherInterface, CountsHoldingsWithCompleteness
{
    /** The refusal for a network that has stopped; see {@see refusalFor()}. */
    private const NETWORK_STOPPED = 'this network has stopped';

    /** @var ChainRow */
    private object $chain;
    private string $rest_url;

    /** Complete normalized endpoint identity, or null when not governed. */
    private ?string $endpoint_fp = null;

    /**
     * Why every request on this fetcher must be refused, or null to proceed.
     *
     * Decided ONCE in the constructor, because both halves of the question —
     * is an endpoint configured at all, and is this endpoint one the policy
     * approves for THIS chain — are answered by data the constructor already
     * holds. Enforced at the two request boundaries rather than thrown here:
     * a fetcher is constructed on read paths (piece embeds, admin pages), and
     * a constructor that throws would turn a misconfiguration into a fatal
     * page instead of a refused request.
     */
    private ?string $endpoint_refusal = null;

    /**
     * `num_tokens` counts observed during {@see probeCw721()}, keyed by
     * contract address.
     *
     * Captured so manual intake can persist `total_supply` without paying for
     * a second query. Per-contract because one instance serves several
     * addresses; see {@see numTokensCountFor()}.
     *
     * @var array<string, int|null>
     */
    private array $numTokensCounts = [];

    /**
     * Whether the CHAIN answered a wasm query with HTTP 501 during
     * {@see probeCw721()}, keyed by contract address.
     *
     * ── WHY THIS IS A SIDE-CHANNEL AND NOT A PROBE-OUTCOME FIELD ────────
     * Same reason as {@see $numTokensCounts} above: the probe OUTCOME shape
     * is `CosmwasmClassifier`'s ProbeOutcome type, which the scanner depends
     * on, so a new key cannot be added to it. The signal rides BESIDE the
     * outcomes instead.
     *
     * ── AND WHY HTTP 501 RATHER THAN THE ERROR KIND OR THE EXCERPT ──────
     * Because neither of those can carry it. `errorKindFromMessage()` maps
     * every status >= 500 to KIND_NODE_ERROR, and {@see probeKind()} returns
     * the kind alone — so the status is discarded before any consumer sees
     * it. A reader left with only the excerpt has to look for the literal
     * text "not implemented", which is the gateway's wording to choose, not
     * ours. The status code is the fact.
     *
     * ⚠ 501 ONLY. A 500 or a 502 is a node having a bad day on a chain that
     * may well have a wasm module; reading either as "this chain cannot host
     * CW-721" would turn an outage into a claim about the chain.
     *
     * @var array<string, bool>
     */
    private array $chainHasNoWasm = [];

    private int    $decimals;
    private int $timeout = 15;

    /**
     * `tokens{owner}` pages answered from the object cache instead of the LCD.
     * list_holdings() reads it to report `served_from_cache`.
     */
    private int $tokensCacheHits = 0;

    /**
     * Contracts that answered the last first-page batch by refusing the
     * question, as keys. Their page is null like any other unread one.
     *
     * @var array<string, true>
     */
    private array $refusedFirstPages = [];

    /**
     * Static caches keyed by chain ID — shared across instances within the
     * same PHP process so enrichment batches don't re-fetch identical data.
     *
     * Cache the diagnostic with the list: an incomplete [] and a genuine
     * complete empty list must remain distinguishable across instances.
     *
     * @var array<int, array{validators: array<int, array<string, mixed>>, error: ?string}>
     */
    private static array $validatorListCache = [];

    /** Diagnostic for the last complete-index operation, not optional LCD reads. */
    private ?string $lastError = null;

    /**
     * @param ChainRow $chain
     *
     * ⚠ THERE IS NO REST-TO-RPC FALLBACK, AND THERE MUST NOT BE ONE.
     * This used to read `$chain->rest_url ?? $chain->rpc_url`. Those two
     * columns hold DIFFERENT PROTOCOLS: `rest_url` is a Cosmos LCD/REST
     * endpoint, `rpc_url` is Tendermint JSON-RPC. On chain 8 they are
     * `rest.cosmos.directory` and `rpc.cosmos.directory` respectively, so a
     * missing `rest_url` silently pointed every `/cosmwasm/...` path at a
     * server that has never implemented them — producing 404/501-shaped
     * noise indistinguishable from "this chain has no wasm module", which is
     * a TERMINAL classification. A substitution that changes the protocol is
     * not a fallback; it is a wrong answer delivered confidently.
     *
     * An empty `rest_url` now yields an empty base, and BOTH request paths —
     * {@see lcdGetResult()} and {@see lcdGetBatch()} — refuse to issue the
     * request rather than building a relative URL.
     */
    public function __construct(object $chain)
    {
        $this->chain    = $chain;
        $this->rest_url = rtrim((string) ($chain->rest_url ?? ''), '/');
        $this->decimals = (int) ($chain->decimals ?? 6);

        $slug = (string) ($chain->slug ?? '');

        // Computed ONCE here because this is the only place that holds both
        // halves of the identity — the slug (which fixes the expected
        // network) and the endpoint URL. Null for an ungoverned chain or an
        // unusable URL, in which case charges are recorded exactly as before.
        $this->endpoint_fp = CosmosEndpointPolicy::fingerprint($slug, $this->rest_url);

        $this->endpoint_refusal = self::refusalFor($slug, $this->rest_url);
    }

    /**
     * PURE. Why this chain+endpoint pair may not be contacted, or null.
     *
     * ── THREE REFUSALS, ONE PLACE ───────────────────────────────────────
     * 1. A NETWORK THAT HAS STOPPED ({@see StoppedNetworks}), whatever its
     *    row says and whether or not the row is switched on. The callers read
     *    the refusal as "not read", never as "holds nothing".
     * 2. NO ENDPOINT AT ALL. With the rest-to-rpc fallback gone, an
     *    unconfigured chain leaves the base empty and `'' . $path` is a
     *    RELATIVE url. `SafeHttpClient` rejects it (no host) — so nothing is
     *    contacted either way — but the refusal still matters, because the
     *    batch transport reads "every index failed" as a provider transport
     *    fault and charges the breaker for OUR misconfiguration.
     * 3. AN ENDPOINT THE POLICY DOES NOT APPROVE for this chain. The policy
     *    was advisory before this: {@see CosmosEndpointPolicy} decided
     *    breaker ATTRIBUTION and gated the admin switch, but no request path
     *    ever asked whether the endpoint it was about to contact was allowed.
     *
     * ⚠ UNGOVERNED CHAINS ARE UNTOUCHED, BY CONSTRUCTION. `isGoverned()` is
     * false for every slug without a policy entry (today that is every Cosmos
     * chain except `cosmos`), so this returns null for them, as long as the
     * network is running and has an endpoint. This is deliberately NOT a
     * second allowlist: the policy remains the only authority, and this asks
     * it rather than restating it.
     *
     * ⚠ NO FAILOVER. A refused endpoint is refused. Nothing here substitutes
     * an approved endpoint for an unapproved one — silently moving a chain to
     * a different provider is exactly the surprise this codebase refuses to
     * ship.
     */
    private static function refusalFor(string $slug, string $restUrl): ?string
    {
        if (StoppedNetworks::isStoppedSlug($slug)) {
            return self::NETWORK_STOPPED;
        }

        if ($restUrl === '') {
            return 'no endpoint configured for this chain';
        }

        if (!CosmosEndpointPolicy::isGoverned($slug)) {
            return null;
        }

        // `normalize()` is what rejects http, credentials, query strings,
        // fragments, traversal and a bad port; `isApproved()` compares the
        // normalized form against the exact approved set, so a lookalike host
        // or the right host on the wrong path cannot pass.
        $normalized = CosmosEndpointPolicy::normalize($restUrl);
        if ($normalized === null || !CosmosEndpointPolicy::isApproved($slug, $normalized)) {
            return 'endpoint not approved for this chain';
        }

        return null;
    }

    /**
     * A note, not an error: a stopped network is the expected state, and there
     * is nothing to repair. It names the chain and nothing else.
     */
    private function noteStoppedNetwork(): void
    {
        \BCC\Core\Log\Logger::info(
            '[Cosmos Fetcher] ' . self::NETWORK_STOPPED . ' (chain ' . (int) ($this->chain->id ?? 0) . '); nothing was requested'
        );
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
        return in_array(
            $feature,
            // V2 Phase 2 added 'holdings_count' + 'holdings_list' for CW-721
            // chains (Cosmos Hub, Injective, Kujira, Dungeon). Curated-only
            // posture means non-NFT-active Cosmos chains naturally produce
            // empty results — no per-chain blocklist needed in this method.
            //
            // ⚠ 'collection' (V1 wallet-link discovery) is DELIBERATELY
            // ABSENT since PR 7.12. It used to ride the Stargaze
            // marketplace indexer, which meant a member's Cosmos address
            // was sent to an undocumented third party by a wallet-verify
            // seed, a four-hourly cron and a job an anonymous creator-page
            // GET could schedule.
            //
            // Withdrawing the capability is what makes the removal
            // STRUCTURAL: all three callers check this method first, so
            // they skip Cosmos before a fetcher is constructed or an
            // address is read. `fetch_collections()` also returns [] — two
            // independent guards, because the capability check is the one
            // a future caller is most likely to forget.
            //
            // Ownership of a KNOWN contract is untouched:
            // 'holdings_count' / 'holdings_list' stay, and they answer
            // over the LCD (`tokens{owner}`, verified collections only).
            ['validator', 'delegations', 'dao', 'top_collections', 'holdings_count', 'holdings_list'],
            true
        );
    }

    // ── Validator Fetching ───────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function fetch_validator(string $address): array
    {
        $valoper = $this->ensureValoperPrefix($address);

        // Reuse the cached bonded set when available (populated by
        // fetch_all_validators or a prior enrichment call in the same
        // cron batch). Falls back to an individual LCD call only if
        // the validator isn't in the bonded cache (e.g. unbonded).
        $val = $this->findInBondedCache($valoper);

        if (!$val) {
            $response = $this->lcdGet("/cosmos/staking/v1beta1/validators/{$valoper}");
            if (!$response || !isset($response['validator'])) {
                return [];
            }
            $val = $response['validator'];
        }

        // No existing row on the initial fetch, so an unlearnable count stays
        // NULL ("unknown") rather than becoming a fabricated 0.
        $delegator_count = $this->readDelegatorCount($valoper);

        $uptime            = $this->readUptime($val);
        $voting_power_rank = $this->fetchVotingPowerRank($valoper);

        $commission_rate = isset($val['commission']['commission_rates']['rate'])
            ? round((float) $val['commission']['commission_rates']['rate'] * 100, 2)
            : null;

        $total_stake = isset($val['tokens'])
            ? $this->tokensToDisplay($val['tokens'])
            : null;

        $self_stake   = $this->fetchSelfDelegation($valoper);
        $status       = $this->parseStatus($val);
        $jailed_count = $this->fetchJailedCount($val);

        return [
            'operator_address'         => $valoper,
            'chain_id'                 => (int) $this->chain->id,
            'moniker'                  => $val['description']['moniker'] ?? null,
            'identity'                 => self::cleanIdentity($val['description']['identity'] ?? null),
            'status'                   => $status,
            'commission_rate'          => $commission_rate,
            'total_stake'              => $total_stake,
            'self_stake'               => $self_stake,
            'delegator_count'          => $delegator_count,
            // True only when the count above was READ this call (it is null
            // otherwise, so false here): the repository stamps the count's own
            // clock from it.
            'delegator_count_read'     => $delegator_count !== null,

            'jailed_count'             => $jailed_count,
            'voting_power_rank'        => $voting_power_rank,
        ] + $uptime;
    }

    /**
     * Normalize a Cosmos `description.identity` value (a Keybase 16-hex
     * key suffix). Returns a trimmed, length-capped string or null. The
     * KeybaseLogoResolver does the strict format validation — here we
     * only keep the column safe (≤64 chars) and collapse empties to null.
     */
    private static function cleanIdentity(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        return function_exists('mb_substr') ? mb_substr($raw, 0, 64) : substr($raw, 0, 64);
    }

    /**
     * Enrichment-optimized fetch that skips expensive API calls when possible:
     *
     *  - self_stake:  skipped if total_stake unchanged (stake changes are rare)
     *  - uptime_30d:  skipped if fetched < 24h ago (missed_blocks moves slowly)
     *
     * @param string  $address     Validator operator address.
     * @param ?object $existingRow DB row from onchain_validators.
     * @return array<string, mixed> Same shape as fetch_validator().
     */
    public function enrich_validator(string $address, ?object $existingRow = null): array
    {
        $valoper = $this->ensureValoperPrefix($address);

        $val = $this->findInBondedCache($valoper);

        if (!$val) {
            $response = $this->lcdGet("/cosmos/staking/v1beta1/validators/{$valoper}");
            if (!$response || !isset($response['validator'])) {
                return [];
            }
            $val = $response['validator'];
        }

        $voting_power_rank = $this->fetchVotingPowerRank($valoper);

        $commission_rate = isset($val['commission']['commission_rates']['rate'])
            ? round((float) $val['commission']['commission_rates']['rate'] * 100, 2)
            : null;

        $total_stake = isset($val['tokens'])
            ? $this->tokensToDisplay($val['tokens'])
            : null;

        // Deterministic jitter (0.0–1.0) seeded from the operator address.
        // Spreads refresh times evenly across the window so validators don't
        // all expire on the same cron tick (thundering herd prevention).
        $jitter = (float) (crc32($valoper) & 0x7FFFFFFF) / 0x7FFFFFFF;

        // ── Self-delegation: skip if total_stake unchanged ──────────────
        $previousStake = $existingRow ? (float) ($existingRow->total_stake ?? 0) : 0.0;
        $previousSelf  = $existingRow ? ($existingRow->self_stake ?? null) : null;
        // A stored 0 is asked again every time: the total can't show that own stake came back.
        $stakeChanged  = $previousSelf === null
            || (float) $previousSelf === 0.0
            || $total_stake === null
            || abs($total_stake - $previousStake) > 0.01;

        if ($stakeChanged) {
            $self_stake = $this->fetchSelfDelegation($valoper);
        } else {
            $self_stake = (float) $previousSelf;
        }

        // ── Delegator count: skip if READ < 5–9 days ago ────────────────
        // Base window 7 days ± 2 days of jitter per validator.
        //
        // ⚠ AGED FROM THE COUNT'S OWN CLOCK (`delegator_count_at`), NOT FROM
        // `$rowAge`. `fetched_at` is re-stamped by every enrichment, by the
        // index sweep and by upsert(), so a count aged from it never came due
        // once it held a value. `delegator_count_at` moves only when the count
        // was read successfully; NULL (never read, or every read since the
        // column existed has failed) is due.
        $previousDelegators = $existingRow ? ($existingRow->delegator_count ?? null) : null;
        $delegatorsTtl      = (int) ((5 + $jitter * 4) * DAY_IN_SECONDS);
        $countReadAt        = $existingRow->delegator_count_at ?? null;
        $countAge           = $countReadAt ? (time() - (int) strtotime((string) $countReadAt)) : PHP_INT_MAX;
        // Treat 0 as "never fetched" — active validators always have >= 1 delegator (self).
        // A stored 0 stays "never fetched" on purpose, and the rule is kept
        // for two reasons. (1) A node that ignores `count_total` answers 200
        // with total "0", which resolve() stores as 0 rather than the previous
        // count; this clause repairs that at the next visit instead of
        // leaving a false 0 standing for 5-9 days. (2) It covers rows written
        // before the fail-safe fix. The price is one extra request per visit
        // for a validator that genuinely has 0 delegators (an unbonded or
        // jailed one): bounded, and the same row-per-visit rate as any read.
        $delegatorsStale    = $previousDelegators === null || (int) $previousDelegators === 0 || $countAge >= $delegatorsTtl;

        // ⚠ A PER-RUN CEILING ON FAILED COUNT READS. After this many in one
        // process the count is not tried again until the next run: a provider
        // that fails only this route can neither use up the run's time budget
        // nor charge the chain's breaker up to its threshold (the ceiling is
        // below FAILURE_THRESHOLD). The stored count is kept and stays due.
        if ($delegatorsStale && (self::$countReadFailures[(int) $this->chain->id] ?? 0) >= self::COUNT_READ_FAILURE_CEILING) {
            $delegatorsStale = false;
            self::logReadsPausedOnce('delegator count', (int) $this->chain->id, self::COUNT_READ_FAILURE_CEILING);
        }

        $previousDelegatorCount = $previousDelegators === null
            ? null
            : DelegatorCount::parseTotal($previousDelegators);

        // `$countRead` is what the repository stamps the count's clock from:
        // true ONLY when a usable answer arrived THIS call. A skipped-as-fresh
        // count, a failed or refused request and a body with no total are all
        // false, so none of them can postpone the next attempt.
        $countRead = false;
        if ($delegatorsStale) {
            // ⚠ On ANY unusable answer the PREVIOUS value is kept, so a
            // refused or failed request re-persists exactly what was already
            // stored instead of overwriting it with 0 — and the clock stays put.
            $freshCount      = $this->readDelegatorCount($valoper);
            $countRead       = $freshCount !== null;
            $delegator_count = DelegatorCount::resolve($freshCount, $previousDelegatorCount);
        } else {
            $delegator_count = $previousDelegatorCount;
        }

        // ── Uptime: skip if READ < 18–30h ago ───────────────────────────
        // Base window 24h ± 6h of jitter per validator. Aged from the figure's
        // own clock (`uptime_at`), not `fetched_at`, which every sweep and
        // enrichment re-stamps. NULL (never read with the chain's real window)
        // is due. A validator that is not signing is judged every visit, with
        // no request, so its stored figure is cleared.
        $uptimeReadAt = $existingRow->uptime_at ?? null;
        $uptimeAge    = $uptimeReadAt ? (time() - (int) strtotime((string) $uptimeReadAt)) : PHP_INT_MAX;
        $uptimeTtl    = (int) ((18 + $jitter * 12) * HOUR_IN_SECONDS);
        $uptime       = !self::isSigning($val) || $uptimeAge >= $uptimeTtl ? $this->readUptime($val) : [];

        $status       = $this->parseStatus($val);
        $jailed_count = $this->fetchJailedCount($val);

        return [
            'operator_address'         => $valoper,
            'chain_id'                 => (int) $this->chain->id,
            'moniker'                  => $val['description']['moniker'] ?? null,
            'identity'                 => self::cleanIdentity($val['description']['identity'] ?? null),
            'status'                   => $status,
            'commission_rate'          => $commission_rate,
            'total_stake'              => $total_stake,
            'self_stake'               => $self_stake,
            'delegator_count'          => $delegator_count,
            'delegator_count_read'     => $countRead,

            'jailed_count'             => $jailed_count,
            'voting_power_rank'        => $voting_power_rank,
        ] + $uptime;
    }

    /**
     * The delegator count the chain gave THIS call, or `null` when it did not
     * give a usable one (failed or refused request, a body with no total, a
     * malformed or overflowing total). `null` is "not learned", never zero. A
     * caller keeps what it already had with
     * `DelegatorCount::resolve($read, $previous)`, and uses `!== null` to know
     * whether the count's own clock may move.
     *
     * ⚠ THIS USES {@see lcdGetResult()}, NOT {@see lcdGet()}, AND THAT IS THE
     * WHOLE POINT. `lcdGet()` folds a transport error, a 429, a 4xx refusal, a
     * 5xx and unparseable JSON all into `null`, which is indistinguishable
     * from a body that simply carried no total — and the old `?? 0` then
     * turned every one of them into "this validator has zero delegators".
     * The structured seam reports `ok = false` for exactly those cases, so a
     * failure returns the previous value instead of inventing one.
     *
     * ⚠ NO `application_error` CALLBACK IS PASSED. A 5xx on a staking read is
     * a genuine provider fault, so it keeps its retries and charges the
     * breaker as `http_5xx` / `standard_request` exactly as before. Failing
     * safe on the VALUE must never make the provider's failure invisible.
     *
     * @return int|null >= 0 when learned; null when not.
     */
    private function readDelegatorCount(string $valoper): ?int
    {
        // ⚠ ONE ATTEMPT, NO RETRIES. This read is optional (the previous
        // count is kept on failure) and it is often a row's only request, so a
        // provider that fails only this route must not cost each row the
        // transport's whole retry sequence. The row is read again at its next
        // visit. A provider fault is STILL charged to the breaker, once.
        $result = $this->lcdGetResult("/cosmos/staking/v1beta1/validators/{$valoper}/delegations", [
            'pagination.limit'       => 1,
            'pagination.count_total' => 'true',
        ], false, null, false, null, 0);

        $count = $result['ok'] ? DelegatorCount::fromDelegationsResponse($result['data']) : null;
        if ($count === null) {
            $chainId = (int) $this->chain->id;
            self::$countReadFailures[$chainId] = (self::$countReadFailures[$chainId] ?? 0) + 1;
        }

        return $count;
    }

    /**
     * Look up a validator in the cached bonded set.
     * Returns the raw LCD array or null if not found.
     *
     * @return array<string, mixed>|null
     */
    private function findInBondedCache(string $valoper): ?array
    {
        $vals = $this->getBondedValidators();

        foreach ($vals as $v) {
            if (($v['operator_address'] ?? '') === $valoper) {
                return $v;
            }
        }

        return null;
    }

    // ── Bulk Validator Fetching ────────────────────────────────────────────

    /**
     * Fetch ALL active validators from the chain's bonded set.
     *
     * Walks the paginated LCD staking endpoint ({@see getBondedValidators()}).
     * Returns lightweight rows (no per-validator uptime or governance calls —
     * those are expensive and done on refresh).
     *
     * ⚠ F-62: `[]` also means "the bonded set could not be read to its end".
     * ChainRefreshService already treats an empty index as a partial run (no
     * upsert, no baseline, no mint), which is the only safe reading of a set
     * that may be missing validators.
     *
     * @return array<int, array<string, mixed>> Array of validator data arrays ready for bulkUpsert.
     */
    public function fetch_all_validators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $this->lastError = null;
        // Reuse the cached bonded set (also populates cache for enrichment).
        $vals = $this->getBondedValidators($outcome);
        $this->lastError = self::$validatorListCache[(int) $this->chain->id]['error'];

        if (empty($vals)) {
            return [];
        }

        $results = [];
        foreach ($vals as $rank => $val) {
            $commission = isset($val['commission']['commission_rates']['rate'])
                ? round((float) $val['commission']['commission_rates']['rate'] * 100, 2)
                : null;

            $results[] = [
                'operator_address'         => $val['operator_address'],
                'chain_id'                 => (int) $this->chain->id,
                'moniker'                  => $val['description']['moniker'] ?? null,
                'identity'                 => self::cleanIdentity($val['description']['identity'] ?? null),
                'status'                   => $this->parseStatus($val),
                'commission_rate'          => $commission,
                'total_stake'              => isset($val['tokens']) ? $this->tokensToDisplay($val['tokens']) : null,
                'self_stake'               => null,  // Expensive per-validator call — populated on refresh
                'delegator_count'          => null,  // Same — populated on refresh
                'uptime_30d'               => null,  // Same — populated on refresh

                'jailed_count'             => $this->fetchJailedCount($val),
                'voting_power_rank'        => $rank + 1,
            ];
        }

        return $results;
    }

    // ── Holdings (CW-721 NFT ownership, V2 Phase 2) ───────────────────────

    /** Per-(wallet, contract) defensive page-walk ceiling (matches EVM/SOL pattern). */
    private const PER_CONTRACT_TOKEN_CAP = 100;

    /**
     * Failed delegator-count reads one process tolerates per chain before it
     * stops asking (see enrich_validator()). This and the signing figure's
     * ceiling TOGETHER stay below the circuit breaker's FAILURE_THRESHOLD (5),
     * so the two optional reads cannot trip it even when both routes fail.
     */
    private const COUNT_READ_FAILURE_CEILING = 2;

    /** @var array<int, int> failed count reads this process, by chain id */
    private static array $countReadFailures = [];

    /**
     * The same ceiling for the signing figure's reads, counted separately so
     * that one broken route does not stop the other.
     */
    private const UPTIME_READ_FAILURE_CEILING = 2;

    /** Largest value the INT UNSIGNED block columns hold. */
    private const MAX_STORED_BLOCKS = 4294967295;

    private const SIGNED_WINDOW_CACHE_PREFIX = 'bcc_cos_signed_window_';

    /** @var array<int, int> failed signing-figure reads this process, by chain id */
    private static array $uptimeReadFailures = [];

    /** @var array<string, true> reads whose pause has been logged this process */
    private static array $readsPauseLogged = [];

    private static function logReadsPausedOnce(string $what, int $chainId, int $failures): void
    {
        $key = $what . ':' . $chainId;
        if (isset(self::$readsPauseLogged[$key])) {
            return;
        }
        self::$readsPauseLogged[$key] = true;
        \BCC\Core\Log\Logger::warning(sprintf(
            '[Cosmos Fetcher] %s reads paused for chain %d this run after %d failed reads; stored values kept',
            $what,
            $chainId,
            $failures
        ));
    }

    /** CW-721 `tokens` query page size — Cosmos LCDs commonly cap at ~30. */
    private const TOKENS_PAGE_SIZE = 30;

    /** wp_cache TTLs. nft_info is static; tokens lists track wallet activity. */
    private const NFT_INFO_CACHE_TTL = 7 * DAY_IN_SECONDS;
    private const TOKENS_CACHE_TTL   = DAY_IN_SECONDS;

    /** Default contract cap when BCC_COSMOS_HOLDINGS_CONTRACT_CAP is undefined. */
    private const DEFAULT_CONTRACT_CAP = 30;

    // ⚠ `DISCOVERY_COLLECTION_CAP` was removed in PR 7.12. It bounded how
    // many rows one wallet's Stargaze marketplace rollup could land on the
    // Verify queue; with `fetch_collections()` returning [] there is no
    // rollup to cap, and a cap left behind would imply a discovery path
    // that no longer exists.

    /**
     * Count tokens this wallet holds in a single CW-721 contract on this chain.
     *
     * Used by the gate fast-path. Walks the `tokens { owner }` query up to
     * PER_CONTRACT_TOKEN_CAP and returns the count. Does NOT fetch per-token
     * metadata — count-only path stays cheap.
     *
     * PR 7.14: membership decisions no longer come through here. They use
     * {@see count_holdings_evidence()}, which reads fresh pages and says when
     * the walk was capped. This cached count is kept for non-deciding callers.
     */
    public function count_holdings(string $wallet, string $contract): ?int
    {
        if ($wallet === '' || $contract === '') {
            // Empty input is a definite "no holdings," not an LCD outage.
            return 0;
        }
        // cw721AllTokensForOwner returns null when the LCD query FAILED
        // (transport error / non-200 / unparseable). A SUCCESSFUL query
        // for a wallet that owns nothing returns an empty list → 0. We
        // surface null straight through so the caller fails open rather
        // than reading a breaker-open LCD as "owns none."
        $tokenIds = $this->cw721AllTokensForOwner($contract, $wallet);
        return $tokenIds === null ? null : count($tokenIds);
    }

    /** Worst case: every page of one capped walk. */
    public function max_requests_per_evidence_read(): int
    {
        return (int) ceil(self::PER_CONTRACT_TOKEN_CAP / self::TOKENS_PAGE_SIZE);
    }

    /**
     * PR 7.14: the count WITH whether the walk saw every token.
     *
     *   - exact   → the walk reached the owner's last page;
     *   - atLeast → the walk stopped at PER_CONTRACT_TOKEN_CAP. That still
     *               proves ownership, but it never proves a shortfall;
     *   - null    → a page failed (transport, non-200, breaker open, refused
     *               endpoint), came back without a `tokens` list, or there was
     *               nothing to ask about.
     *
     * Every page is read from the LCD, never from the `cw721_tokens_*` cache.
     * A cached page can be a day old, and a day-old empty page is not proof
     * that a member owns nothing today. Successful pages are still written
     * back, so the gallery keeps its warm cache.
     */
    public function count_holdings_evidence(string $wallet, string $contract): ?HoldingsCount
    {
        if ($wallet === '' || $contract === '') {
            // Nothing could be asked, so nothing was learned about the member.
            return null;
        }

        $tokenIds = $this->cw721AllTokensForOwner($contract, $wallet, false);
        if ($tokenIds === null) {
            return null;
        }

        // The walk returns early once it reaches the cap, so a cap-sized list
        // may be cut off.
        return count($tokenIds) >= self::PER_CONTRACT_TOKEN_CAP
            ? HoldingsCount::atLeast(count($tokenIds))
            : HoldingsCount::exact(count($tokenIds));
    }

    /**
     * Enumerate this wallet's NFTs across every verified CW-721 contract on
     * this chain. Iterates `CollectionRepository::listVerifiedByChain` and
     * calls `cw721Tokens` per contract; for each token_id, optionally
     * resolves metadata via `fetchTokenMetadata`.
     *
     * Curated-only posture: only `is_verified = 1` collections are
     * iterated. A user holding NFTs from a non-verified contract sees them
     * missing — see plan §"Decisions locked" for the framing.
     *
     * The `$cursor` parameter is the FetcherInterface contract; for Cosmos
     * we don't paginate across contracts (the per-(wallet, contract) cap
     * bounds each one). Returns null cursor on success — `truncated` flips
     * true when any contract hit PER_CONTRACT_TOKEN_CAP.
     *
     * `complete` reports whether EVERY contract resolved. A contract whose
     * first page (or walk) failed is still omitted from `items` — the
     * gallery's long-standing fail-open display — but the omission is now
     * ANNOUNCED instead of being indistinguishable from "owns none under
     * this contract". Without it a refused endpoint, an open breaker or a
     * provider outage produced a perfectly ordinary empty list that
     * HoldingsService cached for 24h and the holder gate read back as a
     * real zero.
     *
     * PR 7.14 — two more omissions are announced the same way:
     *   - the verified-collection list is read fail-closed: a failed query is
     *     not "no verified collections";
     *   - more verified collections than contractCap() means some were never
     *     asked about, so the walk is `complete: false`. The list is read with
     *     one row beyond the cap to tell "exactly at the cap" from "over it".
     * `served_from_cache` reports whether any `tokens{owner}` page came from
     * the object cache (up to TOKENS_CACHE_TTL old) rather than the LCD.
     *
     * `read_failed` says why a list is not complete: true when the verified
     * list or a contract could not be read, false when only collections beyond
     * the cap or contracts that refuse the question are left out.
     *
     * `$freshUntil` is for the member's own refresh, and no part of
     * {@see FetcherInterface}: every page is asked from the LCD, whatever the
     * object cache holds, and no page is asked after that instant. A page not
     * read by then is a failed read. Names and pictures have no such end: a
     * list stored without them would show none for a day.
     *
     * @return array{items: list<array{contract_address: string, token_id: string, chain_id: int, collection_name: ?string, name: ?string, image_url: ?string, metadata_uri: ?string, token_standard: ?string}>, truncated: bool, cursor: ?string, complete: bool, served_from_cache: bool, read_failed: bool}
     */
    public function list_holdings(string $wallet, ?string $cursor = null, ?int $freshUntil = null): array
    {
        // A definite empty: no wallet to ask about / no verified collection
        // to ask about. Nothing was read, so nothing failed to read.
        $empty = ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => true, 'served_from_cache' => false, 'read_failed' => false];
        if ($wallet === '') {
            return $empty;
        }

        $chainId = (int) $this->chain->id;
        $cap     = self::contractCap();
        $this->tokensCacheHits = 0;
        // VERIFIED-ONLY, and the filter belongs HERE — before the walk, not
        // after it. Discovery writes unverified rows into
        // `bcc_onchain_collections` as an OPERATOR INTAKE QUEUE; a row
        // landing there is not permission to expose the collection to users
        // or to spend outbound LCD requests querying it on their behalf.
        // Selecting unverified rows would do both: every candidate becomes a
        // `tokens{owner}` target in the batch below, so an automated scanner
        // could grow this wallet's per-load request fan-out without any
        // operator decision.
        //
        // A future opt-in "show unverified assets" surface is a SEPARATE
        // design; it must not arrive by leaving the default query wide.
        //
        // GATING is unaffected either way: ownsAny/count_holdings resolve per
        // gate contract, and gates only exist on verified collections.
        //
        // The repository clamps a limit to 200, so at a cap of 200 an extra
        // row cannot be asked for; a full 200 is then treated as possibly over.
        $probe = min($cap + 1, 200);
        try {
            $known = CollectionRepository::listVerifiedByChainOrThrow($chainId, $probe);
        } catch (RepositoryReadFailure $e) {
            return array_replace($empty, ['complete' => false, 'read_failed' => true]);
        }
        if ($known === []) {
            return $empty;
        }

        $collectionsOmitted = count($known) > $cap || ($probe <= $cap && count($known) >= $probe);
        if ($collectionsOmitted) {
            $known = array_slice($known, 0, $cap);
        }

        // ── Phase A: parallel first-page discovery ───────────────────────
        // Every known collection's `tokens{owner}` FIRST page is fetched
        // concurrently (one same-host batch, waves of 12), replacing the
        // old ~330ms × 30 sequential walk. Per contract we produce a
        // list<string>|null first page with the SAME semantics as
        // cw721Tokens (null = query failed / breaker-open; [] = owns none),
        // and we WRITE each success back to the shared cw721_tokens cache
        // so warm gallery loads and the single-path count_holdings stay
        // consistent. Cache HITS are served locally and never batched.
        $firstPages = $this->discoverFirstPages($known, $wallet, $freshUntil);

        $items     = [];
        $truncated = false;
        // Flips false the moment ANY contract's read cannot be resolved, and
        // starts false when verified collections were left out by the cap.
        // Separate from $truncated, which reports a bounded success.
        $complete  = !$collectionsOmitted;
        // Only WHY it is not complete; see the docblock.
        $readFailed = false;

        foreach ($known as $coll) {
            $contract = (string) $coll->contract_address;
            if ($contract === '') {
                continue;
            }

            // Per-contract try/catch — one broken contract can't poison the
            // batch (mirror Phase 1c NftEnrichmentService::runForChain
            // structural isolation pattern).
            try {
                $firstPage = $firstPages[$contract] ?? null;
                // list_holdings is the gallery (cold) path — a failed or
                // empty contract is still omitted from the rendered gallery.
                // But the two are NOT the same fact, so they no longer share
                // a return: null (query failed / breaker-open / refused
                // endpoint) marks the whole enumeration incomplete, while []
                // (the wallet owns none under this contract) leaves it
                // complete. A missing key is a failure too — discoverFirstPages
                // returns one entry per requested contract, so an absent key
                // means the batch never resolved that contract.
                if ($firstPage === null) {
                    $complete = false;
                    if (!isset($this->refusedFirstPages[$contract])) {
                        $readFailed = true;
                    }
                    continue;
                }
                if ($firstPage === []) {
                    continue;
                }

                // ── Phase B: finish the walk only when needed ────────────
                // The first page filled to the page size → this wallet may
                // hold more under this contract; complete the (rare) walk
                // sequentially. cw721AllTokensForOwner re-reads page 0 from
                // the cache we just warmed in Phase A (no re-fetch), then
                // paginates. We defer to its result fully so the null-means-
                // omit fail-open semantics stay byte-identical to the old
                // sequential path. When the first page is short (< page
                // size) it IS the complete set — no walk needed.
                // A refresh hands that page over instead of asking twice.
                if (count($firstPage) >= self::TOKENS_PAGE_SIZE) {
                    $walked = $freshUntil === null
                        ? $this->cw721AllTokensForOwner($contract, $wallet)
                        : $this->cw721AllTokensForOwner($contract, $wallet, false, $freshUntil, $firstPage);
                    if ($walked === null) {
                        // A page of the walk failed. We already know this
                        // wallet holds at least one token here (the first
                        // page was non-empty), so dropping the contract is
                        // provably lossy — say so.
                        $complete   = false;
                        $readFailed = true;
                        continue;
                    }
                    if ($walked === []) {
                        continue;
                    }
                    $tokenIds = $walked;
                } else {
                    $tokenIds = $firstPage;
                }

                if (count($tokenIds) >= self::PER_CONTRACT_TOKEN_CAP) {
                    $truncated = true;
                }

                $collectionName = is_string($coll->collection_name ?? null)
                    ? (string) $coll->collection_name
                    : null;
                $collectionImage = is_string($coll->image_url ?? null)
                    ? (string) $coll->image_url
                    : null;

                foreach ($tokenIds as $tokenId) {
                    $meta = $this->fetchTokenMetadata($contract, $tokenId);
                    $items[] = [
                        'contract_address' => $contract,
                        'token_id'         => $tokenId,
                        'chain_id'         => $chainId,
                        'collection_name'  => $collectionName,
                        'name'             => $meta['name'] ?? null,
                        'image_url'        => $meta['image_url'] ?? $collectionImage,
                        'metadata_uri'     => $meta['metadata_uri'] ?? null,
                        'token_standard'   => 'CW-721',
                    ];
                }
            } catch (\Throwable $e) {
                // A contract we could not finish reading. The isolation is
                // deliberate (one broken contract must not poison the batch)
                // but the result is still a partial enumeration.
                $complete   = false;
                $readFailed = true;
                \BCC\Core\Log\Logger::warning('[CosmosFetcher] cw721 contract failed', [
                    'chain_id' => $chainId,
                    'contract' => $contract,
                    'error'    => $e->getMessage(),
                ]);
                continue;
            }
        }

        return [
            'items'             => $items,
            'truncated'         => $truncated,
            'cursor'            => null,
            'complete'          => $complete,
            'served_from_cache' => $this->tokensCacheHits > 0,
            'read_failed'       => $readFailed,
        ];
    }

    /**
     * Phase A helper: resolve the FIRST `tokens{owner}` page for every
     * known collection, using the shared cw721_tokens cache and ONE
     * concurrent same-host batch for the misses.
     *
     * Returns a contract → (list<string>|null) map with cw721Tokens'
     * fail-open semantics per contract:
     *   - list<string> (possibly empty) → successful first page (empty =
     *     owns none under this contract);
     *   - null → the first-page query FAILED (transport / non-200 /
     *     breaker-open) — caller omits the collection from the gallery but
     *     MUST NOT read it as "owns none".
     *
     * Cache HITS are served without a network call; MISSES are batched and
     * each SUCCESS is written back to the same cw721_tokens key + TTL
     * (empty cached, null NOT cached) so warm loads and count_holdings read
     * identical rows. With `$freshUntil` nothing is served from the cache, and
     * the batch ends by that instant ({@see list_holdings()}); a page that
     * could not be read leaves the cached one as it is.
     *
     * @param array<int, object> $known collection rows (contract_address, …)
     * @return array<string, list<string>|null> keyed by contract_address
     *
     * @phpstan-impure Network and cache I/O; counts cache hits in $tokensCacheHits.
     */
    private function discoverFirstPages(array $known, string $wallet, ?int $freshUntil = null): array
    {
        /** @var array<string, list<string>|null> $result */
        $result = [];
        /** @var array<string, string> $missPaths contract → LCD path */
        $missPaths = [];
        $this->refusedFirstPages = [];

        foreach ($known as $coll) {
            $contract = (string) ($coll->contract_address ?? '');
            if ($contract === '' || isset($result[$contract]) || isset($missPaths[$contract])) {
                continue;
            }

            $cacheKey = $this->cw721TokensCacheKey($contract, $wallet, null);
            $cached   = $freshUntil === null ? wp_cache_get($cacheKey, 'bcc_onchain') : false;
            if (is_array($cached)) {
                /** @var list<string> $cached */
                $result[$contract] = $cached;
                $this->tokensCacheHits++;
                continue;
            }

            $path = self::cw721TokensPath($contract, $wallet, null, self::TOKENS_PAGE_SIZE);
            if ($path === null) {
                // Unencodable / empty — treat as a failed first page.
                $result[$contract] = null;
                continue;
            }
            $missPaths[$contract] = $path;
        }

        if ($missPaths === []) {
            return $result;
        }

        // ONE same-host batch for all the misses. Index alignment is
        // preserved by iterating the ordered contract → path map.
        $contracts = array_keys($missPaths);
        $refused   = [];
        $decoded   = $this->lcdGetBatch(array_values($missPaths), $refused, $freshUntil);

        foreach ($contracts as $i => $contract) {
            // lcdGetBatch returns the FULL decoded LCD JSON (or null); the
            // wasm smart-query wraps the payload under `data` exactly like
            // wasmSmartQuery unwraps for the single path. A non-null
            // response without a well-formed `data` envelope is a failed/
            // malformed query → null (never "owns none").
            $response = $decoded[$i] ?? null;
            if ($response === null || !isset($response['data']) || !is_array($response['data'])) {
                $result[$contract] = null;
                if (isset($refused[$i])) {
                    $this->refusedFirstPages[$contract] = true;
                }
                continue;
            }
            $tokenIds = self::parseCw721TokensData($response['data']);
            $result[$contract] = $tokenIds;

            // Write successes back to the shared cache (empty cached; null
            // NOT cached — a failed query must never poison the TTL window
            // with a false empty, matching cw721Tokens).
            if ($tokenIds !== null) {
                $cacheKey = $this->cw721TokensCacheKey($contract, $wallet, null);
                wp_cache_set($cacheKey, $tokenIds, 'bcc_onchain', self::TOKENS_CACHE_TTL);
            }
        }

        return $result;
    }

    // ── CW-721 query helpers (V2 Phase 2, private) ────────────────────────

    /**
     * Generic CosmWasm contract-state smart query.
     *
     * Threads through {@see lcdGetResult} so it inherits ApiRetry + per-chain
     * CircuitBreaker behaviour. Wire format mirrors
     * {@see \BCC\Trust\Core\Services\wallet\BlockchainQueryService::isCosmosNftHolder}
     * (different domain, can't call directly because it bypasses the
     * breaker — see §11 scan finding).
     *
     * Returns the unwrapped `data` envelope on success, null on transport
     * / non-200 / unparseable JSON.
     *
     * `$contractRefusalIsAnswer` (opt-in): a 5xx that is the CONTRACT
     * refusing the query (CosmwasmClassifier::isContractRefusal) returns
     * immediately as a failure, with NO retry and NO breaker charge. For
     * token-level reads whose ids come from callers (the NFT-piece route),
     * so bogus token ids cannot open the chain's breaker. Off by default;
     * every other caller keeps the strict treatment.
     *
     * @param array<string, mixed> $queryArr  e.g. ['tokens' => ['owner' => '...']]
     * @return array<string, mixed>|null
     */
    private function wasmSmartQuery(
        string $contractAddress,
        array $queryArr,
        bool $contractRefusalIsAnswer = false,
        ?int $deadlineAt = null
    ): ?array {
        $path = self::wasmSmartQueryPath($contractAddress, $queryArr);
        if ($path === null) {
            return null;
        }

        $response = $this->lcdGetResult(
            $path,
            [],
            false,
            null,
            $contractRefusalIsAnswer,
            $deadlineAt,
            null,
            $contractAddress
        )['data'];
        if ($response === null || !isset($response['data']) || !is_array($response['data'])) {
            return null;
        }
        return $response['data'];
    }

    /**
     * Build the LCD smart-query PATH for a CosmWasm contract state query.
     *
     * Single source of truth for the base64/url-safe path encoding so the
     * single-request {@see wasmSmartQuery} and the batch {@see lcdGetBatch}
     * consumers share ONE encoding (§11 — no duplicated base64 logic).
     * Returns the leading-slash path (no host); the caller prefixes
     * `$this->rest_url`. Returns null on an empty contract or unencodable
     * query.
     *
     * Cosmos SDK wasm module expects the query JSON as base64 in the path:
     *   1. URL-safe alphabet (`-_` instead of `+/`) — a literal `/` in the
     *      encoded string would split the URL path at the wrong segment
     *      boundary.
     *   2. Padding `=` MUST be preserved — strict cosmos-sdk LCD parsers
     *      return 400 "illegal base64 data" on unpadded input (observed on
     *      Stargaze pre-migration); cosmos-hub's LCD happens to be lenient,
     *      but we can't rely on that across all chains.
     *
     * @param array<string, mixed> $queryArr e.g. ['tokens' => ['owner' => '...']]
     */
    private static function wasmSmartQueryPath(string $contractAddress, array $queryArr): ?string
    {
        if ($contractAddress === '') {
            return null;
        }

        $json = wp_json_encode($queryArr);
        if ($json === false) {
            return null;
        }

        $encoded = strtr(base64_encode($json), '+/', '-_');

        return '/cosmwasm/wasm/v1/contract/' . rawurlencode($contractAddress) . '/smart/' . $encoded;
    }

    /**
     * Build the CW-721 `tokens { owner, start_after, limit }` query array —
     * shared by the single-request {@see cw721Tokens} and the batch
     * {@see cw721TokensPath} so the wire shape can never drift between the
     * cold gallery path and the count/gate path.
     *
     * @return array{tokens: array{owner: string, limit: int, start_after?: string}}
     */
    private static function cw721TokensQuery(string $owner, ?string $startAfter, int $limit): array
    {
        $query = ['tokens' => ['owner' => $owner, 'limit' => max(1, min(100, $limit))]];
        if ($startAfter !== null && $startAfter !== '') {
            $query['tokens']['start_after'] = $startAfter;
        }
        return $query;
    }

    /**
     * LCD path for a CW-721 first-/next-page `tokens{owner}` query on a
     * given contract. Reuses {@see wasmSmartQueryPath} for the encoding so
     * the batch discovery pass and the single `cw721Tokens` produce byte-
     * identical paths for the same (contract, owner, cursor, limit).
     */
    private static function cw721TokensPath(string $contract, string $owner, ?string $startAfter = null, int $limit = self::TOKENS_PAGE_SIZE): ?string
    {
        if ($contract === '' || $owner === '') {
            return null;
        }
        return self::wasmSmartQueryPath($contract, self::cw721TokensQuery($owner, $startAfter, $limit));
    }

    /**
     * Cache key for a single `cw721Tokens` page — shared by the single-
     * request path and the batch discovery pass so a warm gallery load and
     * the single-path {@see count_holdings} read the SAME cached rows.
     */
    private function cw721TokensCacheKey(string $contract, string $owner, ?string $startAfter): string
    {
        return sprintf(
            'cw721_tokens_%d_%s_%s_%s',
            (int) $this->chain->id,
            strtolower($contract),
            strtolower($owner),
            $startAfter ?? ''
        );
    }

    /**
     * Parse a CW-721 `tokens` smart-query `data` envelope into a list of
     * token_id strings. Null-in → null (preserve the failed-query signal);
     * a successful envelope with an empty list → `[]` (owns none).
     *
     * The list is named `tokens` in the CW-721 standard. Some contracts
     * answer the same question with a list named `ids` (seen on Injective); both
     * names are read under the same rules.
     *
     * PR 7.14: an envelope with neither name, or with one that is not a list
     * of non-empty token-id strings, is null: the answer is unreadable, never
     * "owns none". The same goes for an envelope with both names whose lists
     * differ, because nothing says which of the two is right. (An empty JSON
     * object can't be told from an empty list once decoded; it reads as empty.)
     *
     * @param array<string, mixed>|null $data unwrapped `data` from the smart query
     * @return list<string>|null
     */
    private static function parseCw721TokensData(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        $out = null;
        foreach (['tokens', 'ids'] as $name) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            if (!is_array($data[$name]) || !array_is_list($data[$name])) {
                return null;
            }
            $list = [];
            foreach ($data[$name] as $t) {
                if (!is_string($t) || $t === '') {
                    // Dropping it would undercount the owner.
                    return null;
                }
                $list[] = $t;
            }
            if ($out !== null && $out !== $list) {
                return null;
            }
            $out = $list;
        }
        return $out;
    }

    /**
     * CW-721 `tokens { owner, start_after, limit }` paginated fetch.
     * Returns ONE page of token_ids. Caller is responsible for paginating
     * via {@see cw721AllTokensForOwner}.
     *
     * Return contract (fail-open distinction):
     *   - `list<string>` (possibly empty) → SUCCESSFUL query. An empty
     *     list means "this page genuinely has no tokens for the owner."
     *   - `null` → the LCD smart-query FAILED (transport error, non-200,
     *     unparseable body, or breaker-open). Caller must treat this as
     *     "unknown," never as "owns none."
     *
     * `$readCache = false` always asks the LCD (the ownership evidence path);
     * a successful page is still written to the cache. `$deadlineAt` as in
     * {@see lcdGet()}.
     *
     * @return list<string>|null
     */
    private function cw721Tokens(string $contract, string $owner, ?string $startAfter = null, int $limit = self::TOKENS_PAGE_SIZE, bool $readCache = true, ?int $deadlineAt = null): ?array
    {
        if ($contract === '' || $owner === '') {
            return [];
        }

        // Cache key per locked rule — explicit + readable for debugging.
        // "why does THIS wallet show stale holdings only on page 2?"
        // → grep `cw721_tokens_<chain>_<contract>_<wallet>_<cursor>` in
        //   the cache dump and the answer is one row. Shares the key with
        //   the batch discovery pass (cw721TokensCacheKey) so a warm
        //   gallery load and this single/gate path never diverge.
        $cacheKey = $this->cw721TokensCacheKey($contract, $owner, $startAfter);

        $cached = $readCache ? wp_cache_get($cacheKey, 'bcc_onchain') : false;
        if (is_array($cached)) {
            /** @var list<string> $cached */
            $this->tokensCacheHits++;
            return $cached;
        }

        $query = self::cw721TokensQuery($owner, $startAfter, $limit);

        // wasmSmartQuery returns null on transport / non-200 / unparseable
        // (it threads through lcdGetResult which inherits the per-chain
        // CircuitBreaker — a breaker-open chain yields null here). Surface
        // that as a failed page so the page-walk can distinguish "couldn't
        // verify" from "verified empty," and do NOT cache it (caching a
        // failed query would poison the TTL window with a false empty).
        $out = self::parseCw721TokensData($this->wasmSmartQuery($contract, $query, false, $deadlineAt));
        if ($out === null) {
            return null;
        }

        wp_cache_set($cacheKey, $out, 'bcc_onchain', self::TOKENS_CACHE_TTL);
        return $out;
    }

    /**
     * Walk every page of `cw721Tokens` for a (contract, owner) up to
     * PER_CONTRACT_TOKEN_CAP. Caller's `count_holdings` returns the count;
     * caller's `list_holdings` consumes the token_ids.
     *
     * Return contract (fail-open distinction):
     *   - `list<string>` (possibly empty) → the walk COMPLETED. An empty
     *     list means the owner genuinely holds none under this contract.
     *   - `null` → an LCD page query FAILED before we could finish (and
     *     before any early cap-return), so we could not verify holdings.
     *     A partial walk can't be trusted as a low/zero count, so we
     *     surface UNKNOWN rather than an undercount.
     *
     * Note: the early cap-return (≥ PER_CONTRACT_TOKEN_CAP) short-circuits
     * BEFORE any later-page failure can matter — once we know the owner
     * holds at least the cap, the gate verdict is already decided.
     *
     * `$readCache` and `$deadlineAt` are passed to every page read — see
     * {@see cw721Tokens()}. `$firstPage` is a first page the caller has just
     * read; it is then not asked for again.
     *
     * @param list<string>|null $firstPage
     * @return list<string>|null
     *
     * @phpstan-impure Network and cache I/O; counts cache hits in $tokensCacheHits.
     */
    private function cw721AllTokensForOwner(string $contract, string $owner, bool $readCache = true, ?int $deadlineAt = null, ?array $firstPage = null): ?array
    {
        $all       = [];
        $cursor    = null;
        for ($page = 0; $page < ceil(self::PER_CONTRACT_TOKEN_CAP / self::TOKENS_PAGE_SIZE); $page++) {
            $pageResult = $page === 0 && $firstPage !== null
                ? $firstPage
                : $this->cw721Tokens($contract, $owner, $cursor, self::TOKENS_PAGE_SIZE, $readCache, $deadlineAt);
            if ($pageResult === null) {
                // LCD query failed mid-walk — cannot complete verification.
                return null;
            }
            if ($pageResult === []) {
                break;
            }
            foreach ($pageResult as $tokenId) {
                $all[] = $tokenId;
                if (count($all) >= self::PER_CONTRACT_TOKEN_CAP) {
                    return $all;
                }
            }
            if (count($pageResult) < self::TOKENS_PAGE_SIZE) {
                break; // Last page (less-than-full result).
            }
            $cursor = $pageResult[count($pageResult) - 1];
        }
        return $all;
    }

    /**
     * CW-721 `nft_info { token_id }` — per-token metadata.
     *
     * Returns the §3.7 metadata superset: `name`, `description`,
     * `image_url`, `image_url_thumb`, `metadata_uri`, `attributes[]`.
     * Any field may be null; `attributes[]` is `[]` when no traits.
     *
     * Renamed + promoted to public in V2 Phase 6 (§H1) to match the
     * §4.17 contract verb (`fetchTokenMetadata`); the §H1 view-model
     * builder calls this directly read-time (Cosmos is read-time +
     * V1-transient per pattern-registry, no persistence).
     *
     * Cached for 7 days because NFT metadata is effectively static (the
     * extension on a given token_id rarely changes after mint). Empty
     * result is returned on transport failure WITHOUT caching so a
     * flaky LCD doesn't poison the 7-day window.
     *
     * @return array{
     *     name: ?string,
     *     description: ?string,
     *     image_url: ?string,
     *     image_url_thumb: ?string,
     *     metadata_uri: ?string,
     *     attributes: list<array{trait_type: string, value: string|int|float|bool, rarity_pct?: float}>
     * }
     */
    public function fetchTokenMetadata(string $contract, string $tokenId, ?int $deadlineAt = null): array
    {
        $empty = [
            'name'            => null,
            'description'     => null,
            'image_url'       => null,
            'image_url_thumb' => null,
            'metadata_uri'    => null,
            'attributes'      => [],
        ];
        if ($contract === '' || $tokenId === '') {
            return $empty;
        }

        $chainId  = (int) $this->chain->id;
        $cacheKey = sprintf(
            'cw721_nft_info_%d_%s_%s',
            $chainId,
            strtolower($contract),
            $tokenId
        );

        $cached = wp_cache_get($cacheKey, 'bcc_onchain');
        if (is_array($cached) && array_key_exists('name', $cached) && array_key_exists('attributes', $cached)) {
            /** @var array{name: ?string, description: ?string, image_url: ?string, image_url_thumb: ?string, metadata_uri: ?string, attributes: list<array{trait_type: string, value: string|int|float|bool, rarity_pct?: float}>} $cached */
            return $cached;
        }

        // Token ids reach here from the anonymous NFT-piece route, so a
        // contract refusing an unknown/invalid id must not retry or charge
        // the breaker (F-154).
        $data = $this->wasmSmartQuery(
            $contract,
            ['nft_info' => ['token_id' => $tokenId]],
            true,
            $deadlineAt
        );
        if ($data === null) {
            // Don't cache transport failures — a flaky LCD shouldn't poison
            // a 7-day cache window with empty results.
            return $empty;
        }

        $tokenUri  = is_string($data['token_uri'] ?? null) && $data['token_uri'] !== ''
            ? (string) $data['token_uri']
            : null;
        $extension = is_array($data['extension'] ?? null) ? $data['extension'] : [];
        $name = is_string($extension['name'] ?? null) && $extension['name'] !== ''
            ? (string) $extension['name']
            : null;
        $description = is_string($extension['description'] ?? null) && $extension['description'] !== ''
            ? (string) $extension['description']
            : null;
        $imageUrl = is_string($extension['image'] ?? null) && $extension['image'] !== ''
            ? (string) $extension['image']
            : null;

        // CW-721 has no canonical thumbnail field; mirror image_url per §3.7.
        $imageThumb = $imageUrl;

        // attributes[]: CW-721 standard puts these under
        // `extension.attributes[]` (most CW-721 contracts follow the
        // OpenSea convention). Defensive map; malformed entries dropped
        // silently.
        $attributes = [];
        $rawAttrs   = is_array($extension['attributes'] ?? null) ? $extension['attributes'] : [];
        foreach ($rawAttrs as $attr) {
            if (!is_array($attr)) {
                continue;
            }
            $traitType = $attr['trait_type'] ?? null;
            $value     = $attr['value']      ?? null;
            if (!is_string($traitType) || $traitType === '' || $value === null) {
                continue;
            }
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                $attributes[] = [
                    'trait_type' => $traitType,
                    'value'      => $value,
                ];
            }
        }

        $out = [
            'name'            => $name,
            'description'     => $description,
            'image_url'       => $imageUrl,
            'image_url_thumb' => $imageThumb,
            'metadata_uri'    => $tokenUri,
            'attributes'      => $attributes,
        ];
        wp_cache_set($cacheKey, $out, 'bcc_onchain', self::NFT_INFO_CACHE_TTL);
        return $out;
    }

    /**
     * CW-721 collection-info smart query with a modern-variant fallback.
     *
     * Classic cw721 (≤ v0.18: Injective/Talis, most deployed contracts)
     * answers `contract_info`. cw721 v0.19+ renamed the variant to
     * `get_collection_info_and_extension` — the Stargaze collections
     * re-instantiated on the Cosmos Hub (cw721_migration, 2026) reject
     * `contract_info` outright with an unknown-variant error. Both shapes
     * carry top-level `name` / `symbol`, so callers parse one envelope.
     *
     * ── WHY THIS USES THE ERROR-AWARE SEAM (2026-09-13) ─────────────────
     * This pair used to go through {@see wasmSmartQuery()}, which supplies
     * NO `application_error` callback. The LCD returns a contract's
     * unknown-variant refusal as a **5xx**, so that path could not tell
     * "the contract does not implement this query" from "the node broke":
     * {@see ApiRetry::request()} retried each refusal three times and
     * charged the breaker FOUR times for it. A CW-721 implementing neither
     * variant therefore cost **8 charges against a threshold of 5** and
     * opened the chain's breaker every single pass.
     *
     * That was measured, not theorised: staging run 10 (2026-09-11) opened
     * chain 8's breaker 10 s after its last success with
     * `http_5xx / standard_request`, and a direct two-request diagnostic on
     * 2026-09-12 got **HTTP 500, grpc code 2, "Error parsing into type"**
     * from BOTH variants — the contract answering, not the provider failing.
     *
     * {@see wasmSmartQueryResult()} already owns that distinction (it is the
     * one call site that opts in, and it delegates the decision to
     * {@see CosmwasmClassifier::errorKindFromMessage()}), so the pair now
     * routes through it: a refusal costs ONE request and ZERO charges, while
     * a genuine 5xx / 429 / transport failure keeps its retry and its charge
     * exactly as before. No new predicate was added; the existing authority
     * is reused.
     *
     * ⚠ THE FALLBACK STILL FIRES ON ANY UNSUCCESSFUL FIRST VARIANT, a node
     * fault included. That is deliberate: it keeps the charge arithmetic for
     * a genuinely broken node identical to today's, and the second variant is
     * the only other place the answer can come from.
     *
     * ⚠ THE `$authorizeRequest` BUDGET CALLBACK IS GONE (S8). Its only
     * metered caller was discovery emission, which charged a
     * ProviderRequestBudget before each of the up-to-two wire requests. That
     * caller is deleted, every surviving caller passed null, so the parameter
     * was always null and the guard it fed could never fire.
     *
     * @return array<string, mixed>|null
     */
    private function cw721CollectionInfoQuery(string $contractAddress): ?array
    {
        $variants = [
            \BCC\Trust\Onchain\Services\CosmwasmClassifier::PROBE_CONTRACT_INFO,
            \BCC\Trust\Onchain\Services\CosmwasmClassifier::PROBE_COLLECTION_INFO,
        ];

        foreach ($variants as $variant) {
            $result = $this->wasmSmartQueryResult($contractAddress, [$variant => new \stdClass()]);
            if ($result['ok'] && is_array($result['data'])) {
                return $result['data'];
            }
        }

        return null;
    }

    /**
     * Public CW-721 collection-info probe used by the admin
     * "Test CW-721 query" button on `VerifyCollectionsPage`. Returns
     * the unwrapped `data` envelope (typically `{name, symbol, …}`) on
     * success, null on transport / non-200 / non-CW-721 contracts.
     *
     * Catches three operator-facing failure modes pre-verify:
     *   1. Mis-pasted contract address (wasm 404 → null)
     *   2. Non-CW-721 contract (wasm responds but data shape mismatches)
     *   3. Chain has no CosmWasm enabled (Crypto.org → 501 → null)
     *
     * Stays public so it can be invoked from the admin layer without
     * exposing the generic `wasmSmartQuery` helper.
     *
     * @return array<string, mixed>|null
     */
    public function testCw721ContractInfo(string $contractAddress): ?array
    {
        return $this->cw721CollectionInfoQuery($contractAddress);
    }

    /**
     * V2 Phase 6 (§H1) — read-time CW-721 `contract_info` for the
     * NftPiece collection embed when no `bcc_onchain_collections` row
     * exists (Cosmos cold-cache).
     *
     * Returns the typed shape the §3.7 builder expects:
     *
     *     {name: ?string, symbol: ?string}
     *
     * Cached for 1 hour (collection_info is stable but not as static
     * as per-token metadata; admins can re-deploy a contract in
     * principle, though it's rare). Returns null on transport failure
     * WITHOUT caching so a flaky LCD doesn't poison the window.
     *
     * @return array{name: ?string, symbol: ?string, description: ?string, image_url: ?string}|null
     */
    public function fetchContractInfo(string $contract): ?array
    {
        if ($contract === '') {
            return null;
        }

        $chainId = (int) $this->chain->id;

        // ⚠ Cache key version bumped with the PR 7 shape. The old key stored
        // `['name','symbol']` and the guard below only tested those two, so a
        // pre-PR-7 entry would satisfy it and return a row with no
        // description or image — a stale shape that reads as "this collection
        // has none" rather than as "not fetched yet".
        $cacheKey = sprintf('cw721_contract_info_v2_%d_%s', $chainId, strtolower($contract));

        $cached = wp_cache_get($cacheKey, 'bcc_onchain');
        if (is_array($cached) && array_key_exists('name', $cached) && array_key_exists('description', $cached)) {
            /** @var array{name: ?string, symbol: ?string, description: ?string, image_url: ?string} $cached */
            return $cached;
        }

        $data = $this->cw721CollectionInfoQuery($contract);
        if ($data === null) {
            // Don't cache transport failures.
            return null;
        }

        // ── ⚠ PR 7: NO ADDITIONAL PROVIDER REQUEST ──────────────────────
        // Everything below comes out of the response already fetched above.
        // `cw721CollectionInfoQuery` tries `contract_info` first and falls
        // back to `get_collection_info_and_extension`; the extension variant
        // is the one that carries a description and an image, and only some
        // CW-721s implement it. Absence is NORMAL and is not a reason to ask
        // again — there is no second query here and none may be added.
        //
        // The values describe the EXACT contract queried, so they are
        // collection-level by construction — never sampled from a member
        // token and never matched by name similarity.
        $name = CollectionMetadataRules::sanitizeName($data['name'] ?? null);
        $symbol = CollectionMetadataRules::sanitizeSymbol($data['symbol'] ?? null);

        // The extension nests its fields; `contract_info` simply has neither.
        $extension = is_array($data['extension'] ?? null) ? $data['extension'] : [];

        $description = CollectionMetadataRules::sanitizeDescription(
            $data['description'] ?? ($extension['description'] ?? null)
        );
        $imageUrl = CollectionMetadataRules::sanitizeImageUrl(
            $data['image'] ?? ($extension['image'] ?? null)
        );

        $out = [
            'name'        => $name,
            'symbol'      => $symbol,
            'description' => $description,
            'image_url'   => $imageUrl,
        ];
        wp_cache_set($cacheKey, $out, 'bcc_onchain', HOUR_IN_SECONDS);

        return $out;
    }

    /**
     * V2 Phase 6 (§H1) — read-time CW-721 `owner_of` for the §3.7
     * NftPiece owner block. Cosmos has no persistent holdings index
     * (intentionally asymmetric per the V2 Phase 2 design); this
     * wraps the LCD round-trip with a 5-minute cache so a single
     * piece-detail render doesn't multiply LCD calls under burst.
     *
     * Returns the wallet address that owns `tokenId` on `contract`,
     * or null when the token does not exist / LCD timed out.
     *
     * Cache TTL is intentionally short (5m) — owners do change
     * (transfers, sales) and a stale "owner" reading would be
     * misleading on the piece detail page. The piece-metadata cache
     * (7d) is fine because metadata is effectively immutable; owner
     * is not.
     *
     * @return array{wallet_address: string}|null
     */
    public function cw721OwnerOf(string $contract, string $tokenId, ?int $deadlineAt = null): ?array
    {
        if ($contract === '' || $tokenId === '') {
            return null;
        }

        $chainId  = (int) $this->chain->id;
        $cacheKey = sprintf(
            'cw721_owner_of_%d_%s_%s',
            $chainId,
            strtolower($contract),
            $tokenId
        );

        $cached = wp_cache_get($cacheKey, 'bcc_onchain');
        if (is_array($cached) && array_key_exists('wallet_address', $cached)) {
            /** @var array{wallet_address: string} $cached */
            return $cached;
        }

        // Same as nft_info: caller-supplied token id, so a contract refusal
        // is an answer, not a node fault (F-154).
        $data = $this->wasmSmartQuery($contract, [
            'owner_of' => ['token_id' => $tokenId],
        ], true, $deadlineAt);
        if ($data === null) {
            // Don't cache transport failures.
            return null;
        }

        $owner = is_string($data['owner'] ?? null) && $data['owner'] !== ''
            ? (string) $data['owner']
            : null;
        if ($owner === null) {
            return null;
        }

        $out = ['wallet_address' => $owner];
        wp_cache_set($cacheKey, $out, 'bcc_onchain', 5 * MINUTE_IN_SECONDS);
        return $out;
    }

    /**
     * Resolve the per-refresh contract cap. Defaults to
     * DEFAULT_CONTRACT_CAP (30) when the env constant is undefined.
     */
    private static function contractCap(): int
    {
        if (defined('BCC_COSMOS_HOLDINGS_CONTRACT_CAP')) {
            $cap = (int) constant('BCC_COSMOS_HOLDINGS_CONTRACT_CAP');
            if ($cap > 0 && $cap <= 200) {
                return $cap;
            }
        }
        return self::DEFAULT_CONTRACT_CAP;
    }

    // ── Delegations (by delegator account) ─────────────────────────────────

    /** Delegations requested per LCD page (the endpoint's own page cap). */
    private const DELEGATIONS_PAGE_LIMIT = 500;

    /**
     * Most pages followed for one delegator. A set still carrying a
     * `next_key` after this many pages is INCOMPLETE and reads as UNKNOWN,
     * never as the truncated set (F-63).
     */
    private const DELEGATIONS_MAX_PAGES = 5;

    /**
     * Fetch the set of validators this account delegates to.
     *
     * Paginated LCD walk: 500 entries a page, following `next_key` for at
     * most {@see DELEGATIONS_MAX_PAGES} pages.
     *
     * Legacy shape: collapses transport failures to []. Callers that must
     * distinguish "no delegations" from "could not check" (the delegator-
     * community gate, which fails CLOSED on UNKNOWN) use
     * {@see fetch_delegations_result} instead.
     *
     * @return array<int, array{validator_address: string, shares: string|null, amount: float|null}>
     */
    public function fetch_delegations(string $delegatorAddress, ?int $deadlineAt = null): array
    {
        return $this->fetch_delegations_result($delegatorAddress, $deadlineAt) ?? [];
    }

    /**
     * Nullable variant of {@see fetch_delegations}: preserves the
     * transport-failure signal instead of collapsing it to [].
     *
     *   - null → LCD unreachable / non-200 / unparseable, OR a 200 whose
     *            body is not a readable delegations response, OR a set
     *            that could not be read to its end (UNKNOWN — the caller
     *            must NOT read this as "no delegations").
     *   - []   → the LCD answered and the account delegates to nothing.
     *   - rows → the account's live delegation set.
     *
     * This distinction is load-bearing for ValidatorGroupGateService /
     * ValidatorGroupRevokeService: an LCD hiccup must fail-closed a join
     * (503, retry) and must NEVER trigger a revoke.
     *
     * @return array<int, array{validator_address: string, shares: string|null, amount: float|null}>|null
     */
    public function fetch_delegations_result(string $delegatorAddress, ?int $deadlineAt = null): ?array
    {
        // ⚠⚠ F-156: THE DEADLINE IS A PARAMETER AND IS NOT DEFAULTED HERE,
        // AND THAT IS THE WHOLE DESIGN.
        //
        // This walk has three callers with opposite needs. The delegator JOIN
        // gate runs inside a user's request and must be bounded. The revoke
        // sweep and wallet seeding are cron, where an incomplete answer is
        // expensive and latency is free — and note which way an unfinished
        // walk falls below: `null` = UNKNOWN, which the sweep SKIPS. A
        // deadline hardcoded here would therefore not break the sweep, it
        // would quietly stop it revoking on a slow LCD, which is worse than
        // slow because nothing would say so.
        //
        // ⚠ AN INSTANT, NOT A DURATION. Up to DELEGATIONS_MAX_PAGES pages
        // are walked here and the caller may walk them once PER WALLET, so a
        // per-call duration would multiply by both. One instant, computed by
        // the caller with the user waiting, bounds the whole thing.

        // ⚠ F-63: EVERY ANSWER HERE IS EITHER COMPLETE OR null.
        //
        // The revoke sweep removes a member on INELIGIBLE, and "no row for
        // this validator" is INELIGIBLE. So any response this cannot read
        // to its end must come back as null (UNKNOWN), never as a partial
        // or empty set: a 200 that is not a delegations response, an item
        // that cannot be read, and a set cut off at a page boundary each
        // used to read as "does not delegate" and evict the member — and,
        // being non-null, was cached for 5 minutes and written through to
        // the delegation index, wiping it.
        $rows    = [];
        $pageKey = null;

        for ($page = 0; $page < self::DELEGATIONS_MAX_PAGES; $page++) {
            $params = ['pagination.limit' => self::DELEGATIONS_PAGE_LIMIT];
            if ($pageKey !== null) {
                $params['pagination.key'] = $pageKey;
            }

            $response = $this->lcdGet(
                "/cosmos/staking/v1beta1/delegations/{$delegatorAddress}",
                $params,
                null,
                $deadlineAt
            );

            if ($response === null) {
                // Transport failure — on ANY page — preserves UNKNOWN. Rows
                // from earlier pages are not the whole set.
                return null;
            }

            $pageRows = $this->parseDelegationsPage($response);
            if ($pageRows === null) {
                \BCC\Core\Log\Logger::warning('[Cosmos Fetcher] unreadable delegations response; treating as UNKNOWN', [
                    'chain_id' => (int) ($this->chain->id ?? 0),
                    'page'     => $page,
                ]);
                return null;
            }
            foreach ($pageRows as $row) {
                $rows[] = $row;
            }

            $nextKey = $response['pagination']['next_key'] ?? null;
            if (!is_string($nextKey) || $nextKey === '') {
                // The LCD says this is the last page: the set is complete.
                return $rows;
            }
            $pageKey = $nextKey;
        }

        // Still a next_key after the cap: the set is INCOMPLETE, and an
        // incomplete set may be missing the one delegation that matters.
        \BCC\Core\Log\Logger::warning('[Cosmos Fetcher] delegations exceed the page cap; treating as UNKNOWN', [
            'chain_id'  => (int) ($this->chain->id ?? 0),
            'max_pages' => self::DELEGATIONS_MAX_PAGES,
        ]);
        return null;
    }

    /**
     * PURE-ish. Parse one `/cosmos/staking/v1beta1/delegations` page, or
     * null when it is not a readable delegations response (F-63).
     *
     * Same strictness as {@see parseCw721TokensData()}: the list key must
     * be present and a list, and an item that cannot be read voids the
     * page rather than being dropped — dropping it would undercount the
     * delegator, which the revoke sweep acts on.
     *
     * An unreadable `balance.amount` is NOT a void: the row is kept with a
     * null amount, which the eligibility service already treats as UNKNOWN
     * for that validator.
     *
     * @param array<string, mixed> $response
     * @return list<array{validator_address: string, shares: string|null, amount: float|null}>|null
     */
    private function parseDelegationsPage(array $response): ?array
    {
        if (!array_key_exists('delegation_responses', $response)) {
            return null;
        }
        $items = $response['delegation_responses'];
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }

        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_array($item['delegation'] ?? null)) {
                return null;
            }
            $validator = $item['delegation']['validator_address'] ?? null;
            if (!is_string($validator) || $validator === '') {
                return null;
            }

            $shares    = $item['delegation']['shares'] ?? null;
            $balance   = $item['balance'] ?? null;
            $rawAmount = is_array($balance) ? ($balance['amount'] ?? null) : null;

            $rows[] = [
                'validator_address' => $validator,
                'shares'            => is_string($shares) ? $shares : null,
                'amount'            => is_string($rawAmount) ? $this->tokensToDisplay($rawAmount) : null,
            ];
        }

        return $rows;
    }

    // ── NFT Collections (per-chain discovery) ─────────────────────────────

    /**
     * V1 wallet-link discovery on Cosmos: DELETED, and deliberately not
     * replaced. Always `[]`, and never a transport call.
     *
     * ── WHAT THIS USED TO DO ────────────────────────────────────────────
     * It sent `$walletAddress` — in the URL path — to the Stargaze
     * marketplace indexer, which Stargaze does not publish as a supported
     * integration. (The hostname is deliberately not repeated here: a
     * second written copy of an endpoint is a second way to reach it, and
     * `StargazeCallerInventoryTest` pins that there is none.) Three
     * callers reached it: the wallet-verify seed, the
     * four-hourly `bcc_refresh_collections` cron, and a job that an
     * ANONYMOUS creator-gallery GET could schedule. A stranger loading a
     * public page could therefore put a member's Cosmos address on an
     * undocumented third party's wire, with WordPress's default
     * user-agent naming this site alongside it.
     *
     * ── WHY NOTHING REPLACES IT ─────────────────────────────────────────
     * wasmd has no owner→contracts index, so "every collection this
     * wallet holds" is not a question the Hub LCD can answer. That gap is
     * exactly what the marketplace dependency was papering over, and
     * inventing a substitute (a longer cache, a cron, a queue) would keep
     * the disclosure and only change when it happens. Unknown stays
     * unknown.
     *
     * ⚠ Ownership of a KNOWN contract is unaffected and still provable
     * on-chain: {@see count_holdings()} and {@see list_holdings()} walk
     * `tokens{owner}` against VERIFIED collections over the LCD. That is
     * what the holder gate and the stance panel read, and no marketplace
     * is involved in either.
     *
     * The capability is withdrawn in {@see supports_feature()}, so the
     * three callers skip Cosmos before a fetcher is even constructed.
     * This empty return is the second line of defence, not the only one.
     *
     * @return array<int, array<string, mixed>> Always empty on Cosmos.
     */
    public function fetch_collections(string $walletAddress, int $chainId = 0): array
    {
        return [];
    }

    /**
     * Per-chain dispatcher for "top NFT collections" discovery.
     *
     * Each Cosmos chain needs its own data source — there is no Cosmos-wide
     * marketplace indexer covering all chains.
     *
     *   - Injective keeps on-chain enumeration of the Talis Collection
     *     Whitelist contract (no API key, no third-party dependency —
     *     DappRadar shut down in November 2025). A curated whitelist is
     *     higher-signal than raw code-ID enumeration, so it wins here.
     *   - Every other Cosmos chain returns NOTHING from this method.
     *     CW-721 discovery for those chains is owned end-to-end by
     *     {@see \BCC\Trust\Onchain\Workers\CosmwasmDiscoveryWorker},
     *     which is scheduled, budgeted and fail-CLOSED-gated.
     *
     * WHY THE DEFAULT BRANCH IS EMPTY, AND WHY THAT IS THE POINT. This
     * method is reachable from the ChainsPage admin button and from the
     * generic `ChainRefreshService` sweep — both REQUEST paths. The
     * locked decision is that no discovery work is request-triggered: no
     * activation backfill, no migration backfill, no admin click that
     * quietly starts tens of thousands of LCD calls. It is also what
     * keeps a SECOND discovery system from growing back here; rows reach
     * `wp_bcc_onchain_collections` from exactly one place, the worker's
     * emit pass, which is the only place the deny rule and the
     * anti-clobber filter are guaranteed to run.
     *
     * History: Stargaze had a Constellations-GraphQL discovery path here
     * until the 2026 Stargaze → Cosmos Hub migration killed the public API
     * (indexer access went partner-only). The migrated collections are all
     * still on-chain — they were re-instantiated from a handful of CW-721
     * code IDs — so `/cosmwasm/wasm/v1/code/{id}/contracts` replaces the
     * lost indexer without any third party. That enumeration still
     * happens; it just happens in the worker now.
     *
     * @param int $limit Max collections to return.
     * @return array<int, array<string, mixed>> Normalized rows for CollectionRepository::bulkUpsert().
     */
    public function fetch_top_collections(int $limit = 100): array
    {
        $slug = (string) ($this->chain->slug ?? '');

        switch ($slug) {
            case 'injective':
                return $this->fetchTopCollectionsInjectiveViaTalisWhitelist($limit);
            default:
                return [];
        }
    }

    /**
     * Injective top NFT collections via on-chain enumeration of the Talis
     * Collection Whitelist contract.
     *
     * Talis Protocol's whitelist contract (inj1s6areevunx3u32gnn5dpnxg40tpuf8hzurpvka,
     * label "Talis Whitelist", code_id 1099) returns the list of every approved
     * Talis NFT contract on Injective via the `{whitelist: {limit, start_after}}`
     * smart query. Returns up to 30 entries per page (server-side cap). We walk
     * the list up to BCC_TALIS_WHITELIST_PAGE_CAP pages per cron cycle (default
     * 20 pages = 600 contracts) and enrich each address with `contract_info`
     * for the collection name. No API key needed; reuses the existing
     * `wasmSmartQuery` helper and `fetchContractInfo` (cached) so per-address
     * costs are bounded across cycles.
     *
     * The whitelist exposes NO ranking / volume / holder-count signal — entries
     * are sorted lexicographically by contract address. New rows land with
     * `is_verified=0`; the existing VerifyCollectionsPage admin gate handles
     * curation (this is the posture DappRadar would have served before its
     * November 2025 shutdown).
     *
     * Override the contract address via BCC_TALIS_WHITELIST_CONTRACT and the
     * page cap via BCC_TALIS_WHITELIST_PAGE_CAP.
     *
     * @param int $limit Max collections to return (caller-side cap, applied
     *                   after the page walk).
     * @return array<int, array<string, mixed>>
     */
    private function fetchTopCollectionsInjectiveViaTalisWhitelist(int $limit): array
    {
        $chainId = (int) $this->chain->id;

        $whitelistContract = defined('BCC_TALIS_WHITELIST_CONTRACT')
            ? (string) BCC_TALIS_WHITELIST_CONTRACT
            : 'inj1s6areevunx3u32gnn5dpnxg40tpuf8hzurpvka';
        $pageCap = defined('BCC_TALIS_WHITELIST_PAGE_CAP')
            ? max(1, (int) BCC_TALIS_WHITELIST_PAGE_CAP)
            : 20;
        $pageSize = 30;

        $contracts = [];
        $cursor    = null;

        for ($page = 0; $page < $pageCap; $page++) {
            $params = ['limit' => $pageSize];
            if ($cursor !== null) {
                $params['start_after'] = $cursor;
            }

            $resp = $this->wasmSmartQuery($whitelistContract, ['whitelist' => $params]);
            if (!is_array($resp)) {
                \BCC\Core\Log\Logger::warning(
                    '[Cosmos Fetcher] Talis whitelist query failed at page ' . $page
                );
                break;
            }

            $batch = $resp['whitelist'] ?? [];
            if (!is_array($batch) || $batch === []) {
                break;
            }

            foreach ($batch as $addr) {
                if (is_string($addr) && $addr !== '') {
                    $contracts[] = $addr;
                }
            }

            if (count($batch) < $pageSize) {
                break;
            }

            $last = end($batch);
            if (!is_string($last) || $last === '') {
                break;
            }
            $cursor = $last;
        }

        if ($contracts === []) {
            return [];
        }

        $contracts = array_slice($contracts, 0, max(1, $limit));

        $collections = [];
        foreach ($contracts as $contract) {
            $info = $this->fetchContractInfo($contract);
            if ($info === null) {
                continue;
            }
            $name = $info['name'] ?? null;
            $collections[] = [
                'contract_address'   => $contract,
                'chain_id'           => $chainId,
                'collection_name'    => is_string($name) ? $name : null,
                'token_standard'     => 'CW-721',
                'total_supply'       => null,
                'floor_price'        => null,
                'floor_currency'     => null,
                'unique_holders'     => null,
                'total_volume'       => null,
                'listed_percentage'  => null,
                'royalty_percentage' => null,
                'metadata_storage'   => null,
                'image_url'          => null,
            ];
        }

        return $collections;
    }

    // ── CW-721 discovery: REMOVED ────────────────────────────────────────
    //
    // This fetcher used to carry the wire primitives for chain-wide CW-721
    // enumeration — `listCodeFamilies()`, `listContractsForCodeId()`,
    // `fetchContractCodeId()`, their three page parsers, the code-ID parser
    // and the wasm contract path helper. S8 deleted all eight, along with the
    // worker, gate, services and repositories that drove them, and
    // `CW721_PAGE_SIZE` with them.
    //
    // Two long docblocks stood here recording the history of the 2026-08
    // retirement of an EARLIER closed-loop mechanism (the BCC_CW721_* env
    // vars, an option-backed page cursor, a 7-day code-ID transient) and of
    // how discovery then moved to the worker. Both described code that no
    // longer exists in any form, so they are gone too. The narrative belongs
    // in docs/cosmwasm-discovery.md, which S10 converts to a retirement note.
    //
    // ⚠ WHAT SURVIVES HERE IS NOT DISCOVERY. `probeCw721()`,
    // `chainHasNoWasmFor()`, `numTokensCountFor()`, `fetchContractInfo()`,
    // `testCw721ContractInfo()`, `fetchTokenMetadata()` and `cw721OwnerOf()`
    // are the bounded, operator-initiated primitives behind targeted
    // validation (CosmosContractProbe), the piece endpoint
    // (NftPieceViewModelBuilder) and holdings — one submitted contract at a
    // time, never chain-wide. They are retained deliberately.
    /**
     * Run the CW-721 probe set against one contract.
     *
     * Order is chosen so the cheapest DECISIVE signal comes first:
     * `num_tokens` is what separates a real CW-721 from a minter/factory
     * (see {@see \BCC\Trust\Onchain\Services\CosmwasmClassifier} for the
     * full justification), then the two collection-info variants - the
     * classic `contract_info` and the cw721-v0.19+/SG721
     * `get_collection_info_and_extension`.
     *
     * The second info variant is SKIPPED when the first already
     * succeeded: it would answer the same question at the cost of an
     * extra round trip, and the budget is per-invocation.
     *
     * Both are skipped when the first query is answered with "no such
     * contract": there is nobody to ask.
     *
     * No verdict is formed here - this returns raw evidence and the
     * classifier decides. Keeping the two apart is what lets the
     * decision rules be unit-tested with zero transport.
     *
     * @return list<array{probe: string, ok: bool, kind: string, excerpt: string}>
     */
    public function probeCw721(string $contract): array
    {
        if ($contract === '') {
            return [];
        }

        $outcomes = [];

        $numTokens   = $this->wasmSmartQueryResult($contract, ['num_tokens' => new \stdClass()]);
        $numTokensOk = $numTokens['ok'] && self::hasNumTokensCount($numTokens['data']);

        // Reset per invocation: one instance validates several contracts, and
        // a stale true would attribute one chain's 501 to the next address.
        $this->chainHasNoWasm[$contract] = self::saysChainHasNoWasm($numTokens);

        // ⚠ CAPTURED HERE, NOT RE-QUERIED. Manual intake wants the supply, and
        // this is the only place the count is in hand. Reading it again from a
        // second `num_tokens` query would double the cost of every validation
        // for a number we already have. The probe OUTCOME shape is deliberately
        // unchanged — CosmwasmClassifier's ProbeOutcome type is depended on by
        // the frozen scanner, so the count rides beside it, not inside it.
        $this->numTokensCounts[$contract] = $numTokensOk
            ? self::readNumTokensCount($numTokens['data'])
            : null;

        $outcomes[]  = [
            'probe'   => \BCC\Trust\Onchain\Services\CosmwasmClassifier::PROBE_NUM_TOKENS,
            'ok'      => $numTokensOk,
            'kind'    => self::probeKind($numTokens['ok'], $numTokensOk, $numTokens['error_kind']),
            'excerpt' => $numTokens['message_excerpt'],
        ];
        if ($numTokens['error_kind'] === \BCC\Trust\Onchain\Services\CosmwasmClassifier::KIND_NO_CONTRACT) {
            return $outcomes;
        }

        $info       = $this->wasmSmartQueryResult($contract, ['contract_info' => new \stdClass()]);
        $infoOk     = $info['ok'] && self::hasCollectionName($info['data']);
        $this->chainHasNoWasm[$contract] = $this->chainHasNoWasm[$contract] || self::saysChainHasNoWasm($info);
        $outcomes[] = [
            'probe'   => \BCC\Trust\Onchain\Services\CosmwasmClassifier::PROBE_CONTRACT_INFO,
            'ok'      => $infoOk,
            'kind'    => self::probeKind($info['ok'], $infoOk, $info['error_kind']),
            'excerpt' => $info['message_excerpt'],
        ];

        if (!$infoOk) {
            $modern     = $this->wasmSmartQueryResult(
                $contract,
                ['get_collection_info_and_extension' => new \stdClass()]
            );
            $modernOk   = $modern['ok'] && self::hasCollectionName($modern['data']);
            $this->chainHasNoWasm[$contract] = $this->chainHasNoWasm[$contract] || self::saysChainHasNoWasm($modern);
            $outcomes[] = [
                'probe'   => \BCC\Trust\Onchain\Services\CosmwasmClassifier::PROBE_COLLECTION_INFO,
                'ok'      => $modernOk,
                'kind'    => self::probeKind($modern['ok'], $modernOk, $modern['error_kind']),
                'excerpt' => $modern['message_excerpt'],
            ];
        }

        return $outcomes;
    }

    /**
     * PURE. Reconcile "the query returned 200" with "the payload was the
     * documented shape".
     *
     * A 200 carrying an unreadable body is MALFORMED, not evidence that
     * the contract implements the query - and, critically, not evidence
     * that it does not. Malformed is non-decisive, so it retries.
     */
    /**
     * PURE. Did this result come back as HTTP 501 — "this chain has no wasm
     * module"?
     *
     * Deliberately NOT delegated to the scanner's
     * `CosmwasmDiscoveryService::isUnsupportedChainError()`, which tests the
     * same status: targeted validation must not acquire a dependency on a
     * class that is being removed. Two call sites, one fact, and the
     * scanner's copy goes away with it.
     *
     * @param array{ok: bool, data: array<string, mixed>|null, http_code: int, error_kind: string, message_excerpt: string} $result
     */
    private static function saysChainHasNoWasm(array $result): bool
    {
        return (int) $result['http_code'] === 501;
    }
    private static function probeKind(bool $transportOk, bool $payloadOk, string $errorKind): string
    {
        if ($payloadOk) {
            return \BCC\Trust\Onchain\Services\CosmwasmClassifier::KIND_NONE;
        }
        if ($transportOk) {
            return \BCC\Trust\Onchain\Services\CosmwasmClassifier::KIND_MALFORMED;
        }

        return $errorKind;
    }

    /**
     * The `num_tokens` count observed during the last {@see probeCw721()} run
     * for this contract, or null when the probe did not answer with one.
     *
     * ⚠ Keyed by contract, because one fetcher instance validates several
     * addresses in a session and a shared scalar would hand contract B the
     * supply of contract A. Absence of a key means "never probed", which reads
     * the same as "no count" to a caller and is equally safe: both leave
     * `total_supply` UNKNOWN rather than writing a wrong number.
     */
    /**
     * Did the CHAIN report no wasm module while probing this contract?
     *
     * `false` when the last {@see probeCw721()} run saw no 501, and also when
     * no run has happened — "we have not observed it" is not "it is absent",
     * and the caller treats both as "keep reasoning from the outcomes".
     */
    public function chainHasNoWasmFor(string $contract): bool
    {
        return $this->chainHasNoWasm[$contract] ?? false;
    }
    public function numTokensCountFor(string $contract): ?int
    {
        return $this->numTokensCounts[$contract] ?? null;
    }

    /**
     * PURE. Extract the count from a `num_tokens` payload.
     *
     * Only ever called after {@see hasNumTokensCount()} has confirmed the
     * shape, so the cast is safe. A negative or absurd value cannot arise from
     * that guard (it admits ints and digit-strings only).
     *
     * @param array<string, mixed>|null $data
     */
    private static function readNumTokensCount(?array $data): ?int
    {
        if (!self::hasNumTokensCount($data)) {
            return null;
        }
        $count = $data['count'] ?? null;

        return is_int($count) ? $count : (int) $count;
    }

    /**
     * PURE. Does a `num_tokens` payload actually carry a count?
     *
     * `{"count": 9995}` is the documented shape (verified live against an
     * SG721 collection). A 200 with anything else is malformed, NOT
     * evidence that the contract implements the query.
     *
     * @param array<string, mixed>|null $data
     */
    private static function hasNumTokensCount(?array $data): bool
    {
        if ($data === null) {
            return false;
        }
        $count = $data['count'] ?? null;

        return is_int($count) || (is_string($count) && $count !== '' && ctype_digit($count));
    }

    /**
     * PURE. Does a collection-info payload carry a usable name?
     *
     * Both the classic `contract_info` and the modern
     * `get_collection_info_and_extension` envelopes carry a top-level
     * `name`, which is why one predicate covers both.
     *
     * @param array<string, mixed>|null $data
     */
    private static function hasCollectionName(?array $data): bool
    {
        if ($data === null) {
            return false;
        }
        $name = $data['name'] ?? null;

        return is_string($name) && $name !== '';
    }


    // ── Internal Helpers ─────────────────────────────────────────────────────

    /**
     * @param array<string, string|int> $params
     * @return array<string, mixed>|null
     */
    private function lcdGet(
        string $path,
        array $params = [],
        ?ProviderOutcomeReceipt $outcome = null,
        ?int $deadlineAt = null
    ): ?array {
        $result = $this->lcdGetResult($path, $params, false, $outcome, false, $deadlineAt);

        return $result['ok'] ? $result['data'] : null;
    }

    /**
     * STRUCTURED LCD GET — the discrimination seam.
     *
     * WHY THIS EXISTS. {@see lcdGet()} folds every failure into `null`,
     * and so does {@see wasmSmartQuery()}. That is fine for the read
     * paths that only ask "did I get data?", and both keep that
     * signature and that behaviour for their existing callers. It is
     * NOT fine for classification: `temporarily_unreachable` must be
     * distinguishable from `not_cw721`, because `not_cw721` is terminal
     * and never routinely revisited — so a folded node hiccup would
     * permanently settle a live CW-721 family as "not an NFT".
     *
     * The HTTP status cannot make that distinction: wasmd returns BOTH
     * "your query variant does not exist on this contract" and "my VM
     * cache blew up" as a non-200 carrying the same envelope shape,
     * `{"code":3,"message":"…"}`. The MESSAGE is where they differ, so
     * this method extracts it, hands it to
     * {@see \BCC\Trust\Onchain\Services\CosmwasmClassifier::errorKindFromMessage()}
     * and returns the verdict alongside a BOUNDED, SANITIZED excerpt.
     *
     * What is returned is deliberately small: an ok flag, the decoded
     * payload on success, the http code, an error KIND, and a ≤255-char
     * sanitized excerpt. THE RAW BODY IS NEVER RETURNED AND NEVER
     * STORED — an LCD can answer with megabytes, and evidence columns
     * are 255 chars.
     *
     * `$contract` is the address a contract question goes to. With it, "no
     * such contract" about exactly that address is an ANSWER: no retry and no
     * breaker charge, whatever the question was. See
     * {@see \BCC\Trust\Onchain\Services\CosmwasmClassifier::isNoContractAt()}.
     *
     * `$absentText` holds the chain's words for "there is none". A 404 that
     * carries them is an answer: `ok` with no data and `http_code` 404. Any
     * other 404 (an unknown route, a proxy's page) stays a failure.
     *
     * @param array<string, string|int> $params
     * @return array{ok: bool, data: array<string, mixed>|null, http_code: int, error_kind: string, message_excerpt: string}
     */
    private function lcdGetResult(
        string $path,
        array $params = [],
        bool $smartQuery = false,
        ?ProviderOutcomeReceipt $outcome = null,
        bool $contractRefusalIsAnswer = false,
        ?int $deadlineAt = null,
        ?int $maxRetries = null,
        string $contract = '',
        ?string $absentText = null
    ): array {
        $classifier = \BCC\Trust\Onchain\Services\CosmwasmClassifier::class;
        $chainId    = (int) ($this->chain->id ?? 0);

        if ($this->endpoint_refusal === self::NETWORK_STOPPED) {
            $this->noteStoppedNetwork();

            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 0,
                'error_kind'      => $classifier::KIND_TRANSPORT,
                'message_excerpt' => self::NETWORK_STOPPED,
            ];
        }

        // ⚠ FAIL CLOSED ON A MISSING OR UNAPPROVED ENDPOINT. Reported as a
        // transport-class failure with no request made, so nothing is
        // contacted and nothing is blamed on a provider. The reason comes
        // from {@see refusalFor()} so this path and {@see lcdGetBatch()}
        // refuse on exactly the same rule.
        if ($this->endpoint_refusal !== null) {
            \BCC\Core\Log\Logger::error(
                '[Cosmos Fetcher] ' . $this->endpoint_refusal . ' (chain ' . $chainId . '); refusing ' . LogText::clean($path)
            );

            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 0,
                'error_kind'      => $classifier::KIND_TRANSPORT,
                'message_excerpt' => $this->endpoint_refusal,
            ];
        }

        $url = $this->rest_url . $path;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $retryOptions = [
            'label'       => 'Cosmos LCD ' . $path,
            'chain_id'    => $chainId,
            // So a breaker charge records WHICH endpoint earned it, and the
            // next provider is never described by the last one's failures.
            'endpoint_fp' => $this->endpoint_fp,
            // Write-only: whatever the transport settles for THIS request, so a
            // caller judging an empty result cannot charge the same failure twice.
            'outcome'     => $outcome,
        ];

        // ⚠ F-156: an ABSOLUTE instant, supplied by whichever caller has a
        // user waiting on it, and SHARED by every call that caller makes.
        // Absent (the default, and every background caller) = no deadline,
        // which is today's behaviour exactly. Set here rather than inside
        // this class because the same LCD methods serve the revoke sweep and
        // wallet seeding, where completing the walk matters more than latency
        // — see fetch_delegations_result().
        if ($deadlineAt !== null) {
            $retryOptions['deadline_at'] = $deadlineAt;
        }

        // A caller that can live without the answer (the delegator count) asks
        // for fewer retries; absent = the transport's default, exactly as before.
        if ($maxRetries !== null) {
            $retryOptions['max_retries'] = $maxRetries;
        }

        // ONLY smart queries may reinterpret a 5xx. A code listing or a
        // contract listing that 500s really is a node problem, and must
        // keep its retries and its breaker protection — see the parameter
        // docs on {@see ApiRetry::request()}.
        if ($contract !== '') {
            $retryOptions['application_error'] = static fn(string $body, int $code): bool
                => $classifier::isNoContractAt(self::extractLcdErrorMessage($body), $contract)
                    || ($smartQuery && self::isSmartQueryApplicationError($body, $code))
                    // Token-level reads driven by caller-supplied ids (the NFT-piece
                    // route): a contract refusing an unknown or invalid token_id is
                    // an answer, not a node fault. See CosmwasmClassifier::isContractRefusal.
                    || ($contractRefusalIsAnswer
                        && $classifier::isContractRefusal(self::extractLcdErrorMessage($body)));
        }

        $response = ApiRetry::get($url, [
            'timeout' => $this->timeout,
            'headers' => ['Accept' => 'application/json'],
        ], $retryOptions);

        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            \BCC\Core\Log\Logger::error('[Cosmos Fetcher] LCD error for ' . LogText::clean($path) . ': ' . $message);

            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 0,
                'error_kind'      => $classifier::KIND_TRANSPORT,
                'message_excerpt' => $classifier::sanitizeExcerpt($message),
            ];
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code !== 200) {
            $message = self::extractLcdErrorMessage($body);

            if ($code === 404 && $absentText !== null && str_contains($message, $absentText)) {
                return [
                    'ok'              => true,
                    'data'            => null,
                    'http_code'       => 404,
                    'error_kind'      => $classifier::KIND_NONE,
                    'message_excerpt' => '',
                ];
            }

            \BCC\Core\Log\Logger::error('[Cosmos Fetcher] LCD ' . $code . ' for ' . LogText::clean($path));

            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => (int) $code,
                'error_kind'      => $classifier::isNoContractAt($message, $contract)
                    ? $classifier::KIND_NO_CONTRACT
                    : $classifier::errorKindFromMessage($message, (int) $code),
                'message_excerpt' => $classifier::sanitizeExcerpt($message),
            ];
        }

        // API call tracking is handled by ApiRetry::request() for all fetchers.

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 200,
                'error_kind'      => $classifier::KIND_MALFORMED,
                'message_excerpt' => 'unparseable JSON body',
            ];
        }

        return [
            'ok'              => true,
            'data'            => $data,
            'http_code'       => 200,
            'error_kind'      => $classifier::KIND_NONE,
            'message_excerpt' => '',
        ];
    }

    /**
     * PURE. Pull the `message` field out of a wasmd error envelope.
     *
     * wasmd errors arrive as `{"code":3,"message":"…","details":[]}`.
     * We read ONLY `message` — matching on the whole body would drag in
     * `details` and any node-specific wrapper, and the whole point is a
     * narrow, prefix-shaped signal. A body that is not that envelope
     * falls back to a bounded slice so the operator still sees
     * something, and {@see \BCC\Trust\Onchain\Services\CosmwasmClassifier}
     * will simply not match any token on it.
     */
    /**
     * PURE. Is this 5xx the CONTRACT's answer rather than the node's failure?
     *
     * Supplied to {@see ApiRetry::request()} by the smart-query path ONLY.
     * Returning TRUE means "do not retry, do not blame the chain" — so this
     * must say TRUE **only** on evidence that the query reached a working
     * contract which then refused the variant.
     *
     * ── IT DELEGATES; IT DOES NOT DECIDE ────────────────────────────────
     * The decision is {@see CosmwasmClassifier::errorKindFromMessage()},
     * which already owns this vocabulary and already checks its
     * NODE_ERROR_TOKENS list FIRST. That ordering is what makes this safe:
     *   - `rpc error`, `Querier system error`, `panicked`, `out of gas`,
     *     `Error calling the VM`, `connection refused` → KIND_NODE_ERROR
     *     → FALSE → full retry + breaker, unchanged.
     *   - `Error parsing into type` / `unknown variant` / `expected one of`
     *     → KIND_QUERY_UNSUPPORTED → TRUE.
     *   - an empty or unrecognised body falls through to the `>= 500`
     *     branch → KIND_NODE_ERROR → FALSE.
     *
     * FAILING CLOSED IS THE DEFAULT DIRECTION: anything this cannot
     * positively recognise as a contract answer keeps today's protection.
     */
    private static function isSmartQueryApplicationError(string $body, int $code): bool
    {
        $message = self::extractLcdErrorMessage($body);
        if (trim($message) === '') {
            return false;
        }

        return \BCC\Trust\Onchain\Services\CosmwasmClassifier::errorKindFromMessage($message, $code)
            === \BCC\Trust\Onchain\Services\CosmwasmClassifier::KIND_QUERY_UNSUPPORTED;
    }

    private static function extractLcdErrorMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $message = $decoded['message'] ?? ($decoded['error'] ?? null);
            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        return substr($body, 0, 512);
    }

    /**
     * STRUCTURED CosmWasm smart query — the classification-facing twin of
     * {@see wasmSmartQuery()}.
     *
     * Same wire format and same `data`-envelope unwrapping; the ONLY
     * difference is that a failure keeps its shape instead of collapsing
     * to null. {@see wasmSmartQuery()} is untouched so every existing
     * caller (holdings, gates, piece metadata, the admin probe) keeps its
     * current fail-open behaviour.
     *
     * @param array<string, mixed> $queryArr
     * @return array{ok: bool, data: array<string, mixed>|null, http_code: int, error_kind: string, message_excerpt: string}
     */
    private function wasmSmartQueryResult(string $contractAddress, array $queryArr): array
    {
        $classifier = \BCC\Trust\Onchain\Services\CosmwasmClassifier::class;

        $path = self::wasmSmartQueryPath($contractAddress, $queryArr);
        if ($path === null) {
            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 0,
                'error_kind'      => $classifier::KIND_NOT_FOUND,
                'message_excerpt' => 'unencodable smart query',
            ];
        }

        // THE ONLY CALL SITE THAT PASSES `$smartQuery`. A 5xx here may be the
        // contract refusing the query variant, which is decisive evidence
        // rather than a node fault; every other LCD path keeps the strict
        // treatment. See {@see isSmartQueryApplicationError()}.
        $result = $this->lcdGetResult($path, [], true, null, false, null, null, $contractAddress);
        if (!$result['ok']) {
            return $result;
        }

        $data = $result['data'];
        if ($data === null || !isset($data['data']) || !is_array($data['data'])) {
            return [
                'ok'              => false,
                'data'            => null,
                'http_code'       => 200,
                'error_kind'      => $classifier::KIND_MALFORMED,
                'message_excerpt' => 'smart query returned no data envelope',
            ];
        }

        return [
            'ok'              => true,
            'data'            => $data['data'],
            'http_code'       => 200,
            'error_kind'      => $classifier::KIND_NONE,
            'message_excerpt' => '',
        ];
    }

    /** Batch timeout for the parallel discovery wave — some LCD queries are
     * slow, so we run well above the primitive's 3s default but under its
     * 30s hard cap. Kept as a constant so the tuning is one grep away. */
    private const BATCH_LCD_TIMEOUT = 10;

    /** How many of a batch are asked at once: the wave of
     * {@see \BCC\Core\Http\SafeHttpClient::getBatchSameHost()}. Only used to
     * share a deadline between the waves. */
    private const BATCH_WAVE_SIZE = 12;

    /**
     * Concurrent same-host LCD GET for N paths on THIS chain.
     *
     * Given N LCD paths (leading-slash, e.g. from {@see cw721TokensPath}),
     * builds the full same-host URLs (`$this->rest_url . $path`) and fetches
     * them concurrently via {@see ApiRetry::getBatchSameHost} (which wraps
     * the curl_multi primitive + per-chain CircuitBreaker). Returns an
     * index-aligned array of decoded `array|null` with the SAME null
     * semantics as {@see lcdGet}: a non-200, a transport WP_Error, or an
     * unparseable body all decode to null for THAT index only. A per-URL
     * mix of 200s and 404s is normal (some contracts 404 a `tokens` query);
     * the breaker treats the batch as a host success as long as the host
     * answered at all.
     *
     * @param list<string> $paths leading-slash LCD paths, all on this chain's host
     * @param array<int, true> $refused set to the indexes whose null is the
     *        contract's own refusal ({@see isContractAnswer()}), not an unread one
     * @param-out array<int, true> $refused
     * @param int|null $deadlineAt the instant the whole batch has to end by; the
     *        waves share the time that is left. When a wave would get less than a
     *        fair attempt needs, nothing is asked: a node is not to be blamed
     *        (breaker) for a limit of ours.
     * @return array<int, array<string, mixed>|null> index-aligned with $paths
     */
    private function lcdGetBatch(array $paths, array &$refused = [], ?int $deadlineAt = null): array
    {
        $refused = [];
        if ($paths === []) {
            return [];
        }

        $chainId = (int) ($this->chain->id ?? 0);

        if ($this->endpoint_refusal === self::NETWORK_STOPPED) {
            $this->noteStoppedNetwork();

            return array_fill(0, count($paths), null);
        }

        // ⚠ THE SAME FAIL-CLOSED RULE AS THE SINGLE PATH, AND FOR A SHARPER
        // REASON. Without this, `'' . $path` produced hostless URLs that
        // `SafeHttpClient` rejects one by one — so nothing was contacted, but
        // {@see ApiRetry::getBatchSameHost()} saw EVERY index fail, read that
        // as a host-level transport fault and charged the breaker
        // (TRANSPORT / BATCH_REQUEST) for our own misconfiguration. Worse, it
        // asks `isOpen()` first, which CLAIMS the half-open probe — so a
        // misconfigured chain could consume the recovery attempt of a healthy
        // one. Refusing here happens BEFORE any of that: no request, no
        // retry, no breaker charge, no probe consumed, and no fake success.
        //
        // The return is the shape every caller already handles: one null per
        // requested path, identical to a decoded failure. Callers must treat
        // null as UNKNOWN, never as "none" — see the completeness signal in
        // {@see discoverFirstPages()} and {@see list_holdings()}.
        if ($this->endpoint_refusal !== null) {
            \BCC\Core\Log\Logger::error(
                '[Cosmos Fetcher] ' . $this->endpoint_refusal . ' (chain ' . $chainId
                . '); refusing a batch of ' . count($paths) . ' paths'
            );

            return array_fill(0, count($paths), null);
        }

        $timeout = self::BATCH_LCD_TIMEOUT;
        if ($deadlineAt !== null) {
            $perWave = intdiv($deadlineAt - time(), (int) ceil(count($paths) / self::BATCH_WAVE_SIZE));
            if ($perWave < ApiRetry::MIN_ATTEMPT_BUDGET) {
                return array_fill(0, count($paths), null);
            }
            $timeout = min($timeout, $perWave);
        }

        $urls = [];
        foreach ($paths as $path) {
            $urls[] = $this->rest_url . $path;
        }

        $responses = ApiRetry::getBatchSameHost(
            $urls,
            [
                'timeout' => $timeout,
                'headers' => ['Accept' => 'application/json'],
            ],
            [
                'label'       => 'Cosmos LCD batch',
                'chain_id'    => $chainId,
                'endpoint_fp' => $this->endpoint_fp,
            ]
        );

        $out = [];
        foreach (array_keys($urls) as $i) {
            $res = $responses[$i] ?? null;
            $out[$i] = $this->decodeBatchEntry($res);
            if (is_array($res) && self::isContractAnswer($res['body'], $res['code'])) {
                $refused[$i] = true;
            }
        }
        return $out;
    }

    /**
     * PURE. Did the CONTRACT refuse this smart query, rather than the node or
     * a gateway fail to run it? Only on positive evidence: the two statuses the
     * wasm module answers with, its JSON error envelope, and a message the
     * classifier knows. Not {@see extractLcdErrorMessage()}: that falls back to
     * the raw body, and an error page is a failed read whatever words it holds.
     */
    private static function isContractAnswer(string $body, int $code): bool
    {
        $envelope = in_array($code, [400, 500], true) ? json_decode($body, true) : null;
        $message  = is_array($envelope) ? ($envelope['message'] ?? $envelope['error'] ?? null) : null;
        if (!is_string($message)) {
            return false;
        }

        $classifier = \BCC\Trust\Onchain\Services\CosmwasmClassifier::class;

        return $classifier::errorKindFromMessage($message, $code) === $classifier::KIND_QUERY_UNSUPPORTED
            || $classifier::isContractRefusal($message);
    }

    /**
     * Decode one {@see ApiRetry::getBatchSameHost} entry into the same
     * shape {@see lcdGet} returns: null on WP_Error / non-200 / unparseable,
     * otherwise the decoded array.
     *
     * @param array{code: int, body: string}|\WP_Error|null $entry
     * @return array<string, mixed>|null
     */
    private function decodeBatchEntry($entry): ?array
    {
        // A success entry is array{code,body}; a failure is a \WP_Error
        // object (SSRF block / transport / breaker-open) or null (missing).
        if (!is_array($entry)) {
            return null;
        }

        $code = (int) ($entry['code'] ?? 0);
        if ($code !== 200) {
            return null;
        }

        $data = json_decode((string) ($entry['body'] ?? ''), true);
        return is_array($data) ? $data : null;
    }

    private function tokensToDisplay(string $amount): float
    {
        // Bigint-safe divide: string amounts can exceed PHP float precision (2^53)
        // for 18-decimal Cosmos chains. Use BCMath when available so the divide
        // happens on the raw string BEFORE the final float cast, preserving as
        // many significant digits as PHP's float can hold.
        if (function_exists('bcdiv') && preg_match('/^-?\d+$/', $amount) === 1) {
            $divisor = bcpow('10', (string) (int) $this->decimals);
            $display = bcdiv($amount, $divisor, 6);
            return (float) $display;
        }
        return round((float) $amount / pow(10, $this->decimals), 6);
    }

    /**
     * Resolve the validator OPERATOR address for this chain.
     *
     * Two different kinds of input reach this method and they must not be
     * treated alike:
     *
     *  - an OPERATOR address, read from `onchain_validators.operator_address`
     *    (EnrichmentScheduler::enrich). Already canonical, because the chain's
     *    own validator list is where it came from. Return it untouched.
     *  - an ACCOUNT address, the user's wallet (WalletSeedService), used to ask
     *    "is this wallet a validator operator?". This one genuinely has to be
     *    re-encoded under the operator HRP.
     *
     * ⚠⚠⚠ RE-ENCODING IS NOT STRING SUBSTITUTION. A bech32 checksum covers
     * the HRP, so swapping the prefix in place leaves a checksum that no longer
     * validates. Doing exactly that produced 1,241 production
     * `LCD 500 ... decoding bech32 failed: invalid checksum` errors against
     * Crypto.org between 2026-10-24 and 2026-11-03 -- 81% of all production
     * errors -- each retried four times, each charging the chain's circuit
     * breaker, which then skipped that chain's indexing 61 times and so withheld
     * its validator pages. Decode and re-encode through bcc-core's strict
     * Crypto\Bech32, which verifies the checksum, case, length and padding
     * coming in and recomputes the checksum going out.
     *
     * ⚠⚠⚠ THE OPERATOR HRP IS NOT ALWAYS `<bech32_prefix>valoper`, AND IT IS
     * NOT DERIVABLE FROM ANY CONFIGURATION WE HOLD. Crypto.org Chain stores
     * `bech32_prefix = 'cro'` but its operator HRP is `crocncl`, and the Cosmos
     * chain-registry publishes no `bech32_config` for that chain, so the
     * convention gives the WRONG answer and no lookup table of ours can say
     * otherwise. Only the chain itself can: the addresses its own validator list
     * returns. That is why an address whose HRP is not this chain's ACCOUNT
     * prefix is returned UNCHANGED -- the caller is already holding the chain's
     * own spelling, and overwriting it with a guess is what broke this.
     *
     * ⚠ KNOWN LIMITATION, stated rather than papered over: for a chain whose
     * operator HRP does not follow the convention, converting an ACCOUNT address
     * still yields the conventional spelling and so will not resolve. It now
     * fails CLEANLY -- a checksum-valid address the chain simply does not know,
     * i.e. one 404 -- instead of malformed, which cost four retries and a breaker
     * charge. Closing it properly needs a per-chain operator HRP, which is a
     * schema change and is deliberately out of scope here.
     *
     * @param string $address Operator address, or the wallet's account address.
     */
    private function ensureValoperPrefix(string $address): string
    {
        // Fast path: already a conventional operator address. Deliberately ahead
        // of any decoding, so per-validator enrichment on standard chains behaves
        // byte-for-byte as before and pays nothing for this fix. Safe as a
        // substring test because 'valoper' cannot occur inside a bech32 data
        // part -- the charset excludes 'o'.
        if (strpos($address, 'valoper') !== false) {
            return $address;
        }

        $bech32Prefix = $this->chain->bech32_prefix ?? null;

        // bech32 HRPs are strictly lowercase alpha.
        if (!is_string($bech32Prefix) || !preg_match('/^[a-z]+$/', $bech32Prefix)) {
            return $address;
        }

        // Checksum-verified decode. Anything that is not valid bech32 passes
        // through untouched: letting the provider reject the caller's own input is
        // honest, manufacturing a different address out of it is not.
        $decoded = Bech32::decode($address);
        if ($decoded === null) {
            return $address;
        }

        // Not this chain's ACCOUNT prefix, so it is already an operator address in
        // the chain's own spelling (Crypto.org's `crocncl`). Leave it exactly as
        // the chain gave it to us.
        if ($decoded['hrp'] !== $bech32Prefix) {
            return $address;
        }

        $bytes = $decoded['bytes'];
        if ($bytes === '') {
            return $address;
        }

        return Bech32::encode($bech32Prefix . 'valoper', $bytes);
    }

    /**
     * The status to store for a chain's validator record.
     *
     * `jailed` is asked first: a jailed validator's bond status reads
     * unbonding or unbonded, the same as one that left the set by choice, so
     * the bond status alone stores it as a plain `inactive`.
     *
     * @param array<string, mixed> $val
     */
    private function parseStatus(array $val): string
    {
        if (self::isJailed($val)) {
            return 'jailed';
        }

        $map = [
            'BOND_STATUS_BONDED'    => 'active',
            'BOND_STATUS_UNBONDED'  => 'inactive',
            'BOND_STATUS_UNBONDING' => 'inactive',
        ];

        $status = $val['status'] ?? '';

        return is_string($status) ? ($map[$status] ?? 'unknown') : 'unknown';
    }

    /**
     * True only when the record itself says so; a record without the flag is
     * judged by its bond status.
     *
     * @param array<string, mixed> $val
     */
    private static function isJailed(array $val): bool
    {
        return ($val['jailed'] ?? false) === true;
    }

    /**
     * Is the validator signing blocks now (bonded and not jailed)? A jailed or
     * unbonded validator has no current signing figure: its counter is frozen,
     * or was reset to 0 when it was jailed for downtime.
     *
     * @param array<string, mixed> $val
     */
    private static function isSigning(array $val): bool
    {
        return ($val['status'] ?? '') === 'BOND_STATUS_BONDED' && !self::isJailed($val);
    }

    /**
     * What share of its recent blocks the validator signed, as the row fields
     * the repository writes. Three outcomes:
     *
     *  - READ: `uptime_30d` (percent), `uptime_window_blocks` (how many blocks
     *    the figure covers), `uptime_missed_blocks` and `uptime_read` = true.
     *  - NOTHING TO MEASURE: `uptime_clear` = true. The validator is not
     *    signing, or its counter has covered no block yet.
     *  - NOT LEARNED: `[]`. The window or the signing record could not be read,
     *    or they disagree. The stored figure and its clock are left alone, and
     *    readers stop serving it once it is too old.
     *
     * The window is the chain's own `signed_blocks_window`, never assumed. The
     * SDK counts `index_offset` blocks since the counter last started (it
     * restarts at 0 after a downtime jailing), so a validator that has not yet
     * covered a whole window is measured over the blocks it has. Nothing is
     * clamped: an impossible pair is "not learned".
     *
     * @param array<string, mixed> $val
     * @return array<string, mixed>
     */
    private function readUptime(array $val): array
    {
        if (!self::isSigning($val)) {
            return ['uptime_clear' => true];
        }

        $consKey = $val['consensus_pubkey']['key'] ?? null;
        if (!is_string($consKey) || $consKey === '') {
            return [];
        }

        // Cosmos SDK: valcons = bech32(prefix + "valcons", SHA256(pubkey)[:20]).
        $consAddress = $this->deriveConsensusAddress($consKey, (string) ($val['operator_address'] ?? ''));
        if (!$consAddress) {
            return [];
        }

        // Same per-run ceiling as the delegator count, counted separately (see
        // the constants): a provider that fails these routes can neither use up
        // the run's time budget nor charge the breaker up to its threshold.
        $chainId = (int) $this->chain->id;
        if ((self::$uptimeReadFailures[$chainId] ?? 0) >= self::UPTIME_READ_FAILURE_CEILING) {
            self::logReadsPausedOnce('uptime', $chainId, self::UPTIME_READ_FAILURE_CEILING);
            return [];
        }

        $window = $this->readSignedBlocksWindow();
        $result = $window === null ? null : $this->lcdGetResult(
            "/cosmos/slashing/v1beta1/signing_infos/{$consAddress}",
            [], false, null, false, null, 0
        );
        $info   = $result !== null && $result['ok'] ? ($result['data']['val_signing_info'] ?? null) : null;
        $offset = is_array($info) ? self::wholeNumber($info['index_offset'] ?? null) : null;
        $missed = is_array($info) ? self::wholeNumber($info['missed_blocks_counter'] ?? null) : null;

        if ($window === null || $offset === null || $missed === null) {
            self::$uptimeReadFailures[$chainId] = (self::$uptimeReadFailures[$chainId] ?? 0) + 1;
            return [];
        }

        $blocks = min($window, $offset);
        if ($blocks === 0) {
            return ['uptime_clear' => true];
        }
        if ($missed > $blocks) {
            return [];
        }

        return [
            // Rounded DOWN, so it reads 100 only when nothing was missed.
            'uptime_30d'           => intdiv(($blocks - $missed) * 10000, $blocks) / 100,
            'uptime_window_blocks' => $blocks,
            'uptime_missed_blocks' => $missed,
            'uptime_read'          => true,
        ];
    }

    /**
     * The chain's `signed_blocks_window` slashing parameter, cached for a day.
     * Null when it cannot be read; a failure is not cached and no default is
     * assumed.
     */
    private function readSignedBlocksWindow(): ?int
    {
        $key    = self::SIGNED_WINDOW_CACHE_PREFIX . (int) $this->chain->id;
        $cached = self::wholeNumber(get_transient($key));
        if ($cached !== null && $cached > 0) {
            return $cached;
        }

        $result = $this->lcdGetResult('/cosmos/slashing/v1beta1/params', [], false, null, false, null, 0);
        $window = $result['ok']
            ? self::wholeNumber($result['data']['params']['signed_blocks_window'] ?? null)
            : null;
        // Refused, not cut down, when the column could not hold it.
        if ($window === null || $window <= 0 || $window > self::MAX_STORED_BLOCKS) {
            return null;
        }

        set_transient($key, $window, DAY_IN_SECONDS);

        return $window;
    }

    /** A non-negative integer as the LCD sends one (a decimal string), or null. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        return is_string($value) && strlen($value) <= 12 && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Derive the bech32 consensus address (valcons) from a base64-encoded
     * ed25519 consensus pubkey.
     *
     * Cosmos SDK derivation:
     *   1. base64_decode(pubkey) → 32 raw bytes
     *   2. SHA-256 hash → 32 bytes
     *   3. Take first 20 bytes (the "address bytes")
     *   4. Bech32-encode with "{chain_prefix}valcons" HRP
     */
    private function deriveConsensusAddress(string $base64PubKey, string $operatorAddress): ?string
    {
        $raw = base64_decode($base64PubKey, true);
        if ($raw === false || strlen($raw) !== 32) {
            return null;
        }

        // SHA-256 hash, take first 20 bytes (standard Cosmos address derivation)
        $hash = hash('sha256', $raw, true);
        $addr_bytes = substr($hash, 0, 20);

        // Derive the valcons HRP from the operator address.
        // e.g. cosmosvaloper1... → cosmos, osmovaloper1... → osmo
        $hrp = self::relatedPrefixes($operatorAddress)['consensus'] ?? null;
        if (!$hrp) {
            return null;
        }

        return $this->bech32Encode($hrp, $addr_bytes);
    }

    /**
     * The account and consensus HRPs that go with an operator address.
     * cosmosvaloper1... → cosmos, cosmosvalcons
     * crocncl1...       → cro, crocnclcons (listed below)
     * Any other prefix answers null: it is not guessed.
     *
     * @return array{account: string, consensus: string}|null
     */
    private static function relatedPrefixes(string $operatorAddress): ?array
    {
        $pos = strpos($operatorAddress, 'valoper1');
        if ($pos !== false) {
            $base = substr($operatorAddress, 0, $pos);

            return ['account' => $base, 'consensus' => $base . 'valcons'];
        }

        // The bech32 separator is the last '1': the data part cannot hold one.
        $separator = strrpos($operatorAddress, '1');

        return $separator === false
            ? null
            : (self::IRREGULAR_OPERATOR_PREFIXES[substr($operatorAddress, 0, $separator)] ?? null);
    }

    // ── Bech32 encoding/decoding (delegates to bcc-core's strict Crypto\Bech32) ───

    private function bech32Encode(string $hrp, string $data): string
    {
        return Bech32::encode($hrp, $data);
    }

    /**
     * How much of its own stake the validator holds. 0.0 only when the chain
     * says so: an amount of 0, or "delegation not found" about exactly these two
     * addresses. Null when it could not be read; the stored amount then stays.
     */
    private function fetchSelfDelegation(string $valoper): ?float
    {
        // Derive the account address by decoding the valoper bech32 to raw bytes
        // and re-encoding with the account HRP. str_replace('valoper','') produces
        // an invalid checksum — bech32 checksums cover the HRP.
        $self_addr = $this->valoperToAccountAddress($valoper);
        if (!$self_addr) {
            return null;
        }

        $result = $this->lcdGetResult(
            "/cosmos/staking/v1beta1/validators/{$valoper}/delegations/{$self_addr}",
            absentText: "delegation with delegator {$self_addr} not found for validator {$valoper}"
        );
        if ($result['ok'] && $result['http_code'] === 404) {
            return 0.0;
        }

        // The chain writes an amount as a string of digits. Anything else can't be read.
        $amount = $result['data']['delegation_response']['balance']['amount'] ?? null;

        return is_string($amount) && ctype_digit($amount) ? $this->tokensToDisplay($amount) : null;
    }

    /**
     * Convert a valoper address to its account address.
     * e.g. cosmosvaloper1abc... → cosmos1xyz... (same raw bytes, different HRP + checksum)
     */
    public function valoperToAccountAddress(string $valoper): ?string
    {
        $accountHrp = self::relatedPrefixes($valoper)['account'] ?? null; // "cosmos", "osmo", "cro", etc.
        if ($accountHrp === null) {
            return null;
        }

        $rawBytes = $this->bech32Decode($valoper);
        if ($rawBytes === null) {
            return null;
        }

        return $this->bech32Encode($accountHrp, $rawBytes);
    }

    /**
     * Decode a bech32 address to raw address bytes (20 bytes for standard Cosmos addresses).
     * Returns null on invalid input or failed checksum verification.
     */
    private function bech32Decode(string $bech32): ?string
    {
        return Bech32::decode($bech32)['bytes'] ?? null;
    }

    /**
     * Operator HRPs that do not end in `valoper`, with the account and
     * consensus HRPs that go with them. Cronos POS (Crypto.org Chain).
     */
    private const IRREGULAR_OPERATOR_PREFIXES = [
        'crocncl' => ['account' => 'cro', 'consensus' => 'crocnclcons'],
    ];

    /** Bonded validators requested per LCD page. */
    private const BONDED_PAGE_LIMIT = 500;

    /**
     * Largest bonded set accepted as complete — far above any chain's
     * max_validators. A set that grows past this is INCOMPLETE.
     *
     * ⚠ THE CAP IS ON VALIDATORS, NOT PAGES. Some public LCD gateways silently
     * clamp pagination.limit (100 is common). A page cap of 4 then meant any
     * chain with more than 400 bonded validators hit the cap on every run:
     * partial for ever, never indexed, with only a warning to show for it.
     */
    private const BONDED_MAX_VALIDATORS = 2000;

    /**
     * Request ceiling for one walk, separate from the validator cap: it only
     * bounds how many calls a gateway that clamps pages very small can cost.
     * At 2,000 validators it still admits pages as small as 50.
     */
    private const BONDED_MAX_PAGES = 40;

    /**
     * Get the bonded validator set for this chain, sorted by tokens desc.
     * Cached per chain ID — fetched once per PHP process.
     *
     * ⚠ F-62: COMPLETE OR EMPTY — NEVER A TRUNCATED SET.
     *
     * This used to make one request at pagination.limit=500 and never read
     * `next_key`, so a larger set came back as its first page and reached the
     * index run as an ordinary, clean fetch — upserted, eligible to become the
     * baseline, and fed to the page-mint allowlist. The index run's count
     * heuristics cannot see a page-size cap (two truncated fetches agree with
     * each other).
     *
     * Now the walk follows `next_key` until the set ends, accepting at most
     * {@see BONDED_MAX_VALIDATORS} validators in at most {@see BONDED_MAX_PAGES}
     * requests. A transport failure on any page, an unreadable page, or a set
     * that passes either bound returns `[]`: the index run reads an empty
     * index as PARTIAL (no upsert, no baseline, no mint, no dead-marking).
     *
     * ⚠ `[]` IS STILL CACHED FOR THE PROCESS, on purpose. Every later caller in
     * the same process reads it safely — {@see findInBondedCache()} falls back
     * to the single-validator LCD call and {@see fetchVotingPowerRank()} gives
     * an unknown (null) rank — whereas NOT caching it would make each of those
     * calls re-walk up to {@see BONDED_MAX_PAGES} pages against a provider that
     * is already failing. The next process (the next cron run) retries.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getBondedValidators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $chainId = (int) $this->chain->id;

        if (isset(self::$validatorListCache[$chainId])) {
            return self::$validatorListCache[$chainId]['validators'];
        }

        $vals    = [];
        $pageKey = null;

        for ($page = 0; $page < self::BONDED_MAX_PAGES; $page++) {
            $params = [
                'status'           => 'BOND_STATUS_BONDED',
                'pagination.limit' => self::BONDED_PAGE_LIMIT,
            ];
            if ($pageKey !== null) {
                $params['pagination.key'] = $pageKey;
            }

            $result = $this->lcdGetResult('/cosmos/staking/v1beta1/validators', $params, false, $outcome);
            $response = $result['data'];
            if (!$result['ok'] || $response === null) {
                // Transport failure on ANY page: earlier pages are not the set.
                // Never expose an upstream message, body or URL in admin copy.
                $error = match (true) {
                    $this->endpoint_refusal === self::NETWORK_STOPPED => 'Validator list not read: this network has stopped',
                    $this->endpoint_refusal !== null => 'Validator list endpoint is missing or unapproved',
                    $result['http_code'] === 200 => 'Validator list response was unreadable',
                    $result['http_code'] > 0 => 'Validator list request failed (HTTP ' . $result['http_code'] . ')',
                    default => 'Validator list request failed (transport unavailable)',
                };
                return $this->cacheBondedValidatorsResult([], $error);
            }

            $pageVals = self::parseBondedValidatorsPage($response);
            $pagination = $response['pagination'] ?? null;
            $rawNext = is_array($pagination) ? ($pagination['next_key'] ?? null) : null;
            // ⚠ NO PAGINATION BLOCK, NO PROOF THE SET ENDED. A node or proxy
            // that cuts a page short and drops the block would otherwise read as
            // a complete set, and a complete set can retire validators. Only an
            // empty first answer may omit it (no set to cut).
            $unproven = !is_array($pagination) && ($page > 0 || $pageVals !== []);
            if ($pageVals === null
                || $unproven
                || ($pagination !== null && !is_array($pagination))
                || ($rawNext !== null && !is_string($rawNext))
            ) {
                \BCC\Core\Log\Logger::warning('[Cosmos Fetcher] unreadable bonded-validators response; set treated as incomplete', [
                    'chain_id' => $chainId,
                    'page'     => $page,
                ]);
                return $this->cacheBondedValidatorsResult([], 'Validator list response was unreadable');
            }
            foreach ($pageVals as $v) {
                $vals[] = $v;
            }

            if (count($vals) > self::BONDED_MAX_VALIDATORS) {
                \BCC\Core\Log\Logger::warning('[Cosmos Fetcher] bonded set exceeds the validator cap; set treated as incomplete', [
                    'chain_id'       => $chainId,
                    'max_validators' => self::BONDED_MAX_VALIDATORS,
                ]);
                return $this->cacheBondedValidatorsResult([], 'Validator list exceeded the validator limit');
            }

            $nextKey = is_string($rawNext) ? $rawNext : '';
            $hasMore = $nextKey !== '';

            if ($hasMore && $page === 0 && count($pageVals) < self::BONDED_PAGE_LIMIT) {
                // The node returned a short page and still has more: it is
                // clamping pagination.limit. Not an error — the walk follows
                // next_key either way — but it is what spends the request
                // ceiling, so say what the node actually returned.
                \BCC\Core\Log\Logger::info(sprintf(
                    '[Cosmos Fetcher] chain %d clamps bonded-validator pages: asked for %d, got %d',
                    $chainId,
                    self::BONDED_PAGE_LIMIT,
                    count($pageVals)
                ));
            }

            if (!$hasMore) {
                // Last page: the set is complete.
                // ⚠ Never a raw provider value into bccomp(): it THROWS (an
                // Error, not an Exception) on a malformed operand. See
                // StakeAmount::sortable(); an unreadable amount sorts as 0.
                usort($vals, static function (array $a, array $b): int {
                    return \BCC\Trust\Onchain\Support\StakeAmount::compareDesc($a, $b, 'tokens');
                });

                return $this->cacheBondedValidatorsResult($vals, null);
            }
            $pageKey = $nextKey;
        }

        \BCC\Core\Log\Logger::warning('[Cosmos Fetcher] bonded walk reached the request ceiling; set treated as incomplete', [
            'chain_id'  => $chainId,
            'max_pages' => self::BONDED_MAX_PAGES,
            'fetched'   => count($vals),
        ]);
        return $this->cacheBondedValidatorsResult([], 'Validator list exceeded the request limit');
    }

    /**
     * Preserve the no-second-walk cache policy together with its outcome.
     * Only fetch_all_validators() publishes this error to last_fetch_error();
     * optional enrichment must not overwrite the last index operation.
     *
     * @param array<int, array<string, mixed>> $validators
     * @return array<int, array<string, mixed>>
     */
    private function cacheBondedValidatorsResult(array $validators, ?string $error): array
    {
        self::$validatorListCache[(int) $this->chain->id] = [
            'validators' => $validators,
            'error' => $error,
        ];
        return $validators;
    }

    /**
     * PURE. One `/cosmos/staking/v1beta1/validators` page, or null when it is
     * not a readable bonded-validators response (F-62). An item that cannot
     * be read voids the page: dropping it would silently shrink the set.
     *
     * @param array<string, mixed> $response
     * @return list<array<string, mixed>>|null
     */
    private static function parseBondedValidatorsPage(array $response): ?array
    {
        if (!array_key_exists('validators', $response)) {
            return null;
        }
        $items = $response['validators'];
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }

        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                return null;
            }
            $operator = $item['operator_address'] ?? null;
            if (!is_string($operator) || $operator === '') {
                return null;
            }
            $out[] = $item;
        }

        return $out;
    }

    private function fetchVotingPowerRank(string $valoper): ?int
    {
        $vals = $this->getBondedValidators();

        foreach ($vals as $i => $v) {
            if (($v['operator_address'] ?? '') === $valoper) {
                return $i + 1;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $val */
    private function fetchJailedCount(array $val): int
    {
        return self::isJailed($val) ? 1 : 0;
    }
}
