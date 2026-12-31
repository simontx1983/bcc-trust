<?php

namespace BCC\Trust\Onchain\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\DB\DB;
use BCC\Core\PeepSo\PeepSo;
use BCC\Trust\Core\Security\TransactionManager;

/**
 * @phpstan-type TrustSignalMinimalRow object{
 *     id: string,
 *     meta: string|null
 * }
 *
 * @phpstan-type TrustSignalRow object{
 *     wallet_address: string,
 *     chain: string,
 *     role: string,
 *     contract_address: string|null,
 *     meta: string|null,
 *     last_synced: string|null
 * }
 */
class SignalRepository
{
    use GuardsReadFailures;

    /** @var string Explicit column list — must match schema (install_own_table). */
    private const COLUMNS = 'id, user_id, wallet_address, chain, wallet_age_days, first_tx_at,
                 tx_count, contract_count, score_contribution, raw_data, fetched_at,
                 role, contract_address, meta, last_synced';

    public static function table(): string
    {
        return DB::table('onchain_signals');
    }

    /**
     * Create this plugin's own table. No BCC Core dependency.
     */
    public static function install_own_table(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $table   = self::table();

        // score_contribution uses DECIMAL so arithmetic in SUM() and
        // comparison against BCC_ONCHAIN_MAX_TOTAL_BONUS is exact — FLOAT
        // lost precision past ~7 significant digits and caused 19.9999999
        // vs 20.0000001 inconsistencies at the cap boundary, which directly
        // affects trust-score correctness (fail-fast rule).
        //
        // NOTE: the trust_boost / fraud_reduction columns (and their index)
        // were removed 2026-07-07 with the dead role-based wallet boost.
        // Existing tables are cleaned by drop-onchain-role-boost-columns.php.
        $sql = "CREATE TABLE {$table} (
            id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id          BIGINT UNSIGNED NOT NULL,
            wallet_address   VARCHAR(255)    NOT NULL,
            chain            VARCHAR(20)     NOT NULL,
            wallet_age_days  INT UNSIGNED    NOT NULL DEFAULT 0,
            first_tx_at      DATETIME                 DEFAULT NULL,
            tx_count         INT UNSIGNED    NOT NULL DEFAULT 0,
            contract_count   INT UNSIGNED    NOT NULL DEFAULT 0,
            score_contribution DECIMAL(6,2)  NOT NULL DEFAULT 0,
            raw_data         LONGTEXT                 DEFAULT NULL,
            fetched_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            role             VARCHAR(20)     NOT NULL DEFAULT 'pending',
            contract_address VARCHAR(128)             DEFAULT NULL,
            meta             TEXT                     DEFAULT NULL,
            last_synced      DATETIME                 DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_wallet_chain (wallet_address(191), chain),
            INDEX idx_user (user_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        // Migration: add trust-engine columns to existing tables.
        // dbDelta handles adding new columns, but verify the role column
        // exists as a canary — if it doesn't, the ALTER failed silently.
        $has_role = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE table_schema = DATABASE() AND table_name = %s AND column_name = 'role'",
            $table
        ));
        if (!$has_role) {
            $wpdb->query("ALTER TABLE {$table}
                ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'pending' AFTER fetched_at,
                ADD COLUMN contract_address VARCHAR(128) DEFAULT NULL AFTER role,
                ADD COLUMN meta TEXT DEFAULT NULL AFTER contract_address,
                ADD COLUMN last_synced DATETIME DEFAULT NULL AFTER meta");
        }

        // Migrate existing FLOAT columns to DECIMAL on upgrade. dbDelta's
        // column-type comparison is unreliable, so run the MODIFY COLUMN
        // explicitly when we detect the old type.
        $score_type = $wpdb->get_var($wpdb->prepare(
            "SELECT DATA_TYPE FROM information_schema.COLUMNS
             WHERE table_schema = DATABASE() AND table_name = %s AND column_name = 'score_contribution'",
            $table
        ));
        if ($score_type !== null && strtolower((string) $score_type) === 'float') {
            $wpdb->query("ALTER TABLE {$table} MODIFY COLUMN score_contribution DECIMAL(6,2) NOT NULL DEFAULT 0");
        }
    }

    /**
     * A wallet's row exists only for the member who has that wallet now.
     *
     * The FROM of both INSERT ... SELECT writers below: the member's verified
     * link for this chain and address, any chain state. No link, no row.
     *
     * ⚠ The condition and the write are ONE statement on purpose. The data
     * comes from a provider call that takes seconds, and the wallet can be
     * removed, or linked by someone else, meanwhile. The SELECT holds a
     * shared lock on the link row until the write is done, so a removal is
     * either before this write, and nothing is written, or after it, and its
     * own clean-up finds the row. A separate look before the write leaves
     * that gap open.
     *
     * ⚠ LOCK IN SHARE MODE is what takes that lock. Production runs READ
     * COMMITTED, where the SELECT of an INSERT ... SELECT locks nothing by
     * itself (it does under REPEATABLE READ, MySQL's default). Not FOR SHARE:
     * MariaDB doesn't have it (see PageReadModelRepository).
     *
     * Placeholders: user id, address, chain slug.
     */
    private static function fromVerifiedLink(): string
    {
        return self::verifiedLink() . ' LOCK IN SHARE MODE';
    }

    /** The same condition without the lock. Placeholders: user id, address, chain slug. */
    private static function verifiedLink(): string
    {
        $links  = WalletRepository::table();
        $chains = ChainRepository::table();

        return "FROM {$links} l
             INNER JOIN {$chains} c ON c.id = l.chain_id
             WHERE l.user_id = %d AND l.wallet_address = %s AND c.slug = %s
               AND l.verified_at IS NOT NULL";
    }

    /** Whose row is this now? 0 when there is none. */
    private static function rowOwner(string $address, string $chain): int
    {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$table} WHERE wallet_address = %s AND chain = %s LIMIT 1",
            $address,
            $chain
        ));
    }

    /**
     * Store a wallet's signals for the member who has it linked and verified.
     * Without that link nothing is written ({@see fromVerifiedLink()}).
     *
     * `moved_from` is the member the row belonged to until now, or 0. The
     * caller recomputes that member's bonus: it just lost these points.
     *
     * @param array<string, mixed> $data
     * @return array{stored: bool, moved_from: int}
     */
    public static function upsert(array $data): array
    {
        // Range-validate numeric fields from blockchain APIs.
        // Corrupted/malicious API responses returning negative or astronomically
        // large values would corrupt onchain_bonus and downstream trust scores.
        $score = (float) ($data['score_contribution'] ?? 0);
        if ($score < 0 || $score > 100 || !is_finite($score)) {
            \BCC\Core\Log\Logger::warning('[Onchain] Invalid score_contribution rejected', [
                'wallet'  => $data['wallet_address'] ?? 'unknown',
                'chain'   => $data['chain'] ?? 'unknown',
                'value'   => $data['score_contribution'] ?? null,
                'clamped' => true,
            ]);
            $data['score_contribution'] = max(0, min(100, is_finite($score) ? $score : 0));
        }

        $data['tx_count']       = max(0, (int) ($data['tx_count'] ?? 0));
        $data['contract_count'] = max(0, (int) ($data['contract_count'] ?? 0));
        $data['wallet_age_days'] = max(0, (int) ($data['wallet_age_days'] ?? 0));

        global $wpdb;
        $table  = self::table();
        $userId = (int) $data['user_id'];

        $before = self::rowOwner((string) $data['wallet_address'], (string) $data['chain']);

        // VALUES() is deprecated in MySQL 8.0.20+ but MariaDB does not support
        // the replacement AS-alias syntax. Since WordPress supports both MySQL
        // and MariaDB, VALUES() remains the only portable option.
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table}
                (user_id, wallet_address, chain, wallet_age_days, first_tx_at, tx_count, contract_count, score_contribution, raw_data, fetched_at)
             SELECT %d, %s, %s, %d, %s, %d, %d, %f, %s, NOW()
             " . self::fromVerifiedLink() . "
             ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                wallet_age_days = VALUES(wallet_age_days),
                first_tx_at = VALUES(first_tx_at),
                tx_count = VALUES(tx_count),
                contract_count = VALUES(contract_count),
                score_contribution = VALUES(score_contribution),
                raw_data = VALUES(raw_data),
                fetched_at = NOW()",
            $userId,
            $data['wallet_address'],
            $data['chain'],
            $data['wallet_age_days'],
            $data['first_tx_at'] ?? null,
            $data['tx_count'],
            $data['contract_count'],
            $data['score_contribution'],
            isset($data['raw_data']) ? wp_json_encode($data['raw_data']) : null,
            $userId,
            $data['wallet_address'],
            $data['chain']
        ));
        // Snapshot last_error immediately — Logger::error below may internally
        // touch the DB (depending on log handler), which would clobber this
        // connection-global value before we interpolate it into the log line.
        $lastError = (string) $wpdb->last_error;

        if ($result === false) {
            \BCC\Core\Log\Logger::error('[Onchain] Upsert failed for ' . $data['wallet_address'] . ' on ' . $data['chain'] . ': ' . $lastError);
        }

        return self::writeResult($result, $before, $userId);
    }

    /**
     * @param int|bool $result what query() answered: affected rows, false on error
     * @return array{stored: bool, moved_from: int}
     */
    private static function writeResult(int|bool $result, int $before, int $userId): array
    {
        $stored = (int) $result > 0;

        return [
            'stored'     => $stored,
            'moved_from' => $stored && $before !== $userId ? $before : 0,
        ];
    }

    /**
     * Return this member's stored data if fetched within
     * BCC_ONCHAIN_CACHE_HOURS. A row left by a previous holder of the wallet
     * is not this member's, however fresh.
     *
     * @return array<string, mixed>|null
     */
    public static function get_cached(int $userId, string $address, string $chain): ?array
    {
        global $wpdb;
        $table   = self::table();
        $max_age = BCC_ONCHAIN_CACHE_HOURS;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
             WHERE wallet_address = %s AND chain = %s AND user_id = %d
               AND fetched_at > DATE_SUB(NOW(), INTERVAL %d HOUR)
             LIMIT 1",
            $address, $chain, $userId, $max_age
        ), ARRAY_A);

        return $row ?: null;
    }

    /**
     * Return this member's stored data regardless of age.
     *
     * @return array<string, mixed>|null
     */
    public static function get_permanent(int $userId, string $address, string $chain): ?array
    {
        global $wpdb;
        $table = self::table();

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
             WHERE wallet_address = %s AND chain = %s AND user_id = %d LIMIT 1",
            $address, $chain, $userId
        ), ARRAY_A);

        return $row ?: null;
    }

    /**
     * The points that count for a page: one row per wallet its owner has
     * linked and verified now.
     *
     * Both callers are bonus WRITERS (BonusService, BonusRetryService), which
     * SET onchain_bonus from the sum. So:
     *   - a row whose wallet is gone, or belongs to someone else now, does
     *     not count, also when cleaning it up failed;
     *   - the read is never cached: a cached list would bring such a row back;
     *   - it is FAIL-CLOSED (F-101): "could not read" must not be written as
     *     "no points". The writers retry later.
     *
     * The chain is joined in any state: a switched-off chain keeps its points.
     *
     * @return list<array<string, mixed>>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function get_for_page(int $page_id): array
    {
        return self::get_for_user((int) PeepSo::get_page_owner($page_id));
    }

    /**
     * One member's signal rows, only for wallets they have linked and proven.
     *
     * @return list<array<string, mixed>>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function get_for_user(int $user_id): array
    {
        if ($user_id <= 0) {
            return [];
        }

        global $wpdb;
        $table  = self::table();
        $links  = WalletRepository::table();
        $chains = ChainRepository::table();

        return array_map(
            static fn (object $row): array => (array) $row,
            self::runRead(
                (string) $wpdb->prepare(
                    "SELECT s.id, s.wallet_address, s.chain, s.score_contribution
                       FROM {$table} s
                       INNER JOIN {$chains} c ON c.slug = s.chain
                       INNER JOIN {$links} l
                               ON l.chain_id = c.id
                              AND l.wallet_address = s.wallet_address
                              AND l.user_id = s.user_id
                              AND l.verified_at IS NOT NULL
                      WHERE s.user_id = %d
                      ORDER BY s.score_contribution DESC
                      LIMIT 1000",
                    $user_id
                ),
                __FUNCTION__,
                true
            )
        );
    }

    /**
     * Delete one member's row for a wallet they removed.
     *
     * Limited to the member: the row belongs to whoever has the wallet NOW,
     * and by the time this runs that can be someone else.
     *
     * Callers inside a transaction MUST treat false as a hard failure and
     * roll back.
     *
     * @return int|false Rows deleted on success, false on query error.
     */
    public static function deleteByWallet(int $userId, string $walletAddress, string $chain)
    {
        global $wpdb;
        $table = self::table();

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE wallet_address = %s AND chain = %s AND user_id = %d",
            $walletAddress,
            $chain,
            $userId
        ));
        // Snapshot last_error immediately — any downstream log call could
        // issue another query that clobbers the connection-global field.
        $lastError = (string) $wpdb->last_error;

        if ($deleted === false) {
            \BCC\Core\Log\Logger::error('[Onchain] deleteByWallet failed', [
                'wallet'   => $walletAddress,
                'chain'    => $chain,
                'db_error' => $lastError,
            ]);
            return false;
        }

        return max(0, (int) $deleted);
    }

    /**
     * The ids of a member's points rows for one wallet, read before its link
     * is deleted. The clean-up afterwards knows the rows by these ids, so it
     * needs no address.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function idsForWalletOrThrow(int $userId, string $walletAddress, string $chain): array
    {
        global $wpdb;
        $table = self::table();

        $ids = [];
        foreach (self::runRead(
            (string) $wpdb->prepare(
                "SELECT id FROM {$table} WHERE user_id = %d AND wallet_address = %s AND chain = %s ORDER BY id ASC LIMIT 10",
                $userId,
                $walletAddress,
                $chain
            ),
            __FUNCTION__,
            true
        ) as $row) {
            $ids[] = (int) ($row->id ?? 0);
        }

        return $ids;
    }

    /**
     * Delete one points row of a member who no longer has its wallet. A row
     * of another member, and a row whose wallet this member has (again), stay.
     *
     * One short transaction of its own, in this order:
     *   1. lock the row and read whose it is and which wallet it is for: it
     *      keeps its id when the wallet moves to someone else;
     *   2. look for the link with a PLAIN read, the transaction's first one,
     *      so no older snapshot answers. Not a locking read: the writers
     *      ({@see fromVerifiedLink()}) lock the link first and the row
     *      second, and two opposite orders can block each other;
     *   3. delete, with the same conditions once more.
     * A wallet added again before step 1 is seen in step 2. One added after
     * it has to wait for this row and writes its own afterwards.
     *
     * @throws \Throwable whenever a step did not run; nothing is deleted then
     */
    public static function deleteUnlinkedRow(int $id, int $userId): void
    {
        if (TransactionManager::isInRunTransaction()) {
            throw new \LogicException(__METHOD__ . '() needs a transaction of its own');
        }

        TransactionManager::run(static function () use ($id, $userId): bool {
            $row = self::unlinkedRow($id, $userId, true);
            if ($row === null) {
                return true;
            }

            global $wpdb;
            $table = self::table();
            $done  = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE id = %d AND user_id = %d
                    AND NOT EXISTS (SELECT 1 " . self::verifiedLink() . ')',
                $id,
                $userId,
                $userId,
                $row['wallet_address'],
                $row['chain']
            ));
            if ($done === false) {
                throw new \RuntimeException('points row not deleted: ' . $wpdb->last_error);
            }

            return true;
        });
    }

    /**
     * Is this still the member's row, for a wallet they don't have?
     *
     * @throws RepositoryReadFailure
     */
    public static function unlinkedRowLeftOrThrow(int $id, int $userId): bool
    {
        return self::unlinkedRow($id, $userId, false) !== null;
    }

    /**
     * @return array{wallet_address: string, chain: string}|null null when the
     *         row is gone, is another member's, or has its link
     * @throws RepositoryReadFailure
     */
    private static function unlinkedRow(int $id, int $userId, bool $lock): ?array
    {
        global $wpdb;
        $table = self::table();

        $row = self::runReadRow(
            (string) $wpdb->prepare(
                "SELECT user_id, wallet_address, chain FROM {$table} WHERE id = %d" . ($lock ? ' FOR UPDATE' : ''),
                $id
            ),
            __FUNCTION__,
            true
        );
        if ($row === null || (int) ($row->user_id ?? 0) !== $userId) {
            return null;
        }

        $wallet = ['wallet_address' => (string) ($row->wallet_address ?? ''), 'chain' => (string) ($row->chain ?? '')];
        $linked = self::runReadRow(
            (string) $wpdb->prepare(
                'SELECT l.id ' . self::verifiedLink() . ' LIMIT 1',
                $userId,
                $wallet['wallet_address'],
                $wallet['chain']
            ),
            __FUNCTION__,
            true
        );

        return $linked === null ? $wallet : null;
    }

    // ── Trust-signal write/read methods ─────────────────────────────────
    // These methods mirror the former WalletSignalRepository interface.
    // Trust-engine calls these via the WalletSignalWriteInterface contract.

    /**
     * Upsert the role + presence row for a wallet signal.
     *
     * If a row already exists for (wallet_address, chain), updates the role
     * columns. Otherwise inserts a minimal row so the wallet is visible to
     * presence checks (e.g. the read-model hasWallet flag). The role-based
     * trust_boost / fraud_reduction columns were removed 2026-07-07.
     *
     * Written only while the member has this wallet linked and verified
     * ({@see fromVerifiedLink()}). A row that belonged to someone else moves
     * to this member with its points; `moved_from` names that member, so the
     * caller can recompute both.
     *
     * @param array<string, mixed> $extra
     * @return array{stored: bool, moved_from: int}
     */
    public static function upsertTrustSignal(
        int    $userId,
        string $chain,
        string $walletAddress,
        string $role,
        string $contractAddress = '',
        array  $extra = []
    ): array {
        global $wpdb;
        $table = self::table();

        $meta = wp_json_encode(array_merge($extra, [
            'verified_at' => current_time('mysql', true),
        ]));

        $before = self::rowOwner($walletAddress, $chain);

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table}
                (user_id, wallet_address, chain, role, contract_address, meta, last_synced, fetched_at)
             SELECT %d, %s, %s, %s, %s, %s, %s, NOW()
             " . self::fromVerifiedLink() . "
             ON DUPLICATE KEY UPDATE
               user_id          = VALUES(user_id),
               role             = VALUES(role),
               contract_address = VALUES(contract_address),
               meta             = VALUES(meta),
               last_synced      = VALUES(last_synced)",
            $userId,
            $walletAddress,
            $chain,
            $role,
            $contractAddress ?: null,
            $meta,
            current_time('mysql', true),
            $userId,
            $walletAddress,
            $chain
        ));

        return self::writeResult($result, $before, $userId);
    }

    /**
     * Save NFT collection metadata for a wallet.
     *
     * @param list<array<string, mixed>> $collections
     */
    public static function saveCollections(
        int    $userId,
        string $chain,
        string $walletAddress,
        array  $collections
    ): void {
        global $wpdb;
        $table = self::table();

        /** @var TrustSignalMinimalRow|null $existing */
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, meta FROM {$table}
             WHERE wallet_address = %s AND chain = %s LIMIT 1",
            $walletAddress,
            $chain
        ));

        if (!$existing) {
            return;
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($existing->meta ?: '{}', true) ?: [];
        $decoded['nft_collections'] = $collections;
        $decoded['nft_updated_at']  = current_time('mysql', true);

        $wpdb->update(
            $table,
            [
                'meta'        => wp_json_encode($decoded),
                'last_synced' => current_time('mysql', true),
            ],
            ['id' => (int) $existing->id]
        );
    }

    /**
     * Get trust-signal row for a single chain+wallet, with decoded meta.
     *
     * The returned stdClass carries every column from TrustSignalRow plus two
     * decoration props populated from the JSON `meta` blob:
     *   ->nft_collections  list<array<array-key, mixed>>
     *   ->wallet_role      string
     *
     * ⚠️ CONSUMER CONTRACT — BOTH decoration props are sourced from a JSON blob
     * that this repository does NOT fully validate. Treat them as UNTRUSTED input
     * and re-validate at every point where they drive logic:
     *
     *   • `wallet_role` may not be in the expected enum {pending, none, operator,
     *     creator, holder, validator}. Callers performing authorization or trust
     *     bonus math MUST check the value against an explicit allow-list before
     *     branching on it. Do not use it as a key into a trust-weight table
     *     without a default-deny fallback.
     *
     *   • `nft_collections` is a list of arrays with arbitrary keys — the shape
     *     of each element is NOT validated. Accessing `$entry['contract_address']`
     *     without an `isset` check can produce nulls that silently corrupt
     *     downstream score aggregation.
     *
     * This is the plugin's primary future failure vector because it crosses
     * domain boundaries (bcc-trust's Core consumes it) and bypasses static
     * guarantees. A shared cross-domain DTO is the proper fix — see the note
     * on decorateTrustSignal() for the migration direction.
     */
    public static function getTrustSignalForUserChain(int $userId, string $chain): ?\stdClass
    {
        global $wpdb;
        $table = self::table();

        /** @var TrustSignalRow|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT wallet_address, chain, role,
                    contract_address, meta, last_synced
             FROM {$table}
             WHERE user_id = %d AND chain = %s
             LIMIT 1",
            $userId,
            $chain
        ));

        if (!$row) {
            return null;
        }

        return self::decorateTrustSignal($row);
    }

    /**
     * Get all trust-signal rows for a user, keyed by chain name: only rows of
     * wallets the member has linked and verified now, on any chain state. The
     * page read model's has-wallet flag is made from this.
     *
     * Each returned stdClass has the same decoration contract as
     * getTrustSignalForUserChain() — including the ⚠️ UNTRUSTED / re-validate
     * requirement on `wallet_role` and `nft_collections`.
     *
     * @return array<string, \stdClass>
     */
    public static function getAllTrustSignalsForUser(int $userId): array
    {
        global $wpdb;
        $table  = self::table();
        $links  = WalletRepository::table();
        $chains = ChainRepository::table();

        /** @var list<TrustSignalRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.wallet_address, s.chain, s.role,
                    s.contract_address, s.meta, s.last_synced
             FROM {$table} s
             INNER JOIN {$chains} c ON c.slug = s.chain
             INNER JOIN {$links} l
                     ON l.chain_id = c.id
                    AND l.wallet_address = s.wallet_address
                    AND l.user_id = s.user_id
                    AND l.verified_at IS NOT NULL
             WHERE s.user_id = %d AND s.role != 'pending'",
            $userId
        ));

        if (!is_array($rows)) {
            return [];
        }

        $signals = [];
        foreach ($rows as $row) {
            $decorated            = self::decorateTrustSignal($row);
            $signals[$row->chain] = $decorated;
        }

        return $signals;
    }

    /**
     * Decorate a trust-signal row with parsed meta fields (nft_collections, wallet_role).
     * Builds a fresh stdClass so callers receive every SQL column plus the two
     * decoration props.
     *
     * ARCHITECTURAL NOTE (tracked debt): this is the plugin's weakest type boundary.
     * The returned stdClass shape is implicit — PHPStan cannot statically verify
     * that `nft_collections` / `wallet_role` are present, and external consumers
     * (currently bcc-trust's Core via WalletSignalWriteInterface) read both.
     * A shared cross-domain DTO (e.g. \BCC\Core\DTO\TrustSignalDTO) should replace
     * this pattern once the same problem is solved for TrendingDataInterface —
     * the shape is genuinely identical there. Until then, any consumer that
     * reads `wallet_role` outside the enum {pending, none, operator, creator,
     * holder, …} must treat it defensively.
     *
     * @param TrustSignalRow $row
     */
    private static function decorateTrustSignal(object $row): \stdClass
    {
        // Guard rail: the SQL shape declared TrustSignalRow as always having these
        // columns. If a future schema change drops one, (array)$row would produce
        // an array without the key, which array_merge silently covers with the
        // merged defaults — masking the drift. Fail fast instead of producing
        // corrupted trust data.
        $rowArr = (array) $row;
        foreach (['wallet_address', 'chain', 'role', 'meta'] as $required) {
            if (!array_key_exists($required, $rowArr)) {
                throw new \LogicException(
                    "SignalRepository::decorateTrustSignal: required column '{$required}' missing from row — schema drift?"
                );
            }
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($row->meta ?: '{}', true) ?: [];

        $rawCollections = $decoded['nft_collections'] ?? [];
        $nftCollections = [];
        if (is_array($rawCollections)) {
            $total = count($rawCollections);
            foreach ($rawCollections as $collection) {
                if (is_array($collection)) {
                    $nftCollections[] = $collection;
                }
            }
            $dropped = $total - count($nftCollections);
            if ($dropped > 0) {
                self::reportCollectionDropsOnce($row->wallet_address, $row->chain, $total, count($nftCollections));
            }
        }

        $rawRole    = $decoded['role'] ?? $row->role;
        $walletRole = is_string($rawRole) ? $rawRole : $row->role;

        return (object) array_merge($rowArr, [
            'nft_collections' => $nftCollections,
            'wallet_role'     => $walletRole,
        ]);
    }

    /**
     * Rate-limited reporter for malformed nft_collections drops.
     *
     * A single bad meta blob typically contains multiple malformed entries, and a
     * hot trust-score path will decode the same row on every request. Without
     * dedup we'd emit one log line per bad entry per request — easily hundreds of
     * lines per minute per corrupted wallet. Throttle to one log line per
     * (wallet, chain) per 15 minutes; the `kept`/`total` counts in the payload
     * still reveal the scale of the drop.
     */
    private static function reportCollectionDropsOnce(
        string $walletAddress,
        string $chain,
        int $total,
        int $kept
    ): void {
        if (!class_exists('\\BCC\\Core\\Log\\Logger')) {
            return;
        }

        // md5 keeps the transient key short and free of address-format edge cases
        // (cosmos addresses can exceed the safe transient-key length on some hosts).
        $dedupKey = 'bcc_sig_drop_' . md5($chain . '|' . strtolower($walletAddress));
        if (get_transient($dedupKey) !== false) {
            return;
        }
        set_transient($dedupKey, 1, 15 * MINUTE_IN_SECONDS);

        \BCC\Core\Log\Logger::warning('[SignalRepository] dropped malformed nft_collections entries', [
            'wallet' => $walletAddress,
            'chain'  => $chain,
            'total'  => $total,
            'kept'   => $kept,
        ]);
    }

    /**
     * Set the role of ALL of a member's wallets on a chain to 'none'.
     *
     * Not called: a removed wallet's row is deleted ({@see deleteByWallet()}).
     * bcc-core's WalletSignalWriteInterface still requires it.
     */
    public static function disconnectTrustSignal(int $userId, string $chain): void
    {
        global $wpdb;
        $table = self::table();

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET role = 'none',
                 last_synced = %s
             WHERE user_id = %d AND chain = %s",
            current_time('mysql', true),
            $userId,
            $chain
        ));
    }

    /**
     * Delete all signal rows for a user (full account cleanup).
     */
    public static function deleteForUser(int $userId): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->delete($table, ['user_id' => $userId], ['%d']);
    }
}
