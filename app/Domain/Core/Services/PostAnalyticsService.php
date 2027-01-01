<?php

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PeepSoReactionRepository;
use BCC\Trust\Core\Repositories\PostEngagementRepository;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Core\Support\PostReachDisclosure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-324 — the owner-only analytics read for one post.
 *
 * ── THREE SYSTEMS, NEVER BLENDED ─────────────────────────────────────
 * The product requirement is explicit: REACH, ENGAGEMENT and TRUST stay
 * separate in data, API and UI, and there is never a composite score. This
 * service returns three independent sections, each with its own
 * `available` flag, and computes no overall number of any kind.
 *
 * Nothing crosses: Reach never feeds Engagement or Trust, and Trust feeds
 * nothing. There is no engagement rate: it needs a number of different
 * readers, and none is kept (owner decision, 2027-01-01).
 *
 * ── TRUST IS NOT PER-POST, BY DECISION ───────────────────────────────
 * `trust` always returns `available: false`. Attestations target
 * `user_profile` / `validator_card` / `project_card` / `creator_card` —
 * there is no activity-post target kind — and per-post vouching previously
 * existed and was deliberately migrated away with its table dropped. So
 * this is not a gap to fill later: showing profile-level trust inside a
 * post panel would imply the post caused it. The UI says trust is earned on
 * your profile, not per post.
 *
 * ── ⚠⚠ ID DISCIPLINE ────────────────────────────────────────────────
 * This method takes an **act_id**. Four of the five reads want that id; the
 * comment count is the exception and wants the post's **wp_posts.ID**
 * (`act_external_id`), because `peepso_activities.act_comment_object_id`
 * stores the parent's wp_post id. Getting it wrong returns a confident
 * zero rather than an error, so the resolution happens once, here, from the
 * activity row — never by passing whichever id is in scope.
 *
 * @phpstan-type ReachTotals array{
 *     views: int,
 *     by_source: array<string, array{views: int}>
 * }
 *
 * @package BCC_Trust
 * @subpackage Services
 * @since F-324 post analytics V1 (2026-11-12)
 */
final class PostAnalyticsService
{
    /**
     * The ONE owner rule for a post's analytics: may $viewerId read the
     * analytics of a post whose author is $authorId?
     *
     * $authorId is the activity's `act_user_id`, which bcc-core reads as
     * `wp_posts.post_author`, and which is the FeedItem's `author.id`.
     *
     * ⚠ Two callers, and they must not drift apart:
     *   · forOwner() below, the gate;
     *   · FeedHydrationPipeline::hydrateViewerPermissions(), which answers
     *     `permissions.can_view_analytics` on every FeedItem the feed
     *     pipeline hydrates. The profile Blog tab (BlogService::getUserBlog)
     *     does not run it, so the key is absent there, as are can_report and
     *     can_delete. A client reads it before it shows the stats panel, and
     *     never compares the author with the viewer itself.
     * A "yes" where the route answers 404 shows a panel that always fails to
     * load; a "no" where it answers 200 hides one that works.
     *
     * The author only. There is NO administrator bypass, unlike
     * `can_delete`: the route has none. Anonymous (0) is never an owner, so
     * an unknown author (0) never matches a logged-out viewer (0).
     */
    public static function isOwner(int $authorId, int $viewerId): bool
    {
        return $viewerId > 0 && $authorId === $viewerId;
    }

    /**
     * Analytics for a post the viewer authored.
     *
     * @return array{error: string, message: string}|array{
     *     act_id: int,
     *     reach: array<string, mixed>,
     *     engagement: array<string, mixed>,
     *     trust: array{available: bool, reason: string}
     * }
     */
    public function forOwner(int $actId, int $viewerId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // ⚠⚠ EXISTENCE ORACLE (F-47 posture). Every non-success outcome below
        // is the SAME 404: a bad id, an id with no post, and someone else's
        // post are byte-identical to a caller.
        //
        // An earlier revision returned 403 for a foreign post, on the
        // reasoning that a post's existence is already public. That
        // reasoning was WRONG for this codebase: secret-group posts,
        // §F-02-private posts and moderation-hidden posts are precisely the
        // cases where existence is NOT public, so a 403/404 split would tell
        // a viewer that a post they cannot see exists. `PostsService::deletePost`
        // carries the same warning for the same reason.
        //
        // Making the two indistinguishable is better than wording the
        // distinction carefully: there is nothing for the caller to DO with
        // "it exists but isn't yours" on an analytics read, so the
        // distinction has no value to trade against the leak. It also means
        // this endpoint needs no visibility check of its own to be safe —
        // the property holds by construction.
        if ($actId <= 0) {
            return self::notFound();
        }

        $activity = PeepSoActivityRepository::getById($actId);
        // ⚠ A COMMENT act id passes the module check (PeepSo stores
        // act_module_id = 1 on a comment, as on a status post). Owner
        // analytics is a POST surface; a comment has no reach row, so this
        // would answer an all-zero report for an id that is not a post.
        if ($activity === null
            || !FeedItemGate::isFeedModule($activity->act_module_id ?? null)
            || FeedItemGate::isCommentAct($actId)
        ) {
            return self::notFound();
        }

        if (!self::isOwner((int) $activity->act_user_id, $viewerId)) {
            return self::notFound();
        }

        // Resolved ONCE, from the activity row — see the ID DISCIPLINE note.
        $wpPostId = (int) ($activity->act_external_id ?? 0);

        return [
            'act_id'     => $actId,
            'reach'      => $this->reachSection(PostReachRepository::reachForPost($actId)),
            'engagement' => $this->engagementSection($actId, $wpPostId),
            'trust'      => [
                'available' => false,
                'reason'    => 'trust_is_profile_scoped',
            ],
        ];
    }

    /**
     * The single not-found answer.
     *
     * ⚠ One method, so the three call sites CANNOT drift apart into
     * distinguishable responses. If a future change needs to tell them
     * apart, that is a deliberate decision to make here — not something to
     * arrive at by editing one branch's message.
     *
     * @return array{error: string, message: string}
     */
    private static function notFound(): array
    {
        return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
    }

    /**
     * REACH. `available: false` when the read failed — never zeros, because
     * "nobody read it" and "the query broke" must not look the same.
     *
     * The total is exact. Each source row goes through the author's
     * per-source floor (PostReachDisclosure::ownerBySource, owner decision
     * 2026-12-08): a figure under 5 is `null` and named in the row's
     * `below_floor`, and the rows come in display order.
     *
     * @phpstan-param ReachTotals|null $reach
     * @return array<string, mixed>
     */
    private function reachSection(?array $reach): array
    {
        if ($reach === null) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'views'     => $reach['views'],
            'by_source' => PostReachDisclosure::ownerBySource($reach['by_source']),
        ];
    }

    /**
     * ENGAGEMENT: reactions + comments + reposts + saves.
     *
     * Reactions and comments come from the existing readers rather than new
     * queries (§11); only reposts and saves needed a new one.
     *
     * ⚠ Each count can be null (unknown) independently — a missing PeepSo
     * table, a failed read. A null count is reported as null, and the section
     * says which counts it could not read.
     *
     * @return array<string, mixed>
     */
    private function engagementSection(int $actId, int $wpPostId): array
    {
        $reactions = $this->reactionCount($actId);
        $comments  = $this->commentCount($wpPostId);
        $reposts   = PostEngagementRepository::repostCount($actId);
        $saves     = PostEngagementRepository::saveCount($actId);

        $counts = [
            'reactions' => $reactions,
            'comments'  => $comments,
            'reposts'   => $reposts,
            'saves'     => $saves,
        ];

        $unreadable = array_keys(array_filter($counts, static fn ($v): bool => $v === null));

        // Available unless EVERY count is unreadable. (An earlier revision
        // compared a list of keys against the count map — two shapes that
        // can never be equal, so it always said "available".)
        return [
            'available'  => count($unreadable) < count($counts),
            'unreadable' => $unreadable,
            'reactions'  => $reactions,
            'comments'   => $comments,
            'reposts'    => $reposts,
            'saves'      => $saves,
        ];
    }

    /**
     * Total reactions of every type.
     *
     * ⚠ Returns int, NOT ?int, unlike every sibling count here. That is not
     * an oversight: `countsByActId()` returns `[]` both for "no reactions"
     * and for an unreadable table, so this genuinely cannot report "unknown"
     * — see the note in the body. PHPStan flagged the nullable return as
     * unreachable, which is correct.
     *
     * @see PeepSoReactionRepository::countsByActId
     */
    private function reactionCount(int $actId): int
    {
        $byType = (new PeepSoReactionRepository())->countsByActId($actId);

        // That reader returns [] both for "no reactions" and for an
        // unreadable table, so it cannot distinguish them. Treating [] as
        // zero is the honest reading of its contract — it is documented as
        // returning counts, and its own defensive posture is zeros — so this
        // is 0, not null. Called out because every other count here can be
        // null.
        return array_sum(array_map('intval', $byType));
    }

    /** Visible comments on the post. ⚠ Keyed by wp_post id, not act_id. */
    private function commentCount(int $wpPostId): ?int
    {
        if ($wpPostId <= 0) {
            return null;
        }

        $map = (new CommentRepository())->countsByParentPostIds([$wpPostId]);

        // Absent key means zero by that reader's documented contract.
        return (int) ($map[$wpPostId] ?? 0);
    }
}
