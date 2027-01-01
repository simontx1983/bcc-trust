<?php
/**
 * CommentService — orchestrates list / create / delete for the
 * v1.5 hybrid PeepSo-proxy comments slice.
 *
 * Responsibilities (in scope):
 *   - Resolve feed_id → parent activity row.
 *   - Apply the holder-groups visibility gate (per-parent-post).
 *   - Enforce the per-user create-comment throttle.
 *   - Delegate writes to bcc-core's PeepSoCommentWriter.
 *   - Hydrate listed comments into the contract view-model.
 *   - Emit §A3 events (`bcc_comment_created`, `bcc_comment_deleted`)
 *     for downstream subscribers (notification dispatcher, future
 *     analytics).
 *
 * Out of scope (deferred):
 *   - Threading. PeepSo storage is flat at the (act_comment_object_id)
 *     index level even when its UI shows replies-to-replies — replies
 *     point at the root post via `act_comment_object_id`, with thread
 *     context conveyed by @-mentions in body. Surfacing that context
 *     in the BCC UI is V1.5+ work.
 *   - Edit. Delete + recreate is the V1 model. PeepSo's editcomment
 *     path exists but isn't wired through to BCC.
 *   - Per-comment reactions. Comments stay un-reactable in V1; the
 *     parent post's reaction rail is the only reaction surface.
 *
 * @package BCC\Trust\Core\Services
 * @since v1.5 (2026-05, hybrid PeepSo-proxy comments)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoCommentWriter;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Announcements\AnnouncementPageAccess;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Core\Support\PageClaimVisibility;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\WatchPostVisibility;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Repositories\StokeRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\AuthorBadgeResolver;
use BCC\Trust\Core\Services\Mentions\MentionExtractor;
use BCC\Trust\Core\Services\Mentions\MentionOverlayService;
use BCC\Trust\Core\Services\Mentions\MentionPolicy;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type CommentRow     from CommentRepository
 * @phpstan-import-type CommentMetaRow from CommentRepository
 * @phpstan-import-type ActivityRow    from PeepSoActivityRepository
 */
final class CommentService
{
    /** §D2-style cap mirroring status posts; PeepSo's own cap is 4000
     *  via site_status_limit but we tighten in BCC for the warmer
     *  social grammar — long essays belong in blog posts. */
    public const COMMENT_MAX_LENGTH = 2000;

    /** §3.3.12 — same per-post mention cap as PostsService. */
    public const MENTIONS_PER_COMMENT_MAX = 10;

    /** A read this answer depends on did not run: retryable (503). */
    private const THREAD_UNAVAILABLE = [
        'error'   => 'bcc_unavailable',
        'message' => 'Comments are temporarily unavailable. Please try again.',
    ];

    /**
     * Group-membership statuses that allow a viewer to read content
     * (posts and their comments) on a gated post. Mirrors the
     * semantics PeepSo's own activity stream applies (see
     * bcc-core's PeepSoGroupRepository::getMembershipStatus for the full enum
     * list).
     *
     * Public so cross-class consumers inside bcc-trust (notably
     * FeedRankingService::hydrateCommentCounts, which gates the
     * comment-count batch on viewer membership as defense-in-depth)
     * share one source of truth for the allowed-status set.
     *
     * @var list<string>
     */
    public const READ_ALLOWED_STATUSES = [
        'member',
        'member_owner',
        'member_manager',
        'member_moderator',
        'member_readonly',
    ];

    public function __construct(
        private readonly CommentRepository $commentRepo,
        private readonly MentionOverlayService $mentionOverlay,
        private readonly AuthorBadgeResolver $authorBadgeResolver,
        private readonly AttestationService $attestationService,
        private readonly StokeRepository $stokeRepo,
        private readonly UserMiniRepository $userMiniRepo,
        private ?FeedItemReportVisibility $visibility = null
    ) {
    }

    /**
     * F-274: the reasons PeepSo's add_comment() refuses that will not change
     * on a retry, checked with PeepSo's OWN rules in the same order:
     *
     *   1. the post's `peepso_disable_comments` meta → "turned off";
     *   2. `PeepSo::check_permissions($owner, PERM_COMMENT, $author)`: the
     *      owner's block list and comment privacy → a generic "can't comment
     *      here" that does not say which (a block must not be confirmed).
     *
     * Null when neither applies (or PeepSo is not loaded; the write then
     * runs and refuses on its own, as before).
     *
     * F-482: a `peepso_disable_comments` row that cannot be READ is not
     * "comments on": `bcc_unavailable` (503), retryable, no throttle slot
     * spent, nothing written.
     *
     * @return array{error: string, message: string}|null
     */
    private static function permanentCommentRefusal(int $parentPostId, int $ownerId, int $authorId): ?array
    {
        // Through bcc-core's guarded post-meta read (ProbesReads, never
        // get_post_meta()). Any row that is non-empty and not '0' turns
        // comments off (PeepSo's own truthiness; the strictest duplicate wins).
        $setting = PostMetaRepository::valuesOrUnknown([$parentPostId], ['peepso_disable_comments']);
        if ($setting === null) {
            return ['error' => 'bcc_unavailable', 'message' => 'Could not check this post\'s comment settings. Try again.'];
        }
        foreach ($setting[$parentPostId]['peepso_disable_comments'] ?? [] as $value) {
            if ($value !== '' && $value !== '0') {
                return ['error' => 'bcc_forbidden', 'message' => 'Comments are turned off for this post.'];
            }
        }
        if (class_exists('PeepSo')
            && $ownerId > 0
            && \PeepSo::check_permissions($ownerId, \PeepSo::PERM_COMMENT, $authorId) === false
        ) {
            return ['error' => 'bcc_forbidden', 'message' => "You can't comment on this post."];
        }

        return null;
    }

    /**
     * F-47: the "can this viewer see this post at all" rule, shared with
     * content reports and the feeds ({@see FeedItemReportVisibility::canSee()}).
     * Injected by tests; built lazily in production (no Plugin.php wiring
     * change), exactly as ContentReportService does.
     */
    private function visibility(): FeedItemReportVisibility
    {
        return $this->visibility ??= new FeedItemReportVisibility(
            \BCC\Trust\Core\Plugin::instance()->groupsService(),
            \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()
        );
    }

    /**
     * ⚠ EXISTENCE ORACLE (F-47). Called only once the membership gate has
     * already refused. A post the viewer cannot see at all (a secret group,
     * or a members-only post in a group they are not in) answers EXACTLY like
     * a missing id, so the refusal never confirms the post exists. Only a
     * post the viewer can see keeps the 403, whose hint ("join the group")
     * reveals nothing they don't already know. A post by a member blocked
     * either way is not one they can see (GroupInteractionGate::blockedFrom()).
     *
     * @param  array{error: string, message: string} $forbidden
     * @return array{error: string, message: string}
     */
    private function refuseParent(int $viewerId, object $parent, array $forbidden): array
    {
        if (!$this->visibility()->canSee($viewerId, $parent)
            || GroupInteractionGate::blockedFrom($viewerId, (int) ($parent->act_user_id ?? 0)) === true
        ) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }

        return $forbidden;
    }

    /**
     * The post whose comment thread this viewer may read, or the refusal.
     *
     * One rule for listing a thread and for a site administrator deleting a
     * comment in it: what they can delete is what they can read.
     *
     * @return object|array{error: string, message: string} the post's activity row, or the refusal
     * @phpstan-return ActivityRow|array{error: string, message: string}
     */
    private function openThread(int $actId, int $viewerId): object|array
    {
        $parent = $this->threadBeforeBlocks($actId, $viewerId);
        if (is_array($parent)) {
            return $parent;
        }

        // Asked last, so blocks that cannot be read never answer instead of a
        // refusal above.
        $blocked = GroupInteractionGate::blockedFrom($viewerId, (int) ($parent->act_user_id ?? 0));
        if ($blocked === true) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }
        if ($blocked === null) {
            return self::THREAD_UNAVAILABLE;
        }

        return $parent;
    }

    /**
     * Whose comment this is, when `$reporterId` may report it, else null: it
     * is no comment, it is gone or hidden, its thread is not one they may
     * read, or that could not be checked.
     *
     * Blocks are left out on purpose: they don't stop a report, as with posts
     * ({@see FeedItemReportVisibility}).
     */
    public function reportableAuthorId(int $commentActId, int $reporterId): ?int
    {
        $meta = $this->commentRepo->getCommentMeta($commentActId);
        if ($meta === null || self::hiddenByModeration($commentActId) !== false) {
            return null;
        }
        $thread = $this->threadBeforeBlocks((int) ($meta->parent_act_id ?? 0), $reporterId);

        return is_array($thread) ? null : (int) $meta->author_id;
    }

    /** Is this a kind of post that has a comment thread? A feed item, or a post on a profile. */
    private static function takesComments(object $post): bool
    {
        return FeedItemGate::isFeedModule($post->act_module_id ?? null) || ProfilePostAccess::isProfilePost($post);
    }

    /**
     * A post on somebody's profile is for whoever sees it there
     * ({@see ProfilePostAccess::maySee()}). Null for a viewer who does, and
     * for every other post.
     *
     * @return array{error: string, message: string}|null
     */
    private static function profilePostWithheld(object $post, int $viewerId): ?array
    {
        if (!ProfilePostAccess::isProfilePost($post)) {
            return null;
        }

        return match (ProfilePostAccess::maySee($viewerId, $post)) {
            true  => null,
            false => ['error' => 'bcc_not_found', 'message' => 'Post not found.'],
            null  => self::THREAD_UNAVAILABLE,
        };
    }

    /**
     * {@see openThread()} without the reader's blocks. ⚠ Under a post on a
     * profile the blocks count here too: they decide who sees the post.
     *
     * @return object|array{error: string, message: string}
     * @phpstan-return ActivityRow|array{error: string, message: string}
     */
    private function threadBeforeBlocks(int $actId, int $viewerId): object|array
    {
        $parent = PeepSoActivityRepository::getById($actId);
        // F-265: a deleted (trashed) or moderation-hidden post is gone from
        // every feed and its permalink; its thread is too. Same answer as an
        // unknown id, for every viewer, before any membership check.
        if ($parent === null
            || !self::takesComments($parent)
            // A COMMENT act id passes the module check: PeepSo stores the
            // same act_module_id on a comment as on a status post. Without
            // this, a comment could be used as a comment PARENT.
            || FeedItemGate::isCommentAct($actId, $this->commentRepo)
            || !$this->visibility()->isLive($parent)
            // A SECRET page's announcement, for a viewer the page does not
            // admit: gone from their feeds and permalink, so its thread too.
            || !AnnouncementPageAccess::mayViewerSeeRow($parent, $viewerId)
            // A `page_claim` post, for anyone but its own claimant: withheld
            // from their feeds and permalink, so its thread too.
            //
            // ⚠⚠ IT BELONGS IN THIS BLOCK AND NOT BELOW. A thread whose
            // post is withheld must answer exactly as an unknown id does,
            // for every viewer, before any membership check — the access
            // gate's own refusal below says more than this rule allows.
            // That is what this block is for, and why the secret page's
            // announcement sits in it too.
            || PageClaimVisibility::hiddenFromRow($parent, $viewerId)
            // An automatic watch post while its author hides their watchlist:
            // gone from the feeds and its permalink, so its thread too.
            || WatchPostVisibility::hiddenFromRow($parent, $viewerId)
            // A suspended member's post, while the suspension lasts: gone
            // from the feeds and its permalink, so its thread too.
            || ProfileAccess::suspendedAuthorsHiddenFrom([(int) ($parent->act_user_id ?? 0)], $viewerId) !== []) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }
        $withheld = self::profilePostWithheld($parent, $viewerId);
        if ($withheld !== null) {
            return $withheld;
        }
        $parentPostId = (int) $parent->act_external_id;

        $gate = $this->gateForParent($viewerId, $parentPostId, $actId);
        if (!$gate['can_read']) {
            return $this->refuseParent(
                $viewerId,
                $parent,
                ['error' => 'bcc_forbidden', 'message' => 'You do not have access to this discussion.']
            );
        }

        return $parent;
    }

    /**
     * List comments on the given feed item with cursor pagination.
     *
     * Auth posture: anonymous viewers can list comments on
     * non-gated posts. Gated posts require the viewer to be a
     * member of the parent post's group; non-members get
     * `bcc_forbidden` so the drawer can surface a "Join group to
     * read comments" hint.
     *
     * Blocks count in both directions: the thread of a post by a member
     * blocked either way answers as an unknown post, and under any other post
     * the comments of blocked members are left out, for everyone but a site
     * admin. A reply to a comment that is left out stays, at the top level.
     * On somebody's profile, the owner's blocks count for every reader.
     *
     * @return array{
     *   ok: true,
     *   items: list<array<string, mixed>>,
     *   next_cursor: string|null
     * }|array{error: string, message: string}
     */
    public function listByFeedId(
        string $feedId,
        int $viewerId,
        string $sort,
        ?string $cursor,
        int $limit
    ): array {
        $sort  = self::normalizeSort($sort);
        $actId = self::parseFeedId($feedId);
        if ($actId === null) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid feed_id.'];
        }

        $parent = $this->openThread($actId, $viewerId);
        if (is_array($parent)) {
            return $parent;
        }
        $parentPostId   = (int) $parent->act_external_id;
        $hideBlockedFor = GroupInteractionGate::hideBlockedFor($viewerId);
        $profileOwnerId = ProfilePostAccess::profileOwnerOf($parent);

        [$cursorKey, $cursorActId] = self::decodeCursor($cursor ?? '', $sort);

        try {
            $rows = $this->commentRepo->listByParentPostId(
                $parentPostId,
                $sort,
                $cursorKey,
                $cursorActId,
                $limit,
                $hideBlockedFor,
                $profileOwnerId
            );
        } catch (RepositoryReadFailure) {
            // Never an empty thread: that looks entirely normal.
            return self::THREAD_UNAVAILABLE;
        }

        // Batch-resolve author badge fields (reputation_tier,
        // rank_label, reputation_tier) for every author on the page in
        // ONE query — avoids N+1 inside shapeCommentRow when a page
        // has up to PER_PAGE_MAX=50 comments. The map is empty when
        // there are no rows; shapeCommentRow falls through with absent
        // fields per its contract.
        $authorIds = [];
        foreach ($rows as $row) {
            $aid = (int) $row->author_id;
            if ($aid > 0) {
                $authorIds[$aid] = true;
            }
        }
        $badgeMap = $authorIds === []
            ? []
            : $this->authorBadgeResolver->resolveForUsers(array_keys($authorIds));

        // Batch the viewer's per-author vouch state + can-vouch permission for
        // the byline Vouch toggle on commenter names — ONE bounded IN-list read
        // across the page's distinct authors (anon → empty map, fields omitted).
        $vouchMap = $authorIds === []
            ? []
            : $this->attestationService->getViewerVouchStateForAuthors($viewerId, array_keys($authorIds));

        // Canonical §B6 handles for the page's authors — ONE bounded
        // IN-list read (bcc_handle preferred, user_login fallback) so
        // comment bylines emit the same route-resolvable handle the feed
        // does. Raw user_login (e.g. PeepSo's `u_`-prefixed logins) can
        // 404 through the /u/{handle} route patterns.
        $handleMap = $authorIds === []
            ? []
            : $this->resolveHandlesForAuthors(array_keys($authorIds));

        // Avatars: one cached bulk resolve for the whole page instead of a
        // per-comment get_avatar_url (which recomputes PeepSo's per-user
        // resolution every request and misses the avatar-change bust hook).
        $avatarMap = $authorIds === []
            ? []
            : \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrlBulk(array_keys($authorIds));

        // Per-comment stoke state. The public count now rides inline on
        // each row (`stoke_total`, computed in the list query so top/
        // relevant can sort on it), so only the viewer's own stoked set
        // needs a separate bounded IN-list read (authed only).
        $commentActIds = [];
        foreach ($rows as $row) {
            $cid = (int) $row->act_id;
            if ($cid > 0) {
                $commentActIds[] = $cid;
            }
        }
        $viewerStoked = ($commentActIds === [] || $viewerId <= 0)
            ? []
            : $this->stokeRepo->viewerStokedActIds($viewerId, $commentActIds);

        // The "Mark helpful" pair, one grouped read for the page. An empty map
        // = the read failed: the rows go without it, never with "0". A comment
        // on a profile takes no such mark.
        $helpfulMap = $commentActIds === [] || $profileOwnerId > 0
            ? []
            : (\BCC\Trust\Core\Plugin::instance()->helpfulMarkRepository()->statesByActIds($commentActIds, $viewerId) ?? []);

        // Batch-load attached media (§3.5) for the page's comment wp_posts
        // in ONE IN-list read, keyed by comment_post_id (= act_external_id).
        // Absent from the map → the row carries no media.
        $commentPostIds = [];
        foreach ($rows as $row) {
            $pid = (int) $row->comment_post_id;
            if ($pid > 0) {
                $commentPostIds[] = $pid;
            }
        }
        $mediaMap = $commentPostIds === []
            ? []
            : $this->commentRepo->mediaByCommentPostIds($commentPostIds);

        // §3.5 threading — batch the DIRECT-reply count for every comment on
        // the page in ONE IN-list read (keyed by parent comment act_id).
        // Absent → zero replies. Drives the frontend's "Follow the thread"
        // drill control past the visual-indent cap.
        $replyCountMap = $commentActIds === []
            ? []
            : $this->commentRepo->replyCountsByParentActIds($parentPostId, $commentActIds, $hideBlockedFor, $profileOwnerId);

        // The texts with their mentions (§3.3.12), one lookup for the page.
        $textMap = [];
        foreach ($rows as $row) {
            $textMap[(int) $row->act_id] = (string) $row->body;
        }
        $textMap = $textMap === [] ? [] : $this->mentionOverlay->forTexts($textMap);

        $deletesAny = self::isSiteAdmin($viewerId) || ($viewerId > 0 && $viewerId === $profileOwnerId);

        $items   = [];
        $lastRow = null;
        foreach ($rows as $row) {
            $aid   = (int) $row->author_id;
            $cid   = (int) $row->act_id;
            $badge = $badgeMap[$aid] ?? null;
            $vouch = $vouchMap[$aid] ?? null;
            $stoke = [
                'stoke_count'       => (int) $row->stoke_total,
                'viewer_has_stoked' => $viewerStoked[$cid] ?? false,
            ];
            $media = $mediaMap[(int) $row->comment_post_id] ?? null;
            $items[] = $this->shapeCommentRow($row, $viewerId, $feedId, $badge, $vouch, $stoke, $media, $handleMap[$aid] ?? null, $replyCountMap[$cid] ?? 0, $avatarMap[$aid] ?? null, $textMap[$cid] ?? null, $deletesAny, $helpfulMap[$cid] ?? null);
            $lastRow = $row;
        }

        $nextCursor = null;
        if (count($rows) === $limit && $lastRow !== null) {
            $nextCursor = self::encodeCursor($sort, $lastRow);
        }

        return [
            'ok'          => true,
            'items'       => $items,
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * Create a comment on the given feed item.
     *
     * Optional media (§3.5 `media` block) rides as ONE attachment — a
     * photo XOR a gif, never both. `$attachmentId` is an uploaded WP
     * attachment (via the shared `POST /blog/cover-image` route) the
     * author must own; `$gifUrl` is a remote Giphy CDN URL. Photo wins
     * if both are somehow supplied. The media is layered as a bcc
     * post-meta sidecar on the comment's own wp_post (single-graph rule;
     * PeepSo's write path is untouched — it's text-native).
     *
     * Optional `$parentId` (§3.5 threading, Slice 2) is the `comment_<n>`
     * id of the comment being replied to. It's validated to resolve to a
     * live comment on the SAME parent post, then stored as a bcc post-meta
     * sidecar (same single-graph pattern as media) — PeepSo comments are
     * flat, so the parent link lives in bcc meta and the frontend threads
     * the flat list client-side. Absent/empty → a top-level comment.
     *
     * @return array{
     *   ok: true,
     *   comment: array<string, mixed>
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function createComment(
        string $feedId,
        int $authorId,
        string $content,
        ?int $attachmentId = null,
        ?string $gifUrl = null,
        ?string $parentId = null
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // §M suspension-gate parity — participation writes opt out of
        // the suspension admin-bypass (Permissions::is_not_suspended
        // ($id, false)): a suspended member, admin included, cannot
        // comment. Gated once HERE (the authoritative layer both REST
        // callers route through) — mirrors PostsService's create paths.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($authorId, false)) {
            return ['error' => 'bcc_forbidden', 'message' => 'Your account is suspended.'];
        }

        $trimmed = trim($content);
        $hasMedia = $attachmentId !== null || ($gifUrl !== null && trim($gifUrl) !== '');
        if ($trimmed === '' && !$hasMedia) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Comment cannot be empty.'];
        }
        if (mb_strlen($trimmed) > self::COMMENT_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf('Comments cap at %d characters.', self::COMMENT_MAX_LENGTH),
            ];
        }

        // §3.3.12 — same write-time mention validation as PostsService.
        // Strict reject hidden/blocked/banned/private targets; cap
        // mention fanout at MENTIONS_PER_COMMENT_MAX before PeepSo's
        // Tags::after_save_comment dispatcher fires.
        $mentionError = self::validateMentions($authorId, $trimmed);
        if ($mentionError !== null) {
            return $mentionError;
        }

        $actId = self::parseFeedId($feedId);
        if ($actId === null) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid feed_id.'];
        }

        $parent = PeepSoActivityRepository::getById($actId);
        // F-265: a deleted (trashed) or moderation-hidden post is gone from
        // every feed and its permalink; its thread is too. Same answer as an
        // unknown id, for every viewer, before any membership check.
        if ($parent === null
            || !self::takesComments($parent)
            // A COMMENT act id passes the module check: PeepSo stores the
            // same act_module_id on a comment as on a status post. Without
            // this, a comment could be used as a comment PARENT.
            || FeedItemGate::isCommentAct($actId, $this->commentRepo)
            || !$this->visibility()->isLive($parent)
            // A SECRET page's announcement, for an author the page does not
            // admit: the same 404 as the thread above.
            || !AnnouncementPageAccess::mayViewerSeeRow($parent, $authorId)
            // A `page_claim` post, for anyone but its own claimant: the same
            // 404 as the thread above. Without it, the WRITE path would
            // confirm the post exists (and would let a stranger comment on
            // a claim they cannot read), while the read path answered 404.
            || PageClaimVisibility::hiddenFromRow($parent, $authorId)
            // An automatic watch post while its author hides their watchlist:
            // the same 404 as the thread above.
            || WatchPostVisibility::hiddenFromRow($parent, $authorId)
            // A suspended member's post takes no comments while the
            // suspension lasts: the same 404 as the thread above.
            || ProfileAccess::suspendedAuthorsHiddenFrom([(int) ($parent->act_user_id ?? 0)], $authorId) !== []) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }
        $withheld = self::profilePostWithheld($parent, $authorId);
        if ($withheld !== null) {
            return $withheld;
        }
        $profileOwnerId = ProfilePostAccess::profileOwnerOf($parent);
        $parentPostId   = (int) $parent->act_external_id;
        // PeepSo stores act_module_id as SMALLINT. PeepSo's
        // get_activity_data($post_id, $module_id) looks up the parent
        // by the (post_id, module_id) pair; passing the wrong module
        // (e.g. defaulting to status=1 against a photo post=4)
        // returns null and add_comment refuses with FALSE.
        $parentModuleId = (int) $parent->act_module_id;

        $gate = $this->gateForParent($authorId, $parentPostId, $actId);
        if (!$gate['can_create']) {
            return $this->refuseParent(
                $authorId,
                $parent,
                ['error' => 'bcc_forbidden', 'message' => 'You do not have permission to comment here.']
            );
        }

        // A post by a member blocked either way: the same 404 as its thread.
        // Blocks that cannot be read ($unreadable) are answered only right
        // before the write, after every refusal that would have come anyway.
        $blocked = GroupInteractionGate::blockedFrom($authorId, (int) ($parent->act_user_id ?? 0));
        if ($blocked === true) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }
        $unreadable = $blocked === null;

        // On somebody's profile: the site-wide switch, and whether its owner
        // takes what others write.
        if ($profileOwnerId > 0) {
            $reason = ProfilePostAccess::commentRefusal($authorId, $profileOwnerId);
            if ($reason !== null) {
                return ProfilePostService::refusal($reason, $authorId, $profileOwnerId);
            }
        }

        // F-274: PeepSo's PERMANENT refusals, answered as what they are and
        // BEFORE the burst seatbelt below, so retrying a "no" never spends a
        // throttle slot. They used to surface only as add_comment() → FALSE,
        // mapped to 503 "Try again".
        $refusal = self::permanentCommentRefusal($parentPostId, (int) $parent->act_owner_id, $authorId);
        if ($refusal !== null) {
            return $refusal;
        }

        // Burst seatbelt — same rationale as PostsService::createStatus.
        // Tight enough to clip accidental flood / double-submit / scripted
        // burst; loose enough that humans never hit it. NOT a primary
        // defense — fires-in-logs is the signal to layer in §K1 abuse
        // gates. Constants live in includes/config/limits.php.
        $burstKey = "comment:{$authorId}:burst";
        if (!Throttle::allow(
            $burstKey,
            BCC_TRUST_RATE_LIMIT_COMMENT,
            BCC_TRUST_RATE_WINDOW_COMMENT
        )) {
            Logger::info('[CommentService] comment burst seatbelt fired', [
                'user_id' => $authorId,
                'limit'   => BCC_TRUST_RATE_LIMIT_COMMENT,
                'window'  => BCC_TRUST_RATE_WINDOW_COMMENT,
            ]);
            return ['error' => 'bcc_rate_limited', 'message' => 'Too fast. Wait a moment before commenting again.'];
        }

        // Resolve + validate the optional attachment BEFORE the PeepSo
        // write so a bad attachment / non-Giphy URL is rejected without
        // leaving an orphan comment behind. `$media` is the stored blob
        // (null when no attachment was sent).
        $mediaResult = $this->resolveMedia($authorId, $attachmentId, $gifUrl);
        if (isset($mediaResult['error'])) {
            return $mediaResult;
        }
        $media = $mediaResult['media'];

        // §3.5 threading — resolve + validate the optional parent comment
        // BEFORE the write so a bad/cross-post parent is rejected without
        // orphaning a comment. The parent must be a live comment on THIS
        // same parent post; replying across posts or to a deleted comment
        // is bcc_invalid_request. A comment the thread leaves out for this
        // member (hidden by moderation, or a block) answers as a deleted one.
        $parentActId = null;
        if ($parentId !== null && trim($parentId) !== '') {
            $parentActId = self::parseCommentId(trim($parentId));
            if ($parentActId === null) {
                return ['error' => 'bcc_invalid_request', 'message' => 'Invalid parent comment.'];
            }
            $parentMeta = $this->commentRepo->getCommentMeta($parentActId);
            if ($parentMeta === null) {
                return ['error' => 'bcc_invalid_request', 'message' => 'The comment you are replying to no longer exists.'];
            }
            $hidden  = self::hiddenByModeration($parentActId);
            $blocked = GroupInteractionGate::blockedFrom($authorId, 0, (int) $parentMeta->author_id, $profileOwnerId);
            if ($hidden === true || $blocked === true) {
                return ['error' => 'bcc_invalid_request', 'message' => 'The comment you are replying to no longer exists.'];
            }
            if ((int) $parentMeta->parent_post_id !== $parentPostId) {
                return ['error' => 'bcc_invalid_request', 'message' => 'You can only reply within the same discussion.'];
            }
            $unreadable = $unreadable || $hidden === null || $blocked === null;
        }

        if ($unreadable) {
            return self::THREAD_UNAVAILABLE;
        }

        $newCommentPostId = PeepSoCommentWriter::addComment($parentPostId, $authorId, $trimmed, $parentModuleId, $hasMedia);
        if ($newCommentPostId <= 0) {
            // PeepSo refused the write. The permanent refusals (comments
            // turned off, PERM_COMMENT incl. the owner's block list) were
            // answered above (F-274), so what is left is the parent's
            // activity row vanishing between our read and PeepSo's (a race)
            // or a write failure: genuinely worth a retry.
            Logger::info('[CommentService] PeepSo refused comment write', [
                'parent_act_id'  => $actId,
                'parent_post_id' => $parentPostId,
                'author_id'      => $authorId,
            ]);
            return ['error' => 'bcc_unavailable', 'message' => 'Could not post comment. Try again.'];
        }

        // §3.5 threading — stamp the parent link on the reply's own wp_post
        // BEFORE resolving the row, so the echoed create response carries
        // `parent_id` (getCommentRowByPostId reads it via the parent join)
        // and the optimistic frontend row keeps nesting under its parent.
        if ($parentActId !== null) {
            update_post_meta(
                $newCommentPostId,
                CommentRepository::PARENT_META_KEY,
                $parentActId
            );
        }

        // Resolve the freshly-written comment back to its canonical
        // CommentRow shape so the response matches the §3.5 contract
        // (id = "comment_<act_id>", parent feed_id echoed). PeepSo's
        // add_comment returned only the wp_post.ID — we look the
        // activity row up by act_external_id to get its act_id.
        $newRow = $this->commentRepo->getCommentRowByPostId($newCommentPostId);
        if ($newRow === null) {
            // Defensive: row should exist immediately — add_comment
            // wrote both wp_post and peepso_activities synchronously.
            // If it's somehow missing the response still must be
            // contract-shaped; surface bcc_unavailable so the client
            // refetches the list rather than caching a malformed row.
            Logger::error('[CommentService] new comment row not found post-write', [
                'comment_post_id' => $newCommentPostId,
                'author_id'       => $authorId,
            ]);
            return ['error' => 'bcc_unavailable', 'message' => 'Comment was saved but could not be confirmed. Refresh to see it.'];
        }

        // Stamp the attachment sidecar on the comment's own wp_post
        // (single-graph rule). Written after the PeepSo write returns the
        // comment's wp_post.ID; the batch read in listByFeedId picks it up
        // on subsequent loads, and we echo it on this create response.
        if ($media !== null) {
            update_post_meta(
                $newCommentPostId,
                CommentRepository::MEDIA_META_KEY,
                wp_slash((string) wp_json_encode($media))
            );
        }

        // Resolve the new author's badge fields directly — single-row
        // path, so the resolver's singleton helper is the right shape
        // (vs. an array detour that batchers don't need).
        $badge  = $this->authorBadgeResolver->resolveForUser($authorId);
        // Canonical handle for the echo row — same resolution the list
        // path batches, degenerate single-id case here.
        $handleMap = $this->resolveHandlesForAuthors([$authorId]);
        // A just-created comment has no stokes and no helpful marks yet —
        // emit the zero/false baseline so the response carries the same
        // shape as list rows.
        $shaped = $this->shapeCommentRow(
            $newRow,
            $authorId,
            $feedId,
            $badge,
            null,
            ['stoke_count' => 0, 'viewer_has_stoked' => false],
            $media,
            $handleMap[$authorId] ?? null,
            0,
            helpful: $profileOwnerId > 0 ? null : ['helpful_count' => 0, 'viewer_has_marked' => false]
        );

        // §A3 event — single emission per state change. Subscribers
        // (NotificationDispatcher, future analytics) attach independently.
        // ⚠ A comment on somebody's profile has an event of its own: it rings
        // the same bells, and it earns nothing, which whatever listens to
        // bcc_comment_created may assume.
        $newActId = (int) $newRow->act_id;
        if ($profileOwnerId > 0) {
            do_action('bcc_profile_post_comment_created', $authorId, $actId, $newActId, $newCommentPostId, $profileOwnerId);
        } else {
            do_action('bcc_comment_created', $authorId, $actId, $newActId, $newCommentPostId);
        }

        return [
            'ok'      => true,
            'comment' => $shaped,
        ];
    }

    /**
     * Delete a comment: the viewer's own, or, for a site administrator, any
     * comment in a thread they can read themselves ({@see openThread()}), or,
     * for the owner of a profile, any comment under a post on it.
     *
     * Nobody else: not the post's author and not a community's owner. A
     * comment outside their reach answers as a missing one.
     *
     * Removing somebody else's comment leaves an audit row, without the text.
     *
     * @return array{ok: true, comment_id: string}|array{error: string, message: string}
     */
    public function deleteComment(string $feedId, string $commentId, int $viewerId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        $parentActId = self::parseFeedId($feedId);
        if ($parentActId === null) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid feed_id.'];
        }
        $commentActId = self::parseCommentId($commentId);
        if ($commentActId === null) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid comment_id.'];
        }

        $meta = $this->commentRepo->getCommentMeta($commentActId);
        if ($meta === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Comment not found.'];
        }

        $isAuthor = (int) $meta->author_id === $viewerId;
        $isAdmin  = !$isAuthor && self::isSiteAdmin($viewerId);
        $parent   = $isAuthor || $isAdmin ? null : PeepSoActivityRepository::getById($parentActId);
        if ($isAdmin || ProfilePostAccess::profileOwnerOf($parent) === $viewerId) {
            $thread = $this->openThread($parentActId, $viewerId);
            if (is_array($thread) && $thread['error'] === 'bcc_unavailable') {
                return $thread;
            }
            if (is_array($thread) || (int) $thread->act_external_id !== (int) $meta->parent_post_id) {
                return ['error' => 'bcc_not_found', 'message' => 'Comment not found.'];
            }
            // The profile's owner deletes what they can see. What the thread
            // leaves out for them (as below) answers as a missing one.
            if (!$isAdmin) {
                $blocked = GroupInteractionGate::blockedFrom($viewerId, (int) ($thread->act_user_id ?? 0), (int) $meta->author_id, $viewerId);
                $hidden  = self::hiddenByModeration($commentActId);
                if ($blocked === true || $hidden === true) {
                    return ['error' => 'bcc_not_found', 'message' => 'Comment not found.'];
                }
                if ($blocked === null || $hidden === null) {
                    return self::THREAD_UNAVAILABLE;
                }
            }
        } elseif (!$isAuthor) {
            // F-47: someone else's comment on a post this viewer cannot see
            // (or under a feed_id that is not its parent) reads as
            // NOT FOUND, so comment ids cannot be probed for existence. So
            // does one the thread leaves out for this viewer (hidden by
            // moderation, or a block).
            if ($parent === null
                || (int) $parent->act_external_id !== (int) $meta->parent_post_id
                || !$this->visibility()->canSee($viewerId, $parent)
                || GroupInteractionGate::blockedFrom($viewerId, (int) ($parent->act_user_id ?? 0), (int) $meta->author_id, ProfilePostAccess::profileOwnerOf($parent)) === true
                || self::hiddenByModeration($commentActId) !== false
            ) {
                return ['error' => 'bcc_not_found', 'message' => 'Comment not found.'];
            }
            return ['error' => 'bcc_forbidden', 'message' => 'You can only delete your own comments.'];
        }

        $ok = PeepSoCommentWriter::deleteComment((int) $meta->comment_post_id);
        if (!$ok) {
            return ['error' => 'bcc_internal_error', 'message' => 'Could not delete comment.'];
        }

        if (!$isAuthor) {
            AuditLogger::log($isAdmin ? 'admin_delete_comment' : 'profile_owner_delete_comment', $commentActId, [
                'comment_post_id' => (int) $meta->comment_post_id,
                'parent_act_id'   => $parentActId,
                'author_id'       => (int) $meta->author_id,
            ], 'comment', $viewerId);
        }

        // §A3 event — the comment's wp_post ID rides along (4th arg,
        // mirroring how bcc_post_deleted carries $postId) because it is
        // the Rank evidence ledger's sourceId for sourceType 'comment'
        // (the bcc_comment_created ingest subscriber in Plugin.php
        // ingests $newCommentPostId) — the evidence-reversal subscriber
        // needs the same id to reverse it. The 5th says who deleted it, as
        // bcc_post_deleted's $mode does: the author ('owner'), an 'admin', or
        // the 'profile_owner'.
        do_action('bcc_comment_deleted', $viewerId, $parentActId, $commentActId, (int) $meta->comment_post_id, match (true) {
            $isAuthor => 'owner',
            $isAdmin  => 'admin',
            default   => 'profile_owner',
        });

        return ['ok' => true, 'comment_id' => $commentId];
    }

    /**
     * Whether moderation has hidden this comment, for the two routes that take
     * a comment by its id; the list and the counts leave it out themselves.
     *
     * @return bool|null null when it can't be read
     */
    private static function hiddenByModeration(int $commentActId): ?bool
    {
        $hidden = \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()->hiddenAmong([$commentActId]);

        return $hidden === null ? null : $hidden !== [];
    }

    /**
     * Who may delete other members' comments: the check that also shows them
     * every comment in a thread ({@see GroupInteractionGate::blockedFrom()}).
     */
    private static function isSiteAdmin(int $viewerId): bool
    {
        return ProfileAccess::userIsExemptFromVisibility($viewerId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Holder-groups gate
    // ──────────────────────────────────────────────────────────────────

    /**
     * Decide whether the viewer can read / create comments on the
     * given parent post.
     *
     * Non-gated posts (no `peepso_group_id` meta or zero) are NOT
     * automatically open: they still owe the post's own §F-02 AUDIENCE
     * ({@see FeedItemReportVisibility::audienceAllows()}). Before that
     * check this branch returned `can_read => true` unconditionally, so
     * anyone holding a feed id could read the thread — and the commenters
     * — on a followers-only or only-me post. Create still goes through
     * PeepSo's own permission check inside add_comment on top.
     *
     * ⚠ `$parentActId` is required, not optional: the audience rule reads
     * the ACT's `act_access`, and a default would have let a new caller
     * silently opt out of the gate.
     *
     * Gated posts → the community must be published and the viewer a
     * member. `member_readonly` can read but not create; banned / pending /
     * non-member cannot read. One membership read per call: GroupsService
     * answers both questions from it.
     *
     * @return array{can_read: bool, can_create: bool}
     */
    private function gateForParent(int $viewerId, int $parentPostId, int $parentActId): array
    {
        if ($parentPostId <= 0) {
            return ['can_read' => false, 'can_create' => false];
        }

        // ⚠⚠ F-461: "is this a group post" is read through
        // PostGroupFactsRepository, never get_post_meta(): a read that
        // cannot be trusted refuses, and closes the thread.
        $groupFacts = PostGroupFactsRepository::forPost($parentPostId);
        if ($groupFacts === null) {
            return ['can_read' => false, 'can_create' => false];
        }

        $groupId = (int) $groupFacts['group_raw'];
        if ($groupId <= 0) {
            // Not group-scoped, so no membership gate — but the post's own
            // §F-02 audience still decides. A refusal here reaches
            // refuseParent(), which answers the SAME `bcc_not_found` a
            // missing id gets, so the thread of a post this viewer may not
            // see is indistinguishable from a post that is not there.
            $visible = FeedItemReportVisibility::audienceAllows(
                $viewerId,
                $parentActId,
                $parentPostId,
                $groupFacts
            );
            return [
                'can_read'   => $visible,
                'can_create' => $visible && $viewerId > 0,
            ];
        }

        // Gated. Anonymous viewers always fail the gate on gated content.
        if ($viewerId <= 0) {
            return ['can_read' => false, 'can_create' => false];
        }

        // The community before the membership, as GroupInteractionGate::
        // checkPost() asks it: a community that is not published (an archived
        // Hall is one), is missing or can't be read has no context, and then
        // its members neither read nor write. refuseParent() turns that into
        // the unknown post's 404, because canSee() asks the same rule.
        $groups = \BCC\Trust\Core\Plugin::instance()->groupsService();
        $access = $groups->resolveGroupAccess($viewerId, $groupId);
        if ($access === null || !$access['isMember']) {
            return ['can_read' => false, 'can_create' => false];
        }

        return [
            'can_read'   => true,
            'can_create' => $groups->viewerCanAuthorInGroup($viewerId, $groupId),
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Shape helpers — Comment row → contract view-model
    // ──────────────────────────────────────────────────────────────────

    /**
     * Translate a CommentRepository row into the §3.x Comment
     * view-model. Per §A2 (no business logic on frontend), every
     * field on the response is server-resolved.
     *
     * `$badge` carries the pre-resolved rank-chip fields per author
     * (reputation_tier, reputation_tier_label, rank_label). Sprint 1
     * cohesion: comment rows now light the same AuthorBadge chip the
     * feed surfaces show. The fields are emitted on `author` when
     * `$badge` is non-null; missing-badge rows (resolver lookup
     * miss — should not happen on a normal page since we pre-fetch
     * the whole page in one query) gracefully degrade to the
     * pre-Sprint-1 shape, and the frontend's AuthorBadge suppresses
     * the chip line when rank_label is absent.
     *
     * @phpstan-param CommentRow $row Repository row matching the CommentRow shape.
     * @param string $parentFeedId  The parent post's `feed_<act_id>` string;
     *                              echoed back per §3.5 so the frontend can
     *                              re-resolve the parent without an extra
     *                              round-trip.
     * @param array{
     *   reputation_tier: string,
     *   reputation_tier_label: string,
     *   rank_label: string|null,
     *   member_state: string,
     * }|null $badge  Pre-resolved badge fields (see AuthorBadgeResolver).
     * @param array{viewer_attestation: array<string, mixed>, can_vouch: array{allowed: bool, unlock_hint: string|null}}|null $vouch
     *               Pre-resolved per-author vouch state + can-vouch permission
     *               (see AttestationService::getViewerVouchStateForAuthors).
     * @param array{stoke_count: int, viewer_has_stoked: bool}|null $stoke
     *               Pre-resolved per-comment stoke state (public count +
     *               the viewer's own toggle). Null → omit both fields, so a
     *               stale frontend keeps rendering the row without a rail.
     * @param array<string, mixed>|null $media  Stored media sidecar blob
     *               (`{kind, url, ...}`) or null. Shaped to the §3.5 wire
     *               `media` block via self::shapeMedia; absent → no media.
     * @param string|null $canonicalHandle  Pre-resolved §B6 canonical handle
     *               for the author (bcc_handle-first via UserMiniRepository,
     *               batched by the caller). Null → degrade to the row's raw
     *               user_login so the byline still renders.
     * @param int|null $replyCount  §3.5 threading — count of DIRECT replies
     *               to this comment (batched by the caller; 0 for a just-
     *               created comment). Null → omit `reply_count` so a stale
     *               frontend treats it as 0. `parent_id` rides the row
     *               (`parent_act_id` via the repo's parent join) and is
     *               always emitted (null for a top-level comment).
     * @param array{text: string, mentions: list<array<string, mixed>>}|null $shown
     *               The text with its mentions, batched by the list
     *               ({@see MentionOverlayService::forTexts()}). Null → looked
     *               up here, for the one comment of the echo.
     * @param bool $deletesAny  The viewer may delete every comment in this
     *               thread: a site administrator, or the owner of the profile
     *               it is on.
     * @param array{helpful_count: int, viewer_has_marked: bool}|null $helpful
     *               The "Mark helpful" pair, batched by the list. Null → not
     *               known (the read failed): both fields are left out.
     * @return array<string, mixed>
     */
    private function shapeCommentRow(object $row, int $viewerId, string $parentFeedId, ?array $badge = null, ?array $vouch = null, ?array $stoke = null, ?array $media = null, ?string $canonicalHandle = null, ?int $replyCount = null, ?string $avatarUrl = null, ?array $shown = null, bool $deletesAny = false, ?array $helpful = null): array
    {
        $authorId = (int) $row->author_id;
        // Never the login (#517); "Hide my real name" honoured (F-28).
        $authorHandle = $canonicalHandle ?? \BCC\Trust\Core\Support\PublicIdentity::handle($authorId, get_user_meta($authorId, 'bcc_handle', true));
        $displayName  = \BCC\Trust\Core\Support\PublicIdentity::visibleName($authorId, $row->author_display_name, $row->author_login ?? '', $authorHandle, $viewerId);
        $shown      ??= $this->mentionOverlay->forText((string) $row->body);

        $author = [
            'id'           => $authorId,
            'handle'       => $authorHandle,
            'display_name' => $displayName,
            // Prefer the page's bulk-resolved avatar; the single-comment
            // echo path passes null and falls back to the cached seam.
            'avatar_url'   => $avatarUrl ?? self::resolveAvatarUrl($authorId),
        ];
        if ($badge !== null) {
            // Server-resolved per §A2; the frontend never derives
            // a tier label from reputation_tier client-side.
            $author['reputation_tier']       = $badge['reputation_tier'];
            $author['reputation_tier_label'] = $badge['reputation_tier_label'];
            // The profile hero's 0–100 score, e.g. "TRUSTED 72" (v1.NEXT).
            if (isset($badge['trust_score'])) {
                $author['trust_score'] = (int) $badge['trust_score'];
            }

            // Rank-chip label: an earned rung, or "New Member" (§D-3
            // status chip) — never empty for a valid author. `member_state`
            // lets the FE style the New Member chip distinctly.
            $author['rank_label']      = $badge['rank_label'];
            $author['member_state']    = $badge['member_state'];
        }
        if ($vouch !== null) {
            // Per-author vouch state + permission behind the byline Vouch
            // toggle (vouch is author credibility, not a comment reaction).
            // Authed-only — anon omits both, keeping the shape stable.
            $author['viewer_attestation'] = $vouch['viewer_attestation'];
            $author['can_vouch']          = $vouch['can_vouch'];
        }

        $shaped = [
            'id'          => 'comment_' . (int) $row->act_id,
            'comment_id'  => 'comment_' . (int) $row->act_id,
            'feed_id'     => $parentFeedId,
            'author'      => $author,
            // §3.3.12 — the text with its overlay. `mentions` is always
            // present (`[]` when there are none) for shape stability.
            'body'        => $shown['text'],
            'mentions'    => $shown['mentions'],
            'posted_at'   => self::toIso8601((string) $row->posted_at),
            'permissions' => [
                // The rule of deleteComment().
                'can_delete' => [
                    'allowed'     => $viewerId > 0 && ($deletesAny || $viewerId === $authorId),
                    'unlock_hint' => null,
                ],
                // As on a post: any signed-in member but the author.
                // ContentReportService decides.
                'can_report' => [
                    'allowed'     => $viewerId > 0 && $viewerId !== $authorId,
                    'unlock_hint' => $viewerId > 0 ? null : 'Sign in to report.',
                ],
            ],
        ];

        // Stoke on comments — a plain X-"like" toggle (no heat_stage; a
        // comment isn't a velocity rail). Additive per §3.5: absent when
        // $stoke is null so a stale frontend degrades to no rail.
        if ($stoke !== null) {
            $shaped['stoke_count']       = (int) $stoke['stoke_count'];
            $shaped['viewer_has_stoked'] = (bool) $stoke['viewer_has_stoked'];
        }

        if ($helpful !== null) {
            $shaped['helpful_count']     = $helpful['helpful_count'];
            $shaped['viewer_has_marked'] = $helpful['viewer_has_marked'];
        }

        // Attached media (§3.5) — one photo XOR gif. Additive: absent when
        // the comment has no attachment (or the stored blob is malformed).
        if ($media !== null) {
            $wireMedia = self::shapeMedia($media);
            if ($wireMedia !== null) {
                $shaped['media'] = $wireMedia;
            }
        }

        // §3.5 threading — parent link (always emitted; null for a top-level
        // comment) + direct-reply count. `parent_act_id` rides the row via
        // the repository's parent join; reply_count is the batched count.
        $parentActId = isset($row->parent_act_id) && $row->parent_act_id !== null
            ? (int) $row->parent_act_id
            : 0;
        $shaped['parent_id'] = $parentActId > 0 ? 'comment_' . $parentActId : null;
        if ($replyCount !== null) {
            $shaped['reply_count'] = (int) $replyCount;
        }

        return $shaped;
    }

    // ──────────────────────────────────────────────────────────────────
    // Media sidecar — validate on write, shape on read
    // ──────────────────────────────────────────────────────────────────

    /**
     * Validate + resolve the optional attachment into the storable media
     * blob. One attachment per comment: a photo (uploaded WP attachment
     * the author owns) XOR a gif (remote Giphy URL). Photo wins if both
     * are supplied. Returns `{ok, media}` (media null → no attachment) or
     * an envelope-ready `{error, message}` on a bad/foreign attachment.
     *
     * @return array{ok: true, media: array<string, mixed>|null}|array{error: string, message: string}
     */
    private function resolveMedia(int $authorId, ?int $attachmentId, ?string $gifUrl): array
    {
        if ($attachmentId !== null && $attachmentId > 0) {
            return self::resolvePhotoMedia($authorId, $attachmentId);
        }
        if ($gifUrl !== null && trim($gifUrl) !== '') {
            return self::resolveGifMedia(trim($gifUrl));
        }
        return ['ok' => true, 'media' => null];
    }

    /**
     * Resolve an uploaded attachment into a photo media blob, gated on
     * author ownership — the same posture as PostsService::createBlog's
     * cover-image check (`post_author === authorId`). The attachment is
     * created via the shared `POST /blog/cover-image` route, which stamps
     * `post_author` to the uploader.
     *
     * @return array{ok: true, media: array<string, mixed>}|array{error: string, message: string}
     */
    private static function resolvePhotoMedia(int $authorId, int $attachmentId): array
    {
        $attachment = get_post($attachmentId);
        if (!($attachment instanceof \WP_Post) || $attachment->post_type !== 'attachment') {
            return ['error' => 'bcc_invalid_request', 'message' => 'Attached image not found.'];
        }
        if ((int) $attachment->post_author !== $authorId) {
            return ['error' => 'bcc_forbidden', 'message' => 'You do not own that image.'];
        }
        // Must be an image — the upload route only mints images, but an
        // owned non-image attachment id (PDF, etc.) would otherwise be
        // accepted and render as a broken <img>. Mirror the cover-image
        // writer's image-only allowlist.
        if (!str_starts_with((string) get_post_mime_type($attachmentId), 'image/')) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Attachment must be an image.'];
        }

        $url = wp_get_attachment_url($attachmentId);
        if (!is_string($url) || $url === '') {
            return ['error' => 'bcc_invalid_request', 'message' => 'Attached image is unavailable.'];
        }

        $width  = 0;
        $height = 0;
        $meta   = wp_get_attachment_metadata($attachmentId);
        if (is_array($meta)) {
            if (isset($meta['width']) && is_int($meta['width'])) {
                $width = $meta['width'];
            }
            if (isset($meta['height']) && is_int($meta['height'])) {
                $height = $meta['height'];
            }
        }

        return [
            'ok'    => true,
            'media' => [
                'kind'          => 'photo',
                'attachment_id' => $attachmentId,
                'url'           => $url,
                'width'         => $width,
                'height'        => $height,
            ],
        ];
    }

    /**
     * Resolve a remote GIF URL into a gif media blob (no file staging; the
     * GIF stays on Giphy's CDN). The URL must pass the shared bcc-core rule
     * {@see \BCC\Core\Security\GiphyUrl::isAllowed()}: https, host giphy.com
     * or *.giphy.com, no userinfo, port 443 only. Same rule as post GIFs
     * (PeepSoGifWriter), so the two paths cannot drift.
     *
     * @return array{ok: true, media: array<string, mixed>}|array{error: string, message: string}
     */
    private static function resolveGifMedia(string $url): array
    {
        if (!self::isAllowedGifUrl($url)) {
            return ['error' => 'bcc_invalid_request', 'message' => 'GIF must be a Giphy URL.'];
        }

        return [
            'ok'    => true,
            'media' => [
                'kind' => 'gif',
                'url'  => $url,
            ],
        ];
    }

    /**
     * Fails CLOSED when bcc-core's GiphyUrl is unavailable: no GIF URL is
     * accepted or rendered without the shared rule.
     */
    private static function isAllowedGifUrl(string $url): bool
    {
        return class_exists(\BCC\Core\Security\GiphyUrl::class)
            && \BCC\Core\Security\GiphyUrl::isAllowed($url);
    }

    /**
     * Shape a stored media blob into the §3.5 wire `media` block. Keeps
     * only the fields the frontend renders (kind + url, plus photo
     * dimensions); the internal `attachment_id` is dropped from the wire.
     * Returns null for a malformed/unknown blob so the row degrades to
     * no-media rather than emitting a broken block.
     *
     * @param array<string, mixed> $media
     * @return array<string, mixed>|null
     */
    public static function shapeMedia(array $media): ?array
    {
        $kind = isset($media['kind']) && is_string($media['kind']) ? $media['kind'] : '';
        $url  = isset($media['url']) && is_string($media['url']) ? $media['url'] : '';
        if ($url === '' || !in_array($kind, ['photo', 'gif'], true)) {
            return null;
        }

        // Read-time re-check for GIFs. Rows stored before the shared rule
        // existed (the old check also allowed plain http) must not render
        // a non-conforming URL as an <img>. Degrade to no-media.
        if ($kind === 'gif' && !self::isAllowedGifUrl($url)) {
            return null;
        }

        $out = ['kind' => $kind, 'url' => $url];
        if ($kind === 'photo') {
            $out['width']  = isset($media['width']) ? (int) $media['width'] : 0;
            $out['height'] = isset($media['height']) ? (int) $media['height'] : 0;
        }
        return $out;
    }

    /**
     * Canonical §B6 handle per author id — `bcc_handle` when set,
     * `user_login` fallback. Same precedence as
     * MessagesService::resolveUserMinisById and the feed hydrators
     * (FeedHydrationPipeline / bcc-core ActivityFeedService); SQL lives
     * in UserMiniRepository per §1. One bounded IN-list read per page.
     *
     * @param list<int> $authorIds
     * @return array<int, string> author user_id => canonical handle
     */
    private function resolveHandlesForAuthors(array $authorIds): array
    {
        $out = [];
        foreach ($this->userMiniRepo->getRowsByIds($authorIds) as $uid => $row) {
            $out[$uid] = \BCC\Trust\Core\Support\PublicIdentity::handle((int) $uid, $row['handle']);
        }
        return $out;
    }

    /**
     * Avatar URL for a single user (echo-row / single-comment path).
     * Routes through the cached PeepSoMediaCache seam — object-cached and
     * invalidated by the avatar-change bust hook, unlike raw
     * get_avatar_url. The list path bulk-resolves and passes the value in.
     */
    private static function resolveAvatarUrl(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        return \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($userId);
    }

    private static function toIso8601(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return '';
        }
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';
    }

    // ──────────────────────────────────────────────────────────────────
    // Cursor helpers — mirror ActivityFeedService for cross-endpoint
    // consistency. The frontend's lib/api/client cursor handling stays
    // unchanged.
    // ──────────────────────────────────────────────────────────────────

    /** Whitelist the sort param; anything unrecognized falls back to the default (relevant). */
    private static function normalizeSort(string $sort): string
    {
        $sort = strtolower(trim($sort));
        return in_array($sort, [
            CommentRepository::SORT_NEW,
            CommentRepository::SORT_TOP,
            CommentRepository::SORT_RELEVANT,
        ], true) ? $sort : CommentRepository::SORT_RELEVANT;
    }

    /**
     * Decode a cursor into [key, act_id] for the active sort. The key is
     * the sort's ordering value: an ISO-8601 timestamp for `new` (→ MySQL
     * UTC datetime), a numeric string for `top`/`relevant` (cast in the
     * repository predicate).
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function decodeCursor(string $cursor, string $sort): array
    {
        if ($cursor === '') {
            return [null, null];
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false) {
            return [null, null];
        }
        $data = json_decode($decoded, true);
        if (!is_array($data) || !isset($data['id'])) {
            return [null, null];
        }
        // Sort key rides as `k`; legacy chronological cursors used `t`,
        // still accepted so pages open across the upgrade don't break.
        $keyRaw = $data['k'] ?? $data['t'] ?? null;
        if ($keyRaw === null) {
            return [null, null];
        }
        $id = (int) $data['id'];

        if ($sort === CommentRepository::SORT_NEW) {
            $ts = strtotime((string) $keyRaw);
            if ($ts === false) {
                return [null, null];
            }
            return [gmdate('Y-m-d H:i:s', $ts), $id];
        }

        // top / relevant keys are numeric; a malformed/tampered key would
        // otherwise cast to 0 and silently return a wrong/empty page, so
        // reject it → first-page reset instead.
        if (!is_numeric($keyRaw)) {
            return [null, null];
        }
        return [(string) $keyRaw, $id];
    }

    /**
     * Encode the next-page cursor from the last row of the current page,
     * keyed by the active sort's ordering value.
     *
     * @param CommentRow $lastRow The page's final row. `relevance_score`
     *               is only SELECTed on the `relevant` sort, which is the
     *               only branch that reads it — the other sorts never
     *               touch the property, so the shared row type is safe.
     */
    private static function encodeCursor(string $sort, object $lastRow): string
    {
        switch ($sort) {
            case CommentRepository::SORT_TOP:
                $key = (string) (int) $lastRow->stoke_total;
                break;
            case CommentRepository::SORT_RELEVANT:
                // Uppercase %F is locale-independent (no comma decimals).
                // Precision MUST match CommentRepository::RELEVANCE_PRECISION
                // (the SQL ROUND) so the keyset `score = %f` tiebreak
                // compares the same value the query ordered on.
                $key = sprintf('%.6F', (float) $lastRow->relevance_score);
                break;
            case CommentRepository::SORT_NEW:
            default:
                $key = self::toIso8601((string) $lastRow->posted_at);
                break;
        }

        $payload = json_encode(['k' => $key, 'id' => (int) $lastRow->act_id], JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode((string) $payload), '+/', '-_'), '=');
    }

    // ──────────────────────────────────────────────────────────────────
    // ID parsers
    // ──────────────────────────────────────────────────────────────────

    /**
     * Parse "feed_<n>" → numeric act_id. Clients always round-trip the exact id the server
     * emitted. Returns null on any deviation from the expected shape.
     */
    private static function parseFeedId(string $feedId): ?int
    {
        if (!str_starts_with($feedId, 'feed_')) {
            return null;
        }
        $rest = substr($feedId, 5);
        if ($rest === '' || !ctype_digit($rest)) {
            return null;
        }
        $value = (int) $rest;
        return $value > 0 ? $value : null;
    }

    /**
     * Parse "comment_<n>" → numeric comment act_id. The pseudo-id
     * `comment_post_<n>` form (used in create-response only) is
     * intentionally NOT accepted here — once the comment is on the
     * server it gets a stable act_id that the frontend re-fetches.
     */
    private static function parseCommentId(string $commentId): ?int
    {
        if (!str_starts_with($commentId, 'comment_')) {
            return null;
        }
        $rest = substr($commentId, 8);
        // Reject the pseudo-id form `post_<n>`.
        if (!ctype_digit($rest)) {
            return null;
        }
        $value = (int) $rest;
        return $value > 0 ? $value : null;
    }

    /**
     * §3.3.12 — write-time mention validation. Mirrors
     * PostsService::validateMentions exactly; duplicated here rather
     * than reaching into PostsService because comments are an
     * independent service surface and the policy decision needs to
     * be local. (If a third write-side ever needs the same check,
     * extract a shared `MentionValidator::validate($viewerId, $body,
     * $cap): ?array` helper — for two callers, the duplication is
     * cheaper than the indirection.)
     *
     * @return array{error: string, message: string, data?: array<string, mixed>}|null
     */
    private static function validateMentions(int $authorId, string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        $candidateIds = MentionExtractor::extractUserIds($body);
        if ($candidateIds === []) {
            return null;
        }

        if (count($candidateIds) > self::MENTIONS_PER_COMMENT_MAX) {
            return [
                'error'   => 'bcc_too_many_mentions',
                'message' => sprintf(
                    'You can mention up to %d people per comment.',
                    self::MENTIONS_PER_COMMENT_MAX
                ),
                'data' => ['max' => self::MENTIONS_PER_COMMENT_MAX],
            ];
        }

        $allowed = MentionPolicy::filterMentionable($authorId, $candidateIds);
        $allowedSet = array_fill_keys($allowed, true);
        foreach ($candidateIds as $cid) {
            if (!isset($allowedSet[$cid])) {
                return [
                    'error'   => 'bcc_invalid_mention_target',
                    'message' => 'Could not mention that user.',
                    'data' => ['user_id' => $cid],
                ];
            }
        }
        return null;
    }
}
