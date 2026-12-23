<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Onchain\Services\DelegationEligibilityService;
use BCC\Trust\Onchain\Services\NftGroupGateService;
use BCC\Trust\Onchain\Services\ValidatorGroupGateService;
use BCC\Trust\Onchain\ValueObjects\DelegationVerdict;
use BCC\Trust\Onchain\ValueObjects\JoinResult;
use BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Delegator-community join gate — ValidatorGroupGateService.
 *
 * PeepSoGroupWriter::join is the TRUSTED-BACKEND DOOR: it writes
 * gm_user_status='member' unconditionally, bypassing PeepSo's own UI
 * approval. So this service's checks are the ONLY thing standing between
 * an arbitrary caller and a closed, gated community. Every case below
 * asserts on the writer call-log, not just the returned code — a gate that
 * returns the right error but still wrote membership is the failure mode
 * that matters.
 *
 * The load-bearing invariant is FAIL-CLOSED on UNKNOWN: an LCD outage must
 * never admit someone we cannot prove delegates (it is indistinguishable
 * from "sold everything" at the data layer, which is precisely why
 * DelegationVerdict has three outcomes instead of a nullable int).
 *
 * ## Isolation
 * Runs in its own subprocess; setUp() pulls in
 * tests/Stubs/validator-gate-stubs.php which fakes the repositories, the
 * PeepSo writer, and the two injected services at their FQNs.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorGroupGateTest extends TestCase
{
    private const USER_ID  = 7;
    private const GROUP_ID = 3200;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-gate-stubs.php';
        $GLOBALS['__bcc_valgate_fixture'] = [
            'config'      => new ValidatorGatedGroupConfig(
                self::GROUP_ID,
                8,
                4242,
                'cosmosvaloper1fixture',
                1.0
            ),
            'opted_out'   => false,
            'is_member'   => false,
            'chain_type'  => 'cosmos',
            'verdict'     => null,
            'join_result' => true,
            'join_calls'  => [],
            'cleared'     => [],
        ];
    }

    private function service(): ValidatorGroupGateService
    {
        return new ValidatorGroupGateService(
            new NftGroupGateService(),
            new DelegationEligibilityService()
        );
    }

    /** @return list<array{0: int, 1: int}> */
    private static function joinCalls(): array
    {
        return $GLOBALS['__bcc_valgate_fixture']['join_calls'];
    }

    private static function assertNoMembershipWritten(): void
    {
        self::assertSame([], self::joinCalls(), 'the PeepSo writer must not run when the gate rejects');
    }

    public function testEligibleDelegatorJoins(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['verdict'] = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertTrue($result->success);
        self::assertSame(JoinResult::CODE_OK, $result->code);
        self::assertSame([[self::USER_ID, self::GROUP_ID]], self::joinCalls());
        // A successful join clears any stale opt-out so the buckets move
        // the group out of `opted_out`.
        self::assertSame([[self::USER_ID, self::GROUP_ID]], $GLOBALS['__bcc_valgate_fixture']['cleared']);
    }

    /** The delegation may have been that wallet's. */
    public function testAWalletRemovedWhileTheChainWasAskedMakesNoMember(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['verdict']     = DelegationVerdict::eligible(1.0, 25.0);
        $GLOBALS['__bcc_valgate_fixture']['still_there'] = false;

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code, 'trying again gives the right answer');
        self::assertNoMembershipWritten();
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared']);
        self::assertSame(
            ['before', 'asked', [[501 => 8], self::USER_ID, 8]],
            $GLOBALS['__bcc_valgate_fixture']['wallet_looks']
        );
    }

    public function testUnknownVerdictFailsClosedAndWritesNothing(): void
    {
        // LCD outage: we cannot prove the delegation. Never admit.
        $GLOBALS['__bcc_valgate_fixture']['verdict'] = DelegationVerdict::unknown(1.0, null);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testIneligibleDelegatorIsRejected(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['verdict'] = DelegationVerdict::ineligible(1.0, 0.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testDustStakeBelowMinimumIsRejected(): void
    {
        // The min-stake gate exists to stop dust-delegation farming.
        $GLOBALS['__bcc_valgate_fixture']['config']  = new ValidatorGatedGroupConfig(
            self::GROUP_ID,
            8,
            4242,
            'cosmosvaloper1fixture',
            10.0
        );
        $GLOBALS['__bcc_valgate_fixture']['verdict'] = DelegationVerdict::ineligible(10.0, 0.000001);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, $result->code);
        self::assertNoMembershipWritten();
    }

    /**
     * F-158 (product decision 2026-11-10): leaving must not lock a member
     * out of rejoining with a click. A VOLUNTARY opt-out no longer blocks
     * an explicit Join; eligibility is still required, and success clears it.
     */
    public function testAVoluntaryOptOutNoLongerBlocksAnExplicitJoin(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['opted_out'] = 'voluntary';
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertTrue($result->success);
        self::assertSame(JoinResult::CODE_OK, $result->code);
        self::assertSame([[self::USER_ID, self::GROUP_ID]], self::joinCalls());
        self::assertSame([[self::USER_ID, self::GROUP_ID]], $GLOBALS['__bcc_valgate_fixture']['cleared'], 'success clears the opt-out');
    }

    /**
     * H7: the delegator join door reads the shared opt-out map through the
     * TRUSTED read too. Unreadable is the transient 503, before any
     * delegation lookup, and nothing is written or cleared.
     */
    public function testAnUnreadableOptOutMapIs503NotAJoin(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['opted_out'] = 'unreadable';
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertNoMembershipWritten();
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared']);
    }

    public function testAVoluntaryOptOutStillRequiresEligibility(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['opted_out'] = 'voluntary';
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::ineligible(1.0, 0.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, $result->code);
        self::assertNoMembershipWritten();
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared'], 'a refused join leaves the opt-out in place');
    }

    /**
     * ⚠ A MODERATOR EVICTION STILL REFUSES (confirmed by the user). The
     * permanent opt-out is what stops an evicted member rejoining the moment
     * they still delegate. Refused before any eligibility read.
     */
    public function testAModEvictedDelegatorIsStillRefusedOnExplicitJoin(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['opted_out'] = 'permanent';
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::eligible(1.0, 99.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_OPT_OUT_ACTIVE, $result->code);
        self::assertNoMembershipWritten();
    }

    /**
     * F-271: a PeepSo ban is a moderator removal. Refused with the same 403
     * opt_out_active as an eviction, before any eligibility read, instead of
     * reaching the writer and surfacing its refusal as a 503 "try again".
     */
    public function testABannedDelegatorIsRefusedAsRemovedNotAsATransientFailure(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['banned']  = true;
        $GLOBALS['__bcc_valgate_fixture']['verdict'] = DelegationVerdict::eligible(1.0, 99.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_OPT_OUT_ACTIVE, $result->code);
        self::assertNoMembershipWritten();
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared']);
    }

    /**
     * A community that is not published answers exactly like a group that is
     * no delegator community, for a delegator, a member and a removed member
     * alike. Nothing is written and no opt-out is cleared.
     */
    #[DataProvider('peopleAtTheDoor')]
    public function testACommunityThatIsNotPublishedAnswersLikeAMissingOne(array $person): void
    {
        $GLOBALS['__bcc_valgate_fixture'] = array_merge(
            $GLOBALS['__bcc_valgate_fixture'],
            ['verdict' => DelegationVerdict::eligible(1.0, 25.0), 'published' => false],
            $person
        );

        self::assertEquals(JoinResult::notAHolderGroup(), $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID));
        self::assertNoMembershipWritten();
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function peopleAtTheDoor(): array
    {
        return [
            'an eligible delegator'           => [[]],
            'a member'                        => [['is_member' => true]],
            'removed by a moderator'          => [['opted_out' => 'permanent']],
            'banned'                          => [['banned' => true]],
            'their opt-outs cannot be read'   => [['opted_out' => 'unreadable']],
            'the chain does not answer'       => [['verdict' => null]],
        ];
    }

    /** Whether it is published cannot be read: "try again", and nobody is let in. */
    public function testAnUnreadableStatusRefusesTheJoinAsTransient(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['published'] = null;
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testAlreadyMemberIsIdempotentWithNoWrite(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['is_member'] = true;
        $GLOBALS['__bcc_valgate_fixture']['verdict']   = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertTrue($result->success);
        self::assertSame(JoinResult::CODE_ALREADY_MEMBER, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testNonCosmosChainIsUnsupported(): void
    {
        // V1 cut: the gate needs a Cosmos LCD. An EVM-backed row must not
        // fall through to a join.
        $GLOBALS['__bcc_valgate_fixture']['chain_type'] = 'evm';
        $GLOBALS['__bcc_valgate_fixture']['verdict']    = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_CHAIN_UNSUPPORTED, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testMissingChainRowIsUnsupported(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['chain_type'] = null;
        $GLOBALS['__bcc_valgate_fixture']['verdict']    = DelegationVerdict::eligible(1.0, 25.0);

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_CHAIN_UNSUPPORTED, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testNonDelegatorGroupIsRejected(): void
    {
        $GLOBALS['__bcc_valgate_fixture']['config'] = null;

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_NOT_A_HOLDER_GROUP, $result->code);
        self::assertNoMembershipWritten();
    }

    public function testBannedMembershipRefusalSurfacesAsTransientAndClearsNoOptOut(): void
    {
        // PeepSoGroupWriter::join returns false for a banned row (it
        // refuses to flip a group-level ban back to member). Nothing was
        // written, so nothing may be reported as joined — and the opt-out
        // must NOT be cleared.
        $GLOBALS['__bcc_valgate_fixture']['verdict']     = DelegationVerdict::eligible(1.0, 25.0);
        $GLOBALS['__bcc_valgate_fixture']['join_result'] = false;

        $result = $this->service()->joinIfEligible(self::USER_ID, self::GROUP_ID);

        self::assertFalse($result->success);
        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertSame([], $GLOBALS['__bcc_valgate_fixture']['cleared']);
    }

    public function testInvalidIdentifiersAreRejected(): void
    {
        self::assertFalse($this->service()->joinIfEligible(0, self::GROUP_ID)->success);
        self::assertFalse($this->service()->joinIfEligible(self::USER_ID, 0)->success);
        self::assertNoMembershipWritten();
    }
}
