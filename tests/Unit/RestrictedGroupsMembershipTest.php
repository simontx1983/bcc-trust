<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\RestrictedGroups;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Whose groups a viewer reads as a member: the RANKED status of the pair, in
 * published groups only, and "unknown" when it cannot be read.
 *
 * Runs bcc-core's real PeepSoGroupRepository over a `$wpdb` that answers its
 * statements from member rows (tests/Stubs/restricted-groups-membership-stubs.php).
 */
#[CoversClass(RestrictedGroups::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RestrictedGroupsMembershipTest extends TestCase
{
    private const VIEWER = 5;
    private const CLOSED = 10;
    private const OPEN   = 20;

    private \BccMembershipWpdb $db;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/restricted-groups-membership-stubs.php';
        require_once CoreSibling::require('src/Repositories/PeepSoGroupPrivacy.php');
        require_once CoreSibling::require('src/Repositories/PeepSoGroupRepository.php');

        $this->db          = new \BccMembershipWpdb();
        $this->db->nonOpen = [self::CLOSED];
        $GLOBALS['wpdb']   = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
    }

    /** @return iterable<string, array{0: list<string>, 1: bool}> statuses in row order, a member or not */
    public static function rows(): iterable
    {
        yield 'no row'                      => [[], false];
        yield 'member'                      => [['member'], true];
        yield 'owner'                       => [['member_owner'], true];
        yield 'may read, not write'         => [['member_readonly'], true];
        yield 'member row, then banned'     => [['member', 'banned'], false];
        yield 'banned row, then member'     => [['banned', 'member'], false];
        yield 'asked to join, then member'  => [['pending_admin', 'member'], true];
        yield 'asked to join'               => [['pending_admin'], false];
        yield 'banned'                      => [['banned'], false];
    }

    /** @param list<string> $statuses */
    #[DataProvider('rows')]
    public function testMembershipIsTheRankedStatusOfThePair(array $statuses, bool $member): void
    {
        $this->db->join(self::VIEWER, self::CLOSED, ...$statuses);
        $this->db->join(self::VIEWER, self::OPEN, ...$statuses);

        self::assertSame($member ? [] : [self::CLOSED], RestrictedGroups::forViewerOrNull(self::VIEWER));
        self::assertEqualsCanonicalizing(
            $member ? [self::CLOSED, self::OPEN] : [],
            RestrictedGroups::memberGroupsForViewer(self::VIEWER)
        );
    }

    public function testAnUnpublishedGroupGivesNoMembership(): void
    {
        $this->db->join(self::VIEWER, self::CLOSED, 'member');
        $this->db->join(self::VIEWER, self::OPEN, 'member');
        $this->db->unpublished = [self::CLOSED];

        self::assertSame([self::CLOSED], RestrictedGroups::forViewerOrNull(self::VIEWER));
        self::assertSame([self::OPEN], RestrictedGroups::memberGroupsForViewer(self::VIEWER));
    }

    /** @return iterable<string, array{0: string}> */
    public static function membershipReads(): iterable
    {
        yield 'the candidate groups' => ['GROUP BY gm.gm_group_id'];
        yield 'their statuses'       => ['SELECT gm_group_id, gm_user_status'];
    }

    /** Unknown is null for the restricted list, and no membership for the other. */
    #[DataProvider('membershipReads')]
    public function testAMembershipReadThatDidNotRunIsNeverAMembership(string $statement): void
    {
        $this->db->join(self::VIEWER, self::CLOSED, 'member');
        $this->db->fail = $statement;

        self::assertNull(RestrictedGroups::forViewerOrNull(self::VIEWER));
        self::assertSame([], RestrictedGroups::memberGroupsForViewer(self::VIEWER));
    }

    public function testASignedOutViewerIsAMemberOfNothingWithoutAMembershipRead(): void
    {
        self::assertSame([self::CLOSED], RestrictedGroups::forViewerOrNull(0));
        self::assertSame([], RestrictedGroups::memberGroupsForViewer(0));
        self::assertSame([], $this->db->membershipReads());
    }

    /** Past the bound a membership is left out: the viewer sees less, never more. */
    public function testAGroupPastTheBoundStaysRestricted(): void
    {
        $this->db->nonOpen = range(1001, 1201);
        foreach ($this->db->nonOpen as $group) {
            $this->db->join(self::VIEWER, $group, 'member');
        }

        self::assertCount(1, (array) RestrictedGroups::forViewerOrNull(self::VIEWER));
        self::assertCount(200, RestrictedGroups::memberGroupsForViewer(self::VIEWER));
    }

    public function testEachListCostsTwoMembershipReadsHoweverManyGroups(): void
    {
        foreach (range(1001, 1100) as $group) {
            $this->db->join(self::VIEWER, $group, 'member');
        }

        RestrictedGroups::forViewerOrNull(self::VIEWER);
        self::assertCount(2, $this->db->membershipReads());

        RestrictedGroups::memberGroupsForViewer(self::VIEWER);
        self::assertCount(4, $this->db->membershipReads());
    }
}
