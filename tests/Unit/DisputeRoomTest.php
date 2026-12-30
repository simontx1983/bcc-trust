<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\KeysetCursor;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\Services\DisputeRoomService;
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
 * The dispute room: who sees a dispute, its text and its result, and that the
 * list and the vote say the same.
 */
final class DisputeRoomTest extends TestCase
{
    private const DISPUTE = 42;
    private const PAGE    = 77;
    private const WRITER  = 31;  // gave the downvote
    private const FILER   = 29;  // the owner who filed it
    private const OWNER   = 33;  // owns the page now
    private const MEMBER  = 500; // may vote
    private const NEWCOMER = 600; // too few points
    private const ADMIN   = 700; // no rank

    private InMemoryPollRepository $polls;
    private InMemoryBallotRepository $ballots;
    private StoredPointsRepository $scores;
    private TestableDisputeVoteService $service;
    private int $pollId;

    protected function setUp(): void
    {
        RankUnitWpFakes::reset();
        $this->polls   = new InMemoryPollRepository();
        $this->ballots = new InMemoryBallotRepository();
        $this->scores  = StoredPointsRepository::enoughForAll();
        $config        = RankScoringConfig::fromDefaultFile();

        $this->service = new TestableDisputeVoteService(
            new TestPollService($this->polls, $this->ballots, new StubClusterFindingsRepository(), $config, $this->scores->points(), new StubSuspensions()),
            $this->polls,
            $config
        );
        $this->service->scores                  = $this->scores;
        $this->service->disputes[self::DISPUTE] = self::dispute(self::DISPUTE, self::PAGE);
        $this->service->pageOwners[self::PAGE]  = self::OWNER;
        foreach ([self::MEMBER, self::NEWCOMER] as $member) {
            $this->service->rankRows[$member] = (object) ['rank_slug' => 'apprentice'];
        }
        $this->scores->parts[self::NEWCOMER] = [];
        $this->pollId = $this->openPoll(self::DISPUTE);
    }

    private static function dispute(int $id, int $pageId): DisputeCoreDTO
    {
        return new DisputeCoreDTO(id: $id, status: 'reviewing', vote_id: 101, page_id: $pageId, voter_id: self::WRITER, reporter_id: self::FILER);
    }

    private function openPoll(int $disputeId): int
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this->polls->create(
            'dispute', 'dispute', $disputeId,
            $now->modify('-3 days')->format('Y-m-d H:i:s'),
            $now->modify('+4 days')->format('Y-m-d H:i:s'),
            $now->modify('+80 days')->format('Y-m-d H:i:s')
        );
    }

    private function ballotOf(int $voter, bool $counted = true): void
    {
        $id = $this->ballots->insert($this->pollId, $voter, 'for', [
            'rank_slug' => 'apprentice', 'maturity' => 1.0, 'rank_multiplier' => 1.0, 'trust_multiplier' => 1.0,
            'trust_score' => 50.0, 'fraud_discount' => 1.0, 'effective_weight' => 1.0,
        ], 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
        $this->ballots->recordClosureAudit($this->pollId, $id, null, null, $counted ? 1.0 : 0.0, $counted);
    }

    /** Ended and decided, with this many counted voters besides MEMBER, who is one too. */
    private function decidedWith(int $others, string $status = 'accepted'): void
    {
        $this->ballotOf(self::MEMBER);
        for ($i = 1; $i <= $others; $i++) {
            $this->ballotOf(1000 + $i);
        }
        $this->polls->close($this->pollId, 'passed', '2026-12-01 12:00:00');
        $this->service->databaseStatus = $status;
    }

    /** @return array<string, mixed> */
    private function see(int $viewer): array
    {
        return $this->service->viewerState(self::DISPUTE, $viewer);
    }

    /** @param callable(): mixed $do */
    private static function refusal(callable $do): DisputeVoteException
    {
        try {
            $do();
        } catch (DisputeVoteException $refusal) {
            return $refusal;
        }
        self::fail('it must be refused');
    }

    /** @return array<string, callable(int): mixed> GET, POST and DELETE as this member */
    private function requests(int $member, int $dispute = self::DISPUTE): array
    {
        return [
            'GET'    => fn () => $this->service->viewerState($dispute, $member),
            'POST'   => fn () => $this->service->castOrChange($dispute, $member, 'reject'),
            'DELETE' => fn () => $this->service->withdraw($dispute, $member),
        ];
    }

    // ── who reads the text ───────────────────────────────────────────

    public function testTheTextIsForThoseWhoMayVoteVotedAndTheTwoSides(): void
    {
        $case = [
            'page'         => ['kind' => 'validator', 'title' => 'Page 77', 'url' => '/v/page-77'],
            'reason'       => 'The reason',
            'evidence_url' => null,
            'filed_at'     => '2026-08-01T00:00:00Z',
            'downvote'     => ['text' => 'The downvote'],
        ];
        foreach ([self::MEMBER, self::FILER, self::WRITER] as $reader) {
            self::assertSame($case, $this->see($reader)['case'], "member {$reader}");
        }
        foreach ([self::NEWCOMER, self::OWNER, self::ADMIN] as $other) {
            self::assertNull($this->see($other)['case'], "member {$other}");
        }
        $this->service->admin = true;
        self::assertSame($case, $this->see(self::ADMIN)['case']);
    }

    public function testAVoterWhoLostTheirPointsStillReadsTheText(): void
    {
        $this->ballotOf(self::NEWCOMER);

        $state = $this->see(self::NEWCOMER);

        self::assertNotNull($state['case']);
        self::assertSame('points_required', $state['viewer']['can_vote']['reason_code']);
    }

    public function testAfterTheEndOnlyVotersAndTheTwoSidesReadIt(): void
    {
        $this->decidedWith(9);
        $this->service->rankRows[501] = (object) ['rank_slug' => 'apprentice'];

        self::assertNotNull($this->see(self::MEMBER)['case']);
        self::assertNotNull($this->see(self::FILER)['case']);
        self::assertNull($this->see(501)['case'], 'could have voted, but did not');
        self::assertSame('poll_closed', $this->see(501)['viewer']['can_vote']['reason_code']);
    }

    public function testADownvoteThatIsGoneHasNoText(): void
    {
        $this->service->downvoteShown = false;

        self::assertNull($this->see(self::MEMBER)['case']['downvote']);
        self::assertSame('The reason', $this->see(self::MEMBER)['case']['reason']);
    }

    public function testPostAndDeleteAnswerLikeGet(): void
    {
        $posted = $this->service->castOrChange(self::DISPUTE, self::MEMBER, 'uphold');
        self::assertSame($this->see(self::MEMBER), $posted);

        $this->ballots->rows[1]->last_action_at = '2026-01-01 00:00:00';
        $taken = $this->service->withdraw(self::DISPUTE, self::MEMBER);
        self::assertSame($this->see(self::MEMBER), $taken);

        // Also for a member who may no longer vote: the text goes with the vote.
        $this->ballotOf(self::NEWCOMER);
        $taken = $this->service->withdraw(self::DISPUTE, self::NEWCOMER);
        self::assertNull($taken['case']);
        self::assertSame($this->see(self::NEWCOMER), $taken);
    }

    // ── who learns the result ────────────────────────────────────────

    public function testOnlyVotersAndTheTwoSidesLearnTheResult(): void
    {
        $this->decidedWith(9);
        $this->service->admin = true;

        foreach ([self::MEMBER, self::FILER, self::WRITER] as $reader) {
            $state = $this->see($reader);
            self::assertSame('upheld', $state['outcome'], "member {$reader}");
            self::assertSame(['counted_voters' => 10, 'weight_uphold' => 10.0, 'weight_reject' => 0.0], $state['tally']);
        }
        foreach ([self::NEWCOMER, self::OWNER, self::ADMIN] as $other) {
            $state = $this->see($other);
            self::assertSame([], array_intersect(['outcome', 'tally', 'downvote_gone', 'review_deleted'], array_keys($state)), "member {$other}");
            self::assertSame('closed', $state['status']);
            self::assertSame('2026-12-01 12:00:00', $state['closed_at']);
        }
    }

    public function testBelowTenCountedVotersThereAreNoCounts(): void
    {
        $this->decidedWith(8);
        $this->ballotOf(2000, false); // cast, but not counted

        $state = $this->see(self::MEMBER);

        self::assertSame('upheld', $state['outcome']);
        self::assertFalse($state['downvote_gone']);
        self::assertArrayNotHasKey('tally', $state, 'left out, never null');
    }

    // ── a page the member may not open ───────────────────────────────

    public function testWhoeverMayNotOpenThePageGetsTheAnswerForNoSuchDispute(): void
    {
        $this->service->pageHiddenFrom = [self::MEMBER, self::WRITER, self::NEWCOMER];

        foreach ([self::MEMBER, self::WRITER, self::NEWCOMER] as $member) {
            foreach ($this->requests($member) as $method => $request) {
                $hidden = self::refusal($request);
                $absent = self::refusal($this->requests($member, 999)[$method]);
                self::assertSame(DisputeVoteException::KIND_NOT_FOUND, $hidden->kind, "{$method} {$member}");
                self::assertSame([$absent->kind, $absent->reason, $absent->getMessage()], [$hidden->kind, $hidden->reason, $hidden->getMessage()]);
            }
        }
        self::assertSame([], $this->ballots->rows);
        self::assertSame([], $this->service->snapshotsTaken);

        $this->polls->close($this->pollId, 'passed', '2026-12-01 12:00:00');
        foreach ($this->requests(self::MEMBER) as $request) {
            self::assertSame('dispute_not_found', self::refusal($request)->reason, 'nor does it say that a vote ended');
        }
    }

    public function testAVoterWhoLosesSightOfThePageCanStillTakeTheVoteBack(): void
    {
        $this->ballotOf(self::MEMBER);
        $this->service->pageHiddenFrom = [self::MEMBER];

        $state = $this->see(self::MEMBER);
        self::assertSame('uphold', $state['viewer']['my_choice']);
        self::assertTrue($state['viewer']['can_withdraw']);
        self::assertNull($state['case']);
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => 'Dispute not found.', 'reason_code' => 'dispute_not_found', 'points' => null, 'minimum' => null],
            $state['viewer']['can_vote']
        );
        self::assertSame('dispute_not_found', self::refusal($this->requests(self::MEMBER)['POST'])->reason);
        self::assertSame('active', $this->ballots->rows[1]->status, 'the vote stays as it was');

        $state = $this->service->withdraw(self::DISPUTE, self::MEMBER);
        self::assertNull($state['viewer']['my_choice']);
        self::assertNull($state['case']);
        self::assertSame('withdrawn', $this->ballots->rows[1]->status);
        self::assertSame('dispute_not_found', self::refusal(fn () => $this->see(self::MEMBER))->reason);
    }

    public function testAfterTheEndAVoterWhoLostSightOfItGetsNothing(): void
    {
        $this->decidedWith(9);
        $this->service->pageHiddenFrom = [self::MEMBER];

        self::assertSame('dispute_not_found', self::refusal(fn () => $this->see(self::MEMBER))->reason);
    }

    // ── a read that fails ────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function reads(): array
    {
        return ['the dispute' => ['dispute'], 'the page' => ['page'], 'the text' => ['case'], 'the ballots' => ['ballots']];
    }

    #[DataProvider('reads')]
    public function testAFailedReadIsTryAgainAndWritesNothing(string $read): void
    {
        $this->ballotOf(self::MEMBER);
        $before = serialize($this->ballots->rows);
        if ($read === 'ballots') {
            $this->ballots->latestReadFails = true;
        } else {
            $this->service->unreadable = [$read];
        }

        foreach ($this->requests(self::MEMBER) as $method => $request) {
            self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal($request)->kind, $method);
        }
        self::assertSame($before, serialize($this->ballots->rows));
        self::assertSame([], $this->service->audited);
    }

    /** The answer is read after the vote is stored. That read can fail; the vote and its audit line stay. */
    public function testAStoredVoteIsRecordedEvenWhenItsAnswerCannotBeRead(): void
    {
        $this->service->afterVote = function (): void {
            $this->ballots->latestReadFails = true;
        };

        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal(fn () => $this->service->castOrChange(self::DISPUTE, self::MEMBER, 'uphold'))->kind);
        $this->ballots->latestReadFails = false;
        self::assertSame('uphold', $this->see(self::MEMBER)['viewer']['my_choice']);

        $this->ballots->rows[1]->last_action_at = '2026-01-01 00:00:00';
        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal(fn () => $this->service->withdraw(self::DISPUTE, self::MEMBER))->kind);
        $this->ballots->latestReadFails = false;
        self::assertNull($this->see(self::MEMBER)['viewer']['my_choice']);

        self::assertSame([
            ['dispute_vote_cast', self::DISPUTE, self::MEMBER, ['choice' => 'uphold']],
            ['dispute_vote_withdrawn', self::DISPUTE, self::MEMBER, []],
        ], $this->service->audited);
    }

    /** A vote that was refused was not cast. */
    public function testARefusedVoteHasNoAuditLine(): void
    {
        $this->ballotOf(self::MEMBER);
        $this->ballots->rows[1]->last_action_at = gmdate('Y-m-d H:i:s');

        self::assertSame(DisputeVoteException::KIND_COOLDOWN, self::refusal(fn () => $this->service->castOrChange(self::DISPUTE, self::MEMBER, 'reject'))->kind);
        self::assertSame(DisputeVoteException::KIND_COOLDOWN, self::refusal(fn () => $this->service->withdraw(self::DISPUTE, self::MEMBER))->kind);
        self::assertSame(DisputeVoteException::KIND_FORBIDDEN, self::refusal(fn () => $this->service->castOrChange(self::DISPUTE, self::NEWCOMER, 'uphold'))->kind);
        self::assertSame([], $this->service->audited);
    }

    public function testAPollThatCannotBeReadIsNotAMissingOne(): void
    {
        $this->polls->latestReadFails = true;

        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal(fn () => $this->see(self::MEMBER))->kind);
    }

    // ── the list ─────────────────────────────────────────────────────

    /**
     * @param list<array{0: int, 1: int, 2?: string|null}>                 $open  dispute, page, the viewer's ballot
     * @param list<array{0: int, 1: int, 2: string, 3?: string|null, 4?: bool}> $ended dispute, page, status, what became of the downvote, was the review deleted
     */
    private function room(array $open, array $ended = []): DisputeRoomService
    {
        $rows = array_map(static fn (array $row): array => [
            'dispute'    => self::dispute($row[0], $row[1]),
            'poll_id'    => 9000 + $row[0],
            'reason'     => "Reason {$row[0]}",
            'expires_at' => '2027-03-20 12:00:00',
            'choice'     => $row[2] ?? null,
        ], $open);
        $endedRows = array_map(static fn (array $row): array => [
            'dispute_id' => $row[0], 'page_id' => $row[1], 'status' => $row[2], 'choice' => 'for',
            'closed_at'  => '2026-12-01 12:00:00', 'downvote_result' => $row[3] ?? null, 'review_deleted' => $row[4] ?? false,
        ], $ended);

        return new class ($this->service, $rows, $endedRows) extends DisputeRoomService {
            /** @var list<string> */
            public array $reads = [];
            /** @var list<int> */
            public array $hidden = [];
            public bool $pagesFail = false;

            /**
             * @param list<array<string, mixed>> $open
             * @param list<array<string, mixed>> $ended
             */
            public function __construct(TestableDisputeVoteService $votes, private array $open, private array $ended)
            {
                parent::__construct($votes);
            }

            protected function openRows(int $viewerId, ?array $after): array
            {
                $this->reads[] = 'open';
                $rows = array_values(array_filter($this->open, static fn (array $row): bool => $after === null || $row['poll_id'] > $after['id']));
                return array_slice($rows, 0, self::OPEN_SCAN + 1);
            }

            protected function endedRows(int $viewerId): array
            {
                $this->reads[] = 'ended';
                return $this->ended;
            }

            protected function pagesSeenBy(array $pageIds, int $viewerId): array
            {
                $this->reads[] = 'pages';
                // As the real read, which takes no more pages than this at once.
                if ($this->pagesFail || count(array_unique($pageIds)) > \BCC\Trust\Core\Support\PageAccess::HIDDEN_LIST_CAP) {
                    throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'simulated');
                }
                $pages = [];
                foreach (array_diff($pageIds, $this->hidden) as $id) {
                    $pages[$id] = ['kind' => 'project', 'title' => "Page {$id}", 'url' => "/p/{$id}"];
                }
                return $pages;
            }

            protected function primeOwners(array $pageIds): void
            {
                $this->reads[] = 'owners';
            }
        };
    }

    public function testARowSaysNothingAboutTheWriterOrTheCount(): void
    {
        $room = $this->room([[1, self::PAGE], [2, self::PAGE, 'against']])->forMember(self::MEMBER, null, 20);

        self::assertSame(['viewer', 'items', 'pagination', 'ended'], array_keys($room));
        self::assertSame(['can_vote'], array_keys($room['viewer']));
        self::assertSame(['id' => 1, 'page' => ['kind' => 'project', 'title' => 'Page 77', 'url' => '/p/77'],
            'reason' => 'Reason 1', 'expires_at' => '2027-03-20T12:00:00Z', 'my_choice' => null], $room['items'][0]);
        self::assertSame('reject', $room['items'][1]['my_choice']);
        self::assertSame(['next_cursor' => null, 'has_more' => false], $room['pagination']);
        self::assertSame([], $this->service->snapshotsTaken, 'the list never takes a weight');
    }

    /** @return array<string, array{int, string}> */
    public static function mayNotVote(): array
    {
        return ['points' => [self::NEWCOMER, 'points_required'], 'rank' => [self::ADMIN, 'rank_required'], 'standing' => [601, 'tier_required'], 'suspended' => [602, 'suspended']];
    }

    #[DataProvider('mayNotVote')]
    public function testWhoMayNotVoteGetsTheReasonAndNoList(int $member, string $reason): void
    {
        $this->service->rankRows[601] = (object) ['rank_slug' => 'apprentice'];
        $this->service->tiers[601]    = 'caution';
        $this->service->rankRows[602] = (object) ['rank_slug' => 'apprentice'];
        $this->service->suspended     = [602];
        $service = $this->room([[1, self::PAGE]], [[8, self::PAGE, 'accepted']]);

        $room = $service->forMember($member, null, 20);

        self::assertFalse($room['viewer']['can_vote']['allowed']);
        self::assertSame($reason, $room['viewer']['can_vote']['reason_code']);
        self::assertSame($reason, $this->see($member)['viewer']['can_vote']['reason_code'], 'the vote says the same');
        self::assertSame([], $room['items']);
        self::assertFalse($room['pagination']['has_more']);
        self::assertNotContains('open', $service->reads);
        self::assertCount(1, $room['ended'], 'what they voted on stays');
    }

    public function testStandingOrPagesThatCannotBeReadAreNotAnEmptyList(): void
    {
        $this->service->tiers[self::MEMBER] = null;
        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal(fn () => $this->room([])->forMember(self::MEMBER, null, 20))->kind);

        $this->service->tiers[self::MEMBER] = 'neutral';
        $this->service->unreadable = ['rank'];
        foreach ([fn () => $this->room([])->forMember(self::MEMBER, null, 20), $this->requests(self::MEMBER)['POST']] as $request) {
            self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, self::refusal($request)->kind, 'never "no rank"');
        }

        $this->service->unreadable = [];
        $room            = $this->room([[1, self::PAGE]]);
        $room->pagesFail = true;
        $this->expectException(\BCC\Trust\Onchain\Repositories\RepositoryReadFailure::class);
        $room->forMember(self::MEMBER, null, 20);
    }

    /** Whoever gets a row is not refused for the page or for being part of it. */
    public function testPagesTheyMayNotOpenOrOwnAreLeftOut(): void
    {
        $this->service->pageOwners = [71 => self::OWNER, 72 => self::OWNER, 73 => self::MEMBER, 74 => 0];
        $service         = $this->room([[1, 71], [2, 72], [3, 73], [4, 74]], [[5, 72, 'accepted'], [6, 71, 'accepted']]);
        $service->hidden = [72];

        $room = $service->forMember(self::MEMBER, null, 20);

        self::assertSame([1], array_column($room['items'], 'id'), 'hidden, their own page, owner unknown');
        self::assertSame([6], array_column($room['ended'], 'id'));
        self::assertSame(['open', 'ended', 'pages', 'owners'], $service->reads);

        $this->service->pageOwners[71] = null;
        self::assertSame(
            DisputeVoteException::KIND_UNAVAILABLE,
            self::refusal(static fn () => $service->forMember(self::MEMBER, null, 20))->kind,
            'an owner that could not be read is not a shorter list'
        );
    }

    public function testPagesFollowEachOtherAndTheReadsStayTheSame(): void
    {
        $service = $this->room(array_map(static fn (int $id): array => [$id, self::PAGE], range(1, 45)), [[99, self::PAGE, 'accepted']]);

        $first  = $service->forMember(self::MEMBER, null, 20);
        self::assertCount(4, $service->reads);
        $second = $service->forMember(self::MEMBER, $first['pagination']['next_cursor'], 20);
        $third  = $service->forMember(self::MEMBER, $second['pagination']['next_cursor'], 20);

        self::assertSame(range(1, 45), array_column([...$first['items'], ...$second['items'], ...$third['items']], 'id'));
        self::assertSame([true, true, false], [$first['pagination']['has_more'], $second['pagination']['has_more'], $third['pagination']['has_more']]);
        self::assertNull($third['pagination']['next_cursor']);
        self::assertSame([1, 0, 0], [count($first['ended']), count($second['ended']), count($third['ended'])]);
        self::assertCount(20, $service->forMember(self::MEMBER, null, 500)['items'], 'never more than 20');
    }

    /** Two full lists, every dispute on another page: still one privacy read's worth. */
    public function testTwoFullListsAskForNoMorePagesThanOneReadTakes(): void
    {
        $this->service->pageOwners = array_fill(1001, 200, self::OWNER);
        $row     = static fn (int $id): array => [$id, 1000 + $id, 'accepted'];
        $service = $this->room(
            array_map(static fn (int $id): array => [$id, 1000 + $id], range(1, DisputeRoomService::OPEN_SCAN + 1)),
            array_map($row, range(101, 100 + DisputeRoomService::ENDED_SCAN))
        );

        $room = $service->forMember(self::MEMBER, null, 20);

        self::assertSame(range(1, 20), array_column($room['items'], 'id'));
        self::assertCount(DisputeRoomService::ENDED_LIMIT, $room['ended']);
        self::assertTrue($room['pagination']['has_more']);
    }

    /** A page full of disputes they may not see is short, and the next one goes on after it. */
    public function testDisputesTheyMayNotSeeDoNotEndTheList(): void
    {
        $hidden  = array_map(static fn (int $id): array => [$id, 72], range(1, DisputeRoomService::OPEN_SCAN));
        $service = $this->room([...$hidden, [100, self::PAGE]]);
        $service->hidden = [72];

        $first = $service->forMember(self::MEMBER, null, 20);
        self::assertSame([], $first['items']);
        self::assertTrue($first['pagination']['has_more']);

        $second = $service->forMember(self::MEMBER, $first['pagination']['next_cursor'], 20);
        self::assertSame([100], array_column($second['items'], 'id'));
        self::assertFalse($second['pagination']['has_more']);
    }

    /** @return array<string, array{string}> */
    public static function strangeCursors(): array
    {
        return [
            'not a cursor'  => ['nonsense'],
            'another list'  => [KeysetCursor::encode(KeysetCursor::SURFACE_ANNOUNCEMENT_COMMENTS, '2027-03-20 12:00:00', 9001)],
            'not a time'    => [KeysetCursor::encode(KeysetCursor::SURFACE_DISPUTE_ROOM, 'soon', 9001)],
            'no such day'   => [KeysetCursor::encode(KeysetCursor::SURFACE_DISPUTE_ROOM, '2027-02-31 12:00:00', 9001)],
        ];
    }

    #[DataProvider('strangeCursors')]
    public function testAStrangeCursorStartsAtTheTop(string $cursor): void
    {
        self::assertCount(2, $this->room([[1, self::PAGE], [2, self::PAGE]])->forMember(self::MEMBER, $cursor, 20)['items']);
    }

    public function testAnEndedVoteHasNoResultUntilStaffDecided(): void
    {
        $service = $this->room([], [
            [1, self::PAGE, 'reviewing'], [2, self::PAGE, 'awaiting_staff'], [3, self::PAGE, 'accepted'],
            [4, self::PAGE, 'accepted', 'gone'], [5, self::PAGE, 'rejected', 'kept'], [6, self::PAGE, 'timeout_no_quorum'], [7, self::PAGE, 'dismissed'],
            [8, self::PAGE, 'dismissed', null, true], [9, self::PAGE, 'accepted', 'gone', true],
        ]);

        $ended = $service->forMember(self::MEMBER, null, 20)['ended'];

        self::assertSame(['id', 'page', 'my_choice', 'awaiting_staff', 'outcome', 'downvote_gone', 'review_deleted', 'closed_at'], array_keys($ended[0]));
        self::assertSame(['uphold', '2026-12-01T12:00:00Z'], [$ended[0]['my_choice'], $ended[0]['closed_at']]);
        self::assertSame([true, true, false, false, false, false, false, false, false], array_column($ended, 'awaiting_staff'));
        self::assertSame([null, null, 'upheld', 'upheld', 'rejected', 'inconclusive', null, null, 'upheld'], array_column($ended, 'outcome'));
        self::assertSame([false, false, false, true, false, false, false, false, true], array_column($ended, 'downvote_gone'));
        self::assertSame([false, false, false, false, false, false, false, true, false], array_column($ended, 'review_deleted'), 'only when the deletion ended it');
    }

    public function testTheLastTenEndedVotes(): void
    {
        $ended = $this->room([], array_map(static fn (int $id): array => [$id, self::PAGE, 'accepted'], range(1, 14)))
            ->forMember(self::MEMBER, null, 20)['ended'];

        self::assertSame(range(1, 10), array_column($ended, 'id'));
    }
}
