<?php

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\DB;
use BCC\Trust\Core\Support\WalletAddressValidator;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type WalletWithChain object{
 *     id: string,
 *     user_id: string,
 *     post_id: string,
 *     wallet_address: string,
 *     chain_id: string,
 *     wallet_type: string,
 *     label: string|null,
 *     verified_at: string|null,
 *     is_primary: string,
 *     created_at: string,
 *     chain_slug: string,
 *     chain_name: string,
 *     chain_type: string,
 *     explorer_url: string|null
 * }
 */
final class WalletRepository
{
    use GuardsReadFailures;

    /** Addresses per lookup query in findIdsByChainAddresses(). */
    private const FIND_IDS_CHUNK = 500;

    public static function table(): string
    {
        return DB::table('wallet_links');
    }

    /**
     * Atomic insert-or-find using INSERT ... ON DUPLICATE KEY UPDATE.
     *
     * Relies on the UNIQUE KEY user_chain_wallet (user_id, chain_id, wallet_address).
     * If the caller's row already exists, returns ['id' => existing_id, 'inserted' => false].
     * If newly inserted, returns ['id' => new_id, 'inserted' => true].
     * Returns ['id' => 0, 'inserted' => false] on hard failure, AND when the
     * duplicate is another user's row (uq_chain_address: the address is
     * already linked to someone else). See F-37.
     *
     * @param array<string, mixed> $data
     * @return array{id: int, inserted: bool}
     */
    public static function insertOrFind(array $data): array
    {
        global $wpdb;
        $table = self::table();

        $userId  = (int) $data['user_id'];
        $postId  = (int) $data['post_id'];
        // Case-preserving: SS58 base58check would be corrupted by strtolower; dedup is handled by the column's utf8mb4_unicode_520_ci collation.
        $address = sanitize_text_field($data['wallet_address']);
        $chainId = (int) $data['chain_id'];
        $type    = sanitize_text_field($data['wallet_type'] ?? 'user');
        $label   = isset($data['label']) ? sanitize_text_field($data['label']) : '';

        // id = LAST_INSERT_ID(id) on duplicate makes $wpdb->insert_id return
        // the existing row's ID, giving us a single round-trip atomic upsert.
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table}
                (user_id, post_id, wallet_address, chain_id, wallet_type, label)
             VALUES (%d, %d, %s, %d, %s, %s)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            $userId, $postId, $address, $chainId, $type, $label
        ));

        if ($result === false) {
            return ['id' => 0, 'inserted' => false];
        }

        $id       = (int) $wpdb->insert_id;
        // $wpdb->rows_affected: 1 = inserted, 2 = duplicate key triggered update
        $inserted = ((int) $wpdb->rows_affected === 1);

        if (!$inserted && $id > 0) {
            // F-37: the table has TWO unique keys. A duplicate on
            // uq_chain_address (chain_id, wallet_address) means ANOTHER
            // user already holds this address (e.g. two users racing to
            // link it), and LAST_INSERT_ID(id) then hands back THEIR row.
            // Confirm the found row is the caller's; otherwise fail closed
            // so the caller never verifies or returns someone else's link.
            $owner = $wpdb->get_var($wpdb->prepare(
                "SELECT user_id FROM {$table} WHERE id = %d",
                $id
            ));
            if ($wpdb->last_error !== '' || $owner === null || (int) $owner !== $userId) {
                return ['id' => 0, 'inserted' => false];
            }
        }

        return [
            'id'       => $id,
            'inserted' => $inserted,
        ];
    }

    /**
     * Stamp verified_at on an unverified wallet-link row.
     *
     * Idempotent by design — the `verified_at IS NULL` guard means a
     * second call (e.g. a retry after a crash that created the row but
     * died before verifying) heals the row, while a re-link of an
     * already-verified wallet is a no-op that does NOT move verified_at.
     * That anchor matters: `oldestVerifiedAt` uses verified_at for the
     * wallet-age Sybil multiplier, so re-stamping it would silently reset
     * an operator's earned wallet age. Uses a guarded UPDATE rather than
     * $wpdb->update() because the latter cannot express `IS NULL`.
     */
    public static function verify(int $walletLinkId): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                    SET verified_at = %s
                  WHERE id = %d
                    AND verified_at IS NULL",
                current_time('mysql', true),
                $walletLinkId
            )
        );
    }

    public static function delete(int $walletLinkId, int $userId): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->delete(
            $table,
            ['id' => $walletLinkId, 'user_id' => $userId],
            ['%d', '%d']
        );
    }

    /**
     * Is this link still there, verified or not?
     *
     * FAIL-CLOSED: the clean-up after a removal deletes what hangs on the
     * link, so "could not read" must never look like "it is gone".
     *
     * @throws RepositoryReadFailure
     */
    public static function linkExistsOrThrow(int $walletLinkId): bool
    {
        global $wpdb;
        $table = self::table();

        return self::runReadRow(
            (string) $wpdb->prepare("SELECT id FROM {$table} WHERE id = %d LIMIT 1", $walletLinkId),
            __FUNCTION__,
            true
        ) !== null;
    }

    /**
     * Is anything still stored under this link id: NFT holdings, chosen
     * NFTs, delegations, or a collection or validator pointing at it?
     *
     * @throws RepositoryReadFailure
     */
    public static function linkDataLeftOrThrow(int $walletLinkId): bool
    {
        global $wpdb;
        $holdings    = NftHoldingsRepository::table();
        $selections  = NftSelectionRepository::table();
        $delegations = DelegationRepository::table();
        $collections = CollectionRepository::table();
        $validators  = ValidatorRepository::table();

        return self::runReadRow(
            (string) $wpdb->prepare(
                "(SELECT id FROM {$holdings} WHERE wallet_link_id = %d LIMIT 1)
                 UNION ALL (SELECT id FROM {$selections} WHERE wallet_link_id = %d LIMIT 1)
                 UNION ALL (SELECT id FROM {$delegations} WHERE wallet_link_id = %d LIMIT 1)
                 UNION ALL (SELECT id FROM {$collections} WHERE wallet_link_id = %d LIMIT 1)
                 UNION ALL (SELECT id FROM {$validators} WHERE wallet_link_id = %d LIMIT 1)
                 LIMIT 1",
                $walletLinkId,
                $walletLinkId,
                $walletLinkId,
                $walletLinkId,
                $walletLinkId
            ),
            __FUNCTION__,
            true
        ) !== null;
    }

    /**
     * Delete all wallet links owned by a user (full account cleanup).
     */
    public static function deleteForUser(int $userId): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->delete($table, ['user_id' => $userId], ['%d']);
    }

    public static function setPrimary(int $walletLinkId, int $userId): bool
    {
        global $wpdb;
        $table = self::table();

        // Bail if the transaction never opened (e.g. a DB failover): otherwise
        // the FOR UPDATE below silently degrades to a plain read in autocommit
        // mode, reopening the dual-primary race this method exists to close.
        // Refused (LogicException) when a transaction is already open.
        if (!\BCC\Trust\Core\Security\TransactionGuard::begin(__METHOD__)) {
            return false;
        }

        // Lock the target row to prevent concurrent setPrimary calls
        // from reading stale chain_id between SELECT and UPDATE.
        $chainId = $wpdb->get_var($wpdb->prepare(
            "SELECT chain_id FROM {$table} WHERE id = %d AND user_id = %d FOR UPDATE",
            $walletLinkId, $userId
        ));

        if (!$chainId) {
            $wpdb->query('ROLLBACK');
            return false;
        }

        // Single atomic UPDATE: set is_primary based on whether the row ID
        // matches the target. This prevents the dual-primary state that could
        // occur if two separate UPDATEs (clear all → set one) are interrupted.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET is_primary = CASE WHEN id = %d THEN 1 ELSE 0 END
             WHERE user_id = %d AND chain_id = %d",
            $walletLinkId,
            $userId,
            $chainId
        ));

        if ($result === false) {
            $wpdb->query('ROLLBACK');
            return false;
        }

        $wpdb->query('COMMIT');
        return true;
    }

    /**
     * A user's wallets. FAIL-SAFE: a failed read is logged and yields `[]`,
     * which is the right answer for display surfaces (profile, picker).
     *
     * ⚠ Never use this to decide AGAINST a user. An empty list here cannot
     * tell "no wallets" from "the query did not run" — use
     * {@see getForUserOrThrow()} for any ownership decision.
     *
     * @return list<WalletWithChain>
     */
    public static function getForUser(int $userId, ?string $walletType = null, bool $verifiedOnly = false): array
    {
        return self::readForUser($userId, $walletType, $verifiedOnly, false);
    }

    /**
     * FAIL-CLOSED sibling of {@see getForUser()} — one query, two policies.
     *
     * PR 7.14: the holder-group revoke sweep read "no wallets" after a failed
     * query as a member who holds nothing, and removed them. Ownership
     * decisions call this instead, so a failed read reaches the verdict as
     * an exception and becomes UNKNOWN.
     *
     * @return list<WalletWithChain>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function getForUserOrThrow(int $userId, ?string $walletType = null, bool $verifiedOnly = false): array
    {
        return self::readForUser($userId, $walletType, $verifiedOnly, true);
    }

    /**
     * @return list<WalletWithChain>
     * @throws RepositoryReadFailure when $failClosed and the read did not run
     */
    private static function readForUser(int $userId, ?string $walletType, bool $verifiedOnly, bool $failClosed): array
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        $where = ['w.user_id = %d'];
        $args  = [$userId];

        if ($walletType) {
            $where[] = 'w.wallet_type = %s';
            $args[]  = $walletType;
        }

        if ($verifiedOnly) {
            $where[] = 'w.verified_at IS NOT NULL';
        }

        $whereSql = implode(' AND ', $where);

        // Scope: a user's wallets. A legitimate user has a handful of
        // wallets per chain. LIMIT caps a misconfigured dataset so this
        // query can't return unbounded memory if something ever inflates
        // the wallets table for a single user.
        $sql = (string) $wpdb->prepare(
            "SELECT w.id, w.user_id, w.post_id, w.wallet_address, w.chain_id, w.wallet_type,
                    w.label, w.verified_at, w.is_primary, w.created_at,
                    c.slug AS chain_slug, c.name AS chain_name, c.chain_type, c.explorer_url
             FROM {$table} w
             JOIN {$chains} c ON c.id = w.chain_id
             WHERE {$whereSql}
             ORDER BY w.is_primary DESC, w.created_at ASC
             LIMIT 200",
            ...$args
        );

        // The @var moved down to the assignment it describes. runRead()
        // returns a list and never null, so the old `|null` arm and the
        // `?: []` after it could neither fire.
        /** @var list<WalletWithChain> $rows */
        $rows = self::runRead(
            $sql,
            $failClosed ? 'getForUserOrThrow' : 'getForUser',
            $failClosed
        );

        return $rows;
    }

    /**
     * Which of these members have a verified wallet on this chain, whatever
     * the chain's own state (switched off counts too)?
     *
     * FAIL-CLOSED, and that is the point: the holder-group check removes the
     * members who are NOT in the answer. A read that did not run must never
     * look like "none of them has one".
     *
     * @param list<int> $userIds one page of a member list, at most 100
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run
     * @throws \InvalidArgumentException for more than 100 ids or no chain
     */
    public static function whichHaveVerifiedOnChainOrThrow(array $userIds, int $chainId): array
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($chainId <= 0 || count($ids) > 100) {
            throw new \InvalidArgumentException('needs a chain and at most 100 members');
        }
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $marks = implode(',', array_fill(0, count($ids), '%d'));

        // One row per member, so LIMIT 100 can never cut the answer short.
        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT DISTINCT user_id
                   FROM {$table}
                  WHERE user_id IN ({$marks}) AND chain_id = %d AND verified_at IS NOT NULL
                  LIMIT 100",
                ...[...$ids, $chainId]
            ),
            __FUNCTION__,
            true
        );

        return array_map(static fn (object $row): int => (int) ($row->user_id ?? 0), $rows);
    }

    /** Most members {@see removableMembersWithoutWalletOrThrow()} returns. */
    public const MEMBERS_WITHOUT_WALLET_MAX = 5000;

    /**
     * Everybody a community check could remove (active members except the
     * owner, as PeepSoGroupRepository::listGroupMembers() lists them) who has
     * no wallet on this chain that the check would accept: verified, and not
     * written in another chain's form ({@see WalletAddressValidator}).
     *
     * FAIL-CLOSED: a read that did not run must not look like "everybody has
     * one", nor like "nobody has".
     *
     * @param object|null $chain the chains row, or null when there is none;
     *                           then no address can be called another chain's
     * @return list<int> at most MEMBERS_WITHOUT_WALLET_MAX, lowest id first
     * @throws RepositoryReadFailure
     */
    public static function removableMembersWithoutWalletOrThrow(int $groupId, int $chainId, ?object $chain): array
    {
        global $wpdb;
        $table   = self::table();
        $members = $wpdb->prefix . 'peepso_group_members';
        $start   = $chain !== null ? WalletAddressValidator::ownStart($chain) : null;
        $args    = [$groupId, $wpdb->esc_like('member') . '%', $chainId];
        $ownForm = '';
        if ($start !== null) {
            $ownForm = 'AND l.wallet_address LIKE BINARY %s';
            $args[]  = $wpdb->esc_like($start) . '%';
        }
        $args[] = self::MEMBERS_WITHOUT_WALLET_MAX;

        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT DISTINCT gm.gm_user_id AS user_id
                   FROM {$members} gm
                  WHERE gm.gm_group_id = %d
                    AND gm.gm_user_status LIKE %s AND gm.gm_user_status <> 'member_owner'
                    AND gm.gm_user_id > 0
                    AND NOT EXISTS (
                        SELECT 1 FROM {$table} l
                         WHERE l.user_id = gm.gm_user_id AND l.chain_id = %d AND l.verified_at IS NOT NULL {$ownForm}
                    )
                  ORDER BY gm.gm_user_id
                  LIMIT %d",
                ...$args
            ),
            __FUNCTION__,
            true
        );

        return array_map(static fn (object $row): int => (int) ($row->user_id ?? 0), $rows);
    }

    /**
     * How many members a community check could remove: the same people as
     * above, with or without a wallet.
     *
     * @throws RepositoryReadFailure
     */
    public static function countRemovableMembersOrThrow(int $groupId): int
    {
        global $wpdb;
        $members = $wpdb->prefix . 'peepso_group_members';

        return (int) self::runReadVar(
            (string) $wpdb->prepare(
                "SELECT COUNT(DISTINCT gm_user_id)
                   FROM {$members}
                  WHERE gm_group_id = %d
                    AND gm_user_status LIKE %s AND gm_user_status <> 'member_owner'
                    AND gm_user_id > 0",
                $groupId,
                $wpdb->esc_like('member') . '%'
            ),
            __FUNCTION__,
            true
        );
    }

    /**
     * removableMembersWithoutWalletOrThrow() for every community of one check
     * on these chains: the same people, the same question about a wallet.
     *
     * @param string $kind GatedGroupRepository::KIND_HOLDERS or ValidatorGroupRepository::KIND_DELEGATORS
     * @param non-empty-array<int, object|null> $chains chain id => its row, or null when there is none
     * @return list<array{chain_id: int, group_id: int, user_id: int}> one more
     *         than MEMBERS_WITHOUT_WALLET_MAX when there are more than that
     * @throws RepositoryReadFailure
     */
    public static function removableWithoutWalletOnChainsOrThrow(string $kind, array $chains): array
    {
        global $wpdb;
        $table       = self::table();
        $members     = $wpdb->prefix . 'peepso_group_members';
        $communities = self::communitiesSql($kind);
        $in          = implode(',', array_fill(0, count($chains), '%d'));

        $ownForm = '';
        $forms   = [];
        foreach ($chains as $chainId => $chain) {
            $start = $chain !== null ? WalletAddressValidator::ownStart($chain) : null;
            if ($start !== null) {
                $ownForm .= ' WHEN %d THEN l.wallet_address LIKE BINARY %s';
                array_push($forms, $chainId, $wpdb->esc_like($start) . '%');
            }
        }
        if ($ownForm !== '') {
            $ownForm = "AND CASE l.chain_id {$ownForm} ELSE 1 END";
        }

        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT DISTINCT g.chain_id, g.group_id, gm.gm_user_id AS user_id
                   FROM ({$communities}) g
             INNER JOIN {$members} gm ON gm.gm_group_id = g.group_id
                  WHERE g.chain_id IN ({$in})
                    AND gm.gm_user_status LIKE %s AND gm.gm_user_status <> 'member_owner'
                    AND gm.gm_user_id > 0
                    AND NOT EXISTS (
                        SELECT 1 FROM {$table} l
                         WHERE l.user_id = gm.gm_user_id AND l.chain_id = g.chain_id AND l.verified_at IS NOT NULL {$ownForm}
                    )
                  LIMIT %d",
                ...[...array_keys($chains), $wpdb->esc_like('member') . '%', ...$forms, self::MEMBERS_WITHOUT_WALLET_MAX + 1]
            ),
            __FUNCTION__,
            true
        );

        return array_map(static fn (object $row): array => [
            'chain_id' => (int) ($row->chain_id ?? 0),
            'group_id' => (int) ($row->group_id ?? 0),
            'user_id'  => (int) ($row->user_id ?? 0),
        ], $rows);
    }

    /**
     * How many different people one check could remove: on each chain it has a
     * community on, and altogether. Somebody in five communities is one.
     *
     * @param string $kind as above
     * @return array{all: int, chains: array<int, int>}
     * @throws RepositoryReadFailure
     */
    public static function countRemovablePeopleByChainOrThrow(string $kind): array
    {
        global $wpdb;
        $members     = $wpdb->prefix . 'peepso_group_members';
        $communities = self::communitiesSql($kind);

        $rows = self::runRead(
            (string) $wpdb->prepare(
                "SELECT g.chain_id, COUNT(DISTINCT gm.gm_user_id) AS people
                   FROM ({$communities}) g
             INNER JOIN {$members} gm ON gm.gm_group_id = g.group_id
                  WHERE gm.gm_user_status LIKE %s AND gm.gm_user_status <> 'member_owner'
                    AND gm.gm_user_id > 0
               GROUP BY g.chain_id WITH ROLLUP",
                $wpdb->esc_like('member') . '%'
            ),
            __FUNCTION__,
            true
        );

        $out = ['all' => 0, 'chains' => []];
        foreach ($rows as $row) {
            if (($row->chain_id ?? null) === null) {
                $out['all'] = (int) ($row->people ?? 0); // the ROLLUP row
            } else {
                $out['chains'][(int) $row->chain_id] = (int) ($row->people ?? 0);
            }
        }

        return $out;
    }

    private static function communitiesSql(string $kind): string
    {
        return $kind === GatedGroupRepository::KIND_HOLDERS
            ? GatedGroupRepository::communitiesWithWalletRuleSql()
            : ValidatorGroupRepository::communitiesWithWalletRuleSql();
    }

    /**
     * Bounded list of user_ids with at least one verified wallet. Powers
     * the §G1 /members directory's "Wallet verified" filter pill — the
     * caller pre-resolves the verified set, then intersects with other
     * filter axes before passing to WP_User_Query::include.
     *
     * DISTINCT keeps the result one row per user even though a user can
     * own multiple wallets. Bounded by LIMIT 5000 (mirrors XRepository /
     * GitHubRepository::getVerifiedUserIds).
     *
     * @return list<int>
     */
    public static function getVerifiedUserIds(): array
    {
        global $wpdb;
        $table = self::table();

        /** @var list<string> $rows */
        $rows = $wpdb->get_col(
            "SELECT DISTINCT user_id
               FROM {$table}
              WHERE verified_at IS NOT NULL
              LIMIT 5000"
        );

        return array_map('intval', $rows);
    }

    /**
     * Batched: count of verified wallets per user. One GROUP BY scan
     * keyed on `user_id IN (...)` AND `verified_at IS NOT NULL`. Used
     * by the /members directory back-of-card to show verified-wallet
     * count without fetching the full wallet list per user.
     *
     * Users with zero verified wallets are absent from the map; callers
     * default to 0.
     *
     * @param int[] $userIds Bounded by caller (directory per_page cap).
     * @return array<int, int> user_id → verified-wallet count
     */
    public static function getVerifiedCountsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $clean = [];
        foreach ($userIds as $id) {
            $intVal = (int) $id;
            if ($intVal > 0) {
                $clean[$intVal] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $idList = array_keys($clean);

        global $wpdb;
        $table = self::table();
        $placeholders = implode(',', array_fill(0, count($idList), '%d'));

        /** @var list<array{user_id: string, c: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, COUNT(*) AS c
                   FROM {$table}
                  WHERE user_id IN ({$placeholders})
                    AND verified_at IS NOT NULL
                  GROUP BY user_id",
                ...$idList
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $out[(int) $row['user_id']] = (int) $row['c'];
        }
        return $out;
    }

    /**
     * How many OTHER wallets could sign this member in right now: verified,
     * and on an active chain (wallet sign-in resolves its chain through
     * ChainRepository::resolveId(), which knows active chains only).
     *
     * Not getVerifiedCountsForUsers(): that is the number a profile shows,
     * and it counts a wallet on a switched-off chain too.
     *
     * Returns null when the read failed, so the caller can tell "none" from
     * "unknown".
     */
    public static function countOtherSignInWallets(int $userId, int $exceptWalletLinkId): ?int
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$table} w
               JOIN {$chains} c ON c.id = w.chain_id AND c.is_active = 1
              WHERE w.user_id = %d
                AND w.id <> %d
                AND w.verified_at IS NOT NULL",
            $userId,
            $exceptWalletLinkId
        ));

        return $count === null || $wpdb->last_error !== '' ? null : (int) $count;
    }

    /**
     * Earliest verified-wallet timestamp across all of the user's wallets.
     *
     * Returns the MySQL datetime string (UTC) of the user's oldest verified
     * wallet, or `null` when the user has no verified wallet at all. Drives
     * the wallet-age Sybil-mitigation multiplier in `WalletAgeWeighter`:
     * older = more weight, fresh = clamped.
     *
     * Uses `verified_at` rather than `created_at` so a wallet that was
     * linked but never completed the signature flow doesn't count toward
     * the operator's age (a Sybil would otherwise farm `created_at` by mass-
     * linking unverified rows). Plan §4 Week 4 references `linked_at` —
     * doc drift; the actual column is `verified_at`.
     *
     * Bounded query: MIN() aggregate against the user_id index.
     */
    public static function oldestVerifiedAt(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        global $wpdb;
        $table = self::table();

        /** @var string|null $raw */
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(verified_at) FROM {$table}
             WHERE user_id = %d AND verified_at IS NOT NULL",
            $userId
        ));

        if (!is_string($raw) || $raw === '' || $raw === '0000-00-00 00:00:00') {
            return null;
        }
        return $raw;
    }

    /** @return list<WalletWithChain> */
    public static function getForProject(int $postId, ?string $walletType = null): array
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        $where = ['w.post_id = %d'];
        $args  = [$postId];

        if ($walletType) {
            $where[] = 'w.wallet_type = %s';
            $args[]  = $walletType;
        }

        $whereSql = implode(' AND ', $where);

        // Scope: wallets for a single page. Same defence-in-depth cap as
        // getForUser above — a project page has a small, human-curated
        // set of wallets; 200 is generous and bounds memory.
        /** @var list<WalletWithChain>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT w.id, w.user_id, w.post_id, w.wallet_address, w.chain_id, w.wallet_type,
                    w.label, w.verified_at, w.is_primary, w.created_at,
                    c.slug AS chain_slug, c.name AS chain_name, c.chain_type, c.explorer_url
             FROM {$table} w
             JOIN {$chains} c ON c.id = w.chain_id
             WHERE {$whereSql}
             ORDER BY w.is_primary DESC, w.wallet_type ASC, w.created_at ASC
             LIMIT 200",
            ...$args
        ));

        return $rows ?: [];
    }

    /** @return WalletWithChain|null */
    public static function getById(int $walletLinkId): ?object
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        /** @var WalletWithChain|null */
        return $wpdb->get_row($wpdb->prepare(
            "SELECT w.id, w.user_id, w.post_id, w.wallet_address, w.chain_id, w.wallet_type,
                    w.label, w.verified_at, w.is_primary, w.created_at,
                    c.slug AS chain_slug, c.name AS chain_name, c.chain_type, c.explorer_url
             FROM {$table} w
             JOIN {$chains} c ON c.id = w.chain_id
             WHERE w.id = %d",
            $walletLinkId
        ));
    }

    /**
     * getById() for a caller that must tell "no such wallet" (null) from "could
     * not read".
     *
     * @return WalletWithChain|null
     * @throws RepositoryReadFailure
     */
    public static function getByIdOrThrow(int $walletLinkId): ?object
    {
        global $wpdb;
        $table  = self::table();
        $chains = ChainRepository::table();

        /** @var WalletWithChain|null */
        return self::runReadRow(
            (string) $wpdb->prepare(
                "SELECT w.id, w.user_id, w.post_id, w.wallet_address, w.chain_id, w.wallet_type,
                        w.label, w.verified_at, w.is_primary, w.created_at,
                        c.slug AS chain_slug, c.name AS chain_name, c.chain_type, c.explorer_url
                 FROM {$table} w
                 JOIN {$chains} c ON c.id = w.chain_id
                 WHERE w.id = %d
                 LIMIT 1",
                $walletLinkId
            ),
            __FUNCTION__,
            true
        );
    }

    /**
     * Find wallet link ID by user, chain, and address. Used by unlink flows.
     */
    public static function findIdByUserChainAddress(int $userId, int $chainId, string $walletAddress): int
    {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE user_id = %d AND chain_id = %d AND wallet_address = %s LIMIT 1",
            $userId, $chainId, $walletAddress
        ));
    }

    /**
     * Is this wallet still linked to the member, and verified? Asked inside
     * the transaction that is about to write a claim on it.
     *
     * The read LOCKS the link row until that transaction ends, so a removal
     * of the wallet waits for the claim. The removal's clean-up runs after
     * it and then finds the claim. A removal that came first is seen here.
     *
     * Ask this BEFORE locking any claim row: link row first, claim rows
     * second, on every path.
     *
     * LOCK IN SHARE MODE, not FOR SHARE: production runs MariaDB, which does
     * not know the latter.
     *
     * @throws RepositoryReadFailure
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function lockVerifiedLinkOrThrow(int $userId, int $chainId, string $walletAddress): bool
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('WalletRepository::lockVerifiedLinkOrThrow() must run inside a TransactionManager transaction');
        }

        global $wpdb;
        $table = self::table();

        return self::runReadRow(
            (string) $wpdb->prepare(
                "SELECT id FROM {$table}
                  WHERE user_id = %d AND chain_id = %d AND wallet_address = %s AND verified_at IS NOT NULL
                  LIMIT 1
                  LOCK IN SHARE MODE",
                $userId,
                $chainId,
                $walletAddress
            ),
            __FUNCTION__,
            true
        ) !== null;
    }

    /**
     * Count how many wallets a user has on a specific chain.
     *
     * Used to decide whether a newly linked wallet should be set as primary
     * without loading every wallet row for the user (avoids N+1).
     */
    public static function countForUserByChain(int $userId, int $chainId): int
    {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND chain_id = %d",
            $userId, $chainId
        ));
    }

    /**
     * Stamp the last_holdings_refresh_at column. Called by HoldingsService
     * after a successful fresh fetch from chain — so the UI can show
     * "refreshed N ago" without consulting the transient cache directly.
     */
    public static function markHoldingsRefreshed(int $walletLinkId): bool
    {
        global $wpdb;
        $table = self::table();

        $result = $wpdb->update(
            $table,
            ['last_holdings_refresh_at' => current_time('mysql', true)],
            ['id' => $walletLinkId],
            ['%s'],
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Return last_holdings_refresh_at timestamps for the user's wallets,
     * keyed by wallet_link_id. NULL values are dropped from the result.
     *
     * @return array<int, string>
     */
    public static function getHoldingsRefreshForUser(int $userId): array
    {
        global $wpdb;
        $table = self::table();

        /** @var list<object{id: string, last_holdings_refresh_at: ?string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, last_holdings_refresh_at FROM {$table}
             WHERE user_id = %d AND last_holdings_refresh_at IS NOT NULL
             LIMIT 200",
            $userId
        ));

        $out = [];
        foreach ($rows ?: [] as $r) {
            if (!empty($r->last_holdings_refresh_at)) {
                $out[(int) $r->id] = (string) $r->last_holdings_refresh_at;
            }
        }
        return $out;
    }

    /**
     * Check whether a user has at least one wallet on a specific chain.
     */
    public static function hasLinkForChain(int $userId, int $chainId): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE user_id = %d AND chain_id = %d LIMIT 1",
            $userId, $chainId
        ));
    }

    /**
     * Check whether ANY user has a wallet link on a chain — cheap
     * existence probe (SELECT 1 … LIMIT 1, same shape as
     * hasLinkForChain above but chain-wide).
     *
     * Used by NftEthIndexerWorker's zero-wallet short-circuit: a chain
     * with no linked wallets can never ingest a transfer, so the worker
     * follows the head without paging the transfer firehose. Cached
     * per-request because the worker ticks every chain sequentially in
     * one cron run and admin "Run now" / webhook paths may re-enter.
     *
     * Cache is positive-and-negative but request-scoped only — a wallet
     * linked mid-request is picked up on the next cron tick, which is
     * exactly the freshness the indexer needs.
     *
     * "No" makes the worker move its checkpoint to the head, so only a read
     * that ran may answer it. A read that did not run throws and is not
     * cached; the worker then keeps its checkpoint and tries again.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function hasAnyLinksForChain(int $chainId): bool
    {
        if ($chainId <= 0) {
            return false;
        }

        /** @var array<int, bool> $cache */
        static $cache = [];
        if (array_key_exists($chainId, $cache)) {
            return $cache[$chainId];
        }

        global $wpdb;
        $table = self::table();

        $exists = self::runReadVar($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE chain_id = %d LIMIT 1",
            $chainId
        ), __FUNCTION__, true);

        $cache[$chainId] = ($exists !== null);
        return $cache[$chainId];
    }

    /**
     * Get distinct user IDs that have wallet links on any of the given chain slugs.
     *
     * @param string[] $chainSlugs
     * @return int[]
     */
    public static function getUserIdsWithChainSlugs(array $chainSlugs, int $limit = 100, int $offset = 0): array
    {
        if (empty($chainSlugs)) {
            return [];
        }

        global $wpdb;
        $table      = self::table();
        $chainTable = ChainRepository::table();

        $slugPlaceholders = implode(',', array_fill(0, count($chainSlugs), '%s'));
        $args = array_merge($chainSlugs, [$limit, $offset]);

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT w.user_id
             FROM {$table} w
             JOIN {$chainTable} c ON c.id = w.chain_id
             WHERE c.slug IN ({$slugPlaceholders})
             ORDER BY w.user_id ASC
             LIMIT %d OFFSET %d",
            ...$args
        ));

        return array_map('intval', $ids);
    }

    /**
     * Owners with a link on any of the given chain slugs, in ascending
     * user_id AFTER `$afterUserId` — KEYSET paging. FAIL-CLOSED.
     *
     * ⚠ F-11. The daily signal refresh paged owners with OFFSET over an
     * unordered DISTINCT, which neither engine keeps stable across ticks, so
     * owners were skipped and repeated. A keyset on user_id is stable however
     * the set changes between ticks, and its cursor is simply the last owner
     * handled. A failed read throws rather than reading as "no more owners",
     * which would have ended the cycle early.
     *
     * @param string[] $chainSlugs
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function getUserIdsWithChainSlugsAfter(array $chainSlugs, int $afterUserId, int $limit): array
    {
        if ($chainSlugs === [] || $limit <= 0) {
            return [];
        }

        global $wpdb;
        $table      = self::table();
        $chainTable = ChainRepository::table();

        $slugPlaceholders = implode(',', array_fill(0, count($chainSlugs), '%s'));
        $args = array_merge(array_values($chainSlugs), [max(0, $afterUserId), $limit]);

        // runRead, not get_col: see GuardsReadFailures::runRead() for the
        // stale-`last_result` path that get_col() cannot see.
        /** @var list<object{user_id: int|numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT DISTINCT w.user_id
               FROM {$table} w
               JOIN {$chainTable} c ON c.id = w.chain_id
              WHERE c.slug IN ({$slugPlaceholders})
                AND w.user_id > %d
              ORDER BY w.user_id ASC
              LIMIT %d",
            ...$args
        ), 'getUserIdsWithChainSlugsAfter', true);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row->user_id;
        }
        return $ids;
    }

    /**
     * Reverse lookup: peepso-page post_id → underlying on-chain entity.
     *
     * Walks wallet_links → validators / collections to find the first
     * matching entity for the given page. Validator is preferred over
     * collection if both exist (V1 convention; revisit if multi-entity
     * pages become a thing).
     *
     * Used by CardViewService to emit a pre-baked `actions.claim` body
     * on the card view-model so the frontend doesn't have to construct
     * the page→entity mapping itself ("frontend is dumb" rule).
     *
     * Returns null when the page has no linked entity (e.g., a
     * standalone profile page without on-chain provenance).
     *
     * @return array{entity_type: 'validator'|'collection', entity_id: int}|null
     */
    public static function resolveEntityForPage(int $postId): ?array
    {
        if ($postId <= 0) {
            return null;
        }

        global $wpdb;
        $walletLinks = self::table();
        $validators  = ValidatorRepository::table();
        $collections = CollectionRepository::table();

        /** @var object{entity_id: int|numeric-string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT v.id AS entity_id
               FROM {$walletLinks} w
               INNER JOIN {$validators} v ON v.wallet_link_id = w.id
              WHERE w.post_id = %d
              ORDER BY w.is_primary DESC, w.created_at ASC
              LIMIT 1",
            $postId
        ));
        if ($row !== null) {
            return ['entity_type' => 'validator', 'entity_id' => (int) $row->entity_id];
        }

        /** @var object{entity_id: int|numeric-string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT c.id AS entity_id
               FROM {$walletLinks} w
               INNER JOIN {$collections} c ON c.wallet_link_id = w.id
              WHERE w.post_id = %d
              ORDER BY w.is_primary DESC, w.created_at ASC
              LIMIT 1",
            $postId
        ));
        if ($row !== null) {
            return ['entity_type' => 'collection', 'entity_id' => (int) $row->entity_id];
        }

        return null;
    }

    /**
     * Batch variant of resolveEntityForPage — one bounded pass per
     * entity table for a whole cards-list page instead of up to 2N
     * per-card lookups. Used by PageCardPrefetcher to feed the
     * pre-baked `actions.claim` body on every card in the list.
     *
     * Mirrors the single-page semantics exactly: validator preferred
     * over collection (the collection query only runs for pages the
     * validator query missed), ORDER BY is_primary DESC, created_at
     * ASC, first row per page wins in PHP — the global sort preserves
     * each page's internal order, so keep-first replicates the
     * per-page LIMIT 1.
     *
     * Pages with no linked entity are absent from the map — consumers
     * default with `?? null`.
     *
     * Bounded: caller-paginated IN-list (cards per_page ≤ 50); LIMIT
     * is belt-and-suspenders.
     *
     * @param list<int> $postIds
     * @return array<int, array{entity_type: string, entity_id: int}>
     *     Keyed by post_id; entity_type is 'validator'|'collection'.
     */
    public static function resolveEntitiesForPages(array $postIds): array
    {
        $ids = [];
        foreach ($postIds as $id) {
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
        $walletLinks = self::table();
        $validators  = ValidatorRepository::table();
        $collections = CollectionRepository::table();

        $out = [];

        $ph = implode(',', array_fill(0, count($idList), '%d'));
        /** @var list<object{post_id: int|numeric-string, entity_id: int|numeric-string}> $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT w.post_id, v.id AS entity_id
               FROM {$walletLinks} w
               INNER JOIN {$validators} v ON v.wallet_link_id = w.id
              WHERE w.post_id IN ({$ph})
              ORDER BY w.post_id ASC, w.is_primary DESC, w.created_at ASC
              LIMIT 500",
            ...$idList
        ));
        foreach ($rows as $row) {
            $postId = (int) $row->post_id;
            if ($postId > 0 && !isset($out[$postId])) {
                $out[$postId] = ['entity_type' => 'validator', 'entity_id' => (int) $row->entity_id];
            }
        }

        // Collection fallback ONLY for pages with no validator entity —
        // matches the single-page method's validator-over-collection
        // preference.
        $missing = [];
        foreach ($idList as $id) {
            if (!isset($out[$id])) {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            $phMissing = implode(',', array_fill(0, count($missing), '%d'));
            /** @var list<object{post_id: int|numeric-string, entity_id: int|numeric-string}> $rows */
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT w.post_id, c.id AS entity_id
                   FROM {$walletLinks} w
                   INNER JOIN {$collections} c ON c.wallet_link_id = w.id
                  WHERE w.post_id IN ({$phMissing})
                  ORDER BY w.post_id ASC, w.is_primary DESC, w.created_at ASC
                  LIMIT 500",
                ...$missing
            ));
            foreach ($rows as $row) {
                $postId = (int) $row->post_id;
                if ($postId > 0 && !isset($out[$postId])) {
                    $out[$postId] = ['entity_type' => 'collection', 'entity_id' => (int) $row->entity_id];
                }
            }
        }

        return $out;
    }

    /**
     * Resolve post_id from an entity row via wallet_link.
     * Works for both validators and collections.
     *
     * @param string $entityTable  Fully-qualified table name.
     * @param int    $entityId     Row ID in the entity table.
     */
    public static function getPostIdForEntity(string $entityTable, int $entityId): int
    {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT w.post_id
             FROM {$entityTable} e
             JOIN {$table} w ON w.id = e.wallet_link_id
             WHERE e.id = %d
             LIMIT 1",
            $entityId
        ));
    }

    public static function exists(int $userId, int $chainId, string $walletAddress): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(1) FROM {$table} WHERE user_id = %d AND chain_id = %d AND wallet_address = %s",
            $userId, $chainId, $walletAddress
        ));
    }

    /**
     * Check whether a wallet address on a chain is already linked to a different user.
     */
    public static function existsForOtherUser(int $userId, int $chainId, string $walletAddress): bool
    {
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(1) FROM {$table} WHERE user_id != %d AND chain_id = %d AND wallet_address = %s",
            $userId, $chainId, $walletAddress
        ));
    }

    /**
     * Resolve the user_id linked to a (chain, wallet) pair, or 0 when no
     * such link exists. Used by /auth/wallet-login to identify the
     * account a signed challenge belongs to.
     *
     * The (chain_id, wallet_address) pair is constrained to one user by
     * the application layer (walletLink/walletSignup reject when
     * existsForOtherUser fires), so any matching row is the answer.
     * LIMIT 1 keeps the query bounded per repository convention.
     */
    public static function findUserIdByAddress(int $chainId, string $walletAddress): int
    {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$table}
             WHERE chain_id = %d AND wallet_address = %s
             LIMIT 1",
            $chainId, $walletAddress
        ));
    }

    /**
     * Set the `helius_managed` flag on a single wallet link. Used when
     * the Helius webhook subscription's address list is mutated (PATCH
     * /v0/webhooks/:id) so the bookkeeping never drifts from the actual
     * remote state.
     *
     * Per Phase 1b spike: one shared webhook handles up to 100 000
     * addresses, so a per-wallet boolean flag is sufficient — no
     * separate subscriptions table is needed.
     */
    public static function markHeliusManaged(int $walletLinkId, bool $managed): bool
    {
        if ($walletLinkId <= 0) {
            return false;
        }

        global $wpdb;
        $updated = $wpdb->update(
            self::table(),
            ['helius_managed' => $managed ? 1 : 0],
            ['id' => $walletLinkId],
            ['%d'],
            ['%d']
        );

        return is_int($updated) && $updated >= 0;
    }

    /**
     * FAIL-SAFE: a failed read logs and returns []. Fine for a status count;
     * NEVER for building the Helius address list — see the OrThrow variant.
     *
     * @return list<array{id: int, wallet_address: string}>
     */
    public static function listForChainBySolanaSync(int $chainId, bool $heliusManaged): array
    {
        return self::readSolanaSync($chainId, $heliusManaged, false);
    }

    /** Row ceiling for one Solana-sync read (the Helius list holds at most 100 000). */
    private const SOLANA_SYNC_READ_LIMIT = 100000;

    /**
     * FAIL-CLOSED variant for HeliusSubscriptionManager::resyncFromWalletLinks().
     *
     * ⚠ F-64: the resync PUTs whatever this returns as the WHOLE shared
     * webhook address list. `$wpdb->get_results()` returns [] (never null)
     * when the query fails, so a DB fault read as "no Solana wallets" and the
     * twice-daily reconcile wiped every subscription. A read that did not run
     * must throw instead.
     *
     * @return list<array{id: int, wallet_address: string}>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function listForChainBySolanaSyncOrThrow(int $chainId, bool $heliusManaged): array
    {
        return self::readSolanaSync($chainId, $heliusManaged, true);
    }

    /**
     * How many wallet_links rows OTHER than `$excludeId` hold this exact
     * address on this chain. FAIL-CLOSED.
     *
     * Used before taking an address off the shared Helius webhook (F-64): two
     * users can link the same Solana address, and removing it for one would
     * stop events for the other.
     *
     * ⚠ EXACT MATCH, NOT LOWERCASED. Solana base58 addresses are
     * case-sensitive, so this cannot reuse findIdsByChainAddresses(), which
     * folds case.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function countOtherLinksForChainAddress(int $chainId, string $walletAddress, int $excludeId): int
    {
        if ($chainId <= 0 || $walletAddress === '') {
            return 0;
        }

        global $wpdb;
        $table = self::table();

        // runRead, not get_var: see GuardsReadFailures::runRead() for the
        // stale-`last_result` path that get_var() cannot see.
        $rows = self::runRead($wpdb->prepare(
            "SELECT COUNT(*) AS n
               FROM {$table}
              WHERE chain_id = %d
                AND BINARY wallet_address = %s
                AND id <> %d",
            $chainId,
            $walletAddress,
            max(0, $excludeId)
        ), 'countOtherLinksForChainAddress', true);

        return isset($rows[0]->n) ? (int) $rows[0]->n : 0;
    }

    /**
     * @return list<array{id: int, wallet_address: string}>
     * @throws RepositoryReadFailure when $failClosed and the read did not run
     */
    private static function readSolanaSync(int $chainId, bool $heliusManaged, bool $failClosed): array
    {
        if ($chainId <= 0) {
            return [];
        }

        global $wpdb;
        $table = self::table();

        // ⚠ runRead, not get_results: the resync PUTs this as the WHOLE
        // webhook address list, so a stale `last_result` from wpdb's silent
        // early-return path must never pass for this query's rows. See
        // GuardsReadFailures::runRead().
        /** @var list<object{id: string, wallet_address: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT id, wallet_address
               FROM {$table}
              WHERE chain_id = %d
                AND helius_managed = %d
              ORDER BY id ASC
              LIMIT %d",
            $chainId,
            $heliusManaged ? 1 : 0,
            self::SOLANA_SYNC_READ_LIMIT
        ), $failClosed ? 'listForChainBySolanaSyncOrThrow' : 'listForChainBySolanaSync', $failClosed);

        if (count($rows) >= self::SOLANA_SYNC_READ_LIMIT) {
            // A full page means the set may be larger than one read returns.
            \BCC\Core\Log\Logger::warning('[WalletRepository] Solana sync read hit its row limit; the set may be truncated', [
                'limit'          => self::SOLANA_SYNC_READ_LIMIT,
                'helius_managed' => $heliusManaged,
            ]);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'             => (int) $row->id,
                'wallet_address' => (string) $row->wallet_address,
            ];
        }
        return $out;
    }

    /**
     * Batched (chain, address) → wallet_link_id resolver. Returns map
     * keyed by lowercased address. Addresses with no link on this chain
     * are absent from the result. Used by the NftHoldingsIndexer batch
     * write path so per-event lookups are amortized into one query
     * per chunk of FIND_IDS_CHUNK addresses.
     *
     * The deduped list is looked up in chunks, never truncated: a batch with
     * more distinct addresses than one query takes still resolves every
     * linked address. If any chunk's read does not run the whole call throws
     * rather than hand back a partial map that looks complete.
     *
     * @param list<string> $addresses
     * @return array<string, int>  lowercased_address => wallet_link_id
     * @throws RepositoryReadFailure when a chunk's read did not run
     */
    public static function findIdsByChainAddresses(int $chainId, array $addresses): array
    {
        if ($chainId <= 0 || $addresses === []) {
            return [];
        }

        // Lowercase + dedupe.
        $clean = [];
        foreach ($addresses as $a) {
            if (!is_string($a) || $a === '') {
                continue;
            }
            $clean[strtolower($a)] = true;
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return [];
        }

        global $wpdb;
        $table  = self::table();
        $chunks = array_chunk($clean, self::FIND_IDS_CHUNK);

        if (count($chunks) > 1) {
            \BCC\Core\Log\Logger::warning('[WalletRepository] address lookup needed more than one chunk', [
                'addresses' => count($clean),
                'chunks'    => count($chunks),
            ]);
        }

        $out = [];
        foreach ($chunks as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $params       = array_merge([$chainId], $chunk);

            // runRead, not get_results: a failed chunk must throw, never read
            // as "none of these addresses is linked" (the indexer would count
            // the events skipped and advance past them).
            /** @var list<object{id: string, wallet_address: string}> $rows */
            $rows = self::runRead($wpdb->prepare(
                "SELECT id, wallet_address
                   FROM {$table}
                  WHERE chain_id = %d
                    AND wallet_address IN ({$placeholders})",
                $params
            ), 'findIdsByChainAddresses', true);

            foreach ($rows as $row) {
                $out[strtolower((string) $row->wallet_address)] = (int) $row->id;
            }
        }

        return $out;
    }
}
