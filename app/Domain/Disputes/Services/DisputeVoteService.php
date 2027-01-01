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
 * is carried out, and only to members who voted, the page owner who filed the
 * dispute and the member who gave the downvote.
 *
 * Whoever may not open the page (DisputeSubjects) gets the answer for a
 * dispute that doesn't exist, whatever they ask. One exception: a member who
 * already voted can still take the vote back while voting is open.
 *
 * @package BCC\Trust\Disputes\Services
 * @since Rank redesign Phase 6 (2026-08-03)
 */

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\Support\Permission;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\DisputeRoomRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Repositories\PollRepository;
use BCC\Trust\Rank\Services\PollService;
use BCC\Trust\Rank\Support\RankScoringConfig;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type SubjectPage from DisputeSubjects
 *
 * @phpstan-type DisputeCaseText array{reason: string, evidence_url: string|null, filed_at: string|null, downvote: array{text: string|null}|null}
 * @phpstan-type DisputeCase array{page: SubjectPage, reason: string, evidence_url: string|null, filed_at: string|null, downvote: array{text: string|null}|null}
 * @phpstan-type VotePermission array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null}
 * @phpstan-type EngineState array{status: string, opened_at: string, binding_earliest_at: string, expires_at: string, viewer: array{my_choice: string|null, my_effective_weight: float|null, can_change: bool, can_withdraw: bool, changes_left: int, next_action_at: string|null}, outcome?: string|null, closed_at?: string|null, tally?: array{counted_voters: int, weight_for: float, weight_against: float}}
 *
 * @phpstan-type DisputeViewerState array{
 *     dispute_id: int,
 *     status: string,
 *     opened_at: string,
 *     binding_earliest_at: string,
 *     expires_at: string,
 *     viewer: array{my_choice: string|null, my_effective_weight: float|null, can_change: bool, can_withdraw: bool, changes_left: int, next_action_at: string|null, can_vote: VotePermission},
 *     case: DisputeCase|null,
 *     awaiting_staff?: bool,
 *     outcome?: string|null,
 *     downvote_gone?: bool,
 *     review_deleted?: bool,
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

        $dispute = $this->requireDispute($disputeId);
        $page    = $this->pageSeenByOrUnavailable($dispute, $voterId);
        if ($page === null) {
            throw $this->notFound();
        }
        $poll     = $this->requireOpenPoll($dispute);
        $snapshot = $this->assertEligible($dispute, $voterId);
        $pollId   = (int) $poll->id;

        // The answer's other reads come before the write, so a failure there
        // can't follow a stored vote.
        $canVote  = $this->votePermission($dispute, $voterId);
        $case     = $this->caseFor($dispute, $page);
        $myChoice = $this->engineState($pollId, $voterId)['viewer']['my_choice'];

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
        // Before the answer's last read: that read can fail, the vote is stored.
        $this->audit('dispute_vote_cast', $disputeId, $voterId);

        return $this->mapViewerState($dispute, $voterId, $this->engineState($pollId, $voterId), $canVote, $case);
    }

    /**
     * Withdraw the voter's active ballot (engine enforces the 24h
     * cooldown; re-entry later consumes recast budget). Also possible for a
     * voter who can no longer open the page, whose answer then says nothing
     * about the case.
     *
     * @phpstan-return DisputeViewerState
     * @throws DisputeVoteException
     */
    public function withdraw(int $disputeId, int $voterId): array
    {
        $dispute = $this->requireDispute($disputeId);
        $page    = $this->pageSeenByOrUnavailable($dispute, $voterId);
        if ($page === null && !$this->votedInOpenPoll($this->readLatestPoll($disputeId), $voterId)) {
            throw $this->notFound();
        }
        $poll   = $this->requireOpenPoll($dispute);
        $pollId = (int) $poll->id;

        $canVote = $this->votePermission($dispute, $voterId, $page !== null);
        $case    = $this->caseIfReadable($dispute, $page, $voterId, $canVote['allowed']);

        try {
            $this->pollService->withdraw($pollId, $voterId);
        } catch (\RuntimeException $e) {
            throw $this->mapEngineFailure($e);
        }
        $this->audit('dispute_vote_withdrawn', $disputeId, $voterId);

        return $this->mapViewerState($dispute, $voterId, $this->engineState($pollId, $voterId), $canVote, $case);
    }

    /**
     * The viewer's C10-safe dispute-vote state. Open poll: status +
     * windows + own-ballot facts ONLY. Closed poll: adds closed_at and
     * awaiting_staff, and the outcome and tally once staff have decided, for
     * those who may know them. `case` is the text, for those who may read it.
     *
     * @phpstan-return DisputeViewerState
     * @throws DisputeVoteException When the dispute or its poll is missing,
     *         not for this member, or could not be read.
     */
    public function viewerState(int $disputeId, int $viewerId): array
    {
        $dispute = $this->requireDispute($disputeId);
        $page    = $this->pageSeenByOrUnavailable($dispute, $viewerId);
        $poll    = $this->readLatestPoll($disputeId);
        if ($page === null && !$this->votedInOpenPoll($poll, $viewerId)) {
            throw $this->notFound();
        }
        if ($poll === null) {
            // Panel-era terminal disputes (pre-Wave-3) never had a poll.
            throw new DisputeVoteException(
                DisputeVoteException::KIND_NOT_FOUND,
                'poll_missing',
                'This dispute has no community vote.'
            );
        }

        $state   = $this->engineState((int) $poll->id, $viewerId);
        $canVote = $this->votePermission($dispute, $viewerId, $page !== null);
        $mayRead = $canVote['allowed'] || $state['viewer']['my_choice'] !== null;

        return $this->mapViewerState(
            $dispute,
            $viewerId,
            $state,
            $canVote,
            $this->caseIfReadable($dispute, $page, $viewerId, $mayRead)
        );
    }

    // ── the dispute room (DisputeRoomService) ────────────────────────

    /**
     * May this member vote on disputes at all? Everything assertMayVote()
     * asks about the member, nothing about one dispute.
     *
     * @phpstan-return VotePermission
     * @throws DisputeVoteException only when it could not be read
     */
    public function memberPermission(int $voterId): array
    {
        try {
            $this->assertActive($voterId);
            return VotingPointsDTO::onEntry(Permission::allow(), $this->assertStanding($voterId));
        } catch (DisputeVoteException $refusal) {
            if ($refusal->kind === DisputeVoteException::KIND_UNAVAILABLE) {
                throw $refusal;
            }
            return self::refused($refusal);
        }
    }

    /**
     * Not a party to it, by the rule a vote is refused with.
     *
     * @throws DisputeVoteException only when it could not be read
     */
    public function isOutsider(DisputeCoreDTO $dispute, int $viewerId): bool
    {
        try {
            $this->assertOutsider($dispute, $viewerId);
            return true;
        } catch (DisputeVoteException $refusal) {
            if ($refusal->kind === DisputeVoteException::KIND_UNAVAILABLE) {
                throw $refusal;
            }
            return false;
        }
    }

    /** Engine ballot choice → dispute vocabulary. */
    public static function choiceForViewer(?string $engineChoice): ?string
    {
        return $engineChoice !== null ? (self::CHOICE_TO_DISPUTE[$engineChoice] ?? null) : null;
    }

    /** Null until staff have decided and the decision is carried out. */
    public static function outcomeForViewer(string $disputeStatus): ?string
    {
        return self::DECISION_TO_VIEW[$disputeStatus] ?? null;
    }

    /** A stored UTC time as ISO 8601 with its mark; null for anything else. */
    public static function iso(?string $mysqlUtc): ?string
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $mysqlUtc, new \DateTimeZone('UTC'));

        return $time !== false && $time->format('Y-m-d H:i:s') === $mysqlUtc ? $time->format('Y-m-d\TH:i:s\Z') : null;
    }

    // ── the writer deletes the disputed review ───────────────────────

    /**
     * End the open disputes about a review its writer is deleting, and the
     * members' vote on them. Runs in the deletion's transaction, so all of it
     * happens or nothing does. The close event isn't sent: no result comes
     * from this vote, and nothing goes to staff.
     *
     * @param list<int> $disputeIds locked by DisputeRepository::lockOpenAboutReviewOf()
     * @throws \RuntimeException when a step was not written
     */
    public function endForDeletedReview(array $disputeIds): void
    {
        foreach ($disputeIds as $disputeId) {
            DisputeRepository::endForDeletedReview($disputeId);

            $poll = $this->latestPollOrFail($disputeId);
            if ($poll !== null && $poll->status === 'open'
                && !$this->polls->close((int) $poll->id, 'inconclusive', gmdate('Y-m-d H:i:s'))
            ) {
                throw new \RuntimeException("[bcc-disputes] the vote on dispute {$disputeId} did not close with its review");
            }
        }
    }

    /**
     * After the deletion is committed.
     *
     * @param list<int> $disputeIds
     */
    public function reviewWasDeleted(array $disputeIds, int $writerId): void
    {
        foreach ($disputeIds as $disputeId) {
            DisputeRepository::invalidateDispute($disputeId);
            $this->audit('dispute_review_deleted', $disputeId, $writerId);
        }
        if ($disputeIds !== []) {
            delete_transient(DisputeScheduler::WAITING_CACHE_KEY);
        }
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
     * @throws RepositoryReadFailure when the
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
        $this->assertActive($voterId);
        // Asked before everything a member can still reach: a party can
        // never vote here, however many points they collect.
        $this->assertOutsider($dispute, $voterId);

        return $this->assertStanding($voterId);
    }

    /** @throws DisputeVoteException */
    private function assertActive(int $voterId): void
    {
        if ($voterId <= 0) {
            throw $this->forbidden('not_authenticated', 'Sign in to vote on disputes.');
        }
        if (!$this->notSuspended($voterId)) {
            throw $this->forbidden('suspended', 'Suspended accounts cannot vote on disputes.');
        }
    }

    /**
     * §18 conflict exclusions: the opener, the disputed voter, and everyone
     * who owns the page the disputed vote sits on. An owner that can't be
     * read is "try again", a page without one a refusal.
     *
     * @throws DisputeVoteException
     */
    private function assertOutsider(DisputeCoreDTO $dispute, int $voterId): void
    {
        if ($voterId === $dispute->reporter_id || $voterId === $dispute->voter_id) {
            throw $this->forbidden('party_to_dispute', 'Parties to a dispute cannot vote on it.');
        }
        try {
            $owners = $this->pageOwnersOf($dispute->page_id);
        } catch (RepositoryReadFailure) {
            throw $this->unavailable();
        }
        if ($owners === []) {
            throw $this->forbidden('party_check_unavailable', 'This dispute is not accepting votes right now.');
        }
        if (in_array($voterId, $owners, true)) {
            throw $this->forbidden('party_to_dispute', 'Parties to a dispute cannot vote on it.');
        }
    }

    /**
     * Rank, standing and points.
     *
     * @throws DisputeVoteException
     */
    private function assertStanding(int $voterId): VotingPointsDTO
    {
        // Apprentice+ (§16.2): a rank_state row with a rank slug.
        try {
            $rankRow = $this->rankRow($voterId);
        } catch (RepositoryReadFailure) {
            throw $this->unavailable();
        }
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
        } catch (RepositoryReadFailure) {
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
        } catch (RepositoryReadFailure $e) {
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
        try {
            return $this->getDispute($disputeId) ?? throw $this->notFound();
        } catch (RepositoryReadFailure) {
            throw $this->unreadable();
        }
    }

    /**
     * The page or member the dispute is about, or null for a member who may
     * not open it.
     *
     * @phpstan-return SubjectPage|null
     * @throws DisputeVoteException when it could not be read
     */
    private function pageSeenByOrUnavailable(DisputeCoreDTO $dispute, int $viewerId): ?array
    {
        try {
            return $this->pageSeenBy($dispute->page_id, $viewerId);
        } catch (RepositoryReadFailure) {
            throw $this->unreadable();
        }
    }

    /**
     * @phpstan-return object{id: numeric-string, status: string}|null
     * @throws DisputeVoteException when it could not be read
     */
    private function readLatestPoll(int $disputeId): ?object
    {
        try {
            return $this->latestPollOrFail($disputeId);
        } catch (RepositoryReadFailure) {
            throw $this->unreadable();
        }
    }

    /**
     * @phpstan-param object{id: numeric-string, status: string}|null $poll
     * @throws DisputeVoteException when it could not be read
     */
    private function votedInOpenPoll(?object $poll, int $viewerId): bool
    {
        return $poll !== null
            && $poll->status === 'open'
            && $this->engineState((int) $poll->id, $viewerId)['viewer']['my_choice'] !== null;
    }

    /**
     * @phpstan-return EngineState
     * @throws DisputeVoteException when it could not be read
     */
    private function engineState(int $pollId, int $viewerId): array
    {
        try {
            return $this->pollService->viewerState($pollId, $viewerId);
        } catch (\RuntimeException) {
            // The caller has just read this poll, so "not found" is a failed read too.
            throw $this->unreadable();
        }
    }

    /**
     * The text of a dispute, for the page owner who filed it, the member who
     * gave the downvote, admins, and whoever else the caller says may read
     * it (members who may vote, members who voted).
     *
     * @phpstan-param SubjectPage|null $page null: may not open the page
     * @phpstan-return DisputeCase|null
     * @throws DisputeVoteException when it could not be read
     */
    private function caseIfReadable(DisputeCoreDTO $dispute, ?array $page, int $viewerId, bool $mayRead): ?array
    {
        $mayRead = $mayRead
            || in_array($viewerId, [$dispute->reporter_id, $dispute->voter_id], true)
            || $this->viewerIsAdmin();

        return $page !== null && $mayRead ? $this->caseFor($dispute, $page) : null;
    }

    /**
     * @phpstan-param SubjectPage $page
     * @phpstan-return DisputeCase
     * @throws DisputeVoteException when it could not be read
     */
    private function caseFor(DisputeCoreDTO $dispute, array $page): array
    {
        try {
            return ['page' => $page] + $this->caseText($dispute);
        } catch (RepositoryReadFailure) {
            throw $this->unreadable();
        }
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
     * changes are `can_change`, `changes_left` and `next_action_at`.
     *
     * @phpstan-return VotePermission
     */
    private function votePermission(DisputeCoreDTO $dispute, int $viewerId, bool $mayOpenPage = true): array
    {
        try {
            if (!$mayOpenPage) {
                throw $this->notFound();
            }
            $this->requireOpenPoll($dispute);
            $points = $this->assertMayVote($dispute, $viewerId);
            return VotingPointsDTO::onEntry(Permission::allow(), $points);
        } catch (DisputeVoteException $refusal) {
            return self::refused($refusal);
        }
    }

    /** @phpstan-return VotePermission */
    private static function refused(DisputeVoteException $refusal): array
    {
        return VotingPointsDTO::onEntry(
            Permission::deny($refusal->reason, $refusal->getMessage()),
            $refusal->points
        );
    }

    /**
     * @phpstan-param EngineState      $state
     * @phpstan-param VotePermission   $canVote
     * @phpstan-param DisputeCase|null $case
     * @phpstan-return DisputeViewerState
     */
    private function mapViewerState(DisputeCoreDTO $dispute, int $viewerId, array $state, array $canVote, ?array $case): array
    {
        $myChoice = self::choiceForViewer($state['viewer']['my_choice']);
        $out = [
            'dispute_id'          => $dispute->id,
            'status'              => $state['status'],
            'opened_at'           => $state['opened_at'],
            'binding_earliest_at' => $state['binding_earliest_at'],
            'expires_at'          => $state['expires_at'],
            'viewer'              => [
                'my_choice'           => $myChoice,
                'my_effective_weight' => $state['viewer']['my_effective_weight'],
                'can_change'          => $state['viewer']['can_change'],
                'can_withdraw'        => $state['viewer']['can_withdraw'],
                'changes_left'        => $state['viewer']['changes_left'],
                'next_action_at'      => $state['viewer']['next_action_at'],
                'can_vote'            => $canVote,
            ],
            'case' => $case,
        ];
        if ($state['status'] === 'open') {
            return $out;
        }

        $mayKnowResult = $myChoice !== null
            || in_array($viewerId, [$dispute->reporter_id, $dispute->voter_id], true);

        return $out + $this->closedVoteView($dispute->id, $state, $mayKnowResult);
    }

    /**
     * What a closed vote shows. The dispute's own status in the database
     * decides, never the poll's outcome and never the cached dispute: until
     * a staff decision is carried out, and also when the state could not be
     * read, neither a result nor the counts are sent. Nor are they to a
     * member who may not know them. Below the number of voters a decision
     * needs, there is no `tally` key: with one or two of them the counts
     * would say how somebody voted.
     *
     * @param array{closed_at?: string|null, tally?: array{counted_voters: int, weight_for: float, weight_against: float}} $state
     * @return array{awaiting_staff: bool, closed_at: string|null, outcome?: string|null, downvote_gone?: bool, review_deleted?: bool, tally?: array{counted_voters: int, weight_uphold: float, weight_reject: float}}
     */
    private function closedVoteView(int $disputeId, array $state, bool $mayKnowResult): array
    {
        $view = ['awaiting_staff' => false, 'closed_at' => $state['closed_at'] ?? null];

        try {
            $status = $this->currentStatusOrFail($disputeId);
            $gone   = $mayKnowResult && self::outcomeForViewer($status ?? '') !== null && $this->downvoteWasGone($disputeId);
            $ended  = $mayKnowResult && $status === DisputeStatus::DISMISSED && $this->endedByDeletion($disputeId);
        } catch (RepositoryReadFailure) {
            return $view; // Logged by the read.
        }
        if ($status !== null && DisputeStatus::isOpen($status)) {
            return ['awaiting_staff' => true] + $view;
        }
        if (!$mayKnowResult) {
            return $view;
        }

        $view['outcome']        = self::outcomeForViewer($status ?? '');
        $view['review_deleted'] = $ended;
        if ($view['outcome'] !== null) {
            $view['downvote_gone'] = $gone;
            $tally = $state['tally'] ?? null;
            if ($tally !== null && $tally['counted_voters'] >= $this->config->quorumVoters) {
                $view['tally'] = [
                    'counted_voters' => $tally['counted_voters'],
                    'weight_uphold'  => $tally['weight_for'],
                    'weight_reject'  => $tally['weight_against'],
                ];
            }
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
        if ($e instanceof RepositoryReadFailure) {
            return $this->unreadable();
        }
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

    private function notFound(): DisputeVoteException
    {
        return new DisputeVoteException(DisputeVoteException::KIND_NOT_FOUND, 'dispute_not_found', 'Dispute not found.');
    }

    /** The dispute, its page, its vote or its text could not be read; retryable (503). */
    private function unreadable(): DisputeVoteException
    {
        return new DisputeVoteException(
            DisputeVoteException::KIND_UNAVAILABLE,
            'dispute_unavailable',
            MemberTargetAccess::UNAVAILABLE_MESSAGE
        );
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

    /** Who did it and when. How somebody voted stands only in the ballot row, sealed until the vote closes. */
    protected function audit(string $action, int $disputeId, int $voterId): void
    {
        \BCC\Core\Log\Logger::audit($action, ['dispute_id' => $disputeId, 'user_id' => $voterId]);
        AuditLogger::log($action, $disputeId, [], 'dispute', $voterId);
    }

    /** @throws RepositoryReadFailure */
    protected function getDispute(int $disputeId): ?DisputeCoreDTO
    {
        return DisputeRepository::getDisputeByIdOrFail($disputeId);
    }

    /**
     * @phpstan-return SubjectPage|null
     * @throws RepositoryReadFailure
     */
    protected function pageSeenBy(int $pageId, int $viewerId): ?array
    {
        return DisputeSubjects::forViewer([$pageId], $viewerId)[$pageId] ?? null;
    }

    /**
     * The downvote's text only while the downvote is on the page: null once
     * it was taken back, changed, removed, or hidden by staff.
     *
     * @phpstan-return DisputeCaseText
     * @throws RepositoryReadFailure
     */
    protected function caseText(DisputeCoreDTO $dispute): array
    {
        $case = DisputeRoomRepository::ownersCase($dispute->id)
            ?? throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the dispute is gone');

        return [
            'reason'       => $case['reason'],
            'evidence_url' => $case['evidence_url'],
            'filed_at'     => self::iso($case['created_at']),
            'downvote'     => \BCC\Trust\Core\Plugin::instance()->voteRepository()->shownDownvoteText($dispute->vote_id),
        ];
    }

    protected function viewerIsAdmin(): bool
    {
        return ProfileAccess::viewerIsExemptFromVisibility();
    }

    /**
     * @phpstan-return object{rank_slug: string}|null
     * @throws RepositoryReadFailure
     */
    protected function rankRow(int $userId): ?object
    {
        return \BCC\Trust\Core\Plugin::instance()->rankStateRepository()->getForUserOrFail($userId);
    }

    /** F-469: null when the tier could not be read (the gate answers unavailable). */
    protected function tierOf(int $userId): ?string
    {
        return \BCC\Trust\Core\Plugin::instance()->reputationRepository()->getTierOrUnknown($userId);
    }

    /** @throws RepositoryReadFailure */
    protected function pointsOf(int $userId): VotingPointsDTO
    {
        return \BCC\Trust\Core\Plugin::instance()->votingPoints()->forMember($userId);
    }

    protected function notSuspended(int $userId): bool
    {
        return \BCC\Core\Permissions\Permissions::is_not_suspended($userId, false);
    }

    /**
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    protected function pageOwnersOf(int $pageId): array
    {
        return \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->ownersOrFail($pageId);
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
     * @throws RepositoryReadFailure
     */
    protected function latestPollOrFail(int $disputeId): ?object
    {
        return $this->polls->getLatestBySubjectOrFail(self::POLL_TYPE, self::SUBJECT_TYPE, $disputeId);
    }

    /** @throws RepositoryReadFailure */
    protected function currentStatusOrFail(int $disputeId): ?string
    {
        return DisputeRepository::currentStatusOrFail($disputeId);
    }

    /**
     * Was the downvote already gone (DisputeDecisionDTO::DOWNVOTE_GONE)?
     *
     * @throws RepositoryReadFailure
     */
    protected function downvoteWasGone(int $disputeId): bool
    {
        return DisputeDecisionRepository::findForDispute($disputeId)?->downvote_result === DisputeDecisionDTO::DOWNVOTE_GONE;
    }

    /** @throws RepositoryReadFailure */
    protected function endedByDeletion(int $disputeId): bool
    {
        return DisputeRepository::endedByDeletion($disputeId);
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
