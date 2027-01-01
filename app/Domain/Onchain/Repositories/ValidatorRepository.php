<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ValidatorRow object{
 *     id: string,
 *     wallet_link_id: string|null,
 *     operator_address: string,
 *     chain_id: string,
 *     moniker: string|null,
 *     status: string,
 *     commission_rate: string|null,
 *     commission_read_at?: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     delegator_count_at: string|null,
 *     uptime_30d: string|null,
 *     uptime_at: string|null,
 *     uptime_window_blocks: string|null,
 *     uptime_missed_blocks: string|null,
 *     jailed_count: string|null,
 *     voting_power_rank: string|null,
 *     fetched_at: string,
 *     expires_at: string,
 *     last_enriched_at: string|null,
 *     next_enrichment_at: string|null,
 *     retry_after: string|null,
 *     enrichment_attempts: string,
 *     identity: string|null,
 *     logo_url: string|null,
 *     logo_source_ref: string|null,
 *     logo_checked_at: string|null
 * }
 *
 * @phpstan-type ValidatorWithChain object{
 *     id: string,
 *     wallet_link_id: string|null,
 *     operator_address: string,
 *     chain_id: string,
 *     moniker: string|null,
 *     status: string,
 *     commission_rate: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     uptime_30d: string|null,
 *     jailed_count: string|null,
 *     voting_power_rank: string|null,
 *     fetched_at: string,
 *     expires_at: string,
 *     chain_slug: string,
 *     chain_name: string,
 *     explorer_url: string|null,
 *     native_token: string|null
 * }
 *
 * @phpstan-type ValidatorTopForProject object{
 *     id: string,
 *     operator_address: string,
 *     chain_id: string,
 *     moniker: string|null,
 *     status: string,
 *     commission_rate: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     uptime_30d: string|null,
 *     jailed_count: string|null,
 *     voting_power_rank: string|null,
 *     fetched_at: string,
 *     chain_slug: string,
 *     chain_name: string
 * }
 *
 * @phpstan-type ValidatorCardRow object{
 *     validator_id: int|numeric-string,
 *     chain_slug: string,
 *     chain_name: string,
 *     operator_address: string,
 *     status: string,
 *     uptime_30d: string|null,
 *     uptime_at: string|null,
 *     uptime_window_blocks: string|null,
 *     uptime_missed_blocks: string|null,
 *     commission_rate: string|null,
 *     voting_power_rank: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     jailed_count: string|null,
 *     fetched_at: string,
 *     logo_url: string|null,
 *     moniker: string,
 *     chain_id: int|numeric-string,
 *     chain_type: string,
 *     native_token: string|null,
 *     last_indexed_at: string|null,
 *     vote_account: string|null
 * }
 *
 * @phpstan-type ValidatorCardPageRow object{
 *     page_id: int|numeric-string,
 *     validator_id: int|numeric-string,
 *     chain_slug: string,
 *     chain_name: string,
 *     operator_address: string,
 *     status: string,
 *     uptime_30d: string|null,
 *     uptime_at: string|null,
 *     uptime_window_blocks: string|null,
 *     uptime_missed_blocks: string|null,
 *     commission_rate: string|null,
 *     voting_power_rank: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     jailed_count: string|null,
 *     fetched_at: string,
 *     logo_url: string|null,
 *     moniker: string,
 *     chain_id: int|numeric-string,
 *     chain_type: string,
 *     native_token: string|null,
 *     last_indexed_at: string|null,
 *     vote_account: string|null
 * }
 *
 * @phpstan-type ValidatorAggregateStats object{
 *     chains_count: string,
 *     active_count: string|null,
 *     total_stake: string,
 *     total_delegators: string
 * }
 *
 * @phpstan-type ValidatorIdWithChain object{
 *     id: string,
 *     wallet_link_id: string|null,
 *     operator_address: string,
 *     chain_id: string,
 *     moniker: string|null,
 *     status: string,
 *     commission_rate: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     uptime_30d: string|null,
 *     jailed_count: string|null,
 *     voting_power_rank: string|null,
 *     chain_slug: string,
 *     chain_type: string,
 *     chain_name: string,
 *     vote_account: string|null
 * }
 *
 * @phpstan-type ValidatorBulkExistingRow object{
 *     id: string,
 *     operator_address: string,
 *     moniker: string|null,
 *     status: string,
 *     commission_rate: string|null,
 *     total_stake: string|null,
 *     jailed_count: string|null,
 *     voting_power_rank: string|null,
 *     enrichment_attempts: string,
 *     fetched_at: string,
 *     vote_account: string|null
 * }
 *
 * @phpstan-type ValidatorCountByChain object{
 *     chain_id: string,
 *     cnt: string,
 *     last_fetched: string|null
 * }
 */
final class ValidatorRepository
{
    /**
     * `logo_source_ref` of a logo staff removed. No real source looks like it,
     * and nothing fetches a logo for a validator that carries it.
     */
    public const LOGO_REMOVED_REF = 'removed-by-staff';

    use GuardsReadFailures;

    /** @var string Explicit column list — must match schema-validators.php. */
    private const COLUMNS = 'id, wallet_link_id, operator_address, chain_id, moniker, status,
                 commission_rate, commission_read_at, total_stake, self_stake, delegator_count, delegator_count_at,
                 uptime_30d, uptime_at, uptime_window_blocks, uptime_missed_blocks,
                 jailed_count, voting_power_rank, fetched_at, expires_at,
                 last_enriched_at, next_enrichment_at, retry_after, enrichment_attempts,
                 identity, vote_account, logo_url, logo_source_ref, logo_checked_at';

    /** The figures a fetcher may ask to have cleared (see clearedColumns()). */
    private const CLEARABLE = ['total_stake', 'self_stake', 'commission_rate'];

    /**
     * What a row loses when its validator has left the chain's list. The rank,
     * stake, delegator and uptime figures go with the status: the index writes
     * them only on rows it returns, so on these rows they are as old as the
     * status, and a kept rank collides with the validator that holds it now.
     * The delegator count's and uptime's read clocks go too, so a returning
     * validator is read again at once.
     */
    private const RETIRED_SET = "status = 'inactive',
                    voting_power_rank = NULL,
                    total_stake = NULL,
                    self_stake = NULL,
                    delegator_count = NULL,
                    delegator_count_at = NULL,
                    uptime_30d = NULL,
                    uptime_at = NULL,
                    uptime_window_blocks = NULL,
                    uptime_missed_blocks = NULL";

    /** A chain's read queue takes one wallet-linked row for this many others. */
    private const LINKED_EVERY = 4;

    public static function table(): string
    {
        return DB::table('onchain_validators');
    }

    /**
     * Batched moniker resolution for a set of (chain_id, operator_address)
     * pairs. Used by the who-to-follow recommender to label the
     * "Backs {moniker} too" reason line without an N+1 across candidates.
     *
     * Returns a map keyed `"<chainId>:<operatorAddress>"` → moniker.
     * Pairs that don't resolve (un-indexed validator) are absent from
     * the map; the caller falls back to a generic label.
     *
     * Bounded (§4): an explicit `IN (...)` over the composite key,
     * capped at 100 pairs (the recommender only resolves monikers for
     * its final, already-bounded result set). Reads `moniker` only — no
     * SELECT *.
     *
     * @param list<array{chain_id: int, operator_address: string}> $pairs
     * @return array<string, string>  "chainId:operatorAddress" => moniker
     */
    public static function getMonikersByAddresses(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        // Dedupe by composite key; cap defensively.
        $clean = [];
        foreach ($pairs as $pair) {
            $chainId = (int) ($pair['chain_id'] ?? 0);
            $address = (string) ($pair['operator_address'] ?? '');
            if ($chainId > 0 && $address !== '') {
                $clean[$chainId . ':' . $address] = ['chain_id' => $chainId, 'operator_address' => $address];
            }
            if (count($clean) >= 100) {
                break;
            }
        }
        if ($clean === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();

        $conditions = [];
        $params     = [];
        foreach ($clean as $pair) {
            $conditions[] = '(chain_id = %d AND operator_address = %s)';
            $params[]     = $pair['chain_id'];
            $params[]     = $pair['operator_address'];
        }
        $whereSql = implode(' OR ', $conditions);

        /** @var list<array{chain_id: string, operator_address: string, moniker: string|null}>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT chain_id, operator_address, moniker
                   FROM {$table}
                  WHERE {$whereSql}
                  LIMIT 100",
                ...$params
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $moniker = $row['moniker'];
            if ($moniker !== null && $moniker !== '') {
                $out[(int) $row['chain_id'] . ':' . (string) $row['operator_address']] = (string) $moniker;
            }
        }
        return $out;
    }

    /**
     * Resolve the first validator row backing a peepso-page, with its
     * chain slug. Used by CardViewService to surface `claim_target`
     * on the validator card view-model so the §N8 claim flow knows
     * which entity_id + chain_slug to send back to the claim endpoint.
     *
     * Two resolution paths (tried in order):
     *
     *   1. wallet_link join — for pages an operator has already linked
     *      a wallet to (the post-link state). This is the canonical
     *      claimed/in-flight path.
     *
     *   2. _bcc_onchain_validator_id post_meta fallback — for system-minted
     *      placeholder pages (ValidatorPageMinter) where no wallet has
     *      been linked yet. Without this fallback the WANTED claim CTA
     *      can't render on unclaimed validator placeholders because
     *      CardViewService would receive null and skip claim_target.
     *
     * Validator pages typically map 1:1 to a single validator row; the
     * LIMIT 1 in each path is defensive against transitional re-indexing.
     *
     * @return object{validator_id: numeric-string, chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null}|null
     */
    public static function findFirstByPageId(int $pageId): ?object
    {
        return self::firstByPageId($pageId, false);
    }

    /**
     * FAIL-CLOSED {@see findFirstByPageId()}: a failed read throws instead
     * of reading as "no validator". For relationship changes, which must not
     * mistake "could not read" for "not a validator page".
     *
     * @return object{validator_id: numeric-string, chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null}|null
     * @throws RepositoryReadFailure
     */
    public static function findFirstByPageIdStrict(int $pageId): ?object
    {
        return self::firstByPageId($pageId, true);
    }

    /**
     * Does a validator row bind to this page, by either binding, whether or
     * not the row's chain record still exists (a removed network's does not)?
     * For public reads of what was written on the page, never for rights:
     * those use {@see findFirstByPageId()}, which requires the chain. A read
     * that fails answers no.
     */
    public static function isBoundToPage(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();

        // One statement, so a failed read cannot fall through to a partial answer.
        $rows = self::runRead($wpdb->prepare(
            "SELECT 1 AS bound
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
              WHERE w.post_id = %d
              UNION ALL
             SELECT 1 AS bound
               FROM {$wpdb->postmeta} pm
               JOIN {$table} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
              WHERE pm.meta_key = '_bcc_onchain_validator_id'
                AND pm.post_id  = %d
              LIMIT 1",
            $pageId,
            $pageId
        ), __FUNCTION__, false);

        return $rows !== [];
    }

    /**
     * The two-leg resolution behind both variants, read through runRead()
     * (a failed read, including wpdb's pre-flush bail, is never read as a
     * row): no row, or a throw when $failClosed.
     *
     * @return object{validator_id: numeric-string, chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null}|null
     * @throws RepositoryReadFailure when $failClosed and a read fails
     */
    private static function firstByPageId(int $pageId, bool $failClosed): ?object
    {
        if ($pageId <= 0) {
            return null;
        }

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();
        $stopped = StoppedNetworks::stoppedSql('v.operator_address');

        /** @var list<object{validator_id: numeric-string, chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT v.id AS validator_id, c.slug AS chain_slug,
                    c.chain_type, c.name AS chain_name, v.operator_address, v.vote_account
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
               JOIN {$chains} c ON c.id = v.chain_id
              WHERE w.post_id = %d
              ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 1",
            $pageId
        ), __FUNCTION__, $failClosed);

        if ($rows !== []) {
            return $rows[0];
        }

        // Fallback: placeholder pages minted by ValidatorPageMinter have
        // no wallet_link yet — the page<->validator binding lives in
        // post_meta until a real claim creates a wallet_link.
        /** @var list<object{validator_id: numeric-string, chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT v.id AS validator_id, c.slug AS chain_slug,
                    c.chain_type, c.name AS chain_name, v.operator_address, v.vote_account
               FROM {$wpdb->postmeta} pm
               JOIN {$table} v  ON v.id = CAST(pm.meta_value AS UNSIGNED)
               JOIN {$chains} c ON c.id = v.chain_id
              WHERE pm.meta_key = '_bcc_onchain_validator_id'
                AND pm.post_id  = %d
              ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 1",
            $pageId
        ), __FUNCTION__, $failClosed);

        return $rows[0] ?? null;
    }

    /**
     * Enumerate every validator row backing a peepso-page, one per chain.
     *
     * §K3 — used by CardViewService to populate the `chains` view-model
     * field on validator cards. When an operator runs validators on
     * multiple chains and links each wallet to the same peepso-page,
     * this method returns one row per chain in chain-name order.
     *
     * Two resolution paths (mirrors findFirstByPageId):
     *
     *   1. wallet_link join — for pages with operator-linked wallets.
     *      Returns multi-chain rows when an operator has linked wallets
     *      on several chains to the same peepso-page.
     *
     *   2. _bcc_onchain_validator_id post_meta fallback — for placeholder
     *      pages with no wallet_link yet. Always returns at most one row
     *      because the minter binds one placeholder page to exactly one
     *      validator. The multi-chain case can't apply pre-claim.
     *
     * Bounded: result count is the number of distinct chains an operator
     * runs on (single-digit in practice — Cosmos Hub + Osmosis + Injective
     * is the realistic ceiling), no LIMIT needed but kept defensively
     * to cap pathological data at 32.
     *
     * @return list<object{validator_id: int, chain_slug: string, chain_name: string, operator_address: string, moniker: string|null}>
     */
    public static function findAllByPageId(int $pageId): array
    {
        if ($pageId <= 0) {
            return [];
        }

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();
        $stopped = StoppedNetworks::stoppedSql('v.operator_address');

        /**
         * @var list<object{
         *     validator_id: numeric-string,
         *     chain_slug: string,
         *     chain_name: string,
         *     operator_address: string,
         *     moniker: string|null
         * }> $rows
         */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT v.id AS validator_id,
                    c.slug AS chain_slug,
                    c.name AS chain_name,
                    v.operator_address AS operator_address,
                    v.moniker
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
               JOIN {$chains}  c ON c.id = v.chain_id
              WHERE w.post_id = %d
              ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 32",
            $pageId
        ));

        if (empty($rows)) {
            // Fallback: placeholder pages bind to a single validator via
            // post_meta. At most one row, by construction.
            /**
             * @var list<object{
             *     validator_id: numeric-string,
             *     chain_slug: string,
             *     chain_name: string,
             *     operator_address: string,
             *     moniker: string|null
             * }> $rows
             */
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT v.id AS validator_id,
                        c.slug AS chain_slug,
                        c.name AS chain_name,
                        v.operator_address AS operator_address,
                        v.moniker
                   FROM {$wpdb->postmeta} pm
                   JOIN {$table} v  ON v.id = CAST(pm.meta_value AS UNSIGNED)
                   JOIN {$chains} c ON c.id = v.chain_id
                  WHERE pm.meta_key = '_bcc_onchain_validator_id'
                    AND pm.post_id  = %d
                  ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
                  LIMIT 1",
                $pageId
            ));
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = (object) [
                'validator_id'     => (int) $row->validator_id,
                'chain_slug'       => $row->chain_slug,
                'chain_name'       => $row->chain_name,
                'operator_address' => $row->operator_address,
                'moniker'          => $row->moniker,
            ];
        }
        return $out;
    }

    /**
     * Batch card-projection for a whole cards-list page of validator
     * pages. One combined fetch replacing the 4 per-page projections
     * (findFirstByPageId / findAllByPageId / findSignalsByPageId /
     * findLogoByPageId) the per-card path runs — the row carries the
     * union of their columns so CardViewService derives claim_target +
     * chains + onchain_signals + logo from a single map.
     *
     * Preserves the two-path resolution semantics of the per-page
     * methods: wallet_link join first for every page; the
     * `_bcc_onchain_validator_id` post_meta fallback runs ONLY for
     * pages the first query missed (placeholder pages with no
     * wallet_link yet), and contributes at most one row per page —
     * matching the per-page fallbacks' LIMIT 1.
     *
     * Rows are ordered chain-name ASC per page. Note: the per-page
     * LIMIT 1 projections (claim_target / signals / logo) picked an
     * arbitrary row on multi-chain pages; "first row" from this batch
     * is deterministically the alphabetically-first chain — a benign
     * tightening, not a behavior contract change.
     *
     * Bounded: caller-paginated IN-list (cards per_page ≤ 50) × the
     * defensive 32-chain ceiling per page → LIMIT 1600.
     *
     * @param list<int> $pageIds
     * @return array<int, list<object>> page_id => rows (chain-name ASC).
     * @phpstan-return array<int, list<ValidatorCardRow>>
     */
    public static function findCardRowsByPageIds(array $pageIds): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = array_keys($ids);

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();
        $stopped = StoppedNetworks::stoppedSql('v.operator_address');

        // ⚠ v.moniker rides along DELIBERATELY. The card's display name
        // used to come from the frozen post_title; taking it from here means
        // the batch that already feeds chains, signals and the logo answers
        // the name too, so a 24-card directory grid pays ZERO extra queries
        // for it. Both SELECTs below share this list.
        $selectCols =
            "v.id AS validator_id, c.slug AS chain_slug, c.name AS chain_name,
             v.operator_address, v.status, v.uptime_30d, v.uptime_at,
             v.uptime_window_blocks, v.uptime_missed_blocks, v.commission_rate,
             v.voting_power_rank, v.total_stake, v.self_stake,
             v.delegator_count, v.jailed_count, v.fetched_at, v.logo_url,
             v.moniker, v.chain_id, c.chain_type, c.native_token, v.last_indexed_at,
             v.vote_account";

        $ph = implode(',', array_fill(0, count($idList), '%d'));

        /** @var list<ValidatorCardPageRow> $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT w.post_id AS page_id, {$selectCols}
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
               JOIN {$chains}  c ON c.id = v.chain_id
              WHERE w.post_id IN ({$ph})
              ORDER BY w.post_id ASC, {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 1600",
            ...$idList
        ));

        $out = [];
        foreach ($rows as $row) {
            $pageId = (int) $row->page_id;
            if ($pageId > 0) {
                $out[$pageId][] = $row;
            }
        }

        // Fallback ONLY for pages the wallet_link join missed —
        // placeholder pages bind to a single validator via post_meta
        // until a real claim creates a wallet_link.
        $missing = [];
        foreach ($idList as $id) {
            if (!isset($out[$id])) {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            $phMissing = implode(',', array_fill(0, count($missing), '%d'));

            /** @var list<ValidatorCardPageRow> $fallbackRows */
            $fallbackRows = $wpdb->get_results($wpdb->prepare(
                "SELECT pm.post_id AS page_id, {$selectCols}
                   FROM {$wpdb->postmeta} pm
                   JOIN {$table} v  ON v.id = CAST(pm.meta_value AS UNSIGNED)
                   JOIN {$chains} c ON c.id = v.chain_id
                  WHERE pm.meta_key = '_bcc_onchain_validator_id'
                    AND pm.post_id IN ({$phMissing})
                  ORDER BY pm.post_id ASC, {$stopped} ASC, c.name ASC
                  LIMIT 1600",
                ...$missing
            ));

            foreach ($fallbackRows as $row) {
                $pageId = (int) $row->page_id;
                // First row per page only — mirrors the per-page
                // fallbacks' LIMIT 1 (one placeholder = one validator
                // by construction; dup meta rows are pathological).
                if ($pageId > 0 && !isset($out[$pageId])) {
                    $out[$pageId] = [$row];
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return int|false Inserted/updated row ID, or false on failure.
     */
    public static function upsert(array $data, int $walletLinkId, int $ttlSeconds = 3600)
    {
        global $wpdb;
        $table = self::table();

        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);

        // F-141: look the row up by the table's REAL unique key,
        // uq_chain_operator (chain_id, operator_address). The lookup used to
        // include wallet_link_id, so a validator the indexer had already
        // bulk-inserted (wallet_link_id NULL) was missed, the plain INSERT
        // below then collided with the unique key, and the method returned a
        // STALE $wpdb->insert_id from an unrelated earlier insert — the
        // validator was never linked to the verified wallet, silently.
        //
        // The owner is read THROUGH wallet_links: disconnecting a wallet
        // hard-deletes its wallet_links row without nulling
        // onchain_validators.wallet_link_id, so a raw id here can point at a
        // link that no longer exists. A dangling owner is treated as
        // unlinked — otherwise a legitimate re-claim after unlink would be
        // refused on every seed run, forever — and claiming it heals the row.
        $wallets     = WalletRepository::table();
        $existingRow = $wpdb->get_row($wpdb->prepare(
            "SELECT v.id, wl.id AS live_link_id
               FROM {$table} v
               LEFT JOIN {$wallets} wl ON wl.id = v.wallet_link_id
              WHERE v.chain_id = %d AND v.operator_address = %s
              LIMIT 1",
            (int) $data['chain_id'],
            $data['operator_address']
        ));
        if ($existingRow === null && $wpdb->last_error !== '') {
            return false;
        }

        $existing = null;
        if ($existingRow !== null) {
            $owner = $existingRow->live_link_id === null ? null : (int) $existingRow->live_link_id;
            // A row already linked to a DIFFERENT wallet link is not taken
            // over here: this path seeds on verify and has no authority to
            // re-home another link's validator. Unlinked (bulk-indexed) rows
            // and rows already ours are claimed/refreshed below.
            if ($owner !== null && $owner !== $walletLinkId) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] validator upsert: row already linked to another wallet; not re-homed', [
                    'validator_id'      => (int) $existingRow->id,
                    'chain_id'          => (int) $data['chain_id'],
                    'existing_link_id'  => $owner,
                    'requested_link_id' => $walletLinkId,
                ]);
                return false;
            }
            $existing = (int) $existingRow->id;
        }

        $row = [
            'wallet_link_id'   => $walletLinkId,
            'operator_address' => $data['operator_address'],
            'chain_id'         => (int) $data['chain_id'],
        ];
        $format = ['%d', '%s', '%d'];

        // `keep_moniker`: a fetcher whose names could not be read this run
        // (Solana) asks for a stored moniker to be left exactly as it is. A
        // NEW row still starts from the moniker it sent.
        if (!($existing !== null && ($data['keep_moniker'] ?? false) === true)) {
            $row['moniker'] = isset($data['moniker']) ? sanitize_text_field($data['moniker']) : null;
            $format[]       = '%s';
        }

        // A fetch that could not read the status leaves it out (the Polkadot
        // single-validator call keeps only the values it can map). An UPDATE
        // then keeps the stored status, the same rule as enrichByOperator();
        // only a NEW row starts at 'unknown'. Never guess over a known value.
        if (isset($data['status']) || $existing === null) {
            $row['status'] = sanitize_text_field($data['status'] ?? 'unknown');
            $format[]      = '%s';
        }

        $row['jailed_count'] = $data['jailed_count'] ?? 0;
        $row['fetched_at']   = current_time('mysql', true);
        $row['expires_at']   = $expiresAt;
        array_push($format, '%d', '%s', '%s');

        // Nullable floats: only include when non-null to avoid %f converting NULL to 0.00.
        // On INSERT, omitted columns get DEFAULT NULL from schema.
        // On UPDATE, omitted columns keep their existing value.
        $nullableFloats = [
            'commission_rate'   => $data['commission_rate'] ?? null,
            'total_stake'       => $data['total_stake'] ?? null,
            'self_stake'        => $data['self_stake'] ?? null,
            'uptime_30d'        => $data['uptime_30d'] ?? null,
        ];
        foreach ($nullableFloats as $col => $val) {
            if ($val !== null) {
                $row[$col] = (float) $val;
                $format[]  = '%f';
            }
        }

        // Nullable ints — same pattern.
        $nullableInts = [
            'delegator_count'   => $data['delegator_count'] ?? null,
            'voting_power_rank' => $data['voting_power_rank'] ?? null,
        ];
        foreach ($nullableInts as $col => $val) {
            if ($val !== null) {
                $row[$col] = (int) $val;
                $format[]  = '%d';
            }
        }

        // The count's own age: stamped only when THIS fetch read it (see
        // enrichByOperator() for why `fetched_at` cannot say it).
        if (self::countWasRead($data)) {
            $row['delegator_count_at'] = $row['fetched_at'];
            $format[]                  = '%s';
        }

        // The signing figure's window, missed count and clock (see
        // uptimeColumns()). wpdb writes a null value as NULL.
        foreach (self::uptimeColumns($data, $row['fetched_at']) as $col => $val) {
            $row[$col] = $val;
            $format[]  = '%s';
        }
        foreach (self::clearedColumns($data) as $col) {
            $row[$col] = null;
            $format[]  = '%f';
        }

        if ($existing !== null) {
            if ($wpdb->update($table, $row, ['id' => $existing], $format, ['%d']) === false) {
                return false;
            }
            return $existing;
        }

        // Check the insert itself: on failure $wpdb->insert_id still holds
        // the id of whatever was inserted last on this connection.
        if ($wpdb->insert($table, $row, $format) === false) {
            return false;
        }
        $insertId = (int) $wpdb->insert_id;
        return $insertId > 0 ? $insertId : false;
    }

    /**
     * Enrich a validator row with expensive per-validator data.
     * Matches by (chain_id, operator_address) — works for both
     * wallet-linked and bulk-indexed (NULL wallet_link_id) rows.
     *
     * Only updates columns that have non-null values in $data,
     * preserving existing data for fields the fetcher didn't return, except
     * the ones it asks to clear (clearedColumns(), uptimeColumns()).
     *
     * `retired` = the provider says this is no longer a validator. One answer
     * is not enough to take a validator off, so it counts only together with
     * the index: see retireOneUnlisted().
     */
    /** @param array<string, mixed> $data */
    public static function enrichByOperator(array $data, int $ttlSeconds = HOUR_IN_SECONDS): bool
    {
        global $wpdb;
        $table = self::table();

        $sets   = [];
        $params = [];

        $enrichable = [
            'self_stake'       => '%f',
            'delegator_count'  => '%d',
            'uptime_30d'       => '%f',
            'moniker'          => '%s',
            'status'           => '%s',
            'commission_rate'  => '%f',
            'total_stake'      => '%f',
            'jailed_count'     => '%d',
            'voting_power_rank'=> '%d',
            'identity'         => '%s',
        ];

        // `keep_moniker` (see upsert()): the fetcher could not read names this
        // call, so the moniker it carries is a placeholder. This is an UPDATE
        // of an existing row, so the stored moniker is simply left alone.
        $keepMoniker = ($data['keep_moniker'] ?? false) === true;

        foreach ($enrichable as $col => $fmt) {
            if ($col === 'moniker' && $keepMoniker) {
                continue;
            }
            if (isset($data[$col])) {
                $sets[]   = "{$col} = {$fmt}";
                $params[] = $data[$col];
            }
        }

        foreach (self::uptimeColumns($data, current_time('mysql', true)) as $col => $val) {
            if ($val === null) {
                $sets[] = "{$col} = NULL";
                continue;
            }
            $sets[]   = "{$col} = %s";
            $params[] = $val;
        }
        foreach (self::clearedColumns($data) as $col) {
            $sets[] = "{$col} = NULL";
        }

        // `retired` is an answer of its own, also without a figure beside it.
        if ($sets === [] && ($data['retired'] ?? false) !== true) {
            return false;
        }

        // ⚠ THE COUNT'S OWN CLOCK. `fetched_at` is stamped by this method on
        // EVERY enrichment, by the index sweep on every changed row and on
        // every unchanged row older than 6 h, and by upsert(), so it says
        // "something touched this row", never "the delegator count was read".
        // A count aged from it is re-aged by each of those touches and never
        // comes due. `delegator_count_at` moves ONLY when the fetcher reports
        // it read the count successfully this call (`delegator_count_read`), so
        // a skipped, failed or refused read leaves it alone and the count stays
        // due. NULL means due.
        if (self::countWasRead($data)) {
            $sets[]   = 'delegator_count_at = %s';
            $params[] = current_time('mysql', true);
        }

        // When the fee question was last answered (NEAR). It orders the next
        // reads, so a read that did not happen must not move it.
        if (($data['commission_read'] ?? false) === true) {
            $sets[]   = 'commission_read_at = %s';
            $params[] = current_time('mysql', true);
        }

        // Always update timestamps.
        $sets[]   = 'fetched_at = %s';
        $params[] = current_time('mysql', true);
        $sets[]   = 'expires_at = %s';
        $params[] = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);

        // WHERE clause.
        $params[] = (int) $data['chain_id'];
        $params[] = $data['operator_address'];

        $sql = "UPDATE {$table} SET " . implode(', ', $sets)
             . " WHERE chain_id = %d AND operator_address = %s";

        $result = $wpdb->query($wpdb->prepare($sql, ...$params));
        if ($result === false) {
            return false;
        }

        return ($data['retired'] ?? false) !== true
            || self::retireOneUnlisted((int) $data['chain_id'], (string) $data['operator_address']);
    }

    /**
     * Retire one validator its provider calls retired, but only when the
     * chain's last clean index runs left it out as well (the rule that makes
     * its page read `unknown`, {@see ValidatorStatusProjection::unseenCutoff()}).
     *
     * ⚠ THE LIST CONDITION IS IN THE WRITE, NOT CHECKED BEFORE IT. The hourly
     * reads and the index run can overlap, so a row the index has just returned
     * must be out of reach at the moment of writing. A chain without enough
     * recorded clean runs judges nobody.
     *
     * @return bool false when the write failed; a row left alone is true
     */
    private static function retireOneUnlisted(int $chainId, string $operatorAddress): bool
    {
        $cutoff = ValidatorStatusProjection::unseenCutoff($chainId);
        if ($cutoff === null) {
            return true;
        }

        global $wpdb;
        $table = self::table();

        return $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET " . self::RETIRED_SET . self::retiredCommissionSet($chainId) . "
              WHERE chain_id = %d
                AND operator_address = %s
                AND status <> 'jailed'
                AND (last_indexed_at IS NULL OR last_indexed_at < %s)",
            $chainId,
            $operatorAddress,
            $cutoff
        )) !== false;
    }

    /**
     * On Polkadot a retired row's commission goes with its stake: no later read
     * brings one, so the old one would stand as current for good. Other chains
     * keep theirs.
     */
    private static function retiredCommissionSet(int $chainId): string
    {
        $chain = ChainRepository::getById($chainId);

        return $chain !== null && $chain->chain_type === 'polkadot' ? ', commission_rate = NULL' : '';
    }

    /**
     * The columns the fetcher asks to have emptied (`clear`): it learned that
     * the stored figure no longer holds. A column it sends a value for is
     * written, not emptied. A null value alone never clears: it means "not read".
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function clearedColumns(array $data): array
    {
        $clear = $data['clear'] ?? [];
        if (!is_array($clear)) {
            return [];
        }

        return array_values(array_filter(
            self::CLEARABLE,
            static fn (string $col): bool => in_array($col, $clear, true) && !isset($data[$col])
        ));
    }

    /**
     * Did the fetcher that produced `$data` READ the delegator count this call?
     *
     * True only for an explicit `delegator_count_read === true` alongside a
     * real value. A fetcher that never sets the flag (every non-Cosmos driver)
     * and a Cosmos fetch that kept the previous value (skipped as fresh, or the
     * request failed) both answer false, so neither can move the count's clock.
     *
     * @param array<string, mixed> $data
     */
    private static function countWasRead(array $data): bool
    {
        return ($data['delegator_count_read'] ?? false) === true
            && isset($data['delegator_count']);
    }

    /**
     * The signing figure's columns to write beside `uptime_30d`:
     *  - the fetcher measured it this call (`uptime_read`): the block window it
     *    covers, the missed count, and `uptime_at` = $now;
     *  - there is nothing to measure (`uptime_clear`): all four NULL;
     *  - otherwise nothing, so the stored figure and its clock stay.
     *
     * `uptime_30d` itself is written by the callers' own value handling, which
     * also serves fetchers that report no block window (NEAR).
     *
     * @param array<string, mixed> $data
     * @return array<string, int|string|null>
     */
    private static function uptimeColumns(array $data, string $now): array
    {
        if (($data['uptime_clear'] ?? false) === true) {
            return [
                'uptime_30d'           => null,
                'uptime_at'            => null,
                'uptime_window_blocks' => null,
                'uptime_missed_blocks' => null,
            ];
        }

        if (
            ($data['uptime_read'] ?? false) !== true
            || !isset($data['uptime_30d'], $data['uptime_window_blocks'], $data['uptime_missed_blocks'])
        ) {
            return [];
        }

        return [
            'uptime_at'            => $now,
            'uptime_window_blocks' => (int) $data['uptime_window_blocks'],
            'uptime_missed_blocks' => (int) $data['uptime_missed_blocks'],
        ];
    }

    /** Rows per statement when stamping last_indexed_at. */
    private const MARK_INDEXED_CHUNK = 500;

    /**
     * Stamp `last_indexed_at = $runAt` on the rows a CLEAN index run of
     * $chainId returned.
     *
     * Called only after a fetch passed partial-fetch detection, with the
     * run's own start instant, which {@see \BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns}
     * records too. So a row is "returned by run R" exactly when its
     * `last_indexed_at >= R`. ValidatorStatusProjection reads an `active` row
     * that the last two clean runs left out as `unknown`.
     *
     * A separate, bounded statement (500 addresses each), not part of
     * bulkUpsert's change detection: stamping every returned row is the
     * point, and folding it into the upsert would turn its "unchanged, zero
     * writes" rows into writes.
     *
     * @param list<string> $operatorAddresses
     * @return bool false when any statement failed; the caller then does not
     *              record the run, so a failed stamp can never make rows
     *              read `unknown`
     */
    public static function markIndexed(int $chainId, array $operatorAddresses, string $runAt): bool
    {
        if ($chainId <= 0) {
            return false;
        }

        $addresses = [];
        foreach ($operatorAddresses as $address) {
            if (is_string($address) && $address !== '') {
                $addresses[$address] = true;
            }
        }
        if ($addresses === []) {
            return true;
        }

        global $wpdb;
        $table = self::table();

        foreach (array_chunk(array_keys($addresses), self::MARK_INDEXED_CHUNK) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '%s'));
            $ok = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET last_indexed_at = %s WHERE chain_id = %d AND operator_address IN ({$ph})",
                $runAt,
                $chainId,
                ...$chunk
            ));
            if ($ok === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The chain's `active` rows, and how many of them retireUnlisted() would
     * take for $listedSince, split by whether anything has read the row since
     * $readSince (`fetched_at`, which a one-by-one read moves).
     *
     * @return array{active: int, recent: int, unread: int}|null null when the read failed
     */
    public static function countUnlisted(int $chainId, string $listedSince, string $readSince): ?array
    {
        if ($chainId <= 0 || $listedSince === '' || $readSince === '') {
            return null;
        }

        global $wpdb;
        $table = self::table();

        /** @var object{active_rows: numeric-string, unlisted_rows: numeric-string, recent_rows: numeric-string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS active_rows,
                    COALESCE(SUM(last_indexed_at IS NULL OR last_indexed_at < %s), 0) AS unlisted_rows,
                    COALESCE(SUM((last_indexed_at IS NULL OR last_indexed_at < %s) AND fetched_at >= %s), 0) AS recent_rows
               FROM {$table}
              WHERE chain_id = %d AND status = 'active'",
            $listedSince,
            $listedSince,
            $readSince,
            $chainId
        ));

        if (!is_object($row) || (string) $wpdb->last_error !== '') {
            return null;
        }

        return [
            'active' => (int) $row->active_rows,
            'recent' => (int) $row->recent_rows,
            'unread' => (int) $row->unlisted_rows - (int) $row->recent_rows,
        ];
    }

    /**
     * Retire rows of one chain that its list no longer returns: still
     * `active`, and not returned since $listedSince. At most $limit of them,
     * the longest off the list first (never returned counts as longest).
     *
     * ⚠ CALL ONLY AFTER A COMPLETE RUN HAS BEEN RECORDED. A failed, empty or
     * partial read says nothing about who has left.
     *
     * The figures go with the status (RETIRED_SET). A validator that returns is
     * written back by the next index run. `fetched_at` is left alone: nothing
     * was read.
     *
     * @return int|null rows changed; null when the write failed
     */
    public static function retireUnlisted(int $chainId, string $listedSince, int $limit): ?int
    {
        if ($chainId <= 0 || $listedSince === '' || $limit <= 0) {
            return 0;
        }

        global $wpdb;
        $table = self::table();

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET " . self::RETIRED_SET . self::retiredCommissionSet($chainId) . "
              WHERE chain_id = %d
                AND status = 'active'
                AND (last_indexed_at IS NULL OR last_indexed_at < %s)
              ORDER BY last_indexed_at ASC, id ASC
              LIMIT %d",
            $chainId,
            $listedSince,
            $limit
        ));

        return $changed === false ? null : (int) $changed;
    }

    /**
     * Bulk-upsert validators for a chain. Lean write strategy:
     *
     *   1. SELECT existing rows for this chain (1 query)
     *   2. Compare each incoming validator against the existing row
     *   3. NEW rows → INSERT individually (with staggered next_enrichment_at)
     *   4. CHANGED rows → UPDATE individually (data columns + reset retry)
     *   5. UNCHANGED rows → skip entirely (zero writes)
     *   6. Time-gated fetched_at — batch UPDATE for rows not seen in 6h+ (1 query)
     *
     * Write budget at 500 validators, ~20 changed, ~80 stale fetched_at:
     *   20 individual UPDATEs + 1 batch UPDATE = 21 queries (down from 500).
     *
     * ⚠ A STORED VOTE ACCOUNT IS NEVER REPLACED HERE. An entry with another
     * one (or, for a row that has none, with any) belongs to another validator
     * until {@see \BCC\Trust\Onchain\Support\SolanaRowDecision} says
     * otherwise (`accept_vote_account`): it is skipped, and counted as
     * unchanged. An unknown address whose vote account another row has is not
     * added either. The write itself names the identity and vote account it
     * was decided on, so a row that changed in between is left alone.
     *
     * @param array<int, array<string, mixed>> $validators Array of validator data arrays from fetch_all_validators().
     * @param int     $ttlSeconds TTL for expires_at.
     * @return array{total: int, new: int, updated: int, unchanged: int, refreshed: int}
     */
    public static function bulkUpsert(array $validators, int $ttlSeconds = HOUR_IN_SECONDS): array
    {
        $stats = ['total' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'refreshed' => 0];

        if (empty($validators)) {
            return $stats;
        }

        // Contract enforcement: bulkUpsert expects a single-chain batch.
        // A mixed-chain batch would only load existing rows for the first
        // element's chain_id (next query), so validators from any other
        // chain would appear "new" → duplicate INSERTs / UNIQUE key collisions.
        // Fail loudly instead of silently corrupting the table.
        $chainIds = [];
        foreach ($validators as $v) {
            $chainIds[(int) ($v['chain_id'] ?? 0)] = true;
        }
        if (count($chainIds) !== 1 || isset($chainIds[0])) {
            throw new \LogicException(
                'ValidatorRepository::bulkUpsert requires a single-chain batch; got chain_ids=['
                . implode(',', array_keys($chainIds)) . ']'
            );
        }

        // How often to touch fetched_at on unchanged rows (observability).
        // Every 6 hours keeps the "last seen" timestamp useful for dead
        // validator detection without writing on every 4-hour index cycle.
        $fetchedAtStaleThreshold = 6 * HOUR_IN_SECONDS;

        global $wpdb;
        $table     = self::table();
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);
        $now       = current_time('mysql', true);

        // ── Step 1: fetch existing rows for this chain in one query ──────
        $chainId = (int) $validators[0]['chain_id'];
        // Bounded SELECT — the architectural guardrail requires every
        // SELECT to be bounded. 10000 is far above realistic bonded-set
        // sizes (Cosmos chains cap ~200; larger chains cap ~500 via LCD
        // paging) and protects against runaway memory on future chains.
        /** @var list<ValidatorBulkExistingRow>|null $existingRows */
        $existingRows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, operator_address, moniker, status, commission_rate,
                    total_stake, jailed_count, voting_power_rank,
                    enrichment_attempts, fetched_at, vote_account
             FROM {$table}
             WHERE chain_id = %d
             LIMIT 10000",
            $chainId
        ));

        $existing    = [];
        $storedVotes = [];
        foreach ($existingRows ?: [] as $row) {
            $existing[$row->operator_address] = $row;
            if (($row->vote_account ?? null) !== null) {
                $storedVotes[$row->vote_account] = true;
            }
        }

        $stats['total'] = count($validators);

        // Wrap all writes in a transaction so a PHP timeout mid-batch
        // rolls back cleanly instead of leaving partial state.
        // Asked, and answered, BEFORE the try: its catch rolls back, which
        // must never reach a transaction this method did not start.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);
        if ($startToken === null) {
            throw new \RuntimeException('START TRANSACTION failed');
        }
        try {

        // Fail closed if the transaction never opened (DB failover): a no-op
        // START leaves the batch in autocommit, defeating the mid-batch
        // rollback this wrapper provides.
        if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
            throw new \RuntimeException('START TRANSACTION failed');
        }

        // Collect IDs of unchanged rows whose fetched_at is stale (>6h).
        // These get a single batch UPDATE at the end instead of N individual writes.
        $staleFetchedIds = [];

        foreach ($validators as $data) {
            $addr = $data['operator_address'];
            $prev = $existing[$addr] ?? null;

            // F-550: only a fetcher that knows vote accounts (Solana) sends
            // the key. Without it the column is left exactly as it is. Only
            // the base58 alphabet is accepted, so the SQL fragment built from
            // it can carry no quote and no `%` into the prepare() below.
            // A list that carries no fee (NEAR) leaves the key out; the fee
            // enrichment stored is then kept.
            $ownsCommission = array_key_exists('commission_rate', $data);
            // No status means "could not be told this run": the stored one
            // stays, as in upsert() and enrichByOperator(). A NEW row starts
            // at 'unknown'.
            $ownsStatus  = isset($data['status']);
            $ownsVote    = array_key_exists('vote_account', $data);
            $voteAccount = $ownsVote && is_string($data['vote_account'])
                && preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $data['vote_account']) === 1
                ? $data['vote_account']
                : null;
            $sqlVoteNew  = $voteAccount !== null ? $wpdb->prepare('%s', $voteAccount) : 'NULL';

            // A fetcher whose names could not be read this run (Solana) sends
            // `keep_moniker`: a stored moniker is then neither compared nor
            // rewritten, so a failed, refused or empty names read can never
            // blank a stored name. A NEW row still starts from its moniker.
            // `keep_stored_name` says the same of this one row (a Solana
            // validator whose list entry stands under another identity).
            $keepMoniker = ($data['keep_moniker'] ?? false) === true
                || ($data['keep_stored_name'] ?? false) === true;

            $storedVote = $prev->vote_account ?? null;
            if ($ownsVote && ($prev === null
                ? $voteAccount !== null && isset($storedVotes[$voteAccount])
                : $voteAccount !== $storedVote && ($data['accept_vote_account'] ?? false) !== true)
            ) {
                $stats['unchanged']++;
                continue;
            }

            if ($prev === null) {
                // ── NEW ─────────────────────────────────────────────────
                $jitterSec        = crc32($addr) & 0x3FFF;
                $nextEnrichmentAt = gmdate('Y-m-d H:i:s', time() + $jitterSec);

                // Enrichment-only columns (self_stake, delegator_count, uptime_30d)
                // are omitted — they default to NULL in the schema and are populated
                // by the EnrichmentScheduler. Using %f with null would store 0.00
                // instead of NULL, which breaks the "needs enrichment" detection.
                // Build nullable float fragments to preserve NULL (not 0.00)
                $sqlCommission = ($data['commission_rate'] ?? null) !== null
                    ? $wpdb->prepare('%f', (float) $data['commission_rate'])
                    : 'NULL';
                $sqlStake = ($data['total_stake'] ?? null) !== null
                    ? $wpdb->prepare('%f', (float) $data['total_stake'])
                    : 'NULL';

                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$table}
                        (wallet_link_id, operator_address, chain_id, moniker, status,
                         commission_rate, total_stake, jailed_count,
                         voting_power_rank, fetched_at, expires_at, next_enrichment_at, vote_account)
                     VALUES (NULL, %s, %d, %s, %s, {$sqlCommission}, {$sqlStake}, %d, %d, %s, %s, %s, {$sqlVoteNew})",
                    $addr,
                    $chainId,
                    $data['moniker'] ?? null,
                    $data['status'] ?? 'unknown',
                    $data['jailed_count'] ?? 0,
                    $data['voting_power_rank'] ?? null,
                    $now,
                    $expiresAt,
                    $nextEnrichmentAt
                ));
                $stats['new']++;
                continue;
            }

            // ── EXISTING: check if anything the indexer owns has changed ─
            $changed = (!$keepMoniker && ($data['moniker'] ?? null) !== ($prev->moniker ?? null))
                || ($ownsStatus && $data['status']          !== ($prev->status ?? 'unknown'))
                || ($ownsCommission && round((float) ($data['commission_rate'] ?? 0), 2) !== round((float) ($prev->commission_rate ?? 0), 2))
                || round((float) ($data['total_stake'] ?? 0), 6)     !== round((float) ($prev->total_stake ?? 0), 6)
                || (int) ($data['jailed_count'] ?? 0)       !== (int) ($prev->jailed_count ?? 0)
                || (int) ($data['voting_power_rank'] ?? 0)  !== (int) ($prev->voting_power_rank ?? 0)
                || ($ownsVote && $voteAccount !== $storedVote)
                || (int) ($prev->enrichment_attempts ?? 0)  > 0;  // reset stuck validators

            if (!$changed) {
                // UNCHANGED — no per-row write. If fetched_at is stale (>6h),
                // collect the ID for a batch timestamp refresh at the end.
                $fetchedAge = $prev->fetched_at
                    ? (time() - strtotime($prev->fetched_at))
                    : PHP_INT_MAX;

                if ($fetchedAge >= $fetchedAtStaleThreshold) {
                    $staleFetchedIds[] = (int) $prev->id;
                }

                $stats['unchanged']++;
                continue;
            }

            // ── CHANGED — per-row UPDATE (data columns) ─────────────────
            // Build nullable float fragments to preserve NULL (not 0.00)
            $sqlCommission = ($data['commission_rate'] ?? null) !== null
                ? $wpdb->prepare('%f', (float) $data['commission_rate'])
                : 'NULL';
            $sqlStake = ($data['total_stake'] ?? null) !== null
                ? $wpdb->prepare('%f', (float) $data['total_stake'])
                : 'NULL';
            if (!$ownsCommission) {
                $sqlCommission = 'commission_rate';
            }

            // Build nullable voting_power_rank to preserve NULL (not 0)
            // for validators that left the active set.
            $sqlVotingRank = ($data['voting_power_rank'] ?? null) !== null
                ? $wpdb->prepare('%d', (int) $data['voting_power_rank'])
                : 'NULL';

            // F-550: a fetcher that doesn't send vote_account keeps the stored one.
            $sqlVoteKept = $ownsVote ? $sqlVoteNew : 'vote_account';
            $sqlStatus   = $ownsStatus ? $wpdb->prepare('%s', $data['status']) : 'status';
            // Only the row this was decided on: see the method's note.
            $sqlStillIt  = $ownsVote
                ? $wpdb->prepare(' AND operator_address = %s', $addr)
                    . ($storedVote !== null ? $wpdb->prepare(' AND vote_account = %s', $storedVote) : ' AND vote_account IS NULL')
                : '';

            // The moniker is stranger-written text, so it goes through the
            // outer prepare() as an ARGUMENT, never spliced in as a fragment
            // (a `%` in a name must not become a placeholder). Keeping it is
            // writing the stored value back.
            $monikerToWrite = $keepMoniker ? ($prev->moniker ?? null) : ($data['moniker'] ?? null);

            $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                 SET moniker             = %s,
                     status              = {$sqlStatus},
                     commission_rate     = {$sqlCommission},
                     total_stake         = {$sqlStake},
                     jailed_count        = %d,
                     voting_power_rank   = {$sqlVotingRank},
                     vote_account        = {$sqlVoteKept},
                     fetched_at          = %s,
                     expires_at          = %s,
                     enrichment_attempts = 0,
                     retry_after         = NULL
                 WHERE id = %d{$sqlStillIt}",
                $monikerToWrite,
                $data['jailed_count'] ?? 0,
                $now,
                $expiresAt,
                (int) $prev->id
            ));
            $stats['updated']++;
        }

        // ── Step 6: batch timestamp refresh for stale unchanged rows ────
        // Single UPDATE per chunk instead of N individual writes.
        if (!empty($staleFetchedIds)) {
            $chunks = array_chunk($staleFetchedIds, 200);
            foreach ($chunks as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET fetched_at = %s WHERE id IN ({$placeholders})",
                    $now,
                    ...$chunk
                ));
            }
            $stats['refreshed'] = count($staleFetchedIds);
        }

        $wpdb->query('COMMIT');

        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // Invalidate the 1-hour getCountsByChain cache so the partial-fetch
        // detector in ChainRefreshService::index_validators reads fresh
        // counts on the next cycle. Without this, a stale count caused
        // false-positive partial-fetch warnings right after a healthy
        // bulkUpsert added new validators.
        wp_cache_delete('counts_by_chain', 'bcc_onchain_validators');

        return $stats;
    }

    /**
     * Give a Solana validator its new identity address, if it still has the
     * old one and this vote account. False: nothing was changed.
     *
     * @throws \RuntimeException when the write itself failed
     */
    public static function changeIdentity(int $validatorId, string $voteAccount, string $from, string $to): bool
    {
        global $wpdb;
        $table = self::table();

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET operator_address = %s WHERE id = %d AND operator_address = %s AND vote_account = %s",
            $to,
            $validatorId,
            $from,
            $voteAccount
        ));
        if ($changed === false) {
            throw new \RuntimeException('The identity address could not be changed.');
        }

        return $changed === 1;
    }

    /**
     * @return array{items: list<ValidatorWithChain>, total: int, pages: int}
     */
    public static function getForProject(int $postId, int $page = 1, int $perPage = 8, string $orderBy = 'total_stake'): array
    {
        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();

        // Sort key → SQL column. `chain_name` lives on the CHAINS table (c),
        // not on validators: it used to render as `v.chain_name`, an unknown
        // column, so that sort was an SQL error that came back as an empty page.
        $orderColumns = [
            'total_stake'       => 'v.total_stake',
            'voting_power_rank' => 'v.voting_power_rank',
            'commission_rate'   => 'v.commission_rate',
            'delegator_count'   => 'v.delegator_count',
            'uptime_30d'        => 'v.uptime_30d',
            'chain_name'        => 'c.name',
        ];
        if (!isset($orderColumns[$orderBy])) {
            $orderBy = 'total_stake';
        }
        $orderColumn = $orderColumns[$orderBy];

        // Rank, commission and chain name read naturally low-to-high / A-Z;
        // the stake-like metrics read high-to-low.
        $orderDir = in_array($orderBy, ['voting_power_rank', 'commission_rate', 'chain_name'], true) ? 'ASC' : 'DESC';
        $offset   = ($page - 1) * $perPage;

        // F-146: MySQL and MariaDB both sort NULL FIRST under ASC, so an
        // unranked validator (no voting_power_rank yet) led the rank sort
        // ahead of #1. `(col IS NULL) ASC` puts unknown values last in either
        // direction (a no-op for DESC, where NULLs already sort last).

        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$table} v
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             WHERE w.post_id = %d",
            $postId
        ));

        /** @var list<ValidatorWithChain>|null $items */
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT v.id, v.wallet_link_id, v.operator_address, v.chain_id, v.moniker,
                    v.status, v.commission_rate, v.total_stake, v.self_stake,
                    v.delegator_count, v.uptime_30d, v.jailed_count,
                    v.voting_power_rank, v.fetched_at, v.expires_at,
                    c.slug AS chain_slug, c.name AS chain_name, c.explorer_url, c.native_token
             FROM {$table} v
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             JOIN {$chains} c ON c.id = v.chain_id
             WHERE w.post_id = %d
             ORDER BY ({$orderColumn} IS NULL) ASC, {$orderColumn} {$orderDir}, v.id DESC
             LIMIT %d OFFSET %d",
            $postId, $perPage, $offset
        ));

        return [
            'items' => $items ?: [],
            'total' => $total,
            'pages' => (int) ceil($total / $perPage),
        ];
    }

    // ── Aggregate stats (OnchainDataReadService) ────────────────────────────

    /**
     * Aggregate validator stats for a project page.
     *
     * @return ValidatorAggregateStats|null
     */
    public static function getAggregateStatsForProject(int $postId): ?object
    {
        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();

        /** @var ValidatorAggregateStats|null */
        return $wpdb->get_row($wpdb->prepare(
            "SELECT
                COUNT(*)                                          AS chains_count,
                SUM(CASE WHEN v.status = 'active' THEN 1 ELSE 0 END) AS active_count,
                COALESCE(SUM(v.total_stake), 0)                   AS total_stake,
                COALESCE(SUM(v.delegator_count), 0)               AS total_delegators
             FROM {$table} v
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             WHERE w.post_id = %d",
            $postId
        ));
    }

    /**
     * Top validator by total_stake for a project page.
     *
     * @return ValidatorTopForProject|null
     */
    public static function getTopValidatorForProject(int $postId): ?object
    {
        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();

        /** @var ValidatorTopForProject|null */
        return $wpdb->get_row($wpdb->prepare(
            "SELECT v.id, v.operator_address, v.chain_id, v.moniker, v.status,
                    v.commission_rate, v.total_stake, v.self_stake, v.delegator_count,
                    v.uptime_30d, v.jailed_count, v.voting_power_rank, v.fetched_at,
                    c.slug AS chain_slug, c.name AS chain_name
             FROM {$table} v
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             JOIN {$chains} c ON c.id = v.chain_id
             WHERE w.post_id = %d
             ORDER BY v.total_stake DESC
             LIMIT 1",
            $postId
        ));
    }

    /**
     * Is this exact address the operator address or vote account of a
     * validator other than $validatorId? The columns ignore case, so the
     * rows are compared again here. For staff only: no index covers it.
     *
     * @throws RepositoryReadFailure
     */
    public static function isAnotherValidatorsAddress(string $address, int $validatorId): bool
    {
        global $wpdb;
        $rows = self::runRead($wpdb->prepare(
            'SELECT operator_address, vote_account FROM ' . self::table() . '
              WHERE (operator_address = %s OR vote_account = %s) AND id <> %d LIMIT 50',
            $address,
            $address,
            $validatorId
        ), __FUNCTION__, true);
        foreach ($rows as $row) {
            if (in_array($address, get_object_vars($row), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Load a validator with chain metadata. Used by ClaimService.
     *
     * @return ValidatorIdWithChain|null
     */
    public static function getByIdWithChain(int $validatorId): ?object
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        /** @var ValidatorIdWithChain|null */
        return $wpdb->get_row($wpdb->prepare(
            "SELECT v.id, v.wallet_link_id, v.operator_address, v.chain_id, v.moniker,
                    v.status, v.commission_rate, v.total_stake, v.self_stake,
                    v.delegator_count, v.uptime_30d, v.jailed_count, v.voting_power_rank,
                    c.slug AS chain_slug, c.chain_type, c.name AS chain_name, v.vote_account
             FROM {$table} v
             INNER JOIN {$chains} c ON c.id = v.chain_id
             WHERE v.id = %d",
            $validatorId
        ));
    }

    // ── Enrichment scheduler methods ────────────────────────────────────────

    /**
     * Mark validators as inactive if not seen by indexer in 30+ days,
     * ONLY on the chains in $chainIds.
     *
     * F-157: this used to be a GLOBAL update with no chain predicate. A
     * chain the index run SKIPPED (circuit breaker resting, no driver, no
     * validator support) never refreshes its rows' fetched_at, so once
     * they aged past 30 days another chain's clean run marked them dead.
     * The caller now passes the chains it actually indexed this run. An
     * empty list marks nothing.
     *
     * A `jailed` row is left alone: that is what the chain last said about
     * it, and `inactive` would say less.
     *
     * @param list<int> $chainIds
     * @return int Number of rows updated.
     */
    public static function markDeadValidators(int $maxAttempts, array $chainIds): int
    {
        global $wpdb;
        $table = self::table();

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $chainIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = 'inactive',
                 next_enrichment_at = NULL
             WHERE enrichment_attempts >= %d
               AND fetched_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND status NOT IN ('inactive', 'jailed')
               AND chain_id IN ({$placeholders})",
            $maxAttempts,
            ...$ids
        ));

        return (int) $result;
    }

    /**
     * The validators due for a read on the given chains, in the order they
     * get their turn.
     *
     * The chains take turns, and inside a chain the row that has been due
     * longest goes first. Nothing in the order compares stake (its unit
     * differs per token) or asks for a missing self-stake (some chains never
     * send one): either would put the same rows in front every day.
     *
     * Wallet-linked rows queue apart from the others of their chain: the
     * first goes ahead, then one after every LINKED_EVERY others. They are read
     * far more often, so an even split would let them push the others of a
     * large chain past their time. When few others are due, they get the rest.
     *
     * @param array<int, string|null> $chains  chain id => its last clean index
     *        run (see dueRowsSql()), or null to judge no row by it. Chains not
     *        named here are not read.
     * @param int $perChain Most rows of each kind (linked, not linked) a chain can put in.
     * @param int $limit    Most rows in total.
     * @return list<ValidatorRow>
     * @throws RepositoryReadFailure So a failed read is never taken for "nothing is due".
     */
    public static function fetchEnrichmentBatch(array $chains, int $perChain, int $limit): array
    {
        if ($chains === [] || $perChain <= 0 || $limit <= 0) {
            return [];
        }

        global $wpdb;
        [$dueSql, $params] = self::dueRowsSql($chains);

        /** @var list<ValidatorRow> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT " . self::COLUMNS . "
               FROM (
                    SELECT " . self::COLUMNS . ", due_at,
                           ROW_NUMBER() OVER (
                               PARTITION BY chain_id, wallet_link_id IS NULL
                               ORDER BY due_at ASC, id ASC
                           ) AS turn
                      FROM ({$dueSql}) due
               ) queue
              WHERE turn <= %d
              ORDER BY CASE WHEN wallet_link_id IS NULL THEN turn ELSE (turn - 1) * " . self::LINKED_EVERY . " + 1 END ASC,
                       wallet_link_id IS NULL ASC, due_at ASC, id ASC
              LIMIT %d",
            ...[...$params, $perChain, $limit]
        ), __FUNCTION__, true);

        return $rows;
    }

    /**
     * How many rows are due on each of the given chains, and since when the
     * longest-waiting one has been. A chain with nothing due is absent.
     *
     * @param array<int, string|null> $chains As fetchEnrichmentBatch().
     * @return array<int, array{waiting: int, longest_wait: int}> The wait is in seconds.
     * @throws RepositoryReadFailure
     */
    public static function enrichmentBacklog(array $chains): array
    {
        if ($chains === []) {
            return [];
        }

        global $wpdb;
        [$dueSql, $params] = self::dueRowsSql($chains);

        /** @var list<object{chain_id: string, waiting: string, longest_wait: string}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT chain_id, COUNT(*) AS waiting,
                    GREATEST(0, TIMESTAMPDIFF(SECOND, MIN(due_at), UTC_TIMESTAMP())) AS longest_wait
               FROM ({$dueSql}) due
              GROUP BY chain_id
              LIMIT %d",
            ...[...$params, count($chains)]
        ), __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->chain_id] = ['waiting' => (int) $row->waiting, 'longest_wait' => (int) $row->longest_wait];
        }

        return $out;
    }

    /**
     * The rows due now on the given chains, each with the instant it came due
     * (`due_at`).
     *
     * A row is due when its schedule says so. An `active` row is also due when
     * its chain's last clean index run left it out and it has not been read
     * since: it may have left the set, and only its own record says why. It
     * then counts as due from that run. `retry_after` holds both kinds back.
     *
     * next_enrichment_at / retry_after are written in UTC (EnrichmentScheduler
     * uses gmdate()), so they are compared against UTC_TIMESTAMP(), not NOW()
     * (MySQL session tz). With NOW() on a non-UTC MySQL, every row fired late
     * by the session offset and retry backoffs were inflated by it.
     *
     * @param non-empty-array<int, string|null> $chains chain id => the start of
     *        its last clean index run (UTC), or null to skip that second rule.
     * @return array{string, list<int|string>} SQL for a derived table, and its parameters.
     */
    private static function dueRowsSql(array $chains): array
    {
        $table  = self::table();
        $picks  = [];
        $params = [];
        foreach ($chains as $chainId => $cleanRunAt) {
            $params[] = (int) $chainId;
            if ($cleanRunAt === null) {
                $picks[] = 'SELECT %d AS queue_chain, CAST(NULL AS DATETIME) AS clean_run_at';
                continue;
            }
            $picks[]  = 'SELECT %d AS queue_chain, CAST(%s AS DATETIME) AS clean_run_at';
            $params[] = $cleanRunAt;
        }
        $chainSql = implode(' UNION ALL ', $picks);

        $unlisted = "(v.status = 'active' AND v.last_indexed_at < c.clean_run_at
                      AND (v.last_enriched_at IS NULL OR v.last_enriched_at < c.clean_run_at))";
        // A row that was never scheduled has waited since it was last written.
        $scheduled = 'COALESCE(v.next_enrichment_at, v.fetched_at)';

        // Unprefixed columns are safe: the chain list shares no name with the table.
        $sql = "SELECT " . self::COLUMNS . ",
                       CASE WHEN {$unlisted} THEN LEAST({$scheduled}, c.clean_run_at) ELSE {$scheduled} END AS due_at
                  FROM ({$chainSql}) c
                  JOIN {$table} v ON v.chain_id = c.queue_chain
                 WHERE (v.retry_after IS NULL OR v.retry_after <= UTC_TIMESTAMP())
                   AND (v.next_enrichment_at IS NULL OR v.next_enrichment_at <= UTC_TIMESTAMP() OR {$unlisted})";

        return [$sql, $params];
    }

    /**
     * Mark a validator as successfully enriched with next schedule.
     * Logs (but does not throw) on DB error so the scheduler's per-row
     * try/catch doesn't turn a metadata write failure into a double-
     * failure path that re-queues enrichment on top of itself.
     */
    public static function markEnrichmentSuccess(int $validatorId, string $nextEnrichmentAt): void
    {
        global $wpdb;
        $table = self::table();

        $result = $wpdb->update(
            $table,
            [
                'last_enriched_at'    => current_time('mysql', true),
                'next_enrichment_at'  => $nextEnrichmentAt,
                'retry_after'         => null,
                'enrichment_attempts' => 0,
            ],
            ['id' => $validatorId],
            ['%s', '%s', '%s', '%d'],
            ['%d']
        );

        if ($result === false) {
            \BCC\Core\Log\Logger::error('[Onchain] markEnrichmentSuccess UPDATE failed', [
                'validator_id' => $validatorId,
                'db_error'     => (string) $wpdb->last_error,
            ]);
        }
    }

    /**
     * Mark a validator enrichment as failed with backoff.
     *
     * The schedule moves to the retry time too, so the row queues behind the
     * ones that were already waiting. The index run clears `retry_after` on
     * every row it returns; without the schedule, a row that keeps failing
     * would be the longest overdue again after each run.
     */
    public static function markEnrichmentFailure(int $validatorId, int $attempts, string $retryAfter): void
    {
        global $wpdb;
        $table = self::table();

        $result = $wpdb->update(
            $table,
            [
                'enrichment_attempts' => $attempts,
                'retry_after'         => $retryAfter,
                'next_enrichment_at'  => $retryAfter,
            ],
            ['id' => $validatorId],
            ['%d', '%s', '%s'],
            ['%d']
        );

        if ($result === false) {
            \BCC\Core\Log\Logger::error('[Onchain] markEnrichmentFailure UPDATE failed', [
                'validator_id' => $validatorId,
                'attempts'     => $attempts,
                'db_error'     => (string) $wpdb->last_error,
            ]);
        }
    }

    // ── Admin queries (ChainsPage) ──────────────────────────────────────────

    /**
     * A chain's validators that are not stored as inactive or jailed, largest
     * stake first. Read by the Hall chain preview (HallsService).
     *
     * $listedSince, when given, keeps only rows a clean index run of the
     * chain returned at or after that instant (`last_indexed_at >= it`). The
     * Hall preview passes ValidatorStatusProjection::unseenCutoff(), so a
     * validator the chain no longer lists - stored `active` with the rank and
     * stake of its last run - cannot fill a preview slot. NULL (no cutoff
     * yet) filters nothing, the same rule the projection applies.
     *
     * @return list<ValidatorRow>
     */
    public static function getActiveForChain(int $chainId, int $limit = 500, ?string $listedSince = null): array
    {
        global $wpdb;
        $table = self::table();

        $listedSql = '';
        $params    = [$chainId];
        if ($listedSince !== null) {
            $listedSql = ' AND last_indexed_at >= %s';
            $params[]  = $listedSince;
        }
        $params[] = $limit;

        /** @var list<ValidatorRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
             WHERE chain_id = %d AND status NOT IN ('inactive', 'jailed'){$listedSql}
             ORDER BY total_stake DESC
             LIMIT %d",
            ...$params
        ));

        return $rows ?: [];
    }

    /**
     * Get validator counts grouped by chain_id. Admin page summary.
     *
     * @return array<int, ValidatorCountByChain>  Keyed by chain_id. Each has cnt, last_fetched.
     */
    public static function getCountsByChain(): array
    {
        return self::countsByChain() ?? [];
    }

    /**
     * The same counts, or null when they could not be read, so a display
     * that must not show a guessed 0 (a Hall card's Validators stat) can
     * leave the number out instead. Shares getCountsByChain()'s cache: a
     * cached map is a good read; a failed read is never cached.
     *
     * @return array<int, ValidatorCountByChain>|null Keyed by chain_id.
     */
    public static function getCountsByChainOrUnknown(): ?array
    {
        return self::countsByChain();
    }

    /** @return array<int, ValidatorCountByChain>|null null when the read could not be trusted */
    private static function countsByChain(): ?array
    {
        global $wpdb;
        $table = self::table();

        $cached = wp_cache_get('counts_by_chain', 'bcc_onchain_validators');
        if (is_array($cached)) {
            /** @var array<int, ValidatorCountByChain> $cached */
            return $cached;
        }

        try {
            /** @var list<ValidatorCountByChain> $rows */
            $rows = self::runRead(
                "SELECT chain_id, COUNT(*) AS cnt,
                        MAX(fetched_at) AS last_fetched
                 FROM {$table}
                 GROUP BY chain_id
                 LIMIT 100",
                __FUNCTION__,
                true
            );
        } catch (RepositoryReadFailure $e) {
            // F-101 class: a failed read is NOT "no validators on any chain".
            // Unknown for this request (getCountsByChain() answers empty to
            // its display callers), and never CACHED — the old code stored the
            // empty map for an hour, so one blip blanked every chain's count.
            return null;
        }

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->chain_id] = $row;
        }

        wp_cache_set('counts_by_chain', $map, 'bcc_onchain_validators', HOUR_IN_SECONDS);

        return $map;
    }

    /**
     * Exponential backoff: push expires_at forward by 2x the original TTL,
     * capped at 7 days to prevent validators from disappearing from
     * refresh cycles indefinitely.
     */
    public static function backoffRow(int $rowId): bool
    {
        global $wpdb;
        $table   = self::table();
        $maxSecs = 7 * DAY_IN_SECONDS;

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET expires_at = DATE_ADD(NOW(), INTERVAL LEAST(
                 TIMESTAMPDIFF(SECOND, fetched_at, expires_at) * 2,
                 %d
             ) SECOND)
             WHERE id = %d",
            $maxSecs,
            $rowId
        ));

        return $result !== false;
    }

    /**
     * Take a removed wallet's link off the validators that point at it. The rows
     * themselves stay: they are the site's, not the member's.
     *
     * Only for a link that is gone (the caller has looked). Whether it
     * worked is read back with {@see WalletRepository::linkDataLeftOrThrow()}.
     */
    public static function forgetWalletLink(int $walletLinkId): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['wallet_link_id' => null], ['wallet_link_id' => $walletLinkId], ['%d'], ['%d']);
    }

    /**
     * Check whether any validator rows exist for a given wallet_link.
     * Used by WalletSeedService to skip redundant API calls.
     */
    public static function existsForWalletLink(int $walletLinkId): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE wallet_link_id = %d LIMIT 1",
            $walletLinkId
        ));
    }

    /**
     * Resolve a chain's operator addresses to validator row ids.
     *
     * Used by the indexer to hand the placeholder minter an EXACT allowlist
     * of the validators that chain's fetch actually returned in this run, so
     * a row the fetch did not contain cannot get a page however the `status`
     * column labels it. Measured 2026-11-02: 149 of 693 staging candidates
     * were absent from their chain's latest complete fetch and every one was
     * still labelled `active`, several unseen for over 90 days.
     *
     * ⚠ Not `getMonikersByAddresses()`: that is capped at 100 pairs for the
     * recommender's bounded result set, and a chain's bonded set is larger
     * (696 on Solana). This chunks instead of truncating — silently dropping
     * addresses here would shrink the allowlist and DENY pages, which fails
     * closed but would look like missing data.
     *
     * Bounded (§4): chunked `IN (...)` with an explicit LIMIT per chunk,
     * selecting `id` only.
     *
     * @param list<string> $operatorAddresses
     * @return list<int>
     */
    public static function idsForOperatorAddresses(int $chainId, array $operatorAddresses): array
    {
        if ($chainId <= 0 || $operatorAddresses === []) {
            return [];
        }

        $clean = [];
        foreach ($operatorAddresses as $address) {
            $address = trim((string) $address);
            if ($address !== '') {
                $clean[$address] = true;
            }
        }
        if ($clean === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $out   = [];

        foreach (array_chunk(array_keys($clean), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $params       = array_merge([$chainId], $chunk);

            /** @var list<string>|null $ids */
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id
                   FROM {$table}
                  WHERE chain_id = %d
                    AND operator_address IN ({$placeholders})
                  LIMIT " . count($chunk),
                ...$params
            ));

            foreach (($ids ?: []) as $id) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * What "this validator has no page yet" means, in ONE place: the list the
     * page job works through, and both counts, are built from it.
     *
     * A validator HAS a page when
     *  - a page carries its mark (`_bcc_onchain_validator_id`), also one in
     *    the trash, or
     *  - the wallet linked to it names a page, as links did before the mark
     *    existed, and that page is this validator's: it carries no other
     *    validator's mark and is not a page of another kind.
     * A linked wallet alone is not a page: the page is where its owner claims.
     *
     * No page is made while it can't be told ({@see countUnclearPlaceholderPage()}):
     *  - the page the wallet names says nothing about its kind, or two
     *    validators share that wallet;
     *  - the validator has a verified claim that must not count on a new page:
     *    its wallet is no longer linked, or PeepSo has banned its member. The
     *    page is made on the next run after that claim has ended.
     *
     * A stopped network's pages stay, but it gets no new ones.
     *
     * THORChain only: a row gets a page once the network's node list has
     * returned it (`last_indexed_at`, stamped before the page job of the same
     * run). There a node and an ordinary wallet have the same kind of address,
     * so the list is what says that a row is a node.
     *
     * Aliases: v = the validator, c = its chain. The params go first.
     *
     * @param bool $unclear the cases that can't be told, instead of the rest
     * @return array{sql: string, params: list<int>}
     */
    private static function withoutPage(?int $chainId, bool $unclear = false): array
    {
        global $wpdb;
        $table   = self::table();
        $chains  = ChainRepository::table();
        $wallets = WalletRepository::table();
        $claims  = ClaimRepository::table();

        $named = "EXISTS (
                    SELECT 1
                      FROM {$wallets} w
                      JOIN {$wpdb->posts} wp ON wp.ID = w.post_id AND wp.post_type = 'peepso-page'
                      LEFT JOIN {$wpdb->postmeta} mark
                             ON mark.post_id = wp.ID AND mark.meta_key = '_bcc_onchain_validator_id'
                      LEFT JOIN {$wpdb->postmeta} kind
                             ON kind.post_id = wp.ID AND kind.meta_key = '_bcc_page_type'
                     WHERE w.id = v.wallet_link_id AND w.post_id > 0
                       AND mark.meta_id IS NULL
                       AND %s)";
        $maybeHasPage  = sprintf($named, "(kind.meta_value IS NULL OR kind.meta_value = 'validator')");
        $namedNotClear = sprintf($named, "(kind.meta_value IS NULL OR (kind.meta_value = 'validator' AND EXISTS (
                           SELECT 1 FROM {$table} twin WHERE twin.wallet_link_id = w.id AND twin.id <> v.id)))");
        $claimMustNotCount = "EXISTS (
                    SELECT 1
                      FROM {$claims} cl
                      LEFT JOIN {$wpdb->prefix}peepso_users member ON member.usr_id = cl.user_id
                     WHERE cl.entity_type = 'validator' AND cl.entity_id = v.id
                       AND cl.status = 'verified' AND cl.claim_role = 'operator'
                       AND (member.usr_role = 'ban' OR (cl.verification_method = 'wallet' AND NOT EXISTS (
                           SELECT 1 FROM {$wallets} mine
                            WHERE mine.user_id = cl.user_id AND mine.chain_id = cl.chain_id
                              AND mine.wallet_address = cl.wallet_address
                              AND mine.verified_at IS NOT NULL))))";

        $case = $unclear
            ? "({$namedNotClear} OR {$claimMustNotCount})"
            : "NOT {$maybeHasPage} AND NOT {$claimMustNotCount}";

        // The marks are read ONCE, as a set: joining them row by row compares
        // every validator with every page. Meta values are text and v.id is an
        // int, so the text side is cast. Casting in the other direction
        // (CAST(v.id AS CHAR)) trips a collation mismatch because wp_postmeta
        // is utf8mb4_unicode_ci and the CHAR cast inherits
        // utf8mb4_unicode_520_ci on this MySQL build. ⚠ A NULL in the set
        // would make NOT IN match nothing, hence IS NOT NULL.
        $sql = "FROM {$table} v
               JOIN {$chains} c ON c.id = v.chain_id
              WHERE v.id NOT IN (
                    SELECT CAST(pm.meta_value AS UNSIGNED)
                      FROM {$wpdb->postmeta} pm
                     WHERE pm.meta_key = '_bcc_onchain_validator_id' AND pm.meta_value IS NOT NULL)
                AND NOT " . StoppedNetworks::stoppedSql('v.operator_address') . "
                AND NOT (c.chain_type = 'thorchain' AND v.last_indexed_at IS NULL)
                AND {$case}";

        return $chainId === null
            ? ['sql' => $sql, 'params' => []]
            : ['sql' => $sql . ' AND v.chain_id = %d', 'params' => [$chainId]];
    }

    /**
     * Enumerate validators that have no page yet ({@see withoutPage()}).
     *
     * Used by ValidatorPageMinter to backfill missing placeholder pages
     * so the 97 Akash (and any other chain-indexed) validators surface in
     * /directory?kind=validator with a WANTED claim CTA.
     *
     * Bounded by LIMIT/OFFSET; caller paginates. The LEFT JOIN on postmeta
     * uses the `_bcc_onchain_validator_id` key — index lookup is fast
     * because postmeta has KEY(meta_key, meta_value(N)).
     *
     * ⚠ $onlyValidatorIds has THREE meanings and they are not interchangeable:
     *   null  — no restriction (the manual CLI backfill's behaviour, unchanged)
     *   []    — MINT NONE. Fails closed: an allowlist that resolved to nothing
     *           must never widen back to every validator.
     *   list  — restrict to exactly these validator ids.
     *
     * @param list<int>|null $onlyValidatorIds
     *
     * @return list<object{
     *     id: int,
     *     operator_address: string,
     *     moniker: string|null,
     *     status: string,
     *     chain_id: int,
     *     chain_slug: string,
     *     chain_name: string
     * }>
     */
    public static function findMissingPlaceholderPage(
        ?int $chainId,
        int $limit,
        int $offset,
        ?array $onlyValidatorIds = null
    ): array
    {
        global $wpdb;
        ['sql' => $withoutPage, 'params' => $params] = self::withoutPage($chainId);

        // ⚠ EMPTY ALLOWLIST MEANS MINT NONE, not 'no filter'. Returning early
        // rather than composing an empty IN () — which is a SQL syntax error,
        // and whose 'fix' of dropping the clause would silently mint everything.
        if ($onlyValidatorIds !== null) {
            $ids = [];
            foreach ($onlyValidatorIds as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[$id] = true;
                }
            }
            if ($ids === []) {
                return [];
            }

            $idList       = array_keys($ids);
            $withoutPage .= ' AND v.id IN (' . implode(',', array_fill(0, count($idList), '%d')) . ')';
            $params       = array_merge($params, $idList);
        }

        $params[] = max(1, min($limit, 500));
        $params[] = max(0, $offset);

        /**
         * @var list<object{
         *     id: numeric-string,
         *     operator_address: string,
         *     moniker: string|null,
         *     status: string,
         *     chain_id: numeric-string,
         *     chain_slug: string,
         *     chain_name: string
         * }>|null $rows
         */
        // F-146: within a chain, ranked validators first (rank 1 up), then
        // unranked ones. A bare `voting_power_rank ASC` put NULL first.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT v.id, v.operator_address, v.moniker, v.status,
                    v.chain_id, c.slug AS chain_slug, c.name AS chain_name
               {$withoutPage}
              ORDER BY v.chain_id ASC, (v.voting_power_rank IS NULL) ASC, v.voting_power_rank ASC, v.id ASC
              LIMIT %d OFFSET %d",
            ...$params
        ));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[] = (object) [
                'id'               => (int) $row->id,
                'operator_address' => $row->operator_address,
                'moniker'          => $row->moniker,
                'status'           => $row->status,
                'chain_id'         => (int) $row->chain_id,
                'chain_slug'       => $row->chain_slug,
                'chain_name'       => $row->chain_name,
            ];
        }
        return $out;
    }

    /**
     * Count validators eligible for placeholder-page minting. Cheap
     * companion to findMissingPlaceholderPage() for CLI progress output.
     */
    public static function countMissingPlaceholderPage(?int $chainId): int
    {
        return self::countWithoutPage($chainId, false);
    }

    /** Count validators that get no page because it can't be told whether they have one. */
    public static function countUnclearPlaceholderPage(?int $chainId): int
    {
        return self::countWithoutPage($chainId, true);
    }

    /**
     * The validators whose new page would have an owner at once: exactly one
     * member holds a verified claim on them. At most 500, one run's worth.
     *
     * @return list<int>
     */
    public static function idsWithOwnerAndWithoutPage(?int $chainId): array
    {
        global $wpdb;
        ['sql' => $withoutPage, 'params' => $params] = self::withoutPage($chainId);
        $claims = ClaimRepository::table();

        $sql = "SELECT v.id {$withoutPage}
                   AND (SELECT COUNT(DISTINCT cl.user_id)
                          FROM {$claims} cl
                         WHERE cl.entity_type = 'validator' AND cl.entity_id = v.id
                           AND cl.status = 'verified' AND cl.claim_role = 'operator') = 1
                 ORDER BY v.id ASC
                 LIMIT 500";

        return array_values(array_map('intval', $wpdb->get_col($params === [] ? $sql : $wpdb->prepare($sql, ...$params))));
    }

    private static function countWithoutPage(?int $chainId, bool $unclear): int
    {
        global $wpdb;
        ['sql' => $withoutPage, 'params' => $params] = self::withoutPage($chainId, $unclear);

        $sql = "SELECT COUNT(*) {$withoutPage}";

        return (int) $wpdb->get_var($params === [] ? $sql : $wpdb->prepare($sql, ...$params));
    }

    /**
     * Resolve the first validator's on-chain signals (status, uptime,
     * commission, stake, rank, …) backing a peepso-page. Used by
     * CardViewService to surface the `onchain_signals` view-model field
     * on validator cards.
     *
     * Mirrors findFirstByPageId's two-path resolution: wallet_link join
     * for claimed/in-flight pages, post_meta fallback for placeholder
     * pages minted by ValidatorPageMinter.
     *
     * @return object{
     *     status: string,
     *     uptime_30d: string|null,
     *     uptime_at: string|null,
     *     uptime_window_blocks: string|null,
     *     uptime_missed_blocks: string|null,
     *     chain_type: string,
     *     commission_rate: string|null,
     *     voting_power_rank: string|null,
     *     total_stake: string|null,
     *     self_stake: string|null,
     *     delegator_count: string|null,
     *     jailed_count: string|null,
     *     fetched_at: string,
     *     chain_slug: string,
     *     chain_name: string,
     *     chain_id: numeric-string,
     *     last_indexed_at: string|null
     * }|null
     */
    public static function findSignalsByPageId(int $pageId): ?object
    {
        if ($pageId <= 0) {
            return null;
        }

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();
        $stopped = StoppedNetworks::stoppedSql('v.operator_address');

        $selectCols =
            "v.status, v.uptime_30d, v.uptime_at, v.uptime_window_blocks,
             v.uptime_missed_blocks, c.chain_type, v.commission_rate, v.voting_power_rank,
             v.total_stake, v.self_stake, v.delegator_count, v.jailed_count,
             v.fetched_at, c.slug AS chain_slug, c.name AS chain_name, v.chain_id,
             v.last_indexed_at";

        /**
         * @var object{
         *     status: string,
         *     uptime_30d: string|null,
         *     uptime_at: string|null,
         *     uptime_window_blocks: string|null,
         *     uptime_missed_blocks: string|null,
         *     chain_type: string,
         *     commission_rate: string|null,
         *     voting_power_rank: string|null,
         *     total_stake: string|null,
         *     self_stake: string|null,
         *     delegator_count: string|null,
         *     jailed_count: string|null,
         *     fetched_at: string,
         *     chain_slug: string,
         *     chain_name: string,
         *     chain_id: numeric-string,
         *     last_indexed_at: string|null
         * }|null $row
         */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT {$selectCols}
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
               JOIN {$chains}  c ON c.id = v.chain_id
              WHERE w.post_id = %d
              ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 1",
            $pageId
        ));

        if ($row !== null) {
            return $row;
        }

        // Placeholder-page fallback (no wallet_link yet).
        /**
         * @var object{
         *     status: string,
         *     uptime_30d: string|null,
         *     uptime_at: string|null,
         *     uptime_window_blocks: string|null,
         *     uptime_missed_blocks: string|null,
         *     chain_type: string,
         *     commission_rate: string|null,
         *     voting_power_rank: string|null,
         *     total_stake: string|null,
         *     self_stake: string|null,
         *     delegator_count: string|null,
         *     jailed_count: string|null,
         *     fetched_at: string,
         *     chain_slug: string,
         *     chain_name: string,
         *     chain_id: numeric-string,
         *     last_indexed_at: string|null
         * }|null $row
         */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT {$selectCols}
               FROM {$wpdb->postmeta} pm
               JOIN {$table} v  ON v.id = CAST(pm.meta_value AS UNSIGNED)
               JOIN {$chains} c ON c.id = v.chain_id
              WHERE pm.meta_key = '_bcc_onchain_validator_id'
                AND pm.post_id  = %d
              ORDER BY {$stopped} ASC, c.name ASC, v.id ASC
              LIMIT 1",
            $pageId
        ));

        return $row;
    }

    /**
     * Resolve the auto-imported logo URL backing a peepso-page, if any.
     *
     * Mirrors findSignalsByPageId's two-path join (wallet_link first, then
     * placeholder post_meta) but returns only the locally-hosted logo URL.
     * Read by CardViewService as the lowest-precedence crest source, so a
     * claimer/manual image always wins over the auto logo.
     */
    public static function findLogoByPageId(int $pageId): ?string
    {
        if ($pageId <= 0) {
            return null;
        }

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();

        $url = $wpdb->get_var($wpdb->prepare(
            "SELECT v.logo_url
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
              WHERE w.post_id = %d
              LIMIT 1",
            $pageId
        ));

        if (!is_string($url) || $url === '') {
            // Placeholder-page fallback (no wallet_link yet).
            $url = $wpdb->get_var($wpdb->prepare(
                "SELECT v.logo_url
                   FROM {$wpdb->postmeta} pm
                   JOIN {$table} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
                  WHERE pm.meta_key = '_bcc_onchain_validator_id'
                    AND pm.post_id  = %d
                  LIMIT 1",
                $pageId
            ));
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Batch variant of {@see findLogoByPageId} — resolves auto-imported
     * logo URLs for many pages in TWO queries (wallet-link path + the
     * placeholder post_meta path), keyed by page id. Eliminates the
     * per-validator-card N+1 on the /cards directory: PageCardPrefetcher
     * feeds the result into CardViewService::resolvePageAvatarUrl so a
     * validator card whose batched row carries an empty logo no longer
     * triggers a per-page findLogoByPageId (2 queries each).
     *
     * Precedence mirrors findLogoByPageId — the wallet-link logo wins over
     * the placeholder meta-bound one (the meta map is written first, then
     * overwritten by the wallet-link map). Only non-empty logos are
     * returned; an absent page means "no auto logo" (caller falls back to
     * '' → frontend monogram).
     *
     * @param list<int> $pageIds Bounded by caller (cards per_page ≤ 50).
     * @return array<int, string> pageId => non-empty logo URL
     */
    public static function findLogosByPageIds(array $pageIds): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = array_keys($ids);

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $ph      = implode(',', array_fill(0, count($idList), '%d'));

        $out = [];

        // Placeholder meta-bound path first so the wallet-link path below
        // can overwrite it (higher precedence — same order findLogoByPageId
        // resolves in).
        /** @var list<object{post_id: numeric-string, logo_url: string|null}> $metaRows */
        $metaRows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.post_id, v.logo_url
               FROM {$wpdb->postmeta} pm
               JOIN {$table} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
              WHERE pm.meta_key = '_bcc_onchain_validator_id'
                AND pm.post_id IN ({$ph})",
            ...$idList
        ));
        foreach ($metaRows as $row) {
            $pid  = (int) $row->post_id;
            $logo = is_string($row->logo_url) ? $row->logo_url : '';
            if ($pid > 0 && $logo !== '') {
                $out[$pid] = $logo;
            }
        }

        /** @var list<object{post_id: numeric-string, logo_url: string|null}> $walletRows */
        $walletRows = $wpdb->get_results($wpdb->prepare(
            "SELECT w.post_id, v.logo_url
               FROM {$table} v
               JOIN {$wallets} w ON w.id = v.wallet_link_id
              WHERE w.post_id IN ({$ph})",
            ...$idList
        ));
        foreach ($walletRows as $row) {
            $pid  = (int) $row->post_id;
            $logo = is_string($row->logo_url) ? $row->logo_url : '';
            if ($pid > 0 && $logo !== '') {
                $out[$pid] = $logo;
            }
        }

        return $out;
    }

    /**
     * Read the logo-resolution state for a single validator (by PK).
     * Used by ValidatorLogoService to gate re-resolution.
     *
     * @return object{id: string, chain_id: string, operator_address: string, identity: string|null, logo_url: string|null, logo_source_ref: string|null, logo_checked_at: string|null}|null
     */
    public static function getLogoState(int $validatorId): ?object
    {
        if ($validatorId <= 0) {
            return null;
        }

        global $wpdb;
        $table = self::table();

        /** @var object{id: string, chain_id: string, operator_address: string, identity: string|null, logo_url: string|null, logo_source_ref: string|null, logo_checked_at: string|null}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, chain_id, operator_address, identity, logo_url, logo_source_ref, logo_checked_at
               FROM {$table}
              WHERE id = %d
              LIMIT 1",
            $validatorId
        ));

        return $row;
    }

    /**
     * Persist a resolved, locally-hosted logo for a validator. Stamps
     * logo_checked_at so the resolver throttle restarts.
     *
     * False when nothing was written, which includes a logo staff removed
     * while this one was being downloaded: the caller discards its upload.
     */
    public static function setLogo(int $validatorId, string $localUrl, string $sourceRef): bool
    {
        if ($validatorId <= 0) {
            return false;
        }

        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET logo_url = %s, logo_source_ref = %s, logo_checked_at = %s
              WHERE id = %d
                AND (logo_source_ref IS NULL OR logo_source_ref <> %s)",
            $localUrl,
            $sourceRef,
            current_time('mysql', true),
            $validatorId,
            self::LOGO_REMOVED_REF
        ));

        if ($result === false) {
            return false;
        }

        // No row changed: it already held these values, or staff removed it.
        return (int) $result > 0 || (self::getLogoState($validatorId)->logo_url ?? null) === $localUrl;
    }

    /**
     * Stamp a fetch that stored nothing. A validator with no picture also
     * records what was tried, which is what makes it wait for the next check;
     * one that has a picture keeps the source of that picture.
     *
     * @param string|null $checkedAt UTC; earlier than now makes it due sooner.
     */
    public static function markLogoTried(int $validatorId, string $sourceRef, ?string $checkedAt = null): bool
    {
        if ($validatorId <= 0) {
            return false;
        }

        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET logo_source_ref = IF(logo_url IS NULL OR logo_url = '', %s, logo_source_ref),
                    logo_checked_at = %s
              WHERE id = %d
                AND (logo_source_ref IS NULL OR logo_source_ref <> %s)",
            $sourceRef,
            $checkedAt ?? current_time('mysql', true),
            $validatorId,
            self::LOGO_REMOVED_REF
        ));

        return $result !== false;
    }

    /**
     * Which of these validators are due a logo fetch, those never tried first.
     *
     * "Never tried" is an empty source, whatever its check stamp says: rows
     * were stamped before this chain had a logo source at all.
     *
     * @param list<string> $operatorAddresses those that published a source
     * @return list<object{id: string, operator_address: string, logo_url: string|null, logo_source_ref: string|null}>
     */
    public static function logoFetchCandidates(int $chainId, array $operatorAddresses, string $checkedBefore, int $limit): array
    {
        if ($chainId <= 0 || $operatorAddresses === [] || $limit <= 0) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $in    = implode(',', array_fill(0, count($operatorAddresses), '%s'));

        /** @var list<object{id: string, operator_address: string, logo_url: string|null, logo_source_ref: string|null}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, operator_address, logo_url, logo_source_ref
               FROM {$table}
              WHERE chain_id = %d
                AND operator_address IN ({$in})
                AND id NOT IN (SELECT held.validator_id FROM " . SolanaVoteRepository::table() . " held
                                WHERE held.case_state IS NOT NULL)
                AND (logo_source_ref IS NULL
                     OR (logo_source_ref <> %s
                         AND (logo_checked_at IS NULL OR logo_checked_at < %s)))
              ORDER BY logo_source_ref IS NOT NULL, logo_checked_at, id
              LIMIT %d",
            ...array_merge([$chainId], $operatorAddresses, [self::LOGO_REMOVED_REF, $checkedBefore, $limit])
        ));

        return $rows ?? [];
    }

    /**
     * Staff take-down: drop the logo and mark it so that nothing fetches one
     * for this validator again until it is allowed.
     */
    public static function removeLogo(int $validatorId): bool
    {
        if ($validatorId <= 0) {
            return false;
        }

        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET logo_url = NULL, logo_source_ref = %s, logo_checked_at = %s
              WHERE id = %d",
            self::LOGO_REMOVED_REF,
            current_time('mysql', true),
            $validatorId
        ));

        return $result !== false;
    }

    /** Undo a take-down: the validator is due a fetch again. */
    public static function allowLogo(int $validatorId): bool
    {
        if ($validatorId <= 0) {
            return false;
        }

        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET logo_source_ref = NULL, logo_checked_at = NULL
              WHERE id = %d AND logo_source_ref = %s",
            $validatorId,
            self::LOGO_REMOVED_REF
        ));

        return is_int($result) && $result > 0;
    }

    /**
     * For the staff logo screen: validators whose name contains the term or
     * whose address is it.
     *
     * @return list<object{id: string, chain_id: string, operator_address: string, moniker: string|null, logo_url: string|null, logo_source_ref: string|null}>
     */
    public static function searchForLogoStaff(string $term, int $limit): array
    {
        $term = trim($term);
        if ($term === '' || $limit <= 0) {
            return [];
        }

        global $wpdb;
        $table = self::table();

        /** @var list<object{id: string, chain_id: string, operator_address: string, moniker: string|null, logo_url: string|null, logo_source_ref: string|null}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, chain_id, operator_address, moniker, logo_url, logo_source_ref
               FROM {$table}
              WHERE operator_address = %s OR moniker LIKE %s
              ORDER BY moniker, id
              LIMIT %d",
            $term,
            '%' . $wpdb->esc_like($term) . '%',
            $limit
        ));

        return $rows ?? [];
    }

    /**
     * The validators whose logo staff removed, newest first.
     *
     * @return list<object{id: string, chain_id: string, operator_address: string, moniker: string|null, logo_url: string|null, logo_source_ref: string|null}>
     */
    public static function removedLogos(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        global $wpdb;
        $table = self::table();

        /** @var list<object{id: string, chain_id: string, operator_address: string, moniker: string|null, logo_url: string|null, logo_source_ref: string|null}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, chain_id, operator_address, moniker, logo_url, logo_source_ref
               FROM {$table}
              WHERE logo_source_ref = %s
              ORDER BY logo_checked_at DESC, id DESC
              LIMIT %d",
            self::LOGO_REMOVED_REF,
            $limit
        ));

        return $rows ?? [];
    }

    /**
     * Stamp logo_checked_at without changing the image — called after a
     * resolution attempt that produced no change (already current, no
     * identity match, or a swallowed failure) so the throttle window
     * restarts and we don't re-hit the upstream every run.
     */
    public static function markLogoChecked(int $validatorId): bool
    {
        if ($validatorId <= 0) {
            return false;
        }

        global $wpdb;

        $result = $wpdb->update(
            self::table(),
            ['logo_checked_at' => current_time('mysql', true)],
            ['id' => $validatorId],
            ['%s'],
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Batch projection powering the `validator_stats` block on delegator-
     * community surfaces (§4.7.6 buckets list, §4.7.4 discovery items,
     * §4.7.5 detail). One query resolves, per validator id: the display
     * stats (moniker / status / commission / stake / delegators), the
     * chain's native token (for min_stake_display), and the backing
     * peepso-page slug (for the validator_page link).
     *
     * Page-slug resolution mirrors findFirstByPageId's two-path
     * semantics in ONE query via two LEFT JOIN legs: the wallet-link
     * page wins; the `_bcc_onchain_validator_id` placeholder meta page
     * is the fallback (COALESCE order). CAST on the meta side per the
     * collation note on findMissingPlaceholderPage.
     *
     * Bounded (§4): caller-deduped IN-list (candidate pool ≤ 500),
     * LIMIT 500; first row per validator wins (dup placeholder meta is
     * pathological).
     *
     * @param list<int> $validatorIds
     * @return array<int, object{
     *     validator_id: int,
     *     moniker: string|null,
     *     operator_address: string,
     *     status: string|null,
     *     commission_rate: string|null,
     *     total_stake: string|null,
     *     delegator_count: string|null,
     *     native_token: string|null,
     *     chain_name: string|null,
     *     chain_id: int,
     *     page_slug: string|null,
     *     page_title: string|null,
     *     last_indexed_at: string|null
     * }>
     */
    public static function findCommunityStatsByIds(array $validatorIds): array
    {
        $ids = [];
        foreach ($validatorIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = array_keys($ids);

        global $wpdb;
        $table   = self::table();
        $wallets = WalletRepository::table();
        $chains  = ChainRepository::table();
        $ph      = implode(',', array_fill(0, count($idList), '%d'));

        /**
         * @var list<object{
         *     validator_id: numeric-string,
         *     moniker: string|null,
         *     operator_address: string,
         *     status: string|null,
         *     commission_rate: string|null,
         *     total_stake: string|null,
         *     delegator_count: string|null,
         *     native_token: string|null,
         *     chain_name: string|null,
         *     chain_slug: string|null,
         *     chain_id: numeric-string,
         *     page_slug: string|null,
         *     page_title: string|null,
         *     last_indexed_at: string|null
         * }>|null $rows
         */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT v.id AS validator_id, v.moniker, v.operator_address, v.status, v.commission_rate,
                    v.total_stake, v.delegator_count, v.last_indexed_at,
                    c.native_token, c.name AS chain_name, c.slug AS chain_slug, v.chain_id,
                    COALESCE(p_wallet.post_name, p_meta.post_name) AS page_slug,
                    COALESCE(p_wallet.post_title, p_meta.post_title) AS page_title
               FROM {$table} v
               JOIN {$chains} c ON c.id = v.chain_id
               LEFT JOIN {$wallets} w        ON w.id = v.wallet_link_id
               LEFT JOIN {$wpdb->posts} p_wallet
                      ON p_wallet.ID = w.post_id
                     AND p_wallet.post_status = 'publish'
               LEFT JOIN {$wpdb->postmeta} pm
                      ON pm.meta_key = '_bcc_onchain_validator_id'
                     AND CAST(pm.meta_value AS UNSIGNED) = v.id
               LEFT JOIN {$wpdb->posts} p_meta
                      ON p_meta.ID = pm.post_id
                     AND p_meta.post_status = 'publish'
              WHERE v.id IN ({$ph})
              LIMIT 500",
            ...$idList
        ));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $vid = (int) $row->validator_id;
            if ($vid > 0 && !isset($out[$vid])) {
                $out[$vid] = (object) [
                    'validator_id'    => $vid,
                    'moniker'         => $row->moniker,
                    'operator_address' => $row->operator_address,
                    'status'          => $row->status,
                    'commission_rate' => $row->commission_rate,
                    'total_stake'     => $row->total_stake,
                    'delegator_count' => $row->delegator_count,
                    'native_token'    => $row->native_token,
                    'chain_name'      => $row->chain_name,
                    'chain_slug'      => $row->chain_slug,
                    'chain_id'        => (int) $row->chain_id,
                    'page_slug'       => $row->page_slug,
                    'page_title'      => $row->page_title,
                    'last_indexed_at' => $row->last_indexed_at,
                ];
            }
        }
        return $out;
    }

    /**
     * Resolve a peepso-page id from its placeholder-validator post_meta link.
     * Used by ValidatorPageMinter to dedupe re-runs without scanning postmeta
     * a second time.
     */
    public static function findPlaceholderPageId(int $validatorId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT post_id
               FROM {$wpdb->postmeta}
              WHERE meta_key = '_bcc_onchain_validator_id'
                AND meta_value = %s
              LIMIT 1",
            (string) $validatorId
        ));
    }
}
