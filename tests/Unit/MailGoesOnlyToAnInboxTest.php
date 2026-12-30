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
 * Who an account-security mail goes to.
 *
 * A member who joined with a wallet and confirmed no email has a stand-in
 * address nobody reads: no mail goes there, and that is not a fault. A member
 * who could NOT BE READ is a fault: the notice failed and is counted, because
 * "could not read" is not "has no address". An account that is gone is
 * neither.
 *
 * Separate processes: the WordPress shims must not leak.
 */
#[CoversClass(AccountSecurityMailer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailGoesOnlyToAnInboxTest extends TestCase
{
    private const USER     = 41;
    private const STAND_IN = 'wallet-ab12cd34@noreply.bcc.local';
    private const WALLET   = 'cosmos1abcdefghijklmnopqrstuvwxyz0123456789ab';

    protected function setUp(): void
    {
        parent::setUp();
        // The strict "does this account exist?" read: true, false, or thrown.
        eval('namespace BCC\Trust\Onchain\Repositories; final class ClaimRepository {
            public static function accountExistsStrict(int $userId): bool {
                $answer = $GLOBALS["__account_exists"];
                if ($answer === null) { throw new \RuntimeException("the read did not run"); }
                return $answer;
            }
        }');
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__account_exists'] = true;
        $GLOBALS['__bcc_ph']         = [
            'users' => [self::USER => ['email' => self::STAND_IN, 'login' => 'member', 'display' => 'Member Name']],
            'meta'  => [self::USER => ['_bcc_email_verified' => '1']],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function mails(): array
    {
        return $GLOBALS['__bcc_ph']['security_mail'] ?? [];
    }

    /** @return list<mixed> */
    private static function counted(): array
    {
        return $GLOBALS['__bcc_ph']['metrics'] ?? [];
    }

    private static function notify(string $method): void
    {
        match ($method) {
            'passwordChanged'        => AccountSecurityMailer::passwordChanged(self::USER),
            'sessionsRevokedAll'     => AccountSecurityMailer::sessionsRevokedAll(self::USER),
            'passwordResetRequested' => AccountSecurityMailer::passwordResetRequested(self::USER, 'https://example.test/reset'),
            'walletLinked'           => AccountSecurityMailer::walletLinked(self::USER, 'cosmos', self::WALLET),
            'walletUnlinked'         => AccountSecurityMailer::walletUnlinked(self::USER, 'cosmos', self::WALLET),
            'validatorOwnerReplaced' => AccountSecurityMailer::validatorOwnerReplaced(self::USER, 0),
            'signInMethodAdded'      => AccountSecurityMailer::signInMethodAdded(self::USER, 'github', true),
        };
    }

    /** @return array<string, array{string, string}> */
    public static function everyNoticeToAMember(): array
    {
        return [
            'password changed'       => ['passwordChanged', 'password_changed_send_failed'],
            'sessions revoked'       => ['sessionsRevokedAll', 'sessions_revoked_all_send_failed'],
            'password reset'         => ['passwordResetRequested', 'password_reset_requested_send_failed'],
            'wallet linked'          => ['walletLinked', 'wallet_linked_send_failed'],
            'wallet unlinked'        => ['walletUnlinked', 'wallet_unlinked_send_failed'],
            'owner replaced'         => ['validatorOwnerReplaced', 'validator_owner_replaced_send_failed'],
            'sign-in method added'   => ['signInMethodAdded', 'sign_in_method_added_send_failed'],
        ];
    }

    #[DataProvider('everyNoticeToAMember')]
    public function testNothingIsMailedToTheStandInAddress(string $method): void
    {
        self::notify($method);

        self::assertSame([], self::mails());
        self::assertSame([], self::counted(), 'no inbox is not a mail fault');
    }

    #[DataProvider('everyNoticeToAMember')]
    public function testAMemberWithAnInboxStillGetsIt(string $method): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'member@example.test';

        self::notify($method);

        self::assertSame(['member@example.test'], array_column(self::mails(), 'to'));
        self::assertSame([], self::counted());
    }

    /** The account is there, its row was not: a notice that failed. */
    #[DataProvider('everyNoticeToAMember')]
    public function testAMemberWhoCouldNotBeReadCountsAsAFailedNotice(string $method, string $event): void
    {
        unset($GLOBALS['__bcc_ph']['users'][self::USER]);

        self::notify($method);

        self::assertSame([], self::mails());
        self::assertCount(1, self::counted());
        self::assertStringContainsString($event, (string) json_encode(self::counted()));
        self::assertStringNotContainsString('no_address', (string) json_encode($GLOBALS['__bcc_ph']['log_info'] ?? []));
    }

    public function testAReadThatDoesNotRunAtAllCountsAsAFailedNoticeToo(): void
    {
        unset($GLOBALS['__bcc_ph']['users'][self::USER]);
        $GLOBALS['__account_exists'] = null;

        self::notify('walletLinked');

        self::assertCount(1, self::counted());
    }

    /** Control: a deleted account is no fault. */
    public function testAnAccountThatIsGoneIsNotCounted(): void
    {
        unset($GLOBALS['__bcc_ph']['users'][self::USER]);
        $GLOBALS['__account_exists'] = false;

        self::notify('walletLinked');

        self::assertSame([], self::mails());
        self::assertSame([], self::counted());
    }

    /** The one log line says which notice and which member, and no address. */
    public function testTheMissingInboxIsLoggedWithoutTheAddress(): void
    {
        self::notify('walletLinked');

        self::assertSame(
            [['[bcc-trust] AccountSecurityMailer: the member has no inbox, no mail sent', ['event' => 'wallet_linked_send_failed', 'user_id' => self::USER]]],
            $GLOBALS['__bcc_ph']['log_info'] ?? []
        );
    }

    /** This caller hands the address over itself: the account is gone by then. */
    public function testADeletedWalletAccountsStandInAddressGetsNoMail(): void
    {
        AccountSecurityMailer::accountDeleted(self::STAND_IN, 'Member Name');
        self::assertSame([], self::mails());

        AccountSecurityMailer::accountDeleted('member@example.test', 'Member Name');
        self::assertSame(['member@example.test'], array_column(self::mails(), 'to'));
        self::assertSame([], self::counted());
    }

    /** Both addresses are known, so an unreadable member costs the name only. */
    public function testAnEmailChangeIsToldToBothAddressesEvenWhenTheMemberCannotBeRead(): void
    {
        unset($GLOBALS['__bcc_ph']['users'][self::USER]);

        AccountSecurityMailer::emailChanged(self::USER, 'old@example.test', 'new@example.test');

        self::assertSame(['old@example.test', 'new@example.test'], array_column(self::mails(), 'to'));
        foreach (self::mails() as $mail) {
            self::assertStringStartsWith("Hello there,\n", $mail['body']);
        }
    }
}
