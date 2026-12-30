<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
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
use BCC\Trust\Tests\Support\CoreSibling;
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

    private InMemoryBallotRepository $ballots;

    private InMemoryPollRepository $polls;

    private StubClusterFindingsRepository $linked;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
        require_once __DIR__ . '/../Stubs/poll-engine-stubs.php';
        require_once __DIR__ . '/../Stubs/voting-points-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-vote-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-decision-stubs.php';
        require_once __DIR__ . '/../Stubs/dispute-decision-panel-stubs.php';

        RankUnitWpFakes::reset();
        $GLOBALS['bcc_test_staff_id'] = self::STAFF;

        $polls   = $this->polls = new InMemoryPollRepository();
        $ballots = $this->ballots = new InMemoryBallotRepository();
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
            new TestableDisputeConflictCheck($ballots, $this->linked = new StubClusterFindingsRepository(), new StubPageOwnerResolver())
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
        self::assertStringContainsString('Gone. The member took it back or changed it, or moderation removed it.', $page);
    }

    /** The sentence takes the place of what the penalty is, and only the decision is left to choose. */
    public function testWhileTheReviewIsHiddenThePenaltyCannotBeChosen(): void
    {
        $sentence                = 'This review is hidden now. Its downvote doesn&#039;t count, so nobody gets a penalty.';
        $locked                  = '<fieldset style="margin:12px 0;" disabled><legend><strong>Penalty</strong>';
        $this->service->downvote = self::downvote();
        $this->service->hidden   = true;

        $page = $this->page('awaiting_staff');
        self::assertSame(1, substr_count($page, $sentence));
        self::assertStringContainsString($locked, $page);
        self::assertStringContainsString('value="none" checked', $page);
        self::assertSame(1, substr_count($page, ' checked'));
        self::assertStringNotContainsString('more on their fraud score', $page);
        foreach (['accepted', 'rejected'] as $decision) {
            self::assertStringContainsString('name="decision" value="' . $decision . '" required', $page);
        }
        self::assertSame(1, substr_count($page, ' disabled'), 'removing and keeping stay possible');

        $this->service->hidden = false;
        $page = $this->page('awaiting_staff');
        self::assertStringNotContainsString($sentence, $page);
        self::assertStringNotContainsString(' disabled', $page);
        self::assertStringContainsString('value="default" checked', $page);
        self::assertStringContainsString('more on their fraud score', $page);
    }

    public function testAHiddenReviewThatCouldNotBeCheckedShowsNoForm(): void
    {
        $this->service->downvote        = self::downvote();
        $this->service->hiddenReadFails = true;

        $page = $this->page('awaiting_staff');

        self::assertStringContainsString('This case could not be read. Reload the page to try again.', $page);
        self::assertStringNotContainsString('Your decision', $page);
    }

    /** A page's owner or the reviewed member: both sentences fit either. */
    public function testTheFormNamesTheMemberWhoOpenedTheDispute(): void
    {
        $this->polls->close(
            $this->polls->create('dispute', 'dispute', self::DISPUTE, '2026-12-01 00:00:00', '2026-12-08 00:00:00', '2027-03-01 00:00:00'),
            'inconclusive',
            '2026-12-09 00:00:00'
        );

        $page = $this->page('awaiting_staff');

        self::assertStringContainsString('If it stays, it is for the member who opened the dispute: 5 points less, and 5 more on their fraud score.', $page);
        self::assertStringContainsString('Nobody gets a penalty, and the member who opened the dispute can open a new one.', $page);
        self::assertStringNotContainsString('page owner', $page);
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

    /** Staff see how many votes were left out because of the voter, and nobody's name. */
    public function testVotesLeftOutBecauseOfTheVoterAreCounted(): void
    {
        $this->service->downvote = self::downvote();
        self::assertStringNotContainsString('Left out', $this->page('awaiting_staff'), 'no line when there are none');

        // weight of its own, linked group, counted
        foreach ([[1.0, null, true], [1.0, null, false], [0.5, null, false], [0.0, null, false], [1.0, 9, false]] as $i => [$weight, $group, $counted]) {
            $id = $this->ballots->insert(1, 501 + $i, 'for', [
                'rank_slug' => 'apprentice', 'maturity' => 1.0, 'rank_multiplier' => 1.0, 'trust_multiplier' => 1.0,
                'trust_score' => 50.0, 'fraud_discount' => 1.0, 'effective_weight' => $weight,
            ], 0, '2026-12-02 00:00:00', '2026-12-02 00:00:00');
            $this->ballots->recordClosureAudit(1, $id, null, $group, $counted ? $weight : 0.0, $counted);
        }

        $page = $this->page('awaiting_staff');
        self::assertStringContainsString('>Votes that counted</th><td>1</td>', $page);
        self::assertStringContainsString('>Left out, too few points or suspended</th><td>2</td>', $page);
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

    /** @return array<string, array{mixed, int, bool, list<string>, list<string>}> level, blocks, block read fails, shown, not shown */
    public static function settings(): array
    {
        $heading = 'Settings of the member who opened this dispute';
        $unknown = 'Could not be checked.';

        return [
            'open to everybody'            => ['10', 0, false, [], [$heading]],
            'open to all members'          => ['20', 0, false, [], [$heading]],
            'not open to other members'    => ['40', 0, false, [$heading, '>Profile</th><td>Not open to other members now</td>'], ['>Blocks<', $unknown]],
            'the old friends level'        => ['30', 0, false, ['Not open to other members now'], ['>Blocks<']],
            'a level nobody checks'        => ['25', 0, false, ['Not open to other members now'], ['>Blocks<']],
            'the level could not be read'  => [null, 0, false, [$heading, '>Profile</th><td>' . $unknown], ['Not open', '>Blocks<']],
            'blocks one member'            => ['10', 1, false, [$heading, '>Blocks</th><td>1 member now</td>'], ['>Profile<']],
            'blocks three members'         => ['20', 3, false, ['>Blocks</th><td>3 members now</td>'], ['>Profile<', 'or more']],
            'one below the limit'          => ['20', 499, false, ['>Blocks</th><td>499 members now</td>'], ['or more']],
            'at the limit'                 => ['20', 500, false, ['>Blocks</th><td>500 members or more now</td>'], []],
            'the blocks could not be read' => ['10', 0, true, [$heading, '>Blocks</th><td>' . $unknown], ['>Profile<', 'member now']],
            'both'                         => ['40', 2, false, ['Not open to other members now', '2 members now'], []],
        ];
    }

    /**
     * @param list<string> $shown
     * @param list<string> $notShown
     */
    #[DataProvider('settings')]
    public function testAMembersDisputeShowsHowOpenTheProfileIs(mixed $level, int $blocks, bool $fails, array $shown, array $notShown): void
    {
        require_once CoreSibling::require('src/Feed/PostVisibilityLevel.php');
        \PeepSoUser::$level           = $level;
        PeepSoBlockRepository::$blocks = $blocks;
        PeepSoBlockRepository::$fails  = $fails;
        $this->service->downvote       = self::downvote();

        foreach (['reviewing', 'awaiting_staff'] as $status) {
            $page = $this->page($status, MemberSelfPageService::selfPageId(self::REPORTER));
            foreach ($shown as $text) {
                self::assertStringContainsString($text, $page, $status);
            }
            foreach ($notShown as $text) {
                self::assertStringNotContainsString($text, $page, $status);
            }
        }
        self::assertSame([self::REPORTER, self::REPORTER], \PeepSoUser::$asked, 'the member whose review it is');
        self::assertSame([self::REPORTER, self::REPORTER], PeepSoBlockRepository::$asked);
    }

    /** A page's dispute, someone in the case, a case not checked for that, and a decided one: not even read. */
    public function testNobodyElseSeesTheMembersSettings(): void
    {
        \PeepSoUser::$level           = '40';
        PeepSoBlockRepository::$blocks = 3;
        $this->service->downvote       = self::downvote();
        $member                        = MemberSelfPageService::selfPageId(self::REPORTER);

        $pages = [$this->page('reviewing'), $this->page('awaiting_staff')];

        $GLOBALS['bcc_test_staff_id'] = self::REPORTER;
        $pages[] = $this->page('reviewing', $member);
        $pages[] = $this->page('awaiting_staff', $member);

        $GLOBALS['bcc_test_staff_id'] = self::STAFF;
        $this->linked->failConfirmed  = true;
        $pages[] = $this->page('reviewing', $member);
        $pages[] = $unchecked = $this->page('awaiting_staff', $member);
        self::assertStringNotContainsString('Your decision', $unchecked);
        $this->linked->failConfirmed  = false;

        $this->service->stored        = new DisputeDecisionDTO(
            3, self::DISPUTE, 2, '2026-12-10 10:00:00', 'accepted', 'passed', 12, false, null, 'removed', ''
        );
        $pages[] = $this->page('accepted', $member);
        $pages[] = $this->page('awaiting_staff', $member);

        foreach ($pages as $page) {
            self::assertNotSame('', $page);
            self::assertStringNotContainsString('Settings of the member', $page);
        }
        self::assertSame([], \PeepSoUser::$asked);
        self::assertSame([], PeepSoBlockRepository::$asked);
    }

    private function page(string $status, int $pageId = 77): string
    {
        $this->service->dispute = new DisputeCoreDTO(self::DISPUTE, $status, 101, $pageId, 31, self::REPORTER);
        ob_start();
        try {
            DisputeDecisionPanel::render(new DisputeDetailDTO(
                self::DISPUTE, 101, $pageId, 31, self::REPORTER, 'reason', null, $status, '2026-12-01 00:00:00', null, 'Page', 'Reporter', 'Voter'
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
