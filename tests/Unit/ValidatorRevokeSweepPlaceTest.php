<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\DelegationEligibilityService;
use BCC\Trust\Onchain\Services\ValidatorGroupRevokeService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The delegator check keeps its place, and ends by itself.
 *
 * It saved its place only at the end of a round. A round that was stopped
 * from outside started again at the same members, so the later ones were
 * never checked. Now the place is saved with every member, and no new member
 * is started after RUN_SECONDS.
 *
 * ⚠ The place is an OFFSET into a list that gets shorter with every removal.
 * It may only move past members who are still there, or it skips one for
 * each member removed. "Stopped" is shown here by taking the saved place and
 * the member list as they were during one member's check.
 */
#[CoversClass(ValidatorGroupRevokeService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorRevokeSweepPlaceTest extends TestCase
{
    private const GROUP  = 3300;
    private const OTHER  = 3301;
    private const OPTION = 'bcc_validator_group_revoke_cursor';

    private float $now = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-revoke-sweep-stubs.php';
        $GLOBALS['__bcc_vsweep'] = [
            'groups'   => [],
            'leaves'   => [],
            'unknown'  => [],
            'no_wallet' => [],
            'audit'    => [],
            'refused'  => [],
            'checked'  => [],
            'on_check' => null,
            'guard'    => [],
            'options'  => [],
            'filters'  => [],
        ];
    }

    /** @param list<int> $members */
    private static function group(int $groupId, array $members): void
    {
        $GLOBALS['__bcc_vsweep']['groups'][$groupId] = array_merge(
            [[1, 'member_owner']],
            array_map(static fn (int $user): array => [$user, 'member'], $members)
        );
    }

    /** @return list<int> who is in the community now, the owner first */
    private static function members(int $groupId): array
    {
        return array_column($GLOBALS['__bcc_vsweep']['groups'][$groupId], 0);
    }

    /** @return array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, stopped_early: bool, skipped_overlap: bool, skipped_cut_off: int, held_no_wallet: int, wallet_counts_failed: int} */
    private function sweep(): array
    {
        $GLOBALS['__bcc_vsweep']['checked'] = [];

        return (new ValidatorGroupRevokeService(
            new DelegationEligibilityService(),
            static function (): void {},
            fn (): float => $this->now
        ))->sweep();
    }

    /** One round that is stopped from outside while $member is being checked. */
    private function stopWhileChecking(int $member): void
    {
        $seen = null;
        $GLOBALS['__bcc_vsweep']['on_check'] = static function (int $user) use ($member, &$seen): void {
            if ($user === $member && $seen === null) {
                $seen = array_intersect_key($GLOBALS['__bcc_vsweep'], array_flip(['groups', 'options', 'guard', 'audit']));
            }
        };
        $this->sweep();
        self::assertNotNull($seen, 'precondition: the member was reached');

        $GLOBALS['__bcc_vsweep']['on_check'] = null;
        $GLOBALS['__bcc_vsweep'] = array_replace($GLOBALS['__bcc_vsweep'], $seen);
    }

    public function testARoundThatWasStoppedGoesOnAfterTheLastMemberItStarted(): void
    {
        self::group(self::GROUP, [11, 12, 13, 14, 15]);

        $this->stopWhileChecking(13);
        $this->sweep();

        // 13 itself waits for the next pass. Starting with it again would let
        // one member who always ends the round keep everyone behind them out.
        self::assertSame([14, 15], array_slice($GLOBALS['__bcc_vsweep']['checked'], 0, 2));

        $this->sweep();
        self::assertContains(13, $GLOBALS['__bcc_vsweep']['checked'], 'and the next pass has them');
    }

    /**
     * @param list<int> $leaves
     * @param list<int> $next who is left to check, in order
     */
    #[DataProvider('removals')]
    public function testRemovalsBeforeTheSavedPlaceSkipNobody(array $leaves, int $stoppedAt, array $next): void
    {
        self::group(self::GROUP, [11, 12, 13, 14, 15, 16]);
        $GLOBALS['__bcc_vsweep']['leaves'] = $leaves;

        $this->stopWhileChecking($stoppedAt);
        $this->sweep();

        self::assertSame($next, array_slice($GLOBALS['__bcc_vsweep']['checked'], 0, count($next)));
        self::assertSame([], array_intersect(array_diff($leaves, [$stoppedAt]), self::members(self::GROUP)));
    }

    /** @return array<string, array{list<int>, int, list<int>}> */
    public static function removals(): array
    {
        return [
            'one before'            => [[11], 14, [15, 16]],
            'several before'        => [[11, 12, 13], 14, [15, 16]],
            'before and after'      => [[12, 15], 14, [15, 16]],
            'only after'            => [[15, 16], 13, [14, 15, 16]],
            'the one just before'   => [[13], 14, [15, 16]],
        ];
    }

    public function testTheSavedPlaceCountsOnlyMembersWhoAreStillThere(): void
    {
        self::group(self::GROUP, [11, 12, 13, 14]);
        self::group(self::OTHER, [21]);
        $GLOBALS['__bcc_vsweep']['leaves']  = [11, 13];
        $GLOBALS['__bcc_vsweep']['unknown'] = [12];
        $GLOBALS['__bcc_vsweep']['refused'] = [13];

        $places = [];
        $GLOBALS['__bcc_vsweep']['on_check'] = static function (int $user) use (&$places): void {
            $places[$user] = $GLOBALS['__bcc_vsweep']['options'][self::OPTION];
        };
        $this->sweep();

        self::assertSame([
            11 => ['group_id' => self::GROUP, 'offset' => 2, 'checking' => 11],
            // 11 is gone, so 12 took their place in the list.
            12 => ['group_id' => self::GROUP, 'offset' => 2, 'checking' => 12],
            13 => ['group_id' => self::GROUP, 'offset' => 3, 'checking' => 13],
            // 13 was refused and is still there.
            14 => ['group_id' => self::GROUP, 'offset' => 4, 'checking' => 14],
            21 => ['group_id' => self::OTHER, 'offset' => 2, 'checking' => 21],
        ], $places);
        self::assertSame([1, 12, 13, 14], self::members(self::GROUP));
    }

    public function testNoNewMemberIsStartedOnceTheTimeIsUpAndTheNextRoundGoesOn(): void
    {
        self::group(self::GROUP, [11, 12, 13, 14, 15]);
        self::group(self::OTHER, [21]);
        $GLOBALS['__bcc_vsweep']['leaves']   = [11, 14];
        $GLOBALS['__bcc_vsweep']['on_check'] = function (): void {
            $this->now += 8.0; // a slow provider
        };

        $first = $this->sweep();
        self::assertSame([11, 12, 13], $GLOBALS['__bcc_vsweep']['checked'], '0, 8 and 16 seconds in');
        self::assertSame(3, $first['checked']);
        self::assertSame(1, $first['groups_touched']);
        self::assertTrue($first['stopped_early']);

        self::assertFalse($this->sweep()['stopped_early'], '14 and 15, then 21 after 16 seconds: all done');
        self::assertSame([14, 15, 21], $GLOBALS['__bcc_vsweep']['checked']);
        self::assertSame([1, 12, 13, 15], self::members(self::GROUP));
    }

    public function testOneMemberSlowerThanTheWholeRoundIsStillCheckedToTheEnd(): void
    {
        self::group(self::GROUP, [11, 12]);
        $GLOBALS['__bcc_vsweep']['leaves']   = [11];
        $GLOBALS['__bcc_vsweep']['on_check'] = function (): void {
            $this->now += 300.0;
        };

        $stats = $this->sweep();

        self::assertSame([11], $GLOBALS['__bcc_vsweep']['checked']);
        self::assertSame(1, $stats['revoked'], 'the limit is about starting, not about stopping');

        $this->sweep();
        self::assertSame([12], $GLOBALS['__bcc_vsweep']['checked']);
    }

    /** The time also ends a walk over communities that have nobody to check. */
    public function testATimeThatIsUpBetweenCommunitiesKeepsThePlaceToo(): void
    {
        self::group(self::GROUP, [11]);
        self::group(self::OTHER, [21]);
        $GLOBALS['__bcc_vsweep']['on_check'] = function (): void {
            $this->now += 20.0;
        };

        self::assertTrue($this->sweep()['stopped_early']);
        self::assertSame(['group_id' => self::OTHER, 'offset' => 0], $GLOBALS['__bcc_vsweep']['options'][self::OPTION]);

        $this->sweep();
        self::assertSame([21], $GLOBALS['__bcc_vsweep']['checked']);
    }

    public function testEveryRemovalCarriesTheMarkThatItIsOurs(): void
    {
        self::group(self::GROUP, [11, 12]);
        $GLOBALS['__bcc_vsweep']['leaves'] = [11, 12];

        self::assertSame(2, $this->sweep()['revoked']);
        self::assertSame([true, true], $GLOBALS['__bcc_vsweep']['guard'], 'without it they could never come back');
        self::assertSame([1], self::members(self::GROUP), 'the owner stays');
    }

    /** PeepSo's leave() would also say yes, and a banned member must stay banned. */
    public function testWhoIsBannedWhileTheyAreCheckedIsNotRemoved(): void
    {
        self::group(self::GROUP, [11, 12]);
        $GLOBALS['__bcc_vsweep']['leaves']   = [11, 12];
        $GLOBALS['__bcc_vsweep']['on_check'] = static function (int $user): void {
            if ($user === 11) {
                $GLOBALS['__bcc_vsweep']['groups'][self::GROUP][1][1] = 'banned';
            }
        };

        self::assertSame(1, $this->sweep()['revoked']);
        self::assertSame([1, 11], self::members(self::GROUP));
        self::assertSame([['validator_group_revoked', 12, 'reverification_ineligible']], $GLOBALS['__bcc_vsweep']['audit']);
    }

    // ── a tick cut off at the same place again ─────────────────────────

    /** Sweeps until one starts at the top of the first community again. */
    private function finishRotation(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->sweep();
            if ($this->place() === ['group_id' => self::GROUP, 'offset' => 0]) {
                return;
            }
        }
        self::fail('the rotation never came to its end');
    }

    /** @return array{group_id: int, offset: int} */
    private function place(): array
    {
        return array_diff_key($GLOBALS['__bcc_vsweep']['options'][self::OPTION], ['checking' => 0, 'cut_off' => 0]);
    }

    /** @return array<string, int> */
    private function remembered(): array
    {
        return $GLOBALS['__bcc_vsweep']['options'][self::OPTION]['cut_off'] ?? [];
    }

    #[DataProvider('positions')]
    public function testCutOffTwiceTheyArePassedOverOnceAndThenTriedAgain(int $member): void
    {
        self::group(self::GROUP, [11, 12, 13, 14, 15]);
        // Would be removed by a check that comes to its end: being passed over must not be one.
        $GLOBALS['__bcc_vsweep']['leaves'] = [$member];

        $this->stopWhileChecking($member);
        $this->finishRotation();
        self::assertSame([self::GROUP . ':' . $member => 1], $this->remembered());

        $this->stopWhileChecking($member); // once is no reason to pass them over
        $this->finishRotation();
        self::assertSame([self::GROUP . ':' . $member => 2], $this->remembered());

        $stats = $this->sweep();
        self::assertSame(array_values(array_diff([11, 12, 13, 14, 15], [$member])), $GLOBALS['__bcc_vsweep']['checked']);
        self::assertSame([1, 4, 0], [$stats['skipped_cut_off'], $stats['checked'], $stats['revoked']]);
        self::assertSame([1, 11, 12, 13, 14, 15], self::members(self::GROUP), 'they stay a member');
        self::assertSame([[], []], [$GLOBALS['__bcc_vsweep']['guard'], $GLOBALS['__bcc_vsweep']['audit']]);

        // A rotation later the check comes to its end, and only that removes them.
        $stats = $this->sweep();
        self::assertSame([0, 5, 1], [$stats['skipped_cut_off'], $stats['checked'], $stats['revoked']]);
        self::assertSame([], $this->remembered());
    }

    /** @return array<string, array{int}> */
    public static function positions(): array
    {
        return ['the first' => [11], 'in the middle' => [13], 'the last' => [15]];
    }

    /** The same place is checked again every other rotation. */
    public function testPassedOverOnceTheNextCutOffPassesThemOverAgain(): void
    {
        self::group(self::GROUP, [11, 12, 13]);
        foreach ([1, 2] as $_) {
            $this->stopWhileChecking(12);
            $this->finishRotation();
        }
        foreach ([1, 2] as $_) {
            self::assertSame(1, $this->sweep()['skipped_cut_off']);
            $this->stopWhileChecking(12);
            $this->finishRotation();
        }
    }

    /** They are still in the list, so the place moves past them like past anybody who stays. */
    public function testARoundStoppedBehindAPassedOverMemberSkipsAndRepeatsNobody(): void
    {
        self::group(self::GROUP, [11, 12, 13, 14, 15]);
        foreach ([1, 2] as $_) {
            $this->stopWhileChecking(12);
            $this->finishRotation();
        }
        $GLOBALS['__bcc_vsweep']['leaves'] = [11];

        $this->stopWhileChecking(13);
        $this->sweep();

        self::assertSame([14, 15], $GLOBALS['__bcc_vsweep']['checked']);
    }

    public function testACheckThatCameToItsEndIsNoLongerCounted(): void
    {
        self::group(self::GROUP, [11, 12, 13]);
        $GLOBALS['__bcc_vsweep']['unknown'] = [12]; // no answer is an end too

        $this->stopWhileChecking(12);
        $this->finishRotation();
        $this->finishRotation();
        self::assertSame([], $this->remembered());

        $this->stopWhileChecking(12);
        $this->finishRotation();
        self::assertSame(0, $this->sweep()['skipped_cut_off'], 'twice, but not in a row');
    }

    public function testARoundThatEndsByItselfRemembersNobody(): void
    {
        self::group(self::GROUP, [11, 12, 13]);

        $this->sweep();
        self::assertSame(['group_id' => self::GROUP, 'offset' => 0], $GLOBALS['__bcc_vsweep']['options'][self::OPTION]);

        $GLOBALS['__bcc_vsweep']['on_check'] = function (): void {
            $this->now += 20.0;
        };
        self::assertTrue($this->sweep()['stopped_early']);
        self::assertSame(['group_id' => self::GROUP, 'offset' => 2], $GLOBALS['__bcc_vsweep']['options'][self::OPTION]);
    }

    /** The other way a tick ends by itself: its member budget is used up. */
    public function testATickThatUsedUpItsMemberBudgetRemembersNobody(): void
    {
        self::group(self::GROUP, [11, 12, 13]);
        $GLOBALS['__bcc_vsweep']['filters']['bcc_validator_group_revoke_batch_size'] = 2;

        $this->sweep();

        self::assertSame([11, 12], $GLOBALS['__bcc_vsweep']['checked']);
        self::assertSame(['group_id' => self::GROUP, 'offset' => 3], $GLOBALS['__bcc_vsweep']['options'][self::OPTION]);
    }

    public function testNobodyIsRememberedWhoLeftOrWhoseCommunityIsGone(): void
    {
        self::group(self::GROUP, [11, 12]);
        self::group(self::OTHER, [21, 22]);
        $this->stopWhileChecking(11);
        $this->stopWhileChecking(21);
        $this->sweep();
        self::assertSame([self::OTHER . ':21' => 1], $this->remembered(), 'precondition; 11 came to an end meanwhile');

        $GLOBALS['__bcc_vsweep']['no_gate'] = [self::OTHER];
        $this->sweep();
        self::assertSame([], $this->remembered());

        $GLOBALS['__bcc_vsweep']['no_gate'] = [];
        $this->stopWhileChecking(12);
        self::group(self::GROUP, [11]); // 12 left
        $this->sweep();
        self::assertSame([], $this->remembered());
    }

    public function testOnlyTheNewestTwentyAreRemembered(): void
    {
        self::group(self::GROUP, range(11, 40));
        $old = [];
        foreach (range(11, 30) as $user) {
            $old[self::GROUP . ':' . $user] = 1;
        }
        $GLOBALS['__bcc_vsweep']['options'][self::OPTION] = ['group_id' => self::GROUP, 'offset' => 25, 'checking' => 34, 'cut_off' => $old];
        $GLOBALS['__bcc_vsweep']['filters']['bcc_validator_group_revoke_batch_size'] = 1;

        $this->sweep();

        self::assertCount(20, $this->remembered());
        self::assertArrayNotHasKey(self::GROUP . ':11', $this->remembered());
        self::assertArrayHasKey(self::GROUP . ':34', $this->remembered());
    }

    // ── many at once without a wallet ({@see MissingWalletStop}) ────────

    public function testManyMembersAtOnceWithoutAWalletStayAndEveryOtherReasonGoesOn(): void
    {
        self::group(self::GROUP, range(11, 30));
        $GLOBALS['__bcc_vsweep']['no_wallet'] = [11, 12, 13, 14, 15, 16];
        $GLOBALS['__bcc_vsweep']['leaves']    = [20];

        $stats = $this->sweep();

        self::assertSame(array_merge([1], array_values(array_diff(range(11, 30), [20]))), self::members(self::GROUP));
        self::assertSame([1, 6, 0], [$stats['revoked'], $stats['held_no_wallet'], $stats['wallet_counts_failed']]);
        self::assertSame([['validator_group_revoked', 20, 'reverification_ineligible']], $GLOBALS['__bcc_vsweep']['audit']);
        self::assertSame(
            [self::GROUP],
            array_keys($GLOBALS['__bcc_vsweep']['options']['bcc_trust_missing_wallet_stop_delegators']['stopped']),
            'this check keeps its own list: the two run under different locks'
        );

        // Two have a wallet again: four are too few to tell, so they go, and the community is off the list.
        $GLOBALS['__bcc_vsweep']['no_wallet'] = [11, 12, 13, 14];
        self::assertSame(4, $this->sweep()['revoked']);
        self::assertSame('no_wallet_on_chain', $GLOBALS['__bcc_vsweep']['audit'][1][2]);
        self::assertSame([], $GLOBALS['__bcc_vsweep']['options']['bcc_trust_missing_wallet_stop_delegators']['stopped']);
    }

    public function testACommunityWhereEverybodyHasAWalletAgainLeavesTheList(): void
    {
        self::group(self::GROUP, range(11, 30));
        $GLOBALS['__bcc_vsweep']['no_wallet'] = [11, 12, 13, 14, 15, 16];
        $this->sweep();
        $GLOBALS['__bcc_vsweep']['no_wallet'] = [];

        $this->sweep(); // meets nobody without one, so nobody asks

        self::assertSame([], $GLOBALS['__bcc_vsweep']['options']['bcc_trust_missing_wallet_stop_delegators']['stopped']);
    }
}
