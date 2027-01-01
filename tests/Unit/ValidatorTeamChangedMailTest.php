<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AccountSecurityMailer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Isolated WordPress/mail doubles: no delivery, network or site data. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamChangedMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['team_mail'] = ['owner' => 1, 'read_failed' => false, 'sent' => [], 'metrics' => [], 'mail_ok' => true, 'hidden' => [], 'login_names' => [], 'emails' => [], 'unreadable' => []];
        eval('class WP_User { public int $ID = 0; public string $user_login = ""; public string $display_name = "Owner"; public string $user_email = "owner@example.test"; }');
        eval('function get_userdata(int $id) { if (in_array($id, $GLOBALS["team_mail"]["unreadable"], true)) { return false; } $u = new WP_User(); $u->user_email = $GLOBALS["team_mail"]["emails"][$id] ?? $u->user_email; $u->ID = $id; $u->user_login = "private-login-" . $id; $u->display_name = in_array($id, $GLOBALS["team_mail"]["login_names"], true) ? $u->user_login : "Member " . $id; return $u; }');
        eval('function get_user_meta(int $id, string $key, bool $single = false): string { return "person-" . $id; }');
        eval('function get_the_title(int $id): string { return "Example &amp; Co Validator"; }');
        eval('function get_bloginfo(string $key = ""): string { return "BCC"; }');
        eval('function get_option(string $key, $default = false) { return $key === "admin_email" ? "noreply@example.test" : $default; }');
        eval('function is_email(string $email): bool { return str_contains($email, "@"); }');
        eval('function wp_mail(string $to, string $subject, string $body, $headers = []): bool { $GLOBALS["team_mail"]["sent"][] = [$to, $subject, $body, $headers]; return $GLOBALS["team_mail"]["mail_ok"]; }');
        eval('namespace BCC\Trust\Onchain\Repositories; final class ClaimRepository { public const OPERATOR_RESOLVED = "resolved"; public static function resolveVerifiedOperatorForPageStrict(int $page): array { if ($GLOBALS["team_mail"]["read_failed"]) { throw new \RuntimeException("read unavailable"); } return ["state" => self::OPERATOR_RESOLVED, "user_id" => $GLOBALS["team_mail"]["owner"]]; } public static function accountExistsStrict(int $id): bool { return true; } }');
        eval('namespace BCC\Trust\Core\Support; final class FrontendRedirect { public static function firstOrigin(): ?string { return "https://app.example.test"; } }');
        eval('namespace BCC\Trust\Core\Support; final class PrivacySettings { public static function prime(array $ids): void {} public static function flag(int $id, string $key): bool { return in_array($id, $GLOBALS["team_mail"]["hidden"], true); } }');
        eval('namespace BCC\Core\Observability; final class DegradationMetrics { public static function record(string $s, string $e): void { $GLOBALS["team_mail"]["metrics"][] = [$s, $e]; } }');
        eval('namespace BCC\Core\Log; final class Logger { public static function error(string $m, array $c = []): void {} public static function info(string $m, array $c = []): void {} }');
        eval('namespace BCC\Trust\Core\Security; final class IpResolver { public static function getClientIp(): string { throw new \RuntimeException("Another member IP must never be read for this email"); } }');
    }

    public function testTheOwnerGetsAPlaintextTeamChangeWithAnExplicitClickRevertLink(): void
    {
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);
        self::assertCount(1, $GLOBALS['team_mail']['sent']);
        [$to, $subject, $body] = $GLOBALS['team_mail']['sent'][0];
        self::assertSame('owner@example.test', $to);
        self::assertStringContainsString('Validator team changed', $subject);
        self::assertStringContainsString('Example & Co Validator', $body);
        self::assertStringContainsString('Member 2', $body);
        self::assertStringContainsString('Member 4', $body);
        self::assertStringContainsString('https://app.example.test/me/validator-pages/10/team?revert=100', $body);
        self::assertStringNotContainsString('<a', $body);
        self::assertStringNotContainsString('IP:', $body);
    }

    public function testStaffChangesUseAGenericStaffLabelAndNoUndoLink(): void
    {
        AccountSecurityMailer::validatorTeamChanged('removed', 10, 4, 9, 'staff', 40, 'representative', 100);
        $body = $GLOBALS['team_mail']['sent'][0][2];
        self::assertStringContainsString('BCC staff', $body);
        self::assertStringNotContainsString('Member 9', $body);
        self::assertStringNotContainsString('?revert=', $body);
    }

    public function testOtherMembersHiddenNamesAndLoginFallbacksRemainPrivate(): void
    {
        $GLOBALS['team_mail']['hidden'] = [2];
        $GLOBALS['team_mail']['login_names'] = [4];
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);
        $body = $GLOBALS['team_mail']['sent'][0][2];
        self::assertStringContainsString('@person-2', $body);
        self::assertStringContainsString('person-4', $body);
        self::assertStringNotContainsString('Member 2', $body);
        self::assertStringNotContainsString('private-login-4', $body);
    }

    public function testOwnMembershipWritesAndVisibilityDoNotEmailButPermissionsDo(): void
    {
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 1, 'member', 40, 'representative', 100);
        AccountSecurityMailer::validatorTeamChanged('visibility', 10, 4, 4, 'member', 40, 'representative', 100);
        self::assertSame([], $GLOBALS['team_mail']['sent']);
        AccountSecurityMailer::validatorTeamChanged('permissions_changed', 10, 1, 1, 'member', 0, '', 101);
        self::assertCount(1, $GLOBALS['team_mail']['sent']);
        self::assertStringContainsString('permissions', $GLOBALS['team_mail']['sent'][0][2]);
        self::assertStringNotContainsString('?revert=', $GLOBALS['team_mail']['sent'][0][2]);
    }

    public function testAcceptLeaveAndReconfirmationAreReportedWithoutUndoLinks(): void
    {
        foreach (['accepted', 'left', 'reconfirmed'] as $event) {
            AccountSecurityMailer::validatorTeamChanged($event, 10, 4, 2, 'member', 40, 'representative', 100);
        }
        self::assertCount(3, $GLOBALS['team_mail']['sent']);
        foreach ($GLOBALS['team_mail']['sent'] as $mail) {
            self::assertStringNotContainsString('?revert=', $mail[2]);
        }
    }

    public function testFailedDeliveryAndUnavailableOwnershipNeverThrowOrMailAnotherPerson(): void
    {
        $GLOBALS['team_mail']['mail_ok'] = false;
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);
        self::assertSame([['account_security_mail', 'validator_team_changed_send_failed']], $GLOBALS['team_mail']['metrics']);
        $GLOBALS['team_mail']['sent'] = [];
        $GLOBALS['team_mail']['read_failed'] = true;
        AccountSecurityMailer::validatorTeamChanged('removed', 10, 4, 2, 'member', 40, 'representative', 100);
        self::assertSame([], $GLOBALS['team_mail']['sent']);
    }

    public function testAnOwnerWithAStandInAddressGetsNoMailAndThatIsNoFault(): void
    {
        $GLOBALS['team_mail']['emails'] = [1 => 'wallet-1@noreply.bcc.local'];
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);

        self::assertSame([], $GLOBALS['team_mail']['sent']);
        self::assertSame([], $GLOBALS['team_mail']['metrics']);
    }

    public function testAnOwnerWhoCannotBeReadIsAFailedNotice(): void
    {
        $GLOBALS['team_mail']['unreadable'] = [1];
        AccountSecurityMailer::validatorTeamChanged('invited', 10, 4, 2, 'member', 40, 'representative', 100);

        self::assertSame([], $GLOBALS['team_mail']['sent']);
        self::assertSame([['account_security_mail', 'validator_team_changed_send_failed']], $GLOBALS['team_mail']['metrics']);
    }
}
