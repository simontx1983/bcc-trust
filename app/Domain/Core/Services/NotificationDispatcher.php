<?php
/**
 * Notification Dispatcher — translates §A3 BCC events into
 * peepso_notifications rows per §I1.
 *
 * One method per subscribed event. Each method:
 *   1. Resolves the recipient (the user who should be notified)
 *   2. Builds a server-rendered message string per §A2
 *   3. Calls PeepSoNotificationWriter — PeepSo handles opt-out /
 *      block / dedupe / SSE poke
 *
 * Why subscribe sync (not Action Scheduler queued):
 *   - PeepSo's add_notification is a single insert + a couple of
 *     usermeta reads. Sub-millisecond cost, well inside the §L1
 *     300ms budget.
 *   - The originating request would gain little from queuing: the
 *     reaction / review / card-pull writes are themselves the
 *     bottleneck, not the notification write.
 *   - Try/catch wraps every dispatch so a notification failure
 *     never breaks the originating request. Failed writes log at
 *     warning level with the full event payload — that's the
 *     observability hook for §K1 abuse signals later.
 *
 * V1 coverage (§I2 launch checklist):
 *   - bcc_review_published       → notify page owner
 *   - bcc_card_watched           → notify followee user
 *   - bcc_rank_awarded           → notify the user (self-notification
 *                                   — gives an audit trail beyond the
 *                                   §O1.2 Heavy toast)
 *   - bcc_trust_endorsement_added → notify page owner (V1.5 follow-up)
 *   - user_register              → self-notification welcome on signup
 *                                   (V2 Phase 2 retention slice — proves
 *                                   the bell channel works within
 *                                   seconds of opting in; idempotent via
 *                                   `bcc_welcomed` user_meta)
 *
 * @mention dispatch (V2 retention slice, locked 2026-05-11):
 *   - onMentioned + dispatchMentionsFor land bell + push events when
 *     @{handle} tokens are present in a post or comment body. Wired
 *     via `bcc_post_created` / `bcc_comment_created` subscribers in
 *     Plugin.php — original-write only. NO edit hook is subscribed;
 *     the edit-as-ping abuse vector is structurally closed.
 *   - Dedup is structural: MentionExtractor::extractUserIds returns
 *     unique-by-first-occurrence ids, so three `@bob` tokens in one
 *     post produce exactly one bell row for Bob.
 *   - Across posts (F-415): at most one mention bell per (mentioner,
 *     mentionee) per 5 minutes, across posts, comments and quotes; later
 *     mentions in the window fold into it, and push still counts them.
 *
 * Primary-Hall post dispatch (V2 retention slice, locked 2026-05-11):
 *   - dispatchPrimaryHallPostFor + onPostInPrimaryHall fan out
 *     `HALL_POST` bell + push events to every user whose
 *     `bcc_primary_hall_group_id` matches the post's group_id.
 *   - Wired via a SECOND `bcc_post_created` subscriber in Plugin.php
 *     at priority 31 (after the mention subscriber at 30) — both
 *     events can fire for the same post (intentional independence;
 *     mention = "you were called out", hall-post = "activity in
 *     your Hall"). Mention and Hall-post each carry their own
 *     pref toggle.
 *   - Always async via AsyncDispatcher — a popular Hall could fan
 *     out to thousands of recipients; sync would blow the §L1 300ms
 *     request budget. The originating post-create returns
 *     immediately; the async worker handles the dispatcher loop.
 *   - Coalesced via 5-min per-(recipient, group) transient on bell
 *     and the existing PushDispatcher debounce on push.
 *
 * Comment-received dispatch (V2 retention slice, locked 2026-05-13;
 * reply routing added 2026-07-19):
 *   - onCommentReceived sends a `COMMENT_RECEIVED` bell + push to the
 *     PARENT POST's author when someone comments on their post, and —
 *     when the comment is a threaded reply — to the replied-to
 *     comment's author ("replied to your comment"). Post owner ==
 *     replied-to author collapses to the reply notification only.
 *   - Wired via a SECOND `bcc_comment_created` subscriber in Plugin.php
 *     at priority 31 (after the mention subscriber at 30). If the
 *     commenter @-tags the post author, BOTH dispatchers fire for the
 *     same recipient — semantically distinct events (mention =
 *     "called out"; comment-received = "your post has activity"),
 *     each independently toggleable in prefs.
 *   - At most two recipients; no fan-out cost concern, dispatch is sync.
 *   - Coalesced via 5-min per-(recipient, post) transient on bell so
 *     a hot post doesn't spam the author; push self-debounces.
 *
 * Deferred (per §P parking lot): follow-posts (cross-graph, expensive).
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, §I1)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoNotificationWriter;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Services\BadgesService;
use BCC\Trust\Core\Services\Mentions\MentionExtractor;
use BCC\Trust\Core\Services\Mentions\MentionPolicy;
use BCC\Trust\Core\Support\NotificationPrefs;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\RankCatalog;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class NotificationDispatcher
{
    /**
     * @param \Closure(int, int): bool $canViewActivity may this member
     *        (2nd argument) open this activity's permalink (1st)? The
     *        permalink's own gate, FeedRankingService::canView(); a mention,
     *        primary-Hall, comment or reply bell is owed only on a yes
     *        (recipientCanOpen()). May throw when the read did not run.
     */
    public function __construct(
        private readonly PageOwnerResolver $pageOwnerResolver,
        private readonly PushDispatcher $pushDispatcher,
        private readonly CommentRepository $commentRepository,
        private readonly \Closure $canViewActivity,
    ) {
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_review_published — review on a page
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the page owner when someone publishes a review on
     * their page. Skips self-reviews (claimed operators reviewing
     * their own page).
     */
    public function onReviewPublished(int $authorId, int $pageId, int $voteId, string $explanation): void
    {
        unset($explanation, $voteId); // body content stays on the card; notification is the meta event
        if ($authorId <= 0 || $pageId <= 0) {
            return;
        }
        try {
            $ownerId = $this->pageOwnerResolver->getPageOwner($pageId);
            if ($ownerId <= 0 || $ownerId === $authorId) {
                return;
            }

            $actorHandle = self::resolveHandle($authorId);
            // Member self-pages have no wp_post to name — and the
            // recipient IS the reviewed member (PageOwnerResolver), so
            // second person reads correctly. Push payload gets
            // page_name='' and degrades to its generic branch.
            if (MemberSelfPageService::isSelfPage($pageId)) {
                $pageName = '';
                $message  = sprintf('@%s reviewed your profile.', $actorHandle);
            } else {
                $pageName = self::resolvePageName($pageId);
                $message  = $pageName !== ''
                    ? self::bellText('@%s reviewed %s.', $actorHandle, $pageName)
                    : sprintf('@%s reviewed your page.', $actorHandle);
            }

            $bellId = $this->writeBell(
                $authorId,
                $ownerId,
                $message,
                NotificationType::REVIEW,
                $pageId,
                0
            );

            // V2 Phase 1: queue a push to the page owner. The dispatcher
            // self-gates on push prefs + 5-min debounce so this is safe
            // to call unconditionally — bell + push toggles are
            // independent surfaces.
            $this->pushDispatcher->enqueue($ownerId, 'review', [
                'actor_handle'    => $actorHandle,
                'page_id'         => $pageId,
                'page_name'       => $pageName,
                'notification_id' => $bellId,
            ], $authorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] review dispatch failed', [
                'author_id' => $authorId,
                'page_id'   => $pageId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_review_reply_published — the reviewed party replied (F-345)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Bell the reviewer when the reviewed party replies to their review.
     * In-app only (NotificationType::BELL_ONLY), behind the
     * `bell_bcc_review_reply` preference (default on). external_id is the
     * reviewed page, so the row links to it like a review bell does.
     */
    public function onReviewReplyPublished(int $replierId, int $reviewerId, int $pageId, int $voteId, int $actId): void
    {
        unset($voteId, $actId); // the bell is the meta event; the reply renders on the review
        if ($replierId <= 0 || $reviewerId <= 0 || $replierId === $reviewerId) {
            return;
        }
        try {
            // F-578: on a card page the reply can stand as the page's own
            // response, so its bell speaks as the page and names no one
            // (NotificationViewService::speaksAsPage(), which the bell list
            // and the digest also follow). The replier stays the row's sender,
            // so PeepSo's block suppression and the bell list's blocked-actor
            // filter still apply; the readers never show them.
            if (NotificationViewService::speaksAsPage(NotificationType::REVIEW_REPLY, $pageId)) {
                $message = NotificationViewService::pageVoiceReplyMessage($pageId);
                $name    = trim(self::resolvePageName($pageId));
                if ($name !== '') {
                    // It starts with the page's name; only the stored copy is shortened.
                    $message = self::bellText('%s' . substr($message, strlen($name)), $name);
                }
            } else {
                $message = sprintf('@%s replied to your review.', self::resolveHandle($replierId));
            }

            $this->dispatch(
                $replierId,
                $reviewerId,
                $message,
                NotificationType::REVIEW_REPLY,
                $pageId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] review reply dispatch failed', [
                'replier_id'  => $replierId,
                'reviewer_id' => $reviewerId,
                'page_id'     => $pageId,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_profile_post_created — somebody wrote on your profile
    // ──────────────────────────────────────────────────────────────────

    /**
     * Tell the owner of a profile that somebody wrote on it. In-app only
     * (NotificationType::BELL_ONLY), behind its own switch. Needs no window:
     * the writer's daily limit is the limit here too.
     */
    public function onProfilePostCreated(int $writerId, int $ownerId, int $actId): void
    {
        if ($writerId <= 0 || $ownerId <= 0 || $actId <= 0 || $writerId === $ownerId) {
            return;
        }
        try {
            $this->dispatch(
                $writerId,
                $ownerId,
                sprintf('@%s wrote on your profile.', self::resolveHandle($writerId)),
                NotificationType::PROFILE_POST,
                $actId,
                $actId
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] profile post dispatch failed', [
                'writer_id' => $writerId,
                'owner_id'  => $ownerId,
                'act_id'    => $actId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_card_watched — someone watched (followed) you
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the owner when someone watches their card. Self-watches
     * are not possible from the watchlist UI; we still guard.
     *
     * Note: watches run through §C3's batch aggregator on the feed
     * side (one feed item per 10-min window). The notification side
     * is intentionally per-event for now — a watch-batch-collapse
     * pattern would be V2 work after we see the volume.
     *
     * @param string $targetKind 'validator'|'project'|'creator'|'member'
     */
    public function onCardWatched(int $viewerId, int $followId, string $targetKind, int $targetId): void
    {
        unset($followId);
        if ($viewerId <= 0 || $targetId <= 0) {
            return;
        }
        try {
            $recipientId = self::resolveWatchRecipient(
                $viewerId,
                $targetKind,
                $targetId,
                fn (int $pageId): int => $this->pageOwnerResolver->getPageOwner($pageId)
            );
            if ($recipientId <= 0) {
                return;
            }

            $actorHandle = self::resolveHandle($viewerId);
            $message     = sprintf('@%s watched your card.', $actorHandle);

            $this->dispatch(
                $viewerId,
                $recipientId,
                $message,
                NotificationType::CARD_WATCHED,
                $viewerId, // external_id → actor profile (where the followee likely wants to land)
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] pull dispatch failed', [
                'viewer_id' => $viewerId,
                'target_id' => $targetId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * Who hears about a watch: 0 means nobody.
     *
     * ⚠ `$targetId` is a USER id only for 'member'. For every page kind it
     * is a POST id, so it must never be used as a recipient directly — that
     * would notify whichever unrelated user shares the number. An unclaimed
     * placeholder page has no owner and resolves to 0.
     *
     * @param callable(int): int $pageOwnerOf Page id → owner user id, 0 if none.
     */
    public static function resolveWatchRecipient(
        int $viewerId,
        string $targetKind,
        int $targetId,
        callable $pageOwnerOf
    ): int {
        $recipientId = $targetKind === 'member' ? $targetId : $pageOwnerOf($targetId);

        return $recipientId === $viewerId ? 0 : $recipientId;
    }

    // NOTE: the bcc_trust_endorsement_added bell/push subscriber was
    // retired with the legacy endorse write path — vouch casts dispatch
    // owner notifications via the bcc_attestation_created subscribers.

    // ──────────────────────────────────────────────────────────────────
    // bcc_rank_awarded — self-notification, audit trail beyond toast
    // ──────────────────────────────────────────────────────────────────

    /**
     * Drop a self-notification when a user's auto-derived rank
     * climbs. The §O1.2 Heavy celebration handles the in-the-moment
     * dopamine; this row gives the user something to scroll back to
     * in the bell dropdown a week later.
     *
     * `from_user` and `to_user` are intentionally the same id —
     * PeepSo accepts that and the row reads naturally ("You earned
     * Journeyman.").
     */
    /**
     * §23.4 demotion notice — plain statement of the new rank, no
     * shaming, no cadence pressure (the §14.2 recovery view on
     * /me/progression carries the how-to-recover detail).
     */
    public function onRankDemoted(int $userId, string $newRank): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $label = RankCatalog::getLabel($newRank);
            if ($label === null) {
                return;
            }

            $this->dispatch(
                $userId,
                $userId,
                sprintf('Your rank is now %s.', $label),
                NotificationType::RANK_DEMOTED,
                $userId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] rank demotion dispatch failed', [
                'user_id' => $userId,
                'rank'    => $newRank,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Rank Phase 8 — recovery + misconduct notices (§14.2 / §15 / §12.3)
    //
    // All self-notifications, bell-only (no push — none are urgent).
    // Copy discipline mirrors the §23.4 demotion note above: plain,
    // deadline-framed statements. Never a schedule nudge (§2.7) — the
    // member is told WHAT is true and WHERE to see details, not what
    // they ought to be doing on a cadence.
    // ──────────────────────────────────────────────────────────────────

    /**
     * §14.1 recovery grace started. States the deadline and that some
     * privileges are paused, and points at the progression page (which
     * carries the paused-privilege list + requirement detail).
     *
     * @param string $deadline MySQL UTC datetime (rank_state.recovery_deadline).
     */
    public function onRankRecoveryStarted(int $userId, string $deadline): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $date    = substr($deadline, 0, 10);
            $message = sprintf(
                'Your rank entered recovery. You have until %s to restore its requirements; some privileges are paused until recovery ends. Your progression page shows the details.',
                $date
            );

            $this->dispatch(
                $userId,
                $userId,
                $message,
                NotificationType::RANK_RECOVERY_STARTED,
                $userId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] recovery-started dispatch failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Recovery window mark (fired by the daily evaluate at exactly 30
     * and 7 whole days remaining). Deadline-framed statement — not a
     * schedule nudge.
     */
    public function onRankRecoveryReminder(int $userId, int $daysLeft): void
    {
        if ($userId <= 0 || $daysLeft <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                sprintf('Your rank recovery window has %d days remaining.', $daysLeft),
                NotificationType::RANK_RECOVERY_REMINDER,
                $userId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] recovery-reminder dispatch failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * §12.3 inactivity decay is actively reducing the member's score.
     * The engine gates re-notification to once per 30 days (usermeta
     * stamp); the copy is a plain state statement.
     */
    public function onRankDecayWarning(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                'Inactivity is reducing your rank score.',
                NotificationType::RANK_DECAY_WARNING,
                $userId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] decay-warning dispatch failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * A §15 misconduct finding was recorded against the member. Plain
     * statement, no shaming; the progression page carries the finding
     * detail and the appeal entry point. external_id = the finding id.
     */
    public function onRankFindingIssued(int $userId, int $findingId): void
    {
        if ($userId <= 0 || $findingId <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                'A conduct finding was recorded on your account. You can review it and request an appeal from your progression page.',
                NotificationType::RANK_FINDING_ISSUED,
                $findingId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] finding-issued dispatch failed', [
                'user_id'    => $userId,
                'finding_id' => $findingId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * §15.5 reconsideration outcome for upheld / reduced / remanded
     * (a REVERSAL sends the dedicated restoration notice below
     * instead — one bell per event, never both).
     */
    public function onRankAppealOutcome(int $userId, int $findingId, string $decision): void
    {
        if ($userId <= 0 || $findingId <= 0) {
            return;
        }
        try {
            $message = match ($decision) {
                'upheld'   => 'Your appeal was reviewed. The finding was upheld.',
                'reduced'  => "Your appeal was reviewed. The finding's penalty was reduced.",
                'remanded' => 'Your appeal was reviewed. The finding was sent back for further review.',
                default    => 'Your appeal was reviewed.',
            };

            $this->dispatch(
                $userId,
                $userId,
                $message,
                NotificationType::RANK_APPEAL_OUTCOME,
                $findingId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] appeal-outcome dispatch failed', [
                'user_id'    => $userId,
                'finding_id' => $findingId,
                'decision'   => $decision,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * §15.5 reversal — the restoration statement. Score restoration is
     * deterministic (the promotion engine re-evaluates without the
     * finding), so the copy can assert it plainly.
     */
    public function onRankFindingReversed(int $userId, int $findingId): void
    {
        if ($userId <= 0 || $findingId <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                'A finding on your account was reversed. Your rank score and standing have been restored.',
                NotificationType::RANK_FINDING_REVERSED,
                $findingId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] finding-reversed dispatch failed', [
                'user_id'    => $userId,
                'finding_id' => $findingId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    public function onRankAwarded(int $userId, string $newRank, string $oldRank): void
    {
        unset($oldRank);
        if ($userId <= 0) {
            return;
        }
        try {
            $label = RankCatalog::getLabel($newRank);
            if ($label === null) {
                return;
            }
            $message = sprintf('You earned the %s rank.', $label);

            $this->dispatch(
                $userId,
                $userId,
                $message,
                NotificationType::RANK_UP,
                $userId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] rank dispatch failed', [
                'user_id' => $userId,
                'rank'    => $newRank,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // user_register — first-touch welcome on signup
    // ──────────────────────────────────────────────────────────────────

    /**
     * Drop a welcome bell notification when a new user account is
     * created. Self-notification (from_user = to_user = the new user)
     * — same shape as `onRankAwarded`. The point isn't to surface a
     * social event; it's to prove the notification channel works the
     * moment the user reaches the bell, so opt-ins they made during
     * onboarding aren't met by silence for days.
     *
     * Idempotency: `bcc_welcomed` user_meta gates the dispatch. Once
     * set, the welcome will never fire again for this user — even if
     * `user_register` somehow re-fires (it shouldn't, but defense in
     * depth). The meta value is the signup timestamp, which doubles
     * as a "when did this account join" marker for future cohort
     * analysis without touching wp_users.
     *
     * Hooks into the WordPress core `user_register` action so it
     * fires for ANY user creation path — /auth/signup, wp-admin Add
     * User, wp-cli, partner integrations. New BCC users get the
     * welcome regardless of how they were created.
     */
    public function onUserSignup(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        // Idempotency guard — meta_key write is atomic via WordPress's
        // wp_options-style upsert. A duplicate user_register event would
        // see the meta and bail.
        $existing = get_user_meta($userId, 'bcc_welcomed', true);
        if ($existing !== '' && $existing !== false) {
            return;
        }

        try {
            $message = 'Welcome to the Floor. Look up a validator, join a Hall, or say hello in a post.';
            $this->dispatch(
                $userId,
                $userId,
                $message,
                NotificationType::WELCOME,
                $userId,
                0
            );
            update_user_meta($userId, 'bcc_welcomed', (string) time());
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] welcome dispatch failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_post_created / bcc_comment_created — @-mention dispatch
    // ──────────────────────────────────────────────────────────────────

    /**
     * Extract every @-mention from $body, apply the policy filter (same
     * gate as write-time validation in PostsService::validateMentions /
     * CommentService::validateMentions — banned/blocked/private targets
     * are silently dropped), then drop a bell + push for each surviving
     * mentionee.
     *
     * Dedup is structural: MentionExtractor::extractUserIds returns
     * unique-by-first-occurrence ids, so three `@bob` tokens in one
     * body produce exactly one bell row for Bob. The 10-mentions-per-
     * post cap is already enforced at write-time validation — we don't
     * re-cap here (a hand-crafted body that smuggled past the
     * validator would still be bounded by the MentionPolicy filter,
     * which is the load-bearing privacy gate).
     *
     * Wrapped in try/catch at the orchestrator level so a single bad
     * mentionee never aborts the rest of the batch and never bubbles
     * to the originating write. Per-mentionee failures are already
     * caught inside onMentioned.
     *
     * ⚠ AUDIENCE (bug finder, 2026-11-18). MentionPolicy checks only WHO
     * may be mentioned, never whether they can see the post. A mentionee is
     * therefore notified only when the permalink the bell links to ($actId:
     * the post, or for a comment its parent post) would show it to them
     * (recipientCanOpen()). Anyone else is dropped SILENTLY: the author is
     * never told why, as in the DM recipient picker.
     * Rationale: F-413 (private tracker).
     *
     * @param int    $authorId   user_id of the post/comment author
     * @param int    $postId     wp_post.ID of the post containing the body
     *                           (used as `external_id` in the bell row)
     * @param string $body       raw `wp_posts.post_content` (untouched —
     *                           the extractor strips PeepSo's token shape)
     * @param int    $actId      activity row id whose URL the bell should
     *                           deep-link to. For post mentions this is
     *                           the post's own act_id; for comment
     *                           mentions this is the PARENT post's act_id
     *                           so the user lands on the post on the
     *                           floor (the FE has no comment-anchor
     *                           consumer in V1 — see api-contract §4.18).
     * @param bool   $isComment  true when the body is a comment, false
     *                           for status/photo/gif post bodies
     * @param int    $profileOwnerId the member whose profile the post is on,
     *                           0 for a post with a page of its own: the
     *                           push then opens that profile
     */
    public function dispatchMentionsFor(
        int $authorId,
        int $postId,
        string $body,
        int $actId,
        bool $isComment,
        int $profileOwnerId = 0
    ): void {
        if ($authorId <= 0 || $postId <= 0 || $body === '') {
            return;
        }
        try {
            $candidates = MentionExtractor::extractUserIds($body);
            if ($candidates === []) {
                return;
            }
            // Re-apply the same policy gate as write-time validation.
            // In a sync request this is identical to the validator's
            // pass (no race); the second call costs one bounded
            // WP_User_Query but keeps the dispatcher safe even if a
            // future code path skips validateMentions.
            $allowed = MentionPolicy::filterMentionable($authorId, $candidates);
            if ($allowed === []) {
                return;
            }
            $link = NotificationViewService::profilePostLink($profileOwnerId, $actId);
            foreach ($allowed as $mentioneeId) {
                // Self-mentions are skipped in onMentioned(); skipping them
                // here as well saves a permalink check per post.
                if ($mentioneeId === $authorId || !$this->recipientCanOpen($actId, $mentioneeId, 'mention')) {
                    continue;
                }
                $this->onMentioned($authorId, $mentioneeId, $postId, $actId, $isComment, $link);
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] mention dispatch orchestrator failed', [
                'author_id'  => $authorId,
                'post_id'    => $postId,
                'is_comment' => $isComment,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * May $recipientId open the permalink a bell would link to? The
     * permalink's own gate (GET /feed/{id}), so a bell about a post (a
     * mention, a post in the member's primary Hall, a comment or reply) only
     * goes to someone the link would show it to. Asked per recipient with an
     * explicit viewer id, so it holds in the async fan-out (no current user
     * there).
     *
     * Fails CLOSED: with no act id there is no permalink to show, and a
     * read that did not run is not a yes. A dropped bell is the cheap
     * mistake. Rationale: F-413, F-414 (private tracker).
     *
     * @param string $bell the bell kind, for the log line only
     */
    private function recipientCanOpen(int $actId, int $recipientId, string $bell): bool
    {
        if ($actId <= 0) {
            return false;
        }
        try {
            return ($this->canViewActivity)($actId, $recipientId) === true;
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] ' . $bell . ' audience check failed; no bell', [
                'act_id'       => $actId,
                'recipient_id' => $recipientId,
                'error'        => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * F-415: one mention bell per (mentioner, mentionee) per 5 minutes.
     *
     * The same window as the hall-post and comment-received bells and the
     * push debounce, so every mention push sits on at least one mention
     * bell. It bounds a flood (quotes are unlimited, and the write throttles
     * alone allowed hundreds of bells an hour from one member to another) to
     * 12 an hour, while repeat mentions in one conversation fold into the
     * bell the member already has. A slow flood beyond that is what blocking
     * is for (MentionPolicy drops a blocked pair).
     */
    private const MENTION_BELL_WINDOW_SECS = 300;

    /**
     * The window's key: mentioner and mentionee only. No post id and no
     * kind, so a new post, comment or quote cannot reopen it.
     */
    private static function mentionBellWindowKey(int $authorId, int $mentioneeId): string
    {
        return sprintf('bcc_mention_bell_%d_%d', $authorId, $mentioneeId);
    }

    /**
     * Dispatch a single mention bell + push. Mirrors the other single-recipient
     * dispatchers — sync write, self-skip, per-recipient error log. The
     * shared dispatch() helper applies the bell pref gate; the push
     * dispatcher self-gates on the push pref + 5-min debounce.
     *
     * The bell goes through the F-415 mention window
     * (MENTION_BELL_WINDOW_SECS); the push does not. A read of the window
     * that fails reads as an open window, so a first mention is never left
     * without its bell (claimBellWindow()); a bell write that fails releases
     * the window it claimed.
     *
     * Marked public so it can be exercised by unit tests; the
     * orchestrator above is the canonical entry point in production.
     *
     * @param string $link what the push opens; '' = the post's own page
     */
    public function onMentioned(
        int $authorId,
        int $mentioneeId,
        int $postId,
        int $actId,
        bool $isComment,
        string $link = ''
    ): void {
        if ($authorId <= 0 || $mentioneeId <= 0 || $postId <= 0) {
            return;
        }
        if ($mentioneeId === $authorId) {
            // Self-mention: same posture as self-reactions. The composer
            // doesn't currently strip self-tokens, so this is the
            // load-bearing skip.
            return;
        }
        try {
            $actorHandle = self::resolveHandle($authorId);
            $message     = $isComment
                ? sprintf('@%s mentioned you in a comment.', $actorHandle)
                : sprintf('@%s mentioned you in a post.', $actorHandle);

            // F-415: at most one mention bell per (mentioner, mentionee) per
            // window, whatever carried the mention (post, comment or quote).
            // A later mention in the window folds into the bell already
            // written; the push below still counts it.
            $windowKey = self::mentionBellWindowKey($authorId, $mentioneeId);
            $bellId    = 0;
            if (self::claimBellWindow($windowKey, self::MENTION_BELL_WINDOW_SECS)) {
                $bellId = $this->writeBell(
                    $authorId,
                    $mentioneeId,
                    $message,
                    NotificationType::MENTION,
                    $postId,
                    $actId
                );
                if ($bellId === self::BELL_WRITE_FAILED) {
                    // The bell this window was claimed for was never written:
                    // release it, or the next mention would fold into nothing.
                    delete_transient($windowKey);
                }
            }

            // Parallel push enqueue for EVERY mention, folded ones included —
            // debounced to one push per (recipient, 'mention') per 5 min,
            // count-aggregated, so the count stays true. Only mentions that
            // passed the audience gate get here (dispatchMentionsFor()).
            // PushDispatcher::enqueue self-gates on push prefs.
            $this->pushDispatcher->enqueue($mentioneeId, 'mention', [
                'actor_handle'    => $actorHandle,
                'post_id'         => $postId,
                'act_id'          => $actId,
                'is_comment'      => $isComment,
                'link'            => $link,
                'notification_id' => $bellId,
            ], $authorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] mention dispatch failed', [
                'author_id'    => $authorId,
                'mentionee_id' => $mentioneeId,
                'post_id'      => $postId,
                'is_comment'   => $isComment,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_primary_hall_post_fanout (async) — primary-Hall post dispatch
    // ──────────────────────────────────────────────────────────────────

    /** 5-min per-(recipient, group) bell-coalescing window. */
    private const HALL_POST_BELL_WINDOW_SECS = 300;

    /** Recipient hard cap per fan-out — revisit when a real Hall crosses ~500. */
    private const HALL_POST_RECIPIENT_CAP = 1000;

    /**
     * Fan out a "new post in your primary Hall" event to every user
     * whose `bcc_primary_hall_group_id` user_meta points at this group.
     * Called from the `bcc_primary_hall_post_fanout` async worker
     * (Plugin.php) — Plugin.php pre-gates that the group is a Hall
     * before enqueueing, so the orchestrator can trust the caller most
     * of the time but re-verifies (defense in depth — a Hall could be
     * deleted between enqueue and worker pickup).
     *
     * Recipient cap of HALL_POST_RECIPIENT_CAP prevents a runaway
     * "Hall with 50k members" from blowing the worker. Today no Hall
     * approaches this; cursor pagination across multiple async jobs is
     * the future move when one does.
     *
     * Wrapped in try/catch so a single bad recipient never aborts the
     * batch and never bubbles to the async worker.
     */
    public function dispatchPrimaryHallPostFor(
        int $authorId,
        int $postId,
        int $actId,
        int $groupId
    ): void {
        if ($authorId <= 0 || $postId <= 0 || $groupId <= 0) {
            return;
        }
        try {
            // Re-verify the group is still a Hall. PeepSoGroupRepository::
            // findHallById applies the `_bcc_group_kind='hall'` meta filter,
            // so a null return means it was deleted, un-marked, or never
            // was a Hall. Either way: don't dispatch.
            $group = PeepSoGroupRepository::findHallById($groupId);
            if ($group === null) {
                return;
            }
            $hallName = isset($group->post_title) ? (string) $group->post_title : '';
            $hallSlug = isset($group->post_name)  ? (string) $group->post_name  : '';

            $recipients = PeepSoGroupRepository::findUsersByPrimaryHall(
                $groupId,
                self::HALL_POST_RECIPIENT_CAP
            );
            if ($recipients === []) {
                return;
            }

            $authorHandle = self::resolveHandle($authorId);

            foreach ($recipients as $recipientId) {
                $this->onPostInPrimaryHall(
                    $authorId,
                    $recipientId,
                    $postId,
                    $actId,
                    $groupId,
                    $authorHandle,
                    $hallName,
                    $hallSlug
                );
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] hall-post orchestrator failed', [
                'author_id' => $authorId,
                'post_id'   => $postId,
                'group_id'  => $groupId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * Dispatch a single primary-Hall post bell + push. Same
     * shape as the other single-recipient dispatchers — self-skip, per-recipient error log,
     * shared dispatch() helper for bell write, PushDispatcher::enqueue
     * for push.
     *
     * Bell coalescing: a 5-min per-(recipient, group) transient gates
     * the bell write. The transient is set BEFORE the dispatch call
     * even if the bell pref is disabled — this keeps coalescing
     * consistent regardless of pref state, so toggling the pref
     * mid-window doesn't produce a surprise burst when re-enabled.
     *
     * Push: always enqueued (PushDispatcher self-debounces on its own
     * 5-min (recipient, eventType) window and self-gates on push prefs).
     *
     * Audience: neither the bell nor the push goes to a recipient who
     * could not open the post they link to (recipientCanOpen(), the
     * permalink's own gate; fails closed). Checked before the bell window
     * is claimed. Rationale: F-414 (private tracker).
     *
     * Marked public so it can be exercised by unit tests; the
     * orchestrator above is the canonical entry point in production.
     */
    public function onPostInPrimaryHall(
        int $authorId,
        int $recipientId,
        int $postId,
        int $actId,
        int $groupId,
        string $authorHandle,
        string $hallName,
        string $hallSlug
    ): void {
        if ($authorId <= 0 || $recipientId <= 0 || $groupId <= 0) {
            return;
        }
        if ($recipientId === $authorId) {
            // Self-skip: the author posted, they know. Defensively
            // duplicated by dispatch()'s $toUserId !== $fromUserId check.
            return;
        }
        // Only someone who could open the post gets its bell and push.
        // Asked BEFORE the bell window is claimed, so a post they may not
        // open never uses up their window for the Hall.
        if (!$this->recipientCanOpen($actId, $recipientId, 'hall-post')) {
            return;
        }
        try {
            $transientKey = sprintf(
                'bcc_hall_post_notified_%d_%d',
                $recipientId,
                $groupId
            );

            $bellId = 0;
            if (self::claimBellWindow($transientKey, self::HALL_POST_BELL_WINDOW_SECS)) {
                $message = $hallName !== ''
                    ? self::bellText('@%s posted in %s.', $authorHandle, $hallName)
                    : sprintf('@%s posted in your Hall.', $authorHandle);

                $bellId = $this->writeBell(
                    $authorId,
                    $recipientId,
                    $message,
                    NotificationType::HALL_POST,
                    $groupId,   // external_id → the Hall group
                    $actId
                );
            }

            // Push always enqueues — its own 5-min debounce coalesces
            // rapid bursts into "N new posts in {Hall}." The bell
            // coalescing is independent of push aggregation; both align
            // on the same 5-min window so a user sees at most one bell +
            // one push per Hall per window.
            $this->pushDispatcher->enqueue($recipientId, 'hall_post', [
                'actor_handle'    => $authorHandle,
                'group_id'        => $groupId,
                'hall_name'       => $hallName,
                'hall_slug'       => $hallSlug,
                'act_id'          => $actId,
                'notification_id' => $bellId,
            ], $authorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] hall-post dispatch failed', [
                'author_id'    => $authorId,
                'recipient_id' => $recipientId,
                'group_id'     => $groupId,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_comment_created (sync) — comment-on-your-post dispatch
    // ──────────────────────────────────────────────────────────────────

    /** 5-min per-(recipient, post) bell-coalescing window — matches HALL_POST. */
    private const COMMENT_RECEIVED_BELL_WINDOW_SECS = 300;

    /**
     * Notify the right people when a comment lands on a post.
     *
     * Top-level comment → the parent-post author ("commented on your
     * post"). Reply (the new comment carries a PARENT_META_KEY link) →
     * the replied-to comment's author ("replied to your comment") AND
     * the post author. When those are the same user, only the reply
     * notification is sent — never both. Self-skips throughout: nobody
     * is notified about their own activity.
     *
     * A parent link that no longer resolves (comment deleted or
     * unpublished between write and dispatch) degrades to top-level:
     * the post owner still hears about the activity.
     *
     * Recipient resolution lives in this method (not the Plugin.php
     * subscriber) so the subscriber stays a thin trigger and the lookup
     * logic lives in one place alongside the bell-write logic. The
     * pure decision table is resolveCommentRecipients (unit-testable
     * without WP).
     *
     * Bell coalescing: a 5-min per-(recipient, post) transient gates
     * the bell write so a hot post (50 comments in 10 min) doesn't
     * produce 50 bell rows for the post author. Recipient-scoped, so
     * the comment author and post author never share a window. Push
     * always enqueues — PushDispatcher's own 5-min (recipient,
     * eventType) debounce coalesces rapid bursts.
     *
     * If the commenter @-tagged a recipient, the mention dispatcher
     * ALSO fires for the same recipient. Both events are sent — they're
     * semantically distinct (mention = "called out"; comment-received
     * = "your post/comment has activity") and independently toggleable.
     * See the @see note on dispatchMentionsFor.
     */
    public function onCommentReceived(int $commenterId, int $parentActId, int $newCommentPostId): void
    {
        if ($commenterId <= 0 || $parentActId <= 0) {
            return;
        }
        try {
            // Resolve parent post → its author. Mirrors resolveActAuthor
            // shape; inlined here because we need both the post_id AND
            // the author for the dispatch payload.
            $parentAct = PeepSoActivityRepository::getById($parentActId);
            if ($parentAct === null) {
                return;
            }
            // F-265: no comment, reply or mention bell for a post that is
            // deleted (get_post() below still returns a trashed post) or
            // moderation-hidden. Shared liveness rule.
            if (!\BCC\Trust\Core\Services\FeedItemReportVisibility::isLiveWith(
                $parentAct,
                \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()
            )) {
                return;
            }
            $parentPostId = isset($parentAct->act_external_id) ? (int) $parentAct->act_external_id : 0;
            if ($parentPostId <= 0) {
                return;
            }
            $parentPost = get_post($parentPostId);
            if (!$parentPost instanceof \WP_Post) {
                return;
            }
            $postAuthorId = (int) $parentPost->post_author;

            // Threading: a reply stores its parent comment's act_id in
            // PARENT_META_KEY on its OWN wp_post (the event doesn't
            // carry it). getCommentMeta's publish-status check is what
            // implements the degrade-to-top-level rule above.
            $parentCommentAuthorId = 0;
            $parentCommentActId    = $newCommentPostId > 0
                ? (int) get_post_meta($newCommentPostId, CommentRepository::PARENT_META_KEY, true)
                : 0;
            if ($parentCommentActId > 0) {
                $parentComment = $this->commentRepository->getCommentMeta($parentCommentActId);
                if ($parentComment !== null && isset($parentComment->author_id)) {
                    $parentCommentAuthorId = (int) $parentComment->author_id;
                }
            }

            $recipients = self::resolveCommentRecipients(
                $commenterId,
                $postAuthorId,
                $parentCommentAuthorId
            );
            if ($recipients['reply'] <= 0 && $recipients['owner'] <= 0) {
                return;
            }

            $actorHandle = self::resolveHandle($commenterId);
            $link        = NotificationViewService::profilePostLink(ProfilePostAccess::profileOwnerOf($parentAct), $parentActId);

            if ($recipients['reply'] > 0) {
                $this->notifyCommentRecipient(
                    $commenterId,
                    $recipients['reply'],
                    sprintf('@%s replied to your comment.', $actorHandle),
                    $actorHandle,
                    $parentPostId,
                    $parentActId,
                    true,
                    $link
                );
            }
            if ($recipients['owner'] > 0) {
                $this->notifyCommentRecipient(
                    $commenterId,
                    $recipients['owner'],
                    sprintf('@%s commented on your post.', $actorHandle),
                    $actorHandle,
                    $parentPostId,
                    $parentActId,
                    false,
                    $link
                );
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] comment-received dispatch failed', [
                'commenter_id'  => $commenterId,
                'parent_act_id' => $parentActId,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * Pure decision table for comment-created recipients. 0 = nobody.
     *
     *   reply — the replied-to comment's author, unless it's the
     *           commenter themselves (self-reply) or unknown (0 =
     *           top-level comment / unresolvable parent).
     *   owner — the post author, unless it's the commenter (self-skip)
     *           or already the reply recipient (a reply to the post
     *           owner's own comment sends ONLY "replied to your
     *           comment", never both).
     *
     * @return array{reply: int, owner: int}
     */
    public static function resolveCommentRecipients(
        int $commenterId,
        int $postAuthorId,
        int $parentCommentAuthorId
    ): array {
        $reply = ($parentCommentAuthorId > 0 && $parentCommentAuthorId !== $commenterId)
            ? $parentCommentAuthorId
            : 0;
        $owner = ($postAuthorId > 0 && $postAuthorId !== $commenterId && $postAuthorId !== $reply)
            ? $postAuthorId
            : 0;
        return ['reply' => $reply, 'owner' => $owner];
    }

    /**
     * Shared bell + push leg for one comment-created recipient. Both
     * the "commented on your post" and "replied to your comment"
     * notifications ride the same COMMENT_RECEIVED type — same pref
     * toggle, same payload shape, same /?focus=<act_id> deep link —
     * only the server-rendered message differs (§I1, contract v1.45).
     *
     * Audience: neither the bell nor the push goes to a recipient who could
     * not open the post they link to (recipientCanOpen(), the permalink's
     * own gate; fails closed). Asked for BOTH recipients: a post's author
     * can have left the community it is in. Checked before the bell window
     * is claimed, so a refusal does not use it up.
     */
    private function notifyCommentRecipient(
        int $commenterId,
        int $recipientId,
        string $message,
        string $actorHandle,
        int $parentPostId,
        int $parentActId,
        bool $isReply,
        string $link = ''
    ): void {
        if (!$this->recipientCanOpen($parentActId, $recipientId, 'comment')) {
            return;
        }

        $transientKey = sprintf(
            'bcc_comment_received_notified_%d_%d',
            $recipientId,
            $parentPostId
        );

        $bellId = 0;
        if (self::claimBellWindow($transientKey, self::COMMENT_RECEIVED_BELL_WINDOW_SECS)) {
            $bellId = $this->writeBell(
                $commenterId,
                $recipientId,
                $message,
                NotificationType::COMMENT_RECEIVED,
                $parentPostId,   // external_id → the parent post
                $parentActId
            );
        }

        // Push always enqueues — its own 5-min debounce coalesces
        // rapid bursts. Bell coalescing is independent of push
        // aggregation; both align on the same 5-min window so a user
        // sees at most one bell + one push per post per window.
        $payload = [
            'actor_handle'    => $actorHandle,
            'post_id'         => $parentPostId,
            'act_id'          => $parentActId,
            'link'            => $link,
            'notification_id' => $bellId,
        ];
        if ($isReply) {
            // PushPayload::forCommentReceived branches its copy on this.
            $payload['is_reply'] = true;
        }
        $this->pushDispatcher->enqueue($recipientId, 'comment_received', $payload, $commenterId);
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_announcement_comment_created — comment under an announcement
    // ──────────────────────────────────────────────────────────────────

    /** Owner-approved wording, 2026-12-29. %s = the commenter's handle, the announcement's title. */
    public const ANNOUNCEMENT_COMMENT_MESSAGE = '@%s commented on your announcement "%s".';

    /**
     * Tell the page's operator that somebody commented under an announcement.
     *
     * To the operator of TODAY, not to whoever wrote it: after a hand-over
     * the thread is the new operator's to look after. Nobody hears of it when
     * the page has no operator or its claim is contested, and nobody of their
     * own comment.
     *
     * One bell per announcement until it is read, however many comments come.
     * It rides on COMMENT_RECEIVED, so on the member's switch for comments on
     * their posts. `not_act_id` stays 0, which is how the reader tells it from
     * a comment on a post. No push: its text speaks of a post.
     */
    public function onAnnouncementComment(int $commenterId, int $announcementId, int $pageId): void
    {
        if ($commenterId <= 0 || $announcementId <= 0 || $pageId <= 0) {
            return;
        }
        try {
            $owner = ClaimRepository::resolveVerifiedOperatorForPage($pageId);
            $operatorId = $owner['state'] === ClaimRepository::OPERATOR_RESOLVED ? (int) ($owner['user_id'] ?? 0) : 0;
            if ($operatorId <= 0 || $operatorId === $commenterId) {
                return;
            }
            $post = get_post($announcementId);
            if (!$post instanceof \WP_Post || self::unreadAnnouncementBell($operatorId, $announcementId)) {
                return;
            }

            $this->dispatch(
                $commenterId,
                $operatorId,
                self::bellText(
                    self::ANNOUNCEMENT_COMMENT_MESSAGE,
                    self::resolveHandle($commenterId),
                    trim(\BCC\Trust\Core\Support\PlainTextFields::textFromStored((string) $post->post_title))
                ),
                NotificationType::COMMENT_RECEIVED,
                $announcementId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] announcement comment bell failed', [
                'announcement_id' => $announcementId,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /** A read that fails says no: one bell too many is better than none. */
    private static function unreadAnnouncementBell(int $operatorId, int $announcementId): bool
    {
        try {
            return (new NotificationRepository())->hasUnreadAbout($operatorId, NotificationType::COMMENT_RECEIVED, $announcementId);
        } catch (RepositoryReadFailure) {
            return false;
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_attestation_created — V2 Trust Attestation Layer
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the target operator when someone vouches for or stands
     * behind them. Two distinct event types (ATTESTATION_VOUCH_RECEIVED
     * / ATTESTATION_STAND_BEHIND_RECEIVED) so the recipient can toggle
     * each in prefs independently.
     *
     * Structural self-skip: the service rejects self-attest before
     * dispatching; the guard here is defense-in-depth in case a future
     * code path slips one through.
     *
     * Bell shape: external_id is the attestation_id (so a future
     * "view this attestation" deep-link is structurally possible);
     * act_id is 0 (attestations are not anchored to activity rows).
     *
     * @param int    $attestorId    Author of the attestation
     * @param int    $attestationId The new attestation row id
     * @param string $targetKind    user_profile | *_card
     * @param int    $targetId      target row id (for push payload)
     * @param string $kind          vouch | stand_behind
     * @param int    $targetOwnerId Recipient (user_profile target → target user; *_card → post_author)
     */
    public function onAttestationCreated(
        int $attestorId,
        int $attestationId,
        string $targetKind,
        int $targetId,
        string $kind,
        int $targetOwnerId
    ): void {
        if ($attestorId <= 0 || $attestationId <= 0 || $targetOwnerId <= 0) {
            return;
        }
        if ($attestorId === $targetOwnerId) {
            return; // self-attest — structurally rejected upstream, DiD.
        }
        if ($kind !== 'vouch' && $kind !== 'stand_behind') {
            return; // unknown kind — drop silently.
        }
        try {
            $actorHandle = self::resolveHandle($attestorId);
            $message     = $kind === 'vouch'
                ? sprintf('@%s vouched for you.', $actorHandle)
                : sprintf('@%s is backing you.', $actorHandle);
            $type        = $kind === 'vouch'
                ? NotificationType::ATTESTATION_VOUCH_RECEIVED
                : NotificationType::ATTESTATION_STAND_BEHIND_RECEIVED;
            $pushEvent   = $kind === 'vouch'
                ? 'attestation_vouch_received'
                : 'attestation_stand_behind_received';

            $bellId = 0;
            if ($this->attestationBellOpen('created', $attestorId, $targetOwnerId, $kind)) {
                $bellId = $this->writeBell(
                    $attestorId,
                    $targetOwnerId,
                    $message,
                    $type,
                    $attestationId, // external_id → attestation row id
                    0               // no associated activity row
                );
            }

            // Parallel push enqueue — debounced to one push per
            // (recipient, eventType) per 5 min, count-aggregated.
            $this->pushDispatcher->enqueue($targetOwnerId, $pushEvent, [
                'actor_handle'    => $actorHandle,
                'attestation_id'  => $attestationId,
                'target_kind'     => $targetKind,
                'target_id'       => $targetId,
                'kind'            => $kind,
                'notification_id' => $bellId,
            ], $attestorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] attestation-created dispatch failed', [
                'attestor_id'    => $attestorId,
                'attestation_id' => $attestationId,
                'target_kind'    => $targetKind,
                'target_id'      => $targetId,
                'kind'           => $kind,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /** F-78: one bell per (event, attestor, recipient, kind) per window. */
    private const ATTESTATION_BELL_WINDOW_SECS = 86400;

    /**
     * F-78 — bell coalescing for attestation toggles. Every cast is a NEW
     * row, so vouch → unvouch → vouch used to write a fresh bell row each
     * time ("vouched for you", "revoked their vouch", "vouched for you", …).
     * Push already self-debounces (PushDispatcher, 5 min); the bell did not.
     *
     * The same gate as the hall-post and comment-received bells
     * (claimBellWindow()). Keyed per EVENT, so a storm leaves at most one
     * "vouched" and one "revoked" bell per attestor→recipient pair and kind
     * per day, while a genuine first vouch and a genuine revoke still each
     * notify. The profile, not the bell, is the source of truth for the
     * current state.
     */
    private function attestationBellOpen(string $event, int $attestorId, int $recipientId, string $kind): bool
    {
        $key = sprintf('bcc_attest_bell_%s_%s_%d_%d', $event, $kind, $attestorId, $recipientId);

        return self::claimBellWindow($key, self::ATTESTATION_BELL_WINDOW_SECS);
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_attestation_revoked — neutral state-change notice (§J.3.2)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the (former) target when an attestation is revoked. Wording
     * is intentionally neutral per the §J.3.2 asymmetric-display rule
     * — no stigma copy, no "you lost" framing. Revocation reads as a
     * state-change notice, not a punishment.
     *
     * Per the contract §J.3 "Reputation Score impact on attestor: none"
     * — revocation is healthy signal of changing assessment.
     */
    public function onAttestationRevoked(
        int $attestorId,
        int $attestationId,
        string $targetKind,
        int $targetId,
        string $kind,
        int $targetOwnerId
    ): void {
        if ($attestorId <= 0 || $attestationId <= 0 || $targetOwnerId <= 0) {
            return;
        }
        if ($attestorId === $targetOwnerId) {
            return;
        }
        try {
            $actorHandle = self::resolveHandle($attestorId);
            $message     = $kind === 'stand_behind'
                ? sprintf('@%s is no longer backing you.', $actorHandle)
                : sprintf('@%s revoked their vouch.', $actorHandle);

            $bellId = 0;
            if ($this->attestationBellOpen('revoked', $attestorId, $targetOwnerId, $kind)) {
                $bellId = $this->writeBell(
                    $attestorId,
                    $targetOwnerId,
                    $message,
                    NotificationType::ATTESTATION_REVOKED,
                    $attestationId,
                    0
                );
            }

            $this->pushDispatcher->enqueue($targetOwnerId, 'attestation_revoked', [
                'actor_handle'    => $actorHandle,
                'attestation_id'  => $attestationId,
                'target_kind'     => $targetKind,
                'target_id'       => $targetId,
                'kind'            => $kind,
                'notification_id' => $bellId,
            ], $attestorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] attestation-revoked dispatch failed', [
                'attestor_id'    => $attestorId,
                'attestation_id' => $attestationId,
                'target_kind'    => $targetKind,
                'target_id'      => $targetId,
                'kind'           => $kind,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_attestation_reaffirmed — soft renewal positive nudge
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the target operator on attestation reaffirmation. Soft
     * renewal positive signal — the recipient sees that the attestor
     * still endorses them. Light copy, push debounce coalesces bursts.
     */
    public function onAttestationReaffirmed(
        int $attestorId,
        int $attestationId,
        string $targetKind,
        int $targetId,
        string $kind,
        int $targetOwnerId
    ): void {
        if ($attestorId <= 0 || $attestationId <= 0 || $targetOwnerId <= 0) {
            return;
        }
        if ($attestorId === $targetOwnerId) {
            return;
        }
        try {
            $actorHandle = self::resolveHandle($attestorId);
            $message     = $kind === 'stand_behind'
                ? sprintf('@%s reaffirmed backing you.', $actorHandle)
                : sprintf('@%s reaffirmed their vouch.', $actorHandle);

            $bellId = $this->writeBell(
                $attestorId,
                $targetOwnerId,
                $message,
                NotificationType::ATTESTATION_REAFFIRMED,
                $attestationId,
                0
            );

            $this->pushDispatcher->enqueue($targetOwnerId, 'attestation_reaffirmed', [
                'actor_handle'    => $actorHandle,
                'attestation_id'  => $attestationId,
                'target_kind'     => $targetKind,
                'target_id'       => $targetId,
                'kind'            => $kind,
                'notification_id' => $bellId,
            ], $attestorId);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] attestation-reaffirmed dispatch failed', [
                'attestor_id'    => $attestorId,
                'attestation_id' => $attestationId,
                'target_kind'    => $targetKind,
                'target_id'      => $targetId,
                'kind'           => $kind,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_divergence_state_warning — system-generated 24h heads-up
    // when an entity transitions INTO polarizing or disputed (§J.7)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify the target operator when their entity transitioned into a
     * polarizing or disputed divergence state. PR-8b — fired by the
     * daily `PolarizationTransitionNotifier` worker, NOT by direct
     * mutation hooks (the state is derived, not user-cast).
     *
     * Recipient is the target owner — for entity cards that's the
     * page_author; for user_profile that's the user themselves. Caller
     * supplies the recipient already resolved.
     *
     * From-user is 0 (system event — no actor). PeepSoNotificationWriter
     * accepts 0 for system notifications. Deep-link target is
     * /me/reliability (the §J.5 self-mirror with the explainer body).
     *
     * Wording is calibrated per §2.7 — descriptive, never prescriptive.
     * "Your entity has transitioned into X" — no "you should attest
     * more" or "consider responding" nudge.
     *
     * @param int    $targetOwnerId Recipient user_id.
     * @param string $newState      DivergenceStateClassifier::STATE_*
     *                              (only polarizing/disputed in scope
     *                              — caller filters; other slugs are
     *                              silently dropped here).
     * @param string $targetKind    user_profile | *_card per §J.8.
     * @param int    $targetId      The entity row id.
     */
    public function onDivergenceStateTransitioned(
        int $targetOwnerId,
        string $newState,
        string $targetKind,
        int $targetId
    ): void {
        if ($targetOwnerId <= 0 || $targetId <= 0) {
            return;
        }
        // Only fire on the two states that warrant a heads-up. Any
        // other slug (well_regarded, untested, poorly_regarded) is a
        // non-event for notification purposes.
        if ($newState !== 'polarizing' && $newState !== 'disputed') {
            return;
        }

        try {
            $message = $newState === 'disputed'
                ? 'There is an open dispute ' . ($targetKind === 'user_profile' ? 'about a review of you' : 'on your page')
                    . '. Members vote on it, and BCC staff confirm the result.'
                : 'Your entity reads as polarizing — reliable operators currently disagree on you.';

            // System event — but PeepSoNotificationWriter REJECTS sender
            // id <= 0 by contract ('invalid_user'), so the original
            // dispatch(0, …) here NEVER delivered a bell (found live
            // 2026-07-03 while wiring the holder-community-live bell,
            // which hit the identical wall). Send as the platform's
            // first administrator instead.
            $senderId = self::resolveSystemSenderId();
            if ($senderId <= 0) {
                Logger::warning('[NotificationDispatcher] divergence warning: no administrator to send as — bell skipped', [
                    'target_owner_id' => $targetOwnerId,
                ]);
                return;
            }

            $bellId = $this->writeBell(
                $senderId,
                $targetOwnerId,
                $message,
                NotificationType::DIVERGENCE_STATE_WARNING,
                $targetId, // external_id → the target entity row
                0          // no associated activity row
            );

            // Parallel push enqueue. PushDispatcher's per-(recipient,
            // eventType) 5-minute debounce piles up — combined with
            // the notifier's 24h coalescing at the storage layer
            // (last_notified_at), the recipient sees at most one
            // push per state-transition.
            $this->pushDispatcher->enqueue($targetOwnerId, 'divergence_state_warning', [
                'new_state'       => $newState,
                'target_kind'     => $targetKind,
                'target_id'       => $targetId,
                'notification_id' => $bellId,
            ]);
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] divergence-state-warning dispatch failed', [
                'target_owner_id' => $targetOwnerId,
                'new_state'       => $newState,
                'target_kind'     => $targetKind,
                'target_id'       => $targetId,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // bcc_gated_group_provisioned — waitlist go-live bell
    // ──────────────────────────────────────────────────────────────────

    /**
     * Notify everyone who WAITLISTED a collection (explicit opt-in via
     * the stance panel) that its holder community is now live.
     *
     * This is the waitlist's payoff — verification converts directly
     * into founding members instead of an empty room. Only stance rows with
     * `notified_at IS NULL` are fetched, and a member is stamped once their
     * bell is written, or not owed because they switched it off or blocked
     * the sender.
     *
     * A bell that could not be written leaves the member unstamped and is
     * logged. Nothing tries again on its own: the hook fires once, when the
     * community is created. The member is picked up only if the collection
     * gets a new community.
     *
     * System event — no human actor (same posture as the divergence
     * warning above).
     */
    public function onHolderCommunityProvisioned(int $groupId, int $collectionId, int $chainId, string $contract): void
    {
        $contract = strtolower(trim($contract));
        if ($groupId <= 0 || $chainId <= 0 || $contract === '') {
            return;
        }

        try {
            $pending = \BCC\Trust\Onchain\Repositories\CollectionSignalRepository::waitlistUserIdsPending($chainId, $contract);
            if ($pending === []) {
                return;
            }

            $name = null;
            if ($collectionId > 0) {
                foreach (\BCC\Trust\Onchain\Repositories\CollectionRepository::findManyByIds([$collectionId]) as $row) {
                    $name = is_string($row->collection_name ?? null) && $row->collection_name !== ''
                        ? (string) $row->collection_name
                        : null;
                }
            }

            $message = $name !== null
                ? self::bellText("The %s holders community is live — you're on its waitlist and you qualify to join.", $name)
                : 'A holders community you waitlisted is live — you qualify to join.';

            // Sender = the group's owner (provisioning sets post_author).
            // PeepSoNotificationWriter REJECTS sender id <= 0 by contract
            // ('invalid_user'), so a bare "system" 0 never delivers —
            // caught live 2026-07-03; the divergence-state warning above
            // shares this latent bug (tracked separately).
            $senderId = (int) get_post_field('post_author', $groupId);
            if ($senderId <= 0) {
                Logger::warning('[NotificationDispatcher] holder-community-live: group has no owner — bell skipped', [
                    'group_id' => $groupId,
                ]);
                return;
            }

            // get_post_field is typed array<int>|int|string by the stubs;
            // post_name is always a string in practice — guard to satisfy L8.
            $groupSlugRaw = get_post_field('post_name', $groupId);
            $groupSlug    = is_string($groupSlugRaw) ? $groupSlugRaw : '';

            // Per-user isolation: a throw from one user's dispatch/enqueue must
            // not abort the batch and skip markNotified for the already-belled
            // subset. A user is recorded as delivered the moment the in-app
            // bell succeeds; the web-push enqueue is best-effort and its
            // failure must not un-count an already-sent bell. [audit L-B4]
            $delivered = [];
            foreach ($pending as $userId) {
                try {
                    $bellId = $this->writeBell(
                        $senderId,
                        $userId,
                        $message,
                        NotificationType::HOLDER_COMMUNITY_LIVE,
                        $groupId, // external_id → the PeepSo group
                        0         // no associated activity row
                    );
                } catch (\Throwable $e) {
                    // Bell not sent → leave unstamped.
                    Logger::warning('[NotificationDispatcher] holder-community-live bell failed', [
                        'group_id' => $groupId,
                        'user_id'  => $userId,
                        'error'    => $e->getMessage(),
                    ]);
                    continue;
                }

                // Record it BEFORE the best-effort push, so a push failure
                // can't leave a member who has the bell unstamped.
                if ($bellId !== self::BELL_WRITE_FAILED) {
                    $delivered[] = $userId;
                }

                try {
                    $this->pushDispatcher->enqueue($userId, 'holder_community_live', [
                        'group_id'         => $groupId,
                        'group_slug'       => $groupSlug,
                        'collection_name'  => $name ?? '',
                        'collection_id'    => $collectionId,
                        'chain_id'         => $chainId,
                        'contract_address' => $contract,
                        'notification_id'  => $bellId,
                    ]);
                } catch (\Throwable $e) {
                    Logger::warning('[NotificationDispatcher] holder-community-live push enqueue failed', [
                        'group_id' => $groupId,
                        'user_id'  => $userId,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            if ($delivered !== []) {
                \BCC\Trust\Onchain\Repositories\CollectionSignalRepository::markNotified($chainId, $contract, $delivered);
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] holder-community-live dispatch failed', [
                'group_id'      => $groupId,
                'collection_id' => $collectionId,
                'chain_id'      => $chainId,
                'contract'      => $contract,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Delegator community — the revoke sweep removed this member
    // ──────────────────────────────────────────────────────────────────

    /**
     * Tell a member the sweep removed them. Self-notification like the rank
     * notices: no human took this action, so there is no actor to name, and
     * naming the group's owner would read as the operator having removed them.
     *
     * Bell only, by requirement: no push enqueue here, and the type is excluded
     * from the digest email in NotificationRepository::findUnreadSince().
     *
     * ⚠ The message written here is only the fallback for a group that no longer
     * resolves. See DelegatorGroupView::removalNotices() for why the notice
     * itself is rendered at read time.
     */
    public function onDelegatorGroupMemberRemoved(int $userId, int $groupId): void
    {
        if ($userId <= 0 || $groupId <= 0) {
            return;
        }
        try {
            $group = PeepSoGroupRepository::findManyByIds([$groupId])[$groupId] ?? null;
            $title = $group !== null ? mb_strimwidth((string) $group->post_title, 0, 80, '…', 'UTF-8') : 'a delegator group';

            $this->dispatch(
                $userId,
                $userId,
                self::bellText(
                    "You're no longer in %s. It requires a minimum delegation we couldn't confirm. You can rejoin once you meet it.",
                    $title
                ),
                NotificationType::DELEGATOR_GROUP_REMOVED,
                $groupId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] delegator-group removal bell failed', [
                'user_id'  => $userId,
                'group_id' => $groupId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // F-272 — closed/secret group requests and invitations
    // ──────────────────────────────────────────────────────────────────

    /**
     * A member asked to join a closed group: tell each owner/manager.
     * Bell only. The group title in the message is a fallback; the link is
     * resolved at read time from external_id (the group).
     *
     * @param list<int> $recipientIds owners + managers (the requester is skipped)
     */
    public function onGroupJoinRequested(int $requesterId, int $groupId, array $recipientIds): void
    {
        if ($requesterId <= 0 || $groupId <= 0) {
            return;
        }
        try {
            $message = self::bellText('@%s asked to join %s.', self::resolveHandle($requesterId), self::groupTitle($groupId));
            foreach (array_unique($recipientIds) as $recipientId) {
                if ($recipientId > 0 && $recipientId !== $requesterId) {
                    $this->dispatch($requesterId, $recipientId, $message, NotificationType::GROUP_JOIN_REQUESTED, $groupId, 0);
                }
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] group join-request bell failed', [
                'group_id' => $groupId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /** An owner/manager approved a request: tell the requester. Bell only. */
    public function onGroupJoinApproved(int $approverId, int $requesterId, int $groupId): void
    {
        if ($approverId <= 0 || $requesterId <= 0 || $groupId <= 0 || $approverId === $requesterId) {
            return;
        }
        try {
            $this->dispatch(
                $approverId,
                $requesterId,
                self::bellText("You're now a member of %s.", self::groupTitle($groupId)),
                NotificationType::GROUP_JOIN_APPROVED,
                $groupId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] group join-approved bell failed', [
                'group_id' => $groupId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /** An owner/manager invited a member: tell the invitee. Bell only. */
    public function onGroupInvited(int $inviterId, int $inviteeId, int $groupId): void
    {
        if ($inviterId <= 0 || $inviteeId <= 0 || $groupId <= 0 || $inviterId === $inviteeId) {
            return;
        }
        try {
            $this->dispatch(
                $inviterId,
                $inviteeId,
                self::bellText('@%s invited you to join %s.', self::resolveHandle($inviterId), self::groupTitle($groupId)),
                NotificationType::GROUP_INVITED,
                $groupId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] group invite bell failed', [
                'group_id' => $groupId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * A site administrator made the member the owner of a community that had
     * none. Bell only, and a self-notification: it names no staff member.
     */
    public function onCommunityOwnerAppointed(int $userId, int $groupId): void
    {
        if ($userId <= 0 || $groupId <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                self::bellText('You are now the owner of %s.', self::groupTitle($groupId)),
                NotificationType::COMMUNITY_OWNER_APPOINTED,
                $groupId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] community owner bell failed', ['group_id' => $groupId, 'user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /** How long one invitation's bell stays claimed (a double-fired hook, a retry). */
    private const TEAM_INVITE_BELL_WINDOW_SECS = 86400;

    /**
     * A member (or staff) invited $inviteeId to a validator page's team: tell
     * the invitee. Bell only here; the email is ValidatorTeamInviteNotifier's.
     *
     * One bell per invitation. The key is the invitation's own log event, NOT
     * the membership id: a re-invite after a decline, removal or expiry
     * rewrites the same membership row, so its id would swallow the new bell.
     * The window is released if the write fails, so a retry can still ring.
     *
     * A member's invitation comes from the member; a staff add comes from the
     * system sender and names no staff member ("BCC staff"). The inviter's
     * name is the one the invitee may see (PublicIdentity honours "Hide my
     * real name"). A PeepSo block or a bell preference turned off is a quiet
     * no-op in writeBell(). Never throws.
     *
     * @param 'member'|'staff'|'system' $actorKind
     */
    public function onValidatorTeamInvited(int $pageId, int $inviteeId, int $actorId, string $actorKind, string $role, int $eventId): void
    {
        if ($pageId <= 0 || $inviteeId <= 0 || ($actorKind === 'member' && $actorId === $inviteeId)) {
            return;
        }
        try {
            $title = html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8');
            $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';

            if ($actorKind === 'member' && $actorId > 0) {
                $from = $actorId;
                $user = get_userdata($actorId);
                $who  = is_object($user)
                    ? mb_substr(\BCC\Trust\Core\Support\PlainTextFields::decode(\BCC\Trust\Core\Support\PublicIdentity::forUser($user, $inviteeId)['display_name']), 0, 80)
                    : 'A member';
            } else {
                $from = self::resolveSystemSenderId();
                $who  = 'BCC staff';
            }
            if ($from <= 0) {
                return;
            }
            $roleLabel = $role === 'administrator' ? 'administrator' : 'representative';

            $key = $eventId > 0
                ? 'bcc_vti_bell_e' . $eventId
                : 'bcc_vti_bell_p' . $pageId . '_u' . $inviteeId . '_' . (int) floor(time() / 60);
            if (!self::claimBellWindow($key, $eventId > 0 ? self::TEAM_INVITE_BELL_WINDOW_SECS : 60)) {
                return;
            }
            $written = $this->dispatch(
                $from,
                $inviteeId,
                self::bellText('%s invited you to join the team of %s as ' . ($roleLabel === 'administrator' ? 'an administrator' : 'a representative') . '.', $who, $title),
                NotificationType::VALIDATOR_TEAM_INVITED,
                $pageId,
                0
            );
            if (!$written) {
                delete_transient($key);
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] validator team invite bell failed', ['page_id' => $pageId, 'error' => $e->getMessage()]);
        }
    }

    /** How long one end's bell stays claimed (a double-fired hook, a retry). */
    private const TEAM_END_BELL_WINDOW_SECS = 86400;

    /**
     * $memberId had accepted a role on a validator page's team and lost it:
     * somebody removed them, or ($teamEnded) the whole team ended. Bell only.
     *
     * The text names the page and says neither who did it nor why. The row
     * is the member's own (sender = recipient, as "You are no longer the
     * verified owner"): a bell shows its sender, and any other sender would
     * read as the person who did it.
     *
     * One bell per end, keyed on the end's own log event; without one, on
     * page, member and minute. The window is released if the write fails, so
     * a retry can still ring. A bell the member turned off is a quiet no-op
     * in writeBell(). Never throws.
     */
    public function onValidatorTeamPlaceEnded(int $pageId, int $memberId, bool $teamEnded, int $eventId): void
    {
        if ($pageId <= 0 || $memberId <= 0) {
            return;
        }
        try {
            $title = html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8');
            $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';

            $key = $eventId > 0
                ? 'bcc_vte_bell_e' . $eventId
                : 'bcc_vte_bell_p' . $pageId . '_u' . $memberId . '_' . (int) floor(time() / 60);
            if (!self::claimBellWindow($key, $eventId > 0 ? self::TEAM_END_BELL_WINDOW_SECS : 60)) {
                return;
            }
            $written = $this->dispatch(
                $memberId,
                $memberId,
                $teamEnded
                    ? "The team of {$title} has ended. You no longer have a role on that page."
                    : "You were removed from the team of {$title}.",
                NotificationType::VALIDATOR_TEAM_ENDED,
                $pageId,
                0
            );
            if (!$written) {
                delete_transient($key);
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] validator team end bell failed', ['page_id' => $pageId, 'error' => $e->getMessage()]);
        }
    }

    /** The community's name as it was typed: a bell is plain text, and WordPress stores "&" as "&amp;". */
    private static function groupTitle(int $groupId): string
    {
        $group = PeepSoGroupRepository::findManyByIds([$groupId])[$groupId] ?? null;
        return $group !== null
            ? mb_strimwidth(\BCC\Trust\Core\Support\PlainTextFields::decode((string) $group->post_title), 0, 80, '…', 'UTF-8')
            : 'a community';
    }

    /**
     * Register the listener for `bcc_validator_relationship_changed`.
     *
     * The registration lives here rather than in a boot-file closure so a
     * test can RUN it, because the accepted-args count is behaviour and not
     * configuration: at six, the actor kind is sliced off before the
     * listener sees it, every member unlink rings every administrator
     * again, and a test that only called the listener directly would still
     * pass. Found in review of F-644.
     *
     * Priority 10 is WordPress's default and nothing on this hook depends
     * on order: the only other listener (AccountSecurityMailer, three args)
     * reads a different action.
     */
    public static function registerRelationshipListener(): void
    {
        add_action('bcc_validator_relationship_changed', [self::class, 'onRelationshipChangedHook'], 10, 8);
    }

    /**
     * The hook's listener: normalise the actor kind, then hand the change
     * to the live dispatcher.
     *
     * Deliberately those two steps and nothing else. It is the only part of
     * this path a caller reaches through WordPress rather than by calling a
     * method, so anything else put here would be reachable only through the
     * hook.
     *
     * @param list<int> $replaced
     */
    public static function onRelationshipChangedHook(string $action, int $pageId, int $subjectUserId, ?int $actorId, int $linkId, array $replaced = [], ?string $actorKind = null, ?string $reason = null): void
    {
        \BCC\Trust\Core\Plugin::instance()->notificationDispatcher()->onValidatorRelationshipChanged(
            $action,
            $pageId,
            $subjectUserId,
            $actorId,
            $linkId,
            $replaced,
            self::normaliseActorKind($actorKind),
            self::normaliseReason($reason)
        );
    }

    /**
     * The hook is PUBLIC, so the actor kind is NORMALISED rather than
     * trusted: anything that is not one of the three documented kinds is
     * treated as absent, which is the staff-path default, so an
     * unrecognised value loses no notification.
     *
     * Narrowing at this boundary is what lets
     * {@see self::onValidatorRelationshipChanged()} keep the precise union
     * in its signature instead of accepting any string.
     *
     * @return 'member'|'staff'|'system'|null
     */
    public static function normaliseActorKind(?string $actorKind): ?string
    {
        return in_array($actorKind, ['member', 'staff', 'system'], true) ? $actorKind : null;
    }

    /**
     * The reason is narrowed to the closed list of REVOKE_REASONS: anything
     * else becomes null, so only sweep-driven ends with known reasons reach
     * the dispatcher.
     *
     * @return string|null the reason if it is in REVOKE_REASONS, null otherwise
     */
    public static function normaliseReason(?string $reason): ?string
    {
        return $reason !== null && in_array($reason, \BCC\Trust\Onchain\Services\ClaimService::REVOKE_REASONS, true) ? $reason : null;
    }

    /**
     * A validator relationship change committed (ValidatorRelationshipService
     * fires bcc_validator_relationship_changed). Every administrator gets a
     * bell naming the page and the acting staff member; the member gets a
     * self-notification naming no staff member. A wallet proof that
     * superseded a staff-approved owner (owner_superseded) names no actor:
     * the admins are told the staff link was replaced, and the previous owner
     * that they are no longer the owner. A Solana owner-key proof that
     * replaced a node-key owner (owner_superseded_by_owner_key) reads the
     * same way, naming the owner key. Never throws.
     *
     * ## Who hears it depends on WHO ENDED IT (`$actorKind`)
     *
     *   - `staff`, or **null** — every administrator plus the member. Null
     *     is what the staff link / revoke / cancel paths and both supersede
     *     paths pass, so their behaviour is unchanged.
     *   - `member` — the member alone. ⭐ This is SETTLED POLICY, not a
     *     placeholder: the project owner's 2026-12-08 ruling is that staff
     *     are told only when the CHAIN SIDE changed (the owner key changed,
     *     the validator is gone, the address no longer matches), and never
     *     for a member's own unlink or account deletion. A member ending
     *     their own claim is their own action, so there is nothing to
     *     report.
     *   - `system` — chain-side sweep ends (three reasons only) ring staff.
     *     Other system ends ring nobody: member self-actions
     *     (wallet_unlinked, account_deleted) and `wallet_link_gone`, which is
     *     a missing link or a linked wallet that does not decode. The weekly re-verify
     *     sweep already tells the member through {@see
     *     self::onClaimBadgeRemoved()}, which its own docblock records as sent
     *     by the sweep ALONE so that other revoke callers do not ring it.
     *     Ringing both would give one revoke two differently worded bells,
     *     which is a product change rather than a fix. The CLI break-glass is
     *     silent for the same reason (member self-action, reason
     *     wallet_unlinked or account_deleted).
     *
     *     F-648 closes the missing staff bell for chain-side sweep ends. The
     *     three reasons (`owner_key_changed`, `validator_row_gone`,
     *     `operator_address_mismatch`) are distinct events requiring operator
     *     attention per the 12-08 ruling.
     *
     * @param list<int> $replaced
     * @param 'member'|'staff'|'system'|null $actorKind who ended it; null means a staff path
     */
    public function onValidatorRelationshipChanged(string $action, int $pageId, int $subjectUserId, ?int $actorId, int $linkId, array $replaced = [], ?string $actorKind = null, ?string $reason = null): void
    {
        $adminType = match ($action) {
            'owner_linked'         => NotificationType::VALIDATOR_OWNER_LINKED,
            'owner_revoked', 'owner_superseded', 'owner_superseded_by_owner_key' => NotificationType::VALIDATOR_OWNER_REVOKED,
            'owner_link_cancelled' => NotificationType::VALIDATOR_OWNER_LINK_CANCELLED,
            default                => null,
        };
        if ($adminType === null || $pageId <= 0 || $subjectUserId <= 0) {
            return;
        }
        // Chain-side sweep ends (system actor, one of three reasons) ring
        // administrators. Every other system end rings nobody.
        if ($actorKind === 'system') {
            $template = self::STAFF_HEARS_SYSTEM_END[$reason ?? ''] ?? null;
            if ($action === 'owner_revoked' && $template !== null) {
                $this->ringSystemEnd((string) $reason, $template, $pageId, $subjectUserId);
            }
            return;
        }
        $title = html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8');
        $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';

        if ($actorKind !== 'member') {
            $superseded = $action === 'owner_superseded' || $action === 'owner_superseded_by_owner_key';
            $staff = !$superseded && $actorId !== null && $actorId > 0 ? \BCC\Trust\Core\Support\PlainTextFields::decode((string) (get_userdata($actorId)->display_name ?? 'A staff member')) : 'The system';
            $verb  = match ($action) {
                'owner_linked'  => 'linked an owner to',
                'owner_revoked' => 'revoked the owner of',
                default         => 'cancelled the owner link on',
            };
            $from      = !$superseded && $actorId !== null && $actorId > 0 ? $actorId : self::resolveSystemSenderId();
            $adminText = match (true) {
                $action === 'owner_superseded_by_owner_key' => self::bellText("The validator's owner key replaced the node-key owner of %s.", $title),
                $superseded => self::bellText('A wallet proof replaced the staff-approved owner of %s.', $title),
                default     => self::bellText("%s {$verb} %s.", $staff, $title),
            };

            foreach (\BCC\Trust\Core\Support\AdminRecipients::ids() as $adminId) {
                try {
                    $this->dispatch($from, $adminId, $adminText, $adminType, $pageId, 0);
                } catch (\Throwable $e) {
                    Logger::warning('[NotificationDispatcher] validator relationship admin bell failed', ['page_id' => $pageId, 'admin_id' => $adminId, 'error' => $e->getMessage()]);
                }
            }
        }

        try {
            if ($action === 'owner_linked') {
                $this->dispatch($subjectUserId, $subjectUserId, self::bellText('You are now the verified owner of %s.', $title), NotificationType::VALIDATOR_OWNERSHIP_GRANTED, $pageId, 0);
            } else {
                $this->dispatch($subjectUserId, $subjectUserId, self::bellText('You are no longer the verified owner of %s.', $title), NotificationType::VALIDATOR_OWNERSHIP_REMOVED, $pageId, 0);
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] validator relationship member bell failed', ['page_id' => $pageId, 'user_id' => $subjectUserId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * F-14 — the weekly re-verify sweep revoked a verified claim. A plain,
     * factual notice: what changed and how to restore it. Names no reason
     * code and no provider. Sent by the sweep only (not on the revoke hook,
     * so other revoke callers do not ring the bell).
     */
    public function onClaimBadgeRemoved(int $userId, int $claimId, string $entityName, string $reason): void
    {
        if ($userId <= 0 || $claimId <= 0) {
            return;
        }
        try {
            $this->dispatch(
                $userId,
                $userId,
                self::claimBadgeRemovedMessage($entityName, $reason),
                NotificationType::CLAIM_BADGE_REMOVED,
                $claimId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] claim badge removal bell failed', [
                'user_id'  => $userId,
                'claim_id' => $claimId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /** F-648: the system-end reasons that ring administrators, each with its bell text. */
    private const STAFF_HEARS_SYSTEM_END = [
        'owner_key_changed'         => 'The chain re-check ended the verified owner of %s: a different wallet now holds its owner key.',
        'validator_row_gone'        => 'The chain re-check ended the verified owner of %s: the validator is no longer in our records.',
        'operator_address_mismatch' => "The chain re-check ended the verified owner of %s: the owner's wallet no longer matches the validator's address.",
    ];

    /** F-648: ring all administrators for a chain-side sweep end. */
    private function ringSystemEnd(string $reason, string $template, int $pageId, int $subjectUserId): void
    {
        try {
            $title = html_entity_decode((string) get_the_title($pageId), ENT_QUOTES, 'UTF-8');
            $title = $title !== '' ? mb_substr($title, 0, 80) : 'a validator page';
            $text  = self::bellText($template, $title);

            foreach (\BCC\Trust\Core\Support\AdminRecipients::ids() as $adminId) {
                // Skip the subject admin to avoid deduplication with the
                // member bell they already received from the sweep.
                if ($adminId === $subjectUserId) {
                    continue;
                }
                try {
                    $this->dispatch(
                        self::resolveSystemSenderId(),
                        $adminId,
                        $text,
                        NotificationType::VALIDATOR_OWNER_REVOKED,
                        $pageId,
                        0
                    );
                } catch (\Throwable $e) {
                    Logger::warning('[NotificationDispatcher] sweep-end staff bell failed', [
                        'page_id'  => $pageId,
                        'admin_id' => $adminId,
                        'reason'   => $reason,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] sweep-end staff bell wrapper failed', [
                'page_id' => $pageId,
                'reason'  => $reason,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /** F-14 copy (wallet / validator reasons) — approved by the product owner 2026-11-11. */
    public const CLAIM_BADGE_REMOVED_MESSAGE =
        "We couldn't confirm you still control the wallet behind your %s claim, so the verified badge was removed. Reconnect the wallet and claim again to restore it.";

    /** F-14 copy (holder reason) — approved with the F-14 PR B plan 2026-11-11. */
    public const CLAIM_HOLDER_BADGE_REMOVED_MESSAGE =
        "We couldn't confirm your linked wallets still hold %s, so the holder badge was removed. Claim again once a linked wallet holds it.";

    /**
     * F-14 copy (validator_row_gone) — the validator itself is no longer in
     * our records, so the wallet wording does not fit (#594 review).
     */
    public const CLAIM_VALIDATOR_GONE_MESSAGE =
        "We can no longer find the validator behind your %s claim, so the verified badge was removed. If it's still running, claim it again to restore the badge.";

    /**
     * F-14 PR C copy (no_longer_owner) — the collection contract's owner()
     * now names a different wallet. Approved 2026-11-13.
     */
    public const CLAIM_CREATOR_BADGE_REMOVED_MESSAGE =
        "A different wallet now owns the %s contract, so the creator badge was removed. Claim again from the wallet that owns it.";

    /**
     * owner_key_changed — a Solana validator's vote account now names a
     * different withdraw authority (its owner key) than the claim's wallet.
     */
    public const CLAIM_OWNER_KEY_BADGE_REMOVED_MESSAGE =
        "A different wallet now holds the owner key of %s, so the verified badge was removed. Claim again from the wallet that holds it.";

    /**
     * The bell text for a revoked claim. An empty entity name drops the
     * name from the sentence ("your claim") rather than producing
     * "your this claim" (#594 review).
     */
    public static function claimBadgeRemovedMessage(string $entityName, string $reason): string
    {
        $name = trim($entityName) !== '' ? mb_strimwidth(trim($entityName), 0, 80, '…', 'UTF-8') : '';

        if ($reason === 'no_longer_holder') {
            return self::bellText(self::CLAIM_HOLDER_BADGE_REMOVED_MESSAGE, $name !== '' ? $name : 'this collection');
        }
        if ($reason === 'no_longer_owner') {
            return $name !== ''
                ? self::bellText(self::CLAIM_CREATOR_BADGE_REMOVED_MESSAGE, $name)
                : str_replace('the %s contract', "this collection's contract", self::CLAIM_CREATOR_BADGE_REMOVED_MESSAGE);
        }

        if ($reason === 'owner_key_changed') {
            return self::bellText(self::CLAIM_OWNER_KEY_BADGE_REMOVED_MESSAGE, $name !== '' ? $name : 'this validator');
        }

        $template = $reason === 'validator_row_gone'
            ? self::CLAIM_VALIDATOR_GONE_MESSAGE
            : self::CLAIM_BADGE_REMOVED_MESSAGE;

        return $name !== ''
            ? self::bellText($template, $name)
            : str_replace('your %s claim', 'your claim', $template);
    }

    /**
     * F-73 — the author's post or comment was hidden AUTOMATICALLY (credible-report
     * threshold). Subscriber for `bcc_content_auto_hidden`
     * ($actId, $count, $threshold, $reportId); only the act id is used.
     *
     * Self-notification (from = to = the author): the copy names no
     * reporter, count or threshold, and states what happens next.
     * Bell only (NotificationType::BELL_ONLY keeps it out of the email
     * digest; no push is enqueued). Copy approved 2026-11-10.
     */
    public function onContentAutoHidden(int $actId): void
    {
        if ($actId <= 0) {
            return;
        }
        try {
            $authorId = PeepSoActivityRepository::getAuthorId($actId);
            if ($authorId <= 0) {
                return; // activity gone — nobody to tell
            }
            $this->dispatch(
                $authorId,
                $authorId,
                $this->commentRepository->getCommentMeta($actId) !== null
                    ? self::COMMENT_AUTO_HIDDEN_MESSAGE
                    : self::CONTENT_AUTO_HIDDEN_MESSAGE,
                NotificationType::CONTENT_AUTO_HIDDEN,
                $actId,
                $actId
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] auto-hide notice dispatch failed', [
                'act_id' => $actId,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * F-307 — the author's announcement was taken down ($hidden = true) or
     * restored by an administrator. Subscriber for
     * `bcc_announcement_moderation_hidden` / `_restored`.
     *
     * Self-notification, bell only (BELL_ONLY), the same shape as the F-73
     * auto-hide notice: the copy names no reporter and no administrator.
     * Copy approved by the user 2026-11-12 (exact text below).
     */
    public function onAnnouncementModerated(int $announcementId, bool $hidden): void
    {
        if ($announcementId <= 0) {
            return;
        }
        try {
            $post = get_post($announcementId);
            if (!$post instanceof \WP_Post) {
                return;
            }
            $authorId = (int) $post->post_author;
            if ($authorId <= 0) {
                return;
            }
            // As typed, and before the cut, which would otherwise split a stored code.
            // ⚠ PeepSo's own mail would show this notice as HTML. That mail is off
            // (PeepSoMailSilence); don't switch it back on without looking at this.
            $title = trim(\BCC\Trust\Core\Support\PlainTextFields::textFromStored((string) $post->post_title));
            $name  = $title !== '' ? mb_strimwidth($title, 0, 80, '…', 'UTF-8') : '';
            $this->dispatch(
                $authorId,
                $authorId,
                self::announcementModeratedMessage($name, $hidden),
                $hidden ? NotificationType::ANNOUNCEMENT_HIDDEN : NotificationType::ANNOUNCEMENT_RESTORED,
                $announcementId,
                0
            );
        } catch (\Throwable $e) {
            Logger::warning('[NotificationDispatcher] announcement moderation notice failed', [
                'announcement_id' => $announcementId,
                'hidden'          => $hidden,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /** F-307 author copy — exact text, user-approved 2026-11-12. %s = the notice's title. */
    public const ANNOUNCEMENT_HIDDEN_MESSAGE =
        'A moderator hid your announcement "%s" because it breaks a site rule. It is no longer visible to others.';

    /** F-307 author copy — exact text, user-approved 2026-11-12. %s = the notice's title. */
    public const ANNOUNCEMENT_RESTORED_MESSAGE =
        'Your announcement "%s" was reviewed and restored.';

    public static function announcementModeratedMessage(string $title, bool $hidden): string
    {
        $template = $hidden ? self::ANNOUNCEMENT_HIDDEN_MESSAGE : self::ANNOUNCEMENT_RESTORED_MESSAGE;
        return $title !== ''
            ? self::bellText($template, $title)
            : str_replace(' "%s"', '', $template);
    }

    /**
     * Something was reported: one bell for each of these administrators. Who
     * they are, and whether a bell is owed, is ContentReportBellService's.
     *
     * Self-notifications, so no other administrator's block or picture is in
     * the way. One bell that fails doesn't cost the next.
     *
     * @param list<int> $adminIds
     */
    public function onContentReportFiled(string $message, int $externalId, int $actId, array $adminIds): void
    {
        foreach ($adminIds as $adminId) {
            try {
                $this->dispatch($adminId, $adminId, $message, NotificationType::CONTENT_REPORT_FILED, $externalId, $actId);
            } catch (\Throwable $e) {
                Logger::warning('[NotificationDispatcher] report bell failed', [
                    'admin_id'    => $adminId,
                    'external_id' => $externalId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }
    }

    /** The approved F-73 author notice — exact text (product sign-off 2026-11-10). */
    public const CONTENT_AUTO_HIDDEN_MESSAGE =
        'One of your posts was hidden automatically after several members reported it. '
        . 'A moderator will review it, and if it breaks no rule it will be restored.';

    /** The same notice about a comment. */
    public const COMMENT_AUTO_HIDDEN_MESSAGE =
        'One of your comments was hidden automatically after several members reported it. '
        . 'A moderator will review it, and if it breaks no rule it will be restored.';

    // ──────────────────────────────────────────────────────────────────
    // Shared write path
    // ──────────────────────────────────────────────────────────────────

    /**
     * A bell's sentence with its names filled in. PeepSo keeps 200 bytes of a
     * bell, so when the whole is longer, the NAMES get shorter ("…") and the
     * sentence stays: its end often says what the member can do. Several names
     * share the room equally, and what a short one doesn't need goes to the
     * others. A text that fits is not changed.
     *
     * @param string $sentence sprintf() template with one %s per name
     */
    private static function bellText(string $sentence, string ...$names): string
    {
        $names = array_values($names);
        $room  = NotificationViewService::MESSAGE_MAX_LENGTH - strlen(sprintf($sentence, ...array_fill(0, count($names), '')));

        $lengths = array_map('strlen', $names);
        asort($lengths); // the shortest first, so its rest is known
        $waiting = count($names);
        foreach ($lengths as $i => $length) {
            $share = intdiv($room, $waiting--);
            if ($length > $share) {
                $names[$i] = mb_strcut($names[$i], 0, max(0, $share - strlen('…')), 'UTF-8') . '…';
            }
            $room -= strlen($names[$i]);
        }

        return sprintf($sentence, ...$names);
    }

    /**
     * The one bell-coalescing gate: claim the window $key for $windowSecs
     * and say whether this caller got it (true = write the bell; false =
     * one was already written in this window). The hall-post,
     * comment-received, F-78 attestation and F-415 mention bells all go
     * through it.
     *
     * The window is set BEFORE the caller's bell write, so a concurrent
     * event for the same key sees it even while that write is in flight.
     * A read that fails returns false from get_transient(), the same as no
     * window, so a broken cache errs toward the bell, never away from it.
     */
    private static function claimBellWindow(string $key, int $windowSecs): bool
    {
        if (get_transient($key) !== false) {
            return false;
        }
        set_transient($key, 1, $windowSecs);

        return true;
    }

    /**
     * Write one bell row. False ONLY when the write was attempted and
     * failed, so a caller holding a bell window can release it
     * (onMentioned()); a recipient who turned this bell off is true,
     * because nothing was owed. Callers that hold no window ignore it.
     */
    private function dispatch(
        int $fromUserId,
        int $toUserId,
        string $message,
        string $type,
        int $externalId,
        int $actId
    ): bool {
        return $this->writeBell($fromUserId, $toUserId, $message, $type, $externalId, $actId) !== self::BELL_WRITE_FAILED;
    }

    /** writeBell(): the write was attempted and failed. */
    private const BELL_WRITE_FAILED = -1;

    /**
     * dispatch(), answering WHICH bell row was written (F-516): the row id
     * (> 0); 0 when nothing was owed or PeepSo suppressed it (the bell is
     * off for this recipient, opt-out, block); BELL_WRITE_FAILED when the
     * write failed. A push enqueued for the same event carries the id as
     * `notification_id`, so opening the push can mark this row read.
     */
    private function writeBell(
        int $fromUserId,
        int $toUserId,
        string $message,
        string $type,
        int $externalId,
        int $actId
    ): int {
        // §I1 — per-event bell preference. When the recipient has
        // disabled this event type, drop the write before it touches
        // peepso_notifications. The originating action still completes
        // (per §A3 dispatchers don't break their producers); we just
        // skip the side-effect.
        if (!NotificationPrefs::isBellEnabled($toUserId, $type)) {
            return 0;
        }

        $result = PeepSoNotificationWriter::addNotification(
            $fromUserId,
            $toUserId,
            $message,
            $type,
            BCC_NOTIFICATION_MODULE_ID,
            $externalId,
            $actId
        );

        if ($result['ok'] === false) {
            Logger::warning('[NotificationDispatcher] write failed', [
                'from_user_id' => $fromUserId,
                'to_user_id'   => $toUserId,
                'type'         => $type,
                'reason'       => $result['reason'] ?? 'unknown',
            ]);
            return self::BELL_WRITE_FAILED;
        }

        // Invalidate the recipient's /me/badges cache so the next poll
        // surfaces the new unread count. Single chokepoint — every
        // BCC-driven bell row flows through here. PeepSo-internal
        // bell writes (e.g. from peepso-messages itself) won't hit
        // this bump; the 15s TTL is the safety net for that case.
        // Skipped when PeepSo silently suppressed the write
        // (notification_id === 0 for opt-out / blocked).
        $notificationId = (int) ($result['notification_id'] ?? 0);
        if ($notificationId > 0) {
            BadgesService::bumpForUser($toUserId);
        }

        return max(0, $notificationId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Resolvers
    // ──────────────────────────────────────────────────────────────────

    /**
     * Sender for system-originated bells (no human actor).
     *
     * PeepSo has no system-user concept and its notification writer
     * rejects sender id <= 0, so system events send as the platform's
     * first administrator (lowest user id, deterministic). Request-
     * cached — the admin set doesn't change mid-request.
     *
     * Returns 0 when no administrator exists (broken install — callers
     * log and skip rather than throw; a bell is never worth breaking
     * its producer per §A3).
     */
    private static function resolveSystemSenderId(): int
    {
        static $senderId = null;
        if ($senderId !== null) {
            return $senderId;
        }

        $admins = get_users([
            'role'    => 'administrator',
            'orderby' => 'ID',
            'order'   => 'ASC',
            'number'  => 1,
            'fields'  => 'ID',
        ]);

        $senderId = isset($admins[0]) ? (int) $admins[0] : 0;
        return $senderId;
    }

    private static function resolveHandle(int $userId): string
    {
        $handle = (string) get_user_meta($userId, 'bcc_handle', true);
        if ($handle !== '') {
            return $handle;
        }
        if (get_userdata($userId) === false) {
            return 'someone';
        }
        return \BCC\Trust\Core\Support\PublicIdentity::handle($userId, '');
    }

    private static function resolvePageName(int $pageId): string
    {
        $post = get_post($pageId);
        if (!$post instanceof \WP_Post) {
            return '';
        }
        return (string) $post->post_title;
    }
}
