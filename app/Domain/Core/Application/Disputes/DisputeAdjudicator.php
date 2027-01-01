<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Application\Disputes;

use BCC\Core\Contracts\DisputeAdjudicationInterface;
use BCC\Trust\Core\Repositories\AdjudicationClaimRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\Vote\VoteJobDispatcher;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Services\DisputedDownvote;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Carries out the trust effect of a dispute: the downvote and the penalty.
 *
 * Both methods act only on a stored staff decision for exactly this result.
 * They read it themselves, inside their own transaction, so a caller that
 * got here another way changes nothing. The decision row also says whether
 * there is a penalty.
 *
 * When the downvote is already gone (its writer took it back or changed it,
 * or moderation removed it), there is nothing left to remove or keep:
 * nothing is changed, nobody is penalised, and the dispute is finished.
 *
 * @phpstan-import-type VoteRow from VoteRepository
 */
final class DisputeAdjudicator implements DisputeAdjudicationInterface
{
    private VoteRepository $voteRepository;
    private ScoreRepository $scoreRepository;
    private UserInfoRepository $userInfoRepository;
    private AdjudicationClaimRepository $claimRepository;

    public function __construct(
        VoteRepository              $voteRepository,
        ScoreRepository             $scoreRepository,
        UserInfoRepository          $userInfoRepository,
        ?AdjudicationClaimRepository $claimRepository = null
    ) {
        $this->voteRepository     = $voteRepository;
        $this->scoreRepository    = $scoreRepository;
        $this->userInfoRepository = $userInfoRepository;
        $this->claimRepository    = $claimRepository ?? new AdjudicationClaimRepository();
    }

    /**
     * The staff decision this call may carry out. First thing in the
     * transaction; holds the dispute row until it ends.
     *
     * @throws \RuntimeException when there is none, or it is about something else
     */
    private function decisionToCarryOut(
        int $disputeId,
        string $outcome,
        int $voteId,
        int $pageId,
        int $penalisedId
    ): DisputeDecisionDTO
    {
        $dispute  = DisputeRepository::lockForDecision($disputeId);
        $decision = DisputeDecisionRepository::findForDispute($disputeId);

        if ($dispute === null
            || $decision === null
            || $dispute->status !== $outcome
            || $decision->decision !== $outcome
            || $dispute->vote_id !== $voteId
            || $dispute->page_id !== $pageId
            || $penalisedId !== ($outcome === 'accepted' ? $dispute->voter_id : $dispute->reporter_id)
        ) {
            throw new \RuntimeException("no staff decision '{$outcome}' to carry out for this dispute");
        }

        return $decision;
    }

    /**
     * Staff may have hidden the review since they decided. Its downvote then
     * doesn't count, and nobody gets a penalty for it. A read that did not
     * run throws: nothing is carried out, and the sweep tries again.
     */
    private function penaltyApplies(DisputeDecisionDTO $decision, int $voteId): bool
    {
        return $decision->apply_penalty && !$this->voteRepository->isReviewHidden($voteId);
    }

    /**
     * Accept a dispute against a vote.
     *
     * Row-scoped: only the specific $voteId row is removed. Other
     * active votes by the same voter on the same page (different
     * categories) are preserved — the dispute was not about them.
     *
     * The legacy 'all_on_page' opt-in (bcc.trust.dispute_accepted_vote_scope
     * filter) was removed in M1.3 — it was a product-level landmine
     * (invalidating votes nobody reviewed) with no live
     * callers.
     */
    public function acceptVoteDispute(
        int $disputeId,
        int $voteId,
        int $pageId,
        int $voterId,
        int $resolvedBy
    ): bool {
        // Wrap the entire mutation in try/catch so any exception inside the
        // transaction (deadlock, FOR UPDATE timeout, DB restart) bubbles up
        // as a caller-visible failure. The idempotency claim is now INSIDE
        // the transaction, so ROLLBACK also rolls back the claim — no
        // explicit release needed on the exception path.
        try {
            $result = TransactionManager::run(function () use ($disputeId, $voteId, $pageId, $voterId): array {
                $decision = $this->decisionToCarryOut($disputeId, 'accepted', $voteId, $pageId, $voterId);

                // Claim INSIDE the transaction: a committed claim means a
                // committed mutation. Two concurrent callers serialise on
                // the wp_options UNIQUE key; the loser's INSERT IGNORE
                // returns 0 and we treat the call as a no-op success. A
                // reconcile retry firing while our mutation is still
                // in-flight will BLOCK on the UNIQUE key lock until our
                // COMMIT, then see the committed row and return 0 —
                // eliminating the "claim held but mutation not yet
                // applied" window that let the dispute plugin fire
                // reporter emails prematurely.
                if (!$this->claimRepository->claim($disputeId, 'accepted')) {
                    return ['claim_acquired' => false, 'removed' => null];
                }

                // Lock only the specific disputed row.
                $vote = DisputedDownvote::lock($this->voteRepository, $voteId);
                if ($vote === null) {
                    DisputeDecisionRepository::recordDownvoteResult($decision->id, DisputeDecisionDTO::DOWNVOTE_GONE);
                    return ['claim_acquired' => true, 'removed' => null];
                }
                $penalised = $this->penaltyApplies($decision, $voteId);

                // unique_voters is a per-page counter. Only decrement it when
                // the row we're removing is this voter's LAST active vote on
                // the page — otherwise they still count as a unique voter via
                // their remaining rows. Count BEFORE the delete excludes the
                // row we're about to remove so the check is correct either
                // way (row present → count excludes it; row already gone →
                // we never got here).
                $remainingCount = $this->voteRepository->countActiveForVoterOnPage(
                    $voterId,
                    $pageId,
                    $voteId
                );
                $decrementUnique = ($remainingCount === 0);

                // F-83: reverse the applied (velocity-capped) vested_weight,
                // not the raw `weight` column.
                $this->scoreRepository->reverseVoteDelta(
                    (int) $vote->page_id,
                    (int) ($vote->category_id ?? 0),
                    (float) $vote->vested_weight,
                    ((int) $vote->vote_type) === 1,
                    $decrementUnique
                );

                $this->voteRepository->deleteOneByDispute($voteId);
                $this->scoreRepository->flagForRecalculation($pageId);

                // Fraud penalty lives inside the transaction so the
                // vote removal and the voter's fraud increment either
                // both land or neither does. Previously this ran post-
                // commit — the vote was gone but a transient DB error
                // could swallow the penalty, leaving the voter
                // unpunished.
                if ($penalised) {
                    $this->userInfoRepository->incrementFraudScore($voterId, 5, 'accepted_dispute');
                    DisputeDecisionRepository::markPenaltyApplied($decision->id);
                }
                DisputeDecisionRepository::recordDownvoteResult($decision->id, DisputeDecisionDTO::DOWNVOTE_REMOVED);

                return ['claim_acquired' => true, 'removed' => $vote];
            });
        } catch (\Throwable $e) {
            // Transaction rolled back, the claim INSERT included, so a
            // reconcile retry can claim again.
            \BCC\Core\Log\Logger::error('[bcc-trust] acceptVoteDispute transaction failed', [
                'dispute_id' => $disputeId,
                'vote_id'    => $voteId,
                'page_id'    => $pageId,
                'voter_id'   => $voterId,
                'error'      => $e->getMessage(),
            ]);
            return false;
        }

        if (!$result['claim_acquired']) {
            // Another concurrent caller committed its claim + mutation
            // before us. Treat as a successful no-op — the concurrent
            // caller's own post-commit code will fire the side-effects,
            // and its committed claim row now proves the mutation is on
            // disk. A reconcile retry arriving here will short-circuit to
            // success and NOT fire duplicate emails.
            return true;
        }

        /** @var VoteRow|null $removed */
        $removed = $result['removed'];
        if ($removed === null) {
            $this->emitResolvedEvent($disputeId, $voteId, $pageId, 'accepted', $resolvedBy);
            return true;
        }

        $categoryId = (int) ($removed->category_id ?? 0);
        $this->invalidateAfterVoteRemoval($voterId, $pageId, $categoryId);
        $scoreAfter = $this->scoreRepository->getByPageId($pageId, $categoryId);

        AuditLogger::removeVote($pageId, [
            'dispute_id'      => $disputeId,
            'vote_id'         => $voteId,
            'voter_id'        => $voterId,
            'actor_id'        => $resolvedBy,
            'scope'           => 'row_only',
            'previous_vote'   => (int) $removed->vote_type,
            'previous_weight' => (float) $removed->weight,
            'categories'      => [$categoryId],
            'score_after'     => $scoreAfter ? $scoreAfter->getTotalScore() : null,
        ]);

        VoteJobDispatcher::dispatchRemoval($voterId, $pageId);

        // Synchronous authoritative recalculation so the trust score is
        // immediately correct after dispute resolution.  flagForRecalculation()
        // was set inside the transaction as a safety net — the 5-minute cron
        // will clear it even if this call fails.
        try {
            \BCC\Trust\Core\Plugin::instance()->voteService()->recalculateScore($pageId);
            \do_action('bcc_trust_score_recalculated', $pageId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] Synchronous recalc after dispute failed', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
            // Flag is already set — cron will retry within 5 minutes.
        }

        $this->emitResolvedEvent($disputeId, $voteId, $pageId, 'accepted', $resolvedBy);

        return true;
    }

    /**
     * Reject a dispute: the downvote stays.
     *
     * $quorumMet is part of bcc-core's interface. The stored decision has the
     * last word on the penalty, not this argument.
     */
    public function rejectVoteDispute(
        int $disputeId,
        int $voteId,
        int $pageId,
        int $reporterId,
        int $resolvedBy,
        bool $quorumMet
    ): bool {
        // The idempotency claim AND the penalty run inside a single
        // TransactionManager::run(): a committed claim means a committed
        // penalty. The prior layout — claim outside the tx, penalty inside —
        // let a reconcile retry arriving during a slow in-flight penalty
        // see the claim held, return true as "already done," and fire
        // reporter-result side effects before the fraud_score / reputation
        // deltas actually landed. Moving claim INSIDE closes that window.
        try {
            $result = TransactionManager::run(function () use ($disputeId, $voteId, $pageId, $reporterId): array {
                $decision = $this->decisionToCarryOut($disputeId, 'rejected', $voteId, $pageId, $reporterId);

                if (!$this->claimRepository->claim($disputeId, 'rejected')) {
                    return ['claim_acquired' => false, 'penalised' => false];
                }

                $gone = DisputedDownvote::lock($this->voteRepository, $voteId) === null;
                DisputeDecisionRepository::recordDownvoteResult(
                    $decision->id,
                    $gone ? DisputeDecisionDTO::DOWNVOTE_GONE : DisputeDecisionDTO::DOWNVOTE_KEPT
                );

                $penalised = !$gone && $this->penaltyApplies($decision, $voteId);
                if ($penalised) {
                    // Reputation penalty (-5 points) on the reporter's
                    // self-page (Architecture A). ensureSelfPage is idempotent
                    // and applyPenalty accumulates penalty_adjustment +
                    // recomputes total_score + reputation_tier inline. Both run
                    // inside the enclosing TransactionManager::run() so the
                    // penalty commits atomically with the idempotency claim.
                    $selfPageId = \BCC\Trust\Core\Plugin::instance()
                        ->memberSelfPageService()
                        ->ensureSelfPage($reporterId);
                    // The mail names the points only when a score row
                    // really changed, so only that is stored as "applied".
                    if ($this->scoreRepository->applyPenalty($selfPageId, -5) > 0) {
                        DisputeDecisionRepository::markPenaltyApplied($decision->id);
                    }

                    // Fraud score increment (+5, capped at 100). Delegates to
                    // UserInfoRepository::incrementFraudScore() which issues a
                    // single atomic UPDATE … SET fraud_score = LEAST(100,
                    // fraud_score + %d). Prior code was a read-modify-write
                    // that lost updates when two rejected disputes landed on
                    // the same reporter concurrently (both read 50, both
                    // wrote 55 — one +5 vanished). The atomic path uses
                    // InnoDB's per-row X-lock so concurrent callers serialise.
                    $this->userInfoRepository->incrementFraudScore($reporterId, 5, 'dispute_rejected');
                }

                return ['claim_acquired' => true, 'penalised' => $penalised];
            });
        } catch (\Throwable $e) {
            // Transaction rolled back — claim INSERT rolled back with it, so
            // future reconcile retries can re-claim. Returning false here is
            // critical: previously the hook-based path swallowed exceptions,
            // marking the dispute completed with no penalty applied.
            \BCC\Core\Log\Logger::error('[bcc-trust] rejectVoteDispute penalty failed', [
                'dispute_id'  => $disputeId,
                'reporter_id' => $reporterId,
                'error'       => $e->getMessage(),
            ]);
            return false;
        }

        if (!$result['claim_acquired']) {
            // Another concurrent caller committed the claim + penalty.
            // Treat as no-op success so reconcile retries do not fire
            // duplicate reporter-result side-effects.
            return true;
        }

        if ($result['penalised']) {
            AuditLogger::log('dispute_rejection_penalty', 0, [
                'reporter_id' => $reporterId,
                'dispute_id'  => $disputeId,
                'vote_id'     => $voteId,
                'page_id'     => $pageId,
                'actor_id'    => $resolvedBy,
            ], 'user', $reporterId);
        }

        $this->emitResolvedEvent($disputeId, $voteId, $pageId, 'rejected', $resolvedBy);

        return true;
    }

    private function invalidateAfterVoteRemoval(int $voterId, int $pageId, int $categoryId): void
    {
        $this->userInfoRepository->invalidateCache($voterId);
        $this->scoreRepository->invalidateCache($pageId, $categoryId);
        wp_cache_delete("page_vote_stats_{$pageId}", 'bcc_trust_votes');

        do_action('bcc_trust_vote_removed', $voterId, $pageId, $categoryId);
        do_action('bcc_trust_vote_changed', $voterId, $pageId, $categoryId, 'removed');
    }

    private function emitResolvedEvent(
        int $disputeId,
        int $voteId,
        int $pageId,
        string $outcome,
        int $actorId
    ): void {
        do_action('bcc.domain.dispute_resolved', [
            'dispute_id'  => $disputeId,
            'vote_id'     => $voteId,
            'page_id'     => $pageId,
            'outcome'     => $outcome,
            'actor_id'    => $actorId,
            'occurred_at' => gmdate('c'),
        ]);
    }
}
