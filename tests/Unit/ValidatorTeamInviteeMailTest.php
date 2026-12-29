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
        $GLOBALS['invitee_mail'] = ['sent' => [], 'metrics' => [], 'mail_ok' => true, 'hidden' => [], 'login_names' => [], 'allowed' => [], 'calls' => [], 'logs' => [], 'no_email' => [], 'stand_in' => [], 'names' => [], 'released' => []];
        eval('class WP_User { public int $ID = 0; public string $user_login = ""; public string $display_name = ""; public string $user_email = ""; }');
        eval('function get_userdata(int $id) { $u = new WP_User(); $u->ID = $id; $u->user_login = "private-login-" . $id; $u->display_name = $GLOBALS["invitee_mail"]["names"][$id] ?? (in_array($id, $GLOBALS["invitee_mail"]["login_names"], true) ? $u->user_login : "Member " . $id); $u->user_email = in_array($id, $GLOBALS["invitee_mail"]["no_email"], true) ? "" : (in_array($id, $GLOBALS["invitee_mail"]["stand_in"], true) ? "wallet-" . $id . "@noreply.bcc.local" : "member" . $id . "@example.test"); return $u; }');
        eval('function get_user_meta(int $id, string $key, bool $single = false): string { return "person-" . $id; }');
        eval('function get_the_title(int $id): string { return $GLOBALS["invitee_mail"]["title"] ?? "Example &amp; Co Validator"; }');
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
        eval('namespace BCC\Trust\Core\Security; final class RateLimiter { public static function allowByKey(string $key, int $limit, int $window, bool $countDenied = true): bool { $GLOBALS["invitee_mail"]["calls"][] = [$key, $limit, $window, $countDenied]; $n = $GLOBALS["invitee_mail"]["allowed"][$key] = ($GLOBALS["invitee_mail"]["allowed"][$key] ?? 0) + 1; return $n <= $limit; } public static function releaseByKey(string $key, int $window): void { $GLOBALS["invitee_mail"]["released"][] = [$key, $window]; $GLOBALS["invitee_mail"]["allowed"][$key] = max(0, ($GLOBALS["invitee_mail"]["allowed"][$key] ?? 0) - 1); } }');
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
        $GLOBALS['invitee_mail']['no_email'] = [];
        $GLOBALS['invitee_mail']['stand_in'] = [self::INVITEE];
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertSame([], $GLOBALS['invitee_mail']['sent']);
        self::assertSame([], $GLOBALS['invitee_mail']['calls'], 'a mail nobody can get uses up no slot');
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

    /** ⭐ A daily-cap skip gives back the page's weekly slot it took, so the next real invite for that page still gets its email. */
    public function testADailyCapSkipDoesNotBurnThePagesWeeklySlot(): void
    {
        foreach ([21, 22, 23] as $page) {
            AccountSecurityMailer::validatorTeamInvitee($page, self::INVITEE, 2, 'member', 'representative', 100 + $page);
        }
        AccountSecurityMailer::validatorTeamInvitee(24, self::INVITEE, 2, 'member', 'representative', 124);

        self::assertCount(3, $GLOBALS['invitee_mail']['sent'], 'the fourth in a day is skipped');
        self::assertSame([['validator_team_invite_mail:p4:24', 7 * 86400]], $GLOBALS['invitee_mail']['released']);
        self::assertSame(0, $GLOBALS['invitee_mail']['allowed']['validator_team_invite_mail:p4:24'], 'the skipped page keeps its weekly slot');
        self::assertContains('[bcc-trust] Validator team invite email throttled', $GLOBALS['invitee_mail']['logs']);
    }

    public function testAWeeklyPageSkipTakesNothingFromTheDailyCountOrReleasesAnything(): void
    {
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 3, 'member', 'representative', 101);

        self::assertSame(1, $GLOBALS['invitee_mail']['allowed']['validator_team_invite_mail:u4'], 'the refused re-invite never reached the daily counter');
        self::assertSame([], $GLOBALS['invitee_mail']['released']);
    }

    /** ⭐ The two texts other people control (the inviter's name and the page title) carry no link, address or control character into the body. */
    public function testTheInvitersNameAndThePageTitleCarryNoLinkOrControlCharacters(): void
    {
        $GLOBALS['invitee_mail']['names'][2] = "Eve https://evil.example/claim www.evil.example evil.example/x\r\nBcc: spam@evil.example\x00\x07 Smith";
        $GLOBALS['invitee_mail']['title'] = "Pay now\r\n\r\nhttp://evil.example/pay\tfoo&#x202E;bar evil.io";
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        $body = $GLOBALS['invitee_mail']['sent'][0][2];
        self::assertStringContainsString('Eve Bcc: Smith invited you to join the team of Pay now foo bar as a representative.', $body);
        self::assertStringNotContainsString('evil', $body);
        self::assertStringNotContainsString("\r", $body);
        self::assertSame(1, preg_match_all('~https?://~', $body), 'the only link is the review link');
        self::assertDoesNotMatchRegularExpression('~[\x00-\x08\x0B\x0C\x0E-\x1F]~', $body);
    }

    public function testALongOrEmptyNameFallsBackAndIsCapped(): void
    {
        $GLOBALS['invitee_mail']['names'][2] = 'https://only.example/link';
        $GLOBALS['invitee_mail']['title'] = str_repeat('Validator ', 30);
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        $body = $GLOBALS['invitee_mail']['sent'][0][2];
        self::assertStringContainsString('A member invited you to join the team of ' . trim(mb_substr(str_repeat('Validator ', 30), 0, 80)) . ' as', $body);
    }

    public function testAnOrdinaryTitleWithADotOrADigitIsKept(): void
    {
        $GLOBALS['invitee_mail']['title'] = 'Node v1.2 Validators (EU)';
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertStringContainsString('team of Node v1.2 Validators (EU) as', $GLOBALS['invitee_mail']['sent'][0][2]);
    }

    public function testAFailedSendIsRecordedAndNeverThrows(): void
    {
        $GLOBALS['invitee_mail']['mail_ok'] = false;
        AccountSecurityMailer::validatorTeamInvitee(self::PAGE, self::INVITEE, 2, 'member', 'representative', 100);

        self::assertSame([['account_security_mail', 'validator_team_changed_send_failed']], $GLOBALS['invitee_mail']['metrics']);
    }
}
