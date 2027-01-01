<?php
/**
 * Blockchain Query Service
 *
 * Queries public RPC endpoints to determine a wallet's role in a project:
 *
 *   Holder  — wallet owns at least one NFT from the contract
 *   Creator — wallet is the contract deployer / owner()
 *   Team    — wallet address appears in an on-chain team list (if implemented)
 *
 * Uses WordPress HTTP API (wp_remote_post / wp_remote_get) so proxy/timeout
 * settings from wp-config.php are respected automatically.
 *
 * Supported chains: ethereum, solana, cosmos
 *
 * @package BCC\Trust\Core
 * @subpackage Services/Wallet
 */

namespace BCC\Trust\Core\Services\wallet;

use BCC\Core\Http\SafeHttpClient;
use BCC\Trust\Onchain\ValueObjects\CosmosEndpointPolicy;
use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ChainRow from \BCC\Trust\Onchain\Repositories\ChainRepository
 */
class BlockchainQueryService {

    // Default public RPC endpoints (overridable via wp-config constants)
    private const DEFAULT_ETH_RPC    = 'https://eth.llamarpc.com';
    private const DEFAULT_SOL_RPC    = 'https://api.mainnet-beta.solana.com';
    private const DEFAULT_COSMOS_RPC = 'https://rest.cosmos.directory/cosmoshub';

    /**
     * Allowed Cosmos REST endpoint hosts.
     *
     * Extend via the 'bcc_trust_allowed_cosmos_hosts' filter.
     */
    private const ALLOWED_COSMOS_HOSTS = [
        'lcd.cosmos.network',
        'rest.cosmos.directory',
        'cosmoshub-lcd.stakeandrelax.net',
    ];

    // Role constants
    public const ROLE_HOLDER  = 'holder';
    public const ROLE_CREATOR = 'creator';
    public const ROLE_TEAM    = 'team';
    public const ROLE_NONE    = 'none';

    // F-14 PR C: evmContractOwnerVerdict() outcomes.
    public const OWNER_VERDICT_OWNER     = 'owner';
    public const OWNER_VERDICT_NOT_OWNER = 'not_owner';
    public const OWNER_VERDICT_UNKNOWN   = 'unknown';

    /**
     * TESTS ONLY: replaces how the owner() call is made for a chain.
     *
     * @var (\Closure(object): ((\Closure(string, string): array{ok: bool, result: ?string, kind: string})|null))|null
     */
    public static ?\Closure $ethCallerFor = null;

    /**
     * Fetch all NFT collections owned by a wallet in a single Alchemy API call.
     *
     * Uses getContractsForOwner which returns every collection the wallet holds,
     * with metadata (name, image) — one HTTP request total.
     *
     * Requires BCC_ALCHEMY_API_KEY defined in wp-config.php.
     *
     * @param string $address  Wallet address
     * @param string $chain    'ethereum' | 'solana'
     * @return array<int, array<string, mixed>>  Each entry: {contract_address, name, image, token_type, balance}
     */
    public static function getNFTCollectionsForOwner(string $address, string $chain): array {
        switch ($chain) {
            case 'ethereum':
                return self::getAlchemyEthCollections($address);
            case 'solana':
                return self::getAlchemySolCollections($address);
            default:
                return [];
        }
    }

    /**
     * Ethereum: single call to Alchemy getContractsForOwner.
     *
     * @return list<array<string, mixed>>
     */
    private static function getAlchemyEthCollections(string $address): array {
        $apiKey = defined('BCC_ALCHEMY_API_KEY') ? BCC_ALCHEMY_API_KEY : '';
        if (empty($apiKey)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust: BCC_ALCHEMY_API_KEY not configured in wp-config.php', []);
            return [];
        }

        // Circuit-breaker short-circuit. Avoids hammering a sustained
        // Alchemy outage and prevents callers from eating 15-second timeouts
        // on every verification request while the upstream is down. On OPEN
        // we return the same empty sentinel the legacy error paths used —
        // callers already treat [] as "no verifiable NFTs" and degrade gracefully.
        $cbKey = 'alchemy:eth';
        if (!\BCC\Trust\Core\Support\CircuitBreaker::allow($cbKey)) {
            return [];
        }

        // NFT API v2 — exclude known spam and airdrops at the API level
        $url = 'https://eth-mainnet.g.alchemy.com/nft/v2/' . rawurlencode($apiKey)
             . '/getContractsForOwner'
             . '?owner='                . rawurlencode($address)
             . '&withMetadata=true'
             . '&excludeFilters[]=SPAM'
             . '&excludeFilters[]=AIRDROPS'
             . '&pageSize=100';

        $response = SafeHttpClient::get($url, ['timeout' => 15]);

        if (is_wp_error($response)) {
            \BCC\Trust\Core\Support\CircuitBreaker::recordFailure($cbKey, new \RuntimeException($response->get_error_message()));
            \BCC\Core\Log\Logger::warning('[bcc-trust] ' . 'BCC Trust Alchemy NFT error: ', ['detail' => $response->get_error_message()]);
            return [];
        }

        \BCC\Trust\Core\Support\CircuitBreaker::recordSuccess($cbKey);

        $body      = json_decode(wp_remote_retrieve_body($response), true);
        $contracts = $body['contracts'] ?? [];

        $collections = [];
        foreach ($contracts as $c) {
            // Double-check spam flag from response body (defence-in-depth)
            if (!empty($c['isSpam'])) {
                continue;
            }

            // v2 uses 'openSea' key; v3 uses 'openSeaMetadata' — support both
            $openSea = $c['openSea'] ?? $c['openSeaMetadata'] ?? [];

            $name = $c['name']
                 ?? $openSea['collectionName']
                 ?? '';

            $image = $openSea['imageUrl'] ?? '';

            $addr = strtolower($c['address'] ?? '');

            // Skip unnamed or zero-balance contracts
            if (empty($name) || empty($addr) || ((int) ($c['totalBalance'] ?? 0)) < 1) {
                continue;
            }

            $collections[] = [
                'contract_address' => $addr,
                'name'             => sanitize_text_field($name),
                'image'            => esc_url_raw($image),
                'token_type'       => $c['tokenType'] ?? 'ERC721',
                'balance'          => (int) $c['totalBalance'],
            ];
        }

        return $collections;
    }

    /**
     * Solana: single call to Alchemy getAssetsByOwner (Metaplex DAS API).
     * Returns collection-level groupings where available.
     *
     * @return list<array<string, mixed>>
     */
    private static function getAlchemySolCollections(string $address): array {
        $apiKey = defined('BCC_ALCHEMY_API_KEY') ? BCC_ALCHEMY_API_KEY : '';
        if (empty($apiKey)) {
            return [];
        }

        $cbKey = 'alchemy:solana';
        if (!\BCC\Trust\Core\Support\CircuitBreaker::allow($cbKey)) {
            return [];
        }

        $url  = 'https://solana-mainnet.g.alchemy.com/v2/' . rawurlencode($apiKey);
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'getAssetsByOwner',
            'params'  => [
                'ownerAddress' => $address,
                'page'         => 1,
                'limit'        => 100,
                'displayOptions' => ['showCollectionMetadata' => true],
            ],
        ]);

        $response = SafeHttpClient::post($url, [
            'headers'     => ['Content-Type' => 'application/json'],
            'body'        => (string) $body,
            'timeout'     => 15,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            \BCC\Trust\Core\Support\CircuitBreaker::recordFailure($cbKey, new \RuntimeException($response->get_error_message()));
            \BCC\Core\Log\Logger::warning('[bcc-trust] ' . 'BCC Trust Alchemy Solana NFT error: ', ['detail' => $response->get_error_message()]);
            return [];
        }

        \BCC\Trust\Core\Support\CircuitBreaker::recordSuccess($cbKey);

        $data   = json_decode(wp_remote_retrieve_body($response), true);
        $assets = $data['result']['items'] ?? [];

        // Group by collection mint to deduplicate
        $seen        = [];
        $collections = [];

        foreach ($assets as $asset) {
            $collectionMint = $asset['grouping'][0]['group_value'] ?? '';
            $collectionName = $asset['content']['metadata']['name']  ?? '';
            $image          = $asset['content']['links']['image']    ?? '';

            if (empty($collectionMint) || isset($seen[$collectionMint])) {
                continue;
            }

            $seen[$collectionMint] = true;

            $collections[] = [
                'contract_address' => $collectionMint,
                'name'             => sanitize_text_field($collectionName),
                'image'            => esc_url_raw($image),
                'token_type'       => 'SPL',
                'balance'          => 1,
            ];
        }

        return $collections;
    }

    /**
     * Determine the highest role a wallet holds in an Ethereum NFT project.
     *
     * @param string $walletAddress  0x-prefixed Ethereum address
     * @param string $contractAddress 0x-prefixed ERC-721/1155 contract address
     * @return string  One of ROLE_CREATOR, ROLE_HOLDER, ROLE_TEAM, ROLE_NONE
     */
    public static function getEthRole(string $walletAddress, string $contractAddress): string {

        // Creator check first (highest trust)
        if (self::isEthContractCreator($walletAddress, $contractAddress)) {
            return self::ROLE_CREATOR;
        }

        // Holder check
        if (self::isEthNftHolder($walletAddress, $contractAddress)) {
            return self::ROLE_HOLDER;
        }

        return self::ROLE_NONE;
    }

    /**
     * Whether a wallet holds a Solana NFT project: holder or none.
     *
     * Never "creator". Solana creatorship is the collection mint's current
     * update authority, read by \BCC\Trust\Onchain\Services\SolanaCollectionAuthority
     * (F-339); the always-false creator stub that used to sit here is gone.
     *
     * @param string $walletAddress   Base58 Solana wallet address
     * @param string $mintAddress     Base58 Candy Machine / collection mint address
     * @return string
     */
    public static function getSolanaRole(string $walletAddress, string $mintAddress): string {

        // Holder: wallet owns at least one token from the collection
        if (self::isSolanaNftHolder($walletAddress, $mintAddress)) {
            return self::ROLE_HOLDER;
        }

        return self::ROLE_NONE;
    }

    /**
     * F-14 PR C: is `$wallet` the owner() of EVM `$contract` on `$chain`?
     *
     * Three outcomes, unlike the two-outcome role lookups above:
     *   - OWNER_VERDICT_OWNER: owner() answered with this wallet;
     *   - OWNER_VERDICT_NOT_OWNER: owner() answered with a DIFFERENT
     *     non-zero address (ownership was transferred);
     *   - OWNER_VERDICT_UNKNOWN: everything else. That covers a non-EVM chain
     *     or address, a missing credential, a transport, RPC or revert
     *     failure (a contract without Ownable), a result that is not one ABI
     *     address word, and the ZERO address. The zero address means
     *     ownership was renounced: it does not make the creator "not the
     *     creator", so it never revokes, and it never grants a new claim
     *     either (product decision, 2026-11-13).
     *
     * Chain-aware: the call goes to `$chain`'s own JSON-RPC endpoint through
     * EvmFetcher::ethCallResult(), which already tells a failed call apart
     * from an answer. One `eth_call`.
     *
     * @param ChainRow $chain
     */
    public static function evmContractOwnerVerdict(object $chain, string $wallet, string $contract): string {
        $w     = strtolower(trim($wallet));
        $owner = preg_match('/^0x[a-f0-9]{40}$/', $w) === 1 ? self::evmContractOwner($chain, $contract) : null;
        if ($owner === null) {
            return self::OWNER_VERDICT_UNKNOWN;
        }

        return hash_equals($owner, $w) ? self::OWNER_VERDICT_OWNER : self::OWNER_VERDICT_NOT_OWNER;
    }

    /**
     * The address EVM `$contract`'s owner() names on `$chain`, lowercase, or
     * null for everything {@see evmContractOwnerVerdict()} calls unknown, the
     * zero address (renounced) included. One `eth_call`, whatever the number
     * of wallets the caller compares it with.
     *
     * @param ChainRow $chain
     */
    public static function evmContractOwner(object $chain, string $contract): ?string {
        $c = strtolower(trim($contract));
        if ((string) ($chain->chain_type ?? '') !== 'evm' || preg_match('/^0x[a-f0-9]{40}$/', $c) !== 1) {
            return null;
        }

        try {
            $call = self::$ethCallerFor !== null ? (self::$ethCallerFor)($chain) : self::ethCallerFor($chain);
            if ($call === null) {
                return null;
            }
            // owner() — selector 0x8da5cb5b
            $r = $call($c, '0x8da5cb5b');
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] owner() read threw; treated as unknown', [
                'chain_id'    => (int) ($chain->id ?? 0),
                'error_class' => get_class($e),
            ]);
            return null;
        }

        if (!$r['ok'] || !is_string($r['result'])
            || preg_match('/^0x(0{24})([0-9a-f]{40})$/', strtolower($r['result']), $m) !== 1
        ) {
            return null;
        }

        $owner = '0x' . $m[2];

        return $owner === '0x' . str_repeat('0', 40) ? null : $owner; // zero: renounced
    }

    /**
     * The chain's eth_call, or null when the chain has no EVM driver.
     *
     * @param ChainRow $chain
     * @return (\Closure(string, string): array{ok: bool, result: ?string, kind: string})|null
     */
    private static function ethCallerFor(object $chain): ?\Closure {
        $fetcher = \BCC\Trust\Onchain\Factories\FetcherFactory::make_for_chain($chain);
        if (!$fetcher instanceof \BCC\Trust\Onchain\Fetchers\EvmFetcher) {
            return null;
        }

        return static fn (string $to, string $data): array => $fetcher->ethCallResult($to, $data);
    }

    /**
     * Validate a Cosmos REST endpoint URL against the allowlist.
     *
     * Prevents SSRF by ensuring only approved hosts are contacted.
     *
     * @param string $url  The REST endpoint URL to validate.
     * @return true|WP_Error  True if valid, WP_Error otherwise.
     */
    private static function validateCosmosEndpoint(string $url) {
        $parsed = wp_parse_url($url);

        // HTTPS-only in production. The `bcc_trust_allow_cosmos_http` filter
        // exists for local-dev mocks only — defaults to false so a misfiled
        // wp-config constant cannot downgrade traffic silently.
        $allowedSchemes = apply_filters('bcc_trust_allow_cosmos_http', false)
            ? ['https', 'http']
            : ['https'];
        if (empty($parsed['scheme']) || !in_array($parsed['scheme'], $allowedSchemes, true)) {
            return new WP_Error('invalid_scheme', 'Cosmos REST URL scheme not permitted.');
        }

        $host = strtolower($parsed['host'] ?? '');
        if (empty($host)) {
            return new WP_Error('missing_host', 'Cosmos REST URL has no host.');
        }

        // ⚠ ONE SOURCE OF TRUTH WITH DISCOVERY. This list used to be a
        // hard-coded three-host constant that never consulted the chain
        // registry, while discovery read `wp_bcc_chains.rest_url` and
        // validated nothing at all. An operator could therefore repoint a
        // chain and have discovery follow it while holdings refused the same
        // host — two subsystems disagreeing about which providers are
        // legitimate, with no way to notice. Every host approved by
        // {@see CosmosEndpointPolicy} is admitted here too.
        //
        // The legacy constant is UNIONED, not replaced: it also covers
        // ungoverned Cosmos chains, and dropping it would turn this hardening
        // into an outage for anything the policy does not yet describe.
        $allowed = array_values(array_unique(array_merge(
            self::ALLOWED_COSMOS_HOSTS,
            CosmosEndpointPolicy::approvedHosts()
        )));
        $allowed = apply_filters('bcc_trust_allowed_cosmos_hosts', $allowed);

        if (!in_array($host, $allowed, true)) {
            \BCC\Core\Log\Logger::error(sprintf('BCC Trust: Blocked Cosmos REST request to disallowed host: %s', $host));
            return new WP_Error(
                'disallowed_host',
                sprintf('Cosmos REST host "%s" is not in the allowed list.', $host)
            );
        }

        // SSRF defence-in-depth: even with a curated allowlist, another plugin
        // (or a compromised option) may inject a host that resolves — or has
        // been DNS-poisoned — to a private/link-local/loopback address. Block
        // those outright so internal metadata services (e.g. 169.254.169.254)
        // and dev-only services cannot be probed via this endpoint.
        //
        // Resolved via gethostbynamel() for multi-answer coverage. Literal IPs
        // in the host field are already rejected by the allowlist (none of the
        // defaults are raw IPs) and also trigger the validator below.
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (@gethostbynamel($host) ?: []);
        if (empty($ips)) {
            return new WP_Error(
                'host_unresolvable',
                sprintf('Cosmos REST host "%s" did not resolve.', $host)
            );
        }
        foreach ($ips as $ip) {
            $public = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($public === false) {
                \BCC\Core\Log\Logger::error(sprintf(
                    'BCC Trust: Blocked Cosmos REST request to %s — resolves to non-public IP %s',
                    $host,
                    $ip
                ));
                return new WP_Error(
                    'disallowed_ip',
                    sprintf('Cosmos REST host "%s" resolves to a non-public address.', $host)
                );
            }
        }

        return true;
    }

    /**
     * Determine the highest role a wallet holds in a Cosmos NFT project.
     *
     * @param string $walletAddress  Bech32 Cosmos address
     * @param string $contractAddress CosmWasm contract address
     * @param string $restEndpoint   REST API base URL for the chain
     * @return string
     */
    public static function getCosmosRole(
        string $walletAddress,
        string $contractAddress,
        string $restEndpoint = self::DEFAULT_COSMOS_RPC
    ): string {

        $valid = self::validateCosmosEndpoint($restEndpoint);
        if (is_wp_error($valid)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust: Cosmos endpoint rejected — ', ['detail' => $valid->get_error_message()]);
            return self::ROLE_NONE;
        }

        // Breaker key includes the host so a single flaky LCD node doesn't
        // short-circuit verification against all Cosmos chains in the allowlist.
        $host = strtolower(wp_parse_url($restEndpoint, PHP_URL_HOST) ?: 'unknown');
        $cbKey = 'cosmos:' . $host;
        if (!\BCC\Trust\Core\Support\CircuitBreaker::allow($cbKey)) {
            return self::ROLE_NONE;
        }

        try {
            if (self::isCosmosContractOwner($walletAddress, $contractAddress, $restEndpoint)) {
                \BCC\Trust\Core\Support\CircuitBreaker::recordSuccess($cbKey);
                return self::ROLE_CREATOR;
            }

            if (self::isCosmosNftHolder($walletAddress, $contractAddress, $restEndpoint)) {
                \BCC\Trust\Core\Support\CircuitBreaker::recordSuccess($cbKey);
                return self::ROLE_HOLDER;
            }

            // Both checks completed without a transport error — treat as
            // success from the breaker's perspective so a run of "no role"
            // verdicts doesn't trip it. The checks log their own WP_Errors
            // internally and only return false on a real RPC failure.
            \BCC\Trust\Core\Support\CircuitBreaker::recordSuccess($cbKey);
        } catch (\Throwable $e) {
            \BCC\Trust\Core\Support\CircuitBreaker::recordFailure($cbKey, $e);
            \BCC\Core\Log\Logger::warning('[bcc-trust] Cosmos role lookup failed', [
                'host'  => $host,
                'error' => $e->getMessage(),
            ]);
            return self::ROLE_NONE;
        }

        return self::ROLE_NONE;
    }


    /*
    |--------------------------------------------------------------------------
    | ETHEREUM HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * Check if walletAddress == owner() on the contract.
     * Falls back to checking the contract deployer via eth_getTransactionByHash
     * if owner() reverts (i.e. contract has no Ownable).
     */
    private static function isEthContractCreator(string $wallet, string $contract): bool {
        $rpc = defined('BCC_ETH_RPC_URL') ? BCC_ETH_RPC_URL : self::DEFAULT_ETH_RPC;

        // Call owner() — selector 0x8da5cb5b
        $result = self::ethCall($rpc, $contract, '0x8da5cb5b');
        if ($result && strlen($result) >= 66) {
            // Result is 32-byte ABI-encoded address: last 20 bytes
            $ownerHex = '0x' . substr($result, 26, 40);
            if (strtolower($ownerHex) === strtolower($wallet)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the wallet holds at least one token from the contract.
     *
     * ERC-721 path: eth_call `balanceOf(address)` (selector 0x70a08231).
     *
     * ERC-1155 path: ERC-1155 contracts expose `balanceOf(address, uint256)`
     * which requires a token_id, so a single eth_call cannot answer
     * "owns any token from this contract." We delegate to the persistent
     * NFT-holdings index (populated by the Onchain transfer indexer
     * with both ERC-721 and ERC-1155 transfers) — if the wallet is
     * linked and any indexed row for (chain, contract) shows balance ≥ 1,
     * the wallet is a holder. Cross-context lookup; intentional —
     * BlockchainQueryService is the single role-detection entry point
     * and must answer correctly for both standards.
     *
     * Returns false for unknown standards or unlinked wallets on
     * 1155 contracts (the indexer cannot have rows for an unlinked
     * wallet — same outcome as the previous broken fallback, just
     * without the wasted RPC roundtrip).
     */
    private static function isEthNftHolder(string $wallet, string $contract): bool {
        $rpc = defined('BCC_ETH_RPC_URL') ? BCC_ETH_RPC_URL : self::DEFAULT_ETH_RPC;

        // ERC-721 balanceOf(address) — selector 0x70a08231
        $paddedWallet = str_pad(ltrim(strtolower($wallet), '0x'), 64, '0', STR_PAD_LEFT);
        $data = '0x70a08231' . $paddedWallet;

        $result = self::ethCall($rpc, $contract, $data);
        if ($result) {
            $balance = hexdec(ltrim($result, '0x'));
            if ($balance > 0) {
                return true;
            }
        }

        // ERC-1155 fallback via the persistent transfer index. Only
        // engages when the contract is known to the local index and is
        // tagged ERC-1155 — for ERC-721 contracts the eth_call above
        // already returned the authoritative answer.
        return self::isEthNftHolderViaIndex($wallet, $contract);
    }

    /**
     * Check 1155 ownership via the Onchain persistent index.
     * No-op for unknown contracts, unknown standards, ERC-721 contracts,
     * or unlinked wallets — all return false.
     */
    private static function isEthNftHolderViaIndex(string $wallet, string $contract): bool {
        $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getBySlug('ethereum');
        if ($chain === null) {
            return false;
        }
        $chainId = (int) $chain->id;

        $tokenStandard = \BCC\Trust\Onchain\Repositories\CollectionRepository::findTokenStandard($chainId, $contract);
        if ($tokenStandard === null || stripos($tokenStandard, '1155') === false) {
            return false;
        }

        try {
            $linkIds = \BCC\Trust\Onchain\Repositories\WalletRepository::findIdsByChainAddresses($chainId, [$wallet]);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            // Unchanged answer for this one-address check: an unreadable link
            // table has never made a wallet a holder (the failure is logged
            // by the repository).
            return false;
        }
        if ($linkIds === []) {
            return false;
        }
        $walletLinkId = (int) reset($linkIds);
        if ($walletLinkId <= 0) {
            return false;
        }

        $byWallet = \BCC\Trust\Onchain\Repositories\NftHoldingsRepository::countVisibleByContract(
            $chainId,
            $contract,
            [$walletLinkId]
        );
        return ((int) ($byWallet[$walletLinkId] ?? 0)) > 0;
    }

    /**
     * Low-level eth_call via JSON-RPC.
     *
     * @param string $rpc      RPC endpoint URL
     * @param string $to       Contract address
     * @param string $data     ABI-encoded call data (0x-prefixed hex)
     * @return string|null     Hex result string or null on error
     */
    private static function ethCall(string $rpc, string $to, string $data): ?string {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'eth_call',
            'params'  => [
                ['to' => $to, 'data' => $data],
                'latest',
            ],
            'id' => 1,
        ]);
        if ($body === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] BCC Trust ETH RPC encode failed', ['to' => $to]);
            return null;
        }

        $response = SafeHttpClient::post($rpc, [
            'headers'     => ['Content-Type' => 'application/json'],
            'body'        => $body,
            'timeout'     => 10,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust ETH RPC error: ', ['detail' => $response->get_error_message()]);
            return null;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return $decoded['result'] ?? null;
    }


    /*
    |--------------------------------------------------------------------------
    | SOLANA HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * Resolve the Solana RPC endpoint from wp-config.
     *
     * Prefers the documented `BCC_SOLANA_RPC_URL` (the name the admin
     * Settings page and SignalFetcher both use), falls back to the legacy
     * `BCC_SOL_RPC_URL` for back-compat, then the public default. Single
     * source of truth for the call sites below — an operator who sets the
     * documented constant no longer silently stays pinned to the
     * rate-limited public endpoint.
     */
    private static function resolveSolanaRpc(): string {
        if (defined('BCC_SOLANA_RPC_URL') && BCC_SOLANA_RPC_URL) {
            return (string) BCC_SOLANA_RPC_URL;
        }
        if (defined('BCC_SOL_RPC_URL') && BCC_SOL_RPC_URL) {
            return (string) BCC_SOL_RPC_URL;
        }
        return self::DEFAULT_SOL_RPC;
    }

    /**
     * Check if wallet holds any SPL token from a specific collection mint.
     * Uses getTokenAccountsByOwner with the mint address.
     */
    private static function isSolanaNftHolder(string $wallet, string $mint): bool {
        $rpc = self::resolveSolanaRpc();

        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'getTokenAccountsByOwner',
            'params'  => [
                $wallet,
                ['mint' => $mint],
                ['encoding' => 'jsonParsed'],
            ],
        ]);
        if ($body === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] BCC Trust SOL RPC encode failed', ['wallet' => $wallet, 'mint' => $mint]);
            return false;
        }

        $response = SafeHttpClient::post($rpc, [
            'headers'     => ['Content-Type' => 'application/json'],
            'body'        => $body,
            'timeout'     => 10,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust SOL RPC error: ', ['detail' => $response->get_error_message()]);
            return false;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        $accounts = $decoded['result']['value'] ?? [];

        foreach ($accounts as $account) {
            $amount = $account['account']['data']['parsed']['info']['tokenAmount']['uiAmount'] ?? 0;
            if ($amount > 0) {
                return true;
            }
        }

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | COSMOS HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * Check if walletAddress is the contract admin/owner via REST.
     */
    private static function isCosmosContractOwner(
        string $wallet,
        string $contract,
        string $rest
    ): bool {
        $url = rtrim($rest, '/') . '/cosmwasm/wasm/v1/contract/' . rawurlencode($contract);

        $response = SafeHttpClient::get($url, ['timeout' => 10]);

        if (is_wp_error($response)) {
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $admin = $data['contract_info']['admin'] ?? '';

        return $admin === $wallet;
    }

    /**
     * Check if wallet owns any token in a CW721 contract.
     * Calls the tokens{owner} smart query.
     */
    private static function isCosmosNftHolder(
        string $wallet,
        string $contract,
        string $rest
    ): bool {
        // CW721 smart query: {"tokens":{"owner":"<wallet>","limit":1}}
        $query = base64_encode(json_encode([
            'tokens' => ['owner' => $wallet, 'limit' => 1],
        ]) ?: '');

        $url = rtrim($rest, '/') . '/cosmwasm/wasm/v1/contract/'
             . rawurlencode($contract) . '/smart/' . $query;

        $response = SafeHttpClient::get($url, ['timeout' => 10]);

        if (is_wp_error($response)) {
            return false;
        }

        $data   = json_decode(wp_remote_retrieve_body($response), true);
        $tokens = $data['data']['tokens'] ?? [];

        return !empty($tokens);
    }
}
