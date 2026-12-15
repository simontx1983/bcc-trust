<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AccountSecurityMailer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The invited member's email: who it goes to, what it says, and the throttle
 * that keeps a user-chosen recipient from being flooded. Isolated WordPress /
 * mail doubles: no delivery, network or site data.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamInviteeMailTest extends TestCase
{
    private const INVITEE = 4;
    private const PAGE    = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['invitee_mail'] = ['sent' => [], 'metrics' => [], 'mail_ok' => true, 'hidden' => [], 'login_names' => [], 'allowed' => [], 'calls' => [], 'logs' => [], 'no_email' => []];
        eval('class WP_User { public int $ID = 0; public string $user_login = ""; public string $display_name = ""; public string $user_email = ""; }');
        eval('function get_userdata(int $id) { $u = new WP_User(); $u->ID = $id; $u->user_login = "private-login-" . $id; $u->display_name = in_array($id, $GLOBALS["invitee_mail"]["login_names"], true) ? $u->user_login : "Member " . $id; $u->user_email = in_array($id, $GLOBALS["invitee_mail"]["no_email"], true) ? "" : "member" . $id . "@example.test"; return $u; }');
        eval('function get_user_meta(int $id, string $key, bool $single = false): string { return "person-" . $id; }');
        eval('function get_the_title(int $id): string { return "Example &amp; Co Validator"; }');
        eval('function get_bloginfo(string $key = ""): string { return "BCC"; }');
        eval('function get_option(string $key, $default = false) { return $key === "admin_email" ? "noreply@example.test" : $default; }');
        eval('function is_email(string $email): bool { return str_contains($email, "@"); }');
        eval('function wp_mail(string $to, string $subject, string $body, $headers = []): bool { $GLOBALS["invitee_mail"]["sent"][] = [$to, $subject, $body, $headers]; return $GLOBALS["invitee_mail"]["mail_ok"]; }');
        eval('namespace BCC\Trust\Core\Support; final class FrontendRedirect { public static function firstOrigin(): ?string { return "https://app.example.test"; } }');
        eval('namespace BCC\Trust\Core\Support; final class PrivacySettings { public static function prime(array $ids): void {} public static function flag(int $id, string $key): bool { return in_array($id, $GLOBALS["invitee_mail"]["hidden"], true); } }');
        eval('namespace BCC\Core\Observability; final class DegradationMetrics { public static function record(string $s, string $e): void { $GLOBALS["invitee_mail"]["metrics"][] = [$s, $e]; } }');
        eval('namespace BCC\Core\Log; final class Logger { public static function error(string $m, array $c = []): void {} public static function info(string $m, array $c = []): void { $GLOBALS["invitee_mail"]["logs"][] = $m; } }');
        eval('namespace BCC\Trust\Core\Security; final class IpResolver { public static function getClientIp(): string { throw new \RuntimeException("A request IP must never be read for this email"); } }');
        // The limiter: a fixed-capacity counter per key, like the real one, that records how it was asked.
        eval('namespace BCC\Trust\Core\Security; final class RateLimiter { public static function allowByKey(string $key, int $limit, int $window, bool $countDenied = true): bool { $GLOBALS["invitee_mail"]["calls"][] = [$key, $limit, $window, $countDenied]; $n = $GLOBALS["invitee_mail"]["allowed"][$key] = ($GLOBALS["invitee_mail"]["allowed"][$key] ?? 0) + 1; return $n <= $limit; } }');
    }

    public function testTheInviteeGetsAPlaintextInvitationWithAReviewLinkAndNoWrite(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertCount(1, $GLOBALS['invitee_mail']['sent']);
        [$to, $subject, $body] = $GLOBALS['invitee_mail']['sent'][0];
        self::assertSame('member4@example.test', $to);
        self::assertSame('[BCC] You have been invited to a validator team', $subject, 'the subject is static: nothing a member typed');
        self::assertStringContainsString('Hello Member 4', $body);
        self::assertStringContainsString('Member 2 invited you to join the team of Example & Co Validator as a representative.', $body);
        self::assertStringContainsString('https://app.example.test/me/validator-pages', $body);
        self::assertStringNotContainsString('?', $body, 'no token, no query, no write link');
        self::assertStringNotContainsString('<a', $body);
        self::assertStringNotContainsString('IP:', $body);
    }

    public function testTheCopyAppliesNoPressure(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'administrator', 100);

        $body = $GLOBALS['invitee_mail']['sent'][0][2];
        self::assertStringContainsString('as an administrator.', $body);
        self::assertDoesNotMatchRegularExpression('/\b(expire|expires|expiry|hurry|urgent|last chance|within \d+|only \d+|\d+ (days|hours) left|don.t miss)\b/i', $body);
    }

    public function testAStaffAddNamesNoStaffMember(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 9, 'staff', 'representative', 100);

        $body = $GLOBALS['invitee_mail']['sent'][0][2];
        self::assertStringContainsString('BCC staff invited you', $body);
        self::assertStringNotContainsString('Member 9', $body);
        self::assertStringNotContainsString('private-login-9', $body);
    }

    public function testTheInvitersHiddenNameAndLoginFallbackStayPrivate(): void
    {
        $GLOBALS['invitee_mail']['hidden'] = [2];
        $GLOBALS['invitee_mail']['login_names'] = [2];
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        $body = $GLOBALS['invitee_mail']['sent'][0][2];
        self::assertStringContainsString('@person-2', $body);
        self::assertStringNotContainsString('Member 2', $body);
        self::assertStringNotContainsString('private-login-2', $body);
    }

    public function testNoMailForASelfInviteAnUnknownPageOrAMemberWithoutAnAddress(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, self::INVITEE, 'member', 'representative', 100);
        AccountSecurityMailer::validatorTeamInvitee(0, self::INVITEE, 2, 'member', 'representative', 100);
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, 0, 2, 'member', 'representative', 100);
        $GLOBALS['invitee_mail']['no_email'] = [self::INVITEE];
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertSame([], $GLOBALS['invitee_mail']['sent']);
    }

    /** ⭐ One email per invitee and page per 7 days: a re-invite inside the window is bell-only. */
    public function testASecondInviteToTheSamePageInTheWindowIsNotEmailed(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 3, 'member', 'administrator', 101);

        self::assertCount(1, $GLOBALS['invitee_mail']['sent']);
        self::assertContains('[bcc-trust] Validator team invite email throttled', $GLOBALS['invitee_mail']['logs']);
        self::assertSame([], $GLOBALS['invitee_mail']['metrics'], 'a throttled mail is not a failure');
    }

    /** ⭐ Three per invitee per 24h across pages: a fourth page is bell-only. */
    public function testAFourthInvitationInADayIsNotEmailedWhateverThePage(): void
    {
        foreach ([21, 22, 23, 24, 25] as $page) {
            AccountSecurityMailer::validatorTeamInvitee($page, self::INVITEE, 2, 'member', 'representative', 100 + $page);
        }

        self::assertCount(3, $GLOBALS['invitee_mail']['sent']);
    }

    public function testADifferentInviteeIsNotThrottledByThisOne(): void
    {
        foreach ([21, 22, 23, 24] as $page) {
            AccountSecurityMailer::validatorTeamInvitee($page, self::INVITEE, 2, 'member', 'representative', 100 + $page);
        }
        AccountSecurityMailer::validatorTeamInvitee(21, 5, 2, 'member', 'representative', 200);

        self::assertSame('member5@example.test', $GLOBALS['invitee_mail']['sent'][3][0]);
    }

    public function testTheThrottleNumbersAndWindowsAreTheRuledOnes(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertSame([
            ['validator_team_invite_mail:p4:10', 1, 7 * 86400, false],
            ['validator_team_invite_mail:u4', 3, 86400, false],
        ], $GLOBALS['invitee_mail']['calls'], 'denied calls do not count, so a burst cannot lengthen its own window');
    }

    public function testAFailedSendIsRecordedAndNeverThrows(): void
    {
        $GLOBALS['invitee_mail']['mail_ok'] = false;
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertSame([['account_security_mail', 'validator_team_changed_send_failed']], $GLOBALS['invitee_mail']['metrics']);
    }
}
