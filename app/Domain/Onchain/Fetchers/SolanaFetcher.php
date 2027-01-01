<?php

namespace BCC\Trust\Onchain\Fetchers;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Trust\Onchain\Contracts\CountsHoldingsWithCompleteness;
use BCC\Trust\Onchain\Contracts\FetcherInterface;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\Base58;
use BCC\Trust\Onchain\Support\LogText;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;
use BCC\Trust\Onchain\Support\StakeAmount;
use BCC\Trust\Onchain\Support\EndpointDescriptor;
use BCC\Trust\Onchain\Support\HeliusEndpoint;
use BCC\Trust\Onchain\Support\NftCollectionIdentifier;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\SolanaValidatorNames;
use BCC\Trust\Onchain\Support\SolanaEndpoints;
use BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules;
use BCC\Trust\Onchain\ValueObjects\HoldingsCount;

/**
 * Solana Chain Fetcher
 *
 * Supports:
 *  - Validators via getVoteAccounts RPC method
 *  - NFT collections via getAssetsByOwner DAS API
 *
 * @phpstan-import-type ChainRow from ChainRepository
 */
class SolanaFetcher implements FetcherInterface, CountsHoldingsWithCompleteness
{
    private const HTTP_TIMEOUT = 30;

    /**
     * Validator names (the Config program's "validator info"): the parsed list
     * is read at most once a day, and a read that failed is not repeated for 3
     * hours. Names change rarely, and the read is the heaviest call this class
     * makes, so it is cached rather than made on every index run.
     */
    private const NAMES_CACHE_PREFIX = 'bcc_sol_names_';
    // Plain seconds: a class constant must not need WordPress loaded.
    private const NAMES_TTL          = 86400;
    private const NAMES_FAILED_TTL   = 10800;

    /** count_holdings walk: DAS page size and page ceiling (10 × 1000 assets). */
    private const COUNT_PAGE_LIMIT = 1000;
    private const COUNT_PAGE_CAP   = 10;

    /**
     * DAS interfaces the gallery renders as NFTs.
     *
     * @var list<string>
     */
    private const LIST_NFT_INTERFACES = ['V1_NFT', 'ProgrammableNFT', 'LEGACY_NFT', 'Custom'];

    /**
     * DAS interfaces that are not NFTs at all. Skipping these does not make a
     * holdings list incomplete; skipping anything else does.
     *
     * @var list<string>
     */
    private const LIST_NON_NFT_INTERFACES = ['FungibleToken', 'FungibleAsset', 'Identity', 'Executable'];

    /** @var ChainRow */
    private object $chain;

    /** @var array<string, array<int, array<string, mixed>>> Cached vote accounts keyed by RPC URL (per PHP process). */
    private static array $voteAccountsCache = [];

    /** @param ChainRow $chain */
    public function __construct(object $chain)
    {
        $this->chain = $chain;
    }

    /**
     * The endpoint every rpcCall() goes to.
     *
     * Resolution moved to {@see SolanaEndpoints::rpcEndpoint()} — including
     * the public-default fallback — because NftProviderReadiness has to
     * describe THIS endpoint, and a second copy of the fallback rule would
     * let the description drift from the call. The behaviour is unchanged.
     */
    private function rpcUrl(): string
    {
        return SolanaEndpoints::rpcEndpoint($this->chain);
    }

    /** @return ChainRow */
    public function get_chain(): object
    {
        return $this->chain;
    }

    public function last_fetch_error(): ?string
    {
        // Stub — wire to actual apiGet error tracking when a real
        // transport-failure UX gap surfaces here.
        return null;
    }

    public function supports_feature(string $feature): bool
    {
        return in_array($feature, ['validator', 'validator_list_read', 'collection', 'top_collections', 'holdings_count', 'holdings_list'], true);
    }

    // ══════════════════════════════════════════════════════════════════
    // WEBHOOK PAYLOAD NORMALIZATION (V2 Phase 1b)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Convert a Helius "Enhanced Transactions" payload into the indexer's
     * TransferEvent shape. Helius webhook posts an array of enriched
     * transactions; this method takes ONE transaction object and returns
     * a flat list of TransferEvents (one per token in tokenTransfers[]).
     *
     * Solana NFT model: each mint is its own unique token (no contract /
     * token_id pair like ERC-721). We persist the mint pubkey as both
     * `contract_address` and `token_id` so the unique-key
     * `(wallet_link_id, contract_address, token_id)` collapses to one
     * row per (wallet, mint) — semantically correct for Solana.
     *
     * Compressed NFTs (cNFTs) live inside merkle trees and use leaf
     * `assetId` rather than a mint pubkey; Phase 1b does NOT handle
     * cNFTs (different state model + merkle-proof requirements). They
     * surface in `events.compressed`; we ignore them for now.
     *
     * Confirmation: Helius emits at "confirmed" finality (~1 slot,
     * ~400ms), so we treat events as already past the confirmation
     * gate. No N=12 analog needed.
     *
     * @param array<string, mixed> $tx  Single Helius enriched transaction
     * @param int                  $chainId  Resolved Solana chain id
     * @return list<array<string, mixed>>  List of TransferEvent rows
     */
    public function normalizeWebhookPayload(array $tx, int $chainId): array
    {
        if ($chainId <= 0) {
            return [];
        }

        $signature = isset($tx['signature']) && is_string($tx['signature']) ? $tx['signature'] : '';
        if ($signature === '') {
            return [];
        }

        $slot      = isset($tx['slot']) ? (int) $tx['slot'] : 0;
        $timestamp = isset($tx['timestamp']) ? (int) $tx['timestamp'] : 0;
        $confirmedAt = $timestamp > 0
            ? gmdate('Y-m-d H:i:s', $timestamp)
            : current_time('mysql', true);

        $rawTransfers = $tx['tokenTransfers'] ?? [];
        if (!is_array($rawTransfers) || $rawTransfers === []) {
            return [];
        }

        $events = [];
        foreach ($rawTransfers as $tt) {
            if (!is_array($tt)) {
                continue;
            }

            $mint = isset($tt['mint']) && is_string($tt['mint']) ? $tt['mint'] : '';
            if ($mint === '') {
                continue;
            }

            // Skip non-NFT token transfers. Helius marks NFT mints with
            // tokenAmount === 1; SPL fungibles report decimal amounts
            // (often non-1). The mint's metadata could give a
            // definitive answer but we don't have it on the hot path —
            // the heuristic is good enough for Phase 1b. Spam filter +
            // metadata enrichment will refine in 1c.
            $tokenAmount = $tt['tokenAmount'] ?? null;
            if (is_numeric($tokenAmount) && (float) $tokenAmount !== 1.0) {
                continue;
            }

            $from = isset($tt['fromUserAccount']) && is_string($tt['fromUserAccount']) ? $tt['fromUserAccount'] : '';
            $to   = isset($tt['toUserAccount'])   && is_string($tt['toUserAccount'])   ? $tt['toUserAccount']   : '';

            // No tracked side — drop. The indexer will redo this filter
            // post-wallet-resolve, but pre-filtering here saves the
            // ingest layer from looking up wallets we'll never need.
            if ($from === '' && $to === '') {
                continue;
            }

            $events[] = [
                'chain_id'         => $chainId,
                'contract_address' => $mint,
                'token_id'         => $mint,
                'token_standard'   => 'SPL-NFT',
                'from_address'     => $from,
                'to_address'       => $to,
                'amount'           => 1,
                'block_number'     => $slot,
                'confirmed_at'     => $confirmedAt,
                'collection_name'  => null, // resolved in enrichment phase
                'tx_signature'     => $signature,
            ];
        }

        return $events;
    }

    /**
     * PURE. Decide whether a DAS JSON-RPC `error` object is evidence about the
     * ADDRESS, or merely evidence about us.
     *
     * ── THE ONLY DECISIVE SIGNATURE ─────────────────────────────────────
     * Helius documents ONE not-found code, **-32004**, and documents it
     * per-method: "The requested asset was not found" on `getAsset`, "No
     * assets found for the specified group" on `getAssetsByGroup`. Only that
     * code, and only when it came back from one of those two methods, is
     * evidence about the submitted address.
     *
     * ⚠ THE METHOD IS PART OF THE SIGNATURE. `$method` is therefore required
     * to reach a negative; a -32004 arriving from anywhere else fails closed,
     * so one endpoint's silence can never decide a question the other asked.
     *
     * ⚠ HELIUS PUBLISHES TWO DISAGREEING ERROR TABLES. The per-method pages
     * list `-32029` for rate limiting and document `-32004`; the aggregated
     * `llms.txt` lists `-32005` for rate limiting and omits `-32004` entirely.
     * Where the sources disagree, both rate-limit codes are honoured and
     * nothing outside the closed allowlist is read as decisive.
     *
     * Everything else — the generic `-32000` server error, the JSON-RPC
     * standard codes (`-32601`/`-32602`/`-32603`/`-32700`), any unknown vendor
     * code, and any malformed error object — resolves to `transport`, which
     * the validator turns into UNAVAILABLE. That is the fail-closed default:
     * an error signature that cannot be pointed to in the vendor's own
     * documentation does not get to decide anything.
     *
     * @param array<string, mixed> $error  the JSON-RPC `error` object
     * @param string               $method the DAS method that produced it
     * @return string `not_found` only for the documented per-method signature,
     *                `credentials_missing`, `rate_limited`, else `transport`
     */
    public static function classifyDasError(array $error, string $method = ''): string
    {
        $code = $error['code'] ?? null;
        if (!is_int($code)) {
            return 'transport';
        }

        // ⚠ ONLY the method-appropriate not-found code decides a negative, and
        // ONLY for the method that documents it. `-32004` on `getAsset` means
        // "the requested asset was not found"; on `getAssetsByGroup` it means
        // "no assets found for the specified group". Both are answers about the
        // submitted address. Accepting it for the WRONG method would let one
        // endpoint's silence decide a question the other asked.
        if ($code === self::DAS_NOT_FOUND) {
            return match ($method) {
                self::METHOD_GET_ASSET, self::METHOD_ASSETS_BY_GROUP => 'not_found',
                default => 'transport',
            };
        }

        return match ($code) {
            self::DAS_AUTH_FAILED       => 'credentials_missing',
            self::DAS_NO_PERMISSION     => 'credentials_missing',
            self::DAS_RATE_LIMITED,
            self::DAS_RATE_LIMITED_ALT  => 'rate_limited',
            // ⚠ EVERY other code — the generic -32000 server error, the
            // JSON-RPC standard codes, and anything undocumented or new —
            // fails closed. Helius publishes two disagreeing error tables
            // (the method pages list -32029 for rate limiting while
            // `llms.txt` lists -32005 and omits -32004 entirely), so a
            // closed allowlist of decisive codes is the only safe reading.
            default => 'transport',
        };
    }

    /** DAS method names, used to keep a not-found scoped to its own method. */
    public const METHOD_GET_ASSET       = 'getAsset';
    public const METHOD_ASSETS_BY_GROUP = 'getAssetsByGroup';
    public const METHOD_SEARCH_ASSETS   = 'searchAssets';

    /**
     * Documented Helius DAS error codes.
     *
     * `-32004` is the method-specific not-found: "The requested asset was not
     * found." (getAsset) / "No assets found for the specified group."
     * (getAssetsByGroup).
     */
    private const DAS_NOT_FOUND        = -32004;
    private const DAS_AUTH_FAILED      = -32001;
    private const DAS_NO_PERMISSION    = -32003;
    private const DAS_RATE_LIMITED     = -32029;

    /** `llms.txt` publishes this instead of -32029. Both are treated the same. */
    private const DAS_RATE_LIMITED_ALT = -32005;

    /**
     * DAS `getAssetsByGroup` — is this address used as a VERIFIED collection?
     *
     * ── WHY THIS AND NOT A `verified` FLAG ──────────────────────────────
     * There is no `verified` flag. A DAS `grouping[]` entry contains exactly
     * two documented fields, `group_key` and `group_value`; an earlier version
     * of this code invented a third and gated on it.
     *
     * Verification is expressed differently: `options.showUnverifiedCollections`
     * defaults to **false**, and an unverified grouping is then **omitted from
     * the results entirely** rather than returned marked false. So the question
     * "is this a verified collection?" is answered by asking for its members
     * with that option off and seeing whether any come back.
     *
     * A non-empty, well-formed `items` array therefore proves the submitted
     * address is in use as a certified collection group. An empty result is a
     * decided negative. An outage, a malformed body or an undocumented shape
     * is UNAVAILABLE.
     *
     * ── BOUNDED ─────────────────────────────────────────────────────────
     * `page: 1`, `limit: 1` — one member is all the proof this question needs,
     * and asking for more would make a 10k-item collection cost more than a
     * 10-item one for the same answer.
     *
     * ⚠ `showCollectionMetadata` is NOT requested. Helius lists the option but
     * publishes no response shape for it, and the Metaplex DAS specification
     * says it is "accepted by the API; reserved for future use on this method".
     * Reading a field with no documented shape is guessing. The collection's
     * own name and image come from {@see assetResult()} instead — see the
     * one-call-versus-two-call note on {@see \BCC\Trust\Onchain\Services\Validation\SolanaContractProbe}.
     *
     * @return array{ok: bool, result: ?array<string, mixed>, kind: string}
     */
    public function assetsByGroupResult(string $collectionMint): array
    {
        if ($collectionMint === '') {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $rpcUrl = self::resolveHeliusRpcUrl();
        if ($rpcUrl === null) {
            return ['ok' => false, 'result' => null, 'kind' => 'credentials_missing'];
        }

        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'validate-group-' . substr($collectionMint, 0, 8),
            'method'  => self::METHOD_ASSETS_BY_GROUP,
            'params'  => [
                'groupKey'   => 'collection',
                'groupValue' => $collectionMint,
                'page'       => 1,
                'limit'      => 1,
                'options'    => [
                    // ⚠ EXPLICITLY false. It is the documented default, but
                    // this is the whole verification mechanism — it must not
                    // depend on a default staying put.
                    'showUnverifiedCollections' => false,
                ],
            ],
        ]);
        if ($body === false) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $response = ApiRetry::post($rpcUrl, [
            'timeout'   => self::HTTP_TIMEOUT,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], [
            'label'    => 'Helius getAssetsByGroup (validation)',
            'chain_id' => (int) $this->chain->id,
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'result' => null, 'kind' => 'transport'];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'result' => null, 'kind' => 'http_error'];
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        if (isset($json['error'])) {
            return [
                'ok'     => false,
                'result' => null,
                'kind'   => self::classifyDasError(
                    is_array($json['error']) ? $json['error'] : [],
                    self::METHOD_ASSETS_BY_GROUP
                ),
            ];
        }

        // The documented result carries `items`, `total`, `limit`, `page`. A
        // body without an `items` ARRAY is not the documented shape, and
        // guessing at an undocumented one is how a renderer ends up trusting
        // whatever a provider happened to send.
        $result = $json['result'] ?? null;
        if (!is_array($result) || !isset($result['items']) || !is_array($result['items'])) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        return ['ok' => true, 'result' => $result, 'kind' => 'none'];
    }

    /**
     * DAS `searchAssets` — does this collection contain ANY compressed member?
     *
     * ── WHY AN EXISTENCE QUERY AND NOT A COUNT ──────────────────────────
     * DECISION 8 puts compressed NFTs out of v1. That is a question about the
     * WHOLE collection, and `getAssetsByGroup` cannot answer it: it returns
     * members, so reading one member's `compression.compressed` proves only
     * that member's type. Collections may legitimately mix compressed and
     * uncompressed members, so a mixed collection whose sampled member happened
     * to be uncompressed used to validate. The exclusion was sampled, not
     * enforced.
     *
     * `searchAssets` documents exactly the right question. Both filters are
     * published parameters:
     *
     *   `grouping`   array of strings — "Collection grouping array for
     *                filtering Solana NFTs by their collection membership
     *                (e.g. ["collection", "<collectionKey>"])"
     *   `compressed` boolean — "Filter for compressed Solana NFTs (cNFTs)"
     *
     * ⚠ `showGrandTotal` IS NOT REQUESTED. Existence needs no count: ONE
     * returned item already proves a compressed member exists. The option is
     * documented as "Show total number of matching assets (slower request)",
     * its response FIELD NAME is undocumented, and reading a guessed key is
     * the mistake `showCollectionMetadata` already caused once.
     *
     * ── BOUNDED ─────────────────────────────────────────────────────────
     * `page: 1, limit: 1`. The cost does not grow with the collection.
     *
     * ── FAILS CLOSED ────────────────────────────────────────────────────
     * `ok` is true ONLY for a documented, well-formed response. Every other
     * outcome — transport, rate limit, missing credentials, non-2xx, a body
     * with no `items` ARRAY, any JSON-RPC error including a not-found — is
     * `ok: false`, which the probe turns into UNAVAILABLE. Provider
     * uncertainty must never read as "no compressed members".
     *
     * @return array{ok: bool, result: ?array<string, mixed>, kind: string}
     */
    public function compressedMembersExistResult(string $collectionMint): array
    {
        if ($collectionMint === '') {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $rpcUrl = self::resolveHeliusRpcUrl();
        if ($rpcUrl === null) {
            return ['ok' => false, 'result' => null, 'kind' => 'credentials_missing'];
        }

        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'validate-cnft-' . substr($collectionMint, 0, 8),
            'method'  => self::METHOD_SEARCH_ASSETS,
            'params'  => [
                // The documented two-element form: [group key, group value].
                'grouping'   => ['collection', $collectionMint],
                'compressed' => true,
                'page'       => 1,
                'limit'      => 1,
            ],
        ]);
        if ($body === false) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $response = ApiRetry::post($rpcUrl, [
            'timeout'   => self::HTTP_TIMEOUT,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], [
            'label'    => 'Helius searchAssets compressed (validation)',
            'chain_id' => (int) $this->chain->id,
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'result' => null, 'kind' => 'transport'];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'result' => null, 'kind' => 'http_error'];
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        if (isset($json['error'])) {
            // ⚠ EVERY error is non-decisive here, including a documented
            // not-found. On `getAssetsByGroup` a not-found answers "is this a
            // collection?"; here the question is "are there compressed
            // members?", and a not-found answer to THAT would be a negative we
            // cannot distinguish from the collection itself being unreachable.
            // `classifyDasError` is called with no method for exactly that
            // reason: `searchAssets` is not on its allowlist, so -32004
            // resolves to `transport` rather than to a decided zero.
            $kind = self::classifyDasError(
                is_array($json['error']) ? $json['error'] : [],
                self::METHOD_SEARCH_ASSETS
            );

            return ['ok' => false, 'result' => null, 'kind' => $kind];
        }

        $result = $json['result'] ?? null;
        if (!is_array($result) || !isset($result['items']) || !is_array($result['items'])) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        return ['ok' => true, 'result' => $result, 'kind' => 'none'];
    }

    /**
     * DAS `getAsset` for one mint, with the failure discriminated.
     *
     * ── WHY THIS EXISTS ALONGSIDE fetchMetadataForMint() ────────────────
     * That method returns null for a missing Helius key, a timeout, a non-2xx
     * and an unparseable body alike. Manual intake cannot use it: "this mint
     * is not a collection" and "we never reached Helius" would be the same
     * answer, and the second must never be recorded as the first.
     *
     * This returns the RAW DAS result so the caller can read `compression`,
     * `grouping`, `supply` and `content` — fields the enrichment shape drops.
     *
     * ⚠ `grouping[]` carries `group_key` and `group_value` and nothing else.
     * There is no `verified` property on it; an earlier version of this code
     * invented one. Verification is expressed by `getAssetsByGroup` with
     * `showUnverifiedCollections: false` omitting unverified groupings from
     * the results — see {@see assetsByGroupResult()}.
     *
     * `kind`: `none` | `credentials_missing` | `transport` | `http_error` |
     * `malformed` | `not_found`.
     *
     * @return array{ok: bool, result: ?array<string, mixed>, kind: string}
     */
    public function assetResult(string $mint): array
    {
        if ($mint === '') {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $rpcUrl = self::resolveHeliusRpcUrl();
        if ($rpcUrl === null) {
            return ['ok' => false, 'result' => null, 'kind' => 'credentials_missing'];
        }

        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'validate-' . substr($mint, 0, 8),
            'method'  => 'getAsset',
            'params'  => ['id' => $mint],
        ]);
        if ($body === false) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        $response = ApiRetry::post($rpcUrl, [
            'timeout'   => self::HTTP_TIMEOUT,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], [
            'label'    => 'Helius getAsset (validation)',
            'chain_id' => (int) $this->chain->id,
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'result' => null, 'kind' => 'transport'];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'result' => null, 'kind' => 'http_error'];
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        // ⚠⚠⚠ NOT EVERY JSON-RPC ERROR IS AN ANSWER ABOUT THE ADDRESS.
        // This used to map every `error` object to `not_found`, which the
        // validator reads as a DECIDED negative. So an expired Helius key, a
        // rate limit and an internal error all produced "this mint is not a
        // collection" — a negative authenticity verdict manufactured from an
        // outage. Only the documented asset-not-found signature decides.
        if (isset($json['error'])) {
            return [
                'ok'     => false,
                'result' => null,
                'kind'   => self::classifyDasError(
                    is_array($json['error']) ? $json['error'] : [],
                    self::METHOD_GET_ASSET
                ),
            ];
        }

        if (!isset($json['result']) || !is_array($json['result'])) {
            return ['ok' => false, 'result' => null, 'kind' => 'malformed'];
        }

        return ['ok' => true, 'result' => $json['result'], 'kind' => 'none'];
    }

    /**
     * Fetch enrichment metadata for a single Solana mint via Helius's
     * `getAsset` DAS method. Used by V2 Phase 1c NftEnrichmentService
     * to backfill name + image_url + collection_name on persistent
     * holdings rows AND by the V2 Phase 6 §H1 NFT-piece view-model
     * builder for the §3.7 metadata superset (description,
     * image_url_thumb, attributes[]).
     *
     * Solana model reminder: each NFT has a unique mint pubkey; we
     * persist mint as both contract_address and token_id, so the
     * caller passes the same value for both. Only the mint is needed
     * to look up the asset.
     *
     * Returns null on transport / non-200; non-null with
     * partially-empty fields on success.
     *
     * The Phase-6 superset is ADDITIVE — Phase-1c callers continue to
     * read `name`, `image_url`, `metadata_uri`, `collection_name`
     * unchanged.
     *
     * @return array{
     *     name: ?string,
     *     description: ?string,
     *     image_url: ?string,
     *     image_url_thumb: ?string,
     *     metadata_uri: ?string,
     *     collection_name: ?string,
     *     attributes: list<array{trait_type: string, value: string|int|float|bool, rarity_pct?: float}>
     * }|null
     */
    public function fetchMetadataForMint(string $mint, ?int $deadlineAt = null): ?array
    {
        if ($mint === '') {
            return null;
        }
        // Helius DAS endpoint requires the API key on the RPC URL.
        // The chain's rpc_url field is the public Solana mainnet
        // endpoint by default — for `getAsset` we need the Helius
        // RPC instead, which carries the API key.
        $rpcUrl = self::resolveHeliusRpcUrl();
        if ($rpcUrl === null) {
            return null;
        }

        $body = wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 'enrich-' . substr($mint, 0, 8),
            'method'  => 'getAsset',
            'params'  => ['id' => $mint],
        ]);
        if ($body === false) {
            return null;
        }

        $response = ApiRetry::post($rpcUrl, [
            'timeout'   => self::HTTP_TIMEOUT,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], [
            'label'    => 'Helius getAsset',
            'chain_id' => (int) $this->chain->id,
            // F-156: see the matching note in EvmFetcher. Solana's 30s
            // timeout makes this the path where an uncapped attempt would
            // overshoot a 35s budget by the most.
            'deadline_at' => $deadlineAt,
        ]);

        if (is_wp_error($response)) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return null;
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json) || !isset($json['result']) || !is_array($json['result'])) {
            return null;
        }
        $r = $json['result'];

        $content = is_array($r['content'] ?? null) ? $r['content'] : [];
        $metadata = is_array($content['metadata'] ?? null) ? $content['metadata'] : [];
        $links    = is_array($content['links'] ?? null) ? $content['links'] : [];
        $files    = is_array($content['files'] ?? null) ? $content['files'] : [];
        $grouping = is_array($r['grouping'] ?? null) ? $r['grouping'] : [];

        $name = is_string($metadata['name'] ?? null) && $metadata['name'] !== ''
            ? $metadata['name']
            : null;
        $description = is_string($metadata['description'] ?? null) && $metadata['description'] !== ''
            ? $metadata['description']
            : null;

        $imgUrl = is_string($links['image'] ?? null) ? $links['image'] : null;
        if ($imgUrl === null && $files !== []) {
            foreach ($files as $f) {
                if (is_array($f) && isset($f['uri']) && is_string($f['uri']) && $f['uri'] !== '') {
                    $imgUrl = $f['uri'];
                    break;
                }
            }
        }

        // Helius DAS surfaces a `cdn_uri` per-file when an image is
        // pinned through their CDN — that's our thumbnail variant.
        // Falls back to `image_url` per the §3.7 nullability rule.
        $imgThumb = null;
        foreach ($files as $f) {
            if (!is_array($f)) {
                continue;
            }
            if (isset($f['cdn_uri']) && is_string($f['cdn_uri']) && $f['cdn_uri'] !== '') {
                $imgThumb = $f['cdn_uri'];
                break;
            }
        }
        if ($imgThumb === null && $imgUrl !== null) {
            $imgThumb = $imgUrl;
        }

        $metadataUri = is_string($content['json_uri'] ?? null) ? $content['json_uri'] : null;

        $collectionName = null;
        foreach ($grouping as $g) {
            if (is_array($g) && ($g['group_key'] ?? '') === 'collection') {
                $collectionValue = $g['group_value'] ?? null;
                if (is_string($collectionValue) && $collectionValue !== '') {
                    $collectionName = $collectionValue;
                    break;
                }
            }
        }

        // attributes[]: Helius DAS surfaces these under
        // `content.metadata.attributes` (OpenSea convention). Same
        // mapping rules as EvmFetcher::extractAttributes — defensive
        // type checks, scalar-only values, malformed entries dropped.
        $attributes = [];
        $rawAttrs = is_array($metadata['attributes'] ?? null) ? $metadata['attributes'] : [];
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

        return [
            'name'            => $name,
            'description'     => $description,
            'image_url'       => $imgUrl,
            'image_url_thumb' => $imgThumb,
            'metadata_uri'    => $metadataUri,
            'collection_name' => $collectionName,
            'attributes'      => $attributes,
        ];
    }

    /**
     * Resolve the Helius DAS-compatible RPC URL. Prefers an explicit
     * BCC_HELIUS_RPC_URL constant; falls back to the canonical
     * `https://mainnet.helius-rpc.com/?api-key=...` shape using
     * BCC_HELIUS_API_KEY. Returns null when neither is configured.
     *
     * ── THE RESOLUTION MOVED; THE BEHAVIOUR DID NOT ─────────────────────
     * It now lives in {@see HeliusEndpoint}, unchanged, because
     * {@see \BCC\Trust\Onchain\Support\NftProviderReadiness} must report
     * whether the `das_helius` driver is usable and has to get EXACTLY the
     * answer this fetcher would act on. A second copy of the
     * constant-reading logic would drift, and the drift would be silent:
     * readiness would say configured while every call returned nothing.
     *
     * `das_helius` is the METADATA path only — `getAsset`, reached from
     * {@see fetchMetadataForMint()}. The `getAssetsByOwner` calls behind
     * wallet discovery and ownership are a DIFFERENT driver, `das_rpc`,
     * because they go through {@see rpcCall()} to the chain row's `rpc_url`
     * and never touch these constants. See {@see SolanaEndpoints}.
     *
     * Note the shared implementation keeps the non-empty checks. `defined()`
     * alone is not configuration — `define('BCC_HELIUS_API_KEY', '')` is
     * defined and useless, and reading it as configured would mark a chain
     * ready for work it cannot perform.
     */
    private static function resolveHeliusRpcUrl(): ?string
    {
        return SolanaEndpoints::metadataEndpoint();
    }

    // ══════════════════════════════════════════════════════════════════
    // VALIDATORS
    // ══════════════════════════════════════════════════════════════════

    /**
     * Fetch a single validator by identity pubkey.
     *
     * @return array<string, mixed>
     */
    public function fetch_validator(string $address): array
    {
        return $this->mapListed(static fn (array $v): bool => ($v['nodePubkey'] ?? '') === $address);
    }

    /**
     * The first listed vote account $isIt accepts, mapped.
     *
     * @param  callable(array<string, mixed>): bool $isIt
     * @return array<string, mixed>
     */
    private function mapListed(callable $isIt): array
    {
        $all = $this->getVoteAccounts();

        foreach ($all as $v) {
            if ($isIt($v)) {
                $address = (string) ($v['nodePubkey'] ?? '');
                // Names from the cache only: this path never makes the names
                // read (the index run does). No name in it = the stored name
                // is kept: only the index run knows whether it may go.
                $monikers = $this->cachedMonikers($all);

                // ⚠ NO RANK FROM A SINGLE VALIDATOR. A rank is a position in
                // the whole list sorted by stake; mapped alone it read as
                // rank 1. Both writers of this answer (enrichment's
                // enrichByOperator() and the wallet seed's upsert()) write
                // only the fields present, so leaving it out keeps the rank
                // the index run stored. Same rule as ThorchainFetcher.
                $mapped = $this->mapValidator(
                    $v,
                    0,
                    self::voteAccountIndex($all)['votes'][$address] ?? null,
                    $monikers[$address] ?? null,
                    !isset($monikers[$address])
                );
                unset($mapped['voting_power_rank']);

                return $mapped;
            }
        }

        return [];
    }

    /**
     * Delegation discovery requires getProgramAccounts against the stake
     * program, which is disabled on public mainnet-beta RPC. Deferred until
     * a paid RPC (Helius/QuickNode) is wired in.
     *
     * @return array<int, array{validator_address: string, shares?: string|null, amount?: float|null}>
     */
    public function fetch_delegations(string $delegatorAddress): array
    {
        return [];
    }

    // ══════════════════════════════════════════════════════════════════
    // HOLDINGS (per-wallet NFT ownership)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Count NFTs held in a specific collection. Client-side filters from
     * getAssetsByOwner rather than using searchAssets — safer compatibility
     * across DAS providers, and the HoldingsService cache means the cost
     * lands once per refresh window, not per gate check.
     *
     * Pagination: walks pages up to PAGE_CAP × LIMIT_PER_PAGE assets.
     * Earlier versions hardcoded `page=1` which silently undercounted
     * whale wallets — a holder of the target collection whose assets
     * didn't surface in the first 1000 results would fail the gate.
     * Cap exists so a malicious wallet stuffed with millions of assets
     * can't run our RPC budget into the ground.
     *
     * Returns an EXACT count or null — see count_holdings_evidence() for the
     * lower bound a capped walk can still prove.
     */
    public function count_holdings(string $wallet, string $contract): ?int
    {
        $evidence = $this->count_holdings_evidence($wallet, $contract);

        return ($evidence !== null && $evidence->complete) ? $evidence->count : null;
    }

    /** Worst case: every page of the walk. */
    public function max_requests_per_evidence_read(): int
    {
        return self::COUNT_PAGE_CAP;
    }

    /**
     * PR 7.14: the count WITH whether the walk saw the whole wallet.
     *
     *   - exact    → the walk reached a short page (the real end);
     *   - atLeast  → the walk stopped at COUNT_PAGE_CAP with the last page
     *                still full, so the target may sit on the next page. It
     *                used to return this partial number as if it were the
     *                whole answer, and a 0 there revoked a holder;
     *   - null     → a page failed, came back without an `items` list, or
     *                the identifier could not be asked about at all.
     */
    public function count_holdings_evidence(string $wallet, string $contract): ?HoldingsCount
    {
        // ── PR 5b: THIS IS WHERE THE DEFECT LIVED ───────────────────────
        // `$target = strtolower($contract)` compared a case-FOLDED value
        // against DAS `grouping[].group_value`, which is a real base58
        // mint. Base58 is case-sensitive, so a folded mint is a different
        // key and the comparison could never be true. Worse, the eight
        // production Solana gates stored a Magic Eden SYMBOL there, which
        // is not an address in any casing.
        //
        // Either way the loop below ran to completion and returned a REAL
        // `0` — and a real 0 is not "we could not check", it is "you own
        // none". `HoldingsService::eligibilityVerdict` turned that into
        // INELIGIBLE, and the revoke sweep treats INELIGIBLE as grounds to
        // EVICT. A question with no valid answer was being reported as a
        // confident negative about a member.
        //
        // So the identifier is validated FIRST. If it is not a real
        // 32-byte Solana key, this returns null (UNKNOWN) rather than
        // walking the wallet to arrive at a meaningless zero. Null is the
        // established "could not verify" signal on this interface and
        // every caller already fails safe on it.
        //
        // On the gate path this is belt-and-braces: GateIdentityResolver
        // refuses an unresolved identity before a fetcher is ever built.
        // It matters for the other caller (collection stances), which
        // reaches here with a raw contract value.
        $identity = NftCollectionIdentifier::canonicalize(
            NftCollectionIdentifier::FAMILY_SOLANA,
            $contract
        );

        if (!$identity->isAccepted()) {
            \BCC\Core\Log\Logger::warning(
                '[Solana Fetcher] count_holdings refused a non-canonical collection identifier; '
                . 'returning UNKNOWN rather than a meaningless zero',
                ['reason' => $identity->reason()]
            );

            return null;
        }

        $target  = $identity->canonical();
        $count   = 0;
        $page    = 1;
        $limit   = self::COUNT_PAGE_LIMIT;
        $maxPage = self::COUNT_PAGE_CAP;
        // True until a page proves the walk reached the wallet's real end.
        $cutOff  = true;

        while ($page <= $maxPage) {
            // dasItems returns null on a failed call (WP_Error, non-200,
            // JSON-RPC error envelope, unparseable body) AND on a `result`
            // that carries no `items` list — a response we do not understand
            // is not an empty wallet. A SUCCESSFUL "owns nothing" response
            // yields an EMPTY ARRAY.
            $items = $this->dasItems([
                'ownerAddress'   => $wallet,
                'displayOptions' => ['showCollectionMetadata' => false],
                'limit'          => $limit,
                'page'           => $page,
            ]);

            if ($items === null) {
                // Provider error. Any count accumulated so far is a
                // partial walk we can't trust — surface UNKNOWN so the
                // caller fails open (never revoke / never false-negative
                // a gate on a transient RPC failure).
                return null;
            }

            if ($items === []) {
                // Successful response, no (more) assets — genuine end.
                $cutOff = false;
                break;
            }

            foreach ($items as $raw) {
                $asset = (object) $raw;
                foreach ((array) ($asset->grouping ?? []) as $g) {
                    $g = (object) $g;
                    // Chain-aware equality through the one shared rule.
                    // `$target` is already canonical (validated above), so
                    // this only canonicalises the provider's value.
                    if (($g->group_key ?? '') === 'collection'
                        && NftCollectionIdentifier::matches(
                            NftCollectionIdentifier::FAMILY_SOLANA,
                            $target,
                            (string) ($g->group_value ?? '')
                        )
                    ) {
                        $count++;
                        break;
                    }
                }
            }

            // DAS returns up to `limit` items per page. A short page
            // means we're at the end of the wallet's assets.
            if (count($items) < $limit) {
                $cutOff = false;
                break;
            }
            $page++;
        }

        // Stopped at the page ceiling with the last page still full: what was
        // counted is real, but the rest of the wallet was never read.
        return $cutOff
            ? HoldingsCount::atLeast($count)
            : HoldingsCount::exact($count);
    }

    /**
     * One DAS `getAssetsByOwner` page as a LIST of assets, or null.
     *
     * {@see rpcCall()} hands back `result` itself when it has no `items`,
     * which is right for its other callers (e.g. `getVoteAccounts`) but means
     * a DAS response missing its `items` list would be iterated as if its
     * scalar fields were assets. For ownership, that response did not answer
     * the question, so it is null here.
     *
     * @param array<string, mixed> $params
     * @return list<mixed>|null
     */
    private function dasItems(array $params): ?array
    {
        $result = $this->rpcResult('getAssetsByOwner', $params);
        if (!is_array($result) || !array_key_exists('items', $result)) {
            return null;
        }

        $items = $result['items'];

        return (is_array($items) && array_is_list($items)) ? $items : null;
    }

    /**
     * Enumerate per-asset NFT holdings for a wallet.
     *
     * Cursor is the DAS page number as a string. Filters out fungibles
     * (token_standard != NFT) since the gallery view is NFT-specific.
     *
     * A non-array `rpcCall` result means the DAS query FAILED (transport,
     * non-200, breaker-open, malformed JSON-RPC) — that returns
     * `complete: false`, never a silent empty page. Before this flag existed
     * the failure was shaped exactly like "this wallet owns no NFTs" and the
     * caller cached it for 24h.
     *
     * PR 7.14: a `result` without an `items` list is also a failure, and a
     * page that drops an asset whose interface is neither a known NFT nor a
     * known non-NFT (e.g. `MplCoreAsset`) is `complete: false` — the list may
     * be missing a holding, so it cannot stand in for "owns none". Nothing
     * here reads a cache, so `served_from_cache` is always false.
     *
     * `read_failed` tells the two apart: true for a page that was not read,
     * false for one that was read and leaves an asset out.
     *
     * @return array{items: list<array{contract_address: string, token_id: string, chain_id: int, collection_name: ?string, name: ?string, image_url: ?string, metadata_uri: ?string, token_standard: ?string}>, truncated: bool, cursor: ?string, complete: bool, served_from_cache: bool, read_failed: bool}
     */
    public function list_holdings(string $wallet, ?string $cursor = null): array
    {
        $page  = max(1, (int) ($cursor ?: 1));
        $limit = 500;

        $items = $this->dasItems([
            'ownerAddress'   => $wallet,
            'displayOptions' => ['showCollectionMetadata' => true],
            'limit'          => $limit,
            'page'           => $page,
        ]);

        if ($items === null) {
            return ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => false, 'served_from_cache' => false, 'read_failed' => true];
        }

        $chainId  = (int) $this->chain->id;
        $complete = true;

        $result = [];
        foreach ($items as $raw) {
            $asset = (object) $raw;

            $iface = $asset->interface ?? '';
            if (!in_array($iface, self::LIST_NFT_INTERFACES, true)) {
                if (!in_array($iface, self::LIST_NON_NFT_INTERFACES, true)) {
                    // Not rendered, and not known to be a non-NFT either.
                    $complete = false;
                }
                continue;
            }

            $collectionAddr = null;
            $collectionName = null;
            foreach ($asset->grouping ?? [] as $g) {
                $g = (object) $g;
                if (($g->group_key ?? '') === 'collection') {
                    $collectionAddr = $g->group_value ?? null;
                    if (isset($g->collection_metadata)) {
                        $collectionName = ((object) $g->collection_metadata)->name ?? null;
                    }
                    break;
                }
            }

            $content  = (object) ($asset->content ?? []);
            $metadata = (object) ($content->metadata ?? []);

            $imageUrl = null;
            $files    = $content->files ?? [];
            if (is_array($files) && !empty($files)) {
                $first    = (object) $files[0];
                $imageUrl = $first->cdn_uri ?? $first->uri ?? null;
            }
            if (!$imageUrl && isset($metadata->image)) {
                $imageUrl = $metadata->image;
            }

            $result[] = [
                'contract_address' => $collectionAddr ?? (string) ($asset->id ?? ''),
                'token_id'         => (string) ($asset->id ?? ''),
                'chain_id'         => $chainId,
                'collection_name'  => $collectionName,
                'name'             => $metadata->name ?? null,
                'image_url'        => is_string($imageUrl) ? $imageUrl : null,
                'metadata_uri'     => isset($content->json_uri) ? (string) $content->json_uri : null,
                'token_standard'   => 'Metaplex',
            ];
        }

        $truncated = count($items) >= $limit;

        return [
            'items'             => $result,
            'truncated'         => $truncated,
            'cursor'            => $truncated ? (string) ($page + 1) : null,
            'complete'          => $complete,
            'served_from_cache' => false,
            'read_failed'       => false,
        ];
    }

    /**
     * Fetch all active validators sorted by stake descending.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch_all_validators(?ProviderOutcomeReceipt $outcome = null): array
    {
        $accounts = $this->getVoteAccounts($outcome);

        if (empty($accounts)) {
            return [];
        }

        // Sort by activatedStake descending for rank. Never a raw provider
        // value into bccomp(): see StakeAmount::sortable().
        usort($accounts, static function (array $a, array $b): int {
            return StakeAmount::compareDesc($a, $b, 'activatedStake');
        });

        // Each identity's vote account, or null where it can't be trusted
        // (see voteAccountIndex()). An identity naming 2+ vote accounts is
        // counted, never resolved by picking one.
        $voteIndex = self::voteAccountIndex($accounts);
        $this->countNewlySharedIdentities($voteIndex['shared']);

        // Names are best effort and NEVER part of whether the index succeeded:
        // null (any failure) keeps every stored name, see validatorMonikers().
        $monikers = $this->validatorMonikers($accounts);

        $results = [];
        foreach ($accounts as $rank => $v) {
            $node = (string) ($v['nodePubkey'] ?? '');
            $vote = $v['votePubkey'] ?? null;
            // The last three are for SolanaRowDecision only; it takes them out
            // again. own_vote_account is this entry's, also when its identity
            // names several.
            $results[] = $this->mapValidator(
                $v,
                $rank,
                $voteIndex['votes'][$node] ?? null,
                $monikers[$node] ?? null,
                $monikers === null
            ) + [
                'own_vote_account' => is_string($vote) && Base58::decodedLength($vote) === 32 ? $vote : '',
                'epoch_credits'    => $v['epochCredits'] ?? null,
                'name_published'   => isset($monikers[$node]),
            ];
        }

        return $results;
    }

    /**
     * Enrich a validator. All data comes in one getVoteAccounts call,
     * so this just re-fetches from the cached set.
     *
     * Only from the entry of the vote account stored for it, and only while
     * that one still names $address: whether anything else is the same
     * validator is for the index run to decide.
     *
     * @return array<string, mixed>
     */
    public function enrich_validator(string $address, ?object $existingRow = null): array
    {
        $vote = $existingRow->vote_account ?? null;

        return !is_string($vote) || $vote === '' ? [] : $this->mapListed(
            static fn (array $v): bool => ($v['votePubkey'] ?? null) === $vote && ($v['nodePubkey'] ?? null) === $address
        );
    }

    // ══════════════════════════════════════════════════════════════════
    // COLLECTIONS (existing functionality)
    // ══════════════════════════════════════════════════════════════════

    /**
     * Fetch NFT collections associated with a Solana wallet.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch_collections(string $walletAddress, int $chainId = 0): array
    {
        $chainId = $chainId ?: (int) $this->chain->id;

        $assets = $this->rpcCall('getAssetsByOwner', [
            'ownerAddress'   => $walletAddress,
            'displayOptions' => ['showCollectionMetadata' => true],
            'limit'          => 500,
            'page'           => 1,
        ]);

        if (!is_array($assets)) {
            return [];
        }

        $collections = [];

        foreach ($assets as $asset) {
            $asset = (object) $asset;
            $grouping = $asset->grouping ?? [];

            $collectionAddr = null;
            foreach ($grouping as $g) {
                $g = (object) $g;
                if (($g->group_key ?? '') === 'collection' && !empty($g->group_value)) {
                    $collectionAddr = $g->group_value;
                    break;
                }
            }

            if (!$collectionAddr) {
                continue;
            }

            // PR 5b: the dedupe key is the CANONICAL identity, not
            // `strtolower($collectionAddr)`. Folding here merged two
            // genuinely distinct mints that differ only by case into one
            // bucket, and the surviving row's `contract_address` was
            // whichever asset happened to be walked first.
            //
            // A value DAS reports that is not a real 32-byte key is skipped
            // rather than keyed on: it cannot identify a collection, so
            // carrying it forward would only put another alias row into the
            // collections table — the very thing this PR is cleaning up.
            $keyIdentity = NftCollectionIdentifier::canonicalize(
                NftCollectionIdentifier::FAMILY_SOLANA,
                (string) $collectionAddr
            );

            if (!$keyIdentity->isAccepted()) {
                continue;
            }

            $key = $keyIdentity->canonical();

            if (!isset($collections[$key])) {
                $collMeta = null;
                foreach ($grouping as $g) {
                    $g = (object) $g;
                    if (($g->group_key ?? '') === 'collection' && isset($g->collection_metadata)) {
                        $collMeta = (object) $g->collection_metadata;
                        break;
                    }
                }

                // ── ⚠ PR 7: NO MARKET DATA, AND NO SIZE FROM SAMPLING ────
                // `floor_currency` used to be the hardcoded literal 'SOL'. It
                // was never an observation — it described the chain, and it
                // made an empty column look populated. Every market key is
                // now explicitly null and the retirement migration clears the
                // rows that already carry the old constant.
                //
                // `total_supply` stays NULL on Solana by design: the only way
                // to count it here is to paginate every asset in the
                // collection, which is an unbounded provider loop. An unknown
                // count is unknown; it is not zero and it is not a guess.
                //
                // ⚠ Name/symbol come from `$collMeta` — the COLLECTION-level
                // grouping metadata — never from an arbitrary member token.
                // `$asset->content->metadata` describes ONE NFT, so using it
                // for the collection would let a single deviant token rename
                // the whole collection. The fallback is deliberately absent.
                $collections[$key] = [
                    'contract_address'   => $collectionAddr,
                    'collection_name'    => CollectionMetadataRules::sanitizeName($collMeta->name ?? null),
                    'collection_symbol'  => CollectionMetadataRules::sanitizeSymbol($collMeta->symbol ?? null),
                    'chain_id'           => $chainId,
                    'token_standard'     => 'Metaplex',
                    'total_supply'       => null,
                    'floor_price'        => null,
                    'floor_currency'     => null,
                    'total_volume'       => null,
                    'unique_holders'     => null,
                    'listed_percentage'  => null,
                    'royalty_percentage' => null,
                    'metadata_storage'   => null,
                    '_count'             => 0,
                ];

                $uri = $asset->content->json_uri ?? '';
                if (str_contains($uri, 'arweave.net')) {
                    $collections[$key]['metadata_storage'] = 'arweave';
                } elseif (str_contains($uri, 'ipfs') || str_contains($uri, 'nftstorage.link')) {
                    $collections[$key]['metadata_storage'] = 'ipfs';
                }
            }

            $collections[$key]['_count']++;
        }

        $result = [];
        foreach ($collections as $coll) {
            unset($coll['_count']);
            $result[] = $coll;
        }

        return $result;
    }

    // ══════════════════════════════════════════════════════════════════
    // TOP COLLECTIONS (Magic Eden API v2)
    // ══════════════════════════════════════════════════════════════════

    /**
     * RETIRED as a collection-identity source (PR 5a).
     *
     * ── WHAT THIS USED TO DO, AND WHY IT WAS WRONG ──────────────────────
     * It fetched Magic Eden's `popular_collections` and wrote each item's
     * `symbol` — a marketplace slug like `mad_lads` — straight into
     * `contract_address`, the column that defines a collection's identity.
     * A symbol is not a mint. The endpoint returns no mint at all, so there
     * was never anything correct to store.
     *
     * The consequence is structural, not incidental. Any alias-backed
     * Solana holder gate is ineligible BY CONSTRUCTION: a symbol can never
     * equal the mint that Solana DAS reports in `grouping[].group_value`, so
     * {@see count_holdings} returns 0 for every wallet — and 0 is a REAL
     * count, so the holder gate reads INELIGIBLE rather than UNKNOWN, which
     * is indistinguishable from "you don't hold it".
     *
     * This affects any environment containing alias-backed Solana gates.
     * Prevalence per environment is an operational question, not an
     * invariant, so the measured counts live in the PR 5a handoff rather
     * than here. Repair is PR 5b.
     *
     * ── WHY IT RETURNS [] RATHER THAN BEING FIXED HERE ──────────────────
     * Resolving a symbol to its real collection mint needs an authoritative
     * source and a decision about one-to-many mappings; that is PR 5b's
     * work, gated on separate approval. Until then this method must not be
     * able to create an identity, so it creates nothing.
     *
     * The request body is DELETED rather than commented out or left behind
     * as an unused private method — a retired path that still exists is a
     * path that gets called again. `git log` is the record of what it did.
     *
     * `popular_collections` remains legitimate as alias / curated-feed
     * information. It is simply not an identity source, and this method's
     * only contract was to supply rows to
     * {@see \BCC\Trust\Onchain\Repositories\CollectionRepository::bulkUpsert}.
     *
     * Containment is deliberately in two independent layers: this method
     * returns nothing, AND `bulkUpsert` refuses any row whose identifier the
     * canonical service rejects. Re-arming a caller cannot reintroduce the
     * bug on its own.
     *
     * NOTE ON REACHABILITY: as of PR 5a this method has NO production
     * caller. `bcc_index_collections` is retired and unscheduled, and
     * `ChainSweepActions` has no collection step. It stays on
     * {@see \BCC\Trust\Onchain\Contracts\FetcherInterface}, which is why
     * hardening it matters — the interface keeps it one call site away from
     * returning.
     *
     * @param int $limit Ignored. Retained for interface compatibility.
     * @return array<int, array<string, mixed>> Always empty.
     */
    public function fetch_top_collections(int $limit = 100): array
    {
        \BCC\Core\Log\Logger::info(
            '[Solana Fetcher] fetch_top_collections is retired as an identity source; Magic Eden symbols are not collection mints (PR 5a). Returning no rows.',
            ['chain_id' => (int) $this->chain->id]
        );

        return [];
    }

    // ══════════════════════════════════════════════════════════════════
    // INTERNAL
    // ══════════════════════════════════════════════════════════════════

    /**
     * Get all vote accounts (cached per PHP process).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getVoteAccounts(?ProviderOutcomeReceipt $outcome = null): array
    {
        $cacheKey = $this->rpcUrl();
        if (isset(self::$voteAccountsCache[$cacheKey])) {
            return self::$voteAccountsCache[$cacheKey];
        }

        $result = $this->rpcCall('getVoteAccounts', [], $outcome);

        if (!is_array($result)) {
            self::$voteAccountsCache[$cacheKey] = [];
            return [];
        }

        // Merge current (active) and delinquent (inactive) into one list.
        $current    = $result['current'] ?? [];
        $delinquent = $result['delinquent'] ?? [];

        // ⚠ F-66: COMPLETE OR EMPTY. Both lists must be lists of vote-account
        // objects that carry the node pubkey mapValidator() keys on. Anything
        // else is unreadable as a whole: the marking loop below threw on a
        // string item and array_merge() on a non-array — Errors, which used to
        // escape the index run's per-chain catch and abort every later chain.
        // `[]` is the run's partial signal. Cached for the process like any
        // other failure here, so the enrichment calls that share this set do
        // not re-fetch a failing provider.
        if (!self::isVoteAccountList($current) || !self::isVoteAccountList($delinquent)) {
            \BCC\Core\Log\Logger::warning('[Solana Fetcher] unreadable getVoteAccounts response; index treated as incomplete');
            self::$voteAccountsCache[$cacheKey] = [];
            return [];
        }

        // Mark delinquent validators.
        foreach ($delinquent as &$v) {
            $v['_delinquent'] = true;
        }
        unset($v);

        self::$voteAccountsCache[$cacheKey] = array_merge($current, $delinquent);
        return self::$voteAccountsCache[$cacheKey];
    }

    /**
     * F-66: is this a list of vote-account objects, each with a non-empty
     * string `nodePubkey` (the id mapValidator() keys on)? An empty list is
     * a real answer (no delinquent validators).
     */
    private static function isVoteAccountList(mixed $list): bool
    {
        if (!is_array($list) || !array_is_list($list)) {
            return false;
        }
        foreach ($list as $item) {
            if (!is_array($item) || !is_string($item['nodePubkey'] ?? null) || $item['nodePubkey'] === '') {
                return false;
            }
        }
        return true;
    }

    /** Per chain: the identities found shared on the previous run (not autoloaded). */
    private const SHARED_IDENTITIES_OPTION = 'bcc_solana_shared_identities_';

    /**
     * F-550 (security S3): an identity naming more than one vote account is
     * COUNTED when it becomes shared, not on every run it stays shared, so a
     * persistent one can't keep DegradationAlerter tripped.
     *
     * The previous run's set is kept per chain and replaced each run, so an
     * identity that stops being shared and comes back is counted again. It's
     * logged on every run while any identity is shared.
     *
     * @param list<string> $shared
     */
    private function countNewlySharedIdentities(array $shared): void
    {
        $option   = self::SHARED_IDENTITIES_OPTION . (int) $this->chain->id;
        $stored   = get_option($option, []);
        $previous = is_array($stored) ? array_values(array_map('strval', $stored)) : [];
        $new      = array_values(array_diff($shared, $previous));

        foreach ($new as $ignored) {
            \BCC\Core\Observability\DegradationMetrics::record('validator_index', 'solana_shared_identity');
        }
        if ($shared !== []) {
            \BCC\Core\Log\Logger::warning('[Solana Fetcher] identities naming more than one vote account; none of them is picked', [
                'count' => count($shared),
                'new'   => count($new),
            ]);
        }

        sort($shared);
        sort($previous);
        if ($shared !== $previous) {
            update_option($option, $shared, false);
        }
    }

    /**
     * F-550: each identity's vote account, from one getVoteAccounts set.
     *
     * A claim reads the validator's authorities (the vote account's withdraw
     * authority, and its current node key) from the vote account stored on
     * the row, so the value must be unambiguous. It fills a row that has none;
     * a stored one is never replaced from here (SolanaRowDecision). An
     * identity maps to null when:
     *   - its entry's `votePubkey` doesn't decode to a 32-byte key; or
     *   - it names more than one vote account in the set. BCC never picks
     *     one; such identities are also listed in `shared`.
     *
     * @param array<int, array<string, mixed>> $accounts
     * @return array{votes: array<string, string|null>, shared: list<string>}
     */
    private static function voteAccountIndex(array $accounts): array
    {
        /** @var array<string, array<string, true>> $seen identity → its distinct vote accounts ('' = unreadable) */
        $seen = [];
        foreach ($accounts as $v) {
            $node = (string) ($v['nodePubkey'] ?? '');
            $vote = $v['votePubkey'] ?? null;
            $vote = is_string($vote) && Base58::decodedLength($vote) === 32 ? $vote : '';
            $seen[$node][$vote] = true;
        }

        $votes  = [];
        $shared = [];
        foreach ($seen as $node => $distinct) {
            $node = (string) $node;
            if (count($distinct) > 1) {
                $votes[$node] = null;
                $shared[]     = $node;
                continue;
            }
            $only         = (string) array_key_first($distinct);
            $votes[$node] = $only !== '' ? $only : null;
        }

        return ['votes' => $votes, 'shared' => $shared];
    }

    /**
     * Map a Solana vote account to the standard validator schema.
     *
     * `vote_account` is always set (null where voteAccountIndex() couldn't
     * trust one). ValidatorRepository::bulkUpsert() never clears or replaces
     * a stored one with it.
     *
     * @param array<string, mixed> $v
     * @return array<string, mixed>
     */
    private function mapValidator(array $v, int $rank, ?string $voteAccount, ?string $name = null, bool $keepMoniker = false): array
    {
        $nodePubkey    = is_string($v['nodePubkey'] ?? null) ? $v['nodePubkey'] : '';
        $activatedStake = (float) ($v['activatedStake'] ?? 0) / 1e9; // lamports → SOL
        $commission    = (float) ($v['commission'] ?? 0);
        $isDelinquent  = !empty($v['_delinquent']);

        // Moniker: the name the operator published (cleaned, see
        // SolanaValidatorNames), else the truncated pubkey.
        $moniker = $nodePubkey;
        if (strlen($moniker) > 16) {
            $moniker = substr($moniker, 0, 6) . '...' . substr($moniker, -4);
        }
        if ($name !== null) {
            $moniker = $name;
        }

        return [
            'operator_address'  => $nodePubkey,
            'chain_id'          => (int) $this->chain->id,
            'moniker'           => $moniker,
            'status'            => $isDelinquent ? 'inactive' : 'active',
            'commission_rate'   => $commission,
            'total_stake'       => round($activatedStake, 6),
            'self_stake'        => null,
            'delegator_count'   => null,
            // No uptime figure for Solana. getVoteAccounts() reports whether a
            // validator is voting (the status above) but not how much of its
            // time it was up, and the figure this field used to carry (99.0
            // for any validator with recent credits, 0.0 for a delinquent one)
            // was a guess dressed as a measurement. Null means "not measured";
            // readers already show that as no figure. Status says active or not.
            'uptime_30d'        => null,
            'jailed_count'      => 0,
            'voting_power_rank' => $rank + 1,
            'vote_account'      => $voteAccount,
            // True when the names could not be read this run: the repository
            // then leaves a stored moniker exactly as it is (a new row still
            // starts from the short address above).
            'keep_moniker'      => $keepMoniker,
        ];
    }

    /**
     * What to store as each listed validator's moniker, or null when the names
     * could not be read (every stored name is then kept).
     *
     * ⚠ FAIL CLOSED AND ISOLATED. A refused, failed or empty read returns null
     * and logs ONE line; it never throws, never fails the index run, and never
     * charges or opens the chain's circuit breaker (the read is made with no
     * chain id, so ApiRetry has no breaker to charge, and a resting breaker
     * skips the read instead). A provider that serves the vote accounts but
     * refuses this call therefore loses names only.
     *
     * One log line per run, always starting `[Solana names]`:
     *   `named N of M` on success, `names unavailable (<reason>)` otherwise.
     *
     * @param  array<int, array<string, mixed>> $accounts the vote-account set
     * @return array<string, string>|null identity => moniker
     */
    private function validatorMonikers(array $accounts): ?array
    {
        $identities = self::identitiesOf($accounts);
        $chainId    = (int) $this->chain->id;
        $key        = self::NAMES_CACHE_PREFIX . $chainId;

        $cached = get_transient($key);
        $source = 'cache';
        $stats  = null;

        if (is_array($cached) && ($cached['failed'] ?? false) === true) {
            \BCC\Core\Log\Logger::warning('[Solana names] names unavailable (an earlier read failed, not retried yet); stored names kept');
            return null;
        }

        // An entry written before the pictures were kept is read again.
        if (is_array($cached) && is_array($cached['raw'] ?? null) && is_array($cached['logos'] ?? null)) {
            $stats = $cached;
        } else {
            $source = 'chain';
            if ($chainId > 0 && OnchainCircuitBreaker::isResting($chainId)) {
                \BCC\Core\Log\Logger::warning('[Solana names] names unavailable (provider resting); stored names kept');
                return null;
            }

            // chain_id 0 on purpose: see the note above.
            $result = $this->rpcResult(
                'getProgramAccounts',
                [SolanaValidatorNames::CONFIG_PROGRAM, ['encoding' => 'jsonParsed']],
                null,
                true
            );
            $parsed = SolanaValidatorNames::fromConfigAccounts($result);
            if ($parsed === null) {
                set_transient($key, ['failed' => true], self::NAMES_FAILED_TTL);
                \BCC\Core\Log\Logger::warning('[Solana names] names unavailable (read refused, failed or empty); stored names kept');
                return null;
            }

            // EVERY published name, not only this run's validators: one that
            // is listed later in the day must find its name here, or its
            // stored name would be overwritten with the short address.
            $stats = [
                'raw'       => $parsed['names'],
                'logos'     => $parsed['logos'],
                'accounts'  => $parsed['accounts'],
                'ambiguous' => $parsed['ambiguous'],
            ];
            set_transient($key, $stats, self::NAMES_TTL);
        }

        /** @var array<string, string> $raw */
        $raw      = $stats['raw'];
        $resolved = SolanaValidatorNames::resolve($raw, $identities);

        \BCC\Core\Log\Logger::info(sprintf(
            '[Solana names] named %d of %d (source=%s, info_accounts=%d, ambiguous=%d, shared=%d, rejected=%d)',
            count($resolved['monikers']),
            count($identities),
            $source,
            (int) ($stats['accounts'] ?? 0),
            (int) ($stats['ambiguous'] ?? 0),
            $resolved['shared'],
            $resolved['rejected']
        ));

        return $resolved['monikers'];
    }

    /**
     * What this chain's operators published for a picture, from the last name
     * read. Never reads the chain: empty until the index run has read names,
     * and again once that answer has expired.
     *
     * @return array<string, array{icon: string, keybase: string}> identity => sources
     */
    public static function publishedLogoSources(int $chainId): array
    {
        $cached = get_transient(self::NAMES_CACHE_PREFIX . $chainId);
        if (!is_array($cached) || !is_array($cached['logos'] ?? null)) {
            return [];
        }

        /** @var array<string, array{icon: string, keybase: string}> $logos */
        $logos = $cached['logos'];

        return $logos;
    }

    /**
     * Every name published on this chain, from the last name read: as written
     * by its operator, NOT made safe to show (SolanaValidatorNames::resolve()
     * does that). Never reads the chain: empty until the index run has read
     * names, and again once that answer has expired.
     *
     * @return array<string, string> identity => raw name
     */
    public static function publishedNames(int $chainId): array
    {
        $cached = get_transient(self::NAMES_CACHE_PREFIX . $chainId);
        if (!is_array($cached) || !is_array($cached['raw'] ?? null)) {
            return [];
        }

        /** @var array<string, string> $raw */
        $raw = $cached['raw'];

        return $raw;
    }

    /**
     * The monikers from the cached names only, with no read. Null when there
     * is no usable cache (the caller then keeps the stored name).
     *
     * @param  array<int, array<string, mixed>> $accounts
     * @return array<string, string>|null
     */
    private function cachedMonikers(array $accounts): ?array
    {
        $cached = get_transient(self::NAMES_CACHE_PREFIX . (int) $this->chain->id);
        if (!is_array($cached) || !is_array($cached['raw'] ?? null)) {
            return null;
        }

        /** @var array<string, string> $raw */
        $raw = $cached['raw'];

        return SolanaValidatorNames::resolve($raw, self::identitiesOf($accounts))['monikers'];
    }

    /**
     * @param  array<int, array<string, mixed>> $accounts
     * @return list<string>
     */
    private static function identitiesOf(array $accounts): array
    {
        $identities = [];
        foreach ($accounts as $v) {
            $node = $v['nodePubkey'] ?? null;
            if (is_string($node) && $node !== '') {
                $identities[$node] = $node;
            }
        }

        return array_values($identities);
    }

    /**
     * Make a JSON-RPC call to the Solana RPC endpoint.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function rpcCall(string $method, array $params, ?ProviderOutcomeReceipt $outcome = null): ?array
    {
        $result = $this->rpcResult($method, $params, $outcome);
        if (!is_array($result)) {
            return null;
        }

        if (isset($result['items']) && is_array($result['items'])) {
            return $result['items'];
        }

        return $result;
    }

    /**
     * The decoded JSON-RPC `result`, untouched, or null on any failure.
     *
     * Split out of {@see rpcCall()} (whose behaviour is unchanged) so the DAS
     * ownership walk can tell a `result` WITH an `items` list from one
     * without — see {@see dasItems()}.
     *
     * @param array<int|string, mixed> $params JSON-RPC params: by name (DAS) or by position
     * @return mixed
     */
    private function rpcResult(string $method, array $params, ?ProviderOutcomeReceipt $outcome = null, bool $breakerFree = false)
    {
        $chainId  = (int) $this->chain->id;
        $body     = wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);

        $options = ['label' => 'Solana RPC ' . $method, 'chain_id' => $chainId, 'outcome' => $outcome];
        if ($breakerFree) {
            // NO chain id: ApiRetry then has no breaker to charge or credit,
            // so an optional read (the validator names) that a provider
            // refuses cannot rest the chain the index run depends on. One
            // retry only.
            $options['chain_id']    = 0;
            $options['max_retries'] = 1;
        }

        $response = ApiRetry::post($this->rpcUrl(), [
            'timeout'   => self::HTTP_TIMEOUT,
            'headers'   => ['Content-Type' => 'application/json'],
            'body'      => $body,
            'sslverify' => true,
        ], $options);

        if (is_wp_error($response)) {
            \BCC\Core\Log\Logger::error('[Solana Fetcher] RPC error for ' . $method . ': ' . $response->get_error_message());
            return null;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            \BCC\Core\Log\Logger::error('[Solana Fetcher] HTTP ' . $code . ' for ' . $method);
            return null;
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);

        // JSON-RPC error envelope ({jsonrpc, id, error}) arrives with HTTP 200
        // from most RPC providers — the HTTP layer looks healthy while the
        // method itself is unsupported or the params were rejected. Detect
        // this here so callers get a meaningful null instead of silently
        // treating an error body as "empty result".
        //
        // Specifically important for DAS methods (getAssetsByOwner): the
        // default public RPC does NOT implement DAS and returns
        // code=-32601 ("Method not found"). Without this check, Solana
        // collections silently resolve to [] forever against default config.
        if (is_array($json) && isset($json['error'])) {
            $code    = (int) ($json['error']['code'] ?? 0);
            // The provider's own words, which may repeat the request. Also kept
            // in an option by markDasUnsupported() below.
            $message = LogText::clean((string) ($json['error']['message'] ?? 'unknown RPC error'));
            // ⚠ The endpoint reaches a LOG here, so it gets the deny-by-default
            // description — scheme + host and nothing else. The previous
            // query-only redaction wrote path-embedded credentials into logs.
            \BCC\Core\Log\Logger::warning(sprintf(
                '[Solana Fetcher] RPC %s returned error %d: %s (endpoint=%s)',
                $method, $code, $message, EndpointDescriptor::display($this->rpcUrl())
            ));

            // Method-not-found / method-not-supported on DAS-family calls
            // means the endpoint is fundamentally incompatible with this
            // feature — surface it so operators know to configure a
            // DAS-capable RPC (Helius, QuickNode, etc).
            if (in_array($code, [-32601, -32603], true)
                && str_starts_with($method, 'getAssets')
            ) {
                // ⚠ The RAW endpoint is passed in deliberately.
                // markDasUnsupported() derives BOTH the display description and
                // the comparison identity from it, and the identity needs the
                // whole URL. Pre-redacting here is what forced display and
                // identity to be the same lossy string in the first place.
                self::markDasUnsupported($chainId, $this->rpcUrl(), $code, $message);
            }
            return null;
        }

        if (!is_array($json) || !isset($json['result'])) {
            return null;
        }

        return $json['result'];
    }

    /**
     * Flag a chain+endpoint combination as DAS-unsupported so the admin
     * Settings page can surface the misconfiguration. We never call this
     * for the happy path, so the option is only written when an actual
     * "method not found" response is observed — avoiding a false-positive
     * that would alarm operators running DAS-capable RPCs.
     */
    private static function markDasUnsupported(int $chainId, string $rpcUrl, int $code, string $message): void
    {
        // ⚠⚠⚠ TWO FIELDS, TWO JOBS. This used to store one `rpc_url` that was
        // BOTH rendered on the admin Settings page AND compared by
        // NftProviderReadiness to decide whether the mark still applied. One
        // value cannot serve both: rendering wants it as lossy as possible,
        // comparison wants it exact. The old compromise masked only the query
        // string, so a path-embedded credential — Alchemy's and QuickNode's
        // shape — was rendered verbatim in admin HTML.
        //
        //   endpoint_display  scheme://host. Safe to render. Useless to compare.
        //   endpoint_id       site-keyed HMAC over the whole URL. Compares
        //                     exactly. NEVER rendered, logged or exported.
        update_option(
            HeliusEndpoint::dasUnsupportedOptionKey($chainId),
            [
                'endpoint_display' => EndpointDescriptor::display($rpcUrl),
                'endpoint_id'      => EndpointDescriptor::identity($rpcUrl),
                'code'             => $code,
                'message'          => $message,
                'detected_at'      => time(),
            ],
            false
        );
    }

    // ⚠⚠⚠ `redactRpcUrl()` WAS DELETED, along with
    // `HeliusEndpoint::redactEndpoint()` which it delegated to. Both masked the
    // QUERY STRING only, which left a path-embedded credential — Alchemy's and
    // QuickNode's shape — intact in logs and in admin HTML. Use
    // {@see EndpointDescriptor::display()} for anything an operator or a log
    // will see, and {@see EndpointDescriptor::identity()} for comparison.
    //
    // They are removed rather than deprecated on purpose: a redactor that is
    // safe for one credential shape and silently unsafe for another is worse
    // than no redactor, because callers trust the name.
}
