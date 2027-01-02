<?php
/**
 * Group Interaction Gate — §4.7.6 membership check shared by every
 * write-side endpoint that acts on an activity (reactions, stoke).
 *
 * A write on a GROUP-scoped post requires active group membership —
 * even when the post itself is publicly readable (`public_group` /
 * `public_all`). Non-members may READ those posts but comments +
 * reactions + stoke stay gated behind membership (e.g. NFT ownership).
 * Mirrors the membership check in CommentService::gateForParent,
 * reusing the canonical GroupsService::resolveGroupAccess seam.
 *
 * Extracted (§11 reuse) so StokeEndpoint
 * doesn't duplicate the same five lines of post-meta + access lookup.
 *
 * @package BCC\Trust\Core\Support
 */

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type PostGroupFacts from PostGroupFactsRepository
 */
final class GroupInteractionGate
{
    /** wp_posts.post_type of a PeepSo comment's own post row. */
    private const COMMENT_POST_TYPE = 'peepso-comment';

    /**
     * Returns an error response to short-circuit on, or null when the
     * interaction is allowed (non-group post, or viewer is an active
     * member).
     *
     * ⚠ Accepts ANY act id, and a comment is an act too. A comment's own
     * wp_post carries no `peepso_group_id`, so gating on it directly would
     * wave every comment in a closed or secret group through. A comment act
     * is therefore gated on its PARENT post, the same resolution
     * CommentStokeEndpoint uses (CommentRepository::getCommentMeta +
     * checkPost).
     *
     * Fails CLOSED on an act it cannot place, with a 404. The writers behind
     * this gate (stoke, helpful-mark) insert blindly, so a null here used to
     * let them write rows against a nonexistent act. A comment act whose
     * parent can't be resolved (e.g. unpublished) gets the same 404 and is
     * never gated on its own post row.
     *
     * Only FEED activities qualify (F-163): the lookup is restricted to
     * FeedItemNormalizer::publicFeedModuleIds(), the same canonical
     * allowlist the feed and the single-item permalink gate enforce. A DM
     * (PeepSo module 6), a group-join stream row or any unknown module is
     * an act too, but it is not something a feed route may touch, so it
     * gets the same 404 as an act that does not exist.
     *
     * A post, or a comment, by a member blocked either way takes no
     * reaction: {@see unlessBlocked()}, asked last.
     *
     * @param bool $takingBackOwn the viewer HAS a reaction here and is taking
     *        it back: allowed while the post is hidden for its author's sake
     *        ({@see hiddenByItsAuthor()}) and whatever the blocks. Every
     *        other check still applies.
     * @param bool $profilePosts this reaction is one that posts on profiles
     *        take ({@see profilePostRefusal()}): a stoke, not a helpful mark
     */
    public static function check(int $userId, int $actId, bool $takingBackOwn = false, bool $profilePosts = false): ?WP_REST_Response
    {
        $postId = self::resolveLiveTarget($actId, $profilePosts);
        if ($postId === null) {
            return self::notFound();
        }

        // F-461: the post's group facts, read ONCE for the audience and the
        // membership gates below. Unreadable reads as not found.
        $groupFacts = PostGroupFactsRepository::forPost($postId);
        if ($groupFacts === null) {
            return self::notFound();
        }

        // The POST behind the act: its own act, or, for a comment, the
        // parent's (0 when that has no activity row).
        $comment   = Plugin::instance()->commentRepository()->getCommentMeta($actId);
        $postActId = $comment !== null ? (int) ($comment->parent_act_id ?? 0) : $actId;
        if (!self::audienceAllows($userId, $postActId, $postId, $groupFacts)) {
            return self::notFound();
        }
        $post    = self::postRow($postActId);
        $refusal = self::profilePostRefusal($userId, $postActId, $post, $takingBackOwn, $profilePosts, self::NOT_FOUND_POST);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($takingBackOwn) {
            return self::checkPost($userId, $postId, self::NOT_FOUND_POST, $groupFacts);
        }

        $postAuthorId = self::postAuthorId($post, $postId);
        if (self::hiddenByItsAuthor($userId, $postAuthorId, $post)) {
            return self::notFound();
        }

        return self::unlessBlocked(
            self::checkPost($userId, $postId, self::NOT_FOUND_POST, $groupFacts),
            $userId,
            $postAuthorId,
            $comment !== null ? (int) $comment->author_id : 0,
            ProfilePostAccess::profileOwnerOf($post),
            self::NOT_FOUND_POST
        );
    }

    /**
     * The gate for the COMMENT routes (comment stoke, comment helpful-mark),
     * which take a comment act id and answer "Comment not found." for
     * anything they cannot act on.
     *
     * Order: the act must be a published comment; then it must be LIVE
     * (F-265: not hidden itself, and its parent post published and not
     * moderation-hidden, via {@see resolveLiveTarget()}); then the parent
     * post's membership gate ({@see checkPost()}); then the blocks
     * ({@see unlessBlocked()}). Every refusal before the
     * membership step is the route's own unknown-comment 404, so a removed
     * thread and a secret group's comment both read as a comment that does
     * not exist.
     *
     * @param bool $takingBackOwn as in {@see check()}
     * @param bool $profilePosts as in {@see check()}, for a comment under one
     */
    public static function checkComment(int $userId, int $commentActId, bool $takingBackOwn = false, bool $profilePosts = false): ?WP_REST_Response
    {
        $notFound = self::notFound(self::NOT_FOUND_COMMENT);
        $meta     = $commentActId > 0
            ? Plugin::instance()->commentRepository()->getCommentMeta($commentActId)
            : null;
        if ($meta === null) {
            return $notFound;
        }
        $parentPostId = self::resolveLiveTarget($commentActId);
        if ($parentPostId === null) {
            return $notFound;
        }

        // F-461: the PARENT post's group facts, read once for both gates
        // below. Unreadable reads as an unknown comment.
        $groupFacts = PostGroupFactsRepository::forPost($parentPostId);
        if ($groupFacts === null) {
            return $notFound;
        }

        // §F-02 — the PARENT post's audience. A comment carries none of its
        // own, and the meta is already in hand here, so this needs no
        // second read. ⚠ `parent_act_id` of 0 means the parent post has no
        // activity row, which is a REAL value (the repository selects
        // COALESCE(pa.act_id, 0)) — see audienceAllows() for why that
        // SKIPS the gate rather than refusing.
        $parentActId = (int) ($meta->parent_act_id ?? 0);
        if ($parentActId > 0
            && !\BCC\Trust\Core\Services\FeedItemReportVisibility::audienceAllows(
                $userId,
                $parentActId,
                $parentPostId,
                $groupFacts
            )
        ) {
            return $notFound;
        }

        $post    = self::postRow($parentActId);
        $refusal = self::profilePostRefusal($userId, $parentActId, $post, $takingBackOwn, $profilePosts, self::NOT_FOUND_COMMENT);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($takingBackOwn) {
            return self::checkPost($userId, $parentPostId, self::NOT_FOUND_COMMENT, $groupFacts);
        }

        $postAuthorId = self::postAuthorId($post, $parentPostId);
        if (self::hiddenByItsAuthor($userId, $postAuthorId, $post)) {
            return $notFound;
        }

        return self::unlessBlocked(
            self::checkPost($userId, $parentPostId, self::NOT_FOUND_COMMENT, $groupFacts),
            $userId,
            $postAuthorId,
            (int) $meta->author_id,
            ProfilePostAccess::profileOwnerOf($post),
            self::NOT_FOUND_COMMENT
        );
    }

    /**
     * A post on somebody's profile, and a comment under it, follow that
     * profile as well: {@see ProfilePostAccess::maySee()}. Null for every
     * other post. A post whose row could not be read may be either: try again.
     *
     * Taking back one's own asks for the profile only, so that a block or a
     * suspension doesn't hold on to somebody's stoke.
     */
    private static function profilePostRefusal(
        int $userId,
        int $postActId,
        ?object $post,
        bool $takingBackOwn,
        bool $profilePosts,
        string $notFoundMessage
    ): ?WP_REST_Response {
        if ($post === null && $postActId > 0) {
            return self::unavailable();
        }
        if ($post === null || !ProfilePostAccess::isProfilePost($post)) {
            return null;
        }
        if (!$profilePosts) {
            return self::notFound($notFoundMessage);
        }

        $may = $takingBackOwn
            ? ProfilePostAccess::mayOpen($userId, ProfilePostAccess::profileOwnerOf($post))
            : ProfilePostAccess::maySee($userId, $post);

        return match ($may) {
            true  => null,
            false => self::notFound($notFoundMessage),
            null  => self::unavailable(),
        };
    }

    private const NOT_FOUND_COMMENT = 'Comment not found.';

    /**
     * A suspended member's post takes no reactions while the suspension
     * lasts, and neither do the comments under it. The rule, its exceptions
     * and its fail-open posture are
     * {@see ProfileAccess::suspendedAuthorsHiddenFrom()}.
     *
     * The same for an automatic watch post while its author hides their
     * watchlist: {@see WatchPostVisibility}.
     */
    private static function hiddenByItsAuthor(int $userId, int $postAuthorId, ?object $post): bool
    {
        return ProfileAccess::suspendedAuthorsHiddenFrom([$postAuthorId], $userId) !== []
            || ($post !== null && WatchPostVisibility::hiddenFromRow($post, $userId));
    }

    /** The POST's activity row; null when it has none ($postActId 0). */
    private static function postRow(int $postActId): ?object
    {
        return $postActId > 0 ? PeepSoActivityRepository::getById($postActId) : null;
    }

    /**
     * The post's author: the ACTIVITY's, as in the feeds. A comment whose
     * parent post has no activity row to ask falls back to the post's own
     * author.
     */
    private static function postAuthorId(?object $post, int $postId): int
    {
        $authorId = (int) ($post->act_user_id ?? 0);

        return $authorId > 0 ? $authorId : (int) get_post_field('post_author', $postId);
    }

    /**
     * Does a block, in either direction, keep this content from $userId? The
     * one rule for a thread: reading it, writing in it, reacting to it.
     *
     *   $postAuthorId     for EVERY viewer, as on the post's own page, which
     *                     has no exception for admins either.
     *   $commentAuthorId  not for a site admin, who reads the whole thread
     *                     (CommentService::listByFeedId() shows it to them).
     *   $profileOwnerId   set for a thread on somebody's profile: a block
     *                     between that member and the comment's author keeps
     *                     the comment from everybody but site admins.
     *
     * 0 for either means there is nobody to ask about. One read for both, and
     * none when signed out or when the viewer wrote the content themselves.
     *
     * Reporting does not ask this: a member can report someone they blocked.
     *
     * @return bool|null null = the blocks could not be read. That is not
     *         "no": a caller about to allow something answers a retryable
     *         503, and one already refusing keeps its refusal.
     */
    public static function blockedFrom(int $userId, int $postAuthorId, int $commentAuthorId = 0, int $profileOwnerId = 0): ?bool
    {
        if ($commentAuthorId > 0 && ProfileAccess::userIsExemptFromVisibility($userId)) {
            $commentAuthorId = 0;
        }
        $blocked = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($userId, [$postAuthorId, $commentAuthorId]);
        if ($blocked === [] && $profileOwnerId > 0 && $commentAuthorId > 0) {
            $blocked = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($profileOwnerId, [$commentAuthorId]);
        }

        return $blocked === null ? null : $blocked !== [];
    }

    /**
     * Whose blocks a comment list, or a comment count, applies: the
     * $hideBlockedFor of the repositories. 0 = nobody's, so everything is
     * shown: signed out, a site admin, or $seesAll (an announcement page's
     * operator, who moderates the thread). One rule for the list and the
     * count, so that a count says what its reader can open.
     */
    public static function hideBlockedFor(int $viewerId, bool $seesAll = false): int
    {
        return $seesAll || $viewerId <= 0 || ProfileAccess::userIsExemptFromVisibility($viewerId) ? 0 : $viewerId;
    }

    /**
     * The gate's last step. $refusal is what every other check answered.
     *
     * A block answers the caller's own not-found, over a "join the group" too:
     * that sentence would confirm the post. Blocks that cannot be read never
     * replace a refusal; they are a retryable 503 only where the reaction
     * would otherwise have been allowed.
     */
    private static function unlessBlocked(
        ?WP_REST_Response $refusal,
        int $userId,
        int $postAuthorId,
        int $commentAuthorId,
        int $profileOwnerId,
        string $notFoundMessage
    ): ?WP_REST_Response {
        if ($refusal !== null && $refusal->get_status() === 404) {
            return $refusal;
        }

        $blocked = self::blockedFrom($userId, $postAuthorId, $commentAuthorId, $profileOwnerId);
        if ($blocked === true) {
            return self::notFound($notFoundMessage);
        }
        if ($refusal === null && $blocked === null) {
            return self::unavailable();
        }

        return $refusal;
    }

    private static function unavailable(): WP_REST_Response
    {
        return ApiResponse::error('bcc_unavailable', 'We could not complete this right now. Please try again.', 503);
    }

    /**
     * The wp_post that gates an interaction with `$actId`, or NULL when the
     * act is not something anyone may still interact with: unknown, off the
     * feed allowlist, or NOT LIVE (F-265).
     *
     * Not live = the post (or, for a comment, its parent post) is trashed or
     * unpublished, or is moderation-hidden, or the comment itself is hidden.
     * Such a post is gone from every feed and its permalink 404s, so a
     * reaction, stoke or helpful-mark on it, and the bell that would follow,
     * must be refused the same way. The rule is
     * {@see FeedItemReportVisibility::isLiveWith()}, shared with the comment
     * routes and NotificationDispatcher.
     *
     * Membership is NOT checked here ({@see checkPost()} does that), so a
     * caller with no viewer (a notification) can use it as-is.
     *
     * @param bool $profilePosts also resolve a post on somebody's profile
     */
    public static function resolveLiveTarget(int $actId, bool $profilePosts = false): ?int
    {
        if ($actId <= 0) {
            return null;
        }
        $hidden = Plugin::instance()->hiddenActivityRepository();

        $comment = Plugin::instance()->commentRepository()->getCommentMeta($actId);
        if ($comment !== null) {
            $parentPostId = (int) $comment->parent_post_id;
            // A comment hanging off a trashed/draft parent is not reachable
            // on any feed, so it is "not found" too. (getCommentMeta only
            // answers for a PUBLISHED comment.)
            if ($parentPostId <= 0 || get_post_status($parentPostId) !== 'publish') {
                return null;
            }
            // F-265: nor one under a moderation-hidden parent, nor a hidden
            // comment. 0 = parent act not resolvable: nothing to look up.
            $parentActId = (int) ($comment->parent_act_id ?? 0);
            if (($parentActId > 0 && $hidden->exists($parentActId)) || $hidden->exists($actId)) {
                return null;
            }
            return $parentPostId;
        }

        $modules = \BCC\Core\Feed\FeedItemNormalizer::publicFeedModuleIds();
        if ($profilePosts) {
            $modules[] = \BCC\Core\Feed\FeedItemNormalizer::PROFILE_POST_MODULE_ID;
        }
        $row = PeepSoActivityRepository::getById($actId, $modules);
        if ($row === null) {
            return null;
        }
        $postId = (int) $row->act_external_id;
        if ($postId <= 0) {
            return null;
        }
        if (get_post_type($postId) === self::COMMENT_POST_TYPE) {
            // A comment act getCommentMeta() could not resolve to a
            // published parent. Never gate it on its own post row.
            return null;
        }
        if (!\BCC\Trust\Core\Services\FeedItemReportVisibility::isLiveWith($row, $hidden)) {
            return null;
        }

        return $postId;
    }

    /**
     * §F-02 — may this viewer see the POST behind this act at all?
     *
     * Without this, anyone holding a feed id could react to, stoke or
     * helpful-mark a followers-only or only-me post, and ring its author's
     * bell from content they were never shown. The rule itself is
     * {@see FeedItemReportVisibility::audienceAllows()}, which reuses
     * bcc-core's single SQL predicate — there is no second ladder here.
     *
     * ⚠ A COMMENT act is judged on its PARENT POST's act row, never its
     * own: the predicate reads `act_access`, and a comment does not
     * meaningfully carry one.
     *
     * ⚠⚠ AN UNRESOLVABLE PARENT ACT SKIPS THIS GATE, deliberately. It is a
     * KNOWN, ACCEPTED narrowing rather than an oversight, so here is
     * exactly what it costs.
     *
     * `CommentRepository::getCommentMeta()` selects
     * `COALESCE(pa.act_id, 0)` over a LEFT JOIN matching on BOTH
     * `act_external_id` AND `act_comment_module_id`, so 0 means "no
     * activity row matched that PAIR" — which is two different situations:
     *
     *   - the parent post genuinely has no activity row. Then it is in no
     *     feed and has no permalink, so the disclosure this gate closes
     *     does not exist for it, and refusing would only break ordinary
     *     interactions.
     *   - the MODULE half of the join did not match, in which case the
     *     parent activity DOES exist and may well be feed-visible. This
     *     one is a real, if narrow, gap: on such a comment a viewer who
     *     may not see the parent post can still stoke or helpful-mark it.
     *
     * The second case is why this is a trade and not a free pass. It is
     * accepted because these are WRITE paths — no post content and no
     * thread is disclosed, only interaction counts — because the
     * membership gate still applies (a closed-group comment is still
     * refused), and because failing closed would break interaction for the
     * first case, which is the one the repository's own docblock calls
     * "unresolvable".
     *
     * ⛔ Do NOT flip this to a refusal, or widen it, without first
     * measuring how often that module half fails in production. If it is
     * ~never, failing closed is strictly better and should be the
     * decision; this note exists so whoever checks need not re-derive the
     * question. `testAnUnresolvableParentActSkipsTheGate` pins the current
     * behaviour either way, so a change there is a conscious one.
     *
     * ⚠ Costs one extra indexed read by act id on these write paths. That
     * is the price of asking bcc-core's predicate instead of restating it;
     * restating it is what §11 forbids and what drifts.
     *
     * @param int $postActId the POST's act (a comment's parent's), 0 when it has none
     * @phpstan-param PostGroupFacts $groupFacts `$postId`'s facts, as check() read them
     */
    private static function audienceAllows(int $userId, int $postActId, int $postId, array $groupFacts): bool
    {
        if ($postActId <= 0) {
            return true; // cannot ask; see the docblock
        }

        return \BCC\Trust\Core\Services\FeedItemReportVisibility::audienceAllows(
            $userId,
            $postActId,
            $postId,
            $groupFacts
        );
    }

    private const NOT_FOUND_POST = 'Post not found.';

    private static function notFound(string $message = self::NOT_FOUND_POST): WP_REST_Response
    {
        return ApiResponse::error('bcc_not_found', $message, 404);
    }

    /**
     * Same membership gate as check(), but keyed by a resolved parent
     * wp_post ID rather than an activity id. Comment-stoke uses this: a
     * comment's own activity row carries no `peepso_group_id`, so the
     * gate must resolve membership off the PARENT post the comment hangs
     * under (its `act_comment_object_id`).
     *
     * ⚠ EXISTENCE ORACLE (F-163). resolveGroupAccess() returns null for
     * "no such group" AND for "secret group, viewer not a member". That must
     * read as NOT FOUND, byte-identical to the caller's own unknown-id 404.
     * A "join the group" 403 there would confirm a secret group's post or
     * comment exists. The 403 stays for closed and open groups, whose
     * existence is public.
     *
     * $notFoundMessage is the caller's OWN unknown-id message, so the bodies
     * match exactly. The comment routes say "Comment not found." for an
     * unknown comment, so they pass that.
     *
     * ⚠⚠ F-461: "is this a group post" is read through
     * {@see PostGroupFactsRepository}, never get_post_meta(): a read that
     * cannot be trusted answers the caller's own not-found.
     *
     * @param array<string, mixed>|null $groupFacts `$postId`'s facts when
     *        the caller already read them; null reads them here.
     * @phpstan-param PostGroupFacts|null $groupFacts
     */
    public static function checkPost(
        int $userId,
        int $postId,
        string $notFoundMessage = self::NOT_FOUND_POST,
        ?array $groupFacts = null
    ): ?WP_REST_Response {
        if ($postId <= 0) {
            return null;
        }

        $groupFacts ??= PostGroupFactsRepository::forPost($postId);
        if ($groupFacts === null) {
            return self::notFound($notFoundMessage);
        }

        $groupId = (int) $groupFacts['group_raw'];
        if ($groupId <= 0) {
            // Not a group-scoped post — no membership gate (PeepSo's own
            // block-by-author rules still apply downstream).
            return null;
        }

        $access = Plugin::instance()->groupsService()->resolveGroupAccess($userId, $groupId);
        if ($access === null) {
            // Missing group, or SECRET + non-member: indistinguishable from
            // an id that does not exist.
            return self::notFound($notFoundMessage);
        }
        if ($access['isMember'] !== true) {
            return ApiResponse::error(
                'bcc_permission_denied',
                'Join the group to react here.',
                403
            );
        }

        return null;
    }
}
