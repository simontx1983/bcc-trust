<?php
/**
 * Watch Meta Repository
 *
 * CRUD for the bcc_watch_meta table — sidecar metadata for PeepSo
 * follows that represent BCC card watches (per §C2 of the V1 plan).
 *
 * Scope: this repository owns the bcc_watch_meta table only. Queries
 * that JOIN with peepso_follower (e.g., the watchlist list endpoint)
 * belong in a Service that composes this Repository with the PeepSo
 * follow store — never inline here. The one exception is
 * {@see WatchMetaRepository::deleteForMember()}.
 *
 * Uniqueness: follow_id is PK, so 1:1 with peepso_follower rows.
 *
 * @package BCC\Trust\Core\Repositories
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type WatchMetaRow object{
 *     follow_id: numeric-string,
 *     tier_at_watch: string|null,
 *     batch_id: string|null,
 *     watched_at: string
 * }
 */
class WatchMetaRepository
{
    use GuardsReadFailures;

    /** Explicit projection of the columns consumed by this repository. */
    private const COLUMNS = 'follow_id, tier_at_watch, batch_id, watched_at';

    private string $table;

    public function __construct()
    {
        $this->table = TableRegistry::watchMeta();
    }

    /**
     * Find a single watch-meta row by its parent follow_id.
     *
     * Used by the watch endpoint for the §already_watching idempotency
     * check before deciding whether to insert.
     *
     * @phpstan-return WatchMetaRow|null
     */
    public function find(int $followId): ?object
    {
        global $wpdb;

        /** @var WatchMetaRow|null */
        return $wpdb->get_row($wpdb->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table} WHERE follow_id = %d LIMIT 1",
            $followId
        ));
    }

    /**
     * Insert a watch-meta row. Returns true on success, false if the row
     * already exists (PK collision) or on DB error.
     *
     * tier_at_watch is the reputation_tier at the moment of watch (preserves
     * historical narrative even when the entity's current tier changes).
     * batch_id is null on first insert and assigned later by the
     * BatchAggregatorService when the batch closes (per §C3).
     */
    public function insert(int $followId, ?string $tierAtWatch, ?string $batchId): bool
    {
        global $wpdb;

        $result = $wpdb->insert($this->table, [
            'follow_id'     => $followId,
            'tier_at_watch' => $tierAtWatch,
            'batch_id'      => $batchId,
            'watched_at'    => current_time('mysql', true),
        ], ['%d', '%s', '%s', '%s']);

        return $result !== false;
    }

    /**
     * Delete a watch-meta row by follow_id. Called from the PeepSo
     * unfollow handler so the meta doesn't outlive its parent follow.
     *
     * Note (§C3): unfollowing does NOT modify any prior batch feed
     * post — that's a frozen historical record, not a live mirror.
     *
     * @return int|false Rows deleted (0 or 1), or false on DB error.
     */
    public function delete(int $followId): int|false
    {
        global $wpdb;

        return $wpdb->delete($this->table, [
            'follow_id' => $followId,
        ], ['%d']);
    }

    /**
     * Delete up to $limit rows of the follows a member made or got, for the
     * deletion of their account.
     *
     * The one place here that reads PeepSo's follower table: nothing else
     * says whose row it is. So it has to run before those rows go.
     *
     * @return int follows found (fewer than $limit: none are left)
     * @throws RepositoryReadFailure when a statement did not run
     */
    public function deleteForMember(int $userId, int $limit): int
    {
        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';

        $rows = self::runRead((string) $wpdb->prepare(
            "(SELECT f.uf_id FROM {$follows} f JOIN {$this->table} m ON m.follow_id = f.uf_id
               WHERE f.uf_active_user_id = %d LIMIT %d)
             UNION
             (SELECT f.uf_id FROM {$follows} f JOIN {$this->table} m ON m.follow_id = f.uf_id
               WHERE f.uf_passive_user_id = %d LIMIT %d)
             LIMIT %d",
            $userId,
            $limit,
            $userId,
            $limit,
            $limit
        ), __FUNCTION__, true);
        if ($rows === []) {
            return 0;
        }

        $ids = implode(',', array_map(static fn (object $row): int => (int) ($row->uf_id ?? 0), $rows));
        if ($wpdb->query("DELETE FROM {$this->table} WHERE follow_id IN ({$ids})") === false) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, self::lastReadError());
        }

        return count($rows);
    }

    /**
     * Delete up to $limit rows whose batch id begins like this, through
     * idx_batch_id.
     *
     * @return int|null rows deleted (fewer than $limit: none are left), or
     *                  null when the statement did not run
     */
    public function deleteByBatchPrefix(string $prefix, int $limit): ?int
    {
        if ($prefix === '') {
            return 0;
        }
        global $wpdb;
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table} WHERE batch_id LIKE %s LIMIT %d",
            $wpdb->esc_like($prefix) . '%',
            $limit
        ));

        return is_int($deleted) ? $deleted : null;
    }

    /**
     * Bulk-stamp a set of follow_ids with a fresh batch_id. Used by
     * the §C3 close path to atomically close a batch in one query.
     *
     * Idempotency rule: the WHERE clause includes `batch_id IS NULL`
     * so a concurrent close attempt for the same user sees zero rows
     * to stamp and exits. Callers MUST treat a return of 0 as "race
     * lost — another worker already closed this batch" and skip the
     * subsequent feed/event emission.
     *
     * @param list<int> $followIds
     * @return int Rows actually stamped (0 when the race was lost).
     */
    public function stampBatch(array $followIds, string $batchId): int
    {
        if ($followIds === [] || $batchId === '') {
            return 0;
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($followIds), '%d'));

        $args = $followIds;
        array_unshift($args, $batchId);

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table}
                SET batch_id = %s
              WHERE follow_id IN ({$placeholders})
                AND batch_id IS NULL",
            ...$args
        ));
    }
}
