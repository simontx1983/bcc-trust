<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Support\SolanaRowDecision as D;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which stored Solana validator takes which entry of the list, line by line. */
#[CoversClass(D::class)]
final class SolanaRowDecisionTest extends TestCase
{
    private const NOW = '2026-12-30 20:00:00';
    private const OLD = '2026-12-28 08:00:00';

    /** A history whose finished epoch 1128 stands at 700. */
    private const HISTORY = [[1127, 600, 500], [1128, 700, 600], [1129, 750, 700]];

    /** A history that is not the stored one. */
    private const OTHER_HISTORY = [[1129, 40, 0]];

    /** @return array<string, mixed> */
    private static function entry(string $node, string $vote, mixed $history = self::HISTORY, bool $named = true): array
    {
        return [
            'operator_address' => $node, 'chain_id' => 5, 'moniker' => 'Name of ' . $node, 'total_stake' => 10.0,
            'vote_account' => null, 'own_vote_account' => $vote, 'epoch_credits' => $history, 'name_published' => $named,
        ];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function row(int $id, string $node, ?string $vote, array $state = [], ?string $listed = self::OLD): array
    {
        $known = $vote !== null ? ['vote_account' => $vote, 'epoch' => 1128, 'credits' => 700] : [];

        return ['id' => $id, 'operator_address' => $node, 'vote_account' => $vote, 'last_indexed_at' => $listed,
            'state' => array_replace(D::EMPTY_STATE, $known, $state)];
    }

    /**
     * Filler: validators nothing happened to, so the list is a normal size.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function others(int $count): array
    {
        $entries = $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $entries[] = self::entry('fill' . $i, 'fillvote' . $i);
            $rows[]    = self::row(1000 + $i, 'fill' . $i, 'fillvote' . $i);
        }

        return [$entries, $rows];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     * @param list<int>                  $loose rows nothing hangs on
     * @param array<string, array<int, string>> $former who had an address before
     */
    private static function run_(array $entries, array $rows, bool $clean = true, bool $addNew = true, array $loose = [], int $others = 0, array $former = []): D
    {
        [$moreEntries, $moreRows] = self::others($others);
        $rows      = [...$rows, ...$moreRows];
        $protected = array_fill_keys(array_diff(array_column($rows, 'id'), $loose), true);

        return new D([...$entries, ...$moreEntries], $rows, $protected, $clean, $addNew, self::NOW, $former);
    }

    /** @return array<string, array<string, mixed>> stored address => what is written */
    private static function writes(D $d): array
    {
        return array_column($d->writes, null, 'operator_address');
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null, 3: string|null} */
    private static function case_(D $d, int $id): array
    {
        $s = $d->states[$id] ?? D::EMPTY_STATE;

        return [$s['case_kind'], $s['case_state'], $s['seen_identity'], $s['seen_vote']];
    }

    public function testAnUnchangedValidatorTakesItsOwnFigures(): void
    {
        $d = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V')]);

        self::assertSame(['I'], array_keys(self::writes($d)));
        self::assertSame('V', self::writes($d)['I']['vote_account']);
        self::assertArrayNotHasKey('accept_vote_account', self::writes($d)['I']);
        self::assertArrayNotHasKey('own_vote_account', self::writes($d)['I']);
        self::assertArrayNotHasKey('epoch_credits', self::writes($d)['I']);
        self::assertSame([], $d->states, 'nothing new to store: no write');
        self::assertSame([], $d->ask);
    }

    public function testANewFinishedEpochIsStored(): void
    {
        $d = self::run_([self::entry('I', 'V', [[1128, 700, 600], [1129, 750, 700], [1130, 760, 750]])], [self::row(1, 'I', 'V')]);

        self::assertSame([1129, 750], [$d->states[1]['epoch'], $d->states[1]['credits']]);
    }

    public function testTheFirstHistoryIsStoredWhenNothingIs(): void
    {
        $d = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V', D::EMPTY_STATE)]);

        self::assertSame(['V', 1128, 700], [$d->states[1]['vote_account'], $d->states[1]['epoch'], $d->states[1]['credits']]);
        self::assertSame(self::NOW, $d->states[1]['unclear_since']);
        self::assertArrayHasKey('I', self::writes($d), 'its figures go on as before');
    }

    /** The identity names a second account too: the stored one still decides. */
    public function testASecondAccountUnderTheIdentityChangesNothing(): void
    {
        $d = self::run_([self::entry('I', 'W', self::OTHER_HISTORY), self::entry('I', 'V')], [self::row(1, 'I', 'V')]);

        self::assertCount(1, $d->writes, 'and the second account is no new validator');
        self::assertSame('V', self::writes($d)['I']['vote_account']);
        self::assertSame([], $d->states);
    }

    public function testAChangedIdentityWaitsAndKeepsItsFiguresWithoutTheOtherName(): void
    {
        $d = self::run_([self::entry('N', 'V')], [self::row(1, 'I', 'V')]);

        self::assertSame(['I'], array_keys(self::writes($d)), 'under the stored address, and no second row');
        self::assertTrue(self::writes($d)['I']['keep_stored_name']);
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N', 'V'], self::case_($d, 1));
        self::assertSame([self::NOW, self::NOW], [$d->states[1]['case_since'], $d->states[1]['checked_at']]);
    }

    public function testAWaitingCaseKeepsItsFirstDay(): void
    {
        $open = ['case_kind' => D::NEW_IDENTITY, 'case_state' => D::WAITING, 'seen_identity' => 'N', 'seen_vote' => 'V', 'case_since' => self::OLD, 'checked_at' => self::OLD];
        $d    = self::run_([self::entry('N', 'V')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame([self::OLD, self::NOW], [$d->states[1]['case_since'], $d->states[1]['checked_at']]);

        $third = self::run_([self::entry('M', 'V')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame(['M', self::NOW], [$third->states[1]['seen_identity'], $third->states[1]['case_since']], 'another identity is another case');

        $back = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame([null, null, null, null], self::case_($back, 1), 'changed back: nothing left to do');
        self::assertArrayHasKey(1, $back->states);
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}> */
    public static function takenIdentities(): array
    {
        return [
            'another row has it'         => [[self::entry('N', 'V'), self::entry('N2', 'V2')], [self::row(1, 'I', 'V'), self::row(2, 'N', 'V2')]],
            'it names two in the list'   => [[self::entry('N', 'V'), self::entry('N', 'W')], [self::row(1, 'I', 'V')]],
            'two validators swapped'     => [[self::entry('N', 'V'), self::entry('I', 'V2')], [self::row(1, 'I', 'V'), self::row(2, 'N', 'V2')]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     */
    #[DataProvider('takenIdentities')]
    public function testAnIdentitySomebodyElseHasCanNotBeConfirmed(array $entries, array $rows): void
    {
        $d = self::run_($entries, $rows);

        self::assertSame([D::IDENTITY_TAKEN, D::WAITING, 'N', 'V'], self::case_($d, 1));
        self::assertSame('V', self::writes($d)['I']['vote_account'], 'its own figures go on');
        self::assertCount(count($rows), $d->writes, 'no new row');
    }

    /** @return array<string, array{0: string}> */
    public static function identities(): array
    {
        return ['under the same identity' => ['I'], 'under a new one' => ['N']];
    }

    #[DataProvider('identities')]
    public function testAnAccountMadeAgainAtTheSameAddressTakesNothingAndIsAskedAbout(string $node): void
    {
        $d = self::run_([self::entry($node, 'V', self::OTHER_HISTORY), self::entry('X', 'VX')], [self::row(1, 'I', 'V'), self::row(2, 'X', 'VX')]);

        self::assertSame(['X'], array_keys(self::writes($d)), 'no figures and no new row');
        self::assertSame([D::HISTORY, D::SUSPECTED, $node, 'V'], self::case_($d, 1));
        self::assertSame(1128, $d->states[1]['epoch'], 'what was stored stays');
        self::assertSame(['V', $node], [$d->ask[1]['vote'], $d->ask[1]['identity']]);
    }

    /** ⭐ The stored total ends a suspicion. A list that can't tell doesn't, and the services are asked. */
    public function testASuspicionEndsWhenTheStoredTotalIsBack(): void
    {
        $open = ['case_kind' => D::HISTORY, 'case_state' => D::SUSPECTED, 'seen_identity' => 'I', 'seen_vote' => 'V', 'case_since' => self::OLD, 'checked_at' => self::OLD];
        foreach ([[[1140, 900, 800]], null, self::OTHER_HISTORY] as $history) {
            $d = self::run_([self::entry('I', 'V', $history)], [self::row(1, 'I', 'V', $open)]);
            self::assertSame([], $d->writes);
            self::assertSame([], $d->states);
            self::assertTrue($d->ask[1]['suspected']);
        }

        $back = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame(['I'], array_keys(self::writes($back)));
        self::assertSame([null, null, null, null], self::case_($back, 1));
        self::assertSame([1128, 700], [$back->states[1]['epoch'], $back->states[1]['credits']]);
        self::assertSame([], $back->ask);

        $moved = self::run_([self::entry('N', 'V')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N', 'V'], self::case_($moved, 1), 'the changed identity still waits for staff');

        $gone = self::run_([self::entry('I', 'W')], [self::row(1, 'I', 'V', $open)]);
        self::assertSame([[], []], [$gone->writes, $gone->states]);
    }

    /** ⭐ What two services confirmed is not ended by a list; when it shows the stored total, both are asked again. */
    public function testAConfirmedOtherHistoryIsNotEndedByAList(): void
    {
        $row = self::row(1, 'I', 'V', ['case_kind' => D::HISTORY, 'case_state' => D::HELD, 'seen_identity' => 'I', 'seen_vote' => 'V', 'case_since' => self::OLD, 'checked_at' => self::OLD]);

        $back = self::run_([self::entry('I', 'V')], [$row]);
        self::assertSame([[], []], [$back->writes, $back->states]);
        self::assertFalse($back->ask[1]['suspected']);

        $late = self::run_([self::entry('I', 'V', [[1135, 900, 800], [1136, 950, 900]])], [$row]);
        self::assertSame([[], []], [$late->writes, $late->states], 'the stored epoch has left the list: still held');
        self::assertSame([1], array_keys($late->ask), 'but the services still have it');

        $still = self::run_([self::entry('I', 'V', self::OTHER_HISTORY)], [$row]);
        self::assertSame([[], [], []], [$still->writes, $still->states, $still->ask]);
    }

    public function testWhenTheStoredEpochHasLeftTheListTheAccountIsAsked(): void
    {
        $late = [[1135, 900, 800], [1136, 950, 900]];
        $d    = self::run_([self::entry('I', 'V', $late)], [self::row(1, 'I', 'V')]);
        self::assertArrayHasKey('I', self::writes($d), 'its figures go on');
        self::assertSame([1128, 700], [$d->states[1]['epoch'], $d->states[1]['credits']], 'no new starting value over an old one');
        self::assertFalse($d->ask[1]['suspected']);

        $moved = self::run_([self::entry('N', 'V', $late)], [self::row(1, 'I', 'V')]);
        self::assertSame([], $moved->writes, 'a changed identity without proof takes nothing');
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N', 'V'], self::case_($moved, 1));
        self::assertSame(1128, $moved->states[1]['epoch']);
        self::assertArrayHasKey(1, $moved->ask);
    }

    /** A question that stays open keeps its first day: staff see the old ones. */
    public function testAnOpenQuestionKeepsItsFirstDay(): void
    {
        $late = [[1135, 900, 800], [1136, 950, 900]];
        $d    = self::run_([self::entry('I', 'V', $late)], [self::row(1, 'I', 'V', ['unclear_since' => self::OLD])]);

        self::assertArrayHasKey(1, $d->ask);
        self::assertSame([], $d->states);
    }

    /** The list can still call an epoch running that is stored as finished: what is stored never goes back. */
    public function testAStoredEpochNeverGoesBack(): void
    {
        $d = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V', ['epoch' => 1129, 'credits' => 750])]);

        self::assertArrayHasKey('I', self::writes($d));
        self::assertSame([], $d->states);
    }

    /** What is stored for another vote account says nothing about this one. */
    public function testAStoredHistoryOfAnotherAccountIsNotCompared(): void
    {
        $d = self::run_([self::entry('I', 'V', [[1128, 90, 40], [1129, 95, 90]])], [self::row(1, 'I', 'V', ['vote_account' => 'Z'])]);

        self::assertArrayHasKey('I', self::writes($d));
        self::assertSame([null, null, null, null], self::case_($d, 1));
        self::assertSame(['V', 1128, 90], [$d->states[1]['vote_account'], $d->states[1]['epoch'], $d->states[1]['credits']]);
    }

    public function testAChangedIdentityWithNothingStoredWaitsAndStoresNothing(): void
    {
        $d = self::run_([self::entry('N', 'V')], [self::row(1, 'I', 'V', D::EMPTY_STATE)]);

        self::assertSame([], $d->writes);
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N', 'V'], self::case_($d, 1));
        self::assertNull($d->states[1]['epoch']);
        self::assertSame([], $d->ask, 'there is nothing to compare with');
    }

    public function testAValidatorThatLeftTheListIsLeftAlone(): void
    {
        $d = self::run_([self::entry('X', 'VX')], [self::row(1, 'I', 'V'), self::row(2, 'X', 'VX')]);

        self::assertSame(['X'], array_keys(self::writes($d)));
        self::assertSame([], $d->states);
    }

    /** @return array<string, array{0: string|null, 1: list<string>, 2: string, 3: string|null}> */
    public static function otherAccounts(): array
    {
        return [
            'the identity names one other'               => ['V', ['W'], D::OTHER_VOTE, 'W'],
            'the identity names several'                 => ['V', ['W', 'W2'], D::NAMES_MANY, null],
            'none was stored, the identity names one'    => [null, ['W'], D::NO_VOTE, 'W'],
            'none was stored, the identity names several' => [null, ['W', 'W2'], D::NAMES_MANY, null],
        ];
    }

    /** @param list<string> $named */
    #[DataProvider('otherAccounts')]
    public function testAnotherVoteAccountIsHeldAndTakesNothing(?string $stored, array $named, string $kind, ?string $seen): void
    {
        $d = self::run_(array_map(static fn (string $v): array => self::entry('I', $v), $named), [self::row(1, 'I', $stored)]);

        self::assertSame([], $d->writes, 'no figures, no second row');
        self::assertSame([$kind, D::HELD, 'I', $seen], self::case_($d, 1));
    }

    public function testARowNothingHangsOnTakesTheOneAccountItsIdentityNames(): void
    {
        foreach (['V', null] as $stored) {
            $d = self::run_([self::entry('I', 'W', self::HISTORY)], [self::row(1, 'I', $stored)], loose: [1]);
            self::assertSame(['W', true], [self::writes($d)['I']['vote_account'], self::writes($d)['I']['accept_vote_account']]);
            self::assertSame(['W', 1128, 700, null], [$d->states[1]['vote_account'], $d->states[1]['epoch'], $d->states[1]['credits'], $d->states[1]['case_kind']]);
        }

        $other = self::run_([self::entry('I', 'V', self::OTHER_HISTORY)], [self::row(1, 'I', 'V')], loose: [1]);
        self::assertArrayHasKey('I', self::writes($other));
        self::assertNull($other->states[1]['epoch'], 'the stored history belongs to the other one');

        $moved = self::run_([self::entry('N', 'V', self::OTHER_HISTORY)], [self::row(1, 'I', 'V')], loose: [1]);
        self::assertSame([], $moved->writes, 'another history and another identity: nothing is left that says it is the same');
        self::assertSame([D::HISTORY, D::SUSPECTED, 'N', 'V'], self::case_($moved, 1));

        $several = self::run_([self::entry('I', 'W'), self::entry('I', 'W2')], [self::row(1, 'I', 'V')], loose: [1]);
        self::assertSame([[], []], [$several->writes, $several->states]);

        $taken = self::run_([self::entry('I', 'W')], [self::row(1, 'I', 'V'), self::row(2, 'Z', 'W')], loose: [1]);
        self::assertSame(['Z'], array_keys(self::writes($taken)), 'an account another row has is never taken');
    }

    public function testAHoldEndsOnlyWhenTheStoredAccountIsBackAndProven(): void
    {
        $open = ['case_kind' => D::OTHER_VOTE, 'case_state' => D::HELD, 'seen_identity' => 'I', 'seen_vote' => 'W', 'case_since' => self::OLD, 'checked_at' => self::OLD];
        $row  = self::row(1, 'I', 'V', $open);

        $back = self::run_([self::entry('I', 'V')], [$row]);
        self::assertSame([null, null, null, null], self::case_($back, 1));
        self::assertArrayHasKey('I', self::writes($back));

        $unproven = self::run_([self::entry('I', 'V', null)], [$row]);
        self::assertSame([[], []], [$unproven->writes, $unproven->states]);
        self::assertSame(['V', 'I', false], [$unproven->ask[1]['vote'], $unproven->ask[1]['identity'], $unproven->ask[1]['suspected']], 'the services still have older epochs');

        $never = self::run_([self::entry('I', 'V')], [self::row(1, 'I', 'V', ['vote_account' => null, 'epoch' => null, 'credits' => null] + $open)]);
        self::assertSame([[], [], []], [$never->writes, $never->states, $never->ask], 'with nothing stored there is nothing to ask');

        $gone = self::run_([self::entry('X', 'VX')], [$row]);
        self::assertSame([], $gone->states, 'the identity naming nothing any more ends nothing');

        $still = self::run_([self::entry('I', 'W')], [$row]);
        self::assertSame(self::OLD, $still->states[1]['case_since'], 'and the day it began stays');
    }

    public function testOfTwoRowsWithOneAccountTheListedOneIsUpdated(): void
    {
        $d = self::run_([self::entry('N', 'V')], [self::row(1, 'I', 'V'), self::row(2, 'N', 'V')]);
        self::assertSame(['N'], array_keys(self::writes($d)));
        self::assertSame([], $d->states);

        $third = self::run_([self::entry('M', 'V')], [self::row(1, 'I', 'V', [], '2026-12-01 00:00:00'), self::row(2, 'N', 'V')]);
        self::assertSame(['N'], array_keys(self::writes($third)), 'neither is listed: the one listed last');
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'M', 'V'], self::case_($third, 2));
        self::assertArrayNotHasKey(1, $third->states);
    }

    public function testOnlyAFreeValidatorIsAdded(): void
    {
        $rows = [self::row(1, 'I', 'V')];
        $new  = self::entry('X', 'VX');
        $list = [self::entry('I', 'V'), $new, self::entry('T', 'T1'), self::entry('T', 'T2'), self::entry('U', '')];

        self::assertSame(['I', 'X'], array_keys(self::writes(self::run_($list, $rows))));
        self::assertSame(['I'], array_keys(self::writes(self::run_($list, $rows, addNew: false))));
        self::assertSame(['I', 'X'], array_keys(self::writes(self::run_($list, $rows, clean: false))), 'a list without a baseline may still add');
    }

    /** ⭐ A new entry under an address another validator had before is held back; the stored one is not touched by it. */
    public function testANewEntryUnderAFormerAddressIsHeldBack(): void
    {
        $rows   = [self::row(1, 'I', 'V')];
        $former = ['J' => [1 => 'Name'], 'I' => [2 => 'Other'], 'T' => [1 => 'Name']];
        $list   = [self::entry('I', 'V'), self::entry('J', 'VJ'), self::entry('X', 'VX'), self::entry('T', 'T1'), self::entry('T', 'T2')];

        foreach ([true, false] as $clean) {
            $d = self::run_($list, $rows, clean: $clean, former: $former);
            self::assertSame(['I', 'X'], array_keys(self::writes($d)));
            self::assertSame([['J', 'VJ']], array_map(static fn (array $e): array => [$e['operator_address'], $e['own_vote_account']], $d->heldBack));
        }
        self::assertSame([], self::run_($list, $rows, addNew: false, former: $former)->heldBack);
        self::assertSame([], self::run_($list, $rows)->heldBack);

        $back = self::run_([self::entry('J', 'V')], $rows, former: $former);
        self::assertSame([[], [D::NEW_IDENTITY, D::WAITING, 'J', 'V']], [$back->heldBack, self::case_($back, 1)], 'its own vote account under it is its own case');
    }

    public function testAnUncleanListOnlyRefreshesUnchangedRows(): void
    {
        $held = ['case_kind' => D::OTHER_VOTE, 'case_state' => D::HELD];
        $d    = self::run_([
            self::entry('A', 'VA'), self::entry('N', 'VB'), self::entry('C', 'VC', self::OTHER_HISTORY), self::entry('D', 'W'), self::entry('E', 'VE'),
        ], [
            self::row(1, 'A', 'VA'), self::row(2, 'B', 'VB'), self::row(3, 'C', 'VC'), self::row(4, 'D', 'VD'), self::row(5, 'E', 'VE', $held),
        ], clean: false, addNew: false);

        self::assertSame(['A'], array_keys(self::writes($d)));
        self::assertSame([[], [], false], [$d->states, $d->ask, $d->brake]);
    }

    /** @return array<string, array{0: int, 1: int, 2: bool}> stopped, other validators, brake */
    public static function brakes(): array
    {
        return [
            'nine are not enough'           => [9, 0, false],
            'ten of ten'                    => [10, 0, true],
            'ten of a hundred is one in ten' => [10, 90, false],
            'ten of ninety-nine is more'    => [10, 89, true],
        ];
    }

    #[DataProvider('brakes')]
    public function testTheBrake(int $stopped, int $others, bool $brake): void
    {
        $entries = $rows = [];
        for ($i = 1; $i <= $stopped; $i++) {
            $broken    = $i > 1; // one other account among them
            $entries[] = $broken ? self::entry('I' . $i, 'V' . $i, []) : self::entry('I1', 'W1');
            $rows[]    = self::row($i, 'I' . $i, 'V' . $i);
        }
        $d = self::run_($entries, $rows, others: $others);

        self::assertSame($brake, $d->brake);
        self::assertCount($others, $d->writes, 'they take nothing either way');
        self::assertSame([D::HISTORY, D::SUSPECTED, 'I2', 'V2'], self::case_($d, 2), 'suspicions are always kept');
        self::assertSame($brake ? [null, null, null, null] : [D::OTHER_VOTE, D::HELD, 'I1', 'W1'], self::case_($d, 1), 'no case is opened under the brake');
        self::assertCount($brake ? 0 : $stopped - 1, $d->ask);
    }

    /** Under the brake nothing new begins: no case and no validator. What was open goes on. */
    public function testUnderTheBrakeNothingNewBegins(): void
    {
        $open    = ['case_kind' => D::NEW_IDENTITY, 'case_state' => D::WAITING, 'seen_identity' => 'N2', 'seen_vote' => 'V2', 'case_since' => self::OLD, 'checked_at' => self::OLD];
        $entries = [self::entry('N1', 'V1', [[1127, 600, 500], [1128, 700, 600], [1129, 750, 700], [1130, 760, 750]]), self::entry('N2', 'V2'), self::entry('M3', 'V3'), self::entry('N4', 'V4'), self::entry('N5', 'V5'), self::entry('X', 'VX')];
        $rows    = [self::row(1, 'I1', 'V1', ['epoch' => 1127, 'credits' => 600]), self::row(2, 'I2', 'V2', $open), self::row(3, 'I3', 'V3', ['seen_identity' => 'N3', 'seen_vote' => 'V3'] + $open),
            self::row(4, 'I4', 'V4', ['case_kind' => D::IDENTITY_TAKEN, 'seen_identity' => 'N4', 'seen_vote' => 'V4'] + $open), self::row(5, 'I5', 'V5', ['seen_identity' => 'N5', 'seen_vote' => 'W5'] + $open)];
        for ($i = 10; $i < 30; $i++) {
            $entries[] = self::entry('I' . $i, 'V' . $i, []);
            $rows[]    = self::row($i, 'I' . $i, 'V' . $i);
        }

        $d = self::run_($entries, $rows);
        self::assertTrue($d->brake);
        self::assertSame(['I1', 'I2', 'I3', 'I4', 'I5'], array_keys(self::writes($d)), 'their figures go on, and X is not added');
        self::assertTrue(self::writes($d)['I1']['keep_stored_name']);
        self::assertSame([null, null, null, null], self::case_($d, 1), 'no new case');
        self::assertSame([1128, 700], [$d->states[1]['epoch'], $d->states[1]['credits']], 'its history is stored all the same');
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N2', 'V2'], self::case_($d, 2), 'an open case goes on');
        self::assertSame([self::OLD, self::NOW], [$d->states[2]['case_since'], $d->states[2]['checked_at']]);
        self::assertSame([], array_intersect([3, 4, 5], array_keys($d->states)), 'another identity, kind or vote account is another case: not now');

        $calm = self::run_($entries, $rows, others: 300);
        self::assertFalse($calm->brake);
        self::assertArrayHasKey('X', self::writes($calm));
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N1', 'V1'], self::case_($calm, 1));
        self::assertSame([1128, 700], [$calm->states[1]['epoch'], $calm->states[1]['credits']]);
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'M3', 'V3'], self::case_($calm, 3));
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N4', 'V4'], self::case_($calm, 4));
        self::assertSame([D::NEW_IDENTITY, D::WAITING, 'N5', 'V5'], self::case_($calm, 5));
        self::assertSame(self::NOW, $calm->states[3]['case_since']);
    }

    /** ⭐ The brake follows the list: on while it is wrong, off with the first good one, and nobody is left behind. */
    public function testTheBrakeIsOffWithTheFirstGoodList(): void
    {
        $rows   = self::others(90)[1];
        $list   = static function (int $wrong, mixed $history): array {
            $entries = self::others(90)[0];
            for ($i = 0; $i < $wrong; $i++) {
                $entries[$i]['epoch_credits'] = $history;
            }

            return $entries;
        };
        $after = static function (D $d) use (&$rows): void {
            foreach ($rows as $i => $row) {
                $rows[$i]['state'] = $d->states[$row['id']] ?? $row['state'];
            }
        };

        foreach ([1, 2] as $run) {
            $wrong = self::run_($list(20, []), $rows);
            self::assertSame([true, 70, 0], [$wrong->brake, count($wrong->writes), count($wrong->ask)], 'run ' . $run);
            $after($wrong);
        }

        $late = self::run_($list(20, [[1140, 900, 800]]), $rows);
        self::assertSame([false, 70, 20], [$late->brake, count($late->writes), count($late->ask)], 'a list that can not tell does not brake, and the services are asked');

        $good = self::run_($list(0, null), $rows);
        self::assertSame([false, 90, 0], [$good->brake, count($good->writes), count($good->ask)]);
        $after($good);
        self::assertSame([], array_filter($rows, static fn (array $r): bool => $r['state']['case_state'] !== null));
    }

    /** ⭐ A missing vote account is missing here, not in the list: the cases open and don't brake. */
    public function testRowsWithoutAStoredVoteAccountDoNotBrake(): void
    {
        $entries = $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $entries[] = self::entry('I' . $i, 'V' . $i);
            $rows[]    = self::row($i, 'I' . $i, null);
        }
        $d = self::run_($entries, $rows, others: 20);

        self::assertFalse($d->brake);
        self::assertSame([D::NO_VOTE, D::HELD, 'I20', 'V20'], self::case_($d, 20));
        self::assertCount(20, $d->writes);
    }

    /** A missing field is counted; an empty history can be read. */
    public function testUnreadableHistoriesAreCounted(): void
    {
        $d = self::run_([self::entry('A', 'VA', null), self::entry('B', 'VB', 'x'), self::entry('C', 'VC', []), self::entry('D', 'VD'), self::entry('E', 'VE')], []);

        self::assertSame(2, $d->unreadable);
    }

    public function testSuspicionsAreAskedFirstThenTheLongestWaiting(): void
    {
        $late = [[1135, 900, 800]];
        $d    = self::run_([
            self::entry('A', 'VA', $late), self::entry('B', 'VB', $late), self::entry('C', 'VC', self::OTHER_HISTORY),
        ], [
            self::row(1, 'A', 'VA', ['checked_at' => self::OLD]), self::row(2, 'B', 'VB'), self::row(3, 'C', 'VC'),
        ]);

        self::assertSame([3, 2, 1], array_keys($d->ask));
    }

    public function testAKeptNameStaysUntilTheNewIdentityPublishesOne(): void
    {
        $row = self::row(1, 'I', 'V', ['keep_name' => true]);

        self::assertTrue(self::writes(self::run_([self::entry('I', 'V', named: false)], [$row]))['I']['keep_stored_name']);
        self::assertArrayNotHasKey('keep_stored_name', self::writes(self::run_([self::entry('I', 'V')], [$row]))['I']);
        self::assertArrayNotHasKey('keep_stored_name', self::writes(self::run_([self::entry('I', 'V', named: false)], [self::row(1, 'I', 'V')]))['I']);
    }

    /** One entry far ahead can't make the running epoch look finished. */
    public function testTheRunningEpochIsTheOneMostAccountsAreIn(): void
    {
        $d = self::run_([self::entry('X', 'VX', [[9000, 5, 4]]), self::entry('I', 'V')], [self::row(1, 'I', 'V', D::EMPTY_STATE)], others: 3);

        self::assertSame(1129, $d->newestEpoch);
        self::assertSame(1128, $d->states[1]['epoch']);
    }
}
