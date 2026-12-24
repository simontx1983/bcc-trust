<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The words of the two result mails.
 *
 * They say who decided: members and staff, staff against the members, or
 * staff alone because the vote had no clear result. They never give a count
 * and never pass on the reason staff wrote.
 *
 * A dispute that ended before staff confirmed results has no decision row.
 * Its mail only says what happened, not who decided.
 */
final class DisputeResultMail
{
    private const POINTS = ' This also cost you 5 points.';

    /**
     * To the member who opened the dispute: the page's owner, or the member
     * the review is about.
     *
     * @return array{subject: string, body: string}
     */
    public static function forReporter(string $outcome, ?DisputeDecisionDTO $decision, bool $aboutMember): array
    {
        $yours = $aboutMember ? 'your profile' : 'your page';

        if ($decision?->downvote_result === DisputeDecisionDTO::DOWNVOTE_GONE) {
            return [
                'subject' => '[BCC] Your dispute is closed, the downvote is already gone',
                'body'    => "The member who gave the downvote took it back or changed it before BCC staff's decision was carried out. "
                    . "Nothing is left to decide, and you didn't lose any points.",
            ];
        }

        if ($outcome === DisputeStatus::ACCEPTED) {
            return [
                'subject' => '[BCC] Your dispute was accepted, the downvote was removed',
                'body'    => match (self::whoDecided($decision)) {
                    'confirmed' => 'Members voted that the downvote was unfair, and BCC staff confirmed it. The downvote has been removed and no longer counts for ' . $yours . '.',
                    'overruled' => 'Members voted to keep the downvote, but BCC staff looked at the case and decided it was unfair. The downvote has been removed and no longer counts for ' . $yours . '.',
                    'staff'     => 'The vote on your dispute had no clear result, so BCC staff decided. The downvote has been removed and no longer counts for ' . $yours . '.',
                    default     => 'Your dispute was accepted. The downvote was removed.',
                },
            ];
        }

        if ($outcome === DisputeStatus::TIMEOUT_NO_QUORUM) {
            return [
                'subject' => '[BCC] No decision on your dispute, the downvote stays',
                'body'    => $decision !== null
                    ? "The vote on your dispute had no clear result, and BCC staff made no decision either. The downvote stays on {$yours}. You didn't lose any points, and you can open a new dispute."
                    : 'No decision on your dispute. The downvote stays.',
            ];
        }

        // The points are named only when they were really taken.
        $points = $decision?->penalty_applied_at !== null ? self::POINTS : '';

        return [
            'subject' => '[BCC] Your dispute was reviewed, the downvote stays',
            'body'    => match (self::whoDecided($decision)) {
                'confirmed' => 'Members voted to keep the downvote, and BCC staff confirmed it. The downvote stays on ' . $yours . '.',
                'overruled' => 'Members voted to remove the downvote, but BCC staff looked at the case and decided to keep it. The downvote stays on ' . $yours . '.',
                'staff'     => 'The vote on your dispute had no clear result, so BCC staff decided. The downvote stays on ' . $yours . '.',
                default     => 'Your dispute was reviewed. The downvote stays.',
            } . $points,
        ];
    }

    /**
     * To the member who gave the downvote, or null when there is nothing to
     * tell: they took it back or changed it themselves.
     *
     * @return array{subject: string, body: string}|null
     */
    public static function forVoter(string $outcome, ?DisputeDecisionDTO $decision, bool $aboutMember): ?array
    {
        if ($decision?->downvote_result === DisputeDecisionDTO::DOWNVOTE_GONE) {
            return null;
        }

        $opening = self::whoDisputed($aboutMember) . ' ';

        if ($outcome === DisputeStatus::ACCEPTED) {
            return [
                'subject' => '[BCC] Your downvote was removed after a dispute',
                'body'    => $opening . match (self::whoDecided($decision)) {
                    'confirmed' => 'Members voted that it was unfair, and BCC staff confirmed it. Your downvote has been removed.',
                    'overruled' => 'Members voted to keep it, but BCC staff looked at the case and decided it was unfair. Your downvote has been removed.',
                    'staff'     => 'The vote had no clear result, so BCC staff decided. Your downvote has been removed.',
                    default     => 'Your downvote has been removed.',
                },
            ];
        }

        return [
            'subject' => '[BCC] Your downvote stays after a dispute',
            'body'    => $opening . ($outcome === DisputeStatus::TIMEOUT_NO_QUORUM
                ? 'There was no decision, so your downvote stays.'
                : match (self::whoDecided($decision)) {
                    'confirmed' => 'Members voted to keep it, and BCC staff confirmed it. Your downvote stays.',
                    'overruled' => 'Members voted to remove it, but BCC staff looked at the case and decided to keep it. Your downvote stays.',
                    'staff'     => 'The vote had no clear result, so BCC staff decided. Your downvote stays.',
                    default     => 'Your downvote stays.',
                }),
        ];
    }

    /** Only the page's owner, or the reviewed member, can open a dispute. */
    public static function whoDisputed(bool $aboutMember): string
    {
        return ($aboutMember ? 'The member you reviewed' : 'A page owner') . ' disputed a downvote you gave.';
    }

    /** @return 'confirmed'|'overruled'|'staff'|'unknown' */
    private static function whoDecided(?DisputeDecisionDTO $decision): string
    {
        return match (true) {
            $decision === null        => 'unknown',
            !$decision->voteWasClear() => 'staff',
            $decision->confirmsVote() => 'confirmed',
            default                   => 'overruled',
        };
    }
}
