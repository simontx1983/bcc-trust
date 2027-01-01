<?php
/**
 * FeedItemReportVisibility — "you can report what you can actually see"
 * (F-73, product decision 2026-11-10).
 *
 * Before this, POST /me/reports accepted a feed_item report from any
 * signed-in, non-suspended member against ANY act_id, including posts in
 * closed and secret groups the reporter could never see, and its rows
 * counted toward auto-hide.
 *
 * The rule REUSES the feeds' own gates rather than restating privacy:
 *
 *   - the activity's module must be on bcc-core's public-feed allowlist
 *     (FeedItemNormalizer::publicFeedModuleIds(), the rule the feed and
 *     permalink paths use), and the backing post must be published and not
 *     moderation-hidden;
 *   - the post's own §F-02 AUDIENCE is consulted, for a post that is NOT
 *     group-tagged ({@see audienceAllows()}). A group-tagged post is
 *     deliberately exempt: inside a group, posts follow the GROUP's rules
 *     (ratified product decision, 2026-11-12) and the group gate below is
 *     what decides them;
 *   - a post that is not group-tagged, or is group-tagged with visibility
 *     `public_all`, is visible in the GLOBAL feed (mirrors bcc-core
 *     ActivityFeedService::isVisibleGlobally(), which is private — keep in
 *     lockstep);
 *   - otherwise GroupsService::gateGroupFeed() decides, exactly as the
 *     group feed does:
 *       not_found            → not visible (missing, or secret + non-member)
 *       public_only = false  → member: visible
 *       public_only = true   → non-member teaser: visible only for the
 *                              per-post visibilities in TEASER_VISIBILITIES.
 *
 * Everything not visible is answered by the caller with the SAME
 * `bcc_not_found` envelope a missing id gets, so a refusal never confirms
 * that a closed/secret post exists.
 *
 * Deliberately NOT applied: viewer-specific presentation filters
 * (mutual-block invisibility, caution-tier shadow limiting). Those live in
 * FeedRankingService's exclusion lists, and a member who blocked an author
 * may still need to report what that author posted. A REVIEW REPLY is the
 * exception: it is reportable exactly where its Reviews tab shows it, and
 * the tab already applies its author's visibility, blocks included
 * ({@see replyIsShownTo()}).
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Feed\GroupSyndicationGate;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Announcements\AnnouncementPageAccess;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\WatchPostVisibility;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type PostGroupFacts from PostGroupFactsRepository
 * @phpstan-type RowAnswers array{
 *   hidden: bool,
 *   notice_hidden: bool,
 *   watch_hidden: bool,
 *   group_facts: PostGroupFacts|null,
 *   audience: bool
 * }
 */
class FeedItemReportVisibility
{
    /**
     * Per-post visibilities a NON-member sees in a group's teaser feed.
     *
     * ⚠ MIRROR of the literal in FeedRankingService::getGroupFeed()
     * (`$visibilityIn = $publicOnly ? ['public_group', 'public_all'] : null`).
     * Keep in lockstep; queued to become one shared constant once the
     * in-flight FeedRankingService PR merges.
     */
    public const TEASER_VISIBILITIES = ['public_group', 'public_all'];

    /** The visibility that syndicates a group post into the global feed. */
    public const GLOBAL_VISIBILITY = 'public_all';


    /**
     * @param \BCC\Trust\Core\Repositories\VoteRepository|null $votes For the F-345
     *        review-reply arm only (is the reply's review still showable?).
     *        Optional and last so every existing two-argument construction
     *        keeps working; null resolves the plugin's repository lazily.
     */
    public function __construct(
        private readonly GroupsService $groups,
        private readonly HiddenActivityRepository $hidden,
        private ?\BCC\Trust\Core\Repositories\VoteRepository $votes = null,
        private ?\BCC\Trust\Core\Repositories\CommentRepository $comments = null
    ) {
    }

    /** Injected by tests; built lazily in production, as $votes is. */
    private function comments(): \BCC\Trust\Core\Repositories\CommentRepository
    {
        return $this->comments ??= \BCC\Trust\Core\Plugin::instance()->commentRepository();
    }

    /**
     * F-265: is this activity still LIVE, i.e. is its post published and
     * not moderation-hidden? A post failing this is gone from every feed
     * and from its permalink, so nothing may read its thread or act on it
     * either (comments, reactions, stoke, helpful-mark, the bells they
     * send). ONE predicate for all of them: {@see isLiveWith()}.
     *
     * @param object $activity A PeepSoActivityRepository::getById() row
     *        (act_id, act_status).
     */
    public function isLive(object $activity): bool
    {
        return self::isLiveWith($activity, $this->hidden);
    }

    /**
     * {@see isLive()} for the static call sites (GroupInteractionGate,
     * NotificationDispatcher) that hold no instance of this class.
     *
     * `act_status` is the backing wp_post's post_status (bcc-core
     * getById selects `p.post_status AS act_status`), so a post the author
     * deleted (`trash`) is not live. HiddenActivityRepository::exists()
     * fails closed (F-98): a failed read counts as hidden.
     */
    public static function isLiveWith(object $activity, HiddenActivityRepository $hidden): bool
    {
        return self::isPublished($activity) && !$hidden->exists((int) ($activity->act_id ?? 0));
    }

    /** The half of {@see isLiveWith()} the row itself answers. */
    private static function isPublished(object $activity): bool
    {
        return (int) ($activity->act_id ?? 0) > 0 && (string) ($activity->act_status ?? '') === 'publish';
    }

    /**
     * May `$viewerId` see — and therefore report — this activity?
     *
     * @param object $activity A PeepSoActivityRepository::getById() row
     *        (act_id, act_module_id, act_external_id, act_status).
     */
    public function canSee(int $viewerId, object $activity): bool
    {
        return $this->decide($viewerId, $activity);
    }

    /**
     * {@see canSee()} for several posts at once, for a caller that holds only
     * their act ids (the view count): the rows of the FEED ITEMS among them
     * that `$viewerId` may see. An id that is not a key names no post, a
     * comment, something no feed shows (a review reply too, which canSee()
     * admits), a post they may not see, or one a check could not be run for.
     *
     * ONE RULE, NOT A SECOND COPY: every row goes through {@see decide()},
     * the rule behind canSee(). Only the reading differs: what decide() asks
     * of the database is read here for all rows first, in a number of
     * statements that does not grow with the number of posts. For ordinary
     * public posts outside a community that is three: the rows, the hidden
     * list, the group facts.
     *
     * The rows are read with the audience (§F-02) and "not a comment" asked
     * in that same statement. A row the audience withholds is looked up once
     * more without it: inside a community the community's rule decides, not
     * the author's profile level ({@see audienceAllows()}).
     *
     * FAILS CLOSED: a read that did not run leaves out every post it was for.
     * So does a list longer than bcc-core's and the group facts' bounds.
     *
     * ⚠ $viewerId must be the request's user, as for canSee(): the admin
     * exemption is read for the current user.
     *
     * @param list<int> $actIds
     * @return array<int, object> act id => the activity's row
     */
    public function visibleRows(int $viewerId, array $actIds): array
    {
        [$friendIds, $enforce] = ProfileAccess::postVisibilityArgs($viewerId);

        $admitted = PeepSoActivityRepository::getByIds($actIds, null, $friendIds, $enforce, $viewerId, true);
        if ($admitted === null) {
            return [];
        }
        $rest     = array_values(array_diff($actIds, array_keys($admitted)));
        $withheld = $enforce && $rest !== []
            ? PeepSoActivityRepository::getByIds($rest, null, null, false, 0, true) ?? []
            : []; // nothing was withheld by an audience: no such post

        $rows = array_filter(
            $admitted + $withheld,
            static fn (object $row): bool => FeedItemGate::isFeedModule($row->act_module_id ?? null)
        );
        if ($rows === []) {
            return [];
        }

        $hidden = $this->hidden->hiddenAmong(array_keys($rows));
        $facts  = PostGroupFactsRepository::forPosts(array_values(array_map(
            static fn (object $row): int => (int) ($row->act_external_id ?? 0),
            $rows
        )));
        if ($hidden === null || $facts === null) {
            return [];
        }
        $hidden  = array_fill_keys($hidden, true);
        $notices = AnnouncementPageAccess::hiddenAmongRows(array_values($rows), $viewerId);
        $watches = WatchPostVisibility::hiddenAmongRows(array_values($rows), $viewerId);
        $this->primeGroupRule($viewerId, $facts);

        return array_filter($rows, fn (object $row, int $actId): bool => $this->decide($viewerId, $row, [
            'hidden'        => isset($hidden[$actId]),
            'notice_hidden' => isset($notices[$actId]),
            'watch_hidden'  => isset($watches[$actId]),
            'group_facts'   => $facts[(int) ($row->act_external_id ?? 0)] ?? null,
            'audience'      => isset($admitted[$actId]),
        ]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Read what {@see groupRuleAllows()} will ask about these posts'
     * communities, for all of them at once. It decides nothing: the rule asks
     * the same questions afterwards and finds them answered.
     *
     * @param array<int, array<string, mixed>|null> $facts
     * @phpstan-param array<int, PostGroupFacts|null> $facts
     */
    private function primeGroupRule(int $viewerId, array $facts): void
    {
        $tagged = array_filter($facts, static fn (?array $f): bool => $f !== null && $f['group_raw'] !== '');
        $shared = [];
        foreach ($tagged as $f) {
            if ($f['visibility'] === self::GLOBAL_VISIBILITY) {
                $shared += array_fill_keys($f['group_ids'], true);
            }
        }
        // 50 is the most bcc-core answers at once.
        foreach (array_chunk(array_keys($shared), 50) as $groupIds) {
            PeepSoGroupRepository::allPublishedOrUnknown($groupIds);
        }

        $asked = [];
        foreach ($tagged as $f) {
            if (!self::isShownOutsideItsGroup($f)) {
                $asked[] = (int) $f['group_raw'];
            }
        }
        if ($asked !== []) {
            $this->groups->primeGroupGates($viewerId, $asked);
        }
    }

    /**
     * The rule behind canSee() and visibleRows().
     *
     * @param array<string, mixed>|null $read what visibleRows() has already
     *        read about this row; null asks each question here, one by one.
     *        `hidden`, `notice_hidden`, `watch_hidden`: the moderation list,
     *        the announcement's page and the watchlist switch leave it out.
     *        `group_facts`: null = could not be read, which refuses.
     *        `audience`: the row came back from a read that enforced the
     *        audience for this viewer. Such a read also leaves out comments.
     * @phpstan-param RowAnswers|null $read
     */
    private function decide(int $viewerId, object $activity, ?array $read = null): bool
    {
        $actId  = (int) ($activity->act_id ?? 0);
        $postId = (int) ($activity->act_external_id ?? 0);
        if ($actId <= 0 || $postId <= 0) {
            return false;
        }
        // F-345: a review reply is reportable although no feed shows it
        // (module 206 is deliberately off the feed allowlist below). It is
        // reportable while the reply itself is live (published, not hidden)
        // AND its parent review is still active and not hidden. That
        // includes a reply that no longer renders after a hand-over (its
        // author no longer answers for the page; only they still see it).
        // Reviews are never group-tagged, so the group rule does not apply.
        // F-532: the review's page must also pass PageAccess for this viewer,
        // so a reply on a SECRET page they may not see answers as missing.
        // And the Reviews tab must show this viewer the reply: a member's
        // profile they may open, an author they may see (replyIsShownTo()).
        if ((int) ($activity->act_module_id ?? 0)
            === \BCC\Trust\Core\Repositories\PeepSoActivityWriter::getNumericId(\BCC\Trust\Core\Repositories\ReviewReplyRepository::MODULE_NAME)
        ) {
            return $this->isLive($activity)
                && $this->replyIsShownTo($postId, (int) ($activity->act_user_id ?? 0), $viewerId);
        }
        // A post on somebody's profile: no feed shows it, its own section
        // does, and its rule is that section's.
        if (ProfilePostAccess::isProfilePost($activity)) {
            return $this->isLive($activity) && ProfilePostAccess::maySee($viewerId, $activity) === true;
        }
        // Only modules a feed or permalink can show at all: the SAME
        // allowlist bcc-core's feed and permalink paths enforce (§11 reuse).
        // An ALLOWLIST, not a denylist: it excludes private messages (6),
        // group-join notices (8), page walls (9), polls (30), post
        // backgrounds (111) and raw peepso-blog posts (6661), and fails
        // closed on any module added later. Blog posts reach the feed as
        // module 204 (blog_excerpt), which is on the list.
        if (!FeedItemGate::isFeedModule($activity->act_module_id ?? null)) {
            return false;
        }
        // ⚠ A COMMENT act is not a feed item, and nothing above can tell.
        // PeepSo gives a comment's activity row the SAME module a status post
        // carries, so it passes the allowlist, and every rule below would then
        // be asked about the COMMENT: its own wp_post has no peepso_group_id
        // (a secret group's comment reads as un-grouped) and its author's own
        // §F-02 level. So a `feed_item` report on a comment under a secret
        // group's post, a followers-only post or a page wall was FILED, where
        // a missing id gets 404. Refused here, so no caller of canSee() can be
        // handed one. (bcc-core #140's top-level-only read would do the same,
        // but is not in production yet; this works on any core.)
        if ($read === null && FeedItemGate::isCommentAct($actId, $this->comments())) {
            return false;
        }
        if ($read === null ? !$this->isLive($activity) : ($read['hidden'] || !self::isPublished($activity))) {
            return false; // trashed/unpublished or moderation-hidden: no feed shows it
        }
        // A SECRET page's announcement (§4.32.8 writes it as the operator's
        // own activity): a viewer the page does not admit gets what a missing
        // post gets, so the delete and comment refusals and a `feed_item`
        // report cannot tell them it exists. The feeds and the permalink
        // apply the same rule (FeedRankingService::pageFilters()).
        if ($read === null ? !AnnouncementPageAccess::mayViewerSeeRow($activity, $viewerId) : $read['notice_hidden']) {
            return false;
        }
        // An automatic watch post while its author hides their watchlist: the
        // feeds and the permalink leave it out, so it answers as missing here
        // too, a report and a counted view included.
        if ($read === null ? WatchPostVisibility::hiddenFromRow($activity, $viewerId) : $read['watch_hidden']) {
            return false;
        }

        // F-461: the post's group facts, read ONCE for both rules below,
        // through PostGroupFactsRepository, never get_post_meta(): a read
        // that cannot be trusted refuses.
        $groupFacts = $read === null ? PostGroupFactsRepository::forPost($postId) : $read['group_facts'];
        if ($groupFacts === null) {
            return false;
        }

        if (!$this->groupRuleAllows($viewerId, $groupFacts)) {
            return false;
        }

        return $read === null
            ? self::audienceAllows($viewerId, $actId, $postId, $groupFacts)
            : $read['audience'] || self::groupGovernsAudience($groupFacts);
    }

    /**
     * F-345: is the review a reply (backing post $postId) answers still
     * showable — active and not moderation-hidden? Fails CLOSED: a failed
     * read is "not visible", so a reply is never reportable on a guess.
     *
     * F-532: and may $viewerId see the review's page? PageAccess decides for
     * a PeepSo page (a SECRET page admits its members, invitees, author and
     * site admins; a failed read admits no one). Rationale: F-532 (private
     * tracker).
     *
     * And would the Reviews tab show $viewerId this reply? The reply is
     * reportable exactly where it is shown:
     *  - a review of a MEMBER (their self-page, which is not a PeepSo page):
     *    only when the viewer may open that member's profile, as the
     *    member's Reviews tab answers 403 otherwise (CardReviewsEndpoint);
     *  - its author ($authorId, the reply's post author): by the tabs' own
     *    decision, ReviewReplyService::shownAuthors(). A block either way,
     *    a suspended or banned author, or a state that could not be read
     *    refuses. On a page's review, an author hidden only by the level
     *    they chose for their profile is still shown (as the page's
     *    response), so that reply stays reportable.
     * ⚠ Both read the CURRENT user (PeepSo answers for no one else), so a
     * $viewerId that is not the request's user is refused rather than
     * answered as someone else. Every caller passes the request's user.
     * Unchanged: a reply whose author no longer answers for the page
     * (hand-over) stays reportable while it is live.
     */
    private function replyIsShownTo(int $postId, int $authorId, int $viewerId): bool
    {
        if ($viewerId !== (int) get_current_user_id()) {
            return false;
        }
        $voteId = (int) get_post_meta($postId, '_bcc_activity_sidecar_id', true);
        if ($voteId <= 0) {
            return false;
        }
        $this->votes ??= \BCC\Trust\Core\Plugin::instance()->voteRepository();
        try {
            $review = $this->votes->findReviewForReply($voteId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            return false;
        }
        if ($review === null) {
            return false;
        }

        $pageId   = (int) $review->page_id;
        $selfPage = MemberSelfPageService::isSelfPage($pageId);
        $tabOpens = $selfPage
            ? ProfileAccess::canViewProfile(MemberSelfPageService::ownerOfSelfPage($pageId))
            : \BCC\Trust\Core\Support\PageAccess::viewerMaySeeId($pageId, $viewerId);
        if (!$tabOpens) {
            return false;
        }

        // A member's Reviews tab never shows a reply as the page's; a
        // page's own tab does.
        return isset(ReviewReplyService::shownAuthors([$authorId], !$selfPage)[$authorId]);
    }

    /**
     * The same GROUP rule, for a caller that already holds a HYDRATED feed
     * item and has already had the cheap gates applied by bcc-core.
     *
     * Added for the group-permalink alignment: when
     * `ActivityFeedService::getActivityById()` is called with
     * `deferGroupVisibilityToCaller: true`, bcc-core stops deciding the
     * group-tagged case and THIS is the rule the caller owes it. Without
     * this call that flag would turn closed-group posts into public
     * permalinks.
     *
     * ⚠ WHAT IT DELIBERATELY DOES NOT RE-CHECK, and why that is safe
     * rather than sloppy: the module allowlist, `act_status = publish` and
     * the hidden-activity list are all applied INSIDE the same
     * `getActivityById()` call that produced `$item` — they are not
     * deferred by that flag, only the group branch is. Repeating them here
     * would cost a second `HiddenActivityRepository` read per permalink to
     * re-derive an answer bcc-core already gave.
     *
     * ⚠ So this is NOT a general-purpose entry point. Use
     * {@see canSee()} for a raw row from anywhere else; this one is only
     * correct for an item that came back from a bcc-core feed read.
     *
     * @param array<string, mixed> $item A hydrated feed item (`external_id`
     *        is the BACKING wp_post, never the act_id).
     */
    public function canSeeHydratedItem(int $viewerId, array $item): bool
    {
        $postId = is_int($item['external_id'] ?? null) ? $item['external_id'] : 0;
        if ($postId <= 0) {
            return false;
        }

        // F-461: unreadable group facts are a refusal, never "no group".
        $groupFacts = PostGroupFactsRepository::forPost($postId);

        return $groupFacts !== null && $this->groupRuleAllows($viewerId, $groupFacts);
    }

    /**
     * "May this viewer see a post in the group it is tagged to?" — the
     * group half of the rule, shared by both entry points above so they
     * cannot drift.
     *
     * A post that is NOT group-tagged, or is tagged but marked
     * `public_all`, is visible in the global feed and returns true here
     * (mirrors bcc-core `ActivityFeedService::isVisibleGlobally()`, which
     * is private — keep in lockstep). Otherwise
     * {@see GroupsService::gateGroupFeed()} decides exactly as the group
     * feed does.
     *
     * ⚠ A non-group post returning TRUE is why a permalink caller must
     * ALSO check that the post is group-tagged before letting this rescue
     * an item §F-02 refused — this method answers a group question and
     * says nothing about profile visibility.
     *
     * ⚠⚠ F-461: the facts come from {@see PostGroupFactsRepository}, never
     * get_post_meta(): its read either answers or is null (refused
     * upstream).
     *
     * @phpstan-param PostGroupFacts $groupFacts
     */
    private function groupRuleAllows(int $viewerId, array $groupFacts): bool
    {
        $groupRaw   = $groupFacts['group_raw'];
        $visibility = $groupFacts['visibility'];

        // Not group-tagged at all: an ordinary global-feed post.
        if ($groupRaw === '') {
            return true;
        }

        // ⚠⚠ `public_all` IS NOT A FREE PASS, and this is the one place
        // that now has to say so. It used to be: this method short-circuited
        // on `public_all` because bcc-core's `isVisibleGlobally()` had
        // ALREADY applied the syndication gate upstream, so by the time a
        // row got here the question was settled.
        //
        // That stopped being true when the permalink started passing
        // `deferGroupVisibilityToCaller: true` (bcc-core #111): the defer
        // skips the whole syndication branch, `public_all` marker included.
        // Keeping the shortcut would mean the gate ran NOWHERE — a post
        // made `public_all` while its group was OPEN would stay reachable
        // by permalink to anonymous visitors after the group went SECRET.
        //
        // So syndication is checked HERE, with the same logic and the same
        // fail-closed posture as `isVisibleGlobally()`. A refusal is not
        // final: it falls through to the group's own gate below, so a
        // MEMBER of the now-secret group still reads their own post.
        if (self::isShownOutsideItsGroup($groupFacts)) {
            return true;
        }

        $gate = $this->groups->gateGroupFeed($viewerId, (int) $groupRaw);
        if (($gate['kind'] ?? '') !== 'allowed') {
            return false; // missing group, or secret + non-member
        }
        if (!($gate['public_only'] ?? true)) {
            return true; // member — sees every post in the group
        }
        return in_array($visibility, self::TEASER_VISIBILITIES, true);
    }

    /**
     * Marked `public_all`, and its community lets it out right now.
     *
     * @phpstan-param PostGroupFacts $groupFacts
     */
    private static function isShownOutsideItsGroup(array $groupFacts): bool
    {
        return $groupFacts['visibility'] === self::GLOBAL_VISIBILITY && self::syndicationAllows($groupFacts);
    }

    /**
     * Group-tagged: the group's rule governs, not the post's own audience.
     * `(int) > 0` matches the test CommentService::gateForParent uses, so a
     * stored '0' is treated as NOT group-tagged by both and gets the stricter
     * path.
     *
     * @phpstan-param PostGroupFacts $groupFacts
     */
    private static function groupGovernsAudience(array $groupFacts): bool
    {
        return (int) $groupFacts['group_raw'] > 0;
    }

    /**
     * §F-02 — may this viewer see this post's own AUDIENCE?
     *
     * ⚠ ONE RULE, NOT A SECOND LADDER. The decision is bcc-core's
     * `PeepSoActivityRepository::f02PostVisibilityClause()`, reached by
     * re-reading the row with `enforcePostVisibility: true`. The ladder —
     * the post's `act_access` versus the author's `usr_profile_acc`, taken
     * at the STRICTER of the two, over RANGES rather than exact matches so
     * a stray PeepSo level lands on the nearest stricter rung — therefore
     * lives in ONE place for the feed, the permalink and these routes.
     * Restating it in PHP here is what §11 forbids, and it is the kind of
     * copy that drifts silently the next time PeepSo adds a level.
     *
     * ⚠ A GROUP-TAGGED POST IS EXEMPT, deliberately. Inside a group, posts
     * follow the GROUP's own rules — members see them (ratified product
     * decision, 2026-11-12) — and {@see groupRuleAllows()} decides them.
     * Applying F-02 here as well would hide a `members_only` group post's
     * thread from a fellow member whenever its author keeps a private
     * profile, which is the opposite of what was ratified.
     *
     * ⚠ The admin exemption is {@see ProfileAccess::postVisibilityArgs()},
     * the SAME definition the profile and feed halves use, so the three
     * cannot drift into the listed-but-unopenable state F-02 exists to
     * remove. Safe here because every caller is a per-viewer request path
     * whose viewer IS the request's user. A caller asking about someone
     * else (as `FeedRankingService::canView()` does for a mentionee) must
     * pass that viewer's own exemption instead; see postVisibilityArgs().
     * ⛔ A globally cached, viewer-independent payload (the hot feed, warmed
     * by cron into one shared blob) must NEVER reach this method: taking
     * the exemption there would store an ungated payload and serve it to
     * everybody.
     *
     * @param int $actId The act whose `act_access` the rule reads. For a
     *        COMMENT that is its PARENT post's act, never the comment's
     *        own — a comment carries no audience of its own.
     * @param array<string, mixed>|null $groupFacts `$postId`'s facts when
     *        the caller already read them for its own group gate, so one
     *        decision rests on ONE read. Null reads them here.
     * @phpstan-param PostGroupFacts|null $groupFacts
     */
    public static function audienceAllows(int $viewerId, int $actId, int $postId, ?array $groupFacts = null): bool
    {
        if ($actId <= 0 || $postId <= 0) {
            return false;
        }

        // F-461: through PostGroupFactsRepository, never get_post_meta(): a
        // read that cannot be trusted refuses.
        $groupFacts ??= PostGroupFactsRepository::forPost($postId);
        if ($groupFacts === null) {
            return false;
        }

        if (self::groupGovernsAudience($groupFacts)) {
            return true;
        }

        [$friendIds, $enforce] = ProfileAccess::postVisibilityArgs($viewerId);
        if (!$enforce) {
            return true; // admin, by the one shared definition
        }

        return PeepSoActivityRepository::getById(
            $actId,
            null,
            $friendIds,
            true,
            $viewerId
        ) !== null;
    }

    /**
     * Is this activity visible to EVERY member — the "public post" test
     * F-346 reposting requires (user decision 2026-11-18, X's
     * protected-post rule: only public posts can be reposted or quoted).
     *
     * ⚠⚠ THIS IS NOT "can the viewer see it". It takes no viewer, because
     * the question is about the POST's own reach: reposting republishes to
     * an audience the original author never chose, so the test has to be
     * that nobody is excluded from the original in the first place.
     *
     * TWO HALVES, and both are needed:
     *
     * 1. GROUP. A group-tagged post must be marked `public_all` AND pass
     *    the syndication gate. ⚠ `public_all` alone is NOT a free pass —
     *    {@see syndicationAllows()} carries the rule and the reason, and
     *    it fails CLOSED when the non-open group list cannot be proven.
     *
     * 2. §F-02. The EFFECTIVE level must be at most `ACCESS_MEMBERS` (20),
     *    where effective is the STRICTER of the post's own `act_access`
     *    and its AUTHOR's profile rung — the same "GREATEST" rule
     *    `PeepSoActivityRepository::f02PostVisibilityClause()` applies in
     *    SQL. 10 and 0 are public, 20 is every signed-in member, 30 is
     *    friends-only and 40 is nobody; the last two are exactly what this
     *    refuses.
     *
     * ⚠ `members_only` (20) PASSES, deliberately. It is the default post
     * audience (§F-291), so refusing it would refuse almost everything,
     * and every member can see it — which is what the decision asked for.
     * Anonymous visibility (10) is a STRICTER test than the rule wanted.
     *
     * ⚠ FAILS CLOSED on an unreadable author rung: null from
     * {@see ProfileAccess::canonicalProfileLevelFor()} means "cannot tell",
     * and a post whose reach cannot be established is not republished.
     *
     * ⚠ THE RUNG SNAPPING IS NOT LOAD-BEARING FOR *THIS* COMPARISON, and
     * saying so matters because an earlier version of this note claimed it
     * was. Snapping sends 11-20 to 20 and 21-30 to 30, so it never moves a
     * value ACROSS the <= 20 boundary: `raw <= 20` and `snapped <= 20` agree
     * for every possible input, negatives included. Measured — a mutation
     * reading the rung RAW survives this suite, and it survives because it
     * is EQUIVALENT, not because the tests are thin.
     *
     * The call still goes through `canonicalProfileLevelFor()` for the two
     * things that ARE load-bearing: it owns the PeepSo read and the
     * null-means-cannot-tell contract above, and it hands back a canonical
     * rung so that a future change to this comparison (an `=== 10`, say, or
     * a check against `is_accessible_static()`, which has no `case 15`)
     * cannot be bitten by an unvalidated column.
     *
     * ⛔⛔ THE CORE HELPER HAS LANDED, AND SWITCHING TO IT NAIVELY IS A
     * FAIL-OPEN. This paragraph used to say "if a core helper for the
     * effective level ever lands, delete this arithmetic and call it".
     * bcc-core #145 landed exactly that — `BCC\Core\Feed\PostVisibilityLevel`
     * — so the instruction is now live, and followed literally it
     * REINTRODUCES the bug the refusal above exists to prevent:
     *
     *   PostVisibilityLevel::rung(?int $stored): int
     *       $stored === null  →  PUBLIC
     *
     * and `effective()` passes straight through it. So handing the raw
     * `usr_profile_acc` to the helper turns "I COULD NOT READ the author's
     * rung" into "the author is PUBLIC" — the widest possible answer for
     * the one input that must produce the narrowest. Core documents this on
     * its own class ("NO ROW IS NOT COULD NOT READ"); the burden is on the
     * CALLER, and this is the caller.
     *
     * ⭐ So the switch-over keeps the null check and replaces only the
     * arithmetic:
     *
     *     $authorLevel = ProfileAccess::canonicalProfileLevelFor($authorId);
     *     if ($authorLevel === null) {
     *         return false;                        // ← MUST SURVIVE
     *     }
     *
     *     return PostVisibilityLevel::effective(
     *         (int) ($activity->act_access ?? 0),  // raw: rung() does the 0 → 10
     *         $authorLevel                         // snapped: rung() is idempotent
     *     ) <= PostVisibilityLevel::MEMBERS;
     *
     * That deletes `max()`, the `$postLevel <= 0` normalisation and the
     * literal 20, and keeps the two things the helper deliberately does
     * NOT own: the PeepSo read, and the contract that null means "cannot
     * tell". `canonicalProfileLevelFor()` is what holds both.
     *
     * ⛔ The tempting one-liner —
     * `PostVisibilityLevel::effective($activity->act_access, $rawUsrProfileAcc)`
     * — is the wrong version, and it is wrong precisely because it looks
     * like the tidy one.
     *
     * ⚠ SA6 owns the adoption and has this warning; it is restated here
     * because this is where a maintainer reads it, and because the note
     * that used to live in this spot is what would mislead them. Until
     * then a test pins the arithmetic against the documented ladder, and
     * `RepostPublicOnlyGateTest::testAnUnreadableAuthorRungRefuses` is the
     * case that would go red on a naive switch.
     *
     * @param object $activity a PeepSoActivityRepository::getById() row
     */
    public static function isPublicToEveryMember(object $activity): bool
    {
        $postId   = (int) ($activity->act_external_id ?? 0);
        $authorId = (int) ($activity->act_user_id ?? 0);
        if ($postId <= 0 || $authorId <= 0) {
            return false;
        }

        return self::isPublicGivenGroupFacts($activity, PostGroupFactsRepository::forPost($postId));
    }

    /**
     * {@see isPublicToEveryMember()} when the post's group facts have
     * ALREADY been read (the batched form on a feed page, which reads the
     * facts of every card in one statement). The ONE implementation of the
     * rule: `isPublicToEveryMember()` is this with its own read, so the
     * batched and the single answer cannot disagree.
     *
     * ⚠⚠ `$groupFacts` is the answer of {@see PostGroupFactsRepository},
     * and a `null` there is "the facts could not be read": it REFUSES, it
     * is never read as "no group". A caller handing over a batch's entry
     * must pass the entry as it is, null included.
     *
     * @param object $activity a PeepSoActivityRepository::getById()-shaped row
     * @param array<string, mixed>|null $groupFacts
     * @phpstan-param PostGroupFacts|null $groupFacts
     */
    public static function isPublicGivenGroupFacts(object $activity, ?array $groupFacts): bool
    {
        $authorId = (int) ($activity->act_user_id ?? 0);
        if ((int) ($activity->act_external_id ?? 0) <= 0 || $authorId <= 0) {
            return false;
        }

        // 1. the group half.
        //
        // ⚠⚠ THROUGH PostGroupFactsRepository, NEVER get_post_meta(), and
        // the difference is a fail-OPEN rather than a style preference.
        // `update_meta_cache()` caches an EMPTY result for a FAILED meta
        // read, so a group post whose meta could not be read comes back
        // looking like a post with no group at all — and the no-group branch
        // of this gate is the PERMISSIVE one. The failure would therefore
        // publish a group post as repostable-by-anyone. F-461 moved this
        // read onto the repository for exactly that reason: `forPost()`
        // answers null when it cannot be trusted, and null refuses here.
        //
        // ⚠ ONE read for both halves of the group question (the
        // `public_all` marker and the syndication gate), so they cannot
        // disagree about the same post — and so a second probe cannot fail
        // where the first succeeded. (The caller read it: see the
        // parameter.)
        if ($groupFacts === null) {
            return false;
        }

        if ($groupFacts['group_ids'] !== []) {
            if ($groupFacts['visibility'] !== self::GLOBAL_VISIBILITY) {
                return false;
            }
            if (!self::syndicationAllows($groupFacts)) {
                return false;
            }
        }

        // 2. the §F-02 half. `act_access <= 0` normalises to 10 exactly as
        // the SQL does — BCC's own writer stores 0, and PeepSo treats 0 as
        // public.
        $postLevel = (int) ($activity->act_access ?? 0);
        if ($postLevel <= 0) {
            $postLevel = 10;
        }

        $authorLevel = ProfileAccess::canonicalProfileLevelFor($authorId);
        if ($authorLevel === null) {
            return false;
        }

        return max($postLevel, $authorLevel) <= 20;
    }

    /**
     * May a `public_all` group post be served OUTSIDE its group right now?
     *
     * ⚠ MIRROR of the syndication tail of bcc-core
     * `ActivityFeedService::isVisibleGlobally()`, which is private — keep
     * the two in lockstep. The rule: the post's group must be published, and
     * it must be open now, unless the post was deliberately made
     * `public_all` while the group was ALREADY non-open. While the group is
     * not published nothing it holds is shown outside it (owner decision,
     * 2026-12-23).
     *
     * ⚠ FAIL-CLOSED. `getNonOpenGroupIdsStrict()` answers `null` when it
     * cannot prove a complete list (query error, or over its cap), and
     * {@see GroupSyndicationGate::allows()} then admits only the posts
     * recorded as made while non-open. That is deliberately the strict
     * direction: an unreadable deny-list must not widen what is public. A
     * group status that cannot be read counts as not published.
     *
     * Reads the MULTI-VALUE form of `peepso_group_id`, as bcc-core does —
     * a post can carry more than one group id, and the single-value read
     * used for the gate below would silently consider only the first.
     *
     * ⚠ F-461: from the same {@see PostGroupFactsRepository} read as the
     * group gate, never get_post_meta(): an empty list returns true below,
     * so it must be the database's own answer.
     *
     * @phpstan-param PostGroupFacts $groupFacts
     */
    private static function syndicationAllows(array $groupFacts): bool
    {
        $groupIds = $groupFacts['group_ids'];
        if ($groupIds === []) {
            return true;
        }

        $privacyAtPost = $groupFacts['privacy_at_post'];
        if (GroupSyndicationGate::madeWhileNonOpen($privacyAtPost)) {
            // A deliberate non-open syndication: allows() does not need the
            // deny list for it, so it is not read. It still asks whether
            // the group is published (one read per group and request). ⚠
            // Never answer `true` here: that skips the status.
            //
            // Consequence worth knowing: a mutation that deletes this
            // branch is EQUIVALENT (it only reads the deny list as well).
            return GroupSyndicationGate::allows($groupIds, $privacyAtPost, null);
        }

        return GroupSyndicationGate::allows(
            $groupIds,
            $privacyAtPost,
            PeepSoGroupRepository::getNonOpenGroupIdsStrict()
        );
    }
}
