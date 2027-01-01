<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The bell for a member whom staff made the owner of a community: one
 * self-notification with the owner-approved sentence, in the app only. When
 * it is sent is CommunityOwnerAppointmentServiceTest.
 */
#[CoversClass(NotificationDispatcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunityOwnerBellTest extends TestCase
{
    private const MEMBER = 9;
    private const GROUP  = 40;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        require_once __DIR__ . '/../Stubs/notification-join-request-link-stubs.php';
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        self::named('Night shift');
    }

    private static function named(string $stored): void
    {
        $GLOBALS['__njr_groups'] = [self::GROUP => (object) ['post_name' => 'night-shift', 'post_title' => $stored]];
    }

    private static function dispatcher(): NotificationDispatcher
    {
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );
    }

    /** ⭐ The sentence the project owner approved, and no staff member in it. */
    public function testTheNewOwnerIsToldOnceInTheApp(): void
    {
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, self::GROUP);

        self::assertSame([[
            'to' => self::MEMBER, 'from' => self::MEMBER, 'type' => 'bcc_community_owner_appointed', 'external_id' => self::GROUP, 'act_id' => 0,
            'message' => 'You are now the owner of Night shift.',
        ]], $GLOBALS['__bcc_mna']['bells']);
        self::assertSame([[], []], [$GLOBALS['__bcc_mna']['pushes'], $GLOBALS['__bcc_mna']['logs']], 'no push, nothing to report');
        self::assertContains(NotificationType::COMMUNITY_OWNER_APPOINTED, NotificationType::BELL_ONLY, 'and not in the email digest');
    }

    /** The group invitations take the name from the same place. */
    public function testTheNameReadsAsItWasTyped(): void
    {
        self::named('Tom &amp; Jerry&#039;s &lt;crew&gt;');
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, self::GROUP);
        self::dispatcher()->onGroupJoinApproved(3, self::MEMBER, self::GROUP);

        self::assertSame(
            ["You are now the owner of Tom & Jerry's <crew>.", "You're now a member of Tom & Jerry's <crew>."],
            array_column($GLOBALS['__bcc_mna']['bells'], 'message')
        );
    }

    /** Decoded first, then cut: a cut through "&amp;" would leave half a code. */
    public function testALongNameIsCut(): void
    {
        self::named(str_repeat('a', 77) . '&amp;' . str_repeat('b', 30));
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, self::GROUP);

        self::assertSame('You are now the owner of ' . str_repeat('a', 77) . '&b….', $GLOBALS['__bcc_mna']['bells'][0]['message']);
    }

    public function testNothingIsSentWithoutAMemberOrACommunity(): void
    {
        self::dispatcher()->onCommunityOwnerAppointed(0, self::GROUP);
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, 0);

        self::assertSame([], $GLOBALS['__bcc_mna']['bells']);
    }

    public function testAMemberWhoTurnedThisBellOffIsNotRung(): void
    {
        $GLOBALS['__bcc_mna']['meta'][self::MEMBER] = ['bcc_notif_pref_bell_bcc_community_owner_appointed' => '0'];
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, self::GROUP);

        self::assertSame([[], []], [$GLOBALS['__bcc_mna']['bells'], $GLOBALS['__bcc_mna']['logs']]);
    }

    /** The appointment stands: a bell that can't be written is logged and never thrown. */
    public function testABellThatCannotBeWrittenIsLogged(): void
    {
        $GLOBALS['__bcc_mna']['bell_write_fails'] = true;
        self::dispatcher()->onCommunityOwnerAppointed(self::MEMBER, self::GROUP);

        self::assertSame([], $GLOBALS['__bcc_mna']['bells']);
        self::assertNotSame([], $GLOBALS['__bcc_mna']['logs']);
    }
}
