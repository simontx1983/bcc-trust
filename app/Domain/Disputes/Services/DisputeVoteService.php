<?php
/**
 * DisputeVoteService — disputes ride the generic poll engine
 * (Rank redesign Phase 6, Wave 3; owner decision D-7 retired the
 * five-member panel).
 *
 * Responsibilities:
 *   - open a poll when a dispute enters 'reviewing'
 *     (poll_type 'dispute' / subject_type 'dispute' / subject_id =
 *     dispute id — windows come from RankScoringConfig via the engine);
 *   - §18 voter eligibility (fail closed, checked here — the engine is
 *     mechanics-only): signed-in, not suspended, ranked Apprentice+
 *     (rank_state row), Trust Neutral+, enough points earned on BCC
 *     (VotingPoints, not asked to withdraw), not fraud-hard-blocked, and NOT
 *     a party to the dispute (opener, disputed voter, disputed page's
 *     owner);
 *   - §16.6 weight snapshot via VoteService::assembleBallotWeightSnapshot
 *     (the same input assembly castPageVote feeds VoteWeightCalculator);
 *   - dispute vocabulary mapping ('uphold'/'reject' ⇄ engine
 *     'for'/'against');
 *   - `bcc_trust_poll_closed` subscription (positional args): a closed vote,
 *     whatever its outcome, only hands the dispute to staff
 *     (reviewing → awaiting_staff). The vote never decides by itself: a
 *     staff member confirms or changes every result
 *     (DisputeDecisionService).
 *
 * C10: while the poll is open, viewerState exposes ONLY status, windows
 * and the viewer's own ballot facts — no tallies. The outcome and the
 * closed tally (§17.3) appear only once staff have decided and the decision
 * is carried out.
 *
 * @package BCC\Trust\Disputes\Services
 * @since Rank redesign Phase 6 (2026-08-03)
 */

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Support\Permission;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Rank\Repositories\PollRepository;
use BCC\Trust\Rank\Services\PollService;
use BCC\Trust\Rank\Support\RankScoringConfig;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type DisputeViewerState array{
 *     dispute_id: int,
 *     status: string,
 *     opened_at: string,
 *     binding_earliest_at: string,
 *     expires_at: string,
 *     viewer: array{my_choice: string|null, my_effective_weight: float|null, can_change: bool, can_withdraw: bool, can_vote: array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null, vouch_min_days: int|null}},
 *     awaiting_staff?: bool,
 *     outcome?: string|null,
 *     downvote_gone?: bool,
 *     closed_at?: string|null,
 *     tally?: array{counted_voters: int, weight_uphold: float, weight_reject: float}
 * }
 */
class DisputeVoteService
{
    public const POLL_TYPE    = 'dispute';
    public const SUBJECT_TYPE = 'dispute';

    /** Dispute vocabulary → engine ballot choice. */
    private const CHOICE_TO_ENGINE = ['uphold' => 'for', 'reject' => 'against'];

    /** Engine ballot choice → dispute vocabulary. */
    private const CHOICE_TO_DISPUTE = ['for' => 'uphold', 'against' => 'reject'];

    /** What staff decided → viewer-facing outcome vocabulary. */
    private const DECISION_TO_VIEW = [
        DisputeStatus::ACCEPTED          => 'upheld',
        DisputeStatus::REJECTED          => 'rejected',
        DisputeStatus::TIMEOUT_NO_QUORUM => 'inconclusive',
    ];

    public function __construct(
        private readonly PollService $pollService,
        private readonly PollRepository $polls,
        private readonly RankScoringConfig $config
    ) {
    }

    // ── lifecycle ────────────────────────────────────────────────────

    /**
     * Open the community-vote poll for a freshly-created 'reviewing'
     * dispute — the seam where panel assignment used to trigger.
     * Never throws: the dispute row is already committed, so a poll
     * failure must not 500 the submit; the daily backstop sweep
     * (DisputeScheduler → reconcileReviewingDispute) self-heals a
     * missing poll.
     *
     * @return int New poll id, or 0 on failure.
     */
    public function openPollForDispute(int $disputeId): int
    {
        try {
            return $this->pollService->open(self::POLL_TYPE, self::SUBJECT_TYPE, $disputeId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] dispute_poll_open_failed', [
                'dispute_id' => $disputeId,
                'error'      => $e->getMessage(),
            ]);
            return 0;
        }
    }

    // ── ballot surface ───────────────────────────────────────────────

    /**
     * Cast a ballot — or, when the voter already has an active ballot,
     * change it. A same-choice re-submit is an idempotent no-op (never
     * burns recast budget).
     *
     * @param string $choice 'uphold' | 'reject'.
     * @phpstan-return DisputeViewerState
     * @throws DisputeVoteException
     */
    public function castOrChange(int $disputeId, int $voterId, string $choice): array
    {
        $engineChoice = self::CHOICE_TO_ENGINE[$choice] ?? null;
        if ($engineChoice === null) {
            throw new \InvalidArgumentException("dispute vote: choice must be 'uphold' or 'reject'");
        }

        $dispute  = $this->requireDispute($disputeId);
        $poll     = $this->requireOpenPoll($dispute);
        $snapshot = $this->assertEligible($dispute, $voterId);
        $pollId   = (int) $poll->id;

        $state    = $this->pollService->viewerState($pollId, $voterId);
        $myChoice = $state['viewer']['my_choice'];

        try {
            if ($myChoice === null) {
                $this->pollService->cast($pollId, $voterId, $engineChoice, $snapshot);
            } elseif ($myChoice !== $engineChoice) {
                $this->pollService->changeBallot($pollId, $voterId, $engineChoice);
            }
            // Same choice re-submitted → idempotent no-op.
        } catch (\RuntimeException $e) {
            throw $this->mapEngineFailure($e);
        }

        return $this->mapViewerState($dispute, $pollId, $voterId);
    }

    /**
     * Withdraw the voter's active ballot (engine enforces the 24h
     * cooldown; re-entry later consumes recast budget).
     *
     * @phpstan-return DisputeViewerState
     * @throws DisputeVoteException
     */
    public function withdraw(int $disputeId, int $voterId): array
    {
        $dispute = $this->requireDispute($disputeId);
        $poll    = $this->requireOpenPoll($dispute);
        $pollId  = (int) $poll->id;

        try {
            $this->pollService->withdraw($pollId, $voterId);
        } catch (\RuntimeException $e) {
            throw $this->mapEngineFailure($e);
        }

        return $this->mapViewerState($dispute, $pollId, $voterId);
    }

    /**
     * The viewer's C10-safe dispute-vote state. Open poll: status +
     * windows + own-ballot facts ONLY. Closed poll: adds closed_at and
     * awaiting_staff, and the outcome and tally once staff have decided.
     *
     * @phpstan-return DisputeViewerState
     * @throws DisputeVoteException When the dispute or its poll is missing.
     */
    public function viewerState(int $disputeId, int $viewerId): array
    {
        $dispute = $this->requireDispute($disputeId);

        $poll = $this->polls->getLatestBySubject(self::POLL_TYPE, self::SUBJECT_TYPE, $disputeId);
        if ($poll === null) {
            // Panel-era terminal disputes (pre-Wave-3) never had a poll.
            throw new DisputeVoteException(
                DisputeVoteException::KIND_NOT_FOUND,
                'poll_missing',
                'This dispute has no community vote.'
            );
        }

        return $this->mapViewerState($dispute, (int) $poll->id, $viewerId);
    }

    // ── poll-close subscription ──────────────────────────────────────

    /**
     * `bcc_trust_poll_closed` subscriber (positional args — fires AFTER
     * the engine's close transaction commits). Hands the dispute to staff.
     * Never throws; the daily backstop repeats a move that failed.
     *
     * $outcome is not used: no result comes from the vote alone, and staff
     * read it from the poll itself.
     */
    public function onPollClosed(int $pollId, string $outcome, string $pollType, string $subjectType, int $subjectId): void
    {
        if ($pollType !== self::POLL_TYPE || $subjectType !== self::SUBJECT_TYPE) {
            return;
        }

        try {
            // The database says whether the vote is closed, not the event.
            $poll = $this->latestPollOrFail($subjectId);
            if ($poll === null || (int) $poll->id !== $pollId || $poll->status === 'open') {
                \BCC\Core\Log\Logger::warning('[bcc-disputes] dispute_poll_close_not_confirmed', [
                    'poll_id'    => $pollId,
                    'dispute_id' => $subjectId,
                ]);
                return;
            }
            $this->handToStaff($subjectId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] dispute_poll_close_failed', [
                'poll_id'    => $pollId,
                'dispute_id' => $subjectId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Daily backstop for the poll→dispute seam (called from
     * DisputeScheduler::auto_resolve_expired). Three cases for a
     * dispute stuck in 'reviewing' past the grace period:
     *   - poll missing  → self-heal: open one (submit-time open failed);
     *   - poll open     → nothing to do (the hourly engine sweep owns it);
     *   - poll closed   → the close hook was lost: hand it to staff now.
     *
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the
     *         poll could not be read; "missing" would open a second vote
     */
    public function reconcileReviewingDispute(int $disputeId): void
    {
        $dispute = $this->getDispute($disputeId);
        if ($dispute === null || $dispute->status !== DisputeStatus::REVIEWING) {
            return;
        }

        $poll = $this->latestPollOrFail($disputeId);
        if ($poll === null) {
            $healed = $this->openPollForDispute($disputeId);
            \BCC\Core\Log\Logger::warning('[bcc-disputes] dispute_poll_self_healed', [
                'dispute_id' => $disputeId,
                'poll_id'    => $healed,
            ]);
            return;
        }
        if ($poll->status !== 'open') {
            $this->handToStaff($disputeId);
        }
    }

    // ── internals ────────────────────────────────────────────────────

    /** Only the call that really moved the dispute tells staff. */
    private function handToStaff(int $disputeId): void
    {
        if ($this->moveToAwaitingStaff($disputeId)) {
            $this->tellStaff($disputeId);
        }
    }

    /**
     * §18 eligibility, fail closed and in order: may this member vote on
     * this dispute at all? Reads only, so that the page can ask it before
     * the member clicks.
     *
     * @return VotingPointsDTO the voter's points, which are enough
     * @throws DisputeVoteException
     */
    private function assertMayVote(DisputeCoreDTO $dispute, int $voterId): VotingPointsDTO
    {
        if ($voterId <= 0) {
            throw $this->forbidden('not_authenticated', 'Sign in to vote on disputes.');
        }
        if (!$this->notSuspended($voterId)) {
            throw $this->forbidden('suspended', 'Suspended accounts cannot vote on disputes.');
        }

        // §18 conflict exclusions: the opener, the disputed voter, and
        // the owner of the page the disputed vote sits on. Owner
        // resolution failing resolves DENY (cannot prove non-party).
        // Asked before everything a member can still reach: a party can
        // never vote here, however many points they collect.
        if ($voterId === $dispute->reporter_id || $voterId === $dispute->voter_id) {
            throw $this->forbidden('party_to_dispute', 'Parties to a dispute cannot vote on it.');
        }
        $ownerId = $this->pageOwnerOf($dispute->page_id);
        if ($ownerId <= 0) {
            throw $this->forbidden('party_check_unavailable', 'This dispute is not accepting votes right now.');
        }
        if ($voterId === $ownerId) {
            throw $this->forbidden('party_to_dispute', 'Parties to a dispute cannot vote on it.');
        }

        // Apprentice+ (§16.2): a rank_state row with a rank slug.
        $rankRow = $this->rankRow($voterId);
        if ($rankRow === null || (string) $rankRow->rank_slug === '') {
            throw $this->forbidden('rank_required', 'Become an Apprentice to vote on disputes.');
        }

        // Trust Neutral+ — the same canonical tier read the capability
        // gate uses (reputation tier + config tier ordering).
        // F-469: a tier that could not be read is unavailable, never the
        // neutral default.
        $tier = $this->tierOf($voterId);
        if ($tier === null) {
            throw $this->unavailable();
        }
        if ($this->config->tierOrdFor($tier) < $this->config->tierOrdFor('neutral')) {
            throw $this->forbidden('tier_required', 'Reach Neutral standing to vote on disputes.');
        }

        try {
            $points = $this->pointsOf($voterId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            throw $this->unavailable();
        }
        if (!$points->enough) {
            // General on purpose: clients say it from the reason and the
            // two numbers.
            throw new DisputeVoteException(
                DisputeVoteException::KIND_FORBIDDEN,
                'points_required',
                "You're not eligible to vote on this dispute.",
                $points
            );
        }

        return $points;
    }

    /**
     * assertMayVote(), then the §16.6 weight-input snapshot (computed once;
     * PollService::cast stores it verbatim on first cast and ignores it on
     * re-entry) and the fraud hard-block (FraudDiscountCalculator via the
     * same input assembly VoteService feeds calculate()).
     *
     * For a vote only, never for a page view: taking the snapshot also
     * stores the voter's device fingerprint.
     *
     * @return array{rank_slug: string|null, maturity: float, rank_multiplier: float, trust_multiplier: float, trust_score: float, fraud_discount: float, effective_weight: float}
     * @throws DisputeVoteException
     */
    private function assertEligible(DisputeCoreDTO $dispute, int $voterId): array
    {
        $this->assertMayVote($dispute, $voterId);

        try {
            $snapshot = $this->weightSnapshot($voterId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            // F-469: the weight depends on the voter's reputation row.
            throw $this->unavailable();
        }
        if ($snapshot['fraud_discount'] <= 0.0) {
            throw $this->forbidden('fraud_blocked', 'Voting is temporarily unavailable for this account.');
        }

        return $snapshot;
    }

    /** @throws DisputeVoteException */
    private function requireDispute(int $disputeId): DisputeCoreDTO
    {
        $dispute = $this->getDispute($disputeId);
        if ($dispute === null) {
            throw new DisputeVoteException(
                DisputeVoteException::KIND_NOT_FOUND,
                'dispute_not_found',
                'Dispute not found.'
            );
        }
        return $dispute;
    }

    /**
     * The dispute must still be reviewing AND its poll open.
     *
     * @phpstan-return object{id: numeric-string, status: string}
     * @throws DisputeVoteException
     */
    private function requireOpenPoll(DisputeCoreDTO $dispute): object
    {
        if ($dispute->status !== DisputeStatus::REVIEWING) {
            throw new DisputeVoteException(
                DisputeVoteException::KIND_CLOSED,
                'dispute_resolved',
                'This dispute is no longer open for voting.'
            );
        }

        $poll = $this->polls->getOpenBySubject(self::POLL_TYPE, self::SUBJECT_TYPE, $dispute->id);
        if ($poll === null) {
            throw new DisputeVoteException(
                DisputeVoteException::KIND_CLOSED,
                'poll_closed',
                'The community vote on this dispute is closed.'
            );
        }
        return $poll;
    }

    /**
     * Whether this member may vote here, with the reason a click would get.
     * The voter rules only (assertMayVote()): the 24 h wait and the two
     * changes are `can_change`.
     *
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null, vouch_min_days: int|null}
     */
    private function votePermission(DisputeCoreDTO $dispute, int $viewerId): array
    {
        try {
            $this->requireOpenPoll($dispute);
            $points = $this->assertMayVote($dispute, $viewerId);
            return VotingPointsDTO::onEntry(Permission::allow(), $points);
        } catch (DisputeVoteException $refusal) {
            return VotingPointsDTO::onEntry(
                Permission::deny($refusal->reason, $refusal->getMessage()),
                $refusal->points
            );
        }
    }

    /**
     * @phpstan-return DisputeViewerState
     */
    private function mapViewerState(DisputeCoreDTO $dispute, int $pollId, int $viewerId): array
    {
        $disputeId = $dispute->id;
        $state     = $this->pollService->viewerState($pollId, $viewerId);

        $myChoice = $state['viewer']['my_choice'];
        $out = [
            'dispute_id'          => $disputeId,
            'status'              => $state['status'],
            'opened_at'           => $state['opened_at'],
            'binding_earliest_at' => $state['binding_earliest_at'],
            'expires_at'          => $state['expires_at'],
            'viewer'              => [
                'my_choice'           => $myChoice !== null ? (self::CHOICE_TO_DISPUTE[$myChoice] ?? null) : null,
                'my_effective_weight' => $state['viewer']['my_effective_weight'],
                'can_change'          => $state['viewer']['can_change'],
                'can_withdraw'        => $state['viewer']['can_withdraw'],
                'can_vote'            => $this->votePermission($dispute, $viewerId),
            ],
        ];

        return $state['status'] === 'open' ? $out : $out + $this->closedVoteView($disputeId, $state);
    }

    /**
     * What a closed vote shows. The dispute's own status in the database
     * decides, never the poll's outcome and never the cached dispute: until
     * a staff decision is carried out, and also when the state could not be
     * read, neither a result nor the counts are sent.
     *
     * @param array{closed_at?: string|null, tally?: array{counted_voters: int, weight_for: float, weight_against: float}} $state
     * @return array{awaiting_staff: bool, closed_at: string|null, outcome?: string|null, downvote_gone?: bool, tally?: array{counted_voters: int, weight_uphold: float, weight_reject: float}}
     */
    private function closedVoteView(int $disputeId, array $state): array
    {
        $view = ['awaiting_staff' => false, 'closed_at' => $state['closed_at'] ?? null];

        try {
            $status = $this->currentStatusOrFail($disputeId);
            $gone   = isset(self::DECISION_TO_VIEW[$status ?? '']) && $this->downvoteWasGone($disputeId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return $view; // Logged by the read.
        }
        if ($status !== null && DisputeStatus::isOpen($status)) {
            return ['awaiting_staff' => true] + $view;
        }

        $view['outcome'] = self::DECISION_TO_VIEW[$status ?? ''] ?? null;
        if ($view['outcome'] !== null) {
            $view['downvote_gone'] = $gone;
            $tally         = $state['tally'] ?? ['counted_voters' => 0, 'weight_for' => 0.0, 'weight_against' => 0.0];
            $view['tally'] = [
                'counted_voters' => $tally['counted_voters'],
                'weight_uphold'  => $tally['weight_for'],
                'weight_reject'  => $tally['weight_against'],
            ];
        }

        return $view;
    }

    /**
     * One place maps the engine's domain RuntimeExceptions onto the
     * REST error kinds. Message fragments are stable strings owned by
     * PollService in this same plugin.
     */
    private function mapEngineFailure(\RuntimeException $e): DisputeVoteException
    {
        $message = $e->getMessage();

        if (str_contains($message, 'recast limit')) {
            return new DisputeVoteException(
                DisputeVoteException::KIND_RECAST_EXHAUSTED,
                'recast_exhausted',
                'You have used both of your vote changes on this dispute.'
            );
        }
        if (str_contains($message, 'cooldown')) {
            return new DisputeVoteException(
                DisputeVoteException::KIND_COOLDOWN,
                'cooldown',
                'You can change or withdraw your vote once every 24 hours.'
            );
        }
        if (str_contains($message, 'no active ballot')) {
            return new DisputeVoteException(
                DisputeVoteException::KIND_NO_BALLOT,
                'no_ballot',
                'You have no active vote on this dispute.'
            );
        }
        // Closed / expired / not-found / concurrent-mutation → the poll
        // is not accepting this action.
        return new DisputeVoteException(
            DisputeVoteException::KIND_CLOSED,
            'poll_closed',
            'The community vote on this dispute is not accepting changes.'
        );
    }

    private function forbidden(string $reason, string $message): DisputeVoteException
    {
        return new DisputeVoteException(DisputeVoteException::KIND_FORBIDDEN, $reason, $message);
    }

    /** F-469: the voter's standing could not be read; retryable (503). */
    private function unavailable(): DisputeVoteException
    {
        return new DisputeVoteException(
            DisputeVoteException::KIND_UNAVAILABLE,
            'standing_unavailable',
            'We could not check your standing right now. Please try again.'
        );
    }

    // ── delegate seams (overridden by unit tests) ────────────────────

    protected function getDispute(int $disputeId): ?DisputeCoreDTO
    {
        return DisputeRepository::getDisputeById($disputeId);
    }

    /** @phpstan-return object{rank_slug: string}|null */
    protected function rankRow(int $userId): ?object
    {
        return \BCC\Trust\Core\Plugin::instance()->rankStateRepository()->getForUser($userId);
    }

    /** F-469: null when the tier could not be read (the gate answers unavailable). */
    protected function tierOf(int $userId): ?string
    {
        return \BCC\Trust\Core\Plugin::instance()->reputationRepository()->getTierOrUnknown($userId);
    }

    /** @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure */
    protected function pointsOf(int $userId): VotingPointsDTO
    {
        return \BCC\Trust\Core\Plugin::instance()->votingPoints()->forMember($userId);
    }

    protected function notSuspended(int $userId): bool
    {
        return \BCC\Core\Permissions\Permissions::is_not_suspended($userId, false);
    }

    protected function pageOwnerOf(int $pageId): int
    {
        return \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->getPageOwner($pageId);
    }

    /**
     * @return array{rank_slug: string|null, maturity: float, rank_multiplier: float, trust_multiplier: float, trust_score: float, fraud_discount: float, effective_weight: float}
     */
    protected function weightSnapshot(int $userId): array
    {
        return \BCC\Trust\Core\Plugin::instance()->voteService()->assembleBallotWeightSnapshot($userId);
    }

    /**
     * @phpstan-return object{id: numeric-string, status: string}|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    protected function latestPollOrFail(int $disputeId): ?object
    {
        return $this->polls->getLatestBySubjectOrFail(self::POLL_TYPE, self::SUBJECT_TYPE, $disputeId);
    }

    /** @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure */
    protected function currentStatusOrFail(int $disputeId): ?string
    {
        return DisputeRepository::currentStatusOrFail($disputeId);
    }

    /**
     * Had the writer already taken the downvote back or changed it?
     *
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    protected function downvoteWasGone(int $disputeId): bool
    {
        return DisputeDecisionRepository::findForDispute($disputeId)?->downvote_result === DisputeDecisionDTO::DOWNVOTE_GONE;
    }

    protected function moveToAwaitingStaff(int $disputeId): bool
    {
        return DisputeRepository::moveToAwaitingStaff($disputeId);
    }

    protected function tellStaff(int $disputeId): void
    {
        DisputeNotificationService::enqueueStaffWaiting($disputeId);
    }
}
