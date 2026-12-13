<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\ValidatorLinkTargetCheck;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PagePowerEligibilityProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-content-safety-stubs.php';
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    public function testFiveHundredActorsUseOneStrictRoleReadAndFiveStrictSuspensionReads(): void
    {
        global $wpdb;
        $ids = range(1, 500);
        $wpdb->answers = [array_map(static fn (int $id): object => self::role($id), $ids), [], [], [], [], []];
        self::assertSame(array_fill_keys($ids, true), ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict($ids));
        self::assertCount(6, $wpdb->queries);
        self::assertSame(1, substr_count(implode(' ', $wpdb->queries), 'SELECT u.ID, pu.usr_role'));
        self::assertSame(5, substr_count(implode(' ', $wpdb->queries), 'is_suspended = 1'));
        self::assertSame([], $wpdb->answers);
    }

    public function testLateSuspensionFaultRefusesTheWholeInvocationWithoutPartialGrants(): void
    {
        global $wpdb;
        $ids = range(1, 201);
        $wpdb->answers = [array_map(static fn (int $id): object => self::role($id), $ids), [], [], false];
        self::assertNull(ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict($ids));
        self::assertCount(4, $wpdb->queries);
    }

    public function testKnownMissingRestrictedAndSuspendedActorsNeverGainAuthority(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::role(11), self::role(12, 'ban'), self::role(13)],
            [(object) ['user_id' => '13', 'is_suspended' => '1']]];
        self::assertSame([11 => true, 12 => false, 13 => false, 14 => false],
            ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict([11, 12, 13, 14]));
        self::assertCount(2, $wpdb->queries);
    }

    public function testMalformedRoleAndSuspensionRowsCannotBecomeEmptyAbsence(): void
    {
        global $wpdb;
        foreach ([[false], [[self::role(99)]], [[self::role(11)], null],
            [[self::role(11)], [(object) ['user_id' => '11e0', 'is_suspended' => '1']]],
        ] as $answers) {
            $wpdb->answers = $answers;
            self::assertNull(ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict([11]));
        }
    }

    public function testRawBoundRefusesBeforeAnyReadAndDoesNotWidenTheContentHelper(): void
    {
        global $wpdb;
        foreach ([range(1, 501), array_fill(0, 501, 11), ['11'], [11.0], [0], [null], [false], [true]] as $bad) {
            self::assertNull(ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict($bad));
        }
        self::assertSame([], ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict([]));
        self::assertNull(ValidatorLinkTargetCheck::eligibleManyStrict(range(1, 101)));
        self::assertSame([], $wpdb->queries);
    }

    private static function role(int $id, string $role = 'member'): object
    {
        return (object) ['ID' => (string) $id, 'usr_role' => $role];
    }
}
