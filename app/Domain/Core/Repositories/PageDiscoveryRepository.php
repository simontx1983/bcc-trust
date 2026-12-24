<?php

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\PeepSoPagePrivacy;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Services\UserViewService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database queries for the page discovery feed.
 *
 * Extracted from PageDiscoveryService to enforce the repository-only
 * DB access guardrail. Contains the read-model query and legacy
 * fallback query paths.
 */
final class PageDiscoveryRepository
{
    /**
     * F-560: a validator's moniker that is a PLACEHOLDER, not a name. On the
     * `v_named` alias of unnamedValidatorSql(). It is one when it is:
     *   - empty;
     *   - the operator address itself; or
     *   - the shortened address our own fetchers write when a chain gives no
     *     name: SolanaFetcher and PolkadotFetcher `{first 6}...{last 4}`
     *     (13 characters), ThorchainFetcher `{first 8}...{last 4}` (15).
     * Every Solana validator is one today: nothing fetches Solana names.
     * A fetcher that adds another placeholder shape must add it here.
     */
    private const UNNAMED_MONIKER_SQL = "(v_named.moniker IS NULL
                OR TRIM(v_named.moniker) = ''
                OR v_named.moniker = v_named.operator_address
                OR (CHAR_LENGTH(v_named.moniker) IN (13, 15)
                    AND LEFT(v_named.moniker, 6) = LEFT(v_named.operator_address, 6)
                    AND RIGHT(v_named.moniker, 7) = CONCAT('...', RIGHT(v_named.operator_address, 4))))";

    /**
     * F-560: 1 for a page whose validator has no real name
     * (UNNAMED_MONIKER_SQL), 0 for every other page: a named validator, and
     * any page that is not a validator's.
     *
     * Both discovery lists order by it FIRST, so named validators lead under
     * every sort. The one exception is Explore's validator list under its
     * default ranking (`quiet_last`): there the active-first tier (quietSql())
     * leads, and this key orders inside each tier. Without it, unnamed validators tied under every sort, and
     * the `p.ID DESC` tiebreak handed the tie to the newest pages: the
     * Solana mints.
     *
     * A scalar subquery, not a join, so a page with a duplicate validator
     * meta row is still listed once. The COUNT queries never carry it.
     */
    public static function unnamedValidatorSql(): string
    {
        global $wpdb;
        $validators = \BCC\Core\DB\DB::table('onchain_validators');

        return "COALESCE((
                SELECT CASE WHEN " . self::UNNAMED_MONIKER_SQL . " THEN 1 ELSE 0 END
                FROM {$wpdb->postmeta} pm_named
                INNER JOIN {$validators} v_named
                        ON v_named.id = CAST(pm_named.meta_value AS UNSIGNED)
                WHERE pm_named.post_id = p.ID
                  AND pm_named.meta_key = '_bcc_onchain_validator_id'
                LIMIT 1
            ), 0)";
    }

    /**
     * The same placeholder-name test as {@see self::unnamedValidatorSql()}
     * (UNNAMED_MONIKER_SQL), for a validators table aliased `$alias`: true
     * when the row's moniker is not a real name. One definition: a fetcher
     * that adds another placeholder shape adds it to the constant, and every
     * reader follows.
     */
    public static function unnamedMonikerSql(string $alias): string
    {
        return str_replace('v_named.', $alias . '.', self::UNNAMED_MONIKER_SQL);
    }

    /**
     * 1 for a page with nothing to show for itself, 0 for every other page.
     * The Explore validator list orders by it BEFORE the named-first key
     * (see {@see self::queryFromReadModel()}'s `$quiet_last`), so a page
     * somebody has scored, claimed or watched leads the pages nobody has,
     * named or not; the named-first key then orders inside each tier.
     *
     * A page is ACTIVE (0) when ANY of:
     *   - it is SCORED, by exactly the rule of
     *     {@see \BCC\Trust\Core\Support\ScoreState::forReadModel()}: its
     *     stored trust score has moved off the neutral baseline, or one of
     *     vote_count / unique_voters / endorsement_count / positive_score /
     *     negative_score / attestation_bonus / onchain_bonus is non-zero. The
     *     baseline is bound from TrustScoreService::neutral(), never a
     *     literal 50. A NULL column is not a signal, as in ScoreState, because
     *     a NULL comparison is never true;
     *   - it is CLAIMED, by the source the card's `is_claimed` and its
     *     UNCLAIMED ribbon read: a verified owner claim (operator or creator,
     *     PageClaimRolePolicy::OWNER_ROLES) on the page. NOT the read model's
     *     `has_verified_claim`, which is projected from the validator's
     *     wallet link and is a different fact;
     *   - it is WATCHED: somebody follows it. A follow is deliberately NOT a
     *     ScoreState signal (it moves no score), so it counts here and only
     *     here.
     *
     * Appends its placeholders' values to $params in the order they appear:
     * the neutral baseline, then the two owner roles.
     *
     * @param array<int|float|string> $params the statement's values so far, in placeholder order
     */
    public static function quietSql(array &$params): string
    {
        $claims = \BCC\Core\DB\DB::table('onchain_claims');
        $roles  = \BCC\Trust\Onchain\Services\PageClaimRolePolicy::OWNER_ROLES;

        $params[] = (float) \BCC\Trust\Core\Services\TrustScoreService::neutral();
        foreach ($roles as $role) {
            $params[] = $role;
        }
        $role_placeholders = implode(',', array_fill(0, count($roles), '%s'));

        return "CASE WHEN (
                ABS(rm.trust_score - %f) > 0.0001
                OR rm.vote_count <> 0
                OR rm.unique_voters <> 0
                OR rm.endorsement_count <> 0
                OR rm.positive_score <> 0
                OR rm.negative_score <> 0
                OR rm.attestation_bonus <> 0
                OR rm.onchain_bonus <> 0
                OR rm.follower_count > 0
                OR EXISTS (
                    SELECT 1 FROM {$claims} cl_quiet
                    WHERE cl_quiet.entity_type = 'page'
                      AND cl_quiet.entity_id = p.ID
                      AND cl_quiet.status = 'verified'
                      AND cl_quiet.claim_role IN ({$role_placeholders})
                )
            ) THEN 0 ELSE 1 END";
    }

    /**
     * The chain half of "this validator row's card shows its stored status":
     * the one rule behind the `status` filter and the active-first key
     * ({@see self::networkActiveSql()}).
     *
     * A validator on a stopped network ({@see \BCC\Trust\Onchain\Support\StoppedNetworks})
     * never counts, whatever its stored status: its card has no current
     * figures and reads `unknown` (ValidatorSignalsComposer::compose()).
     *
     * F-584: a stored status counts only on a chain still answering
     * ($chainIds, from ValidatorStatusProjection); on any other chain it
     * reads `unknown`, which no filter value selects. No current chain
     * matches nothing (`1 = 0`). A chain with an unseen cutoff matches only
     * the validators its clean index runs still list (ValidatorStatusProjection
     * gives cutoffs for `active` only); every other current chain matches as
     * before.
     *
     * Appends its placeholders' values to $params in the order they appear:
     * the IN list of current chains without a cutoff, then for each chain
     * with one its id and the cutoff.
     *
     * @param string $alias the validators table's alias in the statement
     * @param array<int, int|string> $chainIds the chains whose validator status is current
     * @param array<int, string> $cutoffs chain id => the instant `last_indexed_at` must reach
     * @param array<int|float|string> $params the statement's values so far, in placeholder order
     */
    private static function shownStatusChainSql(string $alias, array $chainIds, array $cutoffs, array &$params): string
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $chainIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return '1 = 0';
        }

        $plain      = [];
        $pairTerms  = [];
        $pairParams = [];
        foreach ($ids as $chainId) {
            $cutoff = $cutoffs[$chainId] ?? null;
            if (is_string($cutoff) && $cutoff !== '') {
                $pairTerms[]  = "({$alias}.chain_id = %d AND {$alias}.last_indexed_at >= %s)";
                $pairParams[] = $chainId;
                $pairParams[] = $cutoff;
            } else {
                $plain[] = $chainId;
            }
        }
        $inTerm = $plain !== []
            ? "{$alias}.chain_id IN (" . implode(',', array_fill(0, count($plain), '%d')) . ')'
            : null;
        // Placeholders in the order they appear: the IN list, then each pair.
        $sql    = $pairTerms === []
            ? (string) $inTerm
            : '(' . implode(' OR ', $inTerm !== null ? array_merge([$inTerm], $pairTerms) : $pairTerms) . ')';
        $params = array_merge($params, $plain, $pairParams);

        // The stopped-network term has no placeholders, so the order above holds.
        return 'NOT ' . \BCC\Trust\Onchain\Support\StoppedNetworks::stoppedSql("{$alias}.operator_address") . ' AND ' . $sql;
    }

    /**
     * 0 for a validator page whose card would SHOW status `active`, 1 for
     * every other page: locked out, inactive, `unknown`, a row the status
     * projection hides (a stale chain, or an `active` row its chain no longer
     * lists), and a page with no validator row at all. Explore's validator
     * list orders by it BEFORE everything else under the default ranking
     * (see {@see self::queryFromReadModel()}'s `$quiet_last`), so what a
     * visitor can act on leads, and the page-activity key (quietSql()) then
     * orders inside each half.
     *
     * The rule is the `status` filter's own for `active` (a stored `active`
     * row on a current chain, past the unseen cutoff, not on a stopped
     * network), through
     * shownStatusChainSql(): one definition, no second copy.
     *
     * With the validator join present ($joined, the chain filter) the key
     * reads that row and needs no join of its own. Otherwise it LEFT JOINs the
     * set of active pages, built once as a DISTINCT derived table: one pass
     * over the validator links instead of a lookup per listed page, a page
     * with a duplicate validator meta row is still listed once, and a page
     * with none is not dropped. The COUNT queries never carry it.
     *
     * The join's placeholders bind where the join sits in the statement, in
     * $joinParams; the key's own, if any, in $keyParams.
     *
     * @param bool $joined whether the statement already joins the page's validator row as `v_chain`
     * @param array<int, int|string> $chainIds the chains whose validator status is current
     * @param array<int, string> $cutoffs chain id => unseen cutoff for `active`
     * @param array<int|float|string> $joinParams the join's values, in placeholder order
     * @param array<int|float|string> $keyParams the key's values, in placeholder order
     * @return array{join: string, key: string}
     */
    public static function networkActiveSql(bool $joined, array $chainIds, array $cutoffs, array &$joinParams, array &$keyParams): array
    {
        $judged = \BCC\Trust\Onchain\Support\ValidatorStatusProjection::UNSEEN_JUDGES;

        if ($joined) {
            $keyParams[] = $judged;
            $shown       = 'v_chain.status = %s AND ' . self::shownStatusChainSql('v_chain', $chainIds, $cutoffs, $keyParams);

            return ['join' => '', 'key' => "CASE WHEN {$shown} THEN 0 ELSE 1 END"];
        }

        global $wpdb;
        $validators = \BCC\Core\DB\DB::table('onchain_validators');

        $joinParams[] = $judged;
        $shown        = 'v_active.status = %s AND ' . self::shownStatusChainSql('v_active', $chainIds, $cutoffs, $joinParams);

        return [
            'join' => "LEFT JOIN (
                SELECT DISTINCT pm_active.post_id
                FROM {$wpdb->postmeta} pm_active
                INNER JOIN {$validators} v_active
                        ON v_active.id = CAST(pm_active.meta_value AS UNSIGNED)
                WHERE pm_active.meta_key = '_bcc_onchain_validator_id'
                  AND {$shown}
            ) net_active ON net_active.post_id = p.ID",
            'key'  => 'CASE WHEN net_active.post_id IS NULL THEN 1 ELSE 0 END',
        ];
    }

    /**
     * F-635: the self-stake of the `v_chain` row AS ITS CARD SHOWS IT: the
     * stored `self_stake`, or NULL for a row the status projection hides
     * (CardViewService serves `onchain_signals.self_stake` as null for it).
     * The `min_self_stake` floor and `sort=self_stake` both read this, so a
     * hidden row is filtered and ordered as a row with no stake reading.
     *
     * The row is SHOWN, in SQL, by the rule of
     * {@see \BCC\Trust\Onchain\Support\ValidatorStatusProjection::hidesStoredRow()}
     * negated: its chain is current ($chainIds), and, on a chain with an
     * unseen cutoff, it is not a stored `active` row the chain's clean index
     * runs no longer list (`status <> 'active' OR last_indexed_at >= cutoff`;
     * a NULL `last_indexed_at` fails the comparison, as isUnseen() treats it).
     * Any other row, and every row when no chain is current, is NULL.
     *
     * A validator on a stopped network ({@see \BCC\Trust\Onchain\Support\StoppedNetworks})
     * is NULL too, whatever its row holds: its card sends no figures
     * (ValidatorSignalsComposer::compose()), so the floor and the order read
     * it as a row with no stake reading, as they do for the hidden rows above.
     *
     * Appends its placeholders' values to $params in the order they appear:
     * the IN list of current chains without a cutoff, then for each chain
     * with one its id, the judged status and the cutoff. The stopped-network
     * term has no placeholders.
     *
     * @param array<int, int|string> $chainIds the current chains
     * @param array<int, string> $cutoffs chain id => unseen cutoff
     * @param array<int|float|string> $params the statement's values so far, in placeholder order
     */
    private static function shownSelfStakeSql(array $chainIds, array $cutoffs, array &$params): string
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $chainIds),
            static fn (int $id): bool => $id > 0
        )));

        $plain      = [];
        $pairTerms  = [];
        $pairParams = [];
        foreach ($ids as $chainId) {
            $cutoff = $cutoffs[$chainId] ?? null;
            if (is_string($cutoff) && $cutoff !== '') {
                $pairTerms[]  = '(v_chain.chain_id = %d AND (v_chain.status <> %s OR v_chain.last_indexed_at >= %s))';
                $pairParams[] = $chainId;
                $pairParams[] = \BCC\Trust\Onchain\Support\ValidatorStatusProjection::UNSEEN_JUDGES;
                $pairParams[] = $cutoff;
            } else {
                $plain[] = $chainId;
            }
        }

        $terms = $pairTerms;
        if ($plain !== []) {
            array_unshift($terms, 'v_chain.chain_id IN (' . implode(',', array_fill(0, count($plain), '%d')) . ')');
        }
        if ($terms === []) {
            // No current chain: no row shows a self-stake.
            $terms = ['1 = 0'];
        }

        $params = array_merge($params, $plain, $pairParams);

        return 'CASE WHEN NOT ' . \BCC\Trust\Onchain\Support\StoppedNetworks::stoppedSql('v_chain.operator_address')
            . ' AND (' . implode(' OR ', $terms) . ') THEN v_chain.self_stake ELSE NULL END';
    }

    /**
     * Query the denormalized read model table for discovery pages.
     *
     * @param string[] $types
     * @param array<int, int|string> $status_chain_ids the chains whose validator status is
     *        current (F-584); used with a `status` filter, where none matches nothing, and by
     *        the network-active key (`quiet_last` with no `status`), where none makes every
     *        page not-active.
     * @param array<int, string> $status_unseen_cutoffs chain id => the instant a validator's
     *        `last_indexed_at` must reach to count as still listed on that chain; used with a
     *        `status` filter and by the network-active key, for chains in $status_chain_ids.
     * @param array<int, int|string> $stake_chain_ids the chains whose validator figures are
     *        current (F-635); used only with a `min_self_stake` floor or `sort=self_stake`,
     *        where a row on any other chain has no self-stake (NULL). None hides every row.
     * @param array<int, string> $stake_unseen_cutoffs chain id => the instant an `active`
     *        row's `last_indexed_at` must reach to still have a self-stake on that chain,
     *        whatever `status` was asked for; for chains in $stake_chain_ids.
     * @return array{rows: list<object>, total: int, pages: int, page: int}
     * @phpstan-return array{
     *   rows: list<object{
     *     ID: int|numeric-string,
     *     post_title: string,
     *     post_date: string,
     *     post_name: string,
     *     owner_id: int|numeric-string,
     *     trust_score: float|numeric-string,
     *     reputation_tier: string,
     *     confidence_score: float|numeric-string,
     *     onchain_bonus: float|numeric-string,
     *     endorsement_count: int|numeric-string,
     *     unique_voters: int|numeric-string,
     *     follower_count: int|numeric-string,
     *     page_type: string,
     *     is_verified: int|numeric-string,
     *     last_vote_at?: string|null,
     *     ranking_score?: float|numeric-string
     *   }>,
     *   total: int,
     *   pages: int,
     *   page: int
     * }
     */
    public static function queryFromReadModel(
        array $types,
        string $sort,
        bool $verified_only,
        string $tier,
        float $min_confidence,
        bool $new_only,
        int $max_votes,
        int $limit,
        int $page,
        string $search,
        bool $good_standing_only = false,
        string $chain_slug = '',
        string $status = '',
        ?float $min_self_stake = null,
        array $status_chain_ids = [],
        array $status_unseen_cutoffs = [],
        array $stake_chain_ids = [],
        array $stake_unseen_cutoffs = [],
        bool $quiet_last = false
    ): array {
        global $wpdb;

        $rm_table        = TableRegistry::pageReadModel();
        $validators_table = \BCC\Core\DB\DB::table('onchain_validators');
        $chains_table     = \BCC\Core\DB\DB::table('chains');

        // SECRET pages never appear in discovery, for anyone (the shared
        // bcc-core rule; PeepSo's own privacy filter never sees raw SQL).
        $where  = [
            "p.post_status = 'publish'",
            "p.post_type = 'peepso-page'",
            PeepSoPagePrivacy::notSecretSql('p.ID'),
        ];
        $params = [];

        // Validator on-chain JOIN — shared by the chain filter and the
        // validator-only axes (status / min self-stake / self-stake sort).
        // Joins through `_bcc_onchain_validator_id` post_meta (written by
        // ValidatorPageMinter and preserved across claim) →
        // bcc_onchain_validators; the bcc_onchain_chains slug JOIN is
        // appended only when a chain slug is supplied. INNER JOINs because
        // these axes only apply to rows backed by the indexer; any
        // pre-backfill validator page without the meta key is intentionally
        // excluded once a validator axis is in play. The post_meta value is
        // single-valued, so the join yields one validator row per page — no
        // fan-out, no GROUP BY needed.
        $needs_validator_join = $chain_slug !== ''
            || $status !== ''
            || $min_self_stake !== null
            || $sort === 'self_stake';

        $chain_joins = '';
        if ($needs_validator_join) {
            $chain_joins = "
                INNER JOIN {$wpdb->postmeta} pm_validator
                        ON pm_validator.post_id   = p.ID
                       AND pm_validator.meta_key  = '_bcc_onchain_validator_id'
                INNER JOIN {$validators_table} v_chain
                        ON v_chain.id = CAST(pm_validator.meta_value AS UNSIGNED)
            ";
            if ($chain_slug !== '') {
                $chain_joins .= "
                INNER JOIN {$chains_table} c_chain
                        ON c_chain.id   = v_chain.chain_id
                       AND c_chain.slug = %s
                ";
                $params[] = $chain_slug;
            }
        }

        if (!empty($types)) {
            $ph       = implode(',', array_fill(0, count($types), '%s'));
            $where[]  = "rm.page_type IN ({$ph})";
            $params   = array_merge($params, $types);
        }
        if ($verified_only) {
            $where[] = 'rm.is_verified = 1';
        }
        if ($tier !== '') {
            $where[]  = 'rm.reputation_tier = %s';
            $params[] = $tier;
        }
        if ($good_standing_only) {
            // §G2 — sources the tier list from UserViewService so the
            // chip on /directory, the per-row `is_in_good_standing`
            // stamp, and this WHERE clause can never drift.
            $ph       = implode(',', array_fill(0, count(UserViewService::GOOD_STANDING_TIERS), '%s'));
            $where[]  = "rm.reputation_tier IN ({$ph})";
            $params   = array_merge($params, UserViewService::GOOD_STANDING_TIERS);
        }
        if ($status !== '') {
            // Validator-only — references the v_chain alias guaranteed
            // present by $needs_validator_join above.
            $where[]  = 'v_chain.status = %s';
            $params[] = $status;

            // F-584: a stored status counts only on a chain still answering
            // ($status_chain_ids, from ValidatorStatusProjection), see
            // shownStatusChainSql().
            $where[] = self::shownStatusChainSql('v_chain', $status_chain_ids, $status_unseen_cutoffs, $params);
        }
        if ($min_self_stake !== null) {
            // F-635: the floor reads the self-stake the row's card shows, so
            // a hidden row (NULL) never clears it. Its placeholders bind
            // before the floor's.
            $where[]  = self::shownSelfStakeSql($stake_chain_ids, $stake_unseen_cutoffs, $params) . ' >= %f';
            $params[] = $min_self_stake;
        }
        if ($min_confidence > 0) {
            $where[]  = 'rm.confidence_score >= %f';
            $params[] = $min_confidence;
        }
        if ($new_only) {
            $where[] = 'p.post_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
        }
        if ($max_votes > 0) {
            $where[]  = 'rm.unique_voters <= %d';
            $params[] = $max_votes;
        }
        if ($search !== '') {
            $like     = '%' . $wpdb->esc_like($search) . '%';
            $where[]  = 'p.post_title LIKE %s';
            $params[] = $like;
        }

        $where_clause = implode(' AND ', $where);

        $ranking_expr = "(
            rm.trust_score
            * rm.confidence_score
            * GREATEST(0.5, 1.0 - (DATEDIFF(NOW(), COALESCE(rm.last_vote_at, '2020-01-01')) / 180.0))
            + rm.onchain_bonus * CASE rm.page_type
                WHEN 'validator' THEN 0.30 WHEN 'nft' THEN 0.10 ELSE 0.15 END
            + LOG2(1 + rm.endorsement_count) * CASE rm.page_type
                WHEN 'nft' THEN 4.0 WHEN 'validator' THEN 1.5 ELSE 2.5 END
            + (rm.unique_voters / GREATEST(1, rm.vote_count)) * 5.0
            + rm.is_verified * 3.0
        )";

        // Placeholders the ORDER BY carries; only the paged SELECT has one,
        // so they bind after the WHERE's and before LIMIT/OFFSET.
        $order_params = [];
        $orderby = match ($sort) {
            'endorsements' => 'rm.endorsement_count DESC',
            'newest'       => 'p.post_date DESC',
            'followers'    => 'rm.follower_count DESC',
            // Validator-only — v_chain present via $needs_validator_join.
            // F-635: orders by the self-stake the row's card shows. MySQL
            // sorts NULL last under DESC, so validators with no stake
            // reading, hidden rows among them, fall to the bottom.
            'self_stake'   => self::shownSelfStakeSql($stake_chain_ids, $stake_unseen_cutoffs, $order_params) . ' DESC',
            default        => $ranking_expr . ' DESC',
        };

        $count_sql = "SELECT COUNT(*) AS n
            FROM {$wpdb->posts} p
            INNER JOIN {$rm_table} rm ON rm.page_id = p.ID
            {$chain_joins}
            WHERE {$where_clause}";

        if (!empty($params)) {
            $count_sql = $wpdb->prepare($count_sql, ...$params);
        }

        $total = self::trustedCount($count_sql);

        // ⚠⚠ F-197: THE SAME BLIND SPOT AS THE FALLBACK, ON THE PATH THAT
        // ACTUALLY RUNS. `get_var()` answers null on failure, `(int) null` is
        // 0, and the `$total === 0` branch below returns an empty page — so
        // an unreadable read model reported "no page matches this filter"
        // rather than failing. Identical to F-144, one method down.
        //
        // ⚠ This is the PRIMARY discovery path: `PageDiscoveryService` picks
        // it whenever `PageReadModelRepository::hasData()` is true, which is
        // the normal state. The posts-table method below is the legacy
        // fallback.
        //
        // ⚠ Logs and still returns empty, deliberately: "empty on an
        // unreadable table" is the RATIFIED behaviour for discovery, and
        // changing it is a route-contract decision, not a repository one.
        // What changes is that the failure is no longer silent.
        if ($total === null) {
            self::logReadFailure('read-model count', ['verified_only' => $verified_only]);

            return ['rows' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }

        $totalPages = $total > 0 ? (int) ceil($total / $limit) : 0;

        if ($total === 0) {
            return ['rows' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }

        $offset   = ($page - 1) * $limit;
        $ranking_select = ($sort === 'trust' || $sort === '')
            ? ", {$ranking_expr} AS ranking_score"
            : '';

        $unnamed_first = self::unnamedValidatorSql() . ' ASC';

        // Active-first (Explore's validator list): a page with a score,
        // a claim or a follower leads the pages with none, under the
        // DEFAULT ranking only, and it leads BEFORE the F-560 named-first
        // key: active named, active unnamed, quiet named, quiet unnamed.
        // Every chosen sort keeps its meaning, so the tier is not applied
        // to them. Its placeholders bind after the WHERE's and before the
        // sort's (it sits first in the ORDER BY).
        $quiet_params = [];
        $quiet_first  = ($quiet_last && ($sort === 'trust' || $sort === ''))
            ? self::quietSql($quiet_params) . ' ASC, '
            : '';

        // Network-active first (the same list, the same conditions, and no
        // status filter): a validator whose card shows `active` leads every
        // other page, and the key above orders inside each half. Its join, when
        // it needs one, sits after the others, so its placeholders bind before
        // the WHERE's; the key's own bind after the WHERE's and before the key
        // above's.
        $active_join_params = [];
        $active_key_params  = [];
        $active_join        = '';
        $active_first       = '';
        if ($quiet_last && ($sort === 'trust' || $sort === '') && $status === '') {
            $active       = self::networkActiveSql($needs_validator_join, $status_chain_ids, $status_unseen_cutoffs, $active_join_params, $active_key_params);
            $active_join  = $active['join'];
            $active_first = $active['key'] . ' ASC, ';
        }

        $main_sql = "SELECT p.ID, p.post_title, p.post_date, p.post_name,
                rm.owner_id, rm.trust_score, rm.reputation_tier,
                rm.confidence_score, rm.onchain_bonus,
                rm.endorsement_count, rm.unique_voters,
                rm.follower_count, rm.page_type, rm.is_verified
                {$ranking_select}
            FROM {$wpdb->posts} p
            INNER JOIN {$rm_table} rm ON rm.page_id = p.ID
            {$chain_joins}
            {$active_join}
            WHERE {$where_clause}
            ORDER BY {$active_first}{$quiet_first}{$unnamed_first}, {$orderby}, p.ID DESC
            LIMIT %d OFFSET %d";
        // When asked: pages whose validator shows `active` on its network
        // first (networkActiveSql()), then active pages before quiet ones
        // (quietSql()). Then
        // F-560: named validators first (unnamedValidatorSql()), then the
        // chosen sort, then the tiebreak.
        // F-143: `p.ID DESC` is the unique tiebreak. Every sort key above
        // (counts, post_date, stake, the ranking expression) can tie, and
        // MySQL returns tied rows in no fixed order, so LIMIT/OFFSET pages
        // skipped or repeated pages that tied across a page boundary.

        // The join sits before the WHERE, so its values come first. It is only built when
        // no chain join is, so `$params` holds no chain-join value that would precede it.
        $all_params = array_merge($active_join_params, $params, $active_key_params, $quiet_params, $order_params, [$limit, $offset]);

        // The row shape is restated here because trustedRows() takes an
        // arbitrary SQL string and can only promise list<object>; this
        // method's @phpstan-return promises what THIS SELECT produces. Same
        // pattern as the two finders below. (The shape was equally
        // unverified before: get_results()'s stub return was just loose
        // enough that PHPStan did not object.)
        /** @var list<object{ID: int|numeric-string, post_title: string, post_date: string, post_name: string, owner_id: int|numeric-string, trust_score: float|numeric-string, reputation_tier: string, confidence_score: float|numeric-string, onchain_bonus: float|numeric-string, endorsement_count: int|numeric-string, unique_voters: int|numeric-string, follower_count: int|numeric-string, page_type: string, is_verified: int|numeric-string, last_vote_at?: string|null, ranking_score?: float|numeric-string}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare($main_sql, ...$all_params));

        // ⚠ The COUNT can succeed while this fails — they are two
        // statements, and only this one carries the ORDER BY, the LIMIT and
        // the ranking expression. That combination is exactly how F-144's
        // second defect hid: an honest non-zero total beside an empty row
        // set. Checked separately for that reason, not as a formality.
        if ($rows === null) {
            self::logReadFailure('read-model rows', ['verified_only' => $verified_only]);
            $rows = [];
        }

        return [
            'rows'  => $rows,
            'total' => $total,
            'pages' => $totalPages,
            'page'  => $page,
        ];
    }

    /**
     * Fallback query against wp_posts + scores table (no read model).
     *
     * Projects the joined `bcc_trust_page_scores` columns under friendlier
     * aliases (`trust_score` for `total_score`, `endorsements` for
     * `endorsement_count`) so the consuming buildCard() method can use
     * UI-facing names directly. `follower_count` comes from a correlated
     * subquery against wp_usermeta.
     *
     * @param string[] $types
     * @return array{rows: list<object>, total: int, pages: int, page: int}
     * @phpstan-return array{
     *   rows: list<object{
     *     ID: int|numeric-string,
     *     post_title: string,
     *     post_author: int|numeric-string,
     *     post_date: string,
     *     post_name: string,
     *     trust_score: float|numeric-string,
     *     reputation_tier: string,
     *     endorsements: int|numeric-string,
     *     unique_voters: int|numeric-string,
     *     follower_count: int|numeric-string|null,
     *     is_unnamed: int|numeric-string
     *   }>,
     *   total: int,
     *   pages: int,
     *   page: int
     * }
     */
    public static function queryFromPostsTable(
        array $types,
        string $sort,
        bool $verified_only,
        string $tier,
        float $min_confidence,
        bool $new_only,
        int $max_votes,
        int $limit,
        int $page,
        string $search,
        bool $good_standing_only = false
    ): array {
        global $wpdb;

        $scores_table    = TableRegistry::scores();
        $user_info_table = TableRegistry::userInfo();

        // SECRET pages never appear in discovery; see queryFromReadModel().
        $where   = [
            "p.post_status = 'publish'",
            "p.post_type = 'peepso-page'",
            PeepSoPagePrivacy::notSecretSql('p.ID'),
        ];
        $join    = '';
        $params  = [];

        if (!empty($types)) {
            $placeholders = implode(',', array_fill(0, count($types), '%s'));
            $where[]      = "pm_type.meta_value IN ($placeholders)";
            $join        .= " LEFT JOIN {$wpdb->postmeta} pm_type ON p.ID = pm_type.post_id AND pm_type.meta_key = '_bcc_page_type'";
            $params       = array_merge($params, $types);
        }
        if ($verified_only) {
            // ⚠⚠ F-144: `pm_owner` IS JOINED FIRST, AND THE ORDER IS THE BUG.
            // The INNER JOIN below reads `pm_owner.meta_value` in its ON
            // clause, and SQL only lets a join reference aliases introduced
            // BEFORE it. With these two the other way round MySQL raised
            // "Unknown column 'pm_owner.meta_value' in 'on clause'" and the
            // whole query failed.
            //
            // ⚠ Which was INVISIBLE, because the failure arrived as emptiness:
            // the COUNT below is read with `get_var()`, a failed read gives
            // null, `(int) null` is 0, and the `$total === 0` branch returns
            // an empty page. So "verified only" discovery answered "there are
            // no verified pages" on every request that reached this fallback,
            // with nothing logged and nothing thrown.
            $join   .= " LEFT JOIN {$wpdb->postmeta} pm_owner ON p.ID = pm_owner.post_id AND pm_owner.meta_key = '_bcc_page_owner'";
            $join   .= " INNER JOIN {$user_info_table} ui ON ui.user_id = COALESCE(pm_owner.meta_value, p.post_author) AND ui.is_verified = 1";
        }
        if ($search !== '') {
            $like     = '%' . $wpdb->esc_like($search) . '%';
            $where[]  = 'p.post_title LIKE %s';
            $params[] = $like;
        }

        $join .= " LEFT JOIN {$scores_table} ps ON ps.page_id = p.ID AND ps.category_id = 0";

        if ($tier !== '') {
            $where[]  = 'ps.reputation_tier = %s';
            $params[] = $tier;
        }
        if ($good_standing_only) {
            // §G2 — same canonical tier list as the read-model path.
            $ph       = implode(',', array_fill(0, count(UserViewService::GOOD_STANDING_TIERS), '%s'));
            $where[]  = "ps.reputation_tier IN ({$ph})";
            $params   = array_merge($params, UserViewService::GOOD_STANDING_TIERS);
        }
        if ($min_confidence > 0) {
            $where[]  = 'ps.confidence_score >= %f';
            $params[] = $min_confidence;
        }
        if ($new_only) {
            $where[] = 'p.post_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
        }
        if ($max_votes > 0) {
            $where[]  = 'COALESCE(ps.unique_voters, 0) <= %d';
            $params[] = $max_votes;
        }

        $fallback_ranking = "(
            COALESCE(ps.total_score, 50)
            * COALESCE(ps.confidence_score, 0)
            * GREATEST(0.5, 1.0 - (DATEDIFF(NOW(), COALESCE(ps.last_vote_at, '2020-01-01')) / 180.0))
            + COALESCE(ps.onchain_bonus, 0) * 0.15
            + LOG2(1 + COALESCE(ps.endorsement_count, 0)) * 2.5
            + (COALESCE(ps.unique_voters, 0) / GREATEST(1, COALESCE(ps.vote_count, 1))) * 5.0
        )";

        // ⚠⚠ THE RANKING EXPRESSION HAS TO BE SELECTED, NOT MERELY ORDERED
        // BY. The main statement below is a `SELECT DISTINCT`, and MySQL 8
        // REFUSES to order a DISTINCT result by an expression over columns
        // the statement does not carry:
        //
        //   Expression #1 of ORDER BY clause is not in SELECT list,
        //   references column 'ps.total_score' which is not in SELECT list;
        //   this is incompatible with DISTINCT
        //
        // The DEFAULT sort was exactly such an expression, so the main read
        // failed for every caller that did not ask for another sort — and it
        // failed INVISIBLY, because an empty row set is indistinguishable
        // from "no page matched". F-144's join fix alone still returned
        // nothing on MySQL 8 for this reason. MariaDB accepts the statement,
        // which is why only one of CI's two engines ever objected.
        //
        // ⭐ Every branch now names something the statement actually selects,
        // which removes the class rather than this instance: a sort added
        // later cannot reintroduce the fault without first adding a column.
        // The pair is produced by ONE match so the ORDER BY and the SELECT
        // cannot drift apart.
        [$orderby, $ranking_select] = match ($sort) {
            'endorsements' => ['endorsements DESC', ''],
            'newest'       => ['p.post_date DESC', ''],
            'followers'    => ['follower_count DESC', ''],
            default        => ['ranking_score DESC', ", {$fallback_ranking} AS ranking_score"],
        };

        $follower_select = "(SELECT CAST(um.meta_value AS UNSIGNED)
            FROM {$wpdb->usermeta} um
            WHERE um.user_id = COALESCE(p.post_author)
            AND um.meta_key = 'peepso_followers_count'
            LIMIT 1) AS follower_count";

        $where_clause = implode(' AND ', $where);

        $count_sql = "SELECT COUNT(DISTINCT p.ID) AS n
            FROM {$wpdb->posts} p
            {$join}
            WHERE {$where_clause}";

        if (!empty($params)) {
            $count_sql = $wpdb->prepare($count_sql, ...$params);
        }

        $total = self::trustedCount($count_sql);

        // ⚠⚠ A FAILED READ IS NOT AN EMPTY RESULT, and telling them apart is
        // the other half of F-144. `get_var()` answers null on failure and
        // `(int) null` is 0, which is indistinguishable from "nothing
        // matched" — that is how a broken join went unnoticed.
        //
        // ⚠ This logs and still returns empty, which is deliberately NOT a
        // behaviour change: whether a discovery list should answer
        // "unavailable" rather than "empty" when the database is unreadable
        // is a contract decision for the route, not something to slip into a
        // repository fix. What changes here is that the next occurrence is
        // VISIBLE instead of silent.
        if ($total === null) {
            self::logReadFailure('discovery count', ['verified_only' => $verified_only]);

            return ['rows' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }

        $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

        if ($total === 0) {
            return ['rows' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }

        $offset         = ($page - 1) * $limit;
        $unnamed_select = self::unnamedValidatorSql();
        $main_sql = "SELECT DISTINCT p.ID, p.post_title, p.post_date, p.post_author, p.post_name,
                COALESCE(ps.total_score, 50) AS trust_score,
                COALESCE(ps.reputation_tier, 'neutral') AS reputation_tier,
                COALESCE(ps.endorsement_count, 0) AS endorsements,
                COALESCE(ps.unique_voters, 0) AS unique_voters,
                {$follower_select},
                {$unnamed_select} AS is_unnamed
                {$ranking_select}
            FROM {$wpdb->posts} p
            {$join}
            WHERE {$where_clause}
            ORDER BY is_unnamed ASC, {$orderby}, p.ID DESC
            LIMIT %d OFFSET %d";
        // F-560: named validators first. The key is SELECTED, not just
        // ordered by: this statement is DISTINCT (see the ranking note).
        // F-143: unique `p.ID DESC` tiebreak — same reason as queryFromReadModel().

        $all_params = array_merge($params, [$limit, $offset]);

        // The row shape is restated here because trustedRows() takes an
        // arbitrary SQL string and can only promise list<object>; this
        // method's @phpstan-return promises what THIS SELECT produces. Same
        // pattern as the two finders below. (The shape was equally
        // unverified before: get_results()'s stub return was just loose
        // enough that PHPStan did not object.)
        /** @var list<object{ID: int|numeric-string, post_title: string, post_author: int|numeric-string, post_date: string, post_name: string, trust_score: float|numeric-string, reputation_tier: string, endorsements: int|numeric-string, unique_voters: int|numeric-string, follower_count: int|numeric-string|null, is_unnamed: int|numeric-string}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare($main_sql, ...$all_params));

        // ⚠ Same reasoning as the COUNT above. `get_results()` answers null
        // on failure in some wpdb paths and `[]` in others, and neither is
        // distinguishable from "no rows" to a caller — so the failure is
        // logged rather than inferred from the shape of the result.
        if ($rows === null) {
            self::logReadFailure('discovery rows', ['verified_only' => $verified_only]);
            $rows = [];
        }

        return [
            'rows'  => $rows,
            'total' => $total,
            'pages' => $pages,
            'page'  => $page,
        ];
    }

    /**
     * Run a SELECT and return its rows ONLY when they are this query's.
     *
     * ⚠⚠ `last_error` ALONE IS NOT AN EXHAUSTIVE FAILURE SIGNAL, which is
     * the gap this closes (#590 review, Info). `get_results()` and
     * `get_var()` call `query()` and DISCARD its return value, and
     * `wpdb::query()` has failure paths that return **false without setting
     * `last_error`**: the `! $this->ready` guard after a failed reconnect,
     * and an empty result from the `query` filter. Both return BEFORE
     * `flush()`, so `last_result` still holds the PREVIOUS query's rows —
     * meaning the old check could not merely miss the failure, it could hand
     * a caller an unrelated query's rows as an answer.
     *
     * So `query()` is called explicitly and BOTH signals are read. Adopted
     * from bcc-core's `PeepSoHashtagRepository::trustedRows()` (#96), which
     * is the canonical shape for this; `PeepSoBlockRepository::runProbe()`
     * and `HiddenActivityRepository::runRead()` are the same idea.
     *
     * ⚠ The comparison is `=== false`, never falsy: for a SELECT `query()`
     * returns the ROW COUNT, so a legitimate empty result returns 0.
     *
     * @return list<object>|null null = the read did not run
     */
    private static function trustedRows(string $sql): ?array
    {
        global $wpdb;

        self::clearLastError();
        $ok = $wpdb->query($sql);
        if ($ok === false || self::readFailed()) {
            return null;
        }

        $rows = $wpdb->last_result;

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * The integer a `COUNT(...) AS n` answered, or null when the read failed.
     *
     * ⚠ THE `AS n` ALIAS IS LOAD-BEARING. The count is now read out of
     * `last_result` rather than through `get_var()`, and a row object needs a
     * named property — an unaliased `COUNT(*)` would arrive under the literal
     * key `COUNT(*)`. Both count statements in this class carry the alias.
     *
     * ⚠ Returns 0 for an empty result set rather than null: "no rows" is a
     * legitimate answer and must stay distinguishable from "the read
     * failed", which is the whole point of the null.
     */
    private static function trustedCount(string $sql): ?int
    {
        $rows = self::trustedRows($sql);
        if ($rows === null) {
            return null;
        }

        return isset($rows[0]) ? (int) ($rows[0]->n ?? 0) : 0;
    }

    /**
     * Clear `wpdb::$last_error` so the next read's own failure is what is
     * observed.
     *
     * ⚠ A STALE ERROR FROM AN EARLIER QUERY WOULD OTHERWISE READ AS THIS
     * ONE'S. `last_error` persists until something overwrites it, so a check
     * without a preceding clear reports whatever failed most recently
     * anywhere in the request.
     */
    private static function clearLastError(): void
    {
        global $wpdb;

        $wpdb->last_error = '';
    }

    /**
     * Did the read just performed fail?
     *
     * ⚠ FACTORED OUT RATHER THAN INLINED. Written inline as
     * `$wpdb->last_error = ''; ... if ($wpdb->last_error !== '')`, PHPStan
     * narrows the property to the empty string at the assignment and reports
     * the comparison as always-false — so the check reads as dead code and
     * invites deletion. Through a method call the narrowing does not carry.
     */
    private static function readFailed(): bool
    {
        global $wpdb;

        return (string) $wpdb->last_error !== '';
    }

    /**
     * Record a failed read from any of this class's queries.
     *
     * ⚠⚠ THE STATEMENT IS DELIBERATELY NOT LOGGED. By the time either read
     * fails, `$count_sql` / `$main_sql` have been through
     * `wpdb::prepare()`, which SUBSTITUTES the values rather than leaving
     * placeholders — so the string carries the caller's `$search` term
     * verbatim, which is free-text member input. `Logger` scrubs context
     * values by KEY (`token`, `secret`, `wallet`, `address`, …); a key
     * named `sql` matches none of them, so the term would reach the log
     * file intact. (An earlier revision of this method logged it, and the
     * docblock justifying that was simply wrong about `prepare()`.)
     *
     * ⭐ `$what` plus a small `$context` identifies the query without
     * carrying any of its values. The two list queries pass
     * `verified_only`, which is the branch F-144 broke and is the one fact
     * that changes their joins; the two finders pass the size of the
     * caller's IN-list, which separates "a bounded lookup failed" from "an
     * over-long IN-list was rejected".
     *
     * ⚠ F-216 widened this from a `bool $verifiedOnly` parameter to a
     * context array, because the finders have no such notion and logging
     * `verified_only: false` for them would have been a fabricated fact.
     * `$context` is merged AFTER the fixed keys, so `what` and `error`
     * cannot be shadowed by a caller.
     *
     * @param array<string, bool|int|string> $context bounded scalars only —
     *        never a value drawn from the query's own parameters
     */
    private static function logReadFailure(string $what, array $context = []): void
    {
        global $wpdb;

        if (!class_exists('\\BCC\\Core\\Log\\Logger')) {
            return;
        }

        \BCC\Core\Log\Logger::error('[bcc-trust] page-discovery read failed', [
            'what'  => $what,
            'error' => (string) $wpdb->last_error,
        ] + $context);
    }

    /**
     * Batch-load primary claims (operator/creator) for a set of page IDs.
     *
     * @param int[] $pageIds
     * @return array<int, string> page_id => claimer display_name
     */
    public static function batchLoadClaims(array $pageIds): array
    {
        if (empty($pageIds)) {
            return [];
        }

        return \BCC\Trust\Onchain\Repositories\ClaimRepository::getPrimaryClaimsByPageIds($pageIds);
    }

    /**
     * The published peepso-pages among the given ids, keyed by id. An id that
     * was trashed, drafted, deleted or is not a page is simply absent.
     *
     * Single bulk SELECT, bounded by the caller's IN-list (one feed page).
     *
     * @param  list<int> $pageIds
     * @return array<int, object{ID: int|numeric-string, post_title: string, post_name: string}>
     */
    public static function findPublishedByIds(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));

        /** @var list<object{ID: int|numeric-string, post_title: string, post_name: string}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare(
            "SELECT ID, post_title, post_name
               FROM {$wpdb->posts}
              WHERE ID IN ({$placeholders})
                AND post_type = 'peepso-page'
                AND post_status = 'publish'
              LIMIT %d",
            ...[...$pageIds, count($pageIds)]
        ));

        // ⚠⚠ F-216: `$rows ?: []` below is the idiom GuardsReadFailures's own
        // docblock names as the bug — it turns a failed read into "none of
        // these pages is published". The caller then treats every id as
        // absent, which for page-context hydration means the context is
        // silently dropped from a whole feed page.
        //
        // ⚠ FAILS CLOSED, and that is left exactly as it was: callers get
        // fewer pages, never more, so this is a visibility fix rather than a
        // behaviour change.
        if ($rows === null) {
            self::logReadFailure('published pages by id', ['ids' => count($pageIds)]);

            return [];
        }

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[(int) $row->ID] = $row;
        }

        return $out;
    }

    /**
     * findPublishedByIds() with the author and the stored page type, and a
     * failed read throws. Where a page carries two types, the first one, as
     * get_post_meta() answers.
     *
     * @param  list<int> $pageIds
     * @return array<int, object{ID: int|numeric-string, post_author: int|numeric-string, post_title: string, post_name: string, page_type: string|null}>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function findSubjectPagesOrFail(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));

        /** @var list<object{ID: int|numeric-string, post_author: int|numeric-string, post_title: string, post_name: string, page_type: string|null}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare(
            "SELECT p.ID, p.post_author, p.post_title, p.post_name,
                    (SELECT m.meta_value FROM {$wpdb->postmeta} m
                      WHERE m.post_id = p.ID AND m.meta_key = '_bcc_page_type'
                      ORDER BY m.meta_id ASC LIMIT 1) AS page_type
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
                AND p.post_type = 'peepso-page'
                AND p.post_status = 'publish'
              LIMIT %d",
            ...[...$pageIds, count($pageIds)]
        ));
        if ($rows === null) {
            self::logReadFailure('pages disputes are about', ['ids' => count($pageIds)]);
            throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'the pages could not be read');
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->ID] = $row;
        }

        return $out;
    }

    /**
     * Of the given ids, the pages that are SECRET, or whose privacy could not
     * be read. In input order, each id once.
     *
     * bcc-core's shared rule decides (PeepSoPagePrivacy::notSecretSql()), so
     * this can never disagree with discovery or with PageAccess: a page is
     * secret when ANY of its privacy rows reads 2.
     *
     * For lists that show pages to one viewer: PageAccess::visibleAmong()
     * asks this once per list, and only the ids it returns go on to the
     * per-page member check. Single bulk SELECT, bounded by the caller's
     * IN-list.
     *
     * ⚠ FAILS CLOSED. A read that did not run returns EVERY id, because a
     * page whose privacy is unknown counts as secret. Each then gets the
     * single-page check, which hides it again if the database is still
     * failing.
     *
     * An id that names no post is never returned.
     *
     * @param  list<int> $pageIds
     * @return list<int>
     */
    public static function findSecretOrUnknownIds(array $pageIds): array
    {
        $pageIds = array_values(array_unique(array_filter(
            $pageIds,
            static fn (int $id): bool => $id > 0
        )));
        if ($pageIds === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));
        $notSecret    = PeepSoPagePrivacy::notSecretSql('p.ID');

        /** @var list<object{ID: int|numeric-string}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
                AND NOT ({$notSecret})
              LIMIT %d",
            ...[...$pageIds, count($pageIds)]
        ));

        if ($rows === null) {
            self::logReadFailure('secret pages by id', ['ids' => count($pageIds)]);

            return $pageIds;
        }

        $secret = [];
        foreach ($rows as $row) {
            $secret[(int) $row->ID] = true;
        }

        return array_values(array_filter(
            $pageIds,
            static fn (int $id): bool => isset($secret[$id])
        ));
    }

    /**
     * Of the given post IDs, return those whose chain meta resolves to
     * $chainId. Matches EITHER `_bcc_gate_chain_id` (NFT holder groups)
     * OR `_bcc_chain_tag` (user-created plain groups); meta_value is a
     * stringified chain id, CAST to UNSIGNED for the comparison.
     *
     * Bounded by the caller-supplied IN-list (the candidate group set).
     * Single bulk SELECT — no N+1.
     *
     * @param  list<int> $postIds
     * @return list<int> The subset of $postIds gated to $chainId.
     */
    public static function findPostIdsGatedByChain(array $postIds, int $chainId): array
    {
        if ($postIds === [] || $chainId <= 0) {
            return [];
        }

        global $wpdb;

        $ph       = implode(',', array_fill(0, count($postIds), '%d'));
        $params   = $postIds;
        $params[] = $chainId;

        /** @var list<object{post_id: numeric-string}>|null $rows */
        $rows = self::trustedRows($wpdb->prepare(
            "SELECT post_id
               FROM {$wpdb->postmeta}
              WHERE meta_key IN ('_bcc_gate_chain_id', '_bcc_chain_tag')
                AND post_id IN ({$ph})
                AND CAST(meta_value AS UNSIGNED) = %d",
            ...$params
        ));

        // ⚠⚠ F-216: an unread failure here answers "no post is gated to this
        // chain". ⭐ The single caller (GroupsDiscoveryEndpoint) uses the
        // result as an ALLOW-LIST and returns [] when it is empty, so the
        // failure FAILS CLOSED — fewer groups listed, never a gated group
        // exposed. Verified at the call site rather than assumed, because
        // the opposite reading would make this a gating defect instead of a
        // quiet degradation.
        //
        // Behaviour is therefore unchanged on purpose; only the silence goes.
        if ($rows === null) {
            self::logReadFailure('chain-gated post ids', ['ids' => count($postIds)]);

            return [];
        }

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[] = (int) $row->post_id;
        }
        return $out;
    }
}
