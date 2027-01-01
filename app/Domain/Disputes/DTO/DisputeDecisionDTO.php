<?php

namespace BCC\Trust\Disputes\DTO;

use BCC\Trust\Disputes\Domain\DisputeStatus;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One stored staff decision (a `bcc_dispute_decisions` row).
 *
 * Trust-critical: the dispute's result, the penalty and the mails are all
 * read from here, so every field is validated on the way out of the database.
 */
final class DisputeDecisionDTO
{
    /** Carried out: this dispute removed the downvote. */
    public const DOWNVOTE_REMOVED = 'removed';
    /** Carried out: the downvote stays. */
    public const DOWNVOTE_KEPT    = 'kept';
    /** Nothing to remove or keep: its writer had taken it back or changed it, or moderation had removed it. */
    public const DOWNVOTE_GONE    = 'gone';

    /** The poll's result, or 'none' for a dispute that never had a vote. */
    public const VOTE_OUTCOMES = ['passed', 'failed', 'inconclusive', 'none'];

    public function __construct(
        public readonly int     $id,
        public readonly int     $dispute_id,
        public readonly int     $decided_by,
        public readonly string  $decided_at,
        /** One of DisputeStatus::STAFF_DECISIONS. */
        public readonly string  $decision,
        public readonly string  $vote_outcome,
        public readonly int     $counted_voters,
        public readonly bool    $apply_penalty,
        /** Set only when a penalty was really carried out. */
        public readonly ?string $penalty_applied_at,
        /** One of the DOWNVOTE_* values; null until the decision is carried out. */
        public readonly ?string $downvote_result,
        public readonly string  $reason,
    ) {
        $dto = 'DisputeDecisionDTO';
        DTOAssert::positiveInt($id,         $dto, 'id');
        DTOAssert::positiveInt($dispute_id, $dto, 'dispute_id');
        DTOAssert::positiveInt($decided_by, $dto, 'decided_by');
        DTOAssert::datetime($decided_at,    $dto, 'decided_at');
        DTOAssert::enum($decision, DisputeStatus::STAFF_DECISIONS, $dto, 'decision');
        DTOAssert::enum($vote_outcome, self::VOTE_OUTCOMES, $dto, 'vote_outcome');
        DTOAssert::nonNegativeInt($counted_voters, $dto, 'counted_voters');
        DTOAssert::nullableDatetime($penalty_applied_at, $dto, 'penalty_applied_at');
        if ($downvote_result !== null) {
            DTOAssert::enum($downvote_result, [self::DOWNVOTE_REMOVED, self::DOWNVOTE_KEPT, self::DOWNVOTE_GONE], $dto, 'downvote_result');
        }
    }

    /** Did the members' vote have a clear result at all? */
    public function voteWasClear(): bool
    {
        return $this->vote_outcome === 'passed' || $this->vote_outcome === 'failed';
    }

    /** Did staff confirm what the members voted for? */
    public function confirmsVote(): bool
    {
        return self::confirms($this->decision, $this->vote_outcome);
    }

    public static function confirms(string $decision, string $voteOutcome): bool
    {
        return ($decision === DisputeStatus::ACCEPTED && $voteOutcome === 'passed')
            || ($decision === DisputeStatus::REJECTED && $voteOutcome === 'failed');
    }
}
