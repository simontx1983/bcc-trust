<?php

namespace BCC\Trust\Onchain\Contracts;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Contract for all chain-specific data fetchers.
 * Each driver (EVM, Cosmos, Solana) implements this interface
 * and declares which features it supports.
 *
 * @phpstan-import-type ChainRow from ChainRepository
 */
interface FetcherInterface
{
    /**
     * Check if this driver supports a specific feature.
     *
     * @param string $feature One of: 'validator', 'delegations', 'holdings_count',
     *                        'holdings_list', 'nft', 'dao', 'contracts',
     *                        'validator_list_read' (enrich_validator() answers
     *                        from the chain's one validator list; its rows have
     *                        places of their own in a run and are not charged to
     *                        the request budget, so a driver that adds requests
     *                        of its own bounds them itself)
     */
    public function supports_feature(string $feature): bool;

    /**
     * Fetch validator data for a given operator/wallet address.
     *
     * @param string $address Validator operator address or wallet address.
     * @return array<string, mixed> Validator data row (empty if not found).
     */
    public function fetch_validator(string $address): array;

    /**
     * Fetch the full set of validators on this chain.
     *
     * Not all chains support this — check supports_feature('validator')
     * first. Drivers that can't enumerate validators return []. Powers
     * the ValidatorRepository bulk upsert path (admin Refresh All
     * Chains + the per-chain refresh cron).
     *
     * ── $outcome ────────────────────────────────────────────────────────
     * An EMPTY result is ambiguous: the provider may have failed, or the
     * chain may genuinely have returned nothing. The caller has to charge
     * the circuit breaker for the first and not the second, and it cannot
     * tell them apart from `[]`. An optional receipt lets the driver report
     * what the transport layer already settled, so the caller's verdict is
     * never a second charge for a failure ApiRetry has already recorded.
     *
     * Drivers that make no provider call (EVM) leave it untouched, which is
     * the honest answer: nothing was charged, so the caller's verdict is the
     * only charge there will be.
     *
     * @return array<int, array<string, mixed>> Normalized validator rows.
     */
    public function fetch_all_validators(?ProviderOutcomeReceipt $outcome = null): array;

    /**
     * Enrich a single validator row with up-to-date provider data
     * (commission %, last-block-signed, uptime, identity, etc.).
     *
     * Richer variant of fetch_validator() with skip-if-fresh logic
     * built into each implementation. Used by EnrichmentScheduler's
     * cron. Drivers that can't enrich return []; non-supporting drivers
     * are filtered out upstream by supports_feature('validator').
     *
     * Not all chains support this — check supports_feature('validator')
     * first.
     *
     * @param string  $address      The validator's operator address.
     * @param ?object $existingRow  Current row from wp_bcc_onchain_validators
     *                              (passed for skip-if-fresh checks).
     * @return array<string, mixed> Validator data, or [] if not supported / not refreshable.
     */
    public function enrich_validator(string $address, ?object $existingRow = null): array;

    /**
     * Fetch the set of validators a given delegator account stakes to.
     *
     * Treats the input as a delegator (account) address, not a validator
     * operator. Drivers that don't model delegation (e.g. EVM) return [].
     *
     * @param string $delegatorAddress Delegator / account address.
     * @return array<int, array{validator_address: string, shares?: string|null, amount?: float|null}>
     */
    public function fetch_delegations(string $delegatorAddress): array;

    /**
     * Count NFT tokens this wallet holds in a specific collection.
     *
     * Hot path — must be cheap. Used for gate checks on every protected
     * page load.
     *
     * Return contract (fail-open distinction — load-bearing for the
     * holder-group revoke sweep):
     *   - `int >= 0` → a REAL count from a SUCCESSFUL provider response.
     *                  0 means "wallet genuinely holds none."
     *   - `null`     → the provider COULD NOT be reached / answered with an
     *                  error (timeout, 429, circuit-breaker-open via
     *                  ApiRetry WP_Error, malformed RPC). This is NOT a
     *                  zero — callers must treat it as "unknown," never as
     *                  "owns none."
     *
     * Drivers that don't support NFT ownership queries (e.g. validator-only
     * chains) return 0 — that is a definite "no holdings here," not an
     * outage, so it stays a real zero rather than null.
     *
     * @param string $wallet   Wallet / account address.
     * @param string $contract Collection contract / mint address.
     */
    public function count_holdings(string $wallet, string $contract): ?int;

    /**
     * Enumerate all NFTs this wallet holds across all collections on this chain.
     *
     * Cold path — expensive. Runs on wallet-verify or profile-view, cached
     * above the fetcher (see HoldingsService). Drivers paginate internally
     * up to a safety cap and flag `truncated: true` if more exist.
     *
     * `truncated` and `complete` answer DIFFERENT questions and neither
     * implies the other:
     *   - `truncated: true`  → a bounded SUCCESS. Every read landed; we
     *                          deliberately stopped at a cap and more exist.
     *   - `complete: false`  → a FAILURE. At least one provider read behind
     *                          this enumeration could not be resolved
     *                          (transport error, non-200, breaker-open,
     *                          refused endpoint), so `items` is a PARTIAL
     *                          view of the wallet. An absence from `items`
     *                          proves nothing: callers MUST NOT persist it,
     *                          cache it, stamp a freshness marker from it, or
     *                          read a zero out of it. This is the list-shaped
     *                          twin of `count_holdings`' null and of
     *                          `fetch_transfers_since`' null.
     *
     * `read_failed` (optional) only says WHY a list is not complete:
     *   - `true`  → a read behind it did not land;
     *   - `false` → every read landed, and the list leaves something out (an
     *               asset we do not show, a collection beyond the cap, a
     *               contract that refuses the question). Asking again gives
     *               the same list.
     * Left out, an incomplete list counts as a failed read. It changes nothing
     * about `complete`: a list that is not complete is never stored and never
     * decides who holds what, whatever this says.
     *
     * `complete: true` with an empty `items` is a real "wallet holds none" —
     * that distinction is the whole point of the flag.
     *
     * Drivers that enumerate nothing by construction (validator-only chains,
     * or EVM where ownership comes from the persistent transfer index rather
     * than a live walk) return `complete: true`: their empty is definitional,
     * not an outage.
     *
     * @param string  $wallet Wallet / account address.
     * @param ?string $cursor Provider-specific pagination cursor. Pass null for first page.
     * @return array{items: list<array{contract_address: string, token_id: string, chain_id: int, collection_name: ?string, name: ?string, image_url: ?string, metadata_uri: ?string, token_standard: ?string}>, truncated: bool, cursor: ?string, complete: bool, read_failed?: bool}
     */
    public function list_holdings(string $wallet, ?string $cursor = null): array;

    /**
     * Fetch NFT collection data for a wallet (collections created by this address).
     *
     * @param string $walletAddress Creator wallet address.
     * @param int    $chainId       Chain ID (FK to bcc_chains.id). 0 = use fetcher's chain.
     * @return array<int, array<string, mixed>> Array of normalized collection data rows.
     */
    public function fetch_collections(string $walletAddress, int $chainId = 0): array;

    /**
     * Fetch top collections for the chain's global leaderboard.
     * Not all chains support this — check supports_feature('top_collections') first.
     *
     * @param int $limit Max collections to return.
     * @return array<int, array<string, mixed>> Normalized collection rows matching bulkUpsert() shape.
     */
    public function fetch_top_collections(int $limit = 100): array;

    /**
     * Get the chain object this fetcher is configured for.
     *
     * @return ChainRow Chain row from wp_bcc_chains.
     */
    public function get_chain(): object;

    /**
     * Return the last transport / API error message produced by this
     * fetcher instance, or null if no error has occurred since the
     * fetcher was constructed.
     *
     * Distinguishes the two failure modes that look identical from
     * an admin "Refresh" click:
     *   - `null`  → request(s) succeeded; an empty list result means the
     *               API really returned nothing.
     *   - string  → at least one underlying HTTP request failed (network
     *               error, 4xx/5xx, malformed body). The empty list result
     *               means "we never got a usable response," not "API said
     *               there are no validators."
     *
     * Implementations should reset to null on successful calls and set
     * on any failure. Drivers that don't make external HTTP calls
     * (e.g. EvmFetcher's validator path is a no-op) return null
     * unconditionally.
     */
    public function last_fetch_error(): ?string;
}
