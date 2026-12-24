<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Disputes\Admin\DisputeDecisionPanel;
use BCC\Trust\Disputes\DisputesPlugin;
use BCC\Trust\Disputes\DTO\DisputeCoreDTO;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Rank\Support\RankScoringConfig;
use BCC\Trust\Tests\Stubs\InMemoryBallotRepository;
use BCC\Trust\Tests\Stubs\InMemoryPollRepository;
use BCC\Trust\Tests\Stubs\RankUnitWpFakes;
use BCC\Trust\Tests\Stubs\StubClusterFindingsRepository;
use BCC\Trust\Tests\Stubs\StubPageOwnerResolver;
use BCC\Trust\Tests\Stubs\TestableDisputeConflictCheck;
use BCC\Trust\Tests\Stubs\TestableDisputeDecisionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** What the staff page of a dispute says about the downvote, open and decided. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DisputeDecisionPanelTest extends TestCase
{
    private const DISPUTE  = 42;
    private const STAFF    = 1;
    private const REPORTER = 29;

    private TestableDisputeDecisionService $service;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
        require_once __DIR__ . '/../Stubs/poll-engine-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-decision-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-decision-panel-stubs.php';

        RankUnitWpFakes::reset();
        $GLOBALS['bcc_test_staff_id'] = self::STAFF;

        $polls   = new InMemoryPollRepository();
        $ballots = new InMemoryBallotRepository();
        $polls->close(
            $polls->create('dispute', 'dispute', self::DISPUTE, '2026-12-01 00:00:00', '2026-12-08 00:00:00', '2027-03-01 00:00:00'),
            'passed',
            '2026-12-09 00:00:00'
        );
        $this->service = new TestableDisputeDecisionService(
            (new \ReflectionClass(VoteRepository::class))->newInstanceWithoutConstructor(),
            $polls,
            $ballots,
            RankScoringConfig::fromDefaultFile(),
            new TestableDisputeConflictCheck($ballots, new StubClusterFindingsRepository(), new StubPageOwnerResolver())
        );
        (new \ReflectionProperty(DisputesPlugin::class, 'disputeDecisionService'))->setValue(DisputesPlugin::instance(), $this->service);
    }

    public function testAnOpenCaseSaysWhetherTheDownvoteIsStillThere(): void
    {
        $this->service->downvote = self::downvote();
        $page = $this->page('awaiting_staff');
        self::assertStringContainsString('Downvote now', $page);
        self::assertStringContainsString('Still there', $page);

        $this->service->downvote = null;
        $page = $this->page('awaiting_staff');
        self::assertStringContainsString('Downvote now', $page);
        self::assertStringContainsString('Gone. The member took it back or changed it.', $page);
    }

    /** @return array<string, array{string, string, ?string, bool, string}> status, decision, result, downvote still there, what the decision says */
    public static function decided(): array
    {
        return [
            'staff removed it'         => ['accepted', 'accepted', 'removed', false, 'Removed'],
            'it stays'                 => ['rejected', 'rejected', 'kept', true, 'Stays'],
            'it was already gone'      => ['accepted', 'accepted', 'gone', false, 'Was already gone'],
            'stored, not carried out'  => ['awaiting_staff', 'accepted', null, true, 'Not carried out yet'],
        ];
    }

    #[DataProvider('decided')]
    public function testADecidedCaseLeavesItToTheDecision(string $status, string $decision, ?string $result, bool $there, string $says): void
    {
        $this->service->downvote = $there ? self::downvote() : null;
        $this->service->stored   = new DisputeDecisionDTO(
            3, self::DISPUTE, 2, '2026-12-10 10:00:00', $decision, 'passed', 12, false, null, $result, ''
        );

        $page = $this->page($status);

        self::assertStringNotContainsString('Downvote now', $page);
        self::assertStringNotContainsString('The member took it back', $page);
        self::assertStringContainsString('>Downvote</th><td>' . $says . '</td>', $page);
        self::assertStringContainsString('Members voted', $page);
    }

    /** Someone who is part of the case sees only that it waits. */
    public function testSomeoneInTheCaseSeesNothingAboutTheDownvoteUntilItIsDecided(): void
    {
        $GLOBALS['bcc_test_staff_id'] = self::REPORTER;
        $this->service->downvote      = self::downvote();

        $page = $this->page('awaiting_staff');

        self::assertStringContainsString('Waiting for staff', $page);
        foreach (['Downvote now', 'Its text now', 'Members voted', 'Your decision'] as $hidden) {
            self::assertStringNotContainsString($hidden, $page);
        }
    }

    private function page(string $status): string
    {
        $this->service->dispute = new DisputeCoreDTO(self::DISPUTE, $status, 101, 77, 31, self::REPORTER);
        ob_start();
        try {
            DisputeDecisionPanel::render(new DisputeDetailDTO(
                self::DISPUTE, 101, 77, 31, self::REPORTER, 'reason', null, $status, '2026-12-01 00:00:00', null, 'Page', 'Reporter', 'Voter'
            ));
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private static function downvote(): object
    {
        return (object) ['id' => '101', 'vote_type' => '-1', 'reason' => 'Never answers', 'explanation' => null];
    }
}
