<?php
/**
 * Vote Eligibility Exception
 *
 * Thrown by VoteEligibilityChecker when a vote must be rejected before any
 * writes occur. Controllers should catch this and return a 403 response.
 *
 * Separate from \Exception so callers can distinguish eligibility failures
 * (user error, return 403) from unexpected runtime errors (return 500).
 *
 * @package BCC\Trust\Core\Exceptions
 * @version 1.0.0
 */

namespace BCC\Trust\Core\Exceptions;

use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Disputes\Repositories\DisputeRepository;

if (!defined('ABSPATH')) {
    exit;
}

class VoteEligibilityException extends \RuntimeException
{
    /**
     * F-391: the exception CODE of a refusal by a rate limit (the daily
     * downvote cap, the general vote limit), as opposed to an eligibility
     * rule. Callers answer it with bcc_rate_limited 429, not 403: the
     * RateLimiter recorded the denial, so the REST Envelope adds the time
     * left (Retry-After, retry_after_seconds).
     */
    public const RATE_LIMITED = 429;

    /**
     * The exception CODE of {@see downvoteAfterDispute()}. The review route
     * sends it to clients as error.data.reason, because other refusals share
     * bcc_forbidden and clients don't read the message.
     */
    public const DOWNVOTE_AFTER_DISPUTE = 4031;

    /** The exception CODES of the other rules that apply to a downvote only. */
    public const TIER_REQUIRED         = 4032;
    public const VERIFICATION_REQUIRED = 4033;
    public const POINTS_REQUIRED       = 4034;

    /** The exception CODES of what a dispute about the member's review stops, whatever the grade. */
    public const REVIEW_DISPUTED       = 4035;
    public const REVIEW_WAIT           = 4036;

    /** The exception CODE of a deletion the member has to confirm: it ends a dispute. */
    public const DELETION_ENDS_DISPUTE = 4037;

    /** Set by {@see pointsRequired()} only. */
    public ?VotingPointsDTO $points = null;

    /** Set by {@see reviewWait()} only: ISO 8601 UTC. */
    public ?string $nextActionAt = null;

    /** The machine word for this refusal, or null when it has none. */
    public function reason(): ?string
    {
        return match ($this->getCode()) {
            self::DOWNVOTE_AFTER_DISPUTE => 'downvote_after_dispute',
            self::TIER_REQUIRED          => 'tier_required',
            self::VERIFICATION_REQUIRED  => 'verification_required',
            self::POINTS_REQUIRED        => 'points_required',
            self::REVIEW_DISPUTED,
            self::DELETION_ENDS_DISPUTE  => 'review_disputed',
            self::REVIEW_WAIT            => 'review_wait',
            default                      => null,
        };
    }

    /**
     * Too few points earned on BCC. The message stays general: clients say it
     * from the reason and the two numbers.
     */
    public static function pointsRequired(VotingPointsDTO $points): self
    {
        $refusal         = new self('Review could not be cast.', self::POINTS_REQUIRED);
        $refusal->points = $points;

        return $refusal;
    }

    /** The member's earlier downvote on this page was found unfair. */
    public static function downvoteAfterDispute(): self
    {
        return new self(
            "You can't downvote this page again. BCC staff decided your earlier downvote was unfair.",
            self::DOWNVOTE_AFTER_DISPUTE
        );
    }

    /** Nothing about a disputed review changes until the dispute ends. */
    public static function reviewDisputed(): self
    {
        return new self(
            "This review is disputed, so it can't be changed until the dispute ends.",
            self::REVIEW_DISPUTED
        );
    }

    /**
     * The member deleted a disputed review of this page. Clients say the date
     * in the reader's own time; the message carries it for the others.
     *
     * @param int $until unix time
     */
    public static function reviewWait(int $until): self
    {
        $refusal = new self(
            'You deleted a disputed review here. You can write a new one from ' . gmdate('F j, Y, H:i', $until) . ' UTC.',
            self::REVIEW_WAIT
        );
        $refusal->nextActionAt = gmdate('Y-m-d\TH:i:s\Z', $until);

        return $refusal;
    }

    public static function deletionEndsDispute(): self
    {
        return new self(
            'This review is disputed. If you delete it, the dispute ends, and you can write a new review here after '
                . DisputeRepository::REVIEW_WAIT_DAYS . ' days.',
            self::DELETION_ENDS_DISPUTE
        );
    }
}
