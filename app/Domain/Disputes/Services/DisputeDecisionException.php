<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A staff decision that was refused. Nothing was stored.
 *
 * `kind` is stable: DisputeController maps it to the REST error, DisputeAdmin
 * to its notice. The message is for the staff member and never says which
 * check matched.
 */
final class DisputeDecisionException extends \RuntimeException
{
    public const NOT_FOUND            = 'not_found';
    public const VOTE_STILL_OPEN      = 'vote_still_open';
    public const OWN_CASE             = 'own_case';
    public const ALREADY_RESOLVED     = 'already_resolved';
    public const REASON_REQUIRED      = 'reason_required';
    public const DOWNVOTE_CHANGED     = 'downvote_changed';
    public const CLEAR_RESULT         = 'clear_result';
    public const PENALTY_NOT_POSSIBLE = 'penalty_not_possible';
    public const REVIEW_HIDDEN        = 'review_hidden';
    public const UNAVAILABLE          = 'unavailable';

    private const MESSAGES = [
        self::NOT_FOUND            => 'Dispute not found.',
        self::VOTE_STILL_OPEN      => 'Members are still voting on this dispute. Staff decide when the vote is closed.',
        self::OWN_CASE             => "You can't decide this case. Another administrator has to.",
        self::ALREADY_RESOLVED     => 'This dispute was already decided. The first decision stands.',
        self::REASON_REQUIRED      => 'Write a reason of up to 1000 characters. It is needed when the members\' vote had no clear result, or when you decide differently.',
        self::DOWNVOTE_CHANGED     => 'The downvote changed since you opened this case. Look at it again, then decide.',
        self::CLEAR_RESULT         => 'The members\' vote had a clear result, so "No decision" is not possible.',
        self::PENALTY_NOT_POSSIBLE => 'There is no penalty with "No decision".',
        self::REVIEW_HIDDEN        => "This review is hidden now. Its downvote doesn't count, so nobody gets a penalty.",
        self::UNAVAILABLE          => 'Something needed for this decision could not be checked, so nothing was stored. Please try again.',
    ];

    /** @param array<string, mixed> $data What the staff member needs to try again. */
    public function __construct(
        public readonly string $kind,
        ?\Throwable $previous = null,
        public readonly array $data = []
    ) {
        parent::__construct(self::messageFor($kind), 0, $previous);
    }

    public static function messageFor(string $kind): string
    {
        return self::MESSAGES[$kind] ?? self::MESSAGES[self::UNAVAILABLE];
    }
}
