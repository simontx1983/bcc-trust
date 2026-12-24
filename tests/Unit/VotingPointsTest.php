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
        self::assertSame(['points' => $shown, 'minimum' => 3.0], $one->toArray());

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

    public function testTheMinimumIsReadEachTime(): void
    {
        $this->scores->parts[self::MEMBER] = ['attestation_bonus' => 3.4];
        $points = $this->scores->points();
        self::assertTrue($points->forMember(self::MEMBER)->enough);

        self::setOption(['minimum' => '3.5', 'changed_at' => '2026-12-24 10:00:00', 'changed_by' => 7]);

        self::assertFalse($points->forMember(self::MEMBER)->enough);
        self::assertSame(['points' => 3.4, 'minimum' => 3.5], $points->forMembers([self::MEMBER])[self::MEMBER]->toArray());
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

        self::assertSame($entry + ['points' => 4.2, 'minimum' => 3.0], VotingPointsDTO::onEntry($entry, new VotingPointsDTO(4.25, 3.0)));
        self::assertSame($entry + ['points' => null, 'minimum' => null], VotingPointsDTO::onEntry($entry, null));
    }
}
