<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Disputes\Controllers\DisputeController;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\Services\DisputeVoteException;
use BCC\Trust\Rank\Support\RankScoringConfig;
use BCC\Trust\Tests\Stubs\InMemoryBallotRepository;
use BCC\Trust\Tests\Stubs\InMemoryPollRepository;
use BCC\Trust\Tests\Stubs\RankUnitWpFakes;
use BCC\Trust\Tests\Stubs\StoredPointsRepository;
use BCC\Trust\Tests\Stubs\StubClusterFindingsRepository;
use BCC\Trust\Tests\Stubs\StubSuspensions;
use BCC\Trust\Tests\Stubs\TestableDisputeVoteService;
use BCC\Trust\Tests\Stubs\TestPollService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
require_once __DIR__ . '/../Stubs/poll-engine-stubs.php';
require_once __DIR__ . '/../Stubs/voting-points-stubs.php';
require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';

/**
 * A vote on a dispute needs 3 points earned on BCC, the first time and for a
 * change. Taking it back doesn't. `viewer.can_vote` says so before the click,
 * with the reason a click would get.
 */
final class DisputeVotePointsTest extends TestCase
{
    private const DISPUTE = 42;
    private const PAGE    = 77;
    private const MEMBER  = 500;

    private InMemoryPollRepository $polls;
    private InMemoryBallotRepository $ballots;
    private StoredPointsRepository $scores;
    private TestableDisputeVoteService $service;

    protected function setUp(): void
    {
        RankUnitWpFakes::reset();
        $this->polls   = new InMemoryPollRepository();
        $this->ballots = new InMemoryBallotRepository();
        $this->scores  = new StoredPointsRepository();
        $config        = RankScoringConfig::fromDefaultFile();

        $this->service = new TestableDisputeVoteService(
            new TestPollService($this->polls, $this->ballots, new StubClusterFindingsRepository(), $config, $this->scores->points(), new StubSuspensions()),
            $this->polls,
            $config
        );
        $this->service->scores                  = $this->scores;
        $this->service->disputes[self::DISPUTE] = new DisputeCoreDTO(
            id: self::DISPUTE, status: 'reviewing', vote_id: 101, page_id: self::PAGE, voter_id: 31, reporter_id: 29,
        );
        $this->service->pageOwners[self::PAGE] = 33;
        $this->service->rankRows[self::MEMBER] = (object) ['rank_slug' => 'apprentice'];
        $this->service->tiers[self::MEMBER]    = 'neutral';

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->polls->create(
            'dispute', 'dispute', self::DISPUTE,
            $now->modify('-1 day')->format('Y-m-d H:i:s'),
            $now->modify('+6 days')->format('Y-m-d H:i:s'),
            $now->modify('+80 days')->format('Y-m-d H:i:s')
        );
    }

    private function points(float $points): void
    {
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => $points];
    }

    private function refusedVote(string $choice): DisputeVoteException
    {
        try {
            $this->service->castOrChange(self::DISPUTE, self::MEMBER, $choice);
        } catch (DisputeVoteException $refusal) {
            return $refusal;
        }
        self::fail('the vote must be refused');
    }

    /** @return array<string, mixed> */
    private function canVote(int $viewer = self::MEMBER): array
    {
        return $this->service->viewerState(self::DISPUTE, $viewer)['viewer']['can_vote'];
    }

    public function testAFirstVoteNeedsThreePoints(): void
    {
        $this->points(2.96);

        $refusal = $this->refusedVote('uphold');

        self::assertSame(DisputeVoteException::KIND_FORBIDDEN, $refusal->kind);
        self::assertSame('points_required', $refusal->reason);
        self::assertSame([], $this->ballots->rows);
        self::assertSame([], $this->service->snapshotsTaken);
        self::assertSame([
            'allowed' => false, 'unlock_hint' => $refusal->getMessage(), 'reason_code' => 'points_required',
            'points' => 2.9, 'minimum' => 3.0,
        ], $this->canVote());

        $answer = (new \ReflectionMethod(DisputeController::class, 'disputeVoteError'))
            ->invoke((new \ReflectionClass(DisputeController::class))->newInstanceWithoutConstructor(), $refusal);
        self::assertSame(403, $answer->get_status());
        self::assertSame('bcc_dispute_vote_forbidden', $answer->get_data()['error']['code']);
        self::assertSame(['reason' => 'points_required', 'points' => 2.9, 'minimum' => 3.0], $answer->get_data()['error']['data']);

        $this->points(3.0);
        $this->service->castOrChange(self::DISPUTE, self::MEMBER, 'uphold');
        self::assertCount(1, $this->ballots->rows);
    }

    public function testAChangeNeedsThreePointsAndTakingBackDoesNot(): void
    {
        $this->points(5.0);
        $this->service->castOrChange(self::DISPUTE, self::MEMBER, 'uphold');
        $first = $this->ballots->rows[array_key_first($this->ballots->rows)];
        $first->last_action_at = '2026-01-01 00:00:00'; // The 24 h wait is over.
        $this->points(1.2);

        self::assertSame('points_required', $this->refusedVote('reject')->reason);
        self::assertCount(1, $this->ballots->rows);
        self::assertSame('active', $first->status);

        $state = $this->service->withdraw(self::DISPUTE, self::MEMBER);
        self::assertNull($state['viewer']['my_choice']);
        self::assertSame('withdrawn', $first->status);
        self::assertSame('points_required', $state['viewer']['can_vote']['reason_code']);
    }

    public function testPointsThatCannotBeReadAreTryAgain(): void
    {
        $this->points(9.0);
        $this->scores->fail = true;

        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, $this->refusedVote('uphold')->kind);
        self::assertSame([], $this->ballots->rows);
        self::assertSame(
            ['allowed' => false, 'reason_code' => 'standing_unavailable', 'points' => null, 'minimum' => null],
            array_diff_key($this->canVote(), ['unlock_hint' => 0])
        );
    }

    /** Looking must not store the viewer's device or cast anything. */
    public function testLookingOnlyReads(): void
    {
        $this->points(4.25);

        self::assertSame(
            ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null, 'points' => 4.2, 'minimum' => 3.0],
            $this->canVote()
        );
        self::assertSame([], $this->service->snapshotsTaken);
        self::assertSame([], $this->ballots->rows);
    }

    /** @return array<string, array{int}> */
    public static function parties(): array
    {
        return ['who filed it' => [29], 'who gave the downvote' => [31], 'who owns the page' => [33]];
    }

    /** A party is never told to collect points, a rank or a standing: none of them would help. */
    #[DataProvider('parties')]
    public function testAPartyIsToldSoBeforeAnythingElse(int $party): void
    {
        // No rank, no standing on record, no points.
        unset($this->service->rankRows[$party], $this->service->tiers[$party]);

        $permission = $this->canVote($party);
        self::assertSame('party_to_dispute', $permission['reason_code']);
        self::assertNull($permission['points']);

        try {
            $this->service->castOrChange(self::DISPUTE, $party, 'uphold');
            self::fail('a party cannot vote');
        } catch (DisputeVoteException $refusal) {
            self::assertSame('party_to_dispute', $refusal->reason);
        }
        self::assertSame([], $this->ballots->rows);
    }

    /** An owner who can't be found could be the voter, so nobody votes. */
    public function testAnUnknownPageOwnerStillRefusesEverybody(): void
    {
        $this->points(9.0);
        $this->service->pageOwners = [];

        self::assertSame('party_check_unavailable', $this->canVote()['reason_code']);
        self::assertSame('party_check_unavailable', $this->refusedVote('uphold')->reason);
    }

    public function testAnOwnerThatCannotBeReadIsTryAgain(): void
    {
        $this->points(9.0);
        $this->service->pageOwners = [self::PAGE => null];

        self::assertSame('standing_unavailable', $this->canVote()['reason_code']);
        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, $this->refusedVote('uphold')->kind);
        self::assertSame([], $this->ballots->rows);
    }

    /** With two owner rows on the page, neither of the two votes on it. */
    public function testEveryOwnerOfThePageIsAParty(): void
    {
        $this->points(9.0);
        foreach ([[33, self::MEMBER], [self::MEMBER, 33]] as $owners) {
            $this->service->pageOwners = [self::PAGE => $owners];
            self::assertSame('party_to_dispute', $this->refusedVote('uphold')->reason);
        }
        self::assertSame([], $this->ballots->rows);
    }

    public function testTheOtherReasonsComeThroughUnchanged(): void
    {
        $this->points(5.0);
        self::assertSame('not_authenticated', $this->canVote(0)['reason_code']);

        $this->service->suspended = [self::MEMBER];
        self::assertSame('suspended', $this->canVote()['reason_code']);
        self::assertSame('suspended', $this->refusedVote('uphold')->reason);
        $this->service->suspended = [];

        $this->service->tiers[self::MEMBER] = 'caution';
        self::assertSame('tier_required', $this->canVote()['reason_code'], 'standing is asked before points');
        self::assertNull($this->canVote()['points']);

        $this->service->tiers[self::MEMBER] = 'neutral';
        foreach ($this->polls->rows as $poll) {
            $poll->status = 'closed';
        }
        self::assertSame('poll_closed', $this->canVote()['reason_code']);
    }
}
