<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Tests\Unit;

use BCC\Trust\Disputes\Services\DisputeResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DisputeResolver::carryOut(): it gets a decision's id, and
 * everything else comes from the stored decision and the dispute.
 *
 * ## Isolation strategy
 *
 * Every test method runs in its OWN PHP subprocess (see the
 * RunTestsInSeparateProcesses + PreserveGlobalState(false) attributes
 * below). Inside the subprocess, setUp() pulls in
 * tests/Stubs/resolver-stubs.php which defines in-namespace test doubles
 * (DisputeRepository, DisputeNotificationService, ServiceLocator, Logger,
 * and the DisputeAdjudicationInterface itself) at the exact production
 * FQNs, then manually requires the real DisputeResolver.php. Because the
 * stubs are registered before the resolver references them, Composer's
 * autoloader never loads the real production classes in the subprocess.
 *
 * The main PHPUnit process — where ComputeVerdictTest runs — is
 * completely untouched: the stubs file is never included there, so
 * the real DisputeRepository loads normally via PSR-4.
 */
#[CoversClass(DisputeResolver::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DisputeResolverTest extends TestCase
{
    private const DISPUTE_ID  = 42;
    private const VOTE_ID     = 101;
    private const PAGE_ID     = 77;
    private const VOTER_ID    = 31;
    private const REPORTER_ID = 29;
    private const STAFF_ID    = 99;
    private const DECISION_ID = 7;

    /** @var object Fake adjudicator with call-log array and configurable results. */
    private object $adjudicator;

    protected function setUp(): void
    {
        parent::setUp();

        // Load stubs inside the subprocess. Cannot live at file scope:
        // PHPUnit parses all test files in the main process during
        // discovery, and file-scope class definitions would leak into
        // ComputeVerdictTest's process.
        require_once __DIR__ . '/../Stubs/resolver-stubs.php';

        \BCC\Trust\Disputes\Repositories\DisputeRepository::reset();
        \BCC\Trust\Disputes\Services\DisputeNotificationService::reset();
        \BCC\Core\ServiceLocator::reset();

        \BCC\Trust\Disputes\Repositories\DisputeRepository::$dispute = new \BCC\Trust\Disputes\DTO\DisputeCoreDTO(
            self::DISPUTE_ID,
            'awaiting_staff',
            self::VOTE_ID,
            self::PAGE_ID,
            self::VOTER_ID,
            self::REPORTER_ID
        );

        $this->adjudicator = $this->makeFakeAdjudicator();
        \BCC\Core\ServiceLocator::$adjudicator = $this->adjudicator;
    }

    /**
     * Instantiate a fake that implements the interface. Built lazily
     * inside the subprocess because the interface is only defined after
     * the stubs file loads.
     */
    private function makeFakeAdjudicator(): object
    {
        return new class implements \BCC\Core\Contracts\DisputeAdjudicationInterface {
            /** @var list<array<string,int|bool|string>> */
            public array $calls = [];
            public bool $acceptResult = true;
            public bool $rejectResult = true;

            public function acceptVoteDispute(
                int $disputeId,
                int $voteId,
                int $pageId,
                int $voterId,
                int $resolvedBy
            ): bool {
                $this->calls[] = [
                    'method'      => 'accept',
                    'dispute_id'  => $disputeId,
                    'vote_id'     => $voteId,
                    'page_id'     => $pageId,
                    'voter_id'    => $voterId,
                    'resolved_by' => $resolvedBy,
                ];
                return $this->acceptResult;
            }

            public function rejectVoteDispute(
                int $disputeId,
                int $voteId,
                int $pageId,
                int $reporterId,
                int $resolvedBy,
                bool $quorumMet
            ): bool {
                $this->calls[] = [
                    'method'      => 'reject',
                    'dispute_id'  => $disputeId,
                    'vote_id'     => $voteId,
                    'page_id'     => $pageId,
                    'reporter_id' => $reporterId,
                    'resolved_by' => $resolvedBy,
                    'quorum_met'  => $quorumMet,
                ];
                return $this->rejectResult;
            }
        };
    }

    private function resolver(): \BCC\Trust\Disputes\Services\DisputeResolver
    {
        return new \BCC\Trust\Disputes\Services\DisputeResolver();
    }

    /** Store a decision and carry it out. */
    private function carryOut(string $decision, bool $penalty = false, ?string $downvote = null): bool
    {
        \BCC\Trust\Disputes\Repositories\DisputeDecisionRepository::$decision = new \BCC\Trust\Disputes\DTO\DisputeDecisionDTO(
            self::DECISION_ID,
            self::DISPUTE_ID,
            self::STAFF_ID,
            '2026-12-10 10:00:00',
            $decision,
            'inconclusive',
            3,
            $penalty,
            null,
            $downvote,
            'x'
        );

        return $this->resolver()->carryOut(self::DECISION_ID);
    }

    /** @return list<string> */
    private function mails(): array
    {
        return array_map(
            static fn (array $call): string => implode(':', [$call[0], ...array_slice($call[1], 1)]),
            \BCC\Trust\Disputes\Services\DisputeNotificationService::$calls
        );
    }

    public function testAnAcceptedDisputeRemovesTheDownvoteUnderTheStaffMembersId(): void
    {
        self::assertTrue($this->carryOut('accepted'));

        $this->assertCallLogged('beginResolveTransaction', [self::DISPUTE_ID, self::DECISION_ID]);
        self::assertSame([[
            'method'      => 'accept',
            'dispute_id'  => self::DISPUTE_ID,
            'vote_id'     => self::VOTE_ID,
            'page_id'     => self::PAGE_ID,
            'voter_id'    => self::VOTER_ID,
            'resolved_by' => self::STAFF_ID,
        ]], $this->adjudicator->calls);
        $this->assertCallLogged('setAdjudicationStatus', [self::DISPUTE_ID, 'completed']);
        self::assertSame([
            'bcc_disputes_email_reporter_result:29:accepted',
            'bcc_disputes_email_voter_result:31:accepted:' . self::PAGE_ID,
        ], $this->mails());
    }

    public function testARejectedDisputePassesTheStoredPenaltyOn(): void
    {
        self::assertTrue($this->carryOut('rejected', true));
        self::assertTrue($this->carryOut('rejected', false));

        self::assertSame(['reject', 'reject'], array_column($this->adjudicator->calls, 'method'));
        self::assertSame([true, false], array_column($this->adjudicator->calls, 'quorum_met'));
        self::assertSame([self::REPORTER_ID, self::REPORTER_ID], array_column($this->adjudicator->calls, 'reporter_id'));
    }

    public function testNoDecisionNeverCallsTheAdjudicator(): void
    {
        self::assertTrue($this->carryOut('timeout_no_quorum'));

        self::assertSame([], $this->adjudicator->calls);
        self::assertSame(
            [[self::DECISION_ID, 'kept']],
            \BCC\Trust\Disputes\Repositories\DisputeDecisionRepository::$recorded
        );
        $this->assertCallLogged('setAdjudicationStatus', [self::DISPUTE_ID, 'completed']);
        self::assertCount(2, $this->mails());
    }

    public function testNoDecisionOnADownvoteThatIsGoneRecordsThat(): void
    {
        \BCC\Trust\Disputes\Services\DisputedDownvote::$gone = true;

        self::assertTrue($this->carryOut('timeout_no_quorum'));

        self::assertSame(
            [[self::DECISION_ID, 'gone']],
            \BCC\Trust\Disputes\Repositories\DisputeDecisionRepository::$recorded
        );
    }

    public function testNoDecisionStaysUnfinishedWhenTheDownvoteCannotBeRead(): void
    {
        \BCC\Trust\Disputes\Services\DisputedDownvote::$readFails = true;

        self::assertFalse($this->carryOut('timeout_no_quorum'));

        $this->assertCallLogged('setAdjudicationStatus', [self::DISPUTE_ID, 'failed']);
        self::assertSame([], $this->mails());
    }

    public function testSomebodyWhoTookTheDownvoteBackGetsNoMail(): void
    {
        self::assertTrue($this->carryOut('accepted', true, 'gone'));

        self::assertSame(['bcc_disputes_email_reporter_result:29:downvote_gone'], $this->mails());
    }

    public function testASecondJobDoesNothing(): void
    {
        // Already carried out, or dismissed since the decision: no row moves.
        \BCC\Trust\Disputes\Repositories\DisputeRepository::$beginResult = [
            'success'       => false,
            'affected_rows' => 0,
            'db_error'      => null,
            'race'          => true,
        ];

        self::assertFalse($this->carryOut('accepted'));
        self::assertSame([], $this->adjudicator->calls);
        self::assertSame([], $this->mails());
        $this->assertCallNotLogged('commitTransaction');
        $this->assertCallNotLogged('setAdjudicationStatus');
    }

    /** The database took the status back: the dispute still waits, and the sweep picks it up. */
    public function testAFailedCommitCarriesNothingOut(): void
    {
        \BCC\Trust\Disputes\Repositories\DisputeRepository::$commitResult = false;

        self::assertFalse($this->carryOut('accepted'));
        self::assertSame([], $this->adjudicator->calls);
        self::assertSame([], $this->mails());
        $this->assertCallNotLogged('setAdjudicationStatus');
    }

    public function testWithoutAStoredDecisionNothingHappens(): void
    {
        self::assertFalse($this->resolver()->carryOut(self::DECISION_ID));

        \BCC\Trust\Disputes\Repositories\DisputeDecisionRepository::$readFails = true;
        self::assertFalse($this->carryOut('accepted'));

        self::assertSame([], $this->adjudicator->calls);
        $this->assertCallNotLogged('beginResolveTransaction');
    }

    public function testWithoutTheTrustEngineTheDisputeKeepsWaiting(): void
    {
        \BCC\Core\ServiceLocator::$hasReal[\BCC\Core\Contracts\DisputeAdjudicationInterface::class] = false;

        self::assertFalse($this->carryOut('rejected'));

        $this->assertCallNotLogged('beginResolveTransaction');
        self::assertSame([], $this->adjudicator->calls);
    }

    public function testAFailedAdjudicationIsMarkedAndTellsNobody(): void
    {
        $this->adjudicator->acceptResult = false;

        self::assertFalse($this->carryOut('accepted'));

        $this->assertCallLogged('setAdjudicationStatus', [self::DISPUTE_ID, 'failed']);
        self::assertSame([], $this->mails());
    }

    public function testNobodyIsToldWhileTheStatusDidNotStick(): void
    {
        \BCC\Trust\Disputes\Repositories\DisputeRepository::$adjStatus = 'pending';

        self::assertFalse($this->carryOut('accepted'));
        self::assertSame([], $this->mails());
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * @param list<mixed> $expectedArgs
     */
    private function assertCallLogged(string $method, array $expectedArgs = []): void
    {
        foreach (\BCC\Trust\Disputes\Repositories\DisputeRepository::$calls as $call) {
            if ($call[0] !== $method) {
                continue;
            }
            if ($expectedArgs === []) {
                self::assertSame($method, $call[0]);
                return;
            }
            $actualArgs = array_slice($call, 1);
            if ($actualArgs === $expectedArgs) {
                self::assertSame($expectedArgs, $actualArgs);
                return;
            }
        }

        self::fail(sprintf(
            "Expected repository call '%s' with args %s, got call log:\n%s",
            $method,
            json_encode($expectedArgs),
            json_encode(\BCC\Trust\Disputes\Repositories\DisputeRepository::$calls, JSON_PRETTY_PRINT)
        ));
    }

    private function assertCallNotLogged(string $method): void
    {
        foreach (\BCC\Trust\Disputes\Repositories\DisputeRepository::$calls as $call) {
            if ($call[0] === $method) {
                self::fail(sprintf(
                    "Expected repository call '%s' NOT to be made, but found it in call log:\n%s",
                    $method,
                    json_encode(\BCC\Trust\Disputes\Repositories\DisputeRepository::$calls, JSON_PRETTY_PRINT)
                ));
            }
        }
        self::assertTrue(true);
    }
}
