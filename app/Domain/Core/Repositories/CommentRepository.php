<?php
/**
 * CommentRepository — read-side access to PeepSo comments.
 *
 * Comment storage in PeepSo:
 *   - wp_posts row with post_type = peepso-activity-comment (CPT_COMMENT)
 *     holds the body (post_excerpt + post_content), timestamp
 *     (post_date_gmt), active state (post_status), and author
 *     (post_author).
 *   - wp_peepso_activities row with act_comment_object_id = parent's
 *     act_external_id (= parent post's wp_posts.ID) and act_external_id
 *     = comment's own wp_posts.ID. The (object_id) index makes
 *     listing comments-on-a-post a single keyed range scan.
 *
 * BCC writes route through bcc-core's PeepSoCommentWriter (single-graph
 * rule, mirrors PeepSoReactionRepository's read-only pattern).
 *
 * Cursor format matches ActivityFeedService::encodeCursor —
 * base64url(json({"t":"<iso8601>","id":<act_id>})). Keyset pagination
 * on (post_date_gmt DESC, act_id DESC) so a tie on identical
 * timestamps doesn't drop or duplicate items.
 *
 * Defensive posture: when peepso_activities is absent (fresh install,
 * PeepSo deactivated), the counts and lookups return empty / zero and the
 * feed card's comment_count chip falls back to "💬" with no number. The
 * thread itself is the exception: listByParentPostId() throws when its read
 * did not run, so a failure is never shown as an empty discussion.
 *
 * @package BCC\Trust\Core\Repositories
 * @since v1.5 (2026-05, hybrid PeepSo-proxy comments)
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\PeepSo\PeepSoCommentWriter;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type CommentRow object{
 *   act_id: int|numeric-string,
 *   comment_post_id: int|numeric-string,
 *   author_id: int|numeric-string,
 *   author_login: string,
 *   author_display_name: string,
 *   body: string,
 *   posted_at: string,
 *   parent_act_id: int|numeric-string|null,
 *   stoke_total: int|numeric-string,
 *   relevance_score: float|numeric-string
 * }
 * @phpstan-type CommentMetaRow object{
 *   act_id: int|numeric-string,
 *   comment_post_id: int|numeric-string,
 *   author_id: int|numeric-string,
 *   parent_post_id: int|numeric-string,
 *   parent_act_id?: int|numeric-string
 * }
 */
final class CommentRepository
{
    use GuardsReadFailures;

    private const ACTIVITIES_TABLE_SUFFIX = 'peepso_activities';

    /**
     * Hard ceiling on a single page. Mirrors NotificationsEndpoint's
     * PER_PAGE_MAX. Keeps the round-trip bounded under abuse.
     */
    public const PER_PAGE_MAX = 50;

    /**
     * Explicit SELECT list — no `*`. Aliases keep the row shape stable
     * across the wp_posts / wp_users JOINs so the service layer
     * doesn't need to know the underlying table topology.
     *
     * post_excerpt holds the cleaned/sanitized body PeepSo's add_comment
     * stored — same field its native UI reads. Reading post_excerpt
     * (not post_content) avoids dragging in any wptexturize/auto-p
     * filter chain that fires on post_content rendering.
     */
    private const LIST_COLUMNS = 'a.act_id,
                                  a.act_external_id     AS comment_post_id,
                                  p.post_author         AS author_id,
                                  u.user_login          AS author_login,
                                  u.display_name        AS author_display_name,
                                  p.post_excerpt        AS body,
                                  p.post_date_gmt       AS posted_at,
                                  pm_parent.meta_value  AS parent_act_id';

    /** Sort modes accepted by listByParentPostId — mirrors the §4.13 `sort` param. */
    public const SORT_NEW      = 'new';
    public const SORT_TOP      = 'top';
    public const SORT_RELEVANT = 'relevant';

    /**
     * Post-meta key for a comment's optional attached media (§3.5 `media`
     * block). Stored as a JSON blob on the comment's OWN wp_post (the
     * `act_external_id`), so PeepSo's delete (which trashes that wp_post)
     * takes the media meta with it — no orphan cleanup, no sidecar table.
     * Written by CommentService::createComment; read here for the list +
     * single-row hydrate paths.
     */
    public const MEDIA_META_KEY = '_bcc_comment_media';

    /**
     * Post-meta key for a comment's optional parent link (§3.5 threading,
     * Slice 2). Stored as the parent comment's numeric `act_id` on the
     * reply's OWN wp_post (same single-graph sidecar as MEDIA_META_KEY, so
     * PeepSo's delete trashes it with the comment). Absent → top-level
     * comment. PeepSo comments are flat natively; the parent link lives in
     * bcc meta and the frontend threads the flat list client-side.
     */
    public const PARENT_META_KEY = '_bcc_parent_comment';

    /**
     * LEFT JOIN that surfaces a comment's parent link (PARENT_META_KEY) as
     * the `parent_act_id` column. At most one row matches per comment
     * (single-valued meta), so it never fans the result out. Shared by the
     * list + single-row reads so both hydrate `parent_act_id` identically.
     */
    private static function parentJoin(): string
    {
        global $wpdb;
        return 'LEFT JOIN ' . $wpdb->postmeta . " pm_parent
                       ON pm_parent.post_id = a.act_external_id
                      AND pm_parent.meta_key = '" . self::PARENT_META_KEY . "'";
    }

    private static function activitiesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::ACTIVITIES_TABLE_SUFFIX;
    }

    /**
     * Strips PeepSoCommentWriter::EMPTY_BODY_PLACEHOLDER (a media-only
     * comment's stand-in body, see that constant's doc) back to a true
     * empty string, so it never leaks into the API response as visible
     * or near-invisible stray content. Plain trim() alone won't touch it
     * (ZWSP isn't ASCII whitespace) — that's the whole point of using it
     * as the placeholder — so this has to explicitly strip it first.
     *
     * @phpstan-param CommentRow $row
     * @phpstan-return CommentRow
     */
    private static function normalizeBody(object $row): object
    {
        if (isset($row->body) && is_string($row->body)) {
            // Runtime rows are stdClass ($wpdb->get_results), so the write is
            // fine — only the CommentRow object-shape annotation is read-only.
            /** @phpstan-ignore-next-line assign.propertyReadOnly */
            $row->body = self::withoutPlaceholder($row->body);
        }
        return $row;
    }

    /** A comment's stored text without the stand-in of a comment that is only a picture. */
    public static function withoutPlaceholder(string $body): string
    {
        return trim(str_replace(PeepSoCommentWriter::EMPTY_BODY_PLACEHOLDER, '', $body));
    }

    /**
     * Per-comment stoke count as a correlated subquery. Bounded to the
     * ≤PER_PAGE_MAX rows the outer query returns, so counting per-row is
     * cheaper than GROUP-ing the whole stokes table. Both the SELECT
     * column and the top/relevant cursor predicates reuse this string.
     */
    private static function stokeCountExpr(): string
    {
        return '(SELECT COUNT(*) FROM ' . TableRegistry::stokes() . ' st WHERE st.act_id = a.act_id)';
    }

    /**
     * A WHERE condition leaving out rows written by a member $viewerId has
     * blocked, or who has blocked $viewerId. Used by every comment list and
     * every comment count shown to a reader (here and in the two announcement
     * repositories).
     *
     * Inside the statement, before LIMIT, so a page stays full and its cursor
     * right, and the block read costs no statement of its own. Two conditions
     * rather than one OR: each is a lookup on one whole index of
     * peepso_blocks, (blk_user_id, blk_blocked_id) and its reverse.
     *
     * @param string $authorColumn a column of the caller's own SQL, never input
     * @param int    $viewerId     0 = nothing is left out (signed out, or a
     *                             reader the caller shows the whole thread)
     * @param int    $profileOwnerId whose profile the thread is on, 0 for none:
     *                             their blocks count for every reader, as they
     *                             do for the posts there
     * @return array{0: string, 1: list<int>} ['', []] or [condition, its params]
     */
    public static function withoutBlockedSql(string $authorColumn, int $viewerId, int $profileOwnerId = 0): array
    {
        if ($viewerId <= 0) {
            return ['', []];
        }
        global $wpdb;
        $blocks = $wpdb->prefix . 'peepso_blocks';

        $conditions = [];
        $params     = [];
        foreach ($profileOwnerId > 0 && $profileOwnerId !== $viewerId ? [$viewerId, $profileOwnerId] : [$viewerId] as $memberId) {
            $conditions[] = "NOT EXISTS (SELECT 1 FROM {$blocks} b_by
                          WHERE b_by.blk_user_id = %d AND b_by.blk_blocked_id = {$authorColumn})
             AND NOT EXISTS (SELECT 1 FROM {$blocks} b_of
                              WHERE b_of.blk_user_id = {$authorColumn} AND b_of.blk_blocked_id = %d)";
            array_push($params, $memberId, $memberId);
        }

        return [implode(' AND ', $conditions), $params];
    }

    /**
     * A WHERE condition leaving out comments hidden by moderation, for
     * everybody: the reader, the writer and staff, as with a hidden post. One
     * primary-key lookup per comment, inside the statement.
     *
     * ⚠ Not in {@see getCommentMeta()}: FeedItemGate::isCommentAct() tells a
     * comment from a post with it, so a hidden comment would pass as a post.
     *
     * Only a CONFIRMED missing table drops the condition; an unknown probe
     * keeps it, as in VoteRepository::hiddenReviewExclusion().
     *
     * Every caller names the comment's activity row `a`.
     */
    private static function notHiddenSql(): string
    {
        $hidden = TableRegistry::hiddenActivities();

        return TableRegistry::existsOrUnknown($hidden) === false
            ? '1 = 1'
            : "NOT EXISTS (SELECT 1 FROM {$hidden} h WHERE h.act_id = a.act_id)";
    }

    /** Decimal places the relevance score is rounded to — see relevanceScoreExpr. */
    private const RELEVANCE_PRECISION = 6;

    /**
     * "Relevant" v1 score — LEAN heuristic: stoke_count blended with
     * recency decay (Hacker-News-style gravity). More stokes rank higher;
     * older comments decay. `+1` keeps a fresh zero-stoke comment ordered
     * by recency rather than collapsing to zero. The richer blend
     * (reply_count, author trust-tier, viewer-follows-author) is deferred
     * — see the Comment-v2 handover Slice 3 + project-deferred-features.
     *
     * `GREATEST(age, 0)` clamps the age so a future-dated comment (clock
     * skew / import) never feeds POW a non-positive base — POW(<=0, 1.5)
     * is NULL in MySQL, which would drop the row out of the ordering.
     *
     * The whole score is ROUNDed to RELEVANCE_PRECISION so the keyset
     * cursor's `score = %f` tiebreak compares equal values on both sides:
     * the cursor stores the same rounded number the SELECT emitted, so
     * tied scores paginate on act_id instead of being skipped/duplicated
     * by full-double precision drift.
     */
    private static function relevanceScoreExpr(): string
    {
        return 'ROUND((' . self::stokeCountExpr()
            . ' + 1) / POW(GREATEST(TIMESTAMPDIFF(HOUR, p.post_date_gmt, UTC_TIMESTAMP()), 0) + 2, 1.5), '
            . self::RELEVANCE_PRECISION . ')';
    }

    /**
     * List comments on a parent post, ordered per `$sort`:
     *   - new      → post_date_gmt DESC, act_id DESC (chronological)
     *   - top      → stoke_total DESC, act_id DESC (most-stoked first)
     *   - relevant → relevance_score DESC, act_id DESC (lean heuristic)
     *
     * A comment hidden by moderation is left out ({@see notHiddenSql()}); its
     * replies stay, like those of a deleted comment.
     *
     * Each mode keyset-paginates on its own ordering key + act_id tiebreak,
     * so the cursor stays stable within a sort. `$cursorKey` is the raw
     * key for the active sort: a MySQL datetime for `new`, an integer
     * stoke total for `top`, a float score for `relevant` (all passed as
     * strings and cast in the predicate).
     *
     * `$parentPostId` is the parent activity's `act_external_id`
     * (= parent's wp_posts.ID), which is exactly what
     * peepso_activities.act_comment_object_id stores for every
     * comment on that parent.
     *
     * @param int $hideBlockedFor {@see withoutBlockedSql()}: the viewer, or 0
     *        to leave nothing out. Required, so a caller has to decide.
     * @param int $profileOwnerId {@see withoutBlockedSql()}
     * @phpstan-return list<CommentRow>
     * @throws RepositoryReadFailure when the read did not run
     */
    public function listByParentPostId(
        int $parentPostId,
        string $sort,
        ?string $cursorKey,
        ?int $cursorActId,
        int $limit,
        int $hideBlockedFor,
        int $profileOwnerId = 0
    ): array {
        if ($parentPostId <= 0) {
            return [];
        }
        $limit = max(1, min($limit, self::PER_PAGE_MAX));

        global $wpdb;
        $activities = self::activitiesTable();
        $stokeExpr  = self::stokeCountExpr();
        $scoreExpr  = self::relevanceScoreExpr();

        $where  = [
            'a.act_comment_object_id = %d',
            "p.post_status = 'publish'",
            self::notHiddenSql(),
        ];
        $params = [$parentPostId];

        [$notBlocked, $blockParams] = self::withoutBlockedSql('p.post_author', $hideBlockedFor, $profileOwnerId);
        if ($notBlocked !== '') {
            $where[] = $notBlocked;
            array_push($params, ...$blockParams);
        }

        $hasCursor = $cursorKey !== null && $cursorActId !== null && $cursorActId > 0;

        // Per-sort ORDER BY (uses SELECT aliases, allowed in ORDER BY) +
        // the matching keyset predicate (must repeat the expression —
        // MySQL forbids SELECT aliases in WHERE).
        switch ($sort) {
            case self::SORT_TOP:
                $orderBy = 'stoke_total DESC, a.act_id DESC';
                if ($hasCursor) {
                    $where[]  = "({$stokeExpr} < %d OR ({$stokeExpr} = %d AND a.act_id < %d))";
                    $params[] = (int) $cursorKey;
                    $params[] = (int) $cursorKey;
                    $params[] = $cursorActId;
                }
                break;

            case self::SORT_RELEVANT:
                $orderBy = 'relevance_score DESC, a.act_id DESC';
                if ($hasCursor) {
                    $where[]  = "({$scoreExpr} < %f OR ({$scoreExpr} = %f AND a.act_id < %d))";
                    $params[] = (float) $cursorKey;
                    $params[] = (float) $cursorKey;
                    $params[] = $cursorActId;
                }
                break;

            case self::SORT_NEW:
            default:
                $orderBy = 'p.post_date_gmt DESC, a.act_id DESC';
                if ($hasCursor) {
                    $where[]  = '(p.post_date_gmt < %s OR (p.post_date_gmt = %s AND a.act_id < %d))';
                    $params[] = (string) $cursorKey;
                    $params[] = (string) $cursorKey;
                    $params[] = $cursorActId;
                }
                break;
        }

        $params[] = $limit;

        // stoke_total rides every sort (it's the public stoke_count);
        // relevance_score only the relevant sort reads (ordering + cursor),
        // so skip its POW/subquery work on new/top.
        $selectExtra = ',
                       ' . $stokeExpr . ' AS stoke_total';
        if ($sort === self::SORT_RELEVANT) {
            $selectExtra .= ',
                       ' . $scoreExpr . ' AS relevance_score';
        }

        $sql = 'SELECT ' . self::LIST_COLUMNS . $selectExtra . '
                  FROM ' . $activities . ' a
                  INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
                  INNER JOIN ' . $wpdb->users . ' u ON u.ID = p.post_author
                  ' . self::parentJoin() . '
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY ' . $orderBy . '
                 LIMIT %d';

        /** @phpstan-var list<CommentRow> $rows */
        $rows = self::runRead($wpdb->prepare($sql, ...$params), __FUNCTION__, true);
        return array_map([self::class, 'normalizeBody'], $rows);
    }

    /**
     * Count visible comments on each of the given parent post IDs.
     * Used by the feed hydrator to attach `comment_count` per item;
     * one batched query covers a whole feed page.
     *
     * Missing entries in the returned map mean "zero comments." The
     * caller pre-fills its own zero map; this returns only non-zero
     * counts.
     *
     * Counts what listByParentPostId() lists for the same $hideBlockedFor;
     * like the list, only comments whose author still has an account and that
     * moderation has not hidden.
     * ⚠ Such a count is one reader's: a payload shared between readers must
     * be built with 0.
     *
     * @param list<int> $parentPostIds
     * @param int $hideBlockedFor {@see withoutBlockedSql()}; 0 = every comment
     *        (a post's analytics, and everything built for nobody)
     * @param int $profileOwnerId {@see withoutBlockedSql()}; the posts are then
     *        all on that member's profile
     * @return array<int, int> parent_post_id => count
     */
    public function countsByParentPostIds(array $parentPostIds, int $hideBlockedFor = 0, int $profileOwnerId = 0): array
    {
        if ($parentPostIds === []) {
            return [];
        }

        // Filter + dedupe positive ids; build a bounded IN(...) clause.
        $clean = [];
        foreach ($parentPostIds as $id) {
            $iid = (int) $id;
            if ($iid > 0) {
                $clean[$iid] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_keys($clean);

        global $wpdb;
        $activities = self::activitiesTable();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        [$notBlocked, $blockParams] = self::withoutBlockedSql('p.post_author', $hideBlockedFor, $profileOwnerId);
        $andNotBlocked = $notBlocked === '' ? '' : " AND {$notBlocked}";
        $notHidden     = self::notHiddenSql();

        $sql = "SELECT a.act_comment_object_id AS parent_id, COUNT(*) AS cnt
                  FROM {$activities} a
                  INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
                  INNER JOIN {$wpdb->users} u ON u.ID = p.post_author
                 WHERE a.act_comment_object_id IN ({$placeholders})
                   AND p.post_status = 'publish'
                   AND {$notHidden}{$andNotBlocked}
                 GROUP BY a.act_comment_object_id";

        /** @phpstan-var list<object{parent_id: int|numeric-string, cnt: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$ids, ...$blockParams));
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->parent_id] = (int) $r->cnt;
        }
        return $out;
    }

    /**
     * Count published comments AUTHORED by a user since a MySQL DATETIME
     * boundary. A contribution-recovery signal ("helpful comments"); the
     * `post_status = 'publish'` predicate is the quality floor (deleted /
     * unapproved comments don't count). Aggregate COUNT — bounded.
     *
     * Comments under posts on profiles don't count: what members write on
     * each other's profiles earns nothing.
     */
    public function countByAuthorSince(int $authorId, string $sinceMysql): int
    {
        if ($authorId <= 0 || $sinceMysql === '') {
            return 0;
        }

        global $wpdb;
        $activities = self::activitiesTable();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$activities} a
               INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE p.post_author          = %d
                AND a.act_comment_object_id > 0
                AND a.act_comment_module_id <> %d
                AND p.post_status           = 'publish'
                AND p.post_date_gmt        >= %s",
            $authorId,
            FeedItemNormalizer::PROFILE_POST_MODULE_ID,
            $sinceMysql
        ));
    }

    /**
     * Single-comment full-row lookup keyed by the comment's wp_post.ID.
     * Used by the create-comment path: PeepSoActivity::add_comment
     * returns the new wp_post.ID but not the act_id, so we resolve the
     * canonical CommentRow shape (matching listByParentPostId's output)
     * via this lookup before responding to the client.
     *
     * @phpstan-return CommentRow|null
     */
    public function getCommentRowByPostId(int $commentPostId): ?object
    {
        if ($commentPostId <= 0) {
            return null;
        }
        global $wpdb;
        $activities = self::activitiesTable();

        /** @phpstan-var CommentRow|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT ' . self::LIST_COLUMNS . '
               FROM ' . $activities . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
               INNER JOIN ' . $wpdb->users . ' u ON u.ID = p.post_author
               ' . self::parentJoin() . '
              WHERE a.act_external_id      = %d
                AND a.act_comment_object_id > 0
                AND p.post_status = \'publish\'
              LIMIT 1',
            $commentPostId
        ));
        return $row ? self::normalizeBody($row) : null;
    }

    /**
     * Single-comment lookup keyed by act_id — returns just the fields
     * the delete-own path needs (author_id for ownership check,
     * comment_post_id for the writer's wp_trash_post call) plus
     * parent_post_id (= act_comment_object_id, the parent post's
     * wp_posts.ID) for the comment-stoke group gate, which must resolve
     * membership off the PARENT post, not the comment's own wp_post.
     * parent_act_id is the parent post's activity (PeepSo keys it by
     * act_comment_object_id + act_comment_module_id), 0 when unresolvable;
     * GroupInteractionGate uses it for the moderation-hidden check (F-265).
     *
     * Returns null when the act_id doesn't resolve to a published
     * comment row (already trashed, never existed, or points at a
     * non-comment activity). ⚠ It answers for a comment hidden by moderation
     * too ({@see notHiddenSql()} says why); a caller that acts on a comment
     * asks HiddenActivityRepository itself.
     *
     * @phpstan-return CommentMetaRow|null
     */
    public function getCommentMeta(int $commentActId): ?object
    {
        if ($commentActId <= 0) {
            return null;
        }
        global $wpdb;
        $activities = self::activitiesTable();

        /** @phpstan-var CommentMetaRow|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT a.act_id,
                    a.act_external_id       AS comment_post_id,
                    a.act_comment_object_id AS parent_post_id,
                    p.post_author           AS author_id,
                    COALESCE(pa.act_id, 0)  AS parent_act_id
               FROM {$activities} a
               INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
               LEFT JOIN {$activities} pa
                      ON pa.act_external_id = a.act_comment_object_id
                     AND pa.act_module_id   = a.act_comment_module_id
              WHERE a.act_id = %d
                AND a.act_comment_object_id > 0
                AND p.post_status = 'publish'
              LIMIT 1",
            $commentActId
        ));
        return $row ?: null;
    }

    /**
     * Batch-read the `MEDIA_META_KEY` JSON blob for a page of comment
     * wp_posts in ONE query, keyed by comment_post_id. Mirrors the
     * stoke/badge batch shape so listByFeedId never N+1s the meta read.
     *
     * The `$postIds` are comment `act_external_id`s (each comment's own
     * wp_post.ID), which is what the media meta is stamped on. Rows with
     * no media meta are simply absent from the map (caller treats absent
     * as "no media"); malformed JSON is skipped defensively.
     *
     * @param list<int> $commentPostIds
     * @return array<int, array<string, mixed>> comment_post_id => decoded media blob
     */
    public function mediaByCommentPostIds(array $commentPostIds): array
    {
        if ($commentPostIds === []) {
            return [];
        }

        // Filter + dedupe positive ids into a bounded IN(...) clause.
        $clean = [];
        foreach ($commentPostIds as $id) {
            $iid = (int) $id;
            if ($iid > 0) {
                $clean[$iid] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_keys($clean);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $params       = $ids;
        $params[]     = self::MEDIA_META_KEY;

        $sql = "SELECT post_id, meta_value
                  FROM {$wpdb->postmeta}
                 WHERE post_id IN ({$placeholders})
                   AND meta_key = %s";

        /** @phpstan-var list<object{post_id: int|numeric-string, meta_value: string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params));
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $media = self::decodeMedia($r->meta_value);
            if ($media !== null) {
                $out[(int) $r->post_id] = $media;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null null = no attachment, or a malformed one */
    private static function decodeMedia(?string $stored): ?array
    {
        $decoded = json_decode((string) $stored, true);

        return is_array($decoded) && isset($decoded['kind']) ? $decoded : null;
    }

    /**
     * Which of these activities are comments, each with the post it is under
     * and its attachment. For the staff queue, so deleted and hidden comments
     * are answered too. Anything that is not a comment is absent.
     *
     * @param list<int> $actIds
     * @return array<int, array{parent_act_id: int, parent_author_id: int, profile_owner_id: int, media: array<string, mixed>|null}>
     *         by the comment's act_id; 0 for a post that no longer exists.
     *         profile_owner_id: whose profile the post is on, 0 for any other post
     * @throws RepositoryReadFailure when the read did not run: "not a comment"
     *         would show it as a post
     */
    public function commentsAmong(array $actIds): array
    {
        $ids = array_values(array_unique(array_filter($actIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        global $wpdb;
        $activities = self::activitiesTable();

        /** @var list<object{act_id: numeric-string, parent_act_id: numeric-string, parent_author_id: numeric-string, profile_owner_id: numeric-string, media: string|null}> $rows */
        $rows = self::runRead((string) $wpdb->prepare(
            "SELECT a.act_id,
                    COALESCE(pa.act_id, 0)      AS parent_act_id,
                    COALESCE(pp.post_author, 0) AS parent_author_id,
                    IF(pa.act_module_id = %d, pa.act_owner_id, 0) AS profile_owner_id,
                    pm_media.meta_value         AS media
               FROM {$activities} a
               LEFT JOIN {$activities} pa
                      ON pa.act_external_id = a.act_comment_object_id
                     AND pa.act_module_id   = a.act_comment_module_id
               LEFT JOIN {$wpdb->posts} pp ON pp.ID = a.act_comment_object_id
               LEFT JOIN {$wpdb->postmeta} pm_media
                      ON pm_media.post_id  = a.act_external_id
                     AND pm_media.meta_key = %s
              WHERE a.act_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')
                AND a.act_comment_object_id > 0',
            FeedItemNormalizer::PROFILE_POST_MODULE_ID,
            self::MEDIA_META_KEY,
            ...$ids
        ), __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->act_id] = [
                'parent_act_id'    => (int) $row->parent_act_id,
                'parent_author_id' => (int) $row->parent_author_id,
                'profile_owner_id' => (int) $row->profile_owner_id,
                'media'            => self::decodeMedia($row->media),
            ];
        }

        return $out;
    }

    /**
     * Count DIRECT published replies to each of the given comment act_ids
     * in ONE batched read, keyed by parent comment act_id. A reply is a
     * comment whose PARENT_META_KEY meta = the parent's act_id and whose
     * OWN wp_post is still published (a trashed reply drops off the count).
     * Mirrors countsByParentPostIds' shape: entries absent from the map
     * mean zero replies, so the caller pre-fills its own zero baseline.
     *
     * Starts from the post's own comments, as listByParentPostId() does, so
     * it reads one thread and not every reply on the site. A reply is always
     * on the post of the comment it answers: createComment() refuses any
     * other, and PeepSo never moves a comment.
     *
     * `reply_count` is DIRECT children only (not the whole subtree) — it
     * drives the frontend's "Follow the thread" drill control once a
     * branch passes the visual-indent cap.
     *
     * Counts what the thread shows: $hideBlockedFor leaves out the same
     * replies as listByParentPostId() does for that viewer. Like the list,
     * only replies whose author still has an account and that moderation has
     * not hidden.
     *
     * @param int       $parentPostId the post the thread is on, as for
     *                                listByParentPostId()
     * @param list<int> $parentActIds comments of that thread
     * @param int       $profileOwnerId {@see withoutBlockedSql()}
     * @return array<int, int> parent_comment_act_id => direct reply count
     */
    public function replyCountsByParentActIds(int $parentPostId, array $parentActIds, int $hideBlockedFor, int $profileOwnerId = 0): array
    {
        if ($parentPostId <= 0 || $parentActIds === []) {
            return [];
        }

        // Filter + dedupe positive ids into a bounded IN(...) clause.
        $clean = [];
        foreach ($parentActIds as $id) {
            $iid = (int) $id;
            if ($iid > 0) {
                $clean[$iid] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_keys($clean);

        global $wpdb;
        $activities   = self::activitiesTable();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $params       = [self::PARENT_META_KEY, $parentPostId, ...$ids];

        [$notBlocked, $blockParams] = self::withoutBlockedSql('rp.post_author', $hideBlockedFor, $profileOwnerId);
        $andNotBlocked = $notBlocked === '' ? '' : " AND {$notBlocked}";
        array_push($params, ...$blockParams);
        $notHidden = self::notHiddenSql();

        // meta_value holds the parent's act_id as a digit string, compared
        // as a number, as shapeCommentRow() reads it. No index is lost: the
        // meta row is found by post_id. The reply's own wp_post must be
        // published so a trashed/unapproved reply isn't counted.
        $sql = "SELECT pm.meta_value AS parent_act_id, COUNT(*) AS cnt
                  FROM {$activities} a
                  INNER JOIN {$wpdb->posts} rp
                     ON rp.ID = a.act_external_id
                    AND rp.post_status = 'publish'
                  INNER JOIN {$wpdb->users} u ON u.ID = rp.post_author
                  INNER JOIN {$wpdb->postmeta} pm
                     ON pm.post_id = a.act_external_id
                    AND pm.meta_key = %s
                 WHERE a.act_comment_object_id = %d
                   AND pm.meta_value IN ({$placeholders})
                   AND {$notHidden}{$andNotBlocked}
                 GROUP BY pm.meta_value";

        /** @phpstan-var list<object{parent_act_id: int|numeric-string, cnt: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params));
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->parent_act_id] = (int) $r->cnt;
        }
        return $out;
    }
}
