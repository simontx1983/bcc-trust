<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Stubs\InMemoryBallotRepository;
use BCC\Trust\Tests\Stubs\StubClusterFindingsRepository;
use BCC\Trust\Tests\Stubs\StubPageOwnerResolver;
use BCC\Trust\Tests\Stubs\TestableDisputeConflictCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
require_once __DIR__ . '/../Stubs/poll-engine-stubs.php';
require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';
require_once __DIR__ . '/../Stubs/dispute-decision-stubs.php';

/** Nobody decides a dispute they are part of; a check that can't run throws. */
final class DisputeConflictCheckTest extends TestCase
{
    private const STAFF    = 1;
    private const LINKED   = 900;
    private const REPORTER = 29;
    private const VOTER    = 31;

    private InMemoryBallotRepository $ballots;
    private StubClusterFindingsRepository $clusters;
    private StubPageOwnerResolver $resolver;
    private TestableDisputeConflictCheck $check;

    protected function setUp(): void
    {
        $this->ballots  = new InMemoryBallotRepository();
        $this->clusters = new StubClusterFindingsRepository();
        $this->resolver = new StubPageOwnerResolver();
        $this->check    = new TestableDisputeConflictCheck($this->ballots, $this->clusters, $this->resolver);
    }

    public function testSomebodyWithNothingToDoWithItMayDecide(): void
    {
        self::assertFalse($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    public function testAPlainMemberOfThePageMayDecide(): void
    {
        $this->check->statuses[self::STAFF] = 'member';

        self::assertFalse($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    /** @return array<string, array{0: callable(self, int): void}> */
    public static function parts(): array
    {
        return [
            'owner by the vote\'s own check' => [static function (self $t, int $id): void { $t->resolver->owner = $id; }],
            'author of the page'  => [static function (self $t, int $id): void { $t->check->author = $id; }],
            'owner row'           => [static function (self $t, int $id): void { $t->check->statuses[$id] = 'member_owner'; }],
            'manager'             => [static function (self $t, int $id): void { $t->check->statuses[$id] = 'member_manager'; }],
            'banned from it'      => [static function (self $t, int $id): void { $t->check->statuses[$id] = 'banned'; }],
            'second owner by a verified claim' => [static function (self $t, int $id): void { $t->check->owners = [4000, $id]; }],
            'team member'         => [static function (self $t, int $id): void { $t->check->members = [$id]; }],
            'voted on it'         => [static function (self $t, int $id): void { $t->castBallot($id); }],
            'voted and withdrew'  => [static function (self $t, int $id): void {
                $t->ballots->withdraw(1, $t->castBallot($id), '2026-12-03 00:00:00');
            }],
        ];
    }

    /** @param callable(self, int): void $make */
    #[DataProvider('parts')]
    public function testSomebodyWhoIsPartOfItMayNotDecide(callable $make): void
    {
        $make($this, self::STAFF);

        self::assertTrue($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    /** @param callable(self, int): void $make */
    #[DataProvider('parts')]
    public function testALinkedAccountThatIsPartOfItCountsToo(callable $make): void
    {
        $make($this, self::LINKED);
        self::assertFalse($this->check->isPartOfCase(self::dispute(), self::STAFF), 'not linked yet');

        $this->clusters->suspected = [(object) ['member_user_ids' => '[1,900]']];
        self::assertTrue($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    public function testTheOpenerAndTheDisputedVoterMayNotDecide(): void
    {
        self::assertTrue($this->check->isPartOfCase(self::dispute(), self::REPORTER));
        self::assertTrue($this->check->isPartOfCase(self::dispute(), self::VOTER));

        $this->clusters->confirmed = [(object) ['member_user_ids' => '[1,31]']];
        self::assertTrue($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    public function testAFindingAboutOthersLinksNobody(): void
    {
        $this->clusters->confirmed = [(object) ['member_user_ids' => '[29,31]']];

        self::assertFalse($this->check->isPartOfCase(self::dispute(), self::STAFF));
    }

    public function testAMembersOwnPageHasNoPostToRead(): void
    {
        $this->check->authorFails = true;

        self::assertFalse($this->check->isPartOfCase(self::dispute(MemberSelfPageService::selfPageId(29)), self::STAFF));
    }

    /** @return array<string, array{0: callable(self): void}> */
    public static function failedReads(): array
    {
        return [
            'confirmed findings' => [static function (self $t): void { $t->clusters->failConfirmed = true; }],
            'suspected findings' => [static function (self $t): void { $t->clusters->failSuspected = true; }],
            'a broken finding'   => [static function (self $t): void { $t->clusters->confirmed = [(object) ['member_user_ids' => 'x']]; }],
            'more findings than one read returns' => [static function (self $t): void {
                $t->clusters->suspected = array_fill(0, 200, (object) ['member_user_ids' => '[29,31]']);
            }],
            'voters'             => [static function (self $t): void { $t->ballots->votersReadFails = true; }],
            'the page'           => [static function (self $t): void { $t->check->authorFails = true; }],
            'the page status'    => [static function (self $t): void { $t->check->statusFails = true; }],
            'verified owners'    => [static function (self $t): void { $t->check->ownersFail = true; }],
            'the team'           => [static function (self $t): void { $t->check->teamFails = true; }],
            'more owners than one read returns' => [static function (self $t): void { $t->check->owners = range(5000, 5049); }],
            'a bigger team than one read returns' => [static function (self $t): void { $t->check->members = range(5000, 5199); }],
        ];
    }

    /** @param callable(self): void $break */
    #[DataProvider('failedReads')]
    public function testACheckThatCouldNotRunIsNeverANo(callable $break): void
    {
        $break($this);

        $this->expectException(RepositoryReadFailure::class);
        $this->check->isPartOfCase(self::dispute(), self::STAFF);
    }

    private function castBallot(int $userId): int
    {
        return $this->ballots->insert(1, $userId, 'for', [
            'rank_slug'        => 'apprentice',
            'maturity'         => 1.0,
            'rank_multiplier'  => 1.0,
            'trust_multiplier' => 1.0,
            'trust_score'      => 50.0,
            'fraud_discount'   => 1.0,
            'effective_weight' => 1.0,
        ], 0, '2026-12-02 00:00:00', '2026-12-02 00:00:00');
    }

    private static function dispute(int $pageId = 77): DisputeCoreDTO
    {
        return new DisputeCoreDTO(42, 'awaiting_staff', 101, $pageId, self::VOTER, self::REPORTER);
    }
}
