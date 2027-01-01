<?php
/**
 * Vote Eligibility Checker
 *
 * Gate stage of the vote pipeline. Performs every read-only check that must
 * pass before a vote is written. Throws VoteEligibilityException on any
 * rejection so the caller never reaches the write stage.
 *
 * Responsibilities:
 *  - Authentication guard
 *  - Vote-type validation
 *  - Page existence check (a secret page the voter may not see counts as
 *    missing)
 *  - Self-vote prevention
 *  - Downvote reputation gate (trusted/elite only)
 *  - Activity gate (email-verified + at least one content action)
 *  - Duplicate vote check
 *  - No new downvote after an accepted dispute (page-specific, always live)
 *  - Enough points earned on BCC for a downvote (VotingPoints, always live)
 *  - Rate limiting
 *
 * Caching:
 *  - User-level checks (downvote gate + activity gate) are cached in
 *    the WordPress object cache for 120 seconds per user.
 *  - Page-specific checks (self-vote, duplicate) always run live.
 *  - Counters ALWAYS run live, never from the cache: the daily downvote
 *    cap and the general vote rate limit. A cached "eligible" verdict
 *    must never skip a counter (F-152: it did, for 120s at a time).
 *  - Entries expire after CACHE_TTL; the only explicit invalidation is
 *    invalidateForUser(), called by the daily cron.
 *  - Any cache read/write failure falls back silently to live checks.
 *
 * No database writes to vote tables. Returns the existing vote row (or null)
 * so later pipeline stages can read it without a second query.
 *
 * @package BCC\Trust\Core\Services\Vote
 * @version 1.1.0
 */

namespace BCC\Trust\Core\Services\Vote;

use BCC\Trust\Core\DTO\VoteEligibilityCacheEntry;
use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\VotingPoints;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\Permission;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

class VoteEligibilityChecker {

    private const DOWNVOTE_TIERS = ['trusted', 'elite'];

    /** Downvotes allowed per voter per 24h (anti-vote-bombing). */
    public const DOWNVOTE_DAILY_CAP = 3;

    /** Cache TTL in seconds. */
    private const CACHE_TTL = 120;

    /**
     * One-time cache for the PeepSo pages table existence check.
     */
    public function __construct(
        private readonly VoteRepository       $voteRepo,
        private readonly ReputationRepository $reputationRepo,
        private readonly UserInfoRepository   $userInfoRepo,
        private readonly VotingPoints         $votingPoints,
    ) {}

    /**
     * Run all eligibility checks in order.
     *
     * @param  int       $voterId   Current user ID (0 = not logged in).
     * @param  int       $pageId    Target page.
     * @param  int       $voteType  1 = upvote, -1 = downvote.
     * @return object|null          Existing vote row, or null if first-time voter.
     *
     * @throws VoteEligibilityException  On any failed check.
     */
    public function check(int $voterId, int $pageId, int $voteType): ?object {
        // --- Fast checks: no DB needed ---
        $this->assertAuthenticated($voterId);
        $this->assertValidVoteType($voteType);

        // --- Page checks: always live (page-specific) ---
        $this->assertPageExists($pageId, $voterId);
        $this->assertNotSelfVote($voterId, $pageId);
        $this->assertNotRetaliatoryDownvote($voterId, $pageId, $voteType);

        return $this->assertVoterGates($voterId, $pageId, $voteType);
    }

    /**
     * Voter-level gates, in order: cached user-level eligibility, then the
     * live duplicate check and the live counters.
     *
     * The counters (daily downvote cap, general vote rate limit) run on
     * EVERY call, after the duplicate check so an idempotent retry does not
     * burn budget. They must never sit behind the eligibility cache: F-152
     * — the 3-per-day downvote cap lived inside the cache-miss branch, so
     * a cached "eligible" verdict skipped it for the 120s TTL and the cap
     * could be blown through in one burst.
     *
     * @return object|null Existing vote row, or null for a first-time vote.
     * @throws VoteEligibilityException
     */
    private function assertVoterGates(int $voterId, int $pageId, int $voteType): ?object {
        // --- User-level checks: served from cache when available ---
        $this->assertUserLevelEligibility($voterId, $voteType);

        // Before the duplicate check and every counter: a refusal here must
        // not use up a downvote.
        self::assertNoDisputeAgainst($voterId, $pageId, $voteType, false);

        // --- Vote-specific checks: always live (depend on current vote state) ---
        $existing = $this->voteRepo->get($voterId, $pageId);
        $this->assertNotDuplicate($existing, $voteType);

        // --- Counters: always live, never cached ---
        if ($voteType === -1) {
            // Before the cap: this refusal must not use up a downvote.
            $this->assertEnoughPoints($voterId);
            $this->enforceDownvoteCap();
        }
        $this->enforceRateLimit();

        return $existing;
    }

    /**
     * What disputes about the member's own review of this page stop:
     *   - after one that staff accepted, a new downvote, for good;
     *   - after deleting a disputed review, every review, for a while;
     *   - while one is open, every change, whatever the grade.
     *
     * Asked for an early answer, and by VoteWriter inside the vote's
     * transaction ($lock = true), before and after it locks the vote row.
     * The last one decides. A read that did not run throws past all of them,
     * and the member is told to try again.
     *
     * @return array{accepted: bool, members_only: bool, open: bool, next_review_at: string|null} what was read
     * @throws VoteEligibilityException
     * @throws RepositoryReadFailure
     */
    public static function assertNoDisputeAgainst(int $voterId, int $pageId, int $voteType, bool $lock): array {
        $about   = DisputeRepository::aboutReviewOf($voterId, $pageId, $lock);
        $refusal = self::disputeRefusal($about, $voteType);
        if ($refusal !== null) {
            throw $refusal;
        }

        return $about;
    }

    /** @param array{accepted: bool, members_only: bool, open: bool, next_review_at: string|null} $about */
    private static function disputeRefusal(array $about, int $voteType): ?VoteEligibilityException {
        return match (true) {
            $voteType === -1 && $about['accepted'] => VoteEligibilityException::downvoteAfterDispute(),
            $about['next_review_at'] !== null      => VoteEligibilityException::reviewWait((int) strtotime($about['next_review_at'] . ' UTC')),
            $about['open']                         => VoteEligibilityException::reviewDisputed(),
            default                                => null,
        };
    }

    /**
     * For the page's card: is the member's own review disputed, and what
     * would refuse a review of any grade now? Null when it could not be read.
     *
     * @return array{disputed: bool, refusal: VoteEligibilityException|null}|null
     */
    public function ownReviewState(int $voterId, int $pageId): ?array {
        try {
            $about = DisputeRepository::aboutReviewOf($voterId, $pageId, false);
        } catch (RepositoryReadFailure) {
            return null; // Logged by the read.
        }

        return ['disputed' => $about['open'], 'refusal' => self::disputeRefusal($about, 1)];
    }

    /**
     * A downvote needs points earned on BCC. Asked live on every downvote:
     * the 120 s cache keeps only a shortened text, so the reason and the
     * numbers would be lost on a second try, and a changed minimum would
     * arrive late.
     *
     * @return VotingPointsDTO|null null in test mode, where nobody asks
     * @throws VoteEligibilityException
     * @throws RepositoryReadFailure
     */
    private function assertEnoughPoints(int $voterId): ?VotingPointsDTO {
        // Parity with the other user-level gates: only test mode bypasses.
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return null;
        }

        $points = $this->votingPoints->forMember($voterId);
        if (!$points->enough) {
            throw VoteEligibilityException::pointsRequired($points);
        }
        return $points;
    }

    /**
     * What a downvote on this page would be told, without trying it: the
     * same guards as check(), but no counter is used and nothing is cached.
     *
     * Only the rules a downvote has on top of any review. The caller asks
     * `can_review` first. The daily limit is not part of the answer.
     *
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null}
     */
    public function downvotePermission(int $voterId, int $pageId): array {
        $points = null;
        try {
            if (!defined('BCC_TRUST_TEST_MODE') || !\BCC_TRUST_TEST_MODE) {
                $this->assertDownvoteEligibility($voterId);
            }
            self::assertNoDisputeAgainst($voterId, $pageId, -1, false);
            $points = $this->assertEnoughPoints($voterId);
            $entry  = Permission::allow();
        } catch (VoteEligibilityException $refusal) {
            $points = $refusal->points;
            $entry  = Permission::deny($refusal->reason() ?? 'not_allowed', $refusal->getMessage());
        } catch (RepositoryReadFailure) {
            $entry = Permission::deny('unavailable', 'Your standing could not be checked right now. Please try again.');
        }

        return VotingPointsDTO::onEntry($entry, $points);
    }

    // -------------------------------------------------------------------------
    // User-level eligibility — cached in WordPress object cache
    // -------------------------------------------------------------------------

    /**
     * Run user-level checks (downvote gate + activity gate), consulting the
     * DB cache first. Falls back to live checks if the cache is unavailable.
     *
     * The cache is keyed by (user_id, vote_type) so that upvote and downvote
     * eligibility are evaluated and cached independently. Page-specific checks
     * always run live.
     *
     * @throws VoteEligibilityException
     */
    private function assertUserLevelEligibility(int $voterId, int $voteType): void {
        // Only BCC_TRUST_TEST_MODE bypasses user-level gates. Role-based
        // exemptions were removed: an admin account on a production site
        // could otherwise vote/downvote with zero verification, activity,
        // tier or rate-limit gating — a trivial abuse path if the admin
        // account is ever compromised or used casually.
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return;
        }

        $cached = $this->readCache($voterId, $voteType);

        if ($cached !== null) {
            // Cache hit: honour the stored result without any repository queries.
            if (!$cached->is_eligible) {
                $reason = ($cached->reason !== null && $cached->reason !== '')
                    ? $cached->reason
                    : 'Voting not permitted for this account.';
                throw new VoteEligibilityException($reason);
            }
            // Eligible — skip live checks entirely.
            return;
        }

        // Cache miss: run live checks and store the outcome.
        $reason = null;
        try {
            if ($voteType === -1) {
                $this->assertDownvoteEligibility($voterId);
            }
            $this->assertActivityGate($voterId);
            $eligible = true;
        } catch (VoteEligibilityException $e) {
            $eligible = false;
            $reason   = $e->getMessage();
        }

        $this->writeCache($voterId, $voteType, $eligible, $reason);

        if (!$eligible) {
            throw new VoteEligibilityException($reason);
        }
    }

    // -------------------------------------------------------------------------
    // Cache read / write / invalidation
    // -------------------------------------------------------------------------

    /** Object cache group for eligibility results. */
    private const CACHE_GROUP = 'bcc_trust';

    /**
     * Read a cached eligibility result for this user + vote type.
     *
     * Returns the cached DTO on hit, null on miss OR on any shape mismatch
     * (treated as a cache miss so the live checks re-populate). Zero DB
     * queries — served entirely from the WordPress object cache.
     */
    private function readCache(int $voterId, int $voteType): ?VoteEligibilityCacheEntry {
        $key    = "eligibility_{$voterId}_{$voteType}";
        $cached = wp_cache_get($key, self::CACHE_GROUP);

        if ($cached instanceof VoteEligibilityCacheEntry) {
            return $cached;
        }
        return null;
    }

    /**
     * Write an eligibility result to the WordPress object cache.
     *
     * TTL is 120 seconds (CACHE_TTL). Replaces the previous DB-backed
     * bcc_trust_eligibility table — no INSERT/DELETE queries, no row
     * accumulation, no expired-row cleanup cron needed.
     */
    private function writeCache(int $voterId, int $voteType, bool $eligible, ?string $reason): void {
        $key       = "eligibility_{$voterId}_{$voteType}";
        $truncated = ($reason !== null && $reason !== '') ? substr($reason, 0, 100) : null;
        $entry     = new VoteEligibilityCacheEntry(
            is_eligible: $eligible,
            reason:      $truncated,
        );

        wp_cache_set($key, $entry, self::CACHE_GROUP, self::CACHE_TTL);
    }

    /**
     * Invalidate cached eligibility for a user (both vote types).
     *
     * Called from the daily cron (CronService). Vote casts do NOT call it —
     * which is why no counter may be evaluated inside the cached branch.
     */
    public static function invalidateForUser(int $userId): void {
        wp_cache_delete("eligibility_{$userId}_1", self::CACHE_GROUP);
        wp_cache_delete("eligibility_{$userId}_-1", self::CACHE_GROUP);
    }

    // -------------------------------------------------------------------------
    // Individual guard methods — each tests exactly one condition
    // -------------------------------------------------------------------------

    private function assertAuthenticated(int $voterId): void {
        if ($voterId <= 0) {
            throw new VoteEligibilityException('User not authenticated');
        }

        // Rank Phase 5 final policy (§5.3 / §16.2): New Members — no
        // rank_state row — cannot cast reputation-bearing votes.
        // Apprentice or higher suffices; Journeyman is never required.
        if (\BCC\Trust\Core\Plugin::instance()->rankStateRepository()->getForUser($voterId) === null) {
            throw new VoteEligibilityException(
                'Become an Apprentice to cast reputation-bearing votes.'
            );
        }
    }

    private function assertValidVoteType(int $voteType): void {
        if (!in_array($voteType, [-1, 1], true)) {
            throw new VoteEligibilityException('Invalid vote type');
        }
    }

    /**
     * The page exists, and the voter may see it.
     *
     * A SECRET page the voter may not see (PageAccess: its author, then
     * admins, then bcc-core's membership rule) gets exactly the refusal a
     * missing page gets. Without it a review reached a secret page by id:
     * it belled the owner, wrote a public feed item and counted as rank
     * evidence.
     */
    private function assertPageExists(int $pageId, int $voterId): void {
        // Self-page (Slice 2, Architecture A): a member IS a trust subject.
        // Self-pages live only in bcc_trust_page_scores — there is no
        // peepso_pages / wp_posts row — so validate via the deterministic
        // id scheme + the owning user actually existing.
        if (\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            $ownerId = \BCC\Trust\Core\Services\MemberSelfPageService::ownerOfSelfPage($pageId);
            if ($ownerId > 0 && get_userdata($ownerId) !== false) {
                $this->assertMemberOpenToVoter($ownerId, $voterId);
                return;
            }
            throw new VoteEligibilityException('Invalid page');
        }

        // A PeepSo page, or else any standard WP post.
        if (!\BCC\Trust\Core\Repositories\PeepSoQueryRepository::pageExists($pageId)
            && !get_post($pageId)
        ) {
            throw new VoteEligibilityException('Invalid page');
        }

        if (!PageAccess::viewerMaySeeId($pageId, $voterId)) {
            throw new VoteEligibilityException('Invalid page');
        }
    }

    /**
     * A review of a MEMBER follows the rule a vouch for one does
     * (MemberTargetAccess): a member the voter may not review gets exactly
     * the refusal a missing page gets, and an unreadable block table is a
     * retryable failure, never an admit.
     *
     * Asked on EVERY cast and change, before the cached user-level verdict:
     * that cache is keyed on the voter alone and this answer is about a
     * pair, so it must never go in there. Taking a review back
     * (VoteService::removePageVote) does not come through this class.
     */
    private function assertMemberOpenToVoter(int $memberId, int $voterId): void {
        $access = MemberTargetAccess::check($voterId, $memberId);
        if ($access === MemberTargetAccess::UNAVAILABLE) {
            throw new RepositoryReadFailure('PeepSoBlockRepository', 'isMutuallyBlockedOrUnknown', 'the block table could not be read');
        }
        if ($access !== MemberTargetAccess::OPEN) {
            throw new VoteEligibilityException('Invalid page');
        }
    }

    /**
     * @throws VoteEligibilityException
     * @throws RepositoryReadFailure
     */
    private function assertNotSelfVote(int $voterId, int $pageId): void {
        // Only BCC_TRUST_TEST_MODE may bypass self-vote. The previous
        // manage_options exemption allowed any admin account to inflate
        // their own page's trust score at will.
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return;
        }

        // Everyone with an owner row counts. A read that failed throws, and
        // the member is told to try again.
        $owners = \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->ownersOrFail($pageId);

        // Nobody owns it, for example while it is being created: a review
        // waits until the page has an owner.
        if ($owners === []) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] assertNotSelfVote: the page has no owner — failing closed', [
                    'page_id'  => $pageId,
                    'voter_id' => $voterId,
                ]);
            }
            throw new VoteEligibilityException('This page is not ready to receive votes.');
        }

        if (in_array($voterId, $owners, true)) {
            throw new VoteEligibilityException('Page owner cannot vote on their own page.');
        }
    }

    /**
     * Retaliation guard for direct person-reviews (Slice 2).
     *
     * Refuses a DOWN-review on a member's self-page when that member
     * filed a user-report against the voter within
     * BCC_TRUST_RETALIATION_WINDOW_DAYS. Closes the "you reported me, so
     * I'll down-rate you" path that opens once people are directly
     * down-voteable.
     *
     * Scoped narrowly so it cannot affect the existing entity-vote flow:
     *   - only downvotes (voteType === -1) — upvotes are never retaliatory;
     *   - only self-pages — entity pages carry no reporter/voter relation;
     *   - runs LIVE (page-specific + relational), never cached, since the
     *     user-level eligibility cache is keyed only by (voter, voteType).
     */
    private function assertNotRetaliatoryDownvote(int $voterId, int $pageId, int $voteType): void {
        if ($voteType !== -1) {
            return;
        }
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return;
        }
        if (!\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            return;
        }

        $targetUserId = \BCC\Trust\Core\Services\MemberSelfPageService::ownerOfSelfPage($pageId);
        if ($targetUserId <= 0) {
            return; // assertNotSelfVote already fails closed on a bad owner.
        }

        $windowDays = defined('BCC_TRUST_RETALIATION_WINDOW_DAYS')
            ? (int) BCC_TRUST_RETALIATION_WINDOW_DAYS
            : 14;
        $cutoff = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - ($windowDays * DAY_IN_SECONDS));

        if (\BCC\Trust\Disputes\Repositories\UserReportRepository::existsRecentReportBetween(
            $targetUserId,
            $voterId,
            $cutoff
        )) {
            throw new VoteEligibilityException(
                'You recently were reported by this member, so you cannot down-review them right now.'
            );
        }
    }

    /**
     * Downvote eligibility — multi-layered defence against weaponization.
     *
     * Requirements (all must pass; the result is cached per user):
     *  1. Trusted or elite reputation tier
     *  2. At least one identity verification (GitHub OR wallet)
     *
     * Identity verification makes bot farms significantly harder to scale.
     * The daily downvote cap is deliberately NOT here: this method only
     * runs on an eligibility-cache miss. See enforceDownvoteCap().
     */
    private function assertDownvoteEligibility(int $voterId): void {
        // F-469: a tier that could not be read is neither eligible nor
        // ineligible. It throws past the eligibility cache (which caches only
        // VoteEligibilityException), so the next attempt reads again.
        $reputation = $this->reputationRepo->getByUserIdOrFail($voterId);
        if ($reputation === false) {
            throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(
                ReputationRepository::class,
                'getByUserIdOrFail',
                "the voter's reputation row could not be read"
            );
        }
        $tier       = $reputation->reputation_tier ?? 'neutral';

        if (!in_array($tier, self::DOWNVOTE_TIERS, true)) {
            throw new VoteEligibilityException(
                'Only trusted or elite members can downvote.',
                VoteEligibilityException::TIER_REQUIRED
            );
        }

        // Require at least one identity verification (GitHub or any wallet).
        $verificationService = new \BCC\Trust\Core\Application\WalletVerificationReadService();
        $hasGithub = $verificationService->hasVerification($voterId, 'github');
        $hasWallet = $verificationService->hasVerifiedWallet($voterId);

        if (!$hasGithub && !$hasWallet) {
            throw new VoteEligibilityException(
                'Identity verification required for downvoting.',
                VoteEligibilityException::VERIFICATION_REQUIRED
            );
        }
    }

    /**
     * Daily downvote cap: DOWNVOTE_DAILY_CAP per 24h, enforced on every
     * downvote attempt (never from the eligibility cache — F-152).
     *
     * Uses the trust-engine's atomic RateLimiter (wp_options CONCAT/CAST
     * pattern) which is safe under concurrent requests. Trust boosts never
     * raise the cap: 'downvote_daily' is not in RateLimiter's
     * BOOSTABLE_ACTIONS (F-219), so a risk penalty can only LOWER it (pinned
     * by DownvoteDailyCapIntegrationTest for an elite, verified voter).
     */
    private function enforceDownvoteCap(): void {
        // Parity with the other user-level gates: only test mode bypasses.
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return;
        }

        self::enforceLimit('downvote_daily', self::DOWNVOTE_DAILY_CAP, DAY_IN_SECONDS, 'Daily downvote limit reached.');
    }

    /**
     * Enforce one RateLimiter limit. A refusal becomes a
     * VoteEligibilityException with code RATE_LIMITED (F-391), so the review
     * route answers bcc_rate_limited 429 with the time left, not a 403. Any
     * other error is rethrown as it is.
     *
     * @throws VoteEligibilityException
     */
    private static function enforceLimit(string $action, int $limit, int $window, string $message): void {
        try {
            RateLimiter::enforce($action, $limit, $window);
        } catch (\Exception $e) {
            if ($e->getCode() === 429) {
                throw new VoteEligibilityException($message, VoteEligibilityException::RATE_LIMITED);
            }
            throw $e; // Re-throw unexpected errors
        }
    }

    /**
     * Voter must be email-verified before voting.
     *
     * The previous "activity gate" (requiring votes_cast > 0 or
     * content_actions > 0) was removed because it created a circular
     * dependency: users couldn't vote without prior activity, but
     * couldn't get activity without voting. New users are adequately
     * protected by the weight system — a brand-new unverified-tier
     * account's vote is worth ~5% of an elite user's vote due to:
     *   - Low base weight (BCC_TRUST_WEIGHT_NEUTRAL = 0.15)
     *   - New account factor (×0.70)
     *   - Vesting stage 0 (×0.30)
     *   - Neutral tier multiplier (×1.0)
     */
    private function assertActivityGate(int $voterId): void {
        $userInfo = $this->userInfoRepo->getByUserId($voterId);

        if (!$userInfo || !$userInfo->is_verified) {
            throw new VoteEligibilityException(
                'Email verification required before voting.'
            );
        }

        // Block high-risk users (fraud_score >= BCC_TRUST_FRAUD_HIGH = 60) outright.
        // Their votes would carry near-zero weight via FraudDiscountCalculator's
        // additive penalty model, but rejecting here avoids DB pollution from
        // negligible-weight vote rows.
        if ((int) ($userInfo->fraud_score ?? 0) >= BCC_TRUST_FRAUD_HIGH) {
            throw new VoteEligibilityException(
                'Voting is temporarily unavailable.'
            );
        }
    }

    /**
     * Reject a vote if the user already cast a vote of the same type on this
     * page. Only `vote_type` is inspected — the shape annotation narrows the
     * param to exactly that column, which is all the duplicate check requires.
     *
     * @param object{vote_type: int|numeric-string}|null $existing
     */
    private function assertNotDuplicate(?object $existing, int $voteType): void {
        if ($existing !== null && (int) $existing->vote_type === $voteType) {
            throw new VoteEligibilityException('You have already voted on this page.');
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Enforce the vote rate limit.
     *
     * Extracted to a protected method so test subclasses can override it
     * without needing to stub the static RateLimiter call:
     *
     *     class TestableChecker extends VoteEligibilityChecker {
     *         protected function enforceRateLimit(): void {}
     *     }
     */
    protected function enforceRateLimit(): void {
        // F-391: a refusal used to escape as a plain \Exception, so the
        // review route logged it as an ERROR and told the member "Review
        // could not be cast."
        self::enforceLimit(
            'vote',
            BCC_TRUST_RATE_LIMIT_DEFAULT,
            BCC_TRUST_RATE_WINDOW_DEFAULT,
            'Too many reviews. Please wait a moment and try again.'
        );
    }
}
