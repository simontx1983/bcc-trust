<?php
/**
 * One-time refresh of the stored Hall identity rows.
 *
 * The seed in schema-chains.php only fills an empty description and only
 * inserts a chain that is not there yet, so an existing install keeps the text
 * and token it was first seeded with. This replaces:
 *
 *  - a chain's `description`, only while it is byte-for-byte the text that was
 *    seeded before (a hand-edited or blanked text is left as it is);
 *  - Polygon's `native_token`, only while it is exactly `MATIC`.
 *
 * A later correction of one text is its own step with its own old text, because
 * an install where the first step is done never runs it again: see
 * bcc_trust_refresh_juno_description().
 *
 * Safe to run twice: after the first run nothing matches.
 *
 * @package BCC_Trust
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bcc_trust_previous_chain_descriptions')) {
    /**
     * The descriptions seeded before this refresh.
     *
     * @return array<string, string> slug => text
     */
    function bcc_trust_previous_chain_descriptions(): array
    {
        return [
            'ethereum'       => "Ethereum is the original smart-contract platform — the settlement layer where much of DeFi, NFTs, and on-chain identity first took shape. If something lives on-chain, there is a good chance it started here. This Hall is home for the builders, holders, and validators who make Ethereum their base.",
            'polygon'        => "Polygon scales Ethereum with fast, low-cost transactions, making everyday on-chain activity — payments, games, NFTs — practical at scale. It has long been a landing pad for builders who want Ethereum compatibility without the fees. This Hall gathers the people building and collecting across Polygon.",
            'arbitrum'       => "Arbitrum One is one of Ethereum's leading layer-2 rollups: it inherits Ethereum's security while settling transactions faster and cheaper. It has become a major hub for DeFi and on-chain apps that want Ethereum's trust at lower cost. This Hall is home for the Arbitrum community.",
            'optimism'       => "Optimism is an Ethereum layer-2 built around a simple idea — public goods should be funded by the people who benefit from them. Alongside fast, cheap transactions, it is known for retroactively funding the builders who improve the ecosystem. This Hall is home for the Optimism collective.",
            'base'           => "Base is an Ethereum layer-2 incubated by Coinbase, built to bring the next wave of people and apps on-chain. It pairs Ethereum-grade security with low fees and a focus on consumer-friendly, creator-driven apps. This Hall is home for the Base community.",
            'avalanche'      => "Avalanche is a high-throughput smart-contract platform designed for speed and near-instant finality. Its EVM-compatible C-Chain runs Ethereum tooling out of the box, while its subnet design lets projects launch custom chains of their own. This Hall gathers the Avalanche community.",
            'bsc'            => "BNB Smart Chain is a fast, low-fee EVM chain at the center of the BNB ecosystem — one of the most widely used networks for everyday trading, DeFi, and gaming. Low costs and deep liquidity have made it a common on-ramp for newcomers. This Hall is home for the BNB Chain community.",
            'cosmos'         => "The Cosmos Hub is the heart of the Internet of Blockchains — the original chain behind the Cosmos SDK and IBC, the standard that lets sovereign chains talk to one another. ATOM secures the Hub and anchors a whole ecosystem of interconnected app-chains. This Hall is for the people who build and stake across Cosmos.",
            'osmosis'        => "Osmosis is the largest decentralized exchange in the Cosmos ecosystem — the trading crossroads where IBC-connected chains meet. Beyond swaps, it is a full DeFi hub with liquidity, staking, and governance run by its community. This Hall gathers the Osmosis community.",
            'akash'          => "Akash is a decentralized cloud — an open marketplace where anyone can rent computing power, including GPUs for AI, at a fraction of traditional cloud cost. Instead of renting from one big provider, you rent from a global network of independent operators. This Hall is for the Akash community.",
            'juno'           => "Juno is a Cosmos smart-contract platform built for CosmWasm — an open, interoperable home for developers deploying decentralized apps across the interchain. It is a community-governed chain that grew out of the Cosmos ecosystem itself. This Hall gathers Juno's builders and community.",
            'solana'         => "Solana is a high-performance blockchain built for speed — fast, low-cost transactions that have made it a home for consumer apps, NFTs, DePIN, and high-frequency DeFi. Its single global state makes on-chain activity feel instant. This Hall is home for the Solana community.",
            'near'           => "NEAR is a layer-1 designed to be simple to use — human-readable account names, low fees, and a focus on onboarding people who are not already crypto-native. It has leaned increasingly into AI and user-owned data. This Hall is for the NEAR community.",
            'injective'      => "Injective is a Cosmos layer-1 built specifically for finance — an interoperable chain with native on-chain orderbooks and infrastructure tuned for trading, derivatives, and real-world assets. It is fast, IBC-connected, and finance-first by design. This Hall gathers the Injective community.",
            'cryptoorgchain' => "Cronos POS, the Crypto.org Chain, is a Cosmos-based network focused on payments and everyday use, part of the wider Crypto.com ecosystem. CRO is its native token, used to stake and help secure the chain. This Hall is for the Cronos POS community.",
            'jackal'         => "Jackal is a decentralized storage network on Cosmos — a private, self-custodial alternative to big-tech cloud storage. Files are encrypted and spread across independent storage providers, so only you hold the keys to your own data. This Hall is for the Jackal community.",
            'kujira'         => "Kujira is a sovereign Cosmos layer-1 built for sustainable DeFi — a semi-permissioned chain where new apps are voted in through governance to keep quality high. It grew a tight-knit community around practical tools for everyday DeFi users. This Hall is for the Kujira community.",
            'thorchain'      => "THORChain is a decentralized network for swapping native assets across chains — trade real BTC for real ETH with no wrapped tokens and no central custodian. RUNE is the settlement asset that ties the whole network together. This Hall is home for the THORChain community.",
            'polkadot'       => "Polkadot is a network of specialized blockchains — parachains that share security and interoperate, a layer-0 designed for many chains to work as one. DOT secures the relay chain and drives its on-chain governance. This Hall gathers the Polkadot community.",
            'dungeon'        => "Dungeon Chain is a Cosmos chain built for gaming — home to an on-chain idle RPG, a DEX, and games settled natively in DGN, with its own Bitcoin bridge. It is a purpose-built playground for on-chain gamers. This Hall is for the Dungeon Chain community.",
            'bitcoin'        => "Bitcoin is the original blockchain — the first and most secure decentralized money, and the reference point every other chain is measured against. It is less about apps and more about sound, censorship-resistant value anyone can hold. This Hall is home for the Bitcoin community.",
        ];
    }
}

if (!function_exists('bcc_trust_replace_chain_description')) {
    /**
     * Replace one chain's description, only while it is byte-for-byte $old.
     *
     * CAST to binary: the column's collation ignores case, accents and trailing
     * spaces, and an edit of only those must survive.
     *
     * @return int|false rows changed, false when the write failed
     */
    function bcc_trust_replace_chain_description(string $slug, string $old, string $new)
    {
        global $wpdb;

        $table = \BCC\Core\DB\DB::table('chains');
        $rows  = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET description = %s
              WHERE slug = %s
                AND CAST(description AS BINARY) = CAST(%s AS BINARY)",
            $new,
            $slug,
            $old
        ));

        return $rows === false ? false : (int) $rows;
    }
}

if (!function_exists('bcc_trust_refresh_chain_identity')) {
    function bcc_trust_refresh_chain_identity(): string
    {
        global $wpdb;

        $table    = \BCC\Core\DB\DB::table('chains');
        $previous = bcc_trust_previous_chain_descriptions();
        $replaced = [];

        foreach (bcc_onchain_chain_identity_defaults() as $slug => $identity) {
            if (!isset($previous[$slug])) {
                continue;
            }
            $rows = bcc_trust_replace_chain_description($slug, $previous[$slug], $identity[1]);
            if ($rows === false) {
                return BCC_TRUST_MIGRATION_INCOMPLETE;
            }
            if ($rows > 0) {
                $replaced[] = $slug;
            }
        }

        $token = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET native_token = %s
              WHERE slug = %s
                AND CAST(native_token AS BINARY) = CAST(%s AS BINARY)",
            'POL',
            'polygon',
            'MATIC'
        ));
        if ($token === false) {
            return BCC_TRUST_MIGRATION_INCOMPLETE;
        }

        \BCC\Trust\Onchain\Repositories\ChainRepository::clearCache();

        \BCC\Core\Log\Logger::info(sprintf(
            '[bcc-trust] chain identity refresh: %d descriptions replaced (%s); polygon token %s',
            count($replaced),
            $replaced === [] ? 'none' : implode(', ', $replaced),
            $token > 0 ? 'changed to POL' : 'left as stored'
        ));

        return BCC_TRUST_MIGRATION_COMPLETE;
    }
}

if (!function_exists('bcc_trust_refresh_juno_description')) {
    /**
     * Juno's Hall text says who may add an app's code. Replaces the text of
     * December 2026, and nothing a member of staff has written since.
     */
    function bcc_trust_refresh_juno_description(): string
    {
        $rows = bcc_trust_replace_chain_description(
            'juno',
            "Juno is a blockchain where anyone can publish and use apps. People who stake its token, JUNO, vote on changes to the network. This Hall is for people who use Juno.",
            bcc_onchain_chain_identity_defaults()['juno'][1]
        );
        if ($rows === false) {
            return BCC_TRUST_MIGRATION_INCOMPLETE;
        }

        \BCC\Trust\Onchain\Repositories\ChainRepository::clearCache();

        \BCC\Core\Log\Logger::info(
            '[bcc-trust] juno description refresh: ' . ($rows > 0 ? 'replaced' : 'left as stored')
        );

        return BCC_TRUST_MIGRATION_COMPLETE;
    }
}
