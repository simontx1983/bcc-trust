<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Trust\Core\Database\TableRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What a removed wallet may have left behind, read in small portions.
 *
 * Every read walks one table by its id and also returns the rows that are
 * fine: the caller needs the last id it was shown to go on from there.
 *
 * "Has the wallet" means a verified link of the same member, whatever state
 * its chain is in. Reading that from the active chains only would turn a
 * chain that is switched off into leftovers of everybody.
 *
 * All FAIL-CLOSED: a read that did not run throws, it is never "nothing left".
 *
 * @phpstan-type LeftoverRow array{id: int, user_id: int, left: bool}
 */
final class WalletLeftoverRepository
{
    use GuardsReadFailures;

    /**
     * Is there any wallet link at all? With an empty table every row of the
     * other reads would look like a leftover.
     *
     * @throws RepositoryReadFailure
     */
    public static function anyLinkOrThrow(): bool
    {
        return self::runReadRow('SELECT id FROM ' . WalletRepository::table() . ' LIMIT 1', __FUNCTION__, true) !== null;
    }

    /**
     * Link ids that NFT holdings, chosen NFTs, delegations, collections or
     * validators are stored under; `left` when the link itself is gone.
     * `user_id` is 0: nothing says whose link it was.
     *
     * @return list<LeftoverRow>
     * @throws RepositoryReadFailure
     */
    public static function linkIdsAfterOrThrow(int $afterId, int $limit): array
    {
        global $wpdb;
        $links = WalletRepository::table();

        $parts = [];
        $args  = [];
        foreach ([
            NftHoldingsRepository::table(),
            NftSelectionRepository::table(),
            DelegationRepository::table(),
            CollectionRepository::table(),
            ValidatorRepository::table(),
        ] as $table) {
            $parts[] = "(SELECT DISTINCT wallet_link_id AS id FROM {$table} WHERE wallet_link_id > %d ORDER BY wallet_link_id LIMIT %d)";
            array_push($args, $afterId, $limit);
        }
        $args[] = $limit;

        return self::portion((string) $wpdb->prepare(
            'SELECT used.id, 0 AS user_id, l.id IS NULL AS is_left
               FROM (' . implode(' UNION ', $parts) . " ORDER BY id LIMIT %d) used
               LEFT JOIN {$links} l ON l.id = used.id
              ORDER BY used.id",
            ...$args
        ), __FUNCTION__);
    }

    /**
     * Points rows; `left` when the member doesn't have that wallet.
     *
     * @return list<LeftoverRow>
     * @throws RepositoryReadFailure
     */
    public static function pointsAfterOrThrow(int $afterId, int $limit): array
    {
        global $wpdb;
        $points = SignalRepository::table();
        $links  = WalletRepository::table();
        $chains = ChainRepository::table();

        return self::portion((string) $wpdb->prepare(
            "SELECT s.id, s.user_id, NOT EXISTS (
                        SELECT 1 FROM {$links} l
                         INNER JOIN {$chains} c ON c.id = l.chain_id
                         WHERE l.user_id = s.user_id AND l.wallet_address = s.wallet_address
                           AND c.slug = s.chain AND l.verified_at IS NOT NULL
                    ) AS is_left
               FROM {$points} s
              WHERE s.id > %d
              ORDER BY s.id
              LIMIT %d",
            $afterId,
            $limit
        ), __FUNCTION__);
    }

    /**
     * Verified claims that were proven by a wallet; `left` when the member
     * doesn't have that wallet. A claim without an address (added by staff)
     * is not one of them.
     *
     * @return list<LeftoverRow>
     * @throws RepositoryReadFailure
     */
    public static function claimsAfterOrThrow(int $afterId, int $limit): array
    {
        global $wpdb;
        $claims = ClaimRepository::table();
        $links  = WalletRepository::table();

        return self::portion((string) $wpdb->prepare(
            "SELECT cl.id, cl.user_id, NOT EXISTS (
                        SELECT 1 FROM {$links} l
                         WHERE l.user_id = cl.user_id AND l.wallet_address = cl.wallet_address
                           AND l.chain_id = cl.chain_id AND l.verified_at IS NOT NULL
                    ) AS is_left
               FROM {$claims} cl
              WHERE cl.id > %d AND cl.status = 'verified' AND cl.wallet_address <> ''
              ORDER BY cl.id
              LIMIT %d",
            $afterId,
            $limit
        ), __FUNCTION__);
    }

    /**
     * Completed connect_wallet quests; `left` when the member has no
     * verified wallet at all.
     *
     * @return list<LeftoverRow>
     * @throws RepositoryReadFailure
     */
    public static function questsAfterOrThrow(int $afterId, int $limit): array
    {
        global $wpdb;
        $quests = TableRegistry::questLog();
        $links  = WalletRepository::table();

        return self::portion((string) $wpdb->prepare(
            "SELECT q.id, q.user_id, NOT EXISTS (
                        SELECT 1 FROM {$links} l WHERE l.user_id = q.user_id AND l.verified_at IS NOT NULL
                    ) AS is_left
               FROM {$quests} q
              WHERE q.id > %d AND q.quest_slug = 'connect_wallet'
              ORDER BY q.id
              LIMIT %d",
            $afterId,
            $limit
        ), __FUNCTION__);
    }

    /**
     * Pages that carry an on-chain bonus, with that number.
     *
     * @return array<int, float> page id => bonus, lowest id first
     * @throws RepositoryReadFailure
     */
    public static function bonusPagesAfterOrThrow(int $afterId, int $limit): array
    {
        global $wpdb;
        $scores = TableRegistry::scores();

        // A page can have a row per category; the bonus is the same in each.
        $pages = [];
        foreach (self::runRead((string) $wpdb->prepare(
            "SELECT page_id, MAX(onchain_bonus) AS bonus
               FROM {$scores}
              WHERE page_id > %d AND onchain_bonus > 0
              GROUP BY page_id
              ORDER BY page_id
              LIMIT %d",
            $afterId,
            $limit
        ), __FUNCTION__, true) as $row) {
            $pages[(int) ($row->page_id ?? 0)] = (float) ($row->bonus ?? 0);
        }

        return $pages;
    }

    /**
     * @return list<LeftoverRow>
     * @throws RepositoryReadFailure
     */
    private static function portion(string $sql, string $method): array
    {
        return array_map(static fn (object $row): array => [
            'id'      => (int) ($row->id ?? 0),
            'user_id' => (int) ($row->user_id ?? 0),
            'left'    => (int) ($row->is_left ?? 0) === 1,
        ], self::runRead($sql, $method, true));
    }
}
