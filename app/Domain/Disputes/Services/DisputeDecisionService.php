<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Repositories\BallotRepository;
use BCC\Trust\Rank\Repositories\PollRepository;
use BCC\Trust\Rank\Services\PollService;
use BCC\Trust\Rank\Support\RankScoringConfig;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Members vote on a dispute; a staff member confirms or changes the result.
 *
 * This is the only way to a result, for both staff routes (wp-admin and
 * `POST /disputes/{id}/resolve`). decide() checks everything against the
 * database under a lock on the dispute row and stores one decision. It
 * changes nothing else: the job it queues carries the decision out
 * (DisputeResolver::carryOut()), and the reconcile sweep does so when that
 * job gets lost.
 *
 * A check that could not run refuses the decision.
 *
 * While staff have hidden the review, its downvote doesn't count, so nobody
 * gets a penalty. Removing or keeping it works as always.
 *
 * @phpstan-import-type VoteRow from VoteRepository
 * @phpstan-type VoteFacts array{
 *     outcome: string,
 *     counted_voters: int,
 *     weight_uphold: float,
 *     weight_reject: float,
 *     quorum_met: bool,
 *     below_points: int
 * }
 * @phpstan-type StaffCase array{
 *     dispute: DisputeCoreDTO,
 *     decision: DisputeDecisionDTO|null,
 *     vote: VoteFacts|null,
 *     downvote: VoteRow|null,
 *     review_hidden: bool,
 *     downvote_mark: string,
 *     own_case: bool|null
 * }
 */
class DisputeDecisionService
{
    public const CARRY_OUT_HOOK = 'bcc_disputes_carry_out_decision';

    public const MAX_REASON_LENGTH = 1000;

    public function __construct(
        private readonly VoteRepository $votes,
        private readonly PollRepository $polls,
        private readonly BallotRepository $ballots,
        private readonly RankScoringConfig $config,
        private readonly DisputeConflictCheck $conflicts
    ) {
    }

    /**
     * What a staff member needs to see to decide, from the same reads that
     * decide() checks.
     *
     * `vote` is null while members still vote. It is also null for someone
     * who is part of the case, until it is decided: they learn only that it
     * waits for staff. `own_case` is null when that could not be checked,
     * which hides the vote too.
     *
     * @phpstan-return StaffCase
     * @throws DisputeDecisionException not_found or unavailable
     */
    public function caseFor(int $disputeId, int $staffId): array
    {
        return $this->guarded($disputeId, function () use ($disputeId, $staffId): array {
            $dispute  = $this->lockedDispute($disputeId);
            $downvote = $this->currentDownvote($dispute->vote_id);
            $hidden   = $downvote !== null && $this->isReviewHidden($dispute->vote_id);

            try {
                $ownCase = $this->conflicts->isPartOfCase($dispute, $staffId);
            } catch (RepositoryReadFailure) {
                $ownCase = null;
            }
            try {
                $vote = $dispute->status === DisputeStatus::REVIEWING ? null : $this->voteFacts($disputeId);
            } catch (DisputeDecisionException) {
                $vote = null; // The only refusal in there: members still vote.
            }

            $decision = $this->storedDecision($disputeId);
            if ($decision === null && $ownCase !== false) {
                $vote = null;
            }

            return [
                'dispute'       => $dispute,
                'decision'      => $decision,
                'vote'          => $vote,
                'downvote'      => $downvote,
                'review_hidden' => $hidden,
                'downvote_mark' => DisputedDownvote::mark($downvote, $hidden),
                'own_case'      => $ownCase,
            ];
        });
    }

    /**
     * Store the decision, once. The first one wins and is final.
     *
     * @param string    $decision     One of DisputeStatus::STAFF_DECISIONS.
     * @param bool|null $applyPenalty null = the rule: only when staff confirm a clear vote,
     *                                and never while the review is hidden.
     * @param string    $downvoteMark DisputedDownvote::mark() of what the staff member was shown.
     * @return int the decision's id
     * @throws DisputeDecisionException
     */
    public function decide(
        int $disputeId,
        int $staffId,
        string $decision,
        string $reason,
        ?bool $applyPenalty,
        string $downvoteMark
    ): int {
        if (!in_array($decision, DisputeStatus::STAFF_DECISIONS, true)) {
            throw new \InvalidArgumentException('dispute decision: unknown decision');
        }
        $reason = trim(str_replace("\r\n", "\n", $reason));

        $stored = $this->guarded(
            $disputeId,
            fn (): array => $this->storeDecision($disputeId, $staffId, $decision, $reason, $applyPenalty, $downvoteMark)
        );

        $this->afterDecision($disputeId, $stored['id'], $staffId, $stored['meta']);

        return $stored['id'];
    }

    /**
     * Runs again from the start when the transaction is retried, so every
     * check is made on what is in the database at that moment.
     *
     * @return array{id: int, meta: array<string, mixed>}
     */
    private function storeDecision(
        int $disputeId,
        int $staffId,
        string $decision,
        string $reason,
        ?bool $applyPenalty,
        string $downvoteMark
    ): array {
        $dispute = $this->lockedDispute($disputeId);

        if ($dispute->status === DisputeStatus::REVIEWING) {
            throw new DisputeDecisionException(DisputeDecisionException::VOTE_STILL_OPEN);
        }
        if ($dispute->status !== DisputeStatus::AWAITING_STAFF || $this->storedDecision($disputeId) !== null) {
            throw new DisputeDecisionException(DisputeDecisionException::ALREADY_RESOLVED);
        }
        if ($this->conflicts->isPartOfCase($dispute, $staffId)) {
            throw new DisputeDecisionException(DisputeDecisionException::OWN_CASE);
        }

        $vote     = $this->voteFacts($disputeId);
        $confirms = DisputeDecisionDTO::confirms($decision, $vote['outcome']);

        if ($decision === DisputeStatus::TIMEOUT_NO_QUORUM) {
            if (in_array($vote['outcome'], ['passed', 'failed'], true)) {
                throw new DisputeDecisionException(DisputeDecisionException::CLEAR_RESULT);
            }
            if ($applyPenalty === true) {
                throw new DisputeDecisionException(DisputeDecisionException::PENALTY_NOT_POSSIBLE);
            }
        }
        if ((!$confirms && $reason === '') || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new DisputeDecisionException(DisputeDecisionException::REASON_REQUIRED);
        }

        $downvote = $this->currentDownvote($dispute->vote_id);
        $hidden   = $downvote !== null && $this->isReviewHidden($dispute->vote_id);
        $mark     = DisputedDownvote::mark($downvote, $hidden);
        if (!hash_equals($mark, $downvoteMark)) {
            throw new DisputeDecisionException(DisputeDecisionException::DOWNVOTE_CHANGED, null, [
                'downvote_mark' => $mark,
                'downvote'      => $downvote === null ? null : [
                    'reason'      => $downvote->reason ?? '',
                    'explanation' => $downvote->explanation ?? '',
                    'hidden'      => $hidden,
                ],
            ]);
        }
        if ($hidden && $applyPenalty === true) {
            throw new DisputeDecisionException(DisputeDecisionException::REVIEW_HIDDEN);
        }

        $penalty = $applyPenalty ?? ($confirms && !$hidden);
        $id      = $this->insertDecision([
            'dispute_id'     => $disputeId,
            'decided_by'     => $staffId,
            'decision'       => $decision,
            'vote_outcome'   => $vote['outcome'],
            'counted_voters' => $vote['counted_voters'],
            'weight_uphold'  => $vote['weight_uphold'],
            'weight_reject'  => $vote['weight_reject'],
            'quorum_met'     => $vote['quorum_met'],
            'apply_penalty'  => $penalty,
            'reason'         => $reason,
            'vote_active'    => $downvote !== null,
            'vote_type'      => $downvote !== null ? (int) $downvote->vote_type : 0,
            'vote_text_hash' => $downvote !== null ? DisputedDownvote::textHash($downvote) : '',
        ]);
        if ($id === 0) {
            throw new DisputeDecisionException(DisputeDecisionException::ALREADY_RESOLVED);
        }

        return [
            'id'   => $id,
            'meta' => [
                'decision_id'    => $id,
                'decision'       => $decision,
                'vote_outcome'   => $vote['outcome'],
                'counted_voters' => $vote['counted_voters'],
                'apply_penalty'  => $penalty,
            ],
        ];
    }

    /**
     * The members' vote as it is stored. A dispute without a poll counts as
     * "no clear result".
     *
     * @phpstan-return VoteFacts
     */
    private function voteFacts(int $disputeId): array
    {
        $facts = [
            'outcome'        => 'none',
            'counted_voters' => 0,
            'weight_uphold'  => 0.0,
            'weight_reject'  => 0.0,
            'quorum_met'     => false,
            'below_points'   => 0,
        ];

        $poll = $this->polls->getLatestBySubjectOrFail(
            DisputeVoteService::POLL_TYPE,
            DisputeVoteService::SUBJECT_TYPE,
            $disputeId
        );
        if ($poll === null) {
            return $facts;
        }
        if ($poll->status === 'open') {
            throw new DisputeDecisionException(DisputeDecisionException::VOTE_STILL_OPEN);
        }
        $facts['outcome'] = (string) $poll->outcome;
        if (!in_array($facts['outcome'], ['passed', 'failed', 'inconclusive'], true)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the closed vote has no known result');
        }

        foreach ($this->ballots->listActiveForPollOrFail((int) $poll->id) as $ballot) {
            if ((int) $ballot->counted !== 1) {
                if (PollService::exclusionReason($ballot, null) === PollService::EXCLUDED_BELOW_POINTS) {
                    $facts['below_points']++;
                }
                continue;
            }
            $facts['counted_voters']++;
            $facts[$ballot->choice === 'for' ? 'weight_uphold' : 'weight_reject'] += (float) $ballot->counted_weight;
        }
        $facts['quorum_met'] = $facts['counted_voters'] >= $this->config->quorumVoters
            && $facts['weight_uphold'] + $facts['weight_reject'] + 1e-9 >= $this->config->quorumWeight;

        return $facts;
    }

    private function lockedDispute(int $disputeId): DisputeCoreDTO
    {
        return $this->lockDispute($disputeId)
            ?? throw new DisputeDecisionException(DisputeDecisionException::NOT_FOUND);
    }

    /**
     * One transaction, and every failure as a refusal.
     *
     * @template T of array
     * @param callable(): T $work
     * @return T
     * @throws DisputeDecisionException
     */
    private function guarded(int $disputeId, callable $work): array
    {
        try {
            return $this->inTransaction($work);
        } catch (DisputeDecisionException $refusal) {
            throw $refusal;
        } catch (\Throwable $e) {
            Logger::error('[bcc-disputes] staff_decision_not_checked', [
                'dispute_id' => $disputeId,
                'class'      => get_class($e),
                'error'      => $e->getMessage(),
            ]);
            throw new DisputeDecisionException(DisputeDecisionException::UNAVAILABLE, $e);
        }
    }

    // ── delegate seams (overridden by unit tests) ────────────────────

    /**
     * @template T of array
     * @param callable(): T $work
     * @return T
     */
    protected function inTransaction(callable $work): array
    {
        return TransactionManager::run($work);
    }

    protected function lockDispute(int $disputeId): ?DisputeCoreDTO
    {
        return DisputeRepository::lockForDecision($disputeId);
    }

    protected function storedDecision(int $disputeId): ?DisputeDecisionDTO
    {
        return DisputeDecisionRepository::findForDispute($disputeId);
    }

    /** @phpstan-return VoteRow|null */
    protected function currentDownvote(int $voteId): ?object
    {
        return DisputedDownvote::lock($this->votes, $voteId);
    }

    protected function isReviewHidden(int $voteId): bool
    {
        return $this->votes->isReviewHidden($voteId);
    }

    /**
     * @param array{dispute_id: int, decided_by: int, decision: string, vote_outcome: string, counted_voters: int, weight_uphold: float, weight_reject: float, quorum_met: bool, apply_penalty: bool, reason: string, vote_active: bool, vote_type: int, vote_text_hash: string} $row
     */
    protected function insertDecision(array $row): int
    {
        return DisputeDecisionRepository::insert($row);
    }

    /**
     * The decision is stored; nothing here can undo it. A job that could not
     * be queued is picked up by the reconcile sweep.
     *
     * @param array<string, mixed> $meta
     */
    protected function afterDecision(int $disputeId, int $decisionId, int $staffId, array $meta): void
    {
        DisputeRepository::invalidateDispute($disputeId);
        delete_transient(DisputeScheduler::WAITING_CACHE_KEY);
        AuditLogger::log('dispute_staff_decision', $disputeId, $meta, 'dispute', $staffId);

        try {
            $queued = DisputeNotificationService::enqueueAsync(self::CARRY_OUT_HOOK, [$decisionId]);
        } catch (\Throwable $e) {
            $queued = false;
        }
        if (!$queued) {
            Logger::error('[bcc-disputes] carry_out_not_queued', [
                'dispute_id'  => $disputeId,
                'decision_id' => $decisionId,
            ]);
        }
    }
}
