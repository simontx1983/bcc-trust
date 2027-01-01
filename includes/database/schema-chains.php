<?php
/**
 * Chain Registry Schema
 *
 * Normalized chain lookup table — every on-chain table references chain_id
 * instead of storing chain strings. Provides RPC, explorer, and type metadata.
 *
 * @package BCC\Trust\Onchain
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

// Shared "does this exist, or could I not tell?" probe — see schema-probe.php
// for why an unreadable probe must never be read as absence.
require_once __DIR__ . '/schema-probe.php';

/**
 * Table name helper.
 */
function bcc_onchain_chains_table(): string {
    return \BCC\Core\DB\DB::table('chains');
}

/**
 * The seeded Hall identity of each chain: brand colour and "About this chain"
 * text. Factual and community-oriented: no price, no financial framing (owner
 * Halls policy), and nothing that changes daily.
 *
 * The seed only fills an EMPTY value, so changing a text here does not change a
 * stored row. Replacing stored text takes a one-time step like
 * {@see bcc_trust_refresh_chain_identity()}.
 *
 * @return array<string, array{0: string, 1: string}> slug => [hex colour, description]
 */
function bcc_onchain_chain_identity_defaults(): array {
    return [
        'ethereum'       => ['#627EEA', "Ethereum is a blockchain that runs smart contracts, which are programs anyone can publish and use. Its fees are paid in ETH, which people can also stake to help secure the network. This Hall is for people who use Ethereum."],
        'polygon'        => ['#8247E5', "Polygon runs the same kind of apps as Ethereum, on its own network. Its fees are paid in POL, the token that replaced MATIC. This Hall is for people who use Polygon."],
        'arbitrum'       => ['#28A0F0', "Arbitrum One is a layer 2 for Ethereum. It runs transactions on its own network and posts the data back to Ethereum. This Hall is for people who use Arbitrum One."],
        'optimism'       => ['#FF0420', "Optimism is a layer 2 for Ethereum: a separate network that posts its data back to Ethereum. Its fees are paid in ETH, and its software, the OP Stack, also runs other networks. This Hall is for people who use Optimism."],
        'base'           => ['#0052FF', "Base is a layer 2 for Ethereum: a separate network that posts its data back to Ethereum. Coinbase built it, and its fees are paid in ETH. This Hall is for people who use Base."],
        'avalanche'      => ['#E84142', "The C-Chain is one of Avalanche's own chains, and it works with software made for Ethereum. Projects can also launch their own networks on Avalanche. This Hall is for people who use Avalanche."],
        'bsc'            => ['#F3BA2F', "BNB Smart Chain runs apps made with the same tools as Ethereum's. Its fees are paid in BNB, which people can also stake to help secure the network. This Hall is for people who use BNB Smart Chain."],
        'cosmos'         => ['#6F7390', "The Cosmos Hub was the first of the connected Cosmos blockchains. People stake its token, ATOM, to help secure the network. This Hall is for people who use the Cosmos Hub."],
        'osmosis'        => ['#750BBB', "Osmosis is a decentralized exchange with its own blockchain, where people swap tokens from many connected chains. People stake its token, OSMO, to help secure the network. This Hall is for people who use Osmosis."],
        'akash'          => ['#FF414C', "Akash is a marketplace for computing power. People rent servers, including GPUs for AI, from independent providers. This Hall is for people who use Akash."],
        'juno'           => ['#F0827D', "Juno is a blockchain that runs apps. Code for a new app can only be added after a vote, and people who stake Juno's token, JUNO, can take part in it. This Hall is for people who use Juno."],
        'solana'         => ['#9945FF', "Solana is a blockchain that runs apps, which it calls programs. Its fees are paid in SOL, which people can also stake to help secure the network. This Hall is for people who use Solana."],
        'near'           => ['#00EC97', "NEAR is a blockchain where accounts can have readable names, such as alice.near. Its fees are paid in NEAR, which people can also stake to help secure the network. This Hall is for people who use NEAR."],
        'injective'      => ['#0082FA', "Injective is a blockchain built for finance, with trading tools as part of the chain itself. People stake its token, INJ, to help secure the network. This Hall is for people who use Injective."],
        'cryptoorgchain' => ['#002D74', "Cronos POS is a Cosmos blockchain, previously called the Crypto.org Chain. People stake its token, CRO, to help secure the network. This Hall is for people who use Cronos POS."],
        'jackal'         => ['#5D3FD3', "Jackal is a storage network. People pay to keep files with independent providers, and Jackal's own blockchain keeps track of the deals. This Hall is for people who use Jackal."],
        'kujira'         => ['#E63946', "Kujira was a blockchain for financial apps, including an exchange and a lending market. Its team stopped the chain and now works on Rujira, which runs on THORChain. This Hall is for people who used Kujira."],
        'thorchain'      => ['#23DCC8', "THORChain swaps coins between blockchains, such as bitcoin for ether, and pays out the real coin, not a stand-in token. Its own token is RUNE. This Hall is for people who use THORChain."],
        'polkadot'       => ['#E6007A', "Polkadot connects specialized blockchains that share its security. People use its token, DOT, to stake and to vote on changes. This Hall is for people who use Polkadot."],
        'dungeon'        => ['#C9A227', "Dungeon Chain is a blockchain for games, including the idle RPG Kosmic Dungeon. It has its own exchange, and its token is DGN. This Hall is for people who use Dungeon Chain."],
        'bitcoin'        => ['#F7931A', "Bitcoin is the first blockchain. People use it to send and hold bitcoin without a bank or central authority. This Hall is for people who use Bitcoin."],
    ];
}

/**
 * Create the chains table and seed default chains.
 *
 * ⚠ TWO NFT FLAGS NOW, NOT THREE (S9b). `bcc_supports_nft_collections` and
 * `manual_collection_discovery_enabled` are both `DEFAULT 0`, and nothing in
 * this file, the seed loop, or the migrations below ever sets either to 1.
 * Installing the plugin therefore grants zero NFT capability on zero chains;
 * every enablement is an explicit operator act. Both are documented in full
 * on {@see bcc_onchain_add_chains_nft_capability_columns()}, which is how
 * EXISTING installs acquire them — fresh installs get them here.
 *
 * `cosmwasm_nft_discovery_enabled` WAS the third. It was the per-chain
 * operator opt-in for the CosmWasm CW-721 scanner, kept `DEFAULT 0` because
 * a default of 1 would have meant "install the plugin, get every cosmos
 * chain walked". S8 deleted the scanner, S9a removed the column from
 * `ChainRepository::COLUMNS`, and S9b dropped it along with its installer
 * `bcc_onchain_add_chains_cosmwasm_discovery_column()` — which had to go in
 * the same change, or the next schema pass would have re-added the column
 * the drop migration had just removed.
 */
function bcc_onchain_create_chains_table(): void {

    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();
    $table = bcc_onchain_chains_table();

    // ⚠⚠ NO BLANK LINES, AND NO COMMENTS, INSIDE THE COLUMN LIST BELOW.
    //
    // dbDelta() splits the CREATE TABLE body on newlines and treats each line
    // as a column or key definition. A blank line becomes an empty definition:
    // its index regex fails to match, `$index_column_matches['column_name']`
    // is unset, and WordPress emits
    //
    //     ALTER TABLE wp_bcc_chains ADD  `` (``)
    //
    // which fails with a syntax error on EVERY schema pass. Four PHP warnings
    // from wp-admin/includes/upgrade.php (lines 3019, 3025, 3028, 3057) and one
    // WordPress database error, forever. No index is created or lost — the
    // index set is identical either way — so this was pure log noise and a
    // wasted round-trip, which is exactly why it survived so long.
    //
    // Proved by running dbDelta twice over the same throwaway table, once with
    // a blank line in the body and once without: with it, last_error was the
    // syntax error above; without it, last_error was empty. Same indexes both
    // times. A comment line would go through the identical code path, so the
    // explanation lives out here.
    $sql = "CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(50) NOT NULL,
        name VARCHAR(100) NOT NULL,
        chain_type VARCHAR(20) NOT NULL,
        chain_id_hex VARCHAR(20) DEFAULT NULL,
        rpc_url VARCHAR(500) DEFAULT NULL,
        rest_url VARCHAR(500) DEFAULT NULL,
        explorer_url VARCHAR(500) DEFAULT NULL,
        native_token VARCHAR(20) DEFAULT NULL,
        decimals TINYINT UNSIGNED NOT NULL DEFAULT 6,
        bech32_prefix VARCHAR(20) DEFAULT NULL,
        icon_url VARCHAR(500) DEFAULT NULL,
        color CHAR(7) DEFAULT NULL,
        marketplace_template TEXT DEFAULT NULL,
        description TEXT DEFAULT NULL,
        is_testnet TINYINT(1) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        bcc_supports_nft_collections TINYINT(1) NOT NULL DEFAULT 0,
        manual_collection_discovery_enabled TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY slug (slug),
        KEY chain_type (chain_type),
        KEY is_active (is_active)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    // Seed default chains (idempotent via INSERT IGNORE on unique slug)
    $defaults = [
        // EVM chains
        [
            'slug'         => 'ethereum',
            'name'         => 'Ethereum',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0x1',
            'rpc_url'      => 'https://eth-mainnet.g.alchemy.com/v2/',
            'explorer_url' => 'https://etherscan.io',
            'native_token' => 'ETH',
        ],
        [
            'slug'         => 'polygon',
            'name'         => 'Polygon',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0x89',
            'rpc_url'      => 'https://polygon-mainnet.g.alchemy.com/v2/',
            'explorer_url' => 'https://polygonscan.com',
            'native_token' => 'POL',
        ],
        [
            'slug'         => 'arbitrum',
            'name'         => 'Arbitrum One',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0xa4b1',
            'rpc_url'      => 'https://arb-mainnet.g.alchemy.com/v2/',
            'explorer_url' => 'https://arbiscan.io',
            'native_token' => 'ETH',
        ],
        [
            'slug'         => 'optimism',
            'name'         => 'Optimism',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0xa',
            'rpc_url'      => 'https://opt-mainnet.g.alchemy.com/v2/',
            'explorer_url' => 'https://optimistic.etherscan.io',
            'native_token' => 'ETH',
        ],
        [
            'slug'         => 'base',
            'name'         => 'Base',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0x2105',
            'rpc_url'      => 'https://base-mainnet.g.alchemy.com/v2/',
            'explorer_url' => 'https://basescan.org',
            'native_token' => 'ETH',
        ],
        [
            'slug'         => 'avalanche',
            'name'         => 'Avalanche C-Chain',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0xa86a',
            'rpc_url'      => 'https://api.avax.network/ext/bc/C/rpc',
            'explorer_url' => 'https://snowtrace.io',
            'native_token' => 'AVAX',
        ],
        [
            'slug'         => 'bsc',
            'name'         => 'BNB Smart Chain',
            'chain_type'   => 'evm',
            'chain_id_hex' => '0x38',
            'rpc_url'      => 'https://bsc-dataseed.binance.org',
            'explorer_url' => 'https://bscscan.com',
            'native_token' => 'BNB',
        ],

        // Cosmos chains (decimals + bech32_prefix for multi-chain support)
        [
            'slug'           => 'cosmos',
            'name'           => 'Cosmos Hub',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/cosmoshub',
            'rpc_url'        => 'https://rpc.cosmos.directory/cosmoshub',
            'explorer_url'   => 'https://www.mintscan.io/cosmos',
            'native_token'   => 'ATOM',
            'decimals'       => 6,
            'bech32_prefix'  => 'cosmos',
        ],
        [
            'slug'           => 'osmosis',
            'name'           => 'Osmosis',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/osmosis',
            'rpc_url'        => 'https://rpc.cosmos.directory/osmosis',
            'explorer_url'   => 'https://www.mintscan.io/osmosis',
            'native_token'   => 'OSMO',
            'decimals'       => 6,
            'bech32_prefix'  => 'osmo',
        ],
        [
            'slug'           => 'akash',
            'name'           => 'Akash',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/akash',
            'rpc_url'        => 'https://rpc.cosmos.directory/akash',
            'explorer_url'   => 'https://www.mintscan.io/akash',
            'native_token'   => 'AKT',
            'decimals'       => 6,
            'bech32_prefix'  => 'akash',
        ],
        [
            'slug'           => 'juno',
            'name'           => 'Juno',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/juno',
            'rpc_url'        => 'https://rpc.cosmos.directory/juno',
            'explorer_url'   => 'https://www.mintscan.io/juno',
            'native_token'   => 'JUNO',
            'decimals'       => 6,
            'bech32_prefix'  => 'juno',
        ],
        // Stargaze retired 2026-06: the stargaze-1 L1 halted after the
        // Prop-1017 migration; its CW-721 collections were re-instantiated
        // on the Cosmos Hub (`cosmos` slug above). See
        // includes/database/retire-stargaze-chain.php for the data cleanup.

        [
            'slug'           => 'injective',
            'name'           => 'Injective',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/injective',
            'rpc_url'        => 'https://rpc.cosmos.directory/injective',
            'explorer_url'   => 'https://www.mintscan.io/injective',
            'native_token'   => 'INJ',
            'decimals'       => 18,
            'bech32_prefix'  => 'inj',
        ],
        [
            'slug'           => 'cryptoorgchain',
            'name'           => 'Cronos POS',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/cryptoorgchain',
            'rpc_url'        => 'https://rpc.cosmos.directory/cryptoorgchain',
            'explorer_url'   => 'https://www.mintscan.io/crypto-org',
            'native_token'   => 'CRO',
            'decimals'       => 8,
            'bech32_prefix'  => 'cro',
        ],
        [
            'slug'           => 'jackal',
            'name'           => 'Jackal',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/jackal',
            'rpc_url'        => 'https://rpc.cosmos.directory/jackal',
            'explorer_url'   => 'https://ping.pub/jackal',
            'native_token'   => 'JKL',
            'decimals'       => 6,
            'bech32_prefix'  => 'jkl',
        ],
        [
            'slug'           => 'kujira',
            'name'           => 'Kujira',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://rest.cosmos.directory/kujira',
            'rpc_url'        => 'https://rpc.cosmos.directory/kujira',
            'explorer_url'   => 'https://www.mintscan.io/kujira',
            'native_token'   => 'KUJI',
            'decimals'       => 6,
            'bech32_prefix'  => 'kujira',
        ],

        [
            'slug'           => 'dungeon',
            'name'           => 'Dungeon Chain',
            'chain_type'     => 'cosmos',
            'rest_url'       => 'https://api.dungeongames.io',
            'rpc_url'        => 'https://rpc.dungeongames.io',
            'explorer_url'   => 'https://ping.pub/Dungeonchain',
            'native_token'   => 'DGN',
            'decimals'       => 6,
            'bech32_prefix'  => 'dungeon',
        ],

        // THORChain (custom API — uses ThorchainFetcher, not CosmosFetcher).
        // Endpoint history: thornode.ninerealms.com was the historical default
        // until ~2025 when NineRealms retired the public thornode subdomain;
        // thornode.thorchain.liquify.com replaced it until Liquify moved to its
        // gateway (the old host now answers with an expired certificate). The
        // gateway serves the same /thorchain/nodes shape. Rows seeded with a
        // retired value are repointed once (repoint-validator-feed-endpoints.php).
        // Must equal ThorchainFetcher::DEFAULT_REST_URL.
        [
            'slug'           => 'thorchain',
            'name'           => 'THORChain',
            'chain_type'     => 'thorchain',
            'rest_url'       => 'https://gateway.liquify.com/chain/thorchain_api',
            'explorer_url'   => 'https://runescan.io',
            'native_token'   => 'RUNE',
            'decimals'       => 8,
            'bech32_prefix'  => 'thor',
        ],

        // Polkadot (Subscan API — requires BCC_SUBSCAN_API_KEY in wp-config.php).
        // Endpoint history: polkadot.api.subscan.io (the relay chain) until
        // Polkadot staking moved to Asset Hub; the relay API now answers the
        // validator list with count 0. Rows seeded with the relay value are
        // repointed once (repoint-validator-feed-endpoints.php).
        // Must equal PolkadotFetcher::DEFAULT_REST_URL.
        [
            'slug'           => 'polkadot',
            'name'           => 'Polkadot',
            'chain_type'     => 'polkadot',
            'rest_url'       => 'https://assethub-polkadot.api.subscan.io',
            'explorer_url'   => 'https://polkadot.subscan.io',
            'native_token'   => 'DOT',
            'decimals'       => 10,
        ],

        // Solana
        [
            'slug'         => 'solana',
            'name'         => 'Solana',
            'chain_type'   => 'solana',
            'rpc_url'      => 'https://api.mainnet-beta.solana.com',
            'explorer_url' => 'https://solscan.io',
            'native_token' => 'SOL',
        ],

        // NEAR
        [
            'slug'         => 'near',
            'name'         => 'NEAR Protocol',
            'chain_type'   => 'near',
            'rpc_url'      => 'https://rpc.mainnet.fastnear.com',
            'explorer_url' => 'https://nearblocks.io',
            'native_token' => 'NEAR',
        ],
    ];

    foreach ($defaults as $chain) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table}
                (slug, name, chain_type, chain_id_hex, rpc_url, rest_url, explorer_url, native_token, decimals, bech32_prefix, created_at)
             VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %d, %s, NOW())",
            $chain['slug'],
            $chain['name'],
            $chain['chain_type'],
            $chain['chain_id_hex'] ?? null,
            $chain['rpc_url'] ?? null,
            $chain['rest_url'] ?? null,
            $chain['explorer_url'] ?? null,
            $chain['native_token'] ?? null,
            $chain['decimals'] ?? 6,
            $chain['bech32_prefix'] ?? null
        ));
    }

    // V2 Phase 6 (§H1): back-fill marketplace_template for the three
    // chains the §4.17 NFT piece endpoint serves. Uses
    // `WHERE marketplace_template IS NULL` so an admin-edited override
    // is never clobbered on re-run. New chains landing later can carry
    // their own template via a future seed extension or per-row admin
    // edit. stargaze.zone stays the `cosmos` template target: the
    // marketplace app survived the Stargaze→Hub migration and now serves
    // the Hub-instantiated collections; the contract spec's chainSlug
    // enum collapses Cosmos NFT chains under "cosmos" for V2 Phase 6.
    $marketplace_defaults = [
        'ethereum' => 'https://opensea.io/assets/ethereum/{contract}/{token_id}',
        'solana'   => 'https://magiceden.io/item-details/{contract}',
        'cosmos'   => 'https://www.stargaze.zone/m/{contract}/{token_id}',
    ];
    foreach ($marketplace_defaults as $slug => $template) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET marketplace_template = %s
              WHERE slug = %s
                AND marketplace_template IS NULL",
            $template,
            $slug
        ));
    }

    // Chain-identity content backfill (Hall chain_profile, contract §4.7):
    // seed a description and a brand accent color for each chain, so a fresh
    // Hall opens with real identity instead of a bare name. `WHERE ... IS NULL`
    // guards operator edits made in wp-admin ▸ Chains ▸ Identity — an authored
    // value is never clobbered on re-run. Icons are operator asset uploads
    // (wp-content-hosted), not seeded here.
    foreach (bcc_onchain_chain_identity_defaults() as $identitySlug => $identity) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET description = %s WHERE slug = %s AND description IS NULL",
            $identity[1],
            $identitySlug
        ));
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET color = %s WHERE slug = %s AND color IS NULL",
            $identity[0],
            $identitySlug
        ));
    }

    // Clear chain cache so newly seeded chains appear immediately.
    if (class_exists('\\BCC\\Trust\\Onchain\\Repositories\\ChainRepository')) {
        \BCC\Trust\Onchain\Repositories\ChainRepository::clearCache();
    }
}

/**
 * Add the `description` column to bcc_onchain_chains (idempotent).
 *
 * The chains registry gained a per-chain "About this chain" description so
 * a Hall detail view can surface chain-identity context — see the
 * `chain_profile` block on HallsService::getHall (contract §4.7). Fresh
 * installs get the column from the CREATE TABLE above; existing DBs get it
 * here.
 *
 * Mirrors the idempotent ALTER pattern schema-blog-chain-tags.php uses for
 * the `color` column: an INFORMATION_SCHEMA existence probe gates the ADD
 * because `ADD COLUMN IF NOT EXISTS` is unavailable on MariaDB < 10.0 /
 * MySQL < 8.0.29. TEXT NULL, so existing seeded rows need no backfill — the
 * projection returns null when unset and operators author copy via the
 * wp-admin Chains ▸ Identity editor. Never touches existing row values.
 */
function bcc_onchain_add_chains_description_column(): void {
    global $wpdb;

    $chains_table = \BCC\Core\DB\DB::table('chains');

    $columnExists = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME   = %s
            AND COLUMN_NAME  = %s
          LIMIT 1",
        $chains_table,
        'description'
    ));

    if ($columnExists === 0) {
        $wpdb->query("ALTER TABLE {$chains_table} ADD COLUMN description TEXT NULL AFTER marketplace_template");
    }

    // Clear the chains cache so the new column is visible to the Hall
    // chain_profile projection immediately.
    if (class_exists('\\BCC\\Trust\\Onchain\\Repositories\\ChainRepository')) {
        \BCC\Trust\Onchain\Repositories\ChainRepository::clearCache();
    }
}


/**
 * Add the two per-chain NFT capability columns to bcc_onchain_chains
 * (idempotent).
 *
 * ── TWO DIFFERENT KINDS OF FACT, TWO COLUMNS ────────────────────────────
 *   `bcc_supports_nft_collections`
 *       BCC's PRODUCT decision — "we support NFT collections on this chain".
 *       It is NEVER a claim about the blockchain. A chain can be perfectly
 *       capable of CW-721 and still sit at 0 because BCC has not taken it on.
 *
 *   `manual_collection_discovery_enabled`
 *       PERMISSION to start an administrator-initiated discovery. NO CRON
 *       READS IT, and after the automatic-discovery retirement there is no
 *       cron left that could: every recurring discovery hook was removed and
 *       cannot re-arm. This column can therefore only ever be consulted by a
 *       human-initiated action.
 *
 * They are separate columns because they answer to different people. Fusing
 * them would mean an operator granting permission implicitly asserted
 * product support, and a product decision implicitly armed a button.
 *
 * TECHNICAL capability is deliberately NOT here. It stays MEASURED
 * (`wp_bcc_chain_checkpoints.cw_discovery_state = 'unsupported'`, an observed
 * HTTP 501) or DERIVED (the code-owned driver registry, and per-driver
 * provider readiness computed at read time). A hand-maintained "this chain
 * can do NFTs" column would let an operator assert a wasm module that is not
 * there, and the measured 501 would have nowhere to be recorded.
 *
 * ── THIS MIGRATION ENABLES NOTHING ──────────────────────────────────────
 * `NOT NULL DEFAULT 0` on both means every pre-existing row lands at 0
 * without a backfill statement, so running this on a live install changes
 * zero behaviour — deliberately. There is no `UPDATE ... SET ... = 1` here
 * and there must never be one; the seed-time `WHERE ... IS NULL` backfills
 * earlier in this file exist to author CONTENT, not to grant capability.
 *
 * ── WHY THERE IS NO "STILL ZERO" POSTCONDITION ──────────────────────────
 * It is tempting to assert `COUNT(*) WHERE ... = 1` is 0 afterwards. That
 * assertion is true only on the first run, and this migration runs on every
 * schema-version bump forever. Once a later change legitimately enables a
 * chain, a permanent zero-count check would report correct configuration as
 * a migration failure — and the obvious "fix" would be to zero the column,
 * silently reverting an operator's decision on every deploy.
 *
 * SHAPE is the permanent invariant and is what gets verified: the column
 * exists, is TINYINT, is NOT NULL, and defaults to 0. "Nobody has enabled
 * anything yet" is a fact about a moment, and it is pinned where moments
 * belong — in the integration test that observes a fresh install.
 *
 * Same idempotent ALTER shape as
 * {@see bcc_onchain_add_chains_cosmwasm_discovery_column()}: an
 * INFORMATION_SCHEMA existence probe gates the ADD because
 * `ADD COLUMN IF NOT EXISTS` is unavailable on MariaDB < 10.0 / MySQL
 * < 8.0.29.
 */
function bcc_onchain_add_chains_nft_capability_columns(): void {
    global $wpdb;

    $chains_table = \BCC\Core\DB\DB::table('chains');

    // ANCHORED ON A COLUMN THAT CANNOT GO AWAY.
    //
    // These used to chain off `cosmwasm_nft_discovery_enabled`, which reads
    // naturally - it keeps the capability columns adjacent to the per-chain NFT
    // flag in DESCRIBE - and fails in a way nothing reports. The probe below
    // gates on the column being ADDED, never on the anchor existing, so on any
    // install whose CREATE TABLE predates the anchor (a restored backup, an old
    // dev database, or this tree once the scanner column is finally dropped) the
    // ALTER errors with "Unknown column", the error is logged, the loop
    // `continue`s - and the column is NEVER ADDED.
    //
    // ⚠⚠ THAT LAST CASE IS NOW THE PRESENT TENSE. S9b dropped
    // `cosmwasm_nft_discovery_enabled`, so every install from here on has a
    // chains table without it. The re-anchor to `is_active` (PR #280,
    // 2026-10-05) is what makes this installer survive that, and it is why
    // S9b needed no re-anchor step of its own.
    //
    // It then chains: `manual_collection_discovery_enabled` is anchored on the
    // column that just failed to appear, so it fails too. And the consequence is
    // silent and total: `ChainRepository::COLUMNS` names both columns, so the
    // whole chain projection read fails and EVERY chain reports UNKNOWN.
    //
    // `is_active` is a base `CREATE TABLE` column - it is where
    // the retired scanner flag was itself anchored - so it is present on
    // every schema this installer can meet. Column ORDER is cosmetic here:
    // nothing selects by ordinal, `ChainRepository::COLUMNS` is an explicit list,
    // there is no `SELECT *` in the tree, and `schema-drift-guard.php` compares
    // table names and index tuples rather than column positions.
    $columns = [
        'bcc_supports_nft_collections'        => 'is_active',
        'manual_collection_discovery_enabled' => 'bcc_supports_nft_collections',
    ];

    $changed = false;

    foreach ($columns as $column => $after) {
        $columnExists = bcc_onchain_probe_count(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = %s
                AND COLUMN_NAME  = %s
              LIMIT 1",
            [$chains_table, $column]
        );

        // An unreadable probe is NOT absence. Skipping is the fail-closed
        // move: a column we could not see may well exist, and re-adding it
        // would error; a column that truly is missing is picked up on the
        // next run, when the database is readable again.
        if ($columnExists === null) {
            \BCC\Core\Log\Logger::error(
                '[schema-chains] could not verify NFT capability column; treating as UNVERIFIED, not absent',
                ['table' => $chains_table, 'column' => $column]
            );
            continue;
        }

        if ($columnExists === 0) {
            // `wpdb::query()` returns 0 on a successful DDL statement, so
            // `=== false` is the only correct failure test.
            $added = $wpdb->query(
                "ALTER TABLE {$chains_table}
                 ADD COLUMN {$column} TINYINT(1) NOT NULL DEFAULT 0 AFTER {$after}"
            );
            if ($added === false) {
                \BCC\Core\Log\Logger::error(
                    '[schema-chains] failed to add NFT capability column',
                    ['table' => $chains_table, 'column' => $column, 'db_error' => $wpdb->last_error]
                );
                continue;
            }
            $changed = true;
        }

        bcc_onchain_verify_tinyint_default_zero($chains_table, $column);
    }

    // AF-6 — ALWAYS clear, not only when this run changed something.
    //
    // The projection is cached for five minutes across the object cache AND
    // a shared transient. Both readers of these columns treat an ABSENT
    // property as "cannot say" and refuse, which is the right fail-closed
    // answer and also completely silent: a stale pre-migration projection is
    // indistinguishable, from the outside, from "the operator enabled
    // nothing". Clearing unconditionally costs one cache miss; not clearing
    // costs a wrong answer nobody can see.
    unset($changed);
    if (class_exists('\\BCC\\Trust\\Onchain\\Repositories\\ChainRepository')) {
        \BCC\Trust\Onchain\Repositories\ChainRepository::clearCache();
    }
}

if (!function_exists('bcc_onchain_verify_tinyint_default_zero')) {
    /**
     * Verify a column's SHAPE — the part of a migration's postcondition that
     * stays true forever.
     *
     * Checks type, nullability and default rather than any row VALUES, for
     * the reason spelled out in
     * {@see bcc_onchain_add_chains_nft_capability_columns()}: a later change
     * may legitimately set these columns to 1, and a value-based
     * postcondition would then flag correct configuration as breakage.
     *
     * Reports and returns; it never rewrites the column. A shape mismatch on
     * a live install is something to look at, not something to "repair"
     * automatically underneath an operator.
     */
    function bcc_onchain_verify_tinyint_default_zero(string $table, string $column): void {
        global $wpdb;

        $prepared = $wpdb->prepare(
            "SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT
               FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = %s
                AND COLUMN_NAME  = %s
              LIMIT 1",
            $table,
            $column
        );
        if (!is_string($prepared) || $prepared === '') {
            return;
        }

        /** @var object{DATA_TYPE: string, IS_NULLABLE: string, COLUMN_DEFAULT: string|null}|null $row */
        $row = $wpdb->get_row($prepared);

        if ($row === null) {
            \BCC\Core\Log\Logger::error(
                '[schema-chains] NFT capability column missing or unreadable after migration',
                ['table' => $table, 'column' => $column]
            );
            return;
        }

        $isTinyint  = strtolower((string) $row->DATA_TYPE) === 'tinyint';
        $isNotNull  = strtoupper((string) $row->IS_NULLABLE) === 'NO';
        $defaultsTo = $row->COLUMN_DEFAULT;
        $isZero     = $defaultsTo !== null && (int) $defaultsTo === 0;

        if (!$isTinyint || !$isNotNull || !$isZero) {
            \BCC\Core\Log\Logger::error(
                '[schema-chains] NFT capability column has an unexpected shape',
                [
                    'table'       => $table,
                    'column'      => $column,
                    'data_type'   => (string) $row->DATA_TYPE,
                    'is_nullable' => (string) $row->IS_NULLABLE,
                    'default'     => $defaultsTo,
                ]
            );
        }
    }
}

