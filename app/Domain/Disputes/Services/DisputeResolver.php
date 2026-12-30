<?php

namespace BCC\Trust\Disputes\Services;

use BCC\Core\Contracts\DisputeAdjudicationInterface;
use BCC\Core\Log\Logger as CoreLogger;
use BCC\Core\ServiceLocator;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Carries out a stored staff decision.
 *
 * It takes the decision's id and nothing else: the result, the penalty, who
 * decided and whom it concerns are all read from the database, so a queued
 * job can't bring its own result.
 */
class DisputeResolver
{
    /**
     * The mail and push word for "its writer had already taken the downvote
     * back or changed it". Never stored as a dispute status.
     */
    public const OUTCOME_DOWNVOTE_GONE = 'downvote_gone';

    /**
     * @return bool true when the dispute is finished. False leaves it for the
     *              reconcile sweep, or means there was nothing to do (already
     *              carried out, or dismissed in the meantime).
     */
    public function carryOut(int $decisionId): bool
    {
        try {
            $decision = DisputeDecisionRepository::find($decisionId);
            $dispute  = $decision !== null ? DisputeRepository::getDisputeById($decision->dispute_id) : null;
        } catch (\Throwable $e) {
            CoreLogger::error('[bcc-disputes] carry_out_decision_unreadable', [
                'decision_id' => $decisionId,
                'error'       => $e->getMessage(),
            ]);
            return false;
        }
        if ($decision === null || $dispute === null) {
            // The page or the account was deleted, and the decision with it.
            CoreLogger::warning('[bcc-disputes] carry_out_without_decision', ['decision_id' => $decisionId]);
            return false;
        }

        $disputeId = $decision->dispute_id;
        $outcome   = $decision->decision;

        // Before the status moves: without the trust engine nothing could be
        // carried out, and a waiting dispute is the better place to wait.
        if (!ServiceLocator::hasRealService(DisputeAdjudicationInterface::class)) {
            CoreLogger::error('[bcc-disputes] trust_adjudication_service_unavailable', [
                'dispute_id' => $disputeId,
                'outcome'    => $outcome,
            ]);
            return false;
        }

        // Moves only a dispute that waits for staff AND has this decision, so
        // two jobs can't both go on. The transaction is left open on success.
        $txn = DisputeRepository::beginResolveTransaction($disputeId, $decisionId);

        if ($txn['db_error']) {
            CoreLogger::error('[bcc-disputes] resolve_rollback', [
                'dispute_id' => $disputeId,
                'outcome'    => $outcome,
                'step'       => 'status_update',
                'db_error'   => $txn['db_error'],
            ]);
            return false;
        }
        if ($txn['race']) {
            CoreLogger::info('[bcc-disputes] resolve_race_skipped', [
                'dispute_id' => $disputeId,
                'outcome'    => $outcome,
            ]);
            return false;
        }
        // A false return means MySQL rolled the status change back at commit
        // time: the dispute still waits, and the sweep picks it up.
        if (!DisputeRepository::commitTransaction()) {
            CoreLogger::error('[bcc-disputes] resolve_commit_failed', [
                'dispute_id' => $disputeId,
                'outcome'    => $outcome,
            ]);
            return false;
        }

        DisputeRepository::invalidateDispute($disputeId);

        $adjudicated = $this->adjudicate(
            $disputeId,
            $dispute->vote_id,
            $dispute->page_id,
            $dispute->voter_id,
            $dispute->reporter_id,
            $outcome,
            $decision->decided_by,
            $decision->apply_penalty
        );

        if (!$adjudicated) {
            DisputeRepository::setAdjudicationStatus($disputeId, 'failed');
            CoreLogger::error('[bcc-disputes] trust_adjudication_failed', [
                'dispute_id' => $disputeId,
                'vote_id'    => $dispute->vote_id,
                'outcome'    => $outcome,
                'action'     => 'marked_for_reconciliation',
            ]);
            return false;
        }

        return $this->complete($disputeId, pageId: $dispute->page_id, reporterId: $dispute->reporter_id, voterId: $dispute->voter_id, outcome: $outcome);
    }

    /**
     * Remove or keep the downvote, and the penalty if the decision has one.
     * Also the reconcile sweep's retry. Never throws; safe to repeat.
     */
    public function adjudicate(
        int $disputeId,
        int $voteId,
        int $pageId,
        int $voterId,
        int $reporterId,
        string $outcome,
        int $decidedBy,
        bool $applyPenalty
    ): bool {
        try {
            if ($outcome === DisputeStatus::TIMEOUT_NO_QUORUM) {
                // "No decision" changes nothing, so the trust engine isn't
                // called: no penalty, no score change, no resolved event.
                $this->recordDownvoteState($disputeId, $voteId);
                return true;
            }

            $adjudicator = ServiceLocator::resolveDisputeAdjudication();

            return $outcome === DisputeStatus::ACCEPTED
                ? $adjudicator->acceptVoteDispute($disputeId, $voteId, $pageId, $voterId, $decidedBy)
                : $adjudicator->rejectVoteDispute($disputeId, $voteId, $pageId, $reporterId, $decidedBy, $applyPenalty);
        } catch (\Throwable $e) {
            CoreLogger::error('[bcc-disputes] adjudication_exception', [
                'dispute_id' => $disputeId,
                'outcome'    => $outcome,
                'error'      => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Mark the dispute finished and tell the two people it is about.
     *
     * The status is written and read back BEFORE anything goes out: if it
     * didn't stick, the sweep repeats the whole step, and the mails go then.
     */
    public function complete(int $disputeId, int $pageId, int $reporterId, int $voterId, string $outcome): bool
    {
        if (!DisputeRepository::setAdjudicationStatus($disputeId, 'completed')) {
            CoreLogger::error('[bcc-disputes] resolve_status_write_returned_false', ['dispute_id' => $disputeId]);
            return false;
        }
        $stored = DisputeRepository::getAdjudicationStatus($disputeId);
        if ($stored !== 'completed') {
            CoreLogger::error('[bcc-disputes] resolve_status_write_failed', [
                'dispute_id'    => $disputeId,
                'actual_status' => $stored,
            ]);
            return false;
        }

        if ($this->downvoteWasGone($disputeId)) {
            $outcome = self::OUTCOME_DOWNVOTE_GONE;
        }

        // A lost reporter mail is found again by the sweep
        // (resolved_notified_at stays NULL).
        $this->enqueueMail('bcc_disputes_email_reporter_result', [$disputeId, $reporterId, $outcome]);

        // Courtesy notice, no retry. Someone who took the downvote back
        // themselves gets none: nothing was removed or kept.
        if ($outcome !== self::OUTCOME_DOWNVOTE_GONE) {
            $this->enqueueMail('bcc_disputes_email_voter_result', [$disputeId, $voterId, $outcome, $pageId]);
        }

        return true;
    }

    /** For "no decision": was there still a downvote when it was carried out? */
    private function recordDownvoteState(int $disputeId, int $voteId): void
    {
        TransactionManager::run(static function () use ($disputeId, $voteId): bool {
            $decision = DisputeDecisionRepository::findForDispute($disputeId);
            if ($decision === null) {
                throw new \RuntimeException('the staff decision is missing');
            }
            $downvote = DisputedDownvote::lock(new VoteRepository(), $voteId);
            DisputeDecisionRepository::recordDownvoteResult(
                $decision->id,
                $downvote === null ? DisputeDecisionDTO::DOWNVOTE_GONE : DisputeDecisionDTO::DOWNVOTE_KEPT
            );
            return true;
        });
    }

    /** The mail reads the decision again; unreadable here only changes the push text. */
    private function downvoteWasGone(int $disputeId): bool
    {
        try {
            return DisputeDecisionRepository::findForDispute($disputeId)?->downvote_result === DisputeDecisionDTO::DOWNVOTE_GONE;
        } catch (\Throwable) {
            return false; // Logged by the read.
        }
    }

    /** @param array{0: int, 1: int, 2: string, 3?: int} $args dispute, member, outcome, page */
    private function enqueueMail(string $hook, array $args): void
    {
        try {
            $queued = DisputeNotificationService::enqueueAsync($hook, $args);
        } catch (\Throwable $e) {
            $queued = false;
        }
        if (!$queued) {
            CoreLogger::error('[bcc-disputes] result_mail_not_queued', [
                'hook'       => $hook,
                'dispute_id' => $args[0],
                'user_id'    => $args[1],
            ]);
        }
    }
}
