<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AccountSecurityMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The email that tells a member a new way to sign in was added to their
 * account (a GitHub or X connection that now signs them in, or a provider
 * linked by the email match at sign-in).
 *
 * It goes only to a proven, usable address, names the provider and nothing
 * else about the other account, leaves out the "remove the connection" step
 * where there is no such setting, and a failed send is counted, never thrown.
 *
 * Separate processes: the WordPress shims must not leak.
 */
#[CoversClass(AccountSecurityMailer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignInMethodAddedMailTest extends TestCase
{
    private const USER = 41;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users' => [self::USER => ['email' => 'member@example.test', 'login' => 'member', 'display' => 'Member Name']],
            'meta'  => [self::USER => ['_bcc_email_verified' => '1']],
        ];
    }

    private static function sent(): array
    {
        return $GLOBALS['__bcc_ph']['security_mail'] ?? [];
    }

    /**
     * ⭐ A recipient that cannot receive mail is logged (the event and the member's id, never the
     * address) and is not counted as a mail-system failure.
     */
    public function testAnUnusableRecipientIsLoggedAndNotCountedAsAMailFailure(): void
    {
        $send = new \ReflectionMethod(\BCC\Trust\Core\Services\AccountSecurityMailer::class, 'send');

        $sent = $send->invoke(null, 'not-an-address', 'Subject', 'Body', 'password_changed_send_failed', self::USER);

        self::assertFalse($sent);
        self::assertSame(
            [['[bcc-trust] AccountSecurityMailer recipient is not a usable address', ['event' => 'password_changed_send_failed', 'user_id' => self::USER]]],
            $GLOBALS['__bcc_ph']['log_warnings'] ?? []
        );
        self::assertSame([], self::sent(), 'nothing was handed to the mail function');
        self::assertSame([], $GLOBALS['__bcc_ph']['metrics'] ?? [], 'not a mail-system fault');
    }

    /** @return list<array<string, mixed>> the sign-in notice log lines, oldest first */
    private static function noticeLog(): array
    {
        $lines = [];
        foreach ($GLOBALS['__bcc_ph']['log_info'] ?? [] as [$message, $context]) {
            if ($message === '[bcc-trust] sign-in notice') {
                $lines[] = $context;
            }
        }

        return $lines;
    }

    public function testASentNoticeIsLoggedWithTheProviderAndNoAddress(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertSame(
            [['event' => 'sign_in_method_added', 'outcome' => 'sent', 'provider' => 'github', 'user_id' => self::USER]],
            self::noticeLog()
        );
        self::assertStringNotContainsString('member@example.test', (string) json_encode(self::noticeLog()), 'no address in the log');
    }

    /** @return array<string, array{?string, string, string}> */
    public static function skippedWithItsReason(): array
    {
        return [
            'pending (0)'          => ['0', 'member@example.test', 'address_unproven'],
            'from before the flag' => [null, 'member@example.test', 'address_unproven'],
            'placeholder'          => ['1', 'wallet_ab12@noreply.bcc.local', 'address_unusable'],
            'not an address'       => ['1', 'not-an-address', 'address_unusable'],
            'no address'           => ['1', '', 'no_address'],
        ];
    }

    #[DataProvider('skippedWithItsReason')]
    public function testASkippedNoticeIsLoggedWithItsReason(?string $flag, string $email, string $reason): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = $email;
        if ($flag === null) {
            unset($GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified']);
        } else {
            $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = $flag;
        }

        AccountSecurityMailer::signInMethodAdded(self::USER, 'twitter', true);

        self::assertSame(
            [['event' => 'sign_in_method_added', 'outcome' => 'skipped', 'provider' => 'twitter', 'user_id' => self::USER, 'reason' => $reason]],
            self::noticeLog()
        );
        self::assertSame([], self::sent());
    }

    public function testAnUnknownProviderIsLoggedAsOtherAndNeverEchoed(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'gitlab', false);

        self::assertSame('other', self::noticeLog()[0]['provider']);
        self::assertSame('provider_unknown', self::noticeLog()[0]['reason']);
    }

    public function testAFailedSendIsNotLoggedAsSent(): void
    {
        $GLOBALS['__bcc_ph']['wp_mail_fail'] = true;

        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertSame([], self::noticeLog(), 'the failure has its own error line and metric');
    }

    public function testAProvenAddressIsToldWhatWasAddedAndWhatToDo(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertCount(1, self::sent());
        ['to' => $to, 'subject' => $subject, 'body' => $body] = self::sent()[0];
        self::assertSame('member@example.test', $to);
        self::assertSame('[' . get_bloginfo('name') . '] A new way to sign in was added to your account', $subject);
        self::assertStringContainsString('Hello Member Name,', $body);
        self::assertStringContainsString('A way to sign in with GitHub was just added to your', $body);
        self::assertStringContainsString("That GitHub account can now be used to sign in to this account. If you did this, you don't need to do anything.", $body);
        self::assertStringNotContainsString('Adding it means', $body);
        self::assertStringContainsString('If you did this, you don\'t need to do anything.', $body);
        self::assertStringContainsString('If you did not, sign in, remove the connection in your account settings, change your password, and contact support.', $body);
        self::assertStringNotContainsString('IP:', $body, 'no address: the request can come through the website\'s own server');
        self::assertDoesNotMatchRegularExpression('/\d+\.\d+\.\d+\.\d+/', $body);
    }

    public function testWhereThereIsNoSettingTheRemoveStepIsLeftOut(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', false);

        $body = self::sent()[0]['body'];
        self::assertStringContainsString('If you did not, sign in, change your password, and contact support.', $body);
        self::assertStringNotContainsString('remove the connection', $body);
    }

    /** @return array<string, array{string, string}> */
    public static function providers(): array
    {
        return ['github' => ['github', 'GitHub'], 'x' => ['twitter', 'X'], 'google' => ['google', 'Google']];
    }

    #[DataProvider('providers')]
    public function testItNamesTheProviderOnly(string $provider, string $name): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, $provider, false);

        self::assertStringContainsString("A way to sign in with {$name} was just added", self::sent()[0]['body']);
    }

    public function testAnUnknownProviderSendsNothing(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'gitlab', false);

        self::assertSame([], self::sent());
    }

    /** @return array<string, array{?string, string}> */
    public static function addressesThatAreNotProven(): array
    {
        return [
            'pending (0)'             => ['0', 'member@example.test'],
            'legacy, never verified'  => ['', 'member@example.test'],
            'no flag at all'          => [null, 'member@example.test'],
            'placeholder address'     => ['1', 'wallet_ab12@noreply.bcc.local'],
            'placeholder, any case'   => ['1', 'Wallet@NOREPLY.BCC.LOCAL'],
        ];
    }

    #[DataProvider('addressesThatAreNotProven')]
    public function testAnUnprovenOrPlaceholderAddressGetsNothing(?string $flag, string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = $email;
        if ($flag === null) {
            unset($GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified']);
        } else {
            $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = $flag;
        }

        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertSame([], self::sent());
    }

    public function testAnUnknownMemberGetsNothing(): void
    {
        AccountSecurityMailer::signInMethodAdded(999, 'github', true);

        self::assertSame([], self::sent());
    }

    public function testAFailedSendIsCountedAndNeverThrown(): void
    {
        $GLOBALS['__bcc_ph']['wp_mail_fail'] = true;

        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertSame(['account_security_mail:sign_in_method_added_send_failed'], $GLOBALS['__bcc_ph']['metrics']);
    }

    public function testAMailerThatThrowsIsCountedAndNeverThrown(): void
    {
        $GLOBALS['__bcc_ph']['wp_mail_throws'] = true;

        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true);

        self::assertSame(['account_security_mail:sign_in_method_added_send_failed'], $GLOBALS['__bcc_ph']['metrics']);
    }
}
