<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\Services\DisputedDownvote;
use BCC\Trust\Disputes\Services\DisputeDecisionException;
use BCC\Trust\Rank\Support\RankScoringConfig;
use BCC\Trust\Tests\Stubs\InMemoryBallotRepository;
use BCC\Trust\Tests\Stubs\InMemoryPollRepository;
use BCC\Trust\Tests\Stubs\RankUnitWpFakes;
use BCC\Trust\Tests\Stubs\StubClusterFindingsRepository;
use BCC\Trust\Tests\Stubs\StubPageOwnerResolver;
use BCC\Trust\Tests\Stubs\TestableDisputeConflictCheck;
use BCC\Trust\Tests\Stubs\TestableDisputeDecisionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
require_once __DIR__ . '/../Stubs/poll-engine-stubs.php';
require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';
require_once __DIR__ . '/../Stubs/dispute-decision-stubs.php';

/**
 * Staff decide every dispute, once, and only when everything could be
 * checked. A refusal stores nothing and queues nothing.
 */
final class DisputeDecisionServiceTest extends TestCase
{
    private const DISPUTE = 42;
    private const STAFF   = 1;

    private InMemoryPollRepository $polls;
    private InMemoryBallotRepository $ballots;
    private TestableDisputeConflictCheck $conflicts;
    private TestableDisputeDecisionService $service;

    protected function setUp(): void
    {
        RankUnitWpFakes::reset();
        $this->polls     = new InMemoryPollRepository();
        $this->ballots   = new InMemoryBallotRepository();
        $this->conflicts = new TestableDisputeConflictCheck(
            $this->ballots,
            new StubClusterFindingsRepository(),
            new StubPageOwnerResolver()
        );
        $this->service = new TestableDisputeDecisionService(
            (new \ReflectionClass(VoteRepository::class))->newInstanceWithoutConstructor(),
            $this->polls,
            $this->ballots,
            RankScoringConfig::fromDefaultFile(),
            $this->conflicts
        );
        $this->service->dispute  = self::dispute('awaiting_staff');
        $this->service->downvote = self::downvote('Never answers');
    }

    // ── what is stored ───────────────────────────────────────────────

    public function testConfirmingAClearVoteNeedsNoReasonAndCarriesThePenalty(): void
    {
        $this->vote('passed', for: 10, against: 2);

        self::assertSame(7, $this->decide('accepted'));

        $row = $this->service->inserted[0];
        self::assertSame(self::STAFF, $row['decided_by']);
        self::assertSame('accepted', $row['decision']);
        self::assertSame('passed', $row['vote_outcome']);
        self::assertSame(12, $row['counted_voters']);
        self::assertSame(10.0, $row['weight_uphold']);
        self::assertSame(2.0, $row['weight_reject']);
        self::assertTrue($row['quorum_met']);
        self::assertTrue($row['apply_penalty']);
        self::assertTrue($row['vote_active']);
        self::assertSame([7], $this->service->queued);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function overrulings(): array
    {
        return [
            'members voted remove, staff keep' => ['passed', 'rejected'],
            'members voted keep, staff remove' => ['failed', 'accepted'],
            'no clear result, staff remove'    => ['inconclusive', 'accepted'],
            'no clear result, staff keep'      => ['inconclusive', 'rejected'],
            'no clear result, no decision'     => ['inconclusive', 'timeout_no_quorum'],
        ];
    }

    #[DataProvider('overrulings')]
    public function testADecisionThatDoesNotConfirmNeedsAReasonAndHasNoPenaltyByItself(string $vote, string $decision): void
    {
        $this->vote($vote);

        $this->assertRefused(DisputeDecisionException::REASON_REQUIRED, fn () => $this->decide($decision, "  \r\n "));

        $this->decide($decision, 'Looked at both sides.');
        self::assertFalse($this->service->inserted[0]['apply_penalty']);
        self::assertSame('Looked at both sides.', $this->service->inserted[0]['reason']);
    }

    public function testStaffCanTurnThePenaltyOffAndOn(): void
    {
        $this->vote('failed', against: 12);
        $this->decide('rejected', '', false);
        self::assertFalse($this->service->inserted[0]['apply_penalty']);

        $this->decide('accepted', 'Clear abuse.', true);
        self::assertTrue($this->service->inserted[1]['apply_penalty']);
    }

    public function testEnoughVotersWithoutAMajorityStillIsNoClearResult(): void
    {
        $this->vote('inconclusive', for: 6, against: 6);

        $this->decide('rejected', 'Looked at both sides.');

        self::assertTrue($this->service->inserted[0]['quorum_met']);
        self::assertFalse($this->service->inserted[0]['apply_penalty']);
    }

    public function testOnlyCountedVotesAreCounted(): void
    {
        $this->vote('passed', for: 10, notCounted: 5);

        $this->decide('accepted');

        self::assertSame(10, $this->service->inserted[0]['counted_voters']);
    }

    public function testADisputeWithoutAVoteCanBeDecided(): void
    {
        $this->assertRefused(DisputeDecisionException::REASON_REQUIRED, fn () => $this->decide('accepted'));

        $this->decide('timeout_no_quorum', 'Nobody voted.');

        self::assertSame('none', $this->service->inserted[0]['vote_outcome']);
        self::assertFalse($this->service->inserted[0]['apply_penalty']);
    }

    // ── refusals ─────────────────────────────────────────────────────

    public function testNoDecisionIsRefusedAfterAClearVote(): void
    {
        foreach (['passed', 'failed'] as $outcome) {
            $this->polls->rows = [];
            $this->vote($outcome);
            $this->assertRefused(DisputeDecisionException::CLEAR_RESULT, fn () => $this->decide('timeout_no_quorum', 'x'));
        }
    }

    public function testNoDecisionNeverHasAPenalty(): void
    {
        $this->vote('inconclusive');

        $this->assertRefused(
            DisputeDecisionException::PENALTY_NOT_POSSIBLE,
            fn () => $this->decide('timeout_no_quorum', 'x', true)
        );
    }

    public function testStaffWaitForTheVote(): void
    {
        $this->service->dispute = self::dispute('reviewing');
        $this->vote('passed');
        $this->assertRefused(DisputeDecisionException::VOTE_STILL_OPEN, fn () => $this->decide('accepted', 'x'));

        // Also when only the poll says so.
        $this->service->dispute = self::dispute('awaiting_staff');
        $this->polls->rows      = [];
        $this->polls->create('dispute', 'dispute', self::DISPUTE, '2026-12-01 00:00:00', '2026-12-08 00:00:00', '2027-03-01 00:00:00');
        $this->assertRefused(DisputeDecisionException::VOTE_STILL_OPEN, fn () => $this->decide('accepted', 'x'));
    }

    /** @return list<array{0: string}> */
    public static function endedStatuses(): array
    {
        return [['accepted'], ['rejected'], ['timeout_no_quorum'], ['dismissed']];
    }

    #[DataProvider('endedStatuses')]
    public function testAnEndedDisputeIsNotDecidedAgain(string $status): void
    {
        $this->vote('passed');
        $this->service->dispute = self::dispute($status);

        $this->assertRefused(DisputeDecisionException::ALREADY_RESOLVED, fn () => $this->decide('accepted', 'x'));
    }

    public function testTheFirstDecisionWins(): void
    {
        $this->vote('passed');
        $this->service->stored = new DisputeDecisionDTO(
            3, self::DISPUTE, 2, '2026-12-10 10:00:00', 'rejected', 'passed', 12, false, null, null, 'first'
        );
        $this->assertRefused(DisputeDecisionException::ALREADY_RESOLVED, fn () => $this->decide('accepted', 'x'));

        // Both read "no decision yet"; the unique key lets one through.
        $this->service->stored     = null;
        $this->service->insertWins = false;
        $this->assertRefused(DisputeDecisionException::ALREADY_RESOLVED, fn () => $this->decide('accepted', 'x'));
    }

    public function testNobodyDecidesTheirOwnCase(): void
    {
        $this->vote('passed');
        $this->conflicts->owners = [self::STAFF];

        $this->assertRefused(DisputeDecisionException::OWN_CASE, fn () => $this->decide('accepted', 'x'));
    }

    public function testAMissingDisputeIsNotFound(): void
    {
        $this->service->dispute = null;

        $this->assertRefused(DisputeDecisionException::NOT_FOUND, fn () => $this->decide('accepted', 'x'));
    }

    public function testATooLongReasonIsRefusedNotCut(): void
    {
        $this->vote('passed');

        $this->assertRefused(DisputeDecisionException::REASON_REQUIRED, fn () => $this->decide('accepted', str_repeat('ä', 1001)));
        $this->decide('accepted', str_repeat('ä', 1000));
        self::assertCount(1, $this->service->inserted);
    }

    public function testADownvoteThatChangedSinceItWasShownRefusesAndShowsTheNewOne(): void
    {
        $this->vote('passed');
        $shown = DisputedDownvote::mark($this->service->downvote, $this->service->hidden);
        $this->service->downvote = self::downvote('Now with another text');

        $refusal = $this->assertRefused(
            DisputeDecisionException::DOWNVOTE_CHANGED,
            fn () => $this->service->decide(self::DISPUTE, self::STAFF, 'accepted', '', null, $shown)
        );
        self::assertSame('Now with another text', $refusal->data['downvote']['reason']);

        // With the mark from the refusal it goes through.
        $this->service->decide(self::DISPUTE, self::STAFF, 'accepted', '', null, $refusal->data['downvote_mark']);
        self::assertCount(1, $this->service->inserted);
    }

    // ── a review staff have hidden ───────────────────────────────────

    /** @return array<string, array{string, string}> vote, a decision that confirms it */
    public static function confirmed(): array
    {
        return ['remove' => ['passed', 'accepted'], 'keep' => ['failed', 'rejected']];
    }

    #[DataProvider('confirmed')]
    public function testWhileTheReviewIsHiddenTheRuleGivesNoPenalty(string $vote, string $decision): void
    {
        $this->vote($vote);
        $this->service->hidden = true;

        $this->decide($decision);
        self::assertFalse($this->service->inserted[0]['apply_penalty']);
        self::assertTrue($this->service->inserted[0]['vote_active'], 'hidden is not gone');

        $this->decide($decision, '', false);
        self::assertFalse($this->service->inserted[1]['apply_penalty']);

        // Shown again before staff decide: the rule is back.
        $this->service->hidden = false;
        $this->decide($decision);
        self::assertTrue($this->service->inserted[2]['apply_penalty']);
    }

    #[DataProvider('confirmed')]
    public function testWhileTheReviewIsHiddenAPenaltyCannotBeGiven(string $vote, string $decision): void
    {
        $this->vote($vote);
        $this->service->hidden = true;

        $refusal = $this->assertRefused(DisputeDecisionException::REVIEW_HIDDEN, fn () => $this->decide($decision, 'Clear abuse.', true));
        self::assertSame("This review is hidden now. Its downvote doesn't count, so nobody gets a penalty.", $refusal->getMessage());

        $this->service->hidden = false;
        $this->decide($decision, 'Clear abuse.', true);
        self::assertTrue($this->service->inserted[0]['apply_penalty']);
    }

    /** Staff opened the page before the change: they look at it again first. */
    public function testAReviewHiddenOrShownAgainSinceTheCaseWasOpenedIsLookedAtAgain(): void
    {
        $this->vote('passed');
        foreach ([true, false] as $i => $hidden) {
            $this->service->hidden = !$hidden;
            $shown                 = $this->service->caseFor(self::DISPUTE, self::STAFF);
            self::assertSame(!$hidden, $shown['review_hidden']);
            $this->service->hidden = $hidden;

            $refusal = $this->assertRefused(
                DisputeDecisionException::DOWNVOTE_CHANGED,
                fn () => $this->service->decide(self::DISPUTE, self::STAFF, 'accepted', '', null, $shown['downvote_mark'])
            );
            self::assertSame($hidden, $refusal->data['downvote']['hidden']);

            $this->service->decide(self::DISPUTE, self::STAFF, 'accepted', '', null, $refusal->data['downvote_mark']);
            self::assertSame(!$hidden, $this->service->inserted[$i]['apply_penalty']);
        }
    }

    public function testADownvoteThatIsGoneCanStillBeDecided(): void
    {
        $this->vote('passed');
        $shown = DisputedDownvote::mark($this->service->downvote, $this->service->hidden);
        $this->service->downvote = null;

        $this->assertRefused(
            DisputeDecisionException::DOWNVOTE_CHANGED,
            fn () => $this->service->decide(self::DISPUTE, self::STAFF, 'accepted', '', null, $shown)
        );
        $this->decide('accepted');
        self::assertFalse($this->service->inserted[0]['vote_active']);
        self::assertSame('', $this->service->inserted[0]['vote_text_hash']);
    }

    /** @return array<string, array{0: callable(self): void}> */
    public static function failedReads(): array
    {
        return [
            'the poll'        => [static function (self $t): void { $t->polls->latestReadFails = true; }],
            'the downvote'    => [static function (self $t): void { $t->service->downvoteReadFails = true; }],
            'whether the review is hidden' => [static function (self $t): void { $t->service->hiddenReadFails = true; }],
            'a conflict check' => [static function (self $t): void { $t->conflicts->teamFails = true; }],
            'the poll result' => [static function (self $t): void {
                foreach ($t->polls->rows as $row) {
                    $row->outcome = null;
                }
            }],
        ];
    }

    /** @param callable(self): void $break */
    #[DataProvider('failedReads')]
    public function testACheckThatCouldNotRunRefuses(callable $break): void
    {
        $this->vote('passed');
        $break($this);

        $this->assertRefused(DisputeDecisionException::UNAVAILABLE, fn () => $this->decide('accepted', 'x'));
    }

    /** Both are needed: enough voters and enough weight. */
    public function testEnoughWeightFromTooFewVotersIsNoQuorum(): void
    {
        $this->vote('inconclusive', for: 9, weight: 1.5);
        self::assertFalse($this->service->caseFor(self::DISPUTE, self::STAFF)['vote']['quorum_met'] ?? null);

        $this->vote('inconclusive', for: 10, weight: 0.5);
        self::assertFalse($this->service->caseFor(self::DISPUTE, self::STAFF)['vote']['quorum_met'] ?? null);

        $this->vote('inconclusive', for: 10, weight: 0.75);
        self::assertTrue($this->service->caseFor(self::DISPUTE, self::STAFF)['vote']['quorum_met'] ?? null);
    }

    // ── what the staff page gets ─────────────────────────────────────

    public function testTheCaseShowsTheSameFacts(): void
    {
        $this->vote('passed', for: 10, against: 2);

        $case = $this->service->caseFor(self::DISPUTE, self::STAFF);

        self::assertSame(12, $case['vote']['counted_voters'] ?? null);
        self::assertFalse($case['own_case']);
        self::assertSame(DisputedDownvote::mark($this->service->downvote, $this->service->hidden), $case['downvote_mark']);
        self::assertNull($case['decision']);
    }

    public function testTheCaseShowsNoCountsWhileMembersVote(): void
    {
        $this->service->dispute = self::dispute('reviewing');
        $this->polls->create('dispute', 'dispute', self::DISPUTE, '2026-12-01 00:00:00', '2026-12-08 00:00:00', '2027-03-01 00:00:00');

        self::assertNull($this->service->caseFor(self::DISPUTE, self::STAFF)['vote']);
    }

    /** Not known whether they are part of the case: the members' result stays hidden too. */
    public function testTheCaseSaysWhenTheConflictCheckCouldNotRun(): void
    {
        $this->vote('passed');
        $this->conflicts->ownersFail = true;

        $case = $this->service->caseFor(self::DISPUTE, self::STAFF);
        self::assertNull($case['own_case']);
        self::assertNull($case['vote']);
    }

    public function testSomeoneInTheCaseSeesTheMembersResultOnlyOnceItIsDecided(): void
    {
        $this->vote('passed');
        $owner = $this->service->dispute->reporter_id;

        $case = $this->service->caseFor(self::DISPUTE, $owner);
        self::assertTrue($case['own_case']);
        self::assertNull($case['vote']);

        $this->service->stored = new DisputeDecisionDTO(
            3, self::DISPUTE, 2, '2026-12-10 10:00:00', 'accepted', 'passed', 12, false, null, null, ''
        );
        $case = $this->service->caseFor(self::DISPUTE, $owner);
        self::assertNotNull($case['decision']);
        self::assertSame('passed', $case['vote']['outcome'] ?? null);
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function decide(string $decision, string $reason = '', ?bool $penalty = null): int
    {
        return $this->service->decide(
            self::DISPUTE,
            self::STAFF,
            $decision,
            $reason,
            $penalty,
            DisputedDownvote::mark($this->service->downvote, $this->service->hidden)
        );
    }

    private function assertRefused(string $kind, callable $call): DisputeDecisionException
    {
        $stored = count($this->service->inserted);
        $queued = count($this->service->queued);
        try {
            $call();
        } catch (DisputeDecisionException $refusal) {
            self::assertSame($kind, $refusal->kind);
            self::assertCount($stored, $this->service->inserted, 'a refusal stores nothing');
            self::assertCount($queued, $this->service->queued, 'a refusal queues nothing');
            return $refusal;
        }
        self::fail("expected the refusal '{$kind}'");
    }

    /** A closed poll with one ballot of weight 1 per voter. */
    private function vote(string $outcome, int $for = 0, int $against = 0, int $notCounted = 0, float $weight = 1.0): void
    {
        $pollId = $this->polls->create('dispute', 'dispute', self::DISPUTE, '2026-12-01 00:00:00', '2026-12-08 00:00:00', '2027-03-01 00:00:00');
        $voter  = 500;
        foreach ([['for', $for, true], ['against', $against, true], ['for', $notCounted, false]] as [$choice, $n, $counted]) {
            for ($i = 0; $i < $n; $i++) {
                $id = $this->ballots->insert($pollId, ++$voter, $choice, [
                    'rank_slug'        => 'apprentice',
                    'maturity'         => 1.0,
                    'rank_multiplier'  => 1.0,
                    'trust_multiplier' => 1.0,
                    'trust_score'      => 50.0,
                    'fraud_discount'   => 1.0,
                    'effective_weight' => 1.0,
                ], 0, '2026-12-02 00:00:00', '2026-12-02 00:00:00');
                $this->ballots->recordClosureAudit($pollId, $id, null, null, $counted ? $weight : 0.0, $counted);
            }
        }
        $this->polls->close($pollId, $outcome, '2026-12-09 00:00:00');
    }

    private static function dispute(string $status): DisputeCoreDTO
    {
        return new DisputeCoreDTO(self::DISPUTE, $status, 101, 77, 31, 29);
    }

    private static function downvote(string $reason): object
    {
        return (object) ['id' => '101', 'vote_type' => '-1', 'reason' => $reason, 'explanation' => null];
    }
}
