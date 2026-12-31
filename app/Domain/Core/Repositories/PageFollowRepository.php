<?php
/**
 * Page Follow Repository
 *
 * `bcc_page_follows`: who watches which page. Every watch of a page is a row
 * here, whether or not the page has an owner, and a claim leaves the rows as
 * they are. Watching a page says nothing about the person who runs it:
 * following a member is a PeepSo follow, read by WatchingRepository.
 *
 * Architecture per §1: this repository owns the `bcc_page_follows` table.
 * Where a rule needs the page's owner, the owner's blocks or a watcher's
 * profile level, it joins those tables, so the rule and the row are read in
 * one statement.
 *
 * @package BCC\Trust\Core\Repositories
 * @since V1.6 (validator directory backfill, 2026-05-13)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\PeepSoFollowerRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Support\CountPrivacy;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type PageFollowRow object{
 *     id: numeric-string,
 *     user_id: numeric-string,
 *     page_id: numeric-string,
 *     card_kind: string,
 *     tier_at_watch: string|null,
 *     created_at: string
 * }
 */
final class PageFollowRepository
{
    use \BCC\Trust\Onchain\Repositories\GuardsReadFailures;
    /** Explicit column list — must match schema-page-follows.php. */
    private const COLUMNS = 'id, user_id, page_id, card_kind, tier_at_watch, created_at';

    /** How many rows one deletion for a member or a pair takes at most. */
    public const DELETE_BATCH = 200;

    private string $table;

    /** A read that did not run is logged once per process: a full sync asks for every page. */
    private static bool $unreadableCountLogged = false;

    public function __construct()
    {
        $this->table = TableRegistry::pageFollows();
    }

    /**
     * How many watchers a page shows, as SQL for a query over `wp_posts`
     * under the alias `$posts`. The one definition of that number:
     *
     *  - the page's rows in this table;
     *  - 0 when its owner hides their number of watchers. The card then
     *    leaves the number out
     *    ({@see \BCC\Trust\Core\Services\CardViewService::buildPageStats()}).
     *
     * No `%` in it, so it is safe inside prepare().
     */
    public static function watcherCountSql(string $posts): string
    {
        global $wpdb;
        if (preg_match('/\A[a-z_]+\z/', $posts) !== 1) {
            throw new \InvalidArgumentException('watcherCountSql() takes a table alias.');
        }

        $own    = TableRegistry::pageFollows();
        $hidden = 'bcc_privacy_' . CountPrivacy::FLAG_FOLLOWERS;
        $on     = "'" . implode("','", UserSyncRepository::LISTING_OPTOUT_TRUTHY) . "'";

        return "CASE
            WHEN {$posts}.post_author > 0
             AND EXISTS (SELECT 1 FROM {$wpdb->usermeta} bcc_h
                          WHERE bcc_h.user_id = {$posts}.post_author
                            AND bcc_h.meta_key = '{$hidden}'
                            AND bcc_h.meta_value IN ({$on})) THEN 0
            ELSE
                (SELECT COUNT(*) FROM {$own} bcc_w WHERE bcc_w.page_id = {$posts}.ID)
        END";
    }

    /** {@see watcherCountSql()} for one page; null when it could not be read. */
    public static function watcherCountOrUnknown(int $pageId): ?int
    {
        global $wpdb;

        $wpdb->last_error = '';
        $ran   = $wpdb->query((string) $wpdb->prepare(
            'SELECT ' . self::watcherCountSql('p') . " AS watchers FROM {$wpdb->posts} p WHERE p.ID = %d",
            $pageId
        ));
        $error = self::lastReadError();
        if ($ran === false || $error !== '') {
            if (!self::$unreadableCountLogged) {
                self::$unreadableCountLogged = true;
                \BCC\Core\Log\Logger::error('[bcc-trust] the watchers of a page could not be counted, the stored number stays', [
                    'db_error' => $error,
                ]);
            }

            return null;
        }
        $row = $wpdb->last_result[0] ?? null;

        return is_object($row) ? (int) ($row->watchers ?? 0) : null;
    }

    /**
     * Atomic insert-or-find via `INSERT … ON DUPLICATE KEY UPDATE
     * id = LAST_INSERT_ID(id)`. Always returns the row id.
     *
     * Returns `['id' => 0, 'inserted' => false]` on hard failure
     * (the WatchingService caller distinguishes "DB error" from
     * "already follows" by checking the rows_affected delta:
     * 1 = inserted, 2 = duplicate.
     */
    /** @return array{id: int, inserted: bool} */
    public function insertOrFind(int $userId, int $pageId, string $cardKind, ?string $tierAtWatch): array
    {
        if ($userId <= 0 || $pageId <= 0 || $cardKind === '') {
            return ['id' => 0, 'inserted' => false];
        }

        global $wpdb;

        // id = LAST_INSERT_ID(id) on duplicate makes $wpdb->insert_id
        // return the existing row's ID, giving us a single round-trip
        // atomic upsert. Same idiom WalletRepository uses.
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->table}
                (user_id, page_id, card_kind, tier_at_watch)
             VALUES (%d, %d, %s, %s)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            $userId,
            $pageId,
            $cardKind,
            $tierAtWatch
        ));

        if ($result === false) {
            return ['id' => 0, 'inserted' => false];
        }

        return [
            'id'       => (int) $wpdb->insert_id,
            // rows_affected: 1 = inserted, 2 = duplicate-update triggered.
            'inserted' => ((int) $wpdb->rows_affected === 1),
        ];
    }

    /**
     * Find a page-follow row by id. Used during unwatch to verify the
     * row belongs to the viewer before deleting.
     *
     * @phpstan-return PageFollowRow|null
     */
    public function findById(int $id): ?object
    {
        if ($id <= 0) {
            return null;
        }

        global $wpdb;

        /** @var PageFollowRow|null */
        return $wpdb->get_row($wpdb->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table} WHERE id = %d LIMIT 1",
            $id
        ));
    }

    /**
     * Page-follows belonging to one user, ordered newest-first.
     * Bounded by limit/offset; caller paginates. WatchingService puts these
     * rows and the member's PeepSo follows into one watchlist.
     *
     * @phpstan-return list<PageFollowRow>
     */
    public function findByUserId(int $userId, int $limit, int $offset, ?string $like = null): array
    {
        if ($userId <= 0) {
            return [];
        }
        global $wpdb;
        [$matchSql, $matchArgs] = $this->pageMatch($like);
        /** @var list<PageFollowRow>|null */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table}
              WHERE user_id = %d{$matchSql}
              ORDER BY created_at DESC, id DESC
              LIMIT %d OFFSET %d",
            $userId,
            ...[
                ...$matchArgs,
                // A PAGE size bound only (callers pass ≤ 50). F-255: there is
                // no cap on how many pages a member can watch; the watchlist
                // pages through every row with $offset.
                max(1, min($limit, 100)),
                max(0, $offset),
            ]
        ));

        return $rows ?: [];
    }

    /**
     * F-255: which of `$pageIds` the viewer is watching, as page id => page-follow id (the id
     * `DELETE /me/watching/:id?source=page` takes). One bounded IN() per
     * chunk; (user_id, page_id) is unique, so at most one row per page.
     *
     * Fail-closed like WatchingRepository::findActiveFollowIdsForFollowees:
     * a failed read (detected through last_error, runRead) is logged and
     * THROWS, so a card shows "could not tell" (null), never "not watching".
     *
     * @param list<int> $pageIds
     * @return array<int, int> page id => page-follow id
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when a read did not run
     */
    public function findIdsForUserPages(int $userId, array $pageIds): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        if ($userId <= 0 || $ids === []) {
            return [];
        }

        global $wpdb;

        $out = [];
        foreach (array_chunk(array_keys($ids), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            /** @var list<object{id: int|numeric-string, page_id: int|numeric-string}> $rows */
            $rows = self::runRead($wpdb->prepare(
                "SELECT id, page_id FROM {$this->table}
                  WHERE user_id = %d AND page_id IN ({$placeholders})
                  LIMIT %d",
                $userId,
                ...array_merge($chunk, [count($chunk)])
            ), __FUNCTION__, true);
            foreach ($rows as $row) {
                $out[(int) $row->page_id] = (int) $row->id;
            }
        }

        return $out;
    }

    /**
     * Count page-follows for one user. Cheap companion to
     * `findByUserId` used in pagination totals.
     */
    public function countByUserId(int $userId, ?string $like = null): int
    {
        if ($userId <= 0) {
            return 0;
        }
        global $wpdb;
        [$matchSql, $matchArgs] = $this->pageMatch($like);
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE user_id = %d{$matchSql}",
            $userId,
            ...$matchArgs
        ));
    }

    /**
     * Structure A row 14: the watchlist search on a watched page. It matches the page's title or slug when the page is PUBLISHED
     * and NOT SECRET; a secret page's title is never searched. `$like` is
     * bcc-core's UserMetaRepository::nameQueryLike(); NULL is no filter.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function pageMatch(?string $like): array
    {
        if ($like === null) {
            return ['', []];
        }

        global $wpdb;

        return [
            " AND EXISTS (SELECT 1 FROM {$wpdb->posts} AS bcc_pq"
            . " WHERE bcc_pq.ID = {$this->table}.page_id"
            . " AND bcc_pq.post_type = 'peepso-page' AND bcc_pq.post_status = 'publish'"
            . ' AND ' . \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('bcc_pq.ID')
            . ' AND (bcc_pq.post_title LIKE %s OR bcc_pq.post_name LIKE %s))',
            [$like, $like],
        ];
    }

    /**
     * The pages a member watches, newest watch first.
     *
     * @return list<int>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function findPageIdsForUser(int $userId, int $limit): array
    {
        if ($userId <= 0 || $limit <= 0) {
            return [];
        }

        global $wpdb;
        $rows = self::runRead($wpdb->prepare(
            "SELECT page_id FROM {$this->table}
              WHERE user_id = %d
              ORDER BY created_at DESC, id DESC
              LIMIT %d",
            $userId,
            $limit
        ), __FUNCTION__, true);

        return self::intColumn($rows, 'page_id');
    }

    /**
     * How many of a page's watchers this viewer may be shown.
     * The same rule as {@see findWatcherIds()}, so the number and the list
     * always agree.
     *
     * @param list<int>|null $viewerFriendIds
     * @param bool $enforceProfileVisibility false for a moderator, who sees every watcher
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function countWatchers(int $pageId, int $viewerId, ?array $viewerFriendIds, bool $enforceProfileVisibility): int
    {
        global $wpdb;
        [$join, $where, $args] = self::listedWatchers($viewerId, $viewerFriendIds, $enforceProfileVisibility);

        $rows = self::runRead($wpdb->prepare(
            "SELECT COUNT(*) AS n FROM {$this->table} bcc_w{$join}
              WHERE bcc_w.page_id = %d{$where}",
            $pageId,
            ...$args
        ), __FUNCTION__, true);

        return self::intColumn($rows, 'n')[0] ?? 0;
    }

    /**
     * A page's watchers, newest watch first, as far as this viewer may be
     * shown them: a member whose profile the viewer may not open is not named.
     *
     * @param list<int>|null $viewerFriendIds
     * @param bool $enforceProfileVisibility false for a moderator, who sees every watcher
     * @return list<int> user ids
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function findWatcherIds(
        int $pageId,
        int $limit,
        int $offset,
        int $viewerId,
        ?array $viewerFriendIds,
        bool $enforceProfileVisibility
    ): array {
        global $wpdb;
        [$join, $where, $args] = self::listedWatchers($viewerId, $viewerFriendIds, $enforceProfileVisibility);

        $rows = self::runRead($wpdb->prepare(
            "SELECT bcc_w.user_id FROM {$this->table} bcc_w{$join}
              WHERE bcc_w.page_id = %d{$where}
              ORDER BY bcc_w.created_at DESC, bcc_w.id DESC
              LIMIT %d OFFSET %d",
            $pageId,
            ...[...$args, max(1, $limit), max(0, $offset)]
        ), __FUNCTION__, true);

        return self::intColumn($rows, 'user_id');
    }

    /**
     * Who may be named in a list of members is bcc-core's rule, the one its
     * follower lists use.
     *
     * @param list<int>|null $viewerFriendIds
     * @return array{0: string, 1: string, 2: list<int>} [join, where, params]
     */
    private static function listedWatchers(int $viewerId, ?array $viewerFriendIds, bool $enforce): array
    {
        return $enforce
            ? PeepSoFollowerRepository::visibilityClause('bcc_w.user_id', $viewerId, $viewerFriendIds)
            : ['', '', []];
    }

    /**
     * The rows with which `$watcherId` watches pages that `$ownerId` runs,
     * as row id => page id.
     *
     * @return array<int, int>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function findRowsOnPagesOf(int $watcherId, int $ownerId): array
    {
        if ($watcherId <= 0 || $ownerId <= 0) {
            return [];
        }

        global $wpdb;

        return self::pagesByRow(self::runRead($wpdb->prepare(
            "SELECT bcc_w.id, bcc_w.page_id
               FROM {$this->table} bcc_w
               INNER JOIN {$wpdb->posts} bcc_p ON bcc_p.ID = bcc_w.page_id
              WHERE bcc_w.user_id = %d
                AND bcc_p.post_type = 'peepso-page' AND bcc_p.post_author = %d
              LIMIT %d",
            $watcherId,
            $ownerId,
            self::DELETE_BATCH
        ), __FUNCTION__, true));
    }

    /**
     * The next rows of a member, as row id => page id.
     *
     * @return array<int, int>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function findRowsOfMember(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;

        return self::pagesByRow(self::runRead($wpdb->prepare(
            "SELECT id, page_id FROM {$this->table} WHERE user_id = %d LIMIT %d",
            $userId,
            self::DELETE_BATCH
        ), __FUNCTION__, true));
    }

    /**
     * A page got this owner: nobody watches their own page, and a block
     * between two people ends a watch. Removes the owner's own row and the
     * rows of everyone in a block with them, in either direction.
     *
     * One statement, so it either happened or it didn't, and repeating it
     * changes nothing.
     *
     * @return int|false rows deleted, or false when the DELETE itself failed
     */
    public function deleteForNewOwner(int $pageId, int $ownerId): int|false
    {
        if ($pageId <= 0 || $ownerId <= 0) {
            return 0;
        }

        global $wpdb;
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table}
              WHERE page_id = %d
                AND (user_id = %d
                     OR user_id IN (SELECT blk_blocked_id FROM {$wpdb->prefix}peepso_blocks WHERE blk_user_id = %d)
                     OR user_id IN (SELECT blk_user_id FROM {$wpdb->prefix}peepso_blocks WHERE blk_blocked_id = %d))",
            $pageId,
            $ownerId,
            $ownerId,
            $ownerId
        ));

        return is_int($deleted) ? $deleted : false;
    }

    /**
     * @param list<object> $rows
     * @return list<int>
     */
    private static function intColumn(array $rows, string $column): array
    {
        return array_map(static fn (object $row): int => (int) (get_object_vars($row)[$column] ?? 0), $rows);
    }

    /**
     * @param list<object> $rows
     * @return array<int, int> row id => page id
     */
    private static function pagesByRow(array $rows): array
    {
        return array_combine(self::intColumn($rows, 'id'), self::intColumn($rows, 'page_id'));
    }

    /**
     * Delete by row id. Returns rows-deleted (0 or 1) or false on
     * DB error. Used by `WatchingService::unwatch`.
     *
     * @return int|false
     */
    public function deleteById(int $id): int|false
    {
        if ($id <= 0) {
            return false;
        }

        global $wpdb;

        return $wpdb->delete($this->table, ['id' => $id], ['%d']);
    }

    /**
     * Delete exactly the rows named: at most {@see self::DELETE_BATCH}, ids
     * the caller has just read.
     *
     * @param list<int> $ids
     * @return int|false rows deleted, or false when the DELETE itself failed
     */
    public function deleteByIds(array $ids): int|false
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = true;
            }
        }
        if ($clean === []) {
            return 0;
        }

        $list = array_slice(array_keys($clean), 0, self::DELETE_BATCH);

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($list), '%d'));
        $deleted      = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table} WHERE id IN ({$placeholders})",
            ...$list
        ));

        return is_int($deleted) ? $deleted : false;
    }
}
