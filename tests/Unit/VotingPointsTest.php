<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Support\VotingPointsSettings;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Stubs\StoredPointsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What counts as a point earned on BCC, how many are needed, and what a
 * failed read does. The project owner's rule: 3 points, wallet points and
 * points added by staff don't count, recovery points count only up to 0.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VotingPointsTest extends TestCase
{
    private const MEMBER = 41;

    private StoredPointsRepository $scores;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/voting-points-stubs.php';
        $this->scores = new StoredPointsRepository();
    }

    private static function setOption(mixed $value): void
    {
        $GLOBALS['__voting_points_options'][VotingPointsSettings::OPTION] = $value;
    }

    /** @return array<string, array{array<string, float>, float, float, bool}> parts, exact points, shown points, enough */
    public static function storedParts(): array
    {
        return [
            // Every score row in the double also carries 20 wallet points.
            'wallet points alone'                  => [[], 0.0, 0.0, false],
            'a raise by staff alone'               => [['penalty_adjustment' => 25.0], 0.0, 0.0, false],
            'recovery points alone'                => [['contribution_bonus' => 12.0], 0.0, 0.0, false],
            'reviews, 5 x 0.6'                     => [['positive_score' => 5.0], 3.0, 3.0, true],
            'bad reviews take away'                => [['positive_score' => 6.0, 'negative_score' => 2.0], 2.4, 2.4, false],
            'exactly 3 from vouches'               => [['attestation_bonus' => 3.0], 3.0, 3.0, true],
            '2.96 is not 3, and not shown as 3'    => [['attestation_bonus' => 2.96], 2.96, 2.9, false],
            'a penalty takes away'                 => [['attestation_bonus' => 7.0, 'penalty_adjustment' => -5.0], 2.0, 2.0, false],
            'a penalty that leaves enough'         => [['attestation_bonus' => 8.0, 'penalty_adjustment' => -5.0], 3.0, 3.0, true],
            'recovery never lifts above 0'         => [['penalty_adjustment' => -6.0, 'contribution_bonus' => 12.0], 0.0, 0.0, false],
            'recovery lifts towards 0'             => [['penalty_adjustment' => -6.0, 'contribution_bonus' => 4.0], -2.0, -2.0, false],
            'recovery adds nothing to 2 points'    => [['attestation_bonus' => 2.0, 'contribution_bonus' => 12.0], 2.0, 2.0, false],
            'a float sum that is 3 counts as 3'    => [['positive_score' => 1.5, 'attestation_bonus' => 2.1], 3.0, 3.0, true],
            // This sum is 2.9999999999999996 as a float.
            'a float sum just under 3 counts as 3' => [['negative_score' => 1.0, 'attestation_bonus' => 4.1, 'penalty_adjustment' => -0.5], 3.0, 3.0, true],
        ];
    }

    /** @param array<string, float> $parts */
    #[DataProvider('storedParts')]
    public function testWhatCounts(array $parts, float $exact, float $shown, bool $enough): void
    {
        $this->scores->parts[self::MEMBER] = $parts;

        $one = $this->scores->points()->forMember(self::MEMBER);
        self::assertEqualsWithDelta($exact, $one->points, 1e-9);
        self::assertSame($enough, $one->enough);
        self::assertSame(['points' => $shown, 'minimum' => 3.0, 'vouch_min_days' => 7], $one->toArray());

        self::assertEquals($one, $this->scores->points()->forMembers([self::MEMBER])[self::MEMBER], 'both reads, one rule');
    }

    public function testAMemberWithoutAScoreRowHasNoPoints(): void
    {
        $this->scores->parts[42] = ['attestation_bonus' => 4.0];

        self::assertSame(0.0, $this->scores->points()->forMember(self::MEMBER)->points);
        $both = $this->scores->points()->forMembers([self::MEMBER, 42]);
        self::assertSame([self::MEMBER, 42], array_keys($both));
        self::assertFalse($both[self::MEMBER]->enough);
        self::assertTrue($both[42]->enough);
        self::assertCount(1, $this->scores->batches);
    }

    public function testAFailedReadThrows(): void
    {
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 9.0];
        $this->scores->fail = true;

        foreach (['forMember' => self::MEMBER, 'forMembers' => [self::MEMBER]] as $method => $argument) {
            try {
                $this->scores->points()->{$method}($argument);
                self::fail($method . ' must not answer');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** A row whose total doesn't match its parts is not 0 points and not a crash. */
    public function testADamagedRowIsAFailedRead(): void
    {
        require_once __DIR__ . '/../Stubs/rank-unit-stubs.php';
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 9.0];
        $this->scores->totalIsOffBy        = -5.0;

        $this->expectException(RepositoryReadFailure::class);
        $this->scores->points()->forMember(self::MEMBER);
    }

    /** @return array<string, array{array<string, float>, list<float>, float}> stored parts, weights that count, points */
    public static function newGivers(): array
    {
        return [
            'only new givers'                        => [['attestation_bonus' => 4.0], [], 0.0],
            'the others still count'                 => [['attestation_bonus' => 5.0], [1.25, 0.75], 2.0],
            'never more than the score holds'        => [['attestation_bonus' => 1.5], [2.0], 1.5],
            'reviews and penalties are left alone'   => [['positive_score' => 5.0, 'attestation_bonus' => 4.0, 'penalty_adjustment' => -1.0], [], 2.0],
            'three givers still get the 1.3'         => [['attestation_bonus' => 9.0], [1.0, 1.0, 1.0], 3.9],
        ];
    }

    /**
     * @param array<string, float> $parts
     * @param list<float>          $weights
     */
    #[DataProvider('newGivers')]
    public function testAVouchFromANewMemberDoesNotCountYet(array $parts, array $weights, float $expected): void
    {
        require_once dirname(__DIR__, 2) . '/includes/config/attestation.php';
        $this->scores->parts = [self::MEMBER => $parts, 42 => $parts];
        $this->scores->vouches->withoutNewGivers[self::MEMBER] = self::vouches($weights);

        self::assertEqualsWithDelta($expected, $this->scores->points()->forMember(self::MEMBER)->points, 1e-9);
        $both = $this->scores->points()->forMembers([self::MEMBER, 42]);
        self::assertEqualsWithDelta($expected, $both[self::MEMBER]->points, 1e-9);
        self::assertEqualsWithDelta(
            ($parts['positive_score'] ?? 0.0) * 0.6 + $parts['attestation_bonus'] + ($parts['penalty_adjustment'] ?? 0.0),
            $both[42]->points,
            1e-9,
            'nobody new vouched for this member: the stored points'
        );
    }

    /** The cap on Elite givers is the one the score uses. */
    public function testTheEliteCapStillApplies(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/config/attestation.php';
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 20.0];
        $this->scores->vouches->withoutNewGivers[self::MEMBER] = self::vouches([10.0, 1.0]);
        $this->scores->tiers->tiers = [1 => 'elite', 2 => 'trusted'];

        self::assertEqualsWithDelta(5.4, $this->scores->points()->forMember(self::MEMBER)->points, 1e-9);
    }

    public function testVouchesAreReadOnceAndOnlyForMembersWhoHaveSome(): void
    {
        $this->scores->parts = [41 => ['attestation_bonus' => 4.0], 42 => ['positive_score' => 9.0], 43 => ['attestation_bonus' => 1.0]];
        $before = time();
        $this->scores->points()->forMembers([41, 42, 43, 44]);
        $after = time();

        self::assertCount(1, $this->scores->vouches->asked);
        [$members, $joinedBy] = $this->scores->vouches->asked[0];
        self::assertSame([41, 43], $members);
        self::assertGreaterThanOrEqual(gmdate('Y-m-d H:i:s', $before - 7 * 86400), $joinedBy);
        self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s', $after - 7 * 86400), $joinedBy);

        $this->scores->points()->forMember(42);
        $this->scores->points()->forMember(44);
        self::assertCount(1, $this->scores->vouches->asked, 'no vouch points, nothing to ask');
    }

    public function testVouchesThatCannotBeReadAreAFailedRead(): void
    {
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 9.0];
        $this->scores->vouches->withoutNewGivers[self::MEMBER] = self::vouches([9.0]);

        foreach (['the vouches', 'the tiers'] as $unread) {
            $this->scores->vouches->fail = $unread === 'the vouches';
            $this->scores->tiers->tiers  = $unread === 'the tiers' ? null : [];
            foreach (['forMember' => self::MEMBER, 'forMembers' => [self::MEMBER]] as $method => $argument) {
                try {
                    $this->scores->points()->{$method}($argument);
                    self::fail("{$method} must not answer without {$unread}");
                } catch (RepositoryReadFailure) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    /**
     * @param list<float> $weights
     * @return list<object> given today, by members 1, 2, 3, ...
     */
    private static function vouches(array $weights): array
    {
        return array_map(static fn (int $i, float $weight): object => (object) [
            'attestor_user_id' => $i + 1, 'weight_at_time' => $weight, 'created_at' => gmdate('Y-m-d H:i:s'), 'reaffirmed_at' => null,
        ], array_keys($weights), $weights);
    }

    public function testTheMinimumIsReadEachTime(): void
    {
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 3.4];
        $points = $this->scores->points();
        self::assertTrue($points->forMember(self::MEMBER)->enough);

        self::setOption(['minimum' => '3.5', 'changed_at' => '2026-12-24 10:00:00', 'changed_by' => 7]);

        self::assertFalse($points->forMember(self::MEMBER)->enough);
        self::assertSame(['points' => 3.4, 'minimum' => 3.5, 'vouch_min_days' => 7], $points->forMembers([self::MEMBER])[self::MEMBER]->toArray());
        self::assertSame(['at' => '2026-12-24 10:00:00', 'by' => 7], VotingPointsSettings::lastChange());
    }

    /** @return array<string, array{mixed}> */
    public static function damaged(): array
    {
        return [
            'nothing stored' => [[]],
            'not an array'   => ['3.5'],
            'false'          => [false],
            'zero'           => [['minimum' => '0']],
            'too high'       => [['minimum' => '16']],
            'text'           => [['minimum' => 'abc']],
            'a nested array' => [['minimum' => ['4']]],
        ];
    }

    #[DataProvider('damaged')]
    public function testADamagedSettingIsThree(mixed $stored): void
    {
        self::setOption($stored);

        self::assertSame(3.0, VotingPointsSettings::minimum());
        self::assertNull(VotingPointsSettings::lastChange());
    }

    public function testOnlyANumberInTheRangeIsTaken(): void
    {
        foreach (['1' => 1.0, '3.5' => 3.5, ' 4 ' => 4.0, '15' => 15.0, '15.0' => 15.0] as $text => $number) {
            self::assertSame($number, VotingPointsSettings::parse((string) $text));
        }
        foreach (['0', '0.9', '15.1', '16', '100', '', 'three', '3,5', '3.55', '-3', '1e1', "3\n4", null, 3.0, ['3']] as $refused) {
            self::assertNull(VotingPointsSettings::parse($refused));
        }
    }

    public function testAnEntryCarriesTheNumbersOrSaysTheyWereNotRead(): void
    {
        $entry = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];

        self::assertSame($entry + ['points' => 4.2, 'minimum' => 3.0, 'vouch_min_days' => 7], VotingPointsDTO::onEntry($entry, new VotingPointsDTO(4.25, 3.0)));
        self::assertSame($entry + ['points' => null, 'minimum' => null, 'vouch_min_days' => null], VotingPointsDTO::onEntry($entry, null));
    }
}
