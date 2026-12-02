<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Support\RestrictedGroups;
use BCC\Trust\Onchain\Repositories\HallRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 3b (F-597): the profile Blog tab's restricted groups
 * (RestrictedGroups::forViewerOrNull). bcc-core's deny list holds every
 * unpublished Hall. Membership lifts a closed group's restriction, but an
 * ARCHIVED Hall's group-blog posts stay hidden from its own members too.
 */
#[CoversClass(RestrictedGroups::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RestrictedGroupsArchivedHallTest extends TestCase
{
    private const CLOSED_GROUP  = 10;
    private const ARCHIVED_HALL = 20;
    private const VIEWER        = 5;

    private function boot(): void
    {
        require_once __DIR__ . '/../Stubs/hall-provision-stubs.php';
        HallRepository::reset();
        PeepSoGroupRepository::$nonOpen      = [self::ARCHIVED_HALL, self::CLOSED_GROUP];
        PeepSoGroupRepository::$memberGroups = [];
        HallRepository::$unpublishedHalls    = [self::ARCHIVED_HALL];
    }

    /** ⭐ A member of an archived Hall still cannot see its group-blog posts. */
    public function testAMemberOfAnArchivedHallIsStillRestricted(): void
    {
        $this->boot();
        PeepSoGroupRepository::$memberGroups[self::VIEWER] = [self::CLOSED_GROUP, self::ARCHIVED_HALL];

        self::assertSame([self::ARCHIVED_HALL], RestrictedGroups::forViewerOrNull(self::VIEWER), 'the closed group is lifted, the archived Hall is not');
        self::assertSame([[self::ARCHIVED_HALL, self::CLOSED_GROUP]], HallRepository::$unpublishedAsks, 'asked only about the denied groups the viewer belongs to');
    }

    /** Brought back (published again): its members see it, as before. */
    public function testAMemberOfAPublishedHallIsNotRestricted(): void
    {
        $this->boot();
        HallRepository::$unpublishedHalls = [];
        PeepSoGroupRepository::$memberGroups[self::VIEWER] = [self::ARCHIVED_HALL];

        self::assertSame([self::CLOSED_GROUP], RestrictedGroups::forViewerOrNull(self::VIEWER));
    }

    public function testANonMemberAndAnAnonymousViewerAreRestrictedFromBoth(): void
    {
        $this->boot();

        self::assertSame([self::ARCHIVED_HALL, self::CLOSED_GROUP], RestrictedGroups::forViewerOrNull(self::VIEWER));
        self::assertSame([self::ARCHIVED_HALL, self::CLOSED_GROUP], RestrictedGroups::forViewerOrNull(0));
        self::assertSame([], HallRepository::$unpublishedAsks, 'no extra read when nothing is lifted');
    }

    /** ⭐ Fail closed: when it cannot be read which Halls are archived, the answer is unknown. */
    public function testAnUnreadableHallStatusIsUnknownNotLifted(): void
    {
        $this->boot();
        HallRepository::$unpublishedThrows = true;
        PeepSoGroupRepository::$memberGroups[self::VIEWER] = [self::CLOSED_GROUP];

        self::assertNull(RestrictedGroups::forViewerOrNull(self::VIEWER));
    }
}
