<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\PushPayload;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Services\DisputeResultMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';

/** The words the owner approved, and when each of them is true. */
final class DisputeResultMailTest extends TestCase
{
    private const POINTS = 'This also cost you 5 points.';

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> decision, vote, to the page owner, to the voter */
    public static function results(): array
    {
        return [
            'removed, confirmed' => ['accepted', 'passed',
                'Members voted that the downvote was unfair, and BCC staff confirmed it. The downvote has been removed and no longer counts for your page.',
                'A page owner disputed a downvote you gave. Members voted that it was unfair, and BCC staff confirmed it. Your downvote has been removed.'],
            'removed, overruled' => ['accepted', 'failed',
                'Members voted to keep the downvote, but BCC staff looked at the case and decided it was unfair. The downvote has been removed and no longer counts for your page.',
                'A page owner disputed a downvote you gave. Members voted to keep it, but BCC staff looked at the case and decided it was unfair. Your downvote has been removed.'],
            'removed, no clear vote' => ['accepted', 'inconclusive',
                'The vote on your dispute had no clear result, so BCC staff decided. The downvote has been removed and no longer counts for your page.',
                'A page owner disputed a downvote you gave. The vote had no clear result, so BCC staff decided. Your downvote has been removed.'],
            'stays, confirmed' => ['rejected', 'failed',
                'Members voted to keep the downvote, and BCC staff confirmed it. The downvote stays on your page.',
                'A page owner disputed a downvote you gave. Members voted to keep it, and BCC staff confirmed it. Your downvote stays.'],
            'stays, overruled' => ['rejected', 'passed',
                'Members voted to remove the downvote, but BCC staff looked at the case and decided to keep it. The downvote stays on your page.',
                'A page owner disputed a downvote you gave. Members voted to remove it, but BCC staff looked at the case and decided to keep it. Your downvote stays.'],
            'stays, never voted' => ['rejected', 'none',
                'The vote on your dispute had no clear result, so BCC staff decided. The downvote stays on your page.',
                'A page owner disputed a downvote you gave. The vote had no clear result, so BCC staff decided. Your downvote stays.'],
            'no decision' => ['timeout_no_quorum', 'inconclusive',
                "The vote on your dispute had no clear result, and BCC staff made no decision either. The downvote stays on your page. You didn't lose any points, and you can open a new dispute.",
                'A page owner disputed a downvote you gave. There was no decision, so your downvote stays.'],
        ];
    }

    #[DataProvider('results')]
    public function testEachResultSaysWhoDecided(string $decision, string $vote, string $reporter, string $voter): void
    {
        $row = self::decision($decision, $vote);

        self::assertSame($reporter, DisputeResultMail::forReporter($decision, $row, false)['body']);
        self::assertSame($voter, DisputeResultMail::forVoter($decision, $row, false)['body'] ?? null);
    }

    /** The same sentences about a review of a member, who has a profile and no page. */
    #[DataProvider('results')]
    public function testAReviewOfAMemberIsNotCalledAPage(string $decision, string $vote, string $reporter, string $voter): void
    {
        $row = self::decision($decision, $vote);

        self::assertSame(str_replace('your page', 'your profile', $reporter), DisputeResultMail::forReporter($decision, $row, true)['body']);
        self::assertSame(str_replace('A page owner', 'The member you reviewed', $voter), DisputeResultMail::forVoter($decision, $row, true)['body'] ?? null);
    }

    public function testThePointsAreNamedOnlyWhenTheyWereTaken(): void
    {
        $taken = self::decision('rejected', 'failed', '2026-12-10 10:00:00');
        self::assertStringEndsWith(' ' . self::POINTS, DisputeResultMail::forReporter('rejected', $taken, false)['body']);
        self::assertStringNotContainsString('points', DisputeResultMail::forVoter('rejected', $taken, false)['body'] ?? '');

        // Chosen, but no score row changed.
        $chosen = self::decision('rejected', 'failed');
        self::assertStringNotContainsString(self::POINTS, DisputeResultMail::forReporter('rejected', $chosen, false)['body']);

        // Accepted: that penalty is not the page owner's.
        $accepted = self::decision('accepted', 'passed', '2026-12-10 10:00:00');
        self::assertStringNotContainsString(self::POINTS, DisputeResultMail::forReporter('accepted', $accepted, false)['body']);
    }

    public function testADownvoteThatWasAlreadyGone(): void
    {
        foreach (['accepted', 'rejected', 'timeout_no_quorum'] as $decision) {
            $row  = self::decision($decision, 'inconclusive', null, 'gone');
            $mail = DisputeResultMail::forReporter($decision, $row, false);

            self::assertSame('[BCC] Your dispute is closed, the downvote is already gone', $mail['subject']);
            self::assertSame("The member who gave the downvote took it back or changed it before BCC staff's decision was carried out. Nothing is left to decide, and you didn't lose any points.", $mail['body']);
            self::assertNull(DisputeResultMail::forVoter($decision, $row, false));
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function withoutDecision(): array
    {
        return [
            'accepted' => ['accepted', 'Your dispute was accepted. The downvote was removed.', 'Your downvote has been removed.'],
            'rejected' => ['rejected', 'Your dispute was reviewed. The downvote stays.', 'Your downvote stays.'],
            'timeout'  => ['timeout_no_quorum', 'No decision on your dispute. The downvote stays.', 'There was no decision, so your downvote stays.'],
        ];
    }

    #[DataProvider('withoutDecision')]
    public function testAnOldResultDoesNotSayWhoDecided(string $status, string $reporter, string $voter): void
    {
        self::assertSame($reporter, DisputeResultMail::forReporter($status, null, false)['body']);
        self::assertSame("A page owner disputed a downvote you gave. {$voter}", DisputeResultMail::forVoter($status, null, false)['body'] ?? null);
        self::assertSame($reporter, PushPayload::forDisputeOutcome(1, ['dispute_id' => 42, 'outcome' => $status])['body']);
    }

    public function testThePushForAGoneDownvoteStaysNeutral(): void
    {
        self::assertSame(
            'A dispute you reported was resolved.',
            PushPayload::forDisputeOutcome(1, ['dispute_id' => 42, 'outcome' => 'downvote_gone'])['body']
        );
    }

    private static function decision(string $decision, string $vote, ?string $penaltyAt = null, ?string $downvote = null): DisputeDecisionDTO
    {
        return new DisputeDecisionDTO(7, 42, 1, '2026-12-10 10:00:00', $decision, $vote, 12, true, $penaltyAt, $downvote, 'internal reason');
    }
}
