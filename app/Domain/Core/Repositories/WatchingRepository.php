<?php
/**
 * Watching Repository — read-only projection of PeepSo follows
 * enriched with bcc_watch_meta sidecar metadata.
 *
 * Per §C2: the watchlist is a UI-layer projection of PeepSo follows,
 * NOT a separate relationship graph. This repository owns the
 * cross-table read that JOINs:
 *   - {prefix}peepso_user_followers (PeepSo, source of truth for follows)
 *   - {prefix}bcc_watch_meta        (BCC sidecar metadata; LEFT JOIN)
 *   - {prefix}users                 (handle / user_login fallback)
 *   - {prefix}usermeta              (bcc_handle resolution)
 *
 * Why a dedicated repository (not on WatchMetaRepository): WatchMeta's
 * scope is the bcc_watch_meta table only. The watch read crosses
 * three other tables; putting it elsewhere would either violate
 * WatchMeta's documented scope or scatter $wpdb across services
 * (forbidden by §L6 "Repository-only DB access").
 *
 * Read-only. No writes — watch/unwatch are mutations and route through
 * WatchMetaRepository directly.
 *
 * @package BCC\Trust\Core\Repositories
 * @since V1 (2026-04, Watching Phase 1)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type WatchingItemRow object{
 *     follow_id: int|numeric-string,
 *     card_user_id: int|numeric-string,
 *     user_login: string,
 *     card_handle: string|null,
 *     tier_at_watch: string|null,
 *     batch_id: string|null,
 *     watched_at: string|null
 * }
 */
final class WatchingRepository
{
    use GuardsReadFailures;

    /**
     * Active-follow predicate for peepso_user_followers per the
     * existing PeepSoFollowerRepository convention.
     */
    private const ACTIVE_FOLLOW = 'uf_follow = 1';

    /**
     * Hard cap defending against pathological page_size requests
     * even after route-arg validation. Matches WatchingService::MAX_PAGE_SIZE
     * — the cap is enforced at three layers (route arg, service, repo)
     * so a misconfigured caller never leaks the unbounded query.
     */
    private const MAX_PAGE_SIZE = 50;

    /**
     * The watchlist for a viewer — paginated, most-recent-watch first
     * (follow ordinal break-tie when watch_meta absent).
     *
     * @return list<WatchingItemRow>
     */
    public function findItemsForUser(int $userId, int $offset, int $limit, ?string $like = null): array
    {
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(self::MAX_PAGE_SIZE, $limit));
        $offset = max(0, $offset);

        global $wpdb;
        $follows   = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();
        $users     = $wpdb->users;
        $usermeta  = $wpdb->usermeta;

        [$matchSql, $matchArgs] = self::nameMatch($like);

        $sql = $wpdb->prepare(
            "SELECT
                uf.uf_id              AS follow_id,
                uf.uf_passive_user_id AS card_user_id,
                u.user_login          AS user_login,
                handle.meta_value     AS card_handle,
                pm.tier_at_watch      AS tier_at_watch,
                pm.batch_id           AS batch_id,
                pm.watched_at         AS watched_at
            FROM {$follows} uf
            INNER JOIN {$users} u
                ON u.ID = uf.uf_passive_user_id
            LEFT JOIN {$watchMeta} pm
                ON pm.follow_id = uf.uf_id
            LEFT JOIN {$usermeta} handle
                ON handle.user_id = uf.uf_passive_user_id
               AND handle.meta_key = 'bcc_handle'
            WHERE uf.uf_active_user_id = %d
              AND " . self::ACTIVE_FOLLOW . $matchSql . "
            ORDER BY pm.watched_at DESC, uf.uf_id DESC
            LIMIT %d OFFSET %d",
            $userId,
            ...[...$matchArgs, $limit, $offset]
        );
        // ────────────────────────────────────────────────────────────
        //  Sort tiebreaker (LOCKED — never remove uf.uf_id DESC):
        //  prevents pagination jitter when multiple items share a
        //  watched_at value. Two cases that hit this in practice:
        //    1. Legacy follows (no bcc_watch_meta row) — pm.watched_at
        //       is NULL for all of them, so they collide on the primary
        //       sort key.
        //    2. Phase 3 batches — every member of a batch shares the
        //       batch's watched_at boundary timestamp.
        //  Without the uf_id tiebreaker, MySQL is free to return
        //  these rows in different orders across requests, breaking
        //  offset pagination (some items shown twice, others missed).
        // ────────────────────────────────────────────────────────────

        /** @var list<WatchingItemRow>|null $rows */
        $rows = $wpdb->get_results($sql);
        return $rows ?: [];
    }

    /**
     * Single-item lookup using the same JOIN as findItemsForUser, scoped
     * to a specific follow_id and ownership-checked against the viewer.
     *
     * Used by the watch/unwatch mutation handlers to return the canonical
     * watch-item shape immediately after a successful write — same
     * shape as GET /me/watching, no separate hydration path.
     *
     * Returns null when:
     *   - the follow_id doesn't exist
     *   - the follow_id belongs to a different user (ownership-fail)
     *   - the follow has been flipped to uf_follow=0 (no longer in watchlist)
     *
     * @phpstan-return WatchingItemRow|null
     */
    public function findItemByFollowId(int $userId, int $followId): ?object
    {
        if ($userId <= 0 || $followId <= 0) {
            return null;
        }

        global $wpdb;
        $follows   = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();
        $users     = $wpdb->users;
        $usermeta  = $wpdb->usermeta;

        $sql = $wpdb->prepare(
            "SELECT
                uf.uf_id              AS follow_id,
                uf.uf_passive_user_id AS card_user_id,
                u.user_login          AS user_login,
                handle.meta_value     AS card_handle,
                pm.tier_at_watch      AS tier_at_watch,
                pm.batch_id           AS batch_id,
                pm.watched_at         AS watched_at
            FROM {$follows} uf
            INNER JOIN {$users} u
                ON u.ID = uf.uf_passive_user_id
            LEFT JOIN {$watchMeta} pm
                ON pm.follow_id = uf.uf_id
            LEFT JOIN {$usermeta} handle
                ON handle.user_id = uf.uf_passive_user_id
               AND handle.meta_key = 'bcc_handle'
            WHERE uf.uf_id = %d
              AND uf.uf_active_user_id = %d
              AND " . self::ACTIVE_FOLLOW . "
            LIMIT 1",
            $followId,
            $userId
        );

        /** @phpstan-var WatchingItemRow|null $row */
        $row = $wpdb->get_row($sql);
        return $row ?: null;
    }

    /**
     * The uf_id of the $activeUserId → $passiveUserId follow row (active or
     * not), or 0 when there is none. F-29: a block severs follows in both
     * directions, and the bcc_watch_meta sidecar is keyed by this id.
     * Bounded by the unique (active, passive) pair.
     *
     * Fail-closed: a failed read THROWS (logged by runRead()) instead of
     * reading as 0, which would make the caller skip that direction as
     * "no follow" and leave it in place with nothing in the logs.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function findFollowIdForPair(int $activeUserId, int $passiveUserId): int
    {
        if ($activeUserId <= 0 || $passiveUserId <= 0) {
            return 0;
        }

        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';

        $rows = self::runRead($wpdb->prepare(
            "SELECT uf_id FROM {$follows}
              WHERE uf_active_user_id = %d AND uf_passive_user_id = %d
              LIMIT 1",
            $activeUserId,
            $passiveUserId
        ), __FUNCTION__, true);

        return isset($rows[0]->uf_id) ? (int) $rows[0]->uf_id : 0;
    }

    /**
     * Look up the passive_user_id (followee) for a follow row owned
     * by $userId. Used by the unwatch handler to get the followee
     * before the PeepSo unfollow call.
     *
     * Returns 0 when the row doesn't exist or isn't owned by $userId.
     */
    public function getFolloweeForOwner(int $userId, int $followId): int
    {
        if ($userId <= 0 || $followId <= 0) {
            return 0;
        }

        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT uf_passive_user_id FROM {$follows}
              WHERE uf_id = %d AND uf_active_user_id = %d
              LIMIT 1",
            $followId,
            $userId
        ));
    }

    /**
     * Open watch_meta rows for a user (batch_id IS NULL). Used by the
     * §C3 batch aggregator to find members of the user's currently-open
     * batch + their watched_at timestamps.
     *
     * Joins peepso_user_followers to scope by uf_active_user_id (the
     * watch_meta table doesn't carry user_id directly per §C2 — it's
     * sidecar metadata keyed by the PeepSo follow's uf_id).
     *
     * @return list<object{follow_id: int|numeric-string, watched_at: string}>
     */
    public function findOpenWatchMetaForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;
        $follows   = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();

        /** @var list<object{follow_id: int|numeric-string, watched_at: string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.follow_id, pm.watched_at
               FROM {$watchMeta} pm
               INNER JOIN {$follows} uf ON uf.uf_id = pm.follow_id
              WHERE uf.uf_active_user_id = %d
                AND pm.batch_id IS NULL
              ORDER BY pm.watched_at ASC, pm.follow_id ASC
              LIMIT 500",
            $userId
        ));
        return $rows ?: [];
    }

    /**
     * User IDs with open batches whose most-recent watched_at is at or
     * before the cutoff — i.e., batches that have been quiet long
     * enough to close (per §C3 10-minute inactivity window).
     *
     * The sweep handler iterates this list and calls closeForUser()
     * per user. Bounded by LIMIT to keep the query cheap and the
     * per-tick work bounded under load.
     *
     * @return list<int>
     */
    public function findUsersWithExpiredOpenBatches(string $cutoffMysqlDatetime, int $limit): array
    {
        $limit = max(1, min(500, $limit));

        global $wpdb;
        $follows   = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();

        /** @var list<object{user_id: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT uf.uf_active_user_id AS user_id
               FROM {$watchMeta} pm
               INNER JOIN {$follows} uf ON uf.uf_id = pm.follow_id
              WHERE pm.batch_id IS NULL
              GROUP BY uf.uf_active_user_id
             HAVING MAX(pm.watched_at) <= %s
              LIMIT %d",
            $cutoffMysqlDatetime,
            $limit
        ));

        $ids = [];
        foreach ($rows ?: [] as $row) {
            $ids[] = (int) $row->user_id;
        }
        return $ids;
    }

    /**
     * Bulk reverse-lookup: given a set of user_ids (followed users),
     * resolve each to its peepso-page (if any) so the watchlist can
     * surface validator / project / creator card_kinds with real
     * post_name slugs in URLs.
     *
     * Returns EVERY candidate page per user, best first, keyed by user_id.
     * Users with no peepso-page are absent from the map (caller falls back
     * to 'member' kind).
     *
     * ⚠ The caller picks, not this method: the first candidate the VIEWER
     * may see wins (WatchingService::pageInfoVisibleTo, PageAccess). A
     * SECRET page the viewer is not in is skipped, so the next candidate,
     * or none, takes its place, exactly as if that page did not exist.
     *
     * Multi-page-per-user order (LOCKED — deterministic):
     *   1. Highest-priority _bcc_page_type first — validator > builder > nft > unknown.
     *      (MIN(ID) alone would flip when a new page imports/migrates;
     *      anchoring to the contract page_type keeps the mapping stable
     *      across backups and reorderings.)
     *   2. Within the same priority, lowest post_id first (earliest-published).
     *
     * Bounded by LIMIT 200 — at the watch cap of 50 follows × an
     * unrealistic 4 pages each, the 200 row budget still holds.
     *
     * @param list<int> $userIds
     * @return array<int, list<object{user_id: int|numeric-string, page_id: int|numeric-string, page_slug: string, page_type: string}>>
     */
    public function findPageCandidatesByUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        global $wpdb;
        $posts    = $wpdb->posts;
        $postmeta = $wpdb->postmeta;

        $placeholders = implode(',', array_fill(0, count($userIds), '%d'));
        $params       = $userIds;

        // Single-query approach: select all candidate pages with
        // priority + tiebreak ordering, then pick the first per user
        // in PHP. Avoids window functions (MySQL-8+) for broader
        // compat; one query, bounded result.
        /** @var list<object{user_id: int|numeric-string, page_id: int|numeric-string, page_slug: string, page_type: string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                p.post_author               AS user_id,
                p.ID                        AS page_id,
                p.post_name                 AS page_slug,
                COALESCE(pt.meta_value, '') AS page_type
            FROM {$posts} p
            LEFT JOIN {$postmeta} pt
                ON pt.post_id = p.ID
               AND pt.meta_key = '_bcc_page_type'
            WHERE p.post_type = 'peepso-page'
              AND p.post_status = 'publish'
              AND p.post_author IN ({$placeholders})
            ORDER BY
                p.post_author ASC,
                CASE COALESCE(pt.meta_value, '')
                    WHEN 'validator' THEN 1
                    WHEN 'builder'   THEN 2
                    WHEN 'nft'       THEN 3
                    ELSE                  4
                END ASC,
                p.ID ASC
            LIMIT 200",
            ...$params
        ));

        $map = [];
        foreach ($rows ?: [] as $row) {
            // Rows are ORDER BYed by user, then priority + ID, so each
            // user's list comes out best first.
            $map[(int) $row->user_id][] = $row;
        }
        return $map;
    }

    /**
     * Bulk-resolve follow_id → card_handle for a small set of
     * follow_ids. Used by the §C3 batch aggregator to enrich the
     * top-3 cards in the bcc_watch_batch_emitted event payload so
     * subscribers (feed writer, notification dispatcher) don't
     * re-fetch handles for content the aggregator already touched.
     *
     * Resolution: bcc_handle preferred; PublicIdentity fallback
     * ('member-{id}'), never user_login.
     *
     * Bounded by LIMIT 50 — the §C3 contract caps top-cards
     * display at 3, and even allowing for a generous future cap
     * 50 is well above realistic per-batch cardinality.
     *
     * @param list<int> $followIds
     * @return array<int, string> follow_id => handle
     */
    public function findHandlesForFollowIds(array $followIds): array
    {
        if ($followIds === []) {
            return [];
        }

        global $wpdb;
        $follows  = $wpdb->prefix . 'peepso_user_followers';
        $users    = $wpdb->users;
        $usermeta = $wpdb->usermeta;

        $placeholders = implode(',', array_fill(0, count($followIds), '%d'));

        /** @var list<object{follow_id: int|numeric-string, bcc_handle: string|null, user_id: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT uf.uf_id              AS follow_id,
                    handle.meta_value     AS bcc_handle,
                    uf.uf_passive_user_id AS user_id
               FROM {$follows} uf
               INNER JOIN {$users} u
                  ON u.ID = uf.uf_passive_user_id
               LEFT JOIN {$usermeta} handle
                  ON handle.user_id = uf.uf_passive_user_id
                 AND handle.meta_key = 'bcc_handle'
              WHERE uf.uf_id IN ({$placeholders})
              LIMIT 50",
            ...$followIds
        ));

        $map = [];
        foreach ($rows ?: [] as $row) {
            $map[(int) $row->follow_id] = \BCC\Trust\Core\Support\PublicIdentity::handle(
                (int) $row->user_id,
                $row->bcc_handle
            );
        }
        return $map;
    }

    /**
     * Tier-distribution rollup for the §N9 watchlist identity-snapshot.
     *
     * GROUP BY tier_at_watch on the active-follows table left-joined to
     * bcc_watch_meta. Returns counts keyed by tier_at_watch value.
     * Legacy follows (no watch_meta row) surface under the 'unknown'
     * key so the caller can render them honestly without inflating
     * any specific tier bucket.
     *
     * Bounded by the COUNT/GROUP BY shape — at most 6 distinct
     * tier values (legendary/rare/uncommon/common/null + unexpected
     * future values), no LIMIT needed but the result set is
     * inherently small.
     *
     * @return array<string, int> tier_at_watch => count, plus 'unknown' for null
     */
    public function countByTierForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;
        $follows   = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();

        /** @var list<object{tier_at_watch: string|null, n: numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.tier_at_watch AS tier_at_watch,
                    COUNT(*)         AS n
               FROM {$follows} uf
               LEFT JOIN {$watchMeta} pm
                 ON pm.follow_id = uf.uf_id
              WHERE uf.uf_active_user_id = %d
                AND " . self::ACTIVE_FOLLOW . "
              GROUP BY pm.tier_at_watch",
            $userId
        ));

        $out = [];
        foreach ($rows ?: [] as $row) {
            $key = $row->tier_at_watch !== null && $row->tier_at_watch !== ''
                ? $row->tier_at_watch
                : 'unknown';
            $out[$key] = (int) $row->n;
        }
        return $out;
    }

    /**
     * Snapshot-tier counts across both sources of the viewer's watchlist.
     * One grouped read keeps the total and buckets on the same snapshot.
     * Unknown and retired values are classified by the summary service.
     *
     * @return array<string, int>
     * @throws RepositoryReadFailure when the summary cannot be read
     */
    public function countSummaryByTierForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';
        $watchMeta = TableRegistry::watchMeta();
        $pageFollows = TableRegistry::pageFollows();

        $rows = self::runRead($wpdb->prepare(
            "SELECT COALESCE(watched.tier_at_watch, 'unknown') AS tier_at_watch,
                    COUNT(*) AS n
               FROM (
                    SELECT pm.tier_at_watch
                      FROM {$follows} uf
                      LEFT JOIN {$watchMeta} pm ON pm.follow_id = uf.uf_id
                     WHERE uf.uf_active_user_id = %d AND " . self::ACTIVE_FOLLOW . "
                    UNION ALL
                    SELECT pf.tier_at_watch
                      FROM {$pageFollows} pf
                     WHERE pf.user_id = %d
               ) watched
              GROUP BY watched.tier_at_watch",
            $userId,
            $userId
        ), __FUNCTION__, true);

        $counts = [];
        foreach ($rows as $row) {
            $values = get_object_vars($row);
            $tier = $values['tier_at_watch'] ?? null;
            $count = $values['n'] ?? null;
            if (!is_string($tier) || (!is_int($count) && !(is_string($count) && ctype_digit($count)))) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Invalid summary row');
            }
            $counts[$tier] = ($counts[$tier] ?? 0) + (int) $count;
        }
        return $counts;
    }

    /**
     * F-255: which of `$followeeIds` the viewer is watching (an ACTIVE
     * PeepSo follow, the same predicate as the watchlist), as
     * followee user id => follow id (uf_id, the id `DELETE /me/watching`
     * takes).
     *
     * This is how a card or profile knows "am I watching this?" without
     * the client paging the whole watchlist: one bounded IN() per page of
     * cards, however many follows the viewer has. Chunked so a long id
     * list never builds an oversized IN().
     *
     * Fail-closed: a failed read is logged (runRead) and THROWS, so the
     * caller can tell "not watching" from "could not tell" — cards show
     * the latter as `viewer_is_watching: null` (ViewerWatchResolver), never
     * as a wrong "Watch".
     *
     * @param list<int> $followeeIds
     * @return array<int, int> followee user id => uf_id
     * @throws RepositoryReadFailure when a read did not run
     */
    public function findActiveFollowIdsForFollowees(int $viewerId, array $followeeIds): array
    {
        $ids = [];
        foreach ($followeeIds as $id) {
            $id = (int) $id;
            if ($id > 0 && $id !== $viewerId) {
                $ids[$id] = true;
            }
        }
        if ($viewerId <= 0 || $ids === []) {
            return [];
        }

        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';

        $out = [];
        foreach (array_chunk(array_keys($ids), self::FOLLOWEE_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            /** @var list<object{followee_id: int|numeric-string, uf_id: int|numeric-string}> $rows */
            $rows = self::runRead($wpdb->prepare(
                "SELECT uf_passive_user_id AS followee_id, uf_id
                   FROM {$follows}
                  WHERE uf_active_user_id = %d
                    AND uf_passive_user_id IN ({$placeholders})
                    AND " . self::ACTIVE_FOLLOW . "
                  LIMIT %d",
                $viewerId,
                ...array_merge($chunk, [count($chunk)])
            ), __FUNCTION__, true);
            foreach ($rows as $row) {
                $out[(int) $row->followee_id] = (int) $row->uf_id;
            }
        }

        return $out;
    }

    /** IN() chunk for findActiveFollowIdsForFollowees(). */
    private const FOLLOWEE_CHUNK = 200;

    /**
     * Total count for the same predicate set as findItemsForUser.
     * Single COUNT(*) on the active-follows table — no joins.
     * Drives `pagination.total` / `pagination.total_pages`.
     */
    public function countItemsForUser(int $userId, ?string $like = null): int
    {
        if ($userId <= 0) {
            return 0;
        }

        global $wpdb;
        $follows = $wpdb->prefix . 'peepso_user_followers';

        [$matchSql, $matchArgs] = self::nameMatch($like);

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$follows} uf
              WHERE uf.uf_active_user_id = %d
                AND " . self::ACTIVE_FOLLOW . $matchSql,
            $userId,
            ...$matchArgs
        ));
    }

    /**
     * Structure A row 14: the watchlist search, on the followed member
     * `uf.uf_passive_user_id`. `$like` is bcc-core's
     * UserMetaRepository::nameQueryLike(); NULL is no filter.
     *
     * A followed member matches by what the list shows for them:
     *   - their @handle, or their display name only where others see it
     *     (bcc-core's shared filter, F-512: never a hidden real name);
     *   - or the title or slug of one of their PUBLISHED, NON-SECRET pages,
     *     the page a resolved item shows. A secret page's title is never
     *     searched, so a search cannot reveal one.
     *
     * The caller checks that bcc-core has the filter before passing a
     * `$like` (WatchingService::getWatching()).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function nameMatch(?string $like): array
    {
        if ($like === null) {
            return ['', []];
        }

        global $wpdb;

        return [
            ' AND (' . \BCC\Core\Repositories\UserMetaRepository::publicNameMatchSql('uf.uf_passive_user_id')
            . " OR EXISTS (SELECT 1 FROM {$wpdb->posts} AS bcc_wq_p"
            . ' WHERE bcc_wq_p.post_author = uf.uf_passive_user_id'
            . " AND bcc_wq_p.post_type = 'peepso-page' AND bcc_wq_p.post_status = 'publish'"
            . ' AND ' . \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('bcc_wq_p.ID')
            . ' AND (bcc_wq_p.post_title LIKE %s OR bcc_wq_p.post_name LIKE %s)))',
            [$like, $like, $like, $like],
        ];
    }
}
