<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\ValidatorTeamInviteNotifier;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Which hook events reach the member's bells and the invitee's email, with every channel doubled. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamInviteNotifierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['inv'] = ['bell' => [], 'ended' => [], 'mail' => [], 'bell_throws' => false];
        if (!defined('ABSPATH')) {
            define('ABSPATH', __DIR__ . '/');
        }
        eval('namespace BCC\Core\Log; final class Logger { public static function warning(string $m, array $c = []): void {} }');
        eval('namespace BCC\Trust\Core\Services; final class AccountSecurityMailer { public static function validatorTeamInvitee(int $page, int $invitee, int $actor, string $kind, string $role, int $event = 0): void { $GLOBALS["inv"]["mail"][] = [$page, $invitee, $actor, $kind, $role, $event]; } }');
        eval('namespace BCC\Trust\Core; final class Plugin { public static function instance(): self { return new self(); } public function notificationDispatcher(): object { return new class { public function onValidatorTeamInvited(int $page, int $invitee, int $actor, string $kind, string $role, int $event): void { if ($GLOBALS["inv"]["bell_throws"]) { throw new \RuntimeException("bell store down"); } $GLOBALS["inv"]["bell"][] = [$page, $invitee, $actor, $kind, $role, $event]; } public function onValidatorTeamPlaceEnded(int $page, int $member, bool $teamEnded, int $event): void { if ($GLOBALS["inv"]["bell_throws"]) { throw new \RuntimeException("bell store down"); } $GLOBALS["inv"]["ended"][] = [$page, $member, $teamEnded, $event]; } }; } }');
    }

    public function testAnInvitationReachesBothChannelsWithTheSameFacts(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);

        self::assertSame([[10, 4, 2, 'member', 'representative', 100]], $GLOBALS['inv']['bell']);
        self::assertSame([[10, 4, 2, 'member', 'representative', 100]], $GLOBALS['inv']['mail']);
    }

    /** An accepted member whom somebody removed gets the bell, and no email. */
    public function testAnAcceptedMemberWhoWasRemovedGetsTheBellOnly(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 2, 'member', 40, 'representative', 100, true);
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 5, 77, 'staff', 41, 'administrator', 101, true);

        self::assertSame([[10, 4, false, 100], [10, 5, false, 101]], $GLOBALS['inv']['ended']);
        self::assertSame([[], []], [$GLOBALS['inv']['bell'], $GLOBALS['inv']['mail']]);
    }

    /** The system ends a membership only as a whole team, so its bell says that the team ended. */
    public function testAMemberOfATeamThatEndedHearsThat(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 0, 'system', 40, 'representative', 100, true);

        self::assertSame([[10, 4, true, 100]], $GLOBALS['inv']['ended']);
        self::assertSame([], $GLOBALS['inv']['mail']);
    }

    /** Somebody who never accepted lost no place; a hook without the ninth argument claims none either. */
    public function testAnInvitationThatEndedRingsNobody(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 2, 'member', 40, 'representative', 100, false);
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 0, 'system', 40, 'representative', 0);

        self::assertSame([], $GLOBALS['inv']['ended']);
    }

    /** Whoever ends their own place knows it. */
    public function testAMemberWhoEndedTheirOwnPlaceHearsNothing(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('left', 10, 4, 4, 'member', 40, 'representative', 100, true);
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 4, 'member', 40, 'representative', 100, true);

        self::assertSame([], $GLOBALS['inv']['ended']);
    }

    public function testAFailingEndBellNeverReachesTheChange(): void
    {
        $GLOBALS['inv']['bell_throws'] = true;
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 4, 2, 'member', 40, 'representative', 100, true);

        self::assertSame([], $GLOBALS['inv']['ended']);
    }

    /** Being invited and losing one's place are the only two events that reach the member. */
    public function testEveryOtherEventIsIgnored(): void
    {
        foreach (['accepted', 'declined', 'left', 'reconfirmed', 'permissions_changed', 'visibility', ''] as $event) {
            ValidatorTeamInviteNotifier::onTeamChanged($event, 10, 4, 2, 'member', 40, 'representative', 100, true);
        }

        self::assertSame([], $GLOBALS['inv']['ended']);
        self::assertSame([], $GLOBALS['inv']['bell']);
        self::assertSame([], $GLOBALS['inv']['mail']);
    }

    public function testAnUnknownActorKindIsTreatedAsStaffNotTrusted(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 10, 4, 2, 'robot', 40, 'representative', 100);

        self::assertSame('staff', $GLOBALS['inv']['bell'][0][3]);
        self::assertSame('staff', $GLOBALS['inv']['mail'][0][3]);
    }

    public function testAFailingBellDoesNotStopTheEmail(): void
    {
        $GLOBALS['inv']['bell_throws'] = true;
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);

        self::assertSame([], $GLOBALS['inv']['bell']);
        self::assertCount(1, $GLOBALS['inv']['mail']);
    }

    public function testNoPageOrNoMemberDoesNothing(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 0, 4, 2, 'member', 40, 'representative', 100);
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 10, 0, 2, 'member', 40, 'representative', 100);
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 0, 4, 2, 'member', 40, 'representative', 100, true);
        ValidatorTeamInviteNotifier::onTeamChanged('removed', 10, 0, 2, 'member', 40, 'representative', 100, true);

        self::assertSame([], $GLOBALS['inv']['ended']);

        self::assertSame([], $GLOBALS['inv']['bell']);
        self::assertSame([], $GLOBALS['inv']['mail']);
    }
}
