<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationPrefs;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The invited member's bell: one per invitation, from the inviter (or the
 * system sender for a staff add), naming the page and the role, deduped on
 * the invitation's own log event and not on the membership row a re-invite
 * reuses.
 */
#[CoversClass(NotificationDispatcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamInviteBellTest extends TestCase
{
    private const ADMIN   = 1;
    private const INVITER = 2;
    private const INVITEE = 4;
    private const PAGE    = 501;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('get_userdata')) {
            eval('function get_userdata(int $id) { return $id > 0 ? (object) ["ID" => $id, "display_name" => ($GLOBALS["__bcc_names"][$id] ?? "Member " . $id), "user_login" => "login-" . $id] : false; }');
        }
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        if (!function_exists('get_users')) {
            eval('function get_users(array $args = []): array { return ($args["role"] ?? "") === "administrator" ? ["1"] : []; }');
        }
        if (!function_exists('get_the_title')) {
            eval('function get_the_title(int $postId): string { return "Iqlusion &amp; Co"; }');
        }
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        foreach ([self::ADMIN, self::INVITER, self::INVITEE] as $id) {
            $GLOBALS['__bcc_mna']['meta'][$id] = ['bcc_handle' => 'member' . $id];
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_names']);
        parent::tearDown();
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

    /** @return list<array{to: int, from: int, type: string, external_id: int, message: string}> */
    private static function bells(): array
    {
        /** @var list<array{to: int, from: int, type: string, external_id: int, message: string}> */
        return $GLOBALS['__bcc_mna']['bells'];
    }

    public function testAMemberInvitationRingsTheInviteeFromTheInviter(): void
    {
        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);

        $bells = self::bells();
        self::assertCount(1, $bells);
        self::assertSame(self::INVITEE, $bells[0]['to']);
        self::assertSame(self::INVITER, $bells[0]['from']);
        self::assertSame(NotificationType::VALIDATOR_TEAM_INVITED, $bells[0]['type']);
        self::assertSame(self::PAGE, $bells[0]['external_id']);
        self::assertSame('Member 2 invited you to join the team of Iqlusion & Co as a representative.', $bells[0]['message']);
    }

    /** A stored name is written as it was typed ("&amp;"), and a bell is plain text: the inviter's name reads "&". */
    public function testTheInvitersStoredNameIsReadBackInTheBellText(): void
    {
        $GLOBALS['__bcc_names'] = [self::INVITER => 'Ana &amp; Bo'];

        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);

        self::assertStringStartsWith('Ana & Bo invited you', self::bells()[0]['message']);
    }

    public function testAnAdministratorRoleReadsGrammatically(): void
    {
        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'administrator', 900);

        self::assertStringEndsWith('as an administrator.', self::bells()[0]['message']);
    }

    public function testAStaffAddComesFromTheSystemSenderAndNamesNoStaffMember(): void
    {
        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, 77, 'staff', 'representative', 901);

        $bells = self::bells();
        self::assertCount(1, $bells);
        self::assertSame(self::ADMIN, $bells[0]['from'], 'the system sender, never the staff member');
        self::assertSame('BCC staff invited you to join the team of Iqlusion & Co as a representative.', $bells[0]['message']);
    }

    /** ⭐ A re-invite rewrites the same membership row, so only the invitation's own event id tells two invitations apart. */
    public function testAReInviteWithANewEventRingsAgainButARepeatOfTheSameEventDoesNot(): void
    {
        $d = self::dispatcher();
        $d->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);
        $d->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);
        self::assertCount(1, self::bells(), 'the same invitation never rings twice');

        $d->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 950);
        self::assertCount(2, self::bells(), 'a later invitation to the same page is a new bell');
    }

    public function testAFailedWriteReleasesTheWindowSoARetryCanRing(): void
    {
        $GLOBALS['__bcc_mna']['bell_write_fails'] = true;
        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);
        self::assertSame([], self::bells());
        self::assertContains('bcc_vti_bell_e900', $GLOBALS['__bcc_mna']['deleted'] ?? []);

        unset($GLOBALS['__bcc_mna']['bell_write_fails']);
        self::dispatcher()->onValidatorTeamInvited(self::PAGE, self::INVITEE, self::INVITER, 'member', 'representative', 900);
        self::assertCount(1, self::bells());
    }

    public function testNothingRingsForASelfInviteOrAnUnknownPageOrInvitee(): void
    {
        $d = self::dispatcher();
        $d->onValidatorTeamInvited(self::PAGE, self::INVITER, self::INVITER, 'member', 'representative', 900);
        $d->onValidatorTeamInvited(0, self::INVITEE, self::INVITER, 'member', 'representative', 901);
        $d->onValidatorTeamInvited(self::PAGE, 0, self::INVITER, 'member', 'representative', 902);

        self::assertSame([], self::bells());
    }

    public function testTheTypeIsRegisteredAsABellOnlyKindWithADefaultOnPreference(): void
    {
        self::assertContains(NotificationType::VALIDATOR_TEAM_INVITED, NotificationType::ALL);
        self::assertContains(NotificationType::VALIDATOR_TEAM_INVITED, NotificationType::BELL_ONLY);
        self::assertContains(NotificationType::VALIDATOR_TEAM_INVITED, NotificationPrefs::BELL_TYPES);
        self::assertSame('bcc_validator_team_invited', NotificationType::VALIDATOR_TEAM_INVITED, 'the slug the frontend types');
    }
}
