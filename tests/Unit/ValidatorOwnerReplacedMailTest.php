<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AccountSecurityMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The email to a Solana validator page's node-key owner whom the owner key
 * replaced (rev 3.13 §3). It goes to that owner only, names the page, and
 * carries no IP and nothing about the member who replaced them: the request
 * that caused it is theirs. A failed send is counted, never thrown.
 *
 * Separate processes: the WordPress shims below must not leak.
 */
#[CoversClass(AccountSecurityMailer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorOwnerReplacedMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__mails']   = [];
        $GLOBALS['__metrics'] = [];
        $GLOBALS['__mail_ok'] = true;
        $GLOBALS['__users']   = [41 => ['display_name' => 'Node Owner', 'user_email' => 'node-owner@example.test']];
        $GLOBALS['__titles']  = [700 => 'Example &amp; Co Validator'];

        if (!class_exists('WP_User', false)) {
            eval('class WP_User { public string $display_name = ""; public string $user_email = ""; }');
        }
        if (!function_exists('get_userdata')) {
            eval('function get_userdata(int $id) { $u = $GLOBALS["__users"][$id] ?? null; if ($u === null) { return false; } $o = new \WP_User(); $o->display_name = $u["display_name"]; $o->user_email = $u["user_email"]; return $o; }');
            eval('function get_the_title(int $id): string { return $GLOBALS["__titles"][$id] ?? ""; }');
            eval('function get_bloginfo(string $k = ""): string { return "BCC"; }');
            eval('function get_option(string $k, $d = false) { return $k === "admin_email" ? "noreply@example.test" : $d; }');
            eval('function is_email(string $e): bool { return str_contains($e, "@"); }');
            eval('function wp_mail(string $to, string $subject, string $body, $headers = []): bool { $GLOBALS["__mails"][] = [$to, $subject, $body]; return $GLOBALS["__mail_ok"]; }');
        }
        if (!class_exists('\\BCC\\Core\\Observability\\DegradationMetrics', false)) {
            eval('namespace BCC\\Core\\Observability; final class DegradationMetrics { public static function record(string $s, string $e): void { $GLOBALS["__metrics"][] = [$s, $e]; } }');
        }
        if (!class_exists('\\BCC\\Core\\Log\\Logger', false)) {
            eval('namespace BCC\\Core\\Log; final class Logger { public static function error(string $m, array $c = []): void {} }');
        }
        if (!class_exists('\\BCC\\Trust\\Core\\Security\\IpResolver', false)) {
            // Would put the CURRENT request's IP in the mail: that request is the other member's.
            eval('namespace BCC\\Trust\\Core\\Security; final class IpResolver { public static function getClientIp(): string { return "203.0.113.77"; } }');
        }
    }

    public function testTheReplacedOwnerIsToldWhatHappenedAndWhatToDo(): void
    {
        AccountSecurityMailer::validatorOwnerReplaced(41, 700);

        self::assertCount(1, $GLOBALS['__mails']);
        [$to, $subject, $body] = $GLOBALS['__mails'][0];
        self::assertSame('node-owner@example.test', $to);
        self::assertSame('[BCC] You are no longer the verified owner of a validator page', $subject);
        self::assertStringContainsString('Hello Node Owner,', $body);
        self::assertStringContainsString('the owner key of Example & Co Validator on BCC', $body, 'the page by its decoded title');
        self::assertStringContainsString('your node-key ownership of the page has ended', $body);
        self::assertStringContainsString('link that wallet and claim the page again', $body);
        self::assertSame([], $GLOBALS['__metrics']);
    }

    public function testItCarriesNoIpAndNothingAboutTheOtherMember(): void
    {
        AccountSecurityMailer::validatorOwnerReplaced(41, 700);

        $body = $GLOBALS['__mails'][0][2];
        self::assertStringNotContainsString('203.0.113.77', $body);
        self::assertStringNotContainsString('IP:', $body);
        self::assertStringNotContainsString('Address:', $body);
    }

    public function testAPageWithoutATitleIsNamedGenerically(): void
    {
        AccountSecurityMailer::validatorOwnerReplaced(41, 0);

        self::assertStringContainsString('the owner key of a validator page on BCC', $GLOBALS['__mails'][0][2]);
    }

    public function testAFailedSendIsCountedAndNeverThrown(): void
    {
        $GLOBALS['__mail_ok'] = false;

        AccountSecurityMailer::validatorOwnerReplaced(41, 700);

        self::assertSame([['account_security_mail', 'validator_owner_replaced_send_failed']], $GLOBALS['__metrics']);
    }

    public function testAnUnknownUserGetsNoMail(): void
    {
        AccountSecurityMailer::validatorOwnerReplaced(99, 700);

        self::assertSame([], $GLOBALS['__mails']);
    }
}
