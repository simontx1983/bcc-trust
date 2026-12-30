<?php
/**
 * Posts Service — §D1 status post writer (V1 scope).
 *
 * Owns the create-status flow: validation → PeepSo write → §A3 event.
 * Higher-level concerns live elsewhere:
 *   - REST shape / HTTP status mapping → PostsEndpoint
 *   - PeepSo-specific persistence       → bcc-core PeepSoStatusWriter
 *   - downstream side effects (rank progression, notifications)
 *                                       → subscribers to bcc_post_created
 *
 * V1 scope (per §D2 / scope-freeze §P1):
 *   - status posts only on the actor's own wall
 *   - 1..STATUS_MAX_LENGTH characters after trim (per §D2 500-char cap)
 *   - no reputation/level gate on status (only auth)
 *   - composer surface does not yet expose post-as-entity, embeds,
 *     reviews, disputes, blogs — those are explicit V1.5/V2 work
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, §D1 status composer)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\OrphanedPostRepair;
use BCC\Core\PeepSo\PeepSoGifWriter;
use BCC\Core\PeepSo\PeepSoPhotoWriter;
use BCC\Core\PeepSo\PeepSoStatusWriter;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\BlogChainTagRepository;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use BCC\Trust\Core\Services\Mentions\MentionExtractor;
use BCC\Trust\Core\Services\Mentions\MentionPolicy;
use BCC\Trust\Core\ValueObjects\BlogCategory;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority;
use Exception;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class PostsService
{
    /** §D2 — status posts capped at 500 chars after trim. */
    public const STATUS_MAX_LENGTH = 500;

    /** votes.status of a review: its member removed it, or it stands. */
    private const REVIEW_REMOVED_BY_MEMBER = 0;
    private const REVIEW_ACTIVE            = 1;

    /**
     * Per-post visibility values (group-scoped posts only). Controls
     * whether a group-tagged post syndicates to the GLOBAL feed:
     *   - members_only — group-internal; never appears in the global feed.
     *   - public_group — group-internal but discoverable as a group surface
     *     (Phase 2/3 read-gate concern; in Phase 1 this is NOT global).
     *   - public_all   — syndicates to the global feed.
     * Default + fallback is `members_only` (defense in depth). Only the
     * writer acts on this, and only when groupId > 0.
     *
     * @var list<string>
     */
    private const VISIBILITY_VALUES = ['members_only', 'public_group', 'public_all'];

    /** Default + fallback per-post visibility. */
    private const VISIBILITY_DEFAULT = 'members_only';

    /** The states in which an article is its author's to load and edit. In any other it answers like a missing id. */
    public const BLOG_EDITABLE_STATUSES = ['draft', 'publish'];

    /**
     * Sidecar meta holding a DRAFT blog's intended group, and the
     * visibility to attach it with.
     *
     * ⚠ Deliberately not `peepso_group_id`. Every reader of that key —
     * the group feed, the feed gates, the comment gate — treats the post
     * as live in the group, and `attachToGroup` fires
     * `peepso_groups_new_post` the moment it writes it, notifying the
     * group's followers. A draft must do neither. The real attach happens
     * once, at draft→publish, in {@see attachParkedBlogGroup}.
     */
    public const BLOG_PENDING_GROUP_META = '_bcc_blog_pending_group_id';

    /** @see self::BLOG_PENDING_GROUP_META */
    public const BLOG_PENDING_VISIBILITY_META = '_bcc_blog_pending_visibility';

    /**
     * Post ids currently being reverted to draft by
     * {@see attachParkedBlogGroup}.
     *
     * That revert calls `wp_update_post`, which fires
     * `transition_post_status`, which re-enters the very method doing the
     * reverting. Membership here makes the second entry a no-op rather
     * than a loop.
     *
     * ⚠ KEYED BY POST ID, not a single boolean. A global flag would
     * suppress the gate for EVERY post while any one post was reverting —
     * and a request that publishes several blogs, or any nested
     * wp_update_post, would then skip the re-gate on the others. The
     * entry is always removed in a `finally`, so a throw inside the revert
     * cannot leave a post permanently ungated for the rest of the request.
     *
     * @var array<int, true>
     */
    private static array $revertingParkedBlog = [];

    /** {@see attachParkedBlogGroup} outcome: the group was attached. */
    public const PARKED_ATTACHED = 'attached';

    /** Outcome: nothing to do (no parked target, or already attached). */
    public const PARKED_NOOP = 'noop';

    /**
     * Outcome: the post was put back to draft, because the gate REFUSED,
     * the group read could not be trusted, or the attach could not write
     * the group keys.
     *
     * ⚠ A caller inside the publish hook MUST stop on this. Everything
     * that normally follows a publish — the activity row, rank evidence,
     * the Apprentice confirmation clock — would otherwise run for a post
     * that is no longer published.
     */
    public const PARKED_REVERTED = 'reverted';

    /**
     * The visibility that syndicates a group post to the global /
     * anonymous feed. Setting it is authorization-gated per group (see
     * {@see gateGroupPost} → GroupsService::canUsePublicAll); the other
     * two values stay within the group's own audience.
     */
    private const VISIBILITY_PUBLIC_ALL = 'public_all';

    /**
     * Rank Phase 7 (§21.3) — per-Hall feed channel selector. Every
     * Hall carries TWO feeds: 'main' (any member posts) and 'ranked'
     * (Journeyman+ AND Neutral+ members only; everyone reads). A
     * ranked post is stamped with `_bcc_ranked_feed = '1'` post meta;
     * the read side (bcc-core PeepSoActivityRepository) filters the
     * channels apart on that marker. Anything except 'ranked'
     * collapses to 'main' (defense in depth — same posture as
     * normalizeVisibility).
     */
    public const HALL_FEED_MAIN   = 'main';
    public const HALL_FEED_RANKED = 'ranked';

    /** Ranked-channel post-meta marker (read by bcc-core's feed query). */
    public const META_RANKED_FEED = '_bcc_ranked_feed';

    /**
     * §D2 — review bodies allow long-form text. The cap is generous
     * but bounded so the textarea + DB column stay reasonable;
     * `bcc_trust_votes.explanation` is `TEXT` (64KB), well above
     * this limit.
     */
    public const REVIEW_BODY_MAX_LENGTH = 4000;

    /** §D6 — blog excerpt cap (Floor renders this, so it's bounded). */
    public const BLOG_EXCERPT_MIN_LENGTH = 80;
    public const BLOG_EXCERPT_MAX_LENGTH = 500;

    /**
     * v1.5 photo-post caption cap. Photo posts allow caption-only OR
     * photo-only posting; when present the caption shares the same
     * 500-char ceiling as a status post (same composer textarea, same
     * voice). Empty caption is allowed and becomes a photo-only post.
     */
    public const PHOTO_CAPTION_MAX_LENGTH = 500;

    /** v1.5 GIF-post caption cap. Same shape as PHOTO_CAPTION_MAX_LENGTH. */
    public const GIF_CAPTION_MAX_LENGTH = 500;

    /**
     * v1.5 — max @-mentions per post body / caption.
     *
     * Mention fanout abuse (one post mass-tagging dozens of users)
     * is a well-known attack on social systems; uncapped fanout
     * creates a notification-spam vector. Ten is generous for
     * legitimate social use ("thanks @a @b @c …") and clips the
     * abuse pattern hard. Enforced server-side in createStatus /
     * createPhotoPost / createGifPost / CommentService.
     *
     * Per §3.3.12 — over-cap returns `bcc_too_many_mentions` with
     * `{max: 10}` echoed in the error payload.
     */
    public const MENTIONS_PER_POST_MAX = 10;

    /**
     * §D6 — blog full_text cap. wp_posts.post_content is LONGTEXT
     * (4 GB) so this is a sanity bound, not a storage one. Equivalent
     * to ~30 standard book pages — generous for V1, tightenable later.
     */
    public const BLOG_FULL_TEXT_MAX_LENGTH = 60000;

    // ── §D6 crypto-blog composer (PR-A) caps ────────────────────────────
    //
    // All five caps are public consts so the REST endpoint, tests, and
    // future PATCH handler (PR-B) can reference the same numbers. The
    // values are also documented in docs/api-contract-v1.md §3.3.8.

    /** Headline length cap. Frontend enforces 'required'; service treats
     *  title as optional in PR-A so the legacy 3-arg create-path keeps
     *  working without churn. */
    public const BLOG_TITLE_MAX_LENGTH = 120;

    /** Max free-form (non-chain) tags per post. */
    public const BLOG_TAGS_MAX = 5;

    /** Max length per free-form tag. Tags are normalized to lowercase
     *  alnum + dash so the cap is roughly "two short words." */
    public const BLOG_TAG_LEN_MAX = 24;

    /** Max chain tags per post. Mirrors BlogChainTagRepository's
     *  MAX_TAGS_PER_POST — kept in two places intentionally; bumping
     *  one without the other is a contract drift the tests catch. */
    public const BLOG_CHAIN_TAGS_MAX = 3;

    /** Max tickers per disclosure block (e.g. ["BTC","ETH","SOL",…]). */
    public const BLOG_DISCLOSURE_TICKERS_MAX = 20;

    /** Max length of a single ticker (covers DEX pair symbols like
     *  WBTC.b — 12 chars handles the long tail). */
    public const BLOG_DISCLOSURE_TICKER_LEN_MAX = 12;

    /** Max length of the disclosure free-text note. */
    public const BLOG_DISCLOSURE_NOTE_MAX = 500;

    /** Max numbered citations per blog post. Each citation is a free
     *  string (URL or short reference). The composer renders them as a
     *  numbered list at the post footer. */
    public const BLOG_SOURCES_MAX = 20;

    /** Max length of a single source string. Wide enough for a long
     *  URL plus a short trailing label ("https://… — title"). */
    public const BLOG_SOURCE_LEN_MAX = 280;

    /**
     * §D2 — review grade buckets. Map to the existing trust system's
     * vote_type values (-1 / 0 / +1) so castPageVote consumes them
     * without translation. Frontend submits the symbolic key; the
     * service translates.
     *
     * @var array<string, int>
     */
    private const REVIEW_GRADE_TO_VOTE_TYPE = [
        'trust'   => 1,
        'neutral' => 0,
        'caution' => -1,
    ];

    public function __construct(
        private readonly VoteService $voteService,
        private readonly VoteRepository $voteRepository,
        // §D6 PR-A — chain-tag join writer. Optional in the signature
        // (defaults to null + a fresh instance) so test paths and
        // third-party callers wiring this service by hand don't break.
        // Plugin always passes the singleton; the null fallback is
        // never taken in production.
        private readonly ?BlogChainTagRepository $blogChainTagRepository = null
    ) {
    }

    /**
     * F-47: the "can this viewer see this post at all" rule, shared with
     * comments, reports and the feeds. Built lazily (set by reflection in
     * tests) so the constructor and Plugin.php wiring are unchanged.
     */
    private ?FeedItemReportVisibility $visibility = null;

    private function visibility(): FeedItemReportVisibility
    {
        return $this->visibility ??= new FeedItemReportVisibility(
            \BCC\Trust\Core\Plugin::instance()->groupsService(),
            \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()
        );
    }

    /**
     * Lazily resolve the chain-tag repo. Production calls always come
     * through Plugin's accessor, which supplies the singleton — this
     * path is the legacy 3-arg test-harness fallback only.
     */
    private function chainTagRepo(): BlogChainTagRepository
    {
        return $this->blogChainTagRepository ?? new BlogChainTagRepository();
    }

    /**
     * Clamp a per-post visibility value to the allowed set. Anything
     * unrecognized collapses to the default (`members_only`) — the most
     * conservative state, so a malformed value can never accidentally
     * publish a group post to the global feed.
     */
    private static function normalizeVisibility(string $visibility): string
    {
        return in_array($visibility, self::VISIBILITY_VALUES, true)
            ? $visibility
            : self::VISIBILITY_DEFAULT;
    }

    /**
     * Clamp the §21.3 feed-channel selector: only the literal 'ranked'
     * selects the ranked channel; everything else (absent, typo,
     * hostile) collapses to 'main' so a malformed value can never
     * bypass the ranked-posting gate by accident — it simply posts to
     * the main channel it was always allowed to post to.
     */
    public static function normalizeHallFeed(string $hallFeed): string
    {
        return $hallFeed === self::HALL_FEED_RANKED
            ? self::HALL_FEED_RANKED
            : self::HALL_FEED_MAIN;
    }

    /**
     * Pure §21.3 channel-shape check: 'ranked' is only valid when the
     * target group is a Hall. Called twice — once pre-gate with
     * `$isHallGroup = false` when no group is targeted at all (a wall
     * post has no ranked channel), and once inside gateGroupPost with
     * the resolved kind. Pure static so RankedFeedGateTest exercises
     * it without WordPress.
     *
     * @return array{error: string, message: string}|null Null = passes.
     */
    public static function rankedChannelError(string $hallFeed, bool $isHallGroup): ?array
    {
        if ($hallFeed !== self::HALL_FEED_RANKED) {
            return null;
        }
        if (!$isHallGroup) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Only Halls have a ranked feed.',
            ];
        }
        return null;
    }

    /**
     * Plain state descriptions per post_ranked_hall_feed deny reason
     * (stable machine reason rides in error.data.reason).
     */
    private static function rankedDenyMessage(string $reason): string
    {
        return match ($reason) {
            'suspended'        => 'Your account is suspended.',
            'new_member'       => 'Reach Journeyman rank to post in the ranked feed.',
            'below_journeyman' => 'Reach Journeyman rank to post in the ranked feed.',
            'below_neutral'    => 'Your standing must be Neutral or better to post in the ranked feed.',
            'in_recovery'      => 'Ranked-feed posting is paused while your rank is in recovery.',
            default            => 'You can\'t post in the ranked feed right now.',
        };
    }

    /**
     * §M suspension-gate parity — participation writes opt out of the
     * suspension admin-bypass (Permissions::is_not_suspended($id,
     * false)): a suspended member, admin included, cannot post.
     * Mirrors AttestationService's inline gate + the membership-write
     * doors (MyGroupsEndpoint::postJoin / HallsEndpoint::join). Runs
     * after auth resolution, before any validation/throttle work.
     * Returns null when the account is clear.
     *
     * @return array{error: string, message: string}|null
     */
    private static function suspensionGateError(int $userId): ?array
    {
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($userId, false)) {
            return ['error' => 'bcc_forbidden', 'message' => 'Your account is suspended.'];
        }
        return null;
    }

    /**
     * Create a status post on the viewer's own wall.
     *
     * Auth is the caller's responsibility (REST endpoint checks
     * get_current_user_id() before invoking). This method assumes a
     * valid viewer id.
     *
     * On success fires `do_action('bcc_post_created', $authorId,
     * $postId, $actId)` for the §A3 event bus. Subscribers (rank
     * progression, notification dispatcher, future activity
     * aggregators) attach independently.
     *
     * `$targetPageId > 0` writes the post for a validator page: still the
     * author's own status post, plus the page marker. It needs the author to
     * be that page's operator at this moment; nothing else about the post
     * changes, so it reaches the wall and the Floor as usual.
     *
     * @return array{
     *   ok: true,
     *   feed_id: string,
     *   post_id: int,
     *   act_id: int
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function createStatus(
        int $authorId,
        string $content,
        int $groupId = 0,
        string $visibility = self::VISIBILITY_DEFAULT,
        string $hallFeed = self::HALL_FEED_MAIN,
        int $targetPageId = 0,
        int $repostOfRootActId = 0
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // §M suspension-gate parity — wall + Hall main-channel posts
        // gate here; the ranked channel already gates suspension inside
        // gateGroupPost's post_ranked_hall_feed capability.
        $suspensionError = self::suspensionGateError($authorId);
        if ($suspensionError !== null) {
            return $suspensionError;
        }

        // Defense in depth: anything outside the allowed set falls back
        // to members_only. The REST enum already gates this, but the
        // service is the security boundary.
        $visibility = self::normalizeVisibility($visibility);
        $hallFeed   = self::normalizeHallFeed($hallFeed);

        // Page target. Runs BEFORE the content / mention / throttle gates for
        // the same reason the group gate does: a refused caller must not burn
        // a throttle slot. A post has one origin, so naming a group as well
        // is refused before either target is looked at.
        if ($targetPageId > 0) {
            if ($groupId > 0) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'A post can target a page or a group, not both.',
                ];
            }
            $pageGateError = self::gatePagePost($authorId, $targetPageId);
            if ($pageGateError !== null) {
                return $pageGateError;
            }
        }

        // §21.3 — a ranked-channel post with no group target is shape-
        // invalid (a wall has no ranked channel); with a group target
        // the Hall-kind + capability gates run inside gateGroupPost.
        if ($groupId <= 0) {
            $channelError = self::rankedChannelError($hallFeed, false);
            if ($channelError !== null) {
                return $channelError;
            }
        }

        // Group-wall validation runs BEFORE content / mention / throttle
        // gates so a non-member never burns a throttle slot probing
        // group existence. Returns null on success (allowed); an error
        // envelope on failure.
        if ($groupId > 0) {
            $gateError = self::gateGroupPost($authorId, $groupId, $visibility, $hallFeed);
            if ($gateError !== null) {
                return $gateError;
            }
        }

        $trimmed = trim($content);
        if ($trimmed === '') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Status content is required.',
            ];
        }
        if (mb_strlen($trimmed) > self::STATUS_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Status posts cap at %d characters.',
                    self::STATUS_MAX_LENGTH
                ),
            ];
        }

        // Burst seatbelt — tunable via includes/config/limits.php.
        // Tight enough to clip accidental floods + double-submits +
        // scripted bursts; loose enough that humans never hit it.
        // NOT a primary defense. When this fires repeatedly in logs,
        // it's the early signal to layer in proper abuse signals
        // (fingerprint / IP / fraud score) per the §K1 deferred work.
        $burstKey = "status_post:{$authorId}:burst";
        if (!Throttle::allow(
            $burstKey,
            BCC_TRUST_RATE_LIMIT_STATUS_POST,
            BCC_TRUST_RATE_WINDOW_STATUS_POST
        )) {
            // info-level — this is an observability signal we want
            // to grep for, not a debug breadcrumb. Frequency climb
            // = signal to layer in the §K1 fingerprint/IP/fraud gates.
            Logger::info('[PostsService] status burst seatbelt fired', [
                'user_id' => $authorId,
                'limit'   => BCC_TRUST_RATE_LIMIT_STATUS_POST,
                'window'  => BCC_TRUST_RATE_WINDOW_STATUS_POST,
            ]);
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too fast. Wait a moment before posting again.',
            ];
        }

        // §3.3.12 — strict-reject mention tokens that fail the
        // privacy policy (banned/blocked/hidden/private targets) or
        // overflow the per-post cap. Runs BEFORE the writer fires so
        // a rejected post never lands in the activity stream.
        $mentionError = self::validateMentions($authorId, $trimmed);
        if ($mentionError !== null) {
            return $mentionError;
        }

        // F-346 — a QUOTE repost is a status post that also carries
        // `act_repost_id`. Routing it through THIS method rather than the
        // repost endpoint is the whole point: the cap, the mention rules,
        // the moderation hooks, the throttle and the §A3 event are all
        // above this line already, and a second copy of them in a REST
        // handler is what would drift.
        //
        // ⚠ 0 for an ordinary status, so every pre-existing caller is
        // unchanged — `createSelfStatus` only touches `act_repost_id` when
        // this is positive.
        $result = PeepSoStatusWriter::createSelfStatus(
            $authorId,
            $trimmed,
            $groupId,
            $visibility,
            $repostOfRootActId
        );
        if ($result['ok'] === false) {
            return self::mapWriterError($result['reason']);
        }

        $postId = $result['post_id'];
        $actId  = $result['act_id'];

        // §21.3 — stamp the ranked-channel marker AFTER the write (the
        // gate already passed above; the read side splits the two Hall
        // channels on this meta).
        self::stampRankedFeed($postId, $hallFeed);

        // Stamped before the event so every subscriber sees the finished post.
        if ($targetPageId > 0) {
            self::stampPageTarget($postId, $targetPageId);
        }

        // §A3 event bus — single emission per state change. Subscribers
        // run async via Action Scheduler (cf. Plugin.php's existing
        // bcc_watch_batch_emitted / bcc_page_claimed wiring) so the
        // originating request returns immediately.
        do_action('bcc_post_created', $authorId, $postId, $actId);

        return [
            'ok'      => true,
            'feed_id' => 'feed_' . $actId,
            'post_id' => $postId,
            'act_id'  => $actId,
        ];
    }

    /**
     * Create a §D2 review on the target page.
     *
     * Two-step write so the security-critical castPageVote pipeline
     * (fraud detection / fan-in / sybil / idempotency / vesting)
     * stays untouched:
     *
     *   1. VoteService::castPageVote(...) — registers the trust
     *      signal (vote_type + weight). Fires `bcc_trust_vote_cast`
     *      on the §A3 bus.
     *   2. VoteRepository::setExplanation(...) — attaches the
     *      long-form review body.
     *   3. `bcc_review_published` event — ActivityStreamWriter
     *      subscribes and inserts the peepso_activities row so the
     *      review surfaces in the feed (single graph rule §C2).
     *
     * If step 1 fails (eligibility / fraud / rate limit), nothing
     * is written. If step 2 fails the vote still stands as a bare
     * trust signal — degraded but not orphaned.
     *
     * Permission gate (Rank Phase 5 final policy): Apprentice+ AND
     * reputation tier ≥ Neutral, enforced server-side via
     * CapabilityResolver::can($userId, 'write_review').
     *
     * @return array{
     *   ok: true,
     *   feed_id: string|null,
     *   vote_id: int,
     *   page_id: int,
     *   grade: string
     * }|array{error: string, message: string}
     */
    public function createReview(
        int $authorId,
        int $pageId,
        string $grade,
        string $body
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        if ($pageId <= 0) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Target page is required.',
            ];
        }

        $voteType = self::REVIEW_GRADE_TO_VOTE_TYPE[$grade] ?? null;
        if ($voteType === null) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Grade must be trust, neutral, or caution.',
            ];
        }

        $trimmed = trim($body);
        if ($trimmed === '') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Review body is required.',
            ];
        }
        if (mb_strlen($trimmed) > self::REVIEW_BODY_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Reviews cap at %d characters.',
                    self::REVIEW_BODY_MAX_LENGTH
                ),
            ];
        }

        // Rank Phase 5 final policy — CapabilityResolver is authoritative:
        // Apprentice+ AND Neutral+ (New Members cannot write reviews;
        // Journeyman is never required).
        $decision = \BCC\Trust\Core\Plugin::instance()
            ->capabilityResolver()
            ->can($authorId, 'write_review');
        if ($decision->reason === 'unavailable') {
            // F-469: the author's standing could not be read. Retryable.
            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Review could not be saved. Try again.',
            ];
        }
        if (!$decision->isAllowed()) {
            return [
                'error'   => 'bcc_forbidden',
                // States the requirement the user can act on.
                'message' => 'Become an Apprentice and keep your standing at Neutral or better to write reviews.',
            ];
        }

        // ── Step 1: trust signal write (full security pipeline) ─────────
        $voteId = 0;
        try {
            $result = $this->voteService->castPageVote($pageId, $voteType);
            $voteId = (int) ($result['vote_id'] ?? 0);
        } catch (\BCC\Trust\Core\Exceptions\VoteEligibilityException $e) {
            return self::reviewVoteRefusal($e);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            // F-469: a check the review depends on (the voter's standing)
            // could not run. Retryable, and never a refusal.
            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Review could not be saved. Try again.',
            ];
        } catch (Exception $e) {
            // Unexpected runtime failure — never forward the internal
            // message to the client (γ-leak). Log it, return a generic.
            \BCC\Core\Log\Logger::error('[PostsService] castPageVote failed', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
            return [
                'error'   => 'bcc_forbidden',
                'message' => 'Review could not be cast.',
            ];
        }

        if ($voteId <= 0) {
            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Review could not be saved. Try again.',
            ];
        }

        // ── Step 2: long-form body ──────────────────────────────────────
        $this->voteRepository->setExplanation($voteId, $trimmed);

        // ── Step 3: §A3 event — ActivityStreamWriter subscribes. ────────
        do_action('bcc_review_published', $authorId, $pageId, $voteId, $trimmed);

        return [
            'ok'      => true,
            // Feed_id is filled by ActivityStreamWriter once the
            // peepso_activities row lands. Caller invalidates the
            // feed query and refetches; the new review surfaces on
            // the next paint.
            'feed_id' => null,
            'vote_id' => $voteId,
            'page_id' => $pageId,
            'grade'   => $grade,
        ];
    }

    /**
     * What a review refused by the vote gates answers. The message is
     * operator-authored and user-safe (rate limit / fraud / coordination),
     * so it is forwarded verbatim.
     *
     * F-391: a refusal by a rate limit (the daily downvote cap, the general
     * vote limit) is bcc_rate_limited, which the endpoint answers 429. The
     * RateLimiter recorded the denial, so the Envelope adds the time left.
     * Every other refusal stays bcc_forbidden 403. Those with a word of their
     * own (VoteEligibilityException::reason()) also send it, so that clients
     * can tell them from the others. Too few points adds the member's own
     * points and the minimum, a wait adds when it ends.
     *
     * @return array{error: string, message: string, data?: array{reason: string, points?: float, minimum?: float, next_action_at?: string}}
     */
    private static function reviewVoteRefusal(\BCC\Trust\Core\Exceptions\VoteEligibilityException $e): array
    {
        if ($e->getCode() === \BCC\Trust\Core\Exceptions\VoteEligibilityException::RATE_LIMITED) {
            return ['error' => 'bcc_rate_limited', 'message' => $e->getMessage()];
        }
        $reason = $e->reason();
        if ($reason !== null) {
            return [
                'error'   => 'bcc_forbidden',
                'message' => $e->getMessage(),
                'data'    => ['reason' => $reason]
                    + ($e->points?->toArray() ?? [])
                    + ($e->nextActionAt !== null ? ['next_action_at' => $e->nextActionAt] : []),
            ];
        }
        return [
            'error'   => 'bcc_forbidden',
            'message' => $e->getMessage() !== ''
                ? $e->getMessage()
                : 'Review could not be cast.',
        ];
    }

    /**
     * Remove the viewer's existing review on a page.
     *
     * Symmetric counterpart to createReview: the security-critical
     * removal pipeline (score reversal, cache invalidation, fraud
     * audit) lives in VoteService::removePageVote — we call that
     * directly. The vote row is only soft-deleted, so the written text
     * does NOT go with it by itself: VoteRepository::delete sets the
     * `explanation` column to NULL in the same UPDATE as the status
     * change, inside the removal transaction. So there is no follow-up
     * cleanup, and the text is gone as soon as the removal commits.
     *
     * Idempotent: removing when no vote exists returns success
     * (vote_id 0). Caller can refetch the card view-model to confirm
     * `viewer_has_reviewed` flipped back to false.
     *
     * A review with an open dispute goes only with $endDispute: the dispute
     * ends with it, and the answer without it (bcc_conflict, reason
     * `review_disputed`) says what that means.
     *
     * @return array{ok: true, page_id: int}|array{error: string, message: string, data?: array{reason: string}}
     */
    public function removeReview(int $authorId, int $pageId, bool $endDispute = false): array
    {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if ($pageId <= 0) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Target page is required.',
            ];
        }

        try {
            $this->voteService->removePageVote($pageId, $endDispute);
        } catch (\BCC\Trust\Core\Exceptions\VoteEligibilityException $e) {
            if ($e->getCode() === \BCC\Trust\Core\Exceptions\VoteEligibilityException::DELETION_ENDS_DISPUTE) {
                return ['error' => 'bcc_conflict', 'message' => $e->getMessage(), 'data' => ['reason' => (string) $e->reason()]];
            }
            // Operator-authored, user-safe gate message — forward verbatim.
            return [
                'error'   => 'bcc_unavailable',
                'message' => $e->getMessage() !== ''
                    ? $e->getMessage()
                    : 'Could not remove your review.',
            ];
        } catch (Exception $e) {
            // Unexpected runtime failure — never forward internals.
            \BCC\Core\Log\Logger::error('[PostsService] removePageVote failed', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Could not remove your review.',
            ];
        }

        return [
            'ok'      => true,
            'page_id' => $pageId,
        ];
    }

    /**
     * Delete a feed post — the viewer's own, or (site admins only) any
     * post. Authorization is server-side ONLY: current_user_can
     * ('manage_options') for the admin path, same posture as
     * AdminReportsEndpoint. The frontend's delete-menu-item visibility
     * is UX sugar, never the actual gate — a non-admin calling this
     * directly for someone else's post still gets bcc_forbidden here.
     *
     * Deletion is wp_trash_post() on the activity's linked wp_post row
     * (act_external_id) — reversible, and the ONLY thing that needs to
     * happen: every feed/permalink read already filters on
     * post_status='publish' (PeepSoActivityRepository), so a trashed
     * post disappears from every surface immediately, no further
     * cleanup (comments/reactions/photos hang off the same post id and
     * simply stop being reachable through it).
     *
     * A review's card stands for the whole review
     * ({@see self::deleteReviewCard()}): its writer removes the review, staff
     * hide it.
     *
     * Kill switch: the `bcc_post_delete_enabled` option, default true.
     * Flip to false (no code change, no deploy) to pull this capability
     * entirely — every call degrades to bcc_feature_disabled regardless
     * of viewer or ownership.
     *
     * $endDispute: only for the writer's own review, {@see self::removeReview()}.
     *
     * @return array{ok: true, feed_id: string}|array{error: string, message: string, data?: array{reason: string}}
     */
    public function deletePost(string $feedId, int $viewerId, bool $endDispute = false): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if (!(bool) get_option('bcc_post_delete_enabled', true)) {
            return ['error' => 'bcc_feature_disabled', 'message' => 'Deleting posts is not available right now.'];
        }
        // Destructive-mutation seatbelt (same posture as the create
        // paths): throttle BEFORE the ownership gate so a scripted
        // burst can't even enumerate which ids it owns.
        if (!Throttle::allow(
            'post_delete_' . $viewerId,
            BCC_TRUST_RATE_LIMIT_POST_DELETE,
            BCC_TRUST_RATE_WINDOW_POST_DELETE
        )) {
            return ['error' => 'bcc_rate_limited', 'message' => 'Too many deletions — try again in a few minutes.'];
        }

        $actId = self::parseFeedId($feedId);
        if ($actId === null) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid feed_id.'];
        }

        $activity = PeepSoActivityRepository::getById($actId);
        // F-345: only a feed item is a post here. A review reply (module 206)
        // is deleted through DELETE /reviews/{id}/reply, whose rules (a
        // moderation-hidden reply stays) this route must not bypass.
        // ⚠ A COMMENT act id passes the module check above: PeepSo stores
        // act_module_id = 1 on a comment, the same module a status post
        // carries. Two things went wrong without this refusal. An OWNER
        // could trash their own COMMENT through the post route, which skips
        // the comment-delete path and the event the Rank ledger keys on. And
        // a NON-owner got `bcc_forbidden` rather than the 404 below, because
        // canSee() judges a comment on its own row — and a comment's wp_post
        // carries no `peepso_group_id` — so 403-vs-404 told them a comment
        // exists inside a group they cannot see. Comments are deleted
        // through DELETE /comments/{id}.
        if ($activity === null
            || !FeedItemGate::isFeedModule($activity->act_module_id ?? null)
            || FeedItemGate::isCommentAct($actId)
        ) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }

        $isOwner = (int) $activity->act_user_id === $viewerId;
        $isAdmin = current_user_can('manage_options');
        if (!$isOwner && !$isAdmin) {
            // ⚠ EXISTENCE ORACLE (F-47): someone else's post that this viewer
            // cannot see (a secret group, a members-only group post, a hidden
            // or unpublished post) reads as NOT FOUND, byte-identical to a
            // missing id. Only a post they can see keeps the 403.
            if (!$this->visibility()->canSee($viewerId, $activity)) {
                return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
            }
            return ['error' => 'bcc_forbidden', 'message' => 'You can only delete your own posts.'];
        }

        // Already in the trash: deleted before, so there is nothing left to
        // delete. wp_trash_post() would answer false, which reads as a failure.
        if ((string) ($activity->act_status ?? '') === 'trash') {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }

        $postId  = (int) $activity->act_external_id;
        if ((int) $activity->act_module_id === PeepSoActivityWriter::getNumericId('review')) {
            $answer = $this->deleteReviewCard($actId, $postId, $viewerId, $isOwner, $endDispute);
            if ($answer !== null) {
                return isset($answer['error']) ? $answer : ['ok' => true, 'feed_id' => $feedId];
            }
        }

        // ⚠⚠ F-361 — PINNED, AND A TRASH IS NOT EXEMPT. `wp_trash_post()`
        // calls `wp_update_post()` in its own body, which calls
        // `wp_insert_post()`, which fires the `wp_insert_post` action,
        // where third-party listeners run. A trash LOOKS like a delete and
        // is a post write, so it must stay inside `pinOnly`.
        // Rationale: F-361 (private tracker).
        $trashed = PeepSoAddPostGuard::pinOnly(
            [], // deleting a post drives nothing through the request
            static fn () => wp_trash_post($postId)
        );
        if ($trashed === false || $trashed === null) {
            Logger::error('[PostsService] deletePost trash failed', [
                'act_id'  => $actId,
                'post_id' => $postId,
            ]);
            return ['error' => 'bcc_internal_error', 'message' => 'Could not delete this post.'];
        }

        // Audit trail for the admin-delete path — the owner path is
        // unremarkable (deleting your own post), but an admin removing
        // someone else's post is exactly the kind of action that should
        // be traceable after the fact.
        if (!$isOwner) {
            Logger::audit('[PostsService] admin deleted another user\'s post', [
                'act_id'   => $actId,
                'post_id'  => $postId,
                'admin_id' => $viewerId,
                'owner_id' => (int) $activity->act_user_id,
            ]);
        }

        // $postId as 4th arg: the Rank evidence ledger keys post events
        // by wp_post id ('post', $postId), not act_id — the reversal
        // subscriber in Plugin.php needs it.
        do_action('bcc_post_deleted', $viewerId, $actId, $isOwner ? 'owner' : 'admin', $postId);

        return ['ok' => true, 'feed_id' => $feedId];
    }

    /**
     * Delete on a review's card does what its menu says.
     *
     *   - The writer: the whole review goes, as with
     *     `DELETE /me/reviews/:id`. Its feed post is ended by
     *     {@see Feed\RemovedReviewThread}, which leaves a hidden one as it
     *     is. The answer is the same for both, now and the second time.
     *   - Staff, on somebody else's review: hidden everywhere, the same way
     *     as Hide in the reports list, so staff can restore it there.
     *
     * @return array{ok: true}|array{error: string, message: string, data?: array{reason: string}}|null
     *         null = no review that this can remove stands behind the card (a
     *         dispute or staff removed it already): the card is trashed like
     *         any other post
     */
    private function deleteReviewCard(int $actId, int $postId, int $viewerId, bool $isOwner, bool $endDispute): ?array
    {
        try {
            $review = $this->voteRepository->findReviewVoteByActivity($actId);
            if ($review === null) {
                return null;
            }
            $rows = array_column($this->voteRepository->findRowsOfMemberOnPage($review['voter_id'], $review['page_id']), 'status', 'id');
        } catch (\RuntimeException $e) {
            Logger::error('[PostsService] deletePost could not read the review behind a card', [
                'act_id' => $actId,
                'error'  => $e->getMessage(),
            ]);
            return ['error' => 'bcc_unavailable', 'message' => 'Could not delete this post.'];
        }
        $status = $rows[ActivityStreamWriter::sidecarOf($postId)] ?? null;

        if (!$isOwner) {
            return $status === self::REVIEW_ACTIVE || Plugin::instance()->hiddenActivityRepository()->exists($actId)
                ? $this->hideReviewForStaff($actId, $viewerId)
                : null;
        }
        if ($status === self::REVIEW_REMOVED_BY_MEMBER) {
            return ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
        }
        if ($status !== self::REVIEW_ACTIVE || $review['voter_id'] !== $viewerId) {
            return null;
        }
        $removed = $this->removeReview($viewerId, $review['page_id'], $endDispute);

        return isset($removed['error']) ? $removed : ['ok' => true];
    }

    /**
     * Restore hangs on a report, so a review nobody reported gets one in the
     * name of the staff member. It is resolved in the same step, and no
     * member sees it.
     *
     * @return array{ok: true}|array{error: string, message: string}
     */
    private function hideReviewForStaff(int $actId, int $staffId): array
    {
        $kind    = ContentReportService::KIND_FEED_ITEM;
        $reports = Plugin::instance()->contentReportRepository();
        $id      = $reports->listIdsForTargetByStatus($kind, $actId, ModerationQueueService::STATUS_PENDING, 1)[0] ?? 0;
        $id      = $id ?: $reports->idOfReporter($staffId, $kind, $actId);
        $id      = $id ?: $reports->create($staffId, $kind, $actId, 'other', ContentReportRepository::STAFF_DELETE_COMMENT);
        $hidden  = Plugin::instance()->moderationQueueService()->resolve($id, ModerationQueueService::ACTION_HIDE, $staffId);
        if (isset($hidden['error'])) {
            Logger::error('[PostsService] deletePost could not hide a review', ['act_id' => $actId, 'error' => $hidden['error']]);
            return ['error' => 'bcc_unavailable', 'message' => 'Could not delete this post.'];
        }

        return ['ok' => true];
    }

    /**
     * Parse "feed_<n>" → numeric act_id. Mirrors CommentService's
     * private parser of the same name — kept local rather than shared
     * since it's a tiny, stable, single-purpose format check.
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
     * Create a §D6 blog post on the viewer's own wall.
     *
     * The body splits into two server-known parts:
     *   - `excerpt` (300–500 chars) — what the Floor renders as a teaser
     *   - `full_text` (no character cap, 60k bound) — what the blog tab
     *     renders in full
     *
     * Storage path:
     *   1. PeepSoStatusWriter::createSelfBlogPost writes the wp_post
     *      (post_type=peepso-activity-status, excerpt + content fields).
     *   2. `bcc_blog_post_created` event fires; ActivityStreamWriter
     *      subscribes async and inserts the peepso_activities row with
     *      act_module_id='blog' (the canonical BCC pattern for non-status
     *      kinds, mirroring how reviews and pull-batches surface).
     *
     * The Floor surfaces blog rows via the existing FeedItemNormalizer
     * mapping (`blog → blog_excerpt`); the per-user blog tab reads from
     * `GET /users/:handle/blog` which hydrates `body.full_text` too.
     *
     * V1 scope:
     *   - any auth (no level/tier gate per §D6 — all users have a blog)
     *   - same status-burst throttle as createStatus (no per-blog limit
     *     yet; blogs are slower to write so the burst is unlikely)
     *
     * V1.5 deferred:
     *   - share_to_floor toggle (Phase 5 composer concern; V1 always shares)
     *   - blog-as-entity composer (claimed validators/creators posting)
     *   - markdown / image embed rendering
     *
     * PR-A widens the signature to accept the crypto-blog composer's
     * sidecar fields. All new params are optional — legacy 3-arg
     * callers continue to work unchanged, just landing as a
     * categoryless/tagless blog row.
     *
     * Validation order (each gate returns immediately on failure):
     *   1. auth        — authorId > 0
     *   2. excerpt     — required, length window
     *   3. fullText    — required, length cap
     *   4. title       — optional; if present, sanitize + length cap
     *   5. category    — optional; pre-narrowed to enum or null by caller
     *   6. tags        — optional; normalized lowercase, alnum-dash, capped
     *   7. chainIds    — optional; each FK-validated against chain registry, capped
     *   8. disclosure  — optional; ticker shape + note cap
     *   9. coverImageId— optional; existence + author-ownership check
     *  10. status      — must be 'draft' or 'publish'
     *  11. throttle    — status burst seatbelt
     *  12. PeepSo write
     *  13. side-car meta + chain-tag join
     *  14. §A3 event for publish (drafts do NOT fire — ActivityStreamWriter
     *      would insert an activity row that surfaces the draft on the
     *      floor before publish). A publish into a group whose attach could
     *      not write the group keys is put back to draft with its target
     *      parked, fires nothing, and is answered `status: draft`.
     *
     * @param list<string> $tags           Free-form tags (will be normalized).
     * @param list<int>    $chainIds       Chain registry IDs.
     * @param array{tickers?: list<string>, note?: string}|null $disclosure
     *                                     Disclosure block — tickers + note.
     * @param list<string> $sources        Free-form citation strings;
     *                                     trimmed, deduped, capped server-side.
     *
     * @return array{
     *   ok: true,
     *   post_id: int,
     *   excerpt_length: int,
     *   full_text_length: int,
     *   status: string
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function createBlog(
        int $authorId,
        string $excerpt,
        string $fullText,
        ?string $title = null,
        ?BlogCategory $category = null,
        array $tags = [],
        array $chainIds = [],
        ?array $disclosure = null,
        ?int $coverImageId = null,
        string $status = 'publish',
        array $sources = [],
        int $groupId = 0,
        string $visibility = self::VISIBILITY_DEFAULT,
        string $hallFeed = self::HALL_FEED_MAIN
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // ── §D6 group blogs ──────────────────────────────────────────
        //
        // Same shape as createStatus: normalize first (the service is the
        // security boundary, not the REST enum), then gate BEFORE the
        // content and throttle checks so a non-member never burns a
        // throttle slot probing whether a group exists.
        $visibility = self::normalizeVisibility($visibility);
        $hallFeed   = self::normalizeHallFeed($hallFeed);

        // A blog is main-feed only — a Hall's ranked channel is for short
        // posts. Refused for ANY blog, with or without a group, because
        // a wall has no ranked channel either.
        if ($hallFeed !== self::HALL_FEED_MAIN) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Blog posts go to the main feed; they cannot target a ranked Hall channel.',
            ];
        }

        if ($groupId > 0) {
            $gateError = self::gateGroupPost($authorId, $groupId, $visibility, $hallFeed);
            if ($gateError !== null) {
                return $gateError;
            }
        }

        $excerpt  = trim($excerpt);
        $fullText = trim($fullText);

        if ($excerpt === '') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Blog excerpt is required.',
            ];
        }
        $excerptLen = mb_strlen($excerpt);
        if ($excerptLen < self::BLOG_EXCERPT_MIN_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Blog excerpt must be at least %d characters.',
                    self::BLOG_EXCERPT_MIN_LENGTH
                ),
            ];
        }
        if ($excerptLen > self::BLOG_EXCERPT_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Blog excerpt caps at %d characters.',
                    self::BLOG_EXCERPT_MAX_LENGTH
                ),
            ];
        }

        if ($fullText === '') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Blog body is required.',
            ];
        }
        $fullTextLen = mb_strlen($fullText);
        if ($fullTextLen > self::BLOG_FULL_TEXT_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Blog body caps at %d characters.',
                    self::BLOG_FULL_TEXT_MAX_LENGTH
                ),
            ];
        }

        // ── Title: optional in PR-A (frontend enforces required) ─────
        //
        // Coded first, so sanitize_text_field keeps "<" and "%" and only takes out
        // line breaks and broken characters. We accept null
        // (legacy 3-arg callers) but also '' (empty REST string) —
        // both collapse to "no title" so the WP post gets post_title=''.
        $titleSanitized = '';
        if (is_string($title) && trim($title) !== '') {
            $titleSanitized = sanitize_text_field(PlainTextFields::titleToStore($title));
            if (mb_strlen(PlainTextFields::textFromStored($titleSanitized)) > self::BLOG_TITLE_MAX_LENGTH) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf(
                        'Blog title caps at %d characters.',
                        self::BLOG_TITLE_MAX_LENGTH
                    ),
                ];
            }
        }

        // ── Tags: lowercase alnum-dash, deduped, capped ──────────────
        $tagsClean = self::normalizeBlogTags($tags);
        if ($tagsClean === null) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Tags may only contain lowercase letters, digits, and dashes.',
            ];
        }
        if (count($tagsClean) > self::BLOG_TAGS_MAX) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Blogs cap at %d tags.',
                    self::BLOG_TAGS_MAX
                ),
                'data'    => ['max' => self::BLOG_TAGS_MAX],
            ];
        }

        // ── Chain tags: FK-validate, dedupe, cap ─────────────────────
        $chainIdsClean = self::normalizeChainIds($chainIds);
        if (count($chainIdsClean) > self::BLOG_CHAIN_TAGS_MAX) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Blogs cap at %d chain tags.',
                    self::BLOG_CHAIN_TAGS_MAX
                ),
                'data'    => ['max' => self::BLOG_CHAIN_TAGS_MAX],
            ];
        }
        foreach ($chainIdsClean as $cid) {
            // ChainRepository::getById hits the active-chain cache
            // first then falls back to a direct query. Inactive chains
            // are rejected here — a deactivated chain shouldn't be
            // pickable in the composer at all, but a stale frontend
            // cache could send one and we want a clean error envelope.
            if (\BCC\Core\ServiceLocator::resolveChainRead()->getById($cid) === null) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Unknown chain tag.',
                    'data'    => ['chain_id' => $cid],
                ];
            }
        }

        // ── Disclosure block: shape + caps ───────────────────────────
        $disclosureClean = null;
        if ($disclosure !== null) {
            $disclosureClean = self::normalizeDisclosure($disclosure);
            if (!is_array($disclosureClean)) {
                // String error code from the normalizer — surface as
                // bcc_invalid_request with the offending field hinted.
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => (string) $disclosureClean,
                ];
            }
        }

        // ── Sources: shape + caps ────────────────────────────────────
        $sourcesClean = self::normalizeSources($sources);
        if (!is_array($sourcesClean)) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => (string) $sourcesClean,
            ];
        }

        // ── Cover image: must be the author's own attachment ─────────
        //
        // Author-ownership check is the security gate: without it, a
        // user could pin another user's photo as their blog cover
        // (information-disclosure for restricted attachments, plus
        // attribution confusion). We resolve via get_post + check
        // post_type === 'attachment' AND post_author === authorId.
        if ($coverImageId !== null && $coverImageId > 0) {
            $attachment = get_post($coverImageId);
            if (!$attachment instanceof \WP_Post
                || $attachment->post_type !== 'attachment'
                || (int) $attachment->post_author !== $authorId
            ) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Cover image not found or not owned by you.',
                ];
            }
        }

        // ── Status validation ────────────────────────────────────────
        if ($status !== 'draft' && $status !== 'publish') {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => 'Status must be "draft" or "publish".',
            ];
        }

        // ── Throttle (shared with status posts) ──────────────────────
        //
        // Same seatbelt as the legacy path. Drafts are throttled too —
        // a script could mass-create drafts to fill the user's tab
        // even without publishing, and the cost of a draft is the
        // same as a publish on the wp_posts insert.
        $burstKey = "blog_post:{$authorId}:burst";
        if (!Throttle::allow(
            $burstKey,
            BCC_TRUST_RATE_LIMIT_STATUS_POST,
            BCC_TRUST_RATE_WINDOW_STATUS_POST
        )) {
            Logger::info('[PostsService] blog burst seatbelt fired', [
                'user_id' => $authorId,
                'limit'   => BCC_TRUST_RATE_LIMIT_STATUS_POST,
                'window'  => BCC_TRUST_RATE_WINDOW_STATUS_POST,
            ]);
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too fast. Wait a moment before posting again.',
            ];
        }

        // ── Persistence ──────────────────────────────────────────────
        $postId = PeepSoStatusWriter::createSelfBlogPost(
            $authorId,
            PlainTextFields::textToStore($excerpt),
            PlainTextFields::textToStore($fullText),
            $titleSanitized !== '' ? $titleSanitized : null,
            $status
        );
        if ($postId <= 0) {
            return [
                'error'   => 'bcc_unavailable',
                'message' => 'Could not save your blog post. Try again.',
            ];
        }

        // ── §D6 blog discriminator — stamp at CREATION (draft + publish) ──
        //
        // `_bcc_activity_module='blog'` is the marker every blog surface
        // uses to recognise a blog-kinded peepso-post: getBlogForEdit,
        // updateBlog, and BlogStatusTransitionHandler ALL gate on it.
        // handleBlogPostCreated also writes it — but only on publish — so a
        // draft born here would carry no marker and be unreachable for
        // load / edit / publish (a chicken-and-egg deadlock: the one handler
        // that could stamp it, BlogStatusTransitionHandler, first checks for
        // the very marker that was never written). Stamp it here so a draft
        // is editable and publishable from birth.
        //
        // Do NOT move this back inside the publish branch — that is exactly
        // the bug this fixes. It does not surface the draft anywhere: the
        // peepso_activities row is inserted only by the publish-gated
        // handleBlogPostCreated, so feeds and the blog tab still see
        // published posts only. handleBlogPostCreated re-writing this on
        // publish is an idempotent no-op.
        update_post_meta($postId, '_bcc_activity_module', 'blog');

        // ── Side-car meta + chain-tag join ───────────────────────────
        //
        // Each meta key is OPTIONAL on the post — the hydrator returns
        // null/[] when absent. Storing absent fields would be wasteful
        // and would make backfill of pre-PR-A blog posts visible as
        // "real null" vs "field never set" inconsistency.
        //
        // wp_slash() on the disclosure and the sources, here and in
        // updateBlog(): update_post_meta() unslashes, and JSON writes a quote,
        // an accent and a line break with a backslash. Tags and category
        // cannot hold one.
        if ($category !== null) {
            update_post_meta($postId, '_bcc_blog_category', $category->value);
        }
        if ($tagsClean !== []) {
            $tagsJson = wp_json_encode(array_values($tagsClean));
            if (is_string($tagsJson)) {
                update_post_meta($postId, '_bcc_blog_tags', $tagsJson);
            }
        }
        if ($disclosureClean !== null) {
            $discJson = wp_json_encode($disclosureClean);
            if (is_string($discJson)) {
                update_post_meta($postId, '_bcc_blog_disclosure', wp_slash($discJson));
            }
        }
        if ($sourcesClean !== []) {
            $srcJson = wp_json_encode(array_values($sourcesClean));
            if (is_string($srcJson)) {
                update_post_meta($postId, '_bcc_blog_sources', wp_slash($srcJson));
            }
        }
        if ($coverImageId !== null && $coverImageId > 0) {
            // Native WP — surfaces as the featured image on the wp_post
            // AND drives get_the_post_thumbnail_url() in the hydrator.
            set_post_thumbnail($postId, $coverImageId);
        }

        // Persist chain tags (empty list is a valid "no chains" state).
        $this->chainTagRepo()->replace($postId, $chainIdsClean);

        // ── §D6 group target: attach now, or park it for publish ─────
        //
        // PeepSoStatusWriter::attachToGroup stamps `peepso_group_id` AND
        // `_bcc_post_visibility`, then fires `peepso_groups_new_post`,
        // which is what notifies the group's followers. That notification
        // must happen exactly once, at the moment the post becomes
        // visible — so a DRAFT may not attach: it would tell the whole
        // group to come and read something that is not published.
        //
        // A draft therefore parks its intended target in sidecar meta and
        // {@see self::attachParkedBlogGroup()} performs the real attach at
        // the draft→publish transition. The sidecar keys are deliberately
        // NOT `peepso_group_id` — anything reading that key treats the
        // post as live in the group.
        //
        // A publish whose attach could not write the group keys goes back
        // to draft with its target parked ({@see self::attachOrRevertToDraft()}).
        // From then on it IS a draft: no publish event below, and the
        // caller is answered `draft`.
        //
        // ⚠ ONLY IF THE POST READS BACK THAT WAY. The revert and the parking
        // are writes too, on the same connection in the same request, so they
        // can fail the way the attach did. A post that is not confirmed as a
        // draft with its target parked is answered as a failure, never as a
        // draft it is not.
        if ($groupId > 0) {
            if ($status === 'publish') {
                if (self::attachOrRevertToDraft($postId, $authorId, $groupId, $visibility) === self::PARKED_REVERTED) {
                    if (!self::readsAsParkedDraft($postId, $groupId)) {
                        Logger::error('[PostsService] createBlog: a group blog that could not be attached is not confirmed as a parked draft', [
                            'post_id'  => $postId,
                            'user_id'  => $authorId,
                            'group_id' => $groupId,
                        ]);

                        return [
                            'error'   => 'bcc_unavailable',
                            'message' => 'Could not publish to the group. Try again in a moment.',
                        ];
                    }
                    $status = 'draft';
                }
            } else {
                update_post_meta($postId, self::BLOG_PENDING_GROUP_META, (string) $groupId);
                update_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, $visibility);
            }
        }

        // ── §A3 event — publish only ────────────────────────────────
        //
        // Drafts must NOT dispatch bcc_blog_post_created — that event
        // is the trigger ActivityStreamWriter::handleBlogPostCreated
        // listens for to insert the peepso_activities row, which is
        // what surfaces the post in the floor feed + per-user blog
        // tab. A draft surfacing in either place is the failure mode
        // we're guarding against. The draft→publish transition is
        // handled by BlogStatusTransitionHandler.
        if ($status === 'publish') {
            do_action('bcc_blog_post_created', $authorId, $postId);
        }

        return [
            'ok'               => true,
            'post_id'          => $postId,
            'excerpt_length'   => $excerptLen,
            'full_text_length' => $fullTextLen,
            'status'           => $status,
        ];
    }

    /**
     * Partial-update an existing blog post (§D6 PR-B owner edit).
     *
     * Wraps WordPress's `wp_save_post_revision()` + `wp_update_post()`
     * so the existing draft↔publish status transition handler picks
     * up status flips for free (via `transition_post_status`).
     *
     * Partial-update semantics:
     *   - `null` on any nullable param means "leave unchanged."
     *   - Empty array on `$tags` or `$chainIds` means "clear" (caller
     *     supplied an empty list deliberately — semantically distinct
     *     from null).
     *   - `$disclosure` is the exception to the "null = unchanged"
     *     rule: `null` means CLEAR (delete the sidecar meta) and a
     *     struct means REPLACE. The REST handler enforces this
     *     contract at its boundary — if the caller did not include
     *     `disclosure` in the request body, the handler MUST forward
     *     the internal "no-op" sentinel below rather than null.
     *     Without that boundary discipline a partial-update request
     *     that omits `disclosure` would silently wipe the existing
     *     disclosure block.
     *   - `$coverImageId === 0` means "un-pin the cover." A positive
     *     int means "replace" (must be author-owned). `null` means
     *     "leave unchanged."
     *   - `$status` is `'draft'|'publish'|null`. `null` = unchanged.
     *
     * Validation reuses the same private normalizers + FK-validators
     * as {@see createBlog}, so the error messages stay identical
     * across create + update.
     *
     * Ordering:
     *   1. Load + identify the post (existence, type, module tag).
     *   2. Ownership check — viewer must equal post_author.
     *   3. Per-field validation (every supplied field passes the
     *      create-path validator before any DB write).
     *   4. wp_save_post_revision — fires BEFORE any mutation so the
     *      revision captures pre-change state. Idempotent on retry
     *      (WP's revision API absorbs duplicate calls within its
     *      configured threshold; we don't try to dedupe here).
     *   5. wp_update_post — title / excerpt / content / status. The
     *      transition_post_status hook fires automatically; the
     *      BlogStatusTransitionHandler is already wired and handles
     *      the draft→publish / publish→draft side effects.
     *   6. Sidecar meta — _bcc_blog_category, _bcc_blog_tags,
     *      _bcc_blog_disclosure. delete_post_meta when caller asks
     *      to clear (empty array / null disclosure).
     *   7. Cover image pin — set_post_thumbnail or delete_post_thumbnail.
     *   8. Chain-tag join — replace() (writes empty set when caller
     *      passed an empty array; cache invalidation runs inside).
     *
     * Failure during the post-revision phase leaves the revision as
     * a no-op artifact. Acceptable: WP's retention pruning eventually
     * collects it. The alternative (transactional rollback over
     * wp_posts + postmeta + sidecar tables + WP cache invalidation)
     * isn't worth the complexity for a content edit.
     *
     * @param list<string>|null                              $tags
     *        `null` = unchanged; `[]` = clear; non-empty = replace.
     * @param list<int>|null                                 $chainIds
     *        `null` = unchanged; `[]` = clear; non-empty = replace.
     * @param array{tickers?: list<string>, note?: string}|array{__noop__: true}|null $disclosure
     *        `null` = clear; struct = replace; `{__noop__:true}` =
     *        internal sentinel from the REST layer meaning "unchanged."
     * @param list<string>|null                              $sources
     *        `null` = unchanged; `[]` = clear; non-empty = replace.
     *
     * @return array{
     *   ok: true,
     *   post_id: int,
     *   status: string
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function updateBlog(
        int $postId,
        int $authorId,
        ?string $title,
        ?string $excerpt,
        ?string $content,
        ?BlogCategory $category,
        ?array $tags,
        ?array $chainIds,
        ?array $disclosure,
        ?int $coverImageId,
        ?string $status,
        ?array $sources = null,
        ?int $groupId = null,
        ?string $visibility = null
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if ($postId <= 0) {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        // ── Load + identify ──────────────────────────────────────────
        $post = get_post($postId);
        if (!$post instanceof \WP_Post) {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        // A deleted article stays deleted: one in the trash, or in any other
        // state this route doesn't set, answers like a missing id (same as
        // getBlogForEdit).
        if (!in_array($post->post_status, self::BLOG_EDITABLE_STATUSES, true)) {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        // Defense-in-depth: confirm the post is actually a blog (not a
        // status / review / pull-batch). post_type is PeepSo's canonical
        // `peepso-post` (status posts AND blog posts share this CPT —
        // the discriminator is the `_bcc_activity_module='blog'` meta
        // marker, NOT the post_type). The original 2026-05-15 contract
        // used a fabricated `peepso-activity-status` slug that fails WP's
        // varchar(20) post_type column — see the related fix in
        // `PeepSoStatusWriter::createSelfBlogPost`.
        if ($post->post_type !== 'peepso-post') {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }
        $module = get_post_meta($postId, '_bcc_activity_module', true);
        if (!is_string($module) || $module !== 'blog') {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        // ── Ownership ────────────────────────────────────────────────
        // ⚠ EXISTENCE ORACLE (F-47): someone else's post reads as NOT
        // FOUND, byte-identical to a missing id (same as getBlogForEdit).
        if ((int) $post->post_author !== $authorId) {
            return ['error' => 'bcc_not_found', 'message' => 'Blog post not found.'];
        }

        // ── §D6 group target ─────────────────────────────────────────
        //
        // THE GROUP IS FIXED ONCE PUBLISHED. A published blog cannot be
        // moved between groups or lifted out of one: its group decided who
        // was notified, who may comment, and who can see it on the
        // author's profile, and re-pointing it would silently re-stage all
        // three for a different audience. A DRAFT has notified nobody and
        // is on no surface, so its target may still change — re-gated,
        // because the author's standing may have moved since.
        //
        // $groupId: null = field absent (unchanged). 0 = "no group".
        $parkedGroupId = (int) get_post_meta($postId, self::BLOG_PENDING_GROUP_META, true);
        $isPublished   = (string) $post->post_status === 'publish';

        if ($groupId !== null) {
            if ($isPublished) {
                // F-520: the post's live group is read through
                // PostGroupFactsRepository, never get_post_meta(), and only
                // here, where it decides something. A read that cannot be
                // trusted refuses the edit, retryably, before anything is
                // written.
                $groupFacts = PostGroupFactsRepository::forPost($postId);
                if ($groupFacts === null) {
                    return [
                        'error'   => 'bcc_unavailable',
                        'message' => "We couldn't check this post's group just now. Please try again in a moment.",
                    ];
                }
                $liveGroupId = (int) $groupFacts['group_raw'];

                // Equal value is a no-op, not an edit — only a real change
                // is refused, so a client that echoes the whole view-model
                // back is not punished for including the field.
                if ($groupId !== $liveGroupId) {
                    return [
                        'error'   => 'bcc_invalid_request',
                        'message' => $liveGroupId > 0
                            ? 'A published blog post cannot be moved to another group or out of its group.'
                            : 'A published blog post cannot be moved into a group.',
                        'data'    => ['group_id' => $liveGroupId],
                    ];
                }
            } elseif ($groupId !== $parkedGroupId) {
                if ($groupId > 0) {
                    $visibilityForGate = self::normalizeVisibility(
                        $visibility ?? (string) get_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, true)
                    );
                    $gateError = self::gateGroupPost($authorId, $groupId, $visibilityForGate, self::HALL_FEED_MAIN);
                    if ($gateError !== null) {
                        return $gateError;
                    }
                    update_post_meta($postId, self::BLOG_PENDING_GROUP_META, (string) $groupId);
                    update_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, $visibilityForGate);
                } else {
                    delete_post_meta($postId, self::BLOG_PENDING_GROUP_META);
                    delete_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META);
                }
                $parkedGroupId = $groupId;
            }
        }

        // ── Per-field validation (mirrors createBlog) ───────────────
        $excerptClean = null;
        if ($excerpt !== null) {
            $excerptClean = trim($excerpt);
            if ($excerptClean === '') {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Blog excerpt is required.',
                ];
            }
            $excerptLen = mb_strlen($excerptClean);
            if ($excerptLen < self::BLOG_EXCERPT_MIN_LENGTH) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf(
                        'Blog excerpt must be at least %d characters.',
                        self::BLOG_EXCERPT_MIN_LENGTH
                    ),
                ];
            }
            if ($excerptLen > self::BLOG_EXCERPT_MAX_LENGTH) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf(
                        'Blog excerpt caps at %d characters.',
                        self::BLOG_EXCERPT_MAX_LENGTH
                    ),
                ];
            }
        }

        $contentClean = null;
        if ($content !== null) {
            $contentClean = trim($content);
            if ($contentClean === '') {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Blog body is required.',
                ];
            }
            $contentLen = mb_strlen($contentClean);
            if ($contentLen > self::BLOG_FULL_TEXT_MAX_LENGTH) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf(
                        'Blog body caps at %d characters.',
                        self::BLOG_FULL_TEXT_MAX_LENGTH
                    ),
                ];
            }
        }

        // Title — three-state: null (unchanged), '' (clear), non-empty
        // (replace). Coded before sanitize_text_field, as in createBlog.
        $titleAction    = 'unchanged'; // 'unchanged' | 'clear' | 'set'
        $titleSanitized = '';
        if ($title !== null) {
            $trimmed = trim($title);
            if ($trimmed === '') {
                $titleAction = 'clear';
            } else {
                $titleSanitized = sanitize_text_field(PlainTextFields::titleToStore($title));
                if (mb_strlen(PlainTextFields::textFromStored($titleSanitized)) > self::BLOG_TITLE_MAX_LENGTH) {
                    return [
                        'error'   => 'bcc_invalid_request',
                        'message' => sprintf(
                            'Blog title caps at %d characters.',
                            self::BLOG_TITLE_MAX_LENGTH
                        ),
                    ];
                }
                $titleAction = 'set';
            }
        }

        // Tags — null=unchanged, []=clear, non-empty=replace.
        $tagsClean = null;
        if ($tags !== null) {
            $normalized = self::normalizeBlogTags($tags);
            if ($normalized === null) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Tags may only contain lowercase letters, digits, and dashes.',
                ];
            }
            if (count($normalized) > self::BLOG_TAGS_MAX) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf('Blogs cap at %d tags.', self::BLOG_TAGS_MAX),
                    'data'    => ['max' => self::BLOG_TAGS_MAX],
                ];
            }
            $tagsClean = $normalized;
        }

        // Chain ids — null=unchanged, []=clear, non-empty=replace +
        // each FK-validated against the chain registry.
        $chainIdsClean = null;
        if ($chainIds !== null) {
            $normalized = self::normalizeChainIds($chainIds);
            if (count($normalized) > self::BLOG_CHAIN_TAGS_MAX) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => sprintf('Blogs cap at %d chain tags.', self::BLOG_CHAIN_TAGS_MAX),
                    'data'    => ['max' => self::BLOG_CHAIN_TAGS_MAX],
                ];
            }
            foreach ($normalized as $cid) {
                if (\BCC\Core\ServiceLocator::resolveChainRead()->getById($cid) === null) {
                    return [
                        'error'   => 'bcc_invalid_request',
                        'message' => 'Unknown chain tag.',
                        'data'    => ['chain_id' => $cid],
                    ];
                }
            }
            $chainIdsClean = $normalized;
        }

        // Disclosure — three-state field tunneled through `?array`:
        //   - null            → clear
        //   - normal array    → replace
        //   - {__noop__: true} → leave unchanged (internal sentinel)
        //
        // PHP's nullable type can only express two states (null vs.
        // value), so the REST handler encodes "leave unchanged" as a
        // tiny internal-only sentinel array. The alternative — adding
        // a separate `bool $disclosureChanged` flag — would be sludge
        // for callers; the alternative-alternative — splitting
        // updateBlog into a dozen single-field setters — wrecks the
        // partial-update API. The sentinel is only readable from the
        // REST handler, never the wire (clients omit the field).
        $disclosureAction = 'unchanged'; // 'unchanged' | 'clear' | 'replace'
        $disclosureClean  = null;
        if (is_array($disclosure) && isset($disclosure['__noop__']) && $disclosure['__noop__'] === true) {
            // "Leave unchanged" — REST handler signaled an omitted
            // field. Skip both clear + replace branches.
            $disclosureAction = 'unchanged';
        } elseif ($disclosure === null) {
            $disclosureAction = 'clear';
        } else {
            $normalized = self::normalizeDisclosure($disclosure);
            if (!is_array($normalized)) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => (string) $normalized,
                ];
            }
            $disclosureClean  = $normalized;
            $disclosureAction = 'replace';
        }

        // Sources — null=unchanged, []=clear, non-empty=replace.
        // Same `?array` tunnel as tags/chainIds; no sentinel needed
        // because an empty array IS a meaningful state here ("clear").
        $sourcesAction = 'unchanged'; // 'unchanged' | 'clear' | 'replace'
        $sourcesClean  = [];
        if ($sources !== null) {
            $normalized = self::normalizeSources($sources);
            if (!is_array($normalized)) {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => (string) $normalized,
                ];
            }
            $sourcesClean  = $normalized;
            $sourcesAction = $sourcesClean === [] ? 'clear' : 'replace';
        }

        // Cover image — null=unchanged, 0=un-pin, positive=replace.
        $coverAction = 'unchanged'; // 'unchanged' | 'clear' | 'set'
        if ($coverImageId !== null) {
            if ($coverImageId === 0) {
                $coverAction = 'clear';
            } elseif ($coverImageId > 0) {
                $attachment = get_post($coverImageId);
                if (!$attachment instanceof \WP_Post
                    || $attachment->post_type !== 'attachment'
                    || (int) $attachment->post_author !== $authorId
                ) {
                    return [
                        'error'   => 'bcc_invalid_request',
                        'message' => 'Cover image not found or not owned by you.',
                    ];
                }
                $coverAction = 'set';
            } else {
                // Negative id is a contract violation.
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Cover image id must be non-negative.',
                ];
            }
        }

        // Status — null=unchanged, must be 'draft' or 'publish' otherwise.
        $statusClean = null;
        if ($status !== null) {
            if ($status !== 'draft' && $status !== 'publish') {
                return [
                    'error'   => 'bcc_invalid_request',
                    'message' => 'Status must be "draft" or "publish".',
                ];
            }
            $statusClean = $status;
        }

        // ── §D6 — re-gate a parked group BEFORE publishing ───────────
        //
        // The author may have left the group, been removed, or lost the
        // public_all permission between saving the draft and publishing
        // it. This is the AUTHORITATIVE check, and it has to live here
        // rather than in the transition hook for one reason: only here can
        // we refuse. A hook fires after the status has already changed, so
        // it can neither keep the post a draft nor return an error to the
        // caller. On refusal nothing is written at all — the post stays a
        // draft, keeps its parked target, and the caller gets the gate's
        // own error, so the editor can say exactly what went wrong.
        if ($statusClean === 'publish' && !$isPublished && $parkedGroupId > 0) {
            $gateError = self::gateParkedBlogGroup($postId, $authorId);
            if ($gateError !== null) {
                return $gateError;
            }
        }

        // ── Revision FIRST (captures pre-change state) ───────────────
        //
        // wp_save_post_revision absorbs duplicate calls within WP's
        // built-in revision threshold (default: skips if no content
        // change since the last revision). Retries on the same post
        // do NOT double-create revisions — WP handles idempotency.
        if (function_exists('wp_save_post_revision')) {
            // ⚠ F-361 — A REVISION IS A POST INSERT.
            // `wp_save_post_revision()` calls `_wp_put_post_revision()`
            // (revision.php:99), which calls `wp_insert_post($post, true)`
            // (revision.php:19) — so the `wp_insert_post` action fires on
            // the REVISION row, where third-party listeners run. This write
            // must stay inside `pinOnly`.
            //
            // ⚠⚠ PAIRED with the `wp_update_post` 36 lines below, which
            // F-361's first pass pinned while leaving this one open.
            // Pinning the update and not the revision covers the post and
            // not its history. Rationale: F-361 (private tracker).
            PeepSoAddPostGuard::pinOnly(
                [], // a revision drives nothing through the request
                static fn () => wp_save_post_revision($postId)
            );
        }

        // ── wp_update_post (title / excerpt / content / status) ─────
        //
        // Build the update array only with fields the caller asked to
        // change. wp_update_post merges with the existing post — fields
        // we don't include stay as-is. The transition_post_status hook
        // fires AUTOMATICALLY when post_status differs from the
        // stored value; BlogStatusTransitionHandler handles the
        // draft→publish (fires bcc_blog_post_created) and
        // publish→draft (the activity row stays) side effects.
        $postUpdate = ['ID' => $postId];
        if ($excerptClean !== null) {
            $postUpdate['post_excerpt'] = wp_kses_post(PlainTextFields::textToStore($excerptClean));
        }
        if ($contentClean !== null) {
            $postUpdate['post_content'] = wp_kses_post(PlainTextFields::textToStore($contentClean));
        }
        if ($titleAction === 'clear') {
            $postUpdate['post_title'] = '';
        } elseif ($titleAction === 'set') {
            $postUpdate['post_title'] = $titleSanitized;
        }
        if ($statusClean !== null) {
            $postUpdate['post_status'] = $statusClean;
        }

        // Only call wp_update_post if there's something on the post
        // itself to change — sidecar / chain-tag changes don't need
        // to bump the wp_post row. (Skipping the call also avoids a
        // no-op revision insert when only sidecar meta changes.)
        if (count($postUpdate) > 1) {
            // wp_slash(): wp_update_post() unslashes what it is given, and a
            // backslash in a code sample was lost. The REST body arrives
            // unslashed, so this is the only slashing.
            // F-361 — pinned: this is the member's own edit request.
            $result = PeepSoAddPostGuard::pinOnly(
                [], // a blog edit drives nothing through the request
                static fn () => wp_update_post(wp_slash($postUpdate), true)
            );
            if (is_wp_error($result) || (int) $result <= 0) {
                $errMsg = is_wp_error($result) ? $result->get_error_message() : 'wp_update_post returned non-positive id';
                Logger::warning('[PostsService] updateBlog wp_update_post failed', [
                    'user_id' => $authorId,
                    'post_id' => $postId,
                    'error'   => $errMsg,
                ]);
                return [
                    'error'   => 'bcc_unavailable',
                    'message' => 'Could not save your changes. Try again.',
                ];
            }
        }

        // ── Sidecar meta writes ──────────────────────────────────────
        if ($category !== null) {
            update_post_meta($postId, '_bcc_blog_category', $category->value);
        }
        if ($tagsClean !== null) {
            if ($tagsClean === []) {
                delete_post_meta($postId, '_bcc_blog_tags');
            } else {
                $tagsJson = wp_json_encode(array_values($tagsClean));
                if (is_string($tagsJson)) {
                    update_post_meta($postId, '_bcc_blog_tags', $tagsJson);
                }
            }
        }
        if ($disclosureAction === 'clear') {
            delete_post_meta($postId, '_bcc_blog_disclosure');
        } elseif ($disclosureAction === 'replace' && $disclosureClean !== null) {
            $discJson = wp_json_encode($disclosureClean);
            if (is_string($discJson)) {
                update_post_meta($postId, '_bcc_blog_disclosure', wp_slash($discJson));
            }
        }
        if ($sourcesAction === 'clear') {
            delete_post_meta($postId, '_bcc_blog_sources');
        } elseif ($sourcesAction === 'replace') {
            $srcJson = wp_json_encode(array_values($sourcesClean));
            if (is_string($srcJson)) {
                update_post_meta($postId, '_bcc_blog_sources', wp_slash($srcJson));
            }
        }

        // ── Cover image pin / un-pin ─────────────────────────────────
        $previousCoverId = $coverAction !== 'unchanged' ? (int) get_post_thumbnail_id($postId) : 0;
        if ($coverAction === 'set' && $coverImageId !== null && $coverImageId > 0) {
            set_post_thumbnail($postId, $coverImageId);
        } elseif ($coverAction === 'clear') {
            delete_post_thumbnail($postId);
        }
        if ($coverAction !== 'unchanged') {
            // The cover it replaced or removed is deleted when it was the author's own upload and nothing else uses it.
            Plugin::instance()->storedPictureRemovalService()->onImageChanged(
                $postId,
                $previousCoverId,
                (int) get_post_field('post_author', $postId)
            );
        }

        // ── Pictures the edit took out of the text ───────────────────
        // $post is the article as it was before the save.
        if ($contentClean !== null || $excerptClean !== null) {
            Plugin::instance()->storedPictureRemovalService()->onArticleTextChanged(
                $postId,
                $post->post_content . "\n" . $post->post_excerpt,
                $authorId
            );
        }

        // ── Chain-tag join replace (cache invalidation inside) ──────
        if ($chainIdsClean !== null) {
            $this->chainTagRepo()->replace($postId, $chainIdsClean);
        }

        // Resolve the post-update status. If status wasn't changed,
        // report whatever post_status the row currently carries.
        $finalStatus = $statusClean ?? (string) $post->post_status;

        // ── A parked publish the transition hook put back to draft ───
        //
        // Publishing a parked draft attaches it inside the transition hook
        // ({@see attachParkedBlogGroup()}), and there an attach that could
        // not write the group keys, or a group read that cannot be trusted,
        // puts the post back to draft. A hook cannot answer the caller, so
        // read the status the post actually ended in: a draft must never be
        // reported as published. The other fields above are saved.
        if ($statusClean === 'publish' && !$isPublished && $parkedGroupId > 0) {
            $after = get_post($postId);
            if ($after instanceof \WP_Post && $after->post_status !== 'publish') {
                Logger::warning('[PostsService] updateBlog publish went back to draft in the group attach', [
                    'post_id'  => $postId,
                    'user_id'  => $authorId,
                    'group_id' => $parkedGroupId,
                ]);

                return [
                    'error'   => 'bcc_unavailable',
                    'message' => 'Could not publish to the group. Your post is still a draft.',
                ];
            }

            // Still published, so it must now be IN a group. A publish whose
            // attach failed and whose revert failed too stays published with
            // no group marker, and the hook could not say so. Read through the
            // trusted group-facts read (F-520): one that cannot be trusted, or
            // a post that cannot be read, confirms nothing.
            $facts = PostGroupFactsRepository::forPost($postId);
            if (!$after instanceof \WP_Post || $facts === null || (int) $facts['group_raw'] <= 0) {
                Logger::error('[PostsService] updateBlog: a parked group publish is not confirmed in a group', [
                    'post_id'  => $postId,
                    'user_id'  => $authorId,
                    'group_id' => $parkedGroupId,
                ]);

                return [
                    'error'   => 'bcc_unavailable',
                    'message' => 'Could not publish to the group. Try again in a moment.',
                ];
            }
        }

        // Published before the edit and after it: no publish event fired.
        if ($isPublished && $finalStatus === 'publish') {
            self::writeMissingActivityRow($postId, $authorId);
        }

        return [
            'ok'      => true,
            'post_id' => $postId,
            'status'  => $finalStatus,
        ];
    }

    /**
     * Give a published article the activity row its publish could not write.
     * Without a row it is on no feed, and nothing else would ever add one.
     *
     * Calls the row's writer directly, NOT `bcc_blog_post_created`: that event
     * also credits rank evidence and runs the first-action listeners, which
     * already ran at the publish. An article that has its row keeps it.
     *
     * ⚠ Only for an article whose publish event DID fire. A group blog that
     * could be neither attached nor put back to draft is published without
     * its group and has no row on purpose; a row would show it outside the
     * group. The writer's own marker, which it sets before the row, tells the
     * two apart, and a parked group rules the article out too.
     */
    private static function writeMissingActivityRow(int $postId, int $authorId): void
    {
        $read = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown(
            [$postId],
            ['_bcc_activity_sidecar_id', self::BLOG_PENDING_GROUP_META]
        );
        if ($read === null) {
            return;
        }
        $wasAnnounced = ($read[$postId]['_bcc_activity_sidecar_id'] ?? []) !== [];
        $isParked     = ($read[$postId][self::BLOG_PENDING_GROUP_META] ?? []) !== [];
        if ($wasAnnounced && !$isParked) {
            Plugin::instance()->activityStreamWriter()->handleBlogPostCreated($authorId, $postId);
        }
    }

    /**
     * Normalize an inbound tags array to lowercase alnum-dash form.
     *
     * Returns the normalized list on success, OR `null` when any tag
     * contains characters outside [a-z0-9-]. Caller surfaces `null`
     * as a `bcc_invalid_request`.
     *
     * Length cap per tag is enforced here; total-count cap is
     * enforced by the caller (after this method returns) so the cap
     * applies to the deduped set rather than the raw input.
     *
     * @param array<int|string, mixed> $tags
     * @return list<string>|null
     */
    private static function normalizeBlogTags(array $tags): ?array
    {
        /** @var list<string> $out */
        $out = [];
        foreach ($tags as $raw) {
            if (!is_string($raw)) {
                // Non-string entries are silently skipped — a
                // misbehaving frontend should not be able to crash
                // the validator. The shape mismatch is logged by
                // PHP's strict type checks upstream.
                continue;
            }
            $tag = strtolower(trim($raw));
            if ($tag === '') {
                continue;
            }
            // Reject tags with non-alnum-dash chars. Composer's UI
            // normalizes on input, but server-side gate stops a raw
            // API caller from sneaking in #-hashtags / spaces / unicode.
            if (preg_match('/^[a-z0-9-]+$/', $tag) !== 1) {
                return null;
            }
            if (mb_strlen($tag) > self::BLOG_TAG_LEN_MAX) {
                return null;
            }
            if (!in_array($tag, $out, true)) {
                $out[] = $tag;
            }
        }
        return $out;
    }

    /**
     * Normalize an inbound chain-ids array — dedupe + cast.
     *
     * Validation against the chain registry happens at the call site
     * (one FK lookup per id); this just shapes the list.
     *
     * @param array<int|string, mixed> $chainIds
     * @return list<int>
     */
    private static function normalizeChainIds(array $chainIds): array
    {
        /** @var list<int> $out */
        $out = [];
        foreach ($chainIds as $raw) {
            $cid = (int) $raw;
            if ($cid > 0 && !in_array($cid, $out, true)) {
                $out[] = $cid;
            }
        }
        return $out;
    }

    /**
     * Validate + normalize a disclosure block.
     *
     * Shape: `{tickers: string[], note: string}` — both optional but
     * one of the two must be present (empty disclosure is meaningless;
     * caller passes `null` instead).
     *
     * Returns the normalized block on success OR a human-readable
     * error string the caller surfaces in the envelope.
     *
     * @param array<string, mixed> $disclosure
     * @return array{tickers: list<string>, note: string}|string
     */
    private static function normalizeDisclosure(array $disclosure): array|string
    {
        $tickersRaw = $disclosure['tickers'] ?? [];
        $noteRaw    = $disclosure['note']    ?? '';

        if (!is_array($tickersRaw)) {
            return 'Disclosure tickers must be an array.';
        }
        if (!is_string($noteRaw)) {
            return 'Disclosure note must be a string.';
        }

        /** @var list<string> $tickers */
        $tickers = [];
        foreach ($tickersRaw as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $t = strtoupper(trim($raw));
            if ($t === '') {
                continue;
            }
            // Alnum only — DEX pair separators (slash, dot) would
            // double the validation surface for marginal benefit.
            // Tickers carrying suffixes ("WBTC.b") get the suffix
            // stripped at the composer; here we enforce the canonical
            // shape.
            if (preg_match('/^[A-Z0-9]+$/', $t) !== 1) {
                return 'Tickers may only contain letters and digits.';
            }
            if (mb_strlen($t) > self::BLOG_DISCLOSURE_TICKER_LEN_MAX) {
                return sprintf(
                    'Tickers cap at %d characters.',
                    self::BLOG_DISCLOSURE_TICKER_LEN_MAX
                );
            }
            if (!in_array($t, $tickers, true)) {
                $tickers[] = $t;
            }
        }
        if (count($tickers) > self::BLOG_DISCLOSURE_TICKERS_MAX) {
            return sprintf(
                'Disclosure caps at %d tickers.',
                self::BLOG_DISCLOSURE_TICKERS_MAX
            );
        }

        $note = trim($noteRaw);
        if (mb_strlen($note) > self::BLOG_DISCLOSURE_NOTE_MAX) {
            return sprintf(
                'Disclosure note caps at %d characters.',
                self::BLOG_DISCLOSURE_NOTE_MAX
            );
        }

        // Empty disclosure (no tickers AND no note) is meaningless —
        // caller should have passed null instead. Surface as a clear
        // contract error rather than silently writing an empty
        // post_meta blob.
        if ($tickers === [] && $note === '') {
            return 'Disclosure block must include at least one ticker or a note.';
        }

        return ['tickers' => $tickers, 'note' => $note];
    }

    /**
     * Normalize the §D6 sources list into a clean `list<string>`.
     *
     * Returns the cleaned array on success or a string error message
     * on validation failure (caller wraps with bcc_invalid_request).
     *
     * Rules:
     *  - Each entry is a free string (URL or short citation).
     *  - Trim, then drop empties.
     *  - Cap each at BLOG_SOURCE_LEN_MAX (280 chars; long URL + trailing
     *    label).
     *  - Cap total count at BLOG_SOURCES_MAX (20).
     *  - Dedupe by exact match (case-sensitive — URLs ARE case-sensitive
     *    in the path component).
     *
     * Empty input list = "no sources" = valid (we just write no
     * post_meta). Distinct from the disclosure block's "empty struct
     * is invalid" rule because sources don't carry a clear-the-existing
     * semantic — the create path defaults to no sources and the update
     * path treats an explicit empty list as "clear" (handled at the
     * updateBlog call site).
     *
     * @param array<int|string, mixed> $sources
     * @return list<string>|string
     */
    private static function normalizeSources(array $sources): array|string
    {
        if ($sources === []) {
            return [];
        }
        /** @var list<string> $clean */
        $clean = [];
        foreach ($sources as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $s = trim($raw);
            if ($s === '') {
                continue;
            }
            if (mb_strlen($s) > self::BLOG_SOURCE_LEN_MAX) {
                return sprintf(
                    'Each source caps at %d characters.',
                    self::BLOG_SOURCE_LEN_MAX
                );
            }
            if (!in_array($s, $clean, true)) {
                $clean[] = $s;
            }
        }
        if (count($clean) > self::BLOG_SOURCES_MAX) {
            return sprintf(
                'Sources cap at %d entries.',
                self::BLOG_SOURCES_MAX
            );
        }
        return $clean;
    }

    /**
     * Create a §1.5 photo post on the viewer's own wall.
     *
     * Caption is OPTIONAL — photo-only posting is a real social use
     * case ("here's a meme", "photo from the conference"). When
     * present the caption rides the same 500-char status cap.
     *
     * Storage path:
     *   1. PeepSoPhotoWriter::createSelfPhotoPost validates the file
     *      (mime, size), stages it in PeepSo's tmp dir, sets the
     *      $_POST keys PeepSo's photo filter+hook chain expects, calls
     *      `PeepSoActivity::add_post(...)` — PeepSo handles wp_post,
     *      activity row, image processing pipeline, S3, notifications.
     *   2. We resolve the (post_id, act_id, photo_id) triple from the
     *      writer's response.
     *   3. Fire `bcc_post_created` so existing §A3 subscribers (rank
     *      progression, future analytics) light up uniformly across
     *      status / blog / photo paths.
     *
     * The burst seatbelt mirrors createStatus / createBlog — same
     * "don't let scripts flood the wall" intent.
     *
     * `$file` is the loose shape WP_REST_Request->get_file_params()
     * returns — keys defined by `$_FILES` semantics but each value is
     * `mixed` from PHPStan's perspective, so we accept the wider
     * shape and re-narrow at the writer boundary (which already does
     * defensive validation: error code, tmp_name, size, mime).
     *
     * @param array<string, mixed> $file
     * @return array{
     *   ok: true,
     *   feed_id: string,
     *   post_id: int,
     *   act_id: int,
     *   photo_id: numeric-string
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function createPhotoPost(
        int $authorId,
        array $file,
        string $caption,
        int $groupId = 0,
        string $visibility = self::VISIBILITY_DEFAULT,
        string $hallFeed = self::HALL_FEED_MAIN
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // §M suspension-gate parity — same gate as createStatus (a
        // photo post is the same write surface through another door).
        $suspensionError = self::suspensionGateError($authorId);
        if ($suspensionError !== null) {
            return $suspensionError;
        }

        // Defense in depth — clamp to the allowed set (see createStatus).
        $visibility = self::normalizeVisibility($visibility);
        $hallFeed   = self::normalizeHallFeed($hallFeed);

        // §21.3 — same channel-shape check as createStatus.
        if ($groupId <= 0) {
            $channelError = self::rankedChannelError($hallFeed, false);
            if ($channelError !== null) {
                return $channelError;
            }
        }

        // Group-wall validation runs BEFORE caption / throttle / file
        // gates — same ordering as createStatus.
        if ($groupId > 0) {
            $gateError = self::gateGroupPost($authorId, $groupId, $visibility, $hallFeed);
            if ($gateError !== null) {
                return $gateError;
            }
        }

        $captionTrimmed = trim($caption);
        if (mb_strlen($captionTrimmed) > self::PHOTO_CAPTION_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Captions cap at %d characters.',
                    self::PHOTO_CAPTION_MAX_LENGTH
                ),
            ];
        }

        // Burst seatbelt — same constant as status posts (limits +
        // window from includes/config/limits.php). Photos are heavier
        // writes than status but social-usage frequency is comparable.
        // NOT a primary defense; fires-in-logs is the §K1 signal.
        $burstKey = "photo_post:{$authorId}:burst";
        if (!Throttle::allow(
            $burstKey,
            BCC_TRUST_RATE_LIMIT_STATUS_POST,
            BCC_TRUST_RATE_WINDOW_STATUS_POST
        )) {
            Logger::info('[PostsService] photo burst seatbelt fired', [
                'user_id' => $authorId,
                'limit'   => BCC_TRUST_RATE_LIMIT_STATUS_POST,
                'window'  => BCC_TRUST_RATE_WINDOW_STATUS_POST,
            ]);
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too fast. Wait a moment before posting again.',
            ];
        }

        // §3.3.12 — same write-time validation as createStatus. Runs
        // BEFORE the writer fires so a caption with a forbidden mention
        // token never produces a photo activity row.
        $mentionError = self::validateMentions($authorId, $captionTrimmed);
        if ($mentionError !== null) {
            return $mentionError;
        }

        $result = PeepSoPhotoWriter::createSelfPhotoPost($authorId, $file, $captionTrimmed, $groupId, $visibility);
        if ($result['ok'] === false) {
            return self::mapPhotoWriterError($result['reason']);
        }

        $postId  = $result['post_id'];
        $actId   = $result['act_id'];
        $photoId = $result['photo_id'];

        // §21.3 — ranked-channel marker (gate already passed).
        self::stampRankedFeed($postId, $hallFeed);

        // §A3 event bus — uniform with status / blog. Subscribers
        // attach independently and run async via Action Scheduler.
        do_action('bcc_post_created', $authorId, $postId, $actId);

        return [
            'ok'       => true,
            'feed_id'  => 'feed_' . $actId,
            'post_id'  => $postId,
            'act_id'   => $actId,
            // Text: PeepSo numbers photos past what a JSON number keeps exact.
            'photo_id' => (string) $photoId,
        ];
    }

    /**
     * Create a v1.5 GIF post on the viewer's own wall.
     *
     * Caption is OPTIONAL (photo-only and GIF-only posts are real
     * social use cases — "this gif says it all"). When present the
     * caption rides the same 500-char status cap.
     *
     * Storage path:
     *   1. PeepSoGifWriter::createSelfGifPost validates the URL
     *      (must contain `giphy.com` — matches PeepSo's own check),
     *      sets the $_POST keys PeepSo's giphy hook chain expects,
     *      calls `PeepSoActivity::add_post(...)`. PeepSo's
     *      `PeepSoGiphy::after_add_post` saves the URL to post_meta
     *      `peepso_giphy` on the wp_post. The activity row keeps
     *      `act_module_id = 1` (status) — GIF posts are
     *      discriminated post-hoc by the post_meta in
     *      FeedRankingService::hydrateBodies.
     *   2. We resolve the (post_id, act_id) tuple from the writer.
     *   3. Fire `bcc_post_created` so existing §A3 subscribers light
     *      up uniformly across status / photo / GIF paths.
     *
     * Burst seatbelt mirrors createStatus / createPhotoPost.
     *
     * @return array{
     *   ok: true,
     *   feed_id: string,
     *   post_id: int,
     *   act_id: int
     * }|array{error: string, message: string, data?: array<string, mixed>}
     */
    public function createGifPost(
        int $authorId,
        string $url,
        string $caption,
        int $groupId = 0,
        string $visibility = self::VISIBILITY_DEFAULT,
        string $hallFeed = self::HALL_FEED_MAIN
    ): array {
        if ($authorId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        // §M suspension-gate parity — same gate as createStatus (a
        // GIF post is the same write surface through another door).
        $suspensionError = self::suspensionGateError($authorId);
        if ($suspensionError !== null) {
            return $suspensionError;
        }

        // Defense in depth — clamp to the allowed set (see createStatus).
        $visibility = self::normalizeVisibility($visibility);
        $hallFeed   = self::normalizeHallFeed($hallFeed);

        // §21.3 — same channel-shape check as createStatus.
        if ($groupId <= 0) {
            $channelError = self::rankedChannelError($hallFeed, false);
            if ($channelError !== null) {
                return $channelError;
            }
        }

        // Group-wall validation runs BEFORE caption / throttle / URL
        // gates — same ordering as createStatus / createPhotoPost.
        if ($groupId > 0) {
            $gateError = self::gateGroupPost($authorId, $groupId, $visibility, $hallFeed);
            if ($gateError !== null) {
                return $gateError;
            }
        }

        $captionTrimmed = trim($caption);
        if (mb_strlen($captionTrimmed) > self::GIF_CAPTION_MAX_LENGTH) {
            return [
                'error'   => 'bcc_invalid_request',
                'message' => sprintf(
                    'Captions cap at %d characters.',
                    self::GIF_CAPTION_MAX_LENGTH
                ),
            ];
        }

        // Burst seatbelt — same constants as status / photo. Honest
        // about social-usage frequency; GIF posts shouldn't exceed
        // status posts in burst frequency. NOT a primary defense;
        // fires-in-logs is the §K1 signal.
        $burstKey = "gif_post:{$authorId}:burst";
        if (!Throttle::allow(
            $burstKey,
            BCC_TRUST_RATE_LIMIT_STATUS_POST,
            BCC_TRUST_RATE_WINDOW_STATUS_POST
        )) {
            Logger::info('[PostsService] gif burst seatbelt fired', [
                'user_id' => $authorId,
                'limit'   => BCC_TRUST_RATE_LIMIT_STATUS_POST,
                'window'  => BCC_TRUST_RATE_WINDOW_STATUS_POST,
            ]);
            return [
                'error'   => 'bcc_rate_limited',
                'message' => 'Too fast. Wait a moment before posting again.',
            ];
        }

        // §3.3.12 — same write-time validation as status / photo.
        $mentionError = self::validateMentions($authorId, $captionTrimmed);
        if ($mentionError !== null) {
            return $mentionError;
        }

        $result = PeepSoGifWriter::createSelfGifPost($authorId, $url, $captionTrimmed, $groupId, $visibility);
        if ($result['ok'] === false) {
            return self::mapGifWriterError($result['reason']);
        }

        $postId = $result['post_id'];
        $actId  = $result['act_id'];

        // §21.3 — ranked-channel marker (gate already passed).
        self::stampRankedFeed($postId, $hallFeed);

        // §A3 event bus — uniform with status / photo. Subscribers
        // attach independently.
        do_action('bcc_post_created', $authorId, $postId, $actId);

        return [
            'ok'      => true,
            'feed_id' => 'feed_' . $actId,
            'post_id' => $postId,
            'act_id'  => $actId,
        ];
    }

    /**
     * Map PeepSoStatusWriter's reason codes to the BCC error envelope.
     *
     * @return array{error: string, message: string}
     */
    private static function mapWriterError(string $reason): array
    {
        return match ($reason) {
            'unavailable'   => ['error' => 'bcc_unavailable',     'message' => 'Status service is offline. Try again shortly.'],
            'forbidden'     => ['error' => 'bcc_forbidden',       'message' => 'You do not have permission to post.'],
            'empty_content' => ['error' => 'bcc_invalid_request', 'message' => 'Status content is required.'],
            'persist_failed'=> ['error' => 'bcc_unavailable',     'message' => 'Could not save your post. Try again.'],
            default         => ['error' => 'bcc_unavailable',     'message' => 'Could not save your post.'],
        };
    }

    /**
     * Map PeepSoPhotoWriter's reason codes to the BCC error envelope.
     * Distinct from mapWriterError because the photo path has its own
     * failure modes (file validation, mime, size cap) that don't exist
     * on the status path.
     *
     * @return array{error: string, message: string}
     */
    private static function mapPhotoWriterError(string $reason): array
    {
        return match ($reason) {
            'unavailable'      => ['error' => 'bcc_unavailable',     'message' => 'Photo service is offline. Try again shortly.'],
            'forbidden'        => ['error' => 'bcc_forbidden',       'message' => 'You do not have permission to post.'],
            'upload_failed'    => ['error' => 'bcc_invalid_request', 'message' => 'Photo upload failed. Try again.'],
            'invalid_upload'   => ['error' => 'bcc_invalid_request', 'message' => 'Invalid photo upload.'],
            'too_large'        => ['error' => 'bcc_invalid_request', 'message' => 'Photo is too large. 5 MB max.'],
            'unsupported_mime' => ['error' => 'bcc_invalid_request', 'message' => 'Photo must be JPEG, PNG, WebP, or GIF.'],
            'tmp_unavailable'  => ['error' => 'bcc_unavailable',     'message' => 'Photo storage is unavailable. Try again shortly.'],
            'persist_failed'   => ['error' => 'bcc_unavailable',     'message' => 'Could not save your photo. Try again.'],
            default            => ['error' => 'bcc_unavailable',     'message' => 'Could not save your photo.'],
        };
    }

    /**
     * Map PeepSoGifWriter's reason codes to the BCC error envelope.
     * Distinct from mapWriterError / mapPhotoWriterError because the
     * GIF path has only one validation failure mode (URL must contain
     * giphy.com) — no file handling, no mime check, no size cap.
     *
     * @return array{error: string, message: string}
     */
    private static function mapGifWriterError(string $reason): array
    {
        return match ($reason) {
            'unavailable'    => ['error' => 'bcc_unavailable',     'message' => 'GIF service is offline. Try again shortly.'],
            'forbidden'      => ['error' => 'bcc_forbidden',       'message' => 'You do not have permission to post.'],
            'invalid_url'    => ['error' => 'bcc_invalid_request', 'message' => 'GIF URL must come from Giphy.'],
            'persist_failed' => ['error' => 'bcc_unavailable',     'message' => 'Could not save your GIF. Try again.'],
            default          => ['error' => 'bcc_unavailable',     'message' => 'Could not save your GIF.'],
        };
    }

    /**
     * §3.3.12 — write-time mention validation.
     *
     * Strict-reject any post body whose @-mention tokens reference
     * banned/blocked/hidden/private users (`bcc_invalid_mention_target`)
     * or exceed the per-post cap (`bcc_too_many_mentions`).
     *
     * Privacy posture: failure error payloads echo the offending
     * `user_id` but DO NOT leak the failure reason (blocked vs hidden
     * vs banned vs private). The frontend surfaces a generic "could
     * not mention this user" message.
     *
     * Returns `null` when the body passes; an error envelope when
     * it doesn't (so the caller can `return $err` directly).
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

        // Per-post cap. PeepSo's notification dispatcher fans out one
        // notification per mentioned id — uncapped fanout is a known
        // mention-bombing vector. The cap fires before policy filtering
        // so a malicious caller can't probe the policy by stuffing a
        // body with hundreds of fake ids and observing which surface
        // in the rejection.
        if (count($candidateIds) > self::MENTIONS_PER_POST_MAX) {
            return [
                'error'   => 'bcc_too_many_mentions',
                'message' => sprintf(
                    'You can mention up to %d people per post.',
                    self::MENTIONS_PER_POST_MAX
                ),
                'data' => ['max' => self::MENTIONS_PER_POST_MAX],
            ];
        }

        $allowed = MentionPolicy::filterMentionable($authorId, $candidateIds);
        $allowedSet = array_fill_keys($allowed, true);
        foreach ($candidateIds as $cid) {
            if (!isset($allowedSet[$cid])) {
                // Strict reject. Single offender per error response —
                // we don't dump the full disallowed list because that
                // would leak the policy outcome for every id at once.
                return [
                    'error'   => 'bcc_invalid_mention_target',
                    'message' => 'Could not mention that user.',
                    'data' => ['user_id' => $cid],
                ];
            }
        }
        return null;
    }

    /**
     * Attach a DRAFT blog to the group it parked, at the moment it is
     * published — the single point where the group notification fires.
     *
     * Idempotent: it re-gates the author, no-ops when `peepso_group_id`
     * is already set, and clears the sidecar either way, so an
     * unpublish/republish cycle cannot notify the group twice. On a gate
     * failure it does NOT attach and KEEPS the sidecar, so the intent
     * stays recoverable; the authoritative refusal lives in updateBlog,
     * which can keep the post a draft and answer the caller. An attach that
     * could not write the group keys reverts the same way, and updateBlog
     * reads the post back so it does not report it as published.
     */
    public static function attachParkedBlogGroup(int $postId, int $authorId): string
    {
        // Re-entrancy guard. The refusal path below calls wp_update_post to
        // put the post back to draft, which fires transition_post_status
        // again and lands back here. Without this the two would ping-pong.
        if (isset(self::$revertingParkedBlog[$postId])) {
            return self::PARKED_NOOP;
        }

        if ($postId <= 0 || $authorId <= 0) {
            return self::PARKED_NOOP;
        }

        $parked = (int) get_post_meta($postId, self::BLOG_PENDING_GROUP_META, true);
        if ($parked <= 0) {
            return self::PARKED_NOOP;
        }

        // Already attached ⇒ this is a re-publish of something that was
        // published before (publish → draft → publish, or a stale sidecar
        // left behind). The notification already went out, and
        // `peepso_groups_new_post` must fire exactly once per post, so
        // clear the sidecar and do nothing else. Without this guard an
        // unpublish/republish cycle would notify the group every time.
        //
        // F-520: read through PostGroupFactsRepository, never
        // get_post_meta(). A read that cannot be trusted can say neither
        // "attached" (skip, and maybe leave a members-only post published
        // with no group) nor "not attached" (attach, and maybe notify the
        // group twice), so it takes the refusal path below: back to draft,
        // sidecar kept, nothing notified.
        $groupFacts = PostGroupFactsRepository::forPost($postId);
        if ($groupFacts === null) {
            Logger::warning('[PostsService] parked blog group could not be read at publish; reverting to draft', [
                'post_id'  => $postId,
                'user_id'  => $authorId,
                'group_id' => $parked,
            ]);

            return self::revertParkedPublish($postId);
        }
        $alreadyAttached = (int) $groupFacts['group_raw'];
        if ($alreadyAttached > 0) {
            delete_post_meta($postId, self::BLOG_PENDING_GROUP_META);
            delete_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META);
            return self::PARKED_NOOP;
        }

        $visibility = self::normalizeVisibility(
            (string) get_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, true)
        );

        // Re-gate at publish time: the author may have left the group, been
        // removed, or lost the public_all permission since the draft was
        // written. updateBlog refuses earlier and more usefully for the REST
        // route; this is the ONLY gate for any other route into a
        // draft→publish transition (wp-admin, wp-cli, another plugin).
        //
        // ⚠⚠ ON REFUSAL THE POST GOES BACK TO DRAFT. It must not stay
        // published.
        //
        // An earlier version only logged and returned, and the comment here
        // argued that was the conservative choice: "the post stays on the
        // author's own wall rather than entering a group they may no longer
        // post to". That reasoning is BACKWARDS. A hook runs after the
        // transition has already happened, so declining to attach leaves the
        // post PUBLISHED WITH NO GROUP MARKER — and a members_only group
        // blog with no group marker is a public wall post. The content was
        // written for a restricted audience; publishing it to everyone is
        // the leak, not withholding it from the group.
        //
        // The sidecar is KEPT, so the author's intent survives and they can
        // fix their membership and publish again. A draft is on no surface:
        // every one that shows posts asks for a published one, whether or
        // not the article has an activity row.
        $gateError = self::gateGroupPost($authorId, $parked, $visibility, self::HALL_FEED_MAIN);
        if ($gateError !== null) {
            Logger::warning('[PostsService] parked blog group refused at publish; reverting to draft', [
                'post_id'  => $postId,
                'user_id'  => $authorId,
                'group_id' => $parked,
                'reason'   => $gateError['error'],
            ]);

            return self::revertParkedPublish($postId);
        }

        // The single attach: stamps `peepso_group_id` + `_bcc_post_visibility`
        // and fires `peepso_groups_new_post` once. An attach that could not
        // write the group keys takes the refusal path: back to draft, sidecar
        // kept.
        if (self::attachOrRevertToDraft($postId, $authorId, $parked, $visibility) === self::PARKED_REVERTED) {
            return self::PARKED_REVERTED;
        }

        delete_post_meta($postId, self::BLOG_PENDING_GROUP_META);
        delete_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META);

        return self::PARKED_ATTACHED;
    }

    /**
     * Attach a blog that has just become published to its group, or, when
     * the attach could not write the group keys, put it back to draft with
     * the target parked.
     *
     * bcc-core's attachToGroup() answers false when one of the post's group
     * keys could not be written. That key may be `peepso_group_id` itself,
     * and a group blog is published only together with its group keys, so
     * the post goes back to draft: the same rule, and the same revert, as a
     * refused gate in {@see attachParkedBlogGroup()}. The target is
     * written to the sidecar (again, on the parked path), so the next
     * publish attaches and re-gates.
     *
     * ⚠ `=== false`, never `!`. A bcc-core release from before attachToGroup
     * returned bool answers null here, and `!null` would revert EVERY group
     * blog. Against such a core this keeps the previous behaviour.
     *
     * @return string self::PARKED_ATTACHED or self::PARKED_REVERTED
     */
    private static function attachOrRevertToDraft(int $postId, int $authorId, int $groupId, string $visibility): string
    {
        if (PeepSoStatusWriter::attachToGroup($postId, $groupId, $visibility) === false) {
            Logger::warning('[PostsService] blog group attach could not write the group keys; reverting to draft', [
                'post_id'  => $postId,
                'user_id'  => $authorId,
                'group_id' => $groupId,
            ]);

            update_post_meta($postId, self::BLOG_PENDING_GROUP_META, (string) $groupId);
            update_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, $visibility);

            return self::revertParkedPublish($postId);
        }

        return self::PARKED_ATTACHED;
    }

    /**
     * Whether a group blog whose attach failed really is what its creator is
     * about to be told: a draft, with its group target parked.
     *
     * Read back, because the revert and the parking are writes that can fail
     * the way the attach did. The target is read through bcc-core's trusted
     * read, so a read that cannot be trusted confirms nothing.
     */
    private static function readsAsParkedDraft(int $postId, int $groupId): bool
    {
        $post = get_post($postId);
        if (!$post instanceof \WP_Post || $post->post_status !== 'draft') {
            return false;
        }

        $read = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown([$postId], [self::BLOG_PENDING_GROUP_META]);
        if ($read === null) {
            return false;
        }

        return in_array((string) $groupId, $read[$postId][self::BLOG_PENDING_GROUP_META] ?? [], true);
    }

    /**
     * Put a just-published group blog back to draft, keeping its sidecar
     * so the author's intent survives. The one refusal path of
     * {@see attachParkedBlogGroup()}: a gate refusal, a group read that
     * cannot be trusted, or an attach that could not write the group keys
     * (which createBlog shares, through {@see attachOrRevertToDraft()}).
     */
    private static function revertParkedPublish(int $postId): string
    {
        // Re-entrancy: wp_update_post fires transition_post_status
        // again and re-enters attachParkedBlogGroup(). The guard at its top
        // returns immediately while this flag is set, so the revert cannot
        // recurse. Cleared in a `finally` so an exception inside
        // wp_update_post cannot wedge the flag ON and silently disable
        // the gate for the rest of the request.
        self::$revertingParkedBlog[$postId] = true;
        try {
            // F-361 — pinned INSIDE the reverting flag, so the flag's
            // try/finally still owns the gate and the pin owns only the
            // write. Reached during a member's request, so the request
            // is theirs.
            $reverted = PeepSoAddPostGuard::pinOnly(
                [],
                static fn () => wp_update_post([
                    'ID'          => $postId,
                    'post_status' => 'draft',
                ], true)
            );
            // A revert that did not happen leaves the post published with no
            // group marker: readable outside its group. It is logged, then
            // handed to bcc-core's bounded repair, which puts it back to
            // draft (F-615 follow-up, owner decision 2026-12-02: keep the
            // author's work).
            //
            // ⚠ Called INSIDE the reverting flag, so the repair's own draft
            // write cannot re-enter attachParkedBlogGroup().
            //
            // ⚠ The repair's draft target ships in bcc-core #205. On an older
            // core the method does not exist; then the post is only logged,
            // as before, and the log line says so.
            if (is_wp_error($reverted) || (int) $reverted <= 0) {
                // @phpstan-ignore function.alreadyNarrowedType (an older bcc-core may be deployed alongside)
                $repairable = method_exists(OrphanedPostRepair::class, 'afterFailedRevert');
                Logger::error('[PostsService] could not put a group blog back to draft', [
                    'post_id' => $postId,
                    'error'   => is_wp_error($reverted) ? $reverted->get_error_message() : 'wp_update_post returned non-positive id',
                    'repair'  => $repairable ? 'handed to bcc-core' : 'unavailable on this bcc-core',
                ]);
                if ($repairable) {
                    // Never throws: it runs where a write has already failed.
                    OrphanedPostRepair::afterFailedRevert($postId);
                }
            }
        } finally {
            unset(self::$revertingParkedBlog[$postId]);
        }

        return self::PARKED_REVERTED;
    }

    /**
     * Re-run the group gate for a parked draft, WITHOUT attaching.
     *
     * updateBlog calls this before flipping a draft to publish, so a
     * refusal can keep the post a draft and return the error to the
     * caller — a transition hook cannot do either.
     *
     * @return array{error: string, message: string, data?: array<string, mixed>}|null
     */
    public static function gateParkedBlogGroup(int $postId, int $authorId): ?array
    {
        $parked = (int) get_post_meta($postId, self::BLOG_PENDING_GROUP_META, true);
        if ($parked <= 0) {
            return null;
        }
        $visibility = self::normalizeVisibility(
            (string) get_post_meta($postId, self::BLOG_PENDING_VISIBILITY_META, true)
        );

        return self::gateGroupPost($authorId, $parked, $visibility, self::HALL_FEED_MAIN);
    }

    /**
     * Group-wall write gate.
     *
     * Two-step check that mirrors the §4.7.5 / §4.7.6 read-side
     * defense-in-depth pattern:
     *
     *   1. {@see GroupsService::resolveGroupAccess} returns null when
     *      the group does not exist OR the viewer is anonymous OR the
     *      group is `secret` privacy and the viewer is not a member.
     *      All three failures collapse to 404 — the error message is
     *      identical so a probe can't distinguish "no such group" from
     *      "secret group, not in." This matches §4.7.5's posture.
     *
     *   2. With access resolved we then require active membership
     *      (READ_ALLOWED_STATUSES — same set the comment-count gate
     *      and FeedRankingService::hydrateGroupContexts use). A non-
     *      member of an open / closed group sees 403 with a filterable
     *      "Join the group to post here." message.
     *
     * The 403 message can be customised per-deployment via the
     * `bcc_group_post_membership_required` filter — the contract pin
     * is the error code (`bcc_permission_denied`); the human-facing
     * copy is filterable so V2 group-creator overrides ("Only
     * approved members can post in #foo") slot in without contract
     * churn.
     *
     * Returns null when the gate passes; an error envelope when it
     * doesn't (so the caller can `return $err` directly).
     *
     * `$visibility` is the already-normalized per-post visibility. When it
     * is `public_all` the author must additionally be authorized to
     * syndicate to the global feed — a rank-and-file member of a
     * closed/secret group is REJECTED (not silently down-clamped) so the
     * boundary is unambiguous and a direct REST call cannot bypass it.
     * See GroupsService::canUsePublicAll / {@see PublicAllPolicy}.
     *
     * `$hallFeed` is the already-normalized §21.3 feed-channel selector.
     * When it is `ranked` the target must be a Hall AND the author must
     * pass the post_ranked_hall_feed capability (Journeyman+ AND
     * Neutral+ AND not suspended AND not in recovery — the resolver is
     * authoritative). Membership was already required above, so the
     * full §21.3 predicate (member AND ranked-capable) holds here.
     *
     * @return array{error: string, message: string, data?: array<string, mixed>}|null
     */
    private static function gateGroupPost(
        int $authorId,
        int $groupId,
        string $visibility,
        string $hallFeed = self::HALL_FEED_MAIN
    ): ?array {
        $groupsService = Plugin::instance()->groupsService();

        $access = $groupsService->resolveGroupAccess($authorId, $groupId);
        if ($access === null) {
            // Group does not exist OR is secret-and-viewer-not-a-member.
            // Single error message — defense-in-depth, no existence leak.
            return [
                'error'   => 'bcc_not_found',
                'message' => 'Group not found.',
            ];
        }

        if ($access['isMember'] !== true) {
            $message = (string) apply_filters(
                'bcc_group_post_membership_required',
                'Join the group to post here.',
                $authorId,
                $groupId
            );
            return [
                'error'   => 'bcc_permission_denied',
                'message' => $message,
            ];
        }

        // Active membership admits `member_readonly` (a muted member may READ
        // the group), but read-only means "read but not contribute" — gate
        // authoring on the posting-capable set. (Free: the membership status
        // was just memoized by resolveGroupAccess above.)
        if (!$groupsService->viewerCanAuthorInGroup($authorId, $groupId)) {
            $message = (string) apply_filters(
                'bcc_group_post_readonly',
                'Your access to this group is read-only.',
                $authorId,
                $groupId
            );
            return [
                'error'   => 'bcc_permission_denied',
                'message' => $message,
            ];
        }

        // public_all syndicates to everyone — gate WHO may choose it.
        if ($visibility === self::VISIBILITY_PUBLIC_ALL
            && !$groupsService->canUsePublicAll($authorId, $groupId)
        ) {
            $message = (string) apply_filters(
                'bcc_group_public_all_denied',
                'You do not have permission to post this publicly in this group.',
                $authorId,
                $groupId
            );
            return [
                'error'   => 'bcc_permission_denied',
                'message' => $message,
            ];
        }

        // §21.3 ranked-channel gate — runs AFTER membership (a Hall
        // member below Journeyman gets the honest capability denial,
        // not a shape error; a non-member never reaches this branch).
        if ($hallFeed === self::HALL_FEED_RANKED) {
            $ctx    = Plugin::instance()->groupContextResolver()->forGroup($groupId);
            $isHall = $ctx !== null && $ctx->type === GroupType::Hall;

            $channelError = self::rankedChannelError($hallFeed, $isHall);
            if ($channelError !== null) {
                return $channelError;
            }

            $decision = Plugin::instance()
                ->capabilityResolver()
                ->can($authorId, 'post_ranked_hall_feed');
            if ($decision->reason === 'unavailable') {
                // F-469: the author's standing could not be read. Retryable.
                return [
                    'error'   => 'bcc_unavailable',
                    'message' => 'Post could not be saved. Try again.',
                ];
            }
            if (!$decision->isAllowed()) {
                return [
                    'error'   => 'bcc_forbidden',
                    'message' => self::rankedDenyMessage($decision->reason),
                    'data'    => ['reason' => $decision->reason],
                ];
            }
        }

        return null;
    }

    /**
     * Stamp the §21.3 ranked-channel marker on a just-written post.
     * No-op for main-channel posts (absent meta ⇒ main — the read side
     * anti-joins on the key, so we never write a 'main' marker row).
     */
    private static function stampRankedFeed(int $postId, string $hallFeed): void
    {
        if ($postId > 0 && $hallFeed === self::HALL_FEED_RANKED) {
            update_post_meta($postId, self::META_RANKED_FEED, '1');
        }
    }

    /**
     * Only a fresh operator decision lets a post name a validator page. Every
     * denial returns this one body: the private reason stays in the authority,
     * so a refusal cannot tell a caller whether the page is unclaimed, held by
     * someone else, or contested.
     *
     * @return array{error: string, message: string, data: array<string, mixed>}|null
     */
    private static function gatePagePost(int $authorId, int $pageId): ?array
    {
        $decision = ValidatorPageOperatorAuthority::decide($pageId, $authorId);
        if ($decision['decision'] === ValidatorPageOperatorAuthority::DECISION_OPERATOR) {
            return null;
        }

        return [
            'error'   => 'bcc_forbidden',
            'message' => 'Only the verified operator of this validator page can post for it.',
            'data'    => ['reason_code' => ValidatorPageOperatorAuthority::publicReason($decision)],
        ];
    }

    /**
     * Stamp the page marker on a just-written post. If the write fails the post
     * still exists as a plain wall post and cannot be un-published from here,
     * so the failure is logged for the operator of the site to see.
     */
    private static function stampPageTarget(int $postId, int $pageId): void
    {
        $stamped = update_post_meta($postId, PeepSoActivityRepository::PAGE_TARGET_META, (string) $pageId);
        if ($stamped === false) {
            Logger::error('[PostsService] page marker write failed', [
                'post_id' => $postId,
                'page_id' => $pageId,
            ]);
        }
    }
}
