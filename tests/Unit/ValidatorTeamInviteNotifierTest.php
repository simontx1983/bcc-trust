<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\ValidatorTeamInviteNotifier;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Which hook events reach the invitee's bell and email, with both channels doubled. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamInviteNotifierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['inv'] = ['bell' => [], 'mail' => [], 'bell_throws' => false];
        if (!defined('ABSPATH')) {
            define('ABSPATH', __DIR__ . '/');
        }
        eval('namespace BCC\Core\Log; final class Logger { public static function warning(string $m, array $c = []): void {} }');
        eval('namespace BCC\Trust\Core\Services; final class AccountSecurityMailer { public static function validatorTeamInvitee(int $page, int $invitee, int $actor, string $kind, string $role, int $event = 0): void { $GLOBALS["inv"]["mail"][] = [$page, $invitee, $actor, $kind, $role, $event]; } }');
        eval('namespace BCC\Trust\Core; final class Plugin { public static function instance(): self { return new self(); } public function notificationDispatcher(): object { return new class { public function onValidatorTeamInvited(int $page, int $invitee, int $actor, string $kind, string $role, int $event): void { if ($GLOBALS["inv"]["bell_throws"]) { throw new \RuntimeException("bell store down"); } $GLOBALS["inv"]["bell"][] = [$page, $invitee, $actor, $kind, $role, $event]; } }; } }');
    }

    public function testAnInvitationReachesBothChannelsWithTheSameFacts(): void
    {
        ValidatorTeamInviteNotifier::onTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);

        self::assertSame([[10, 4, 2, 'member', 'representative', 100]], $GLOBALS['inv']['bell']);
        self::assertSame([[10, 4, 2, 'member', 'representative', 100]], $GLOBALS['inv']['mail']);
    }

    /** The invitee is told about being invited and nothing else: no accepted, declined, removed or left. */
    public function testEveryOtherEventIsIgnored(): void
    {
        foreach (['accepted', 'declined', 'removed', 'left', 'reconfirmed', 'permissions_changed', 'visibility', ''] as $event) {
            ValidatorTeamInviteNotifier::onTeamChanged($event, 10, 4, 2, 'member', 40, 'representative', 100);
        }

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

        self::assertSame([], $GLOBALS['inv']['bell']);
        self::assertSame([], $GLOBALS['inv']['mail']);
    }
}
