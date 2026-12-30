<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\EmailVerificationController;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Services\PendingEmailService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An address somebody typed belongs to nobody until its code or link comes
 * back. A sign-up with a provider that confirmed no address (X, a GitHub
 * account without a confirmed one) keeps it waiting, and the account carries a
 * stand-in address meanwhile:
 *   - the owner of the address can sign up with it before, between and after;
 *   - whoever confirms it first has it, and the other is told it is taken;
 *   - signed in, a member's code and "Resend" are about their OWN account
 *     first, however many others wait for the same address;
 *   - guessing codes for one inbox stays on one budget, signed in or not;
 *   - an account from before keeps its sign-in, handle and address.
 *
 * Against the REAL controllers, over handle-rename-identity-stubs.php +
 * account-prehijack-stubs.php (an in-memory WordPress).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TypedAddressWaitsForItsOwnerTest extends TestCase
{
    private const TYPED = 'alice@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        if (!\function_exists('wp_generate_password')) {
            eval('function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat("p", $length); }');
        }
        foreach (['add_filter', 'remove_filter'] as $hook) {
            if (!\function_exists($hook)) {
                eval("function {$hook}(string \$name, \$fn, int \$priority = 10, int \$args = 1): bool { return true; }");
            }
        }
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        require_once __DIR__ . '/../Stubs/signup-cleanup-stubs.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph'] = [
            'users' => [], 'meta' => [], 'passwords' => [], 'transients' => [], 'mail' => [], 'actions' => [],
            'audit' => [], 'locks' => [], 'deleted' => [], 'wallets' => [], 'reset_keys' => [],
            'current_user' => 0, 'throttle_counting' => true,
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public string $last_error = '';

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }

            /** @return list<string> no connections */
            public function get_col(string $sql): array
            {
                return [];
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @param array<string, mixed> $token */
    private static function providerSignup(string $handle, string $typed = self::TYPED, array $token = ['provider' => 'twitter', 'email' => '']): \WP_REST_Response
    {
        AuthSupport::storeOauthProviderToken('t-' . $handle, $token + ['provider_id' => 'id-' . $handle, 'display_name' => $handle]);

        return (new OAuthController())->oauthComplete(
            new \WP_REST_Request(['provider_token' => 't-' . $handle, 'handle' => $handle, 'email' => $typed])
        );
    }

    private static function xMember(string $handle, string $typed = self::TYPED): int
    {
        $res = self::providerSignup($handle, $typed);
        self::assertSame(201, $res->get_status());
        // Later requests come later: the limits on signing up are not what is tested here.
        $GLOBALS['__bcc_ph']['throttle_hits'] = [];

        return (int) $res->get_data()['data']['user_id'];
    }

    private static function passwordSignup(string $handle, string $email): int
    {
        return (new PasswordAuthController())->signup(
            new \WP_REST_Request(['handle' => $handle, 'email' => $email, 'password' => 'correct horse battery'])
        )->get_status();
    }

    private static function idOf(string $handle): int
    {
        foreach ($GLOBALS['__bcc_ph']['meta'] as $id => $meta) {
            if (($meta['bcc_handle'] ?? '') === $handle) {
                return (int) $id;
            }
        }
        self::fail('no account ' . $handle);
    }

    private static function email(int $id): string
    {
        return $GLOBALS['__bcc_ph']['users'][$id]['email'];
    }

    private static function meta(int $id, string $key): ?string
    {
        return $GLOBALS['__bcc_ph']['meta'][$id][$key] ?? null;
    }

    /** The newest mail with a code: [code, link token]. @return array{string, string} */
    private static function lastMail(): array
    {
        $mail = end($GLOBALS['__bcc_ph']['mail']);
        self::assertIsArray($mail);
        self::assertSame(self::TYPED, $mail['to']);
        self::assertSame(1, preg_match('/>\s*(\d{6})\s*</', $mail['html'], $code));
        self::assertSame(1, preg_match('#/verify-email\?token=([a-f0-9]{64})#', $mail['html'], $token));

        return [$code[1], $token[1]];
    }

    /** @param array<string, string> $params */
    private static function verify(array $params, int $as = 0): string
    {
        $GLOBALS['__bcc_ph']['current_user'] = $as;
        $res = (new EmailVerificationController())->verifyEmail(new \WP_REST_Request($params));
        $GLOBALS['__bcc_ph']['current_user'] = 0;

        return $res->get_status() === 200 ? 'ok' : (string) $res->get_data()['error']['code'];
    }

    private static function resend(int $as = 0): int
    {
        $before = count($GLOBALS['__bcc_ph']['mail']);
        $GLOBALS['__bcc_ph']['current_user'] = $as;
        $status = (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => self::TYPED]))->get_status();
        $GLOBALS['__bcc_ph']['current_user'] = 0;
        self::assertSame(200, $status);

        return count($GLOBALS['__bcc_ph']['mail']) - $before;
    }

    private static function wrong(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    /** @return list<int> accounts whose own, confirmed address this is */
    private static function confirmedOwners(): array
    {
        return array_values(array_filter(
            array_keys($GLOBALS['__bcc_ph']['users']),
            static fn (int $id): bool => self::email($id) === self::TYPED && self::meta($id, AuthSupport::META_EMAIL_VERIFIED) === '1'
        ));
    }

    // ── the sign-up ─────────────────────────────────────────────────────

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function addressesNobodyConfirmed(): iterable
    {
        yield 'X sends none'                     => [['provider' => 'twitter', 'email' => '']];
        yield 'GitHub sends none'                => [['provider' => 'github', 'email' => '']];
        yield 'Google does not call it confirmed' => [['provider' => 'google', 'email' => self::TYPED, 'email_verified' => false]];
    }

    /** @param array<string, mixed> $token */
    #[DataProvider('addressesNobodyConfirmed')]
    public function testTheTypedAddressWaitsAndTheAccountCarriesAStandIn(array $token): void
    {
        // The address goes in with the account, not in a write of its own.
        $GLOBALS['__bcc_ph']['fail_update'][PendingEmailService::META_PENDING_SIGNUP_EMAIL] = true;

        $res = self::providerSignup('birdie', self::TYPED, $token);

        self::assertSame(201, $res->get_status());
        self::assertNotEmpty($res->get_data()['data']['token'], 'signed in, as before');
        $id = self::idOf('birdie');
        self::assertTrue(AccountRecoveryService::isPlaceholderEmail(self::email($id)));
        self::assertStringNotContainsString('id-birdie', self::email($id));
        self::assertSame(self::TYPED, self::meta($id, PendingEmailService::META_PENDING_SIGNUP_EMAIL));
        self::assertSame('0', self::meta($id, AuthSupport::META_EMAIL_VERIFIED));
        self::assertSame('id-birdie', self::meta($id, AuthSupport::META_OAUTH_PREFIX . $token['provider']));
        self::assertCount(1, $GLOBALS['__bcc_ph']['mail']);
        self::lastMail();
        self::assertFalse(AccountRecoveryService::emailConfirmed($id), 'Settings offers to confirm it');
    }

    public function testAConfirmedProviderAddressIsTheAccountsAtOnce(): void
    {
        self::providerSignup('goo', '', ['provider' => 'google', 'email' => self::TYPED, 'email_verified' => true]);

        $id = self::idOf('goo');
        self::assertSame(self::TYPED, self::email($id));
        self::assertSame('1', self::meta($id, AuthSupport::META_EMAIL_VERIFIED));
        self::assertNull(self::meta($id, PendingEmailService::META_PENDING_SIGNUP_EMAIL));
    }

    public function testAnAddressInUseIsRefusedAndTheSignUpCanGoOn(): void
    {
        self::assertSame(201, self::passwordSignup('alice', self::TYPED));

        $res = self::providerSignup('birdie');

        self::assertSame(409, $res->get_status());
        self::assertSame('bcc_conflict', $res->get_data()['error']['code']);
        self::assertCount(1, $GLOBALS['__bcc_ph']['users']);
        self::assertNotNull(AuthSupport::peekOauthProviderToken('t-birdie'), 'another address can be typed');
    }

    public function testEveryStandInAddressIsDifferent(): void
    {
        self::assertNotSame(self::email(self::xMember('one')), self::email(self::xMember('two')));
    }

    // ── the owner of the address ────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function waysToSignUp(): iterable
    {
        yield 'with a password' => ['password'];
        yield 'with Google'     => ['google'];
    }

    #[DataProvider('waysToSignUp')]
    public function testTheOwnerSignsUpWhileSomebodyElseWaitsForTheAddress(string $way): void
    {
        $first = self::xMember('birdie');
        [$firstCode, $firstLink] = self::lastMail();

        if ($way === 'google') {
            self::assertSame(201, self::providerSignup('alice', '', ['provider' => 'google', 'email' => self::TYPED, 'email_verified' => true])->get_status());
            $owner = self::idOf('alice');
        } else {
            self::assertSame(201, self::passwordSignup('alice', self::TYPED));
            $owner = self::idOf('alice');
            self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => self::lastMail()[0]]));
        }
        self::assertSame([$owner], self::confirmedOwners());

        // Signed in, the first person's right code is about their own account.
        self::assertSame('bcc_conflict', self::verify(['email' => self::TYPED, 'code' => $firstCode], $first));
        self::assertSame([$owner], self::confirmedOwners());
        self::assertTrue(AccountRecoveryService::isPlaceholderEmail(self::email($first)));
        self::assertNull(self::meta($first, PendingEmailService::META_PENDING_SIGNUP_EMAIL), 'it waits no longer');
        self::assertNull(AccountRecoveryService::emailConfirmed($first), 'nothing left to confirm');
        self::assertSame('id-birdie', self::meta($first, AuthSupport::META_OAUTH_PREFIX . 'twitter'), 'and they still sign in with X');
        self::assertSame('bcc_invalid_verify_token', self::verify(['token' => $firstLink]));
    }

    public function testTheFirstPersonsLinkSaysTheAddressIsTaken(): void
    {
        $first = self::xMember('birdie');
        $link  = self::lastMail()[1];
        self::passwordSignup('alice', self::TYPED);

        self::assertSame('bcc_conflict', self::verify(['token' => $link]));
        self::assertSame(self::TYPED, self::email(self::idOf('alice')));
        self::assertTrue(AccountRecoveryService::isPlaceholderEmail(self::email($first)));
    }

    /** The owner has not confirmed yet: another member's tries are not tries on the owner's code. */
    public function testWrongCodesOfOneMemberNeverCountAgainstTheOwnersCode(): void
    {
        $first = self::xMember('birdie');
        self::passwordSignup('alice', self::TYPED);
        $ownersCode = self::lastMail()[0];

        for ($i = 0; $i < 5; $i++) {
            self::verify(['email' => self::TYPED, 'code' => self::wrong($ownersCode)], $first);
        }

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => $ownersCode]));
        self::assertSame([self::idOf('alice')], self::confirmedOwners());
    }

    public function testAPasswordResetCannotReachAnAccountThatOnlyWaitsForTheAddress(): void
    {
        self::xMember('birdie');
        $before = count($GLOBALS['__bcc_ph']['mail']);

        $res = (new PasswordAuthController())->forgotPassword(new \WP_REST_Request(['email' => self::TYPED]));

        self::assertSame(200, $res->get_status());
        self::assertCount($before, $GLOBALS['__bcc_ph']['mail']);
        self::assertSame([], $GLOBALS['__bcc_ph']['reset_keys']);
    }

    // ── an account from before the typed address waited ─────────────────

    /** Signed up with X long ago: the typed address is on the account, and its code was never entered. */
    private static function xMemberFromBefore(bool $passwordRecord): int
    {
        $GLOBALS['__bcc_ph']['users'][501] = [
            'email' => self::TYPED, 'login' => AuthSupport::deriveLogin('birdie'), 'display' => 'Birdie', 'registered' => time() - 90 * 86400,
        ];
        $GLOBALS['__bcc_ph']['meta'][501] = [
            HandleService::META_HANDLE                  => 'birdie',
            AuthSupport::META_EMAIL_VERIFIED            => '0',
            AuthSupport::META_OAUTH_PREFIX . 'twitter'  => 'x-501',
        ] + ($passwordRecord ? [AccountRecoveryService::META_HAS_PASSWORD => '0'] : []);

        return 501;
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private static function providerSignIn(array $params): array
    {
        $req   = new \WP_REST_Request($params + ['display_name' => 'B']);
        $ts    = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $req->set_header('x-bcc-oauth-timestamp', $ts);
        $req->set_header('x-bcc-oauth-nonce', $nonce);
        $req->set_header('x-bcc-oauth-signature', hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $req->get_body(), (string) BCC_OAUTH_BRIDGE_SECRET));

        return (new OAuthController())->oauthLogin($req)->get_data()['data'];
    }

    /** @return iterable<string, array{bool}> */
    public static function passwordRecords(): iterable
    {
        yield 'with a password record'    => [true];
        yield 'without a password record' => [false];
    }

    #[DataProvider('passwordRecords')]
    public function testAnAccountFromBeforeKeepsItsSignInHandleAndAddress(bool $passwordRecord): void
    {
        $id     = self::xMemberFromBefore($passwordRecord);
        $user   = $GLOBALS['__bcc_ph']['users'][$id];
        $signIn = self::providerSignIn(['provider' => 'twitter', 'provider_id' => 'x-501']);

        self::assertSame([$id, 'birdie'], [$signIn['user_id'], $signIn['handle']]);

        // Nobody else gets the address or the handle, whichever way they sign up.
        self::assertSame(409, self::passwordSignup('someone', self::TYPED));
        self::assertSame(409, self::passwordSignup('birdie', 'free@example.test'));
        self::assertSame(409, self::providerSignup('another')->get_status());
        self::assertSame(409, self::providerSignup('third', '', ['provider' => 'google', 'email' => self::TYPED, 'email_verified' => true])->get_status());
        self::assertSame('handle_required', self::providerSignIn([
            'provider' => 'google', 'provider_id' => 'g-1', 'email' => self::TYPED, 'email_verified' => true,
        ])['status'], 'not signed in as this member');

        self::assertSame([$id => $user], $GLOBALS['__bcc_ph']['users']);
        self::assertFalse(AccountRecoveryService::emailConfirmed($id));
        self::assertSame([], $GLOBALS['__bcc_ph']['mail'], 'nothing is sent by itself');
    }

    #[DataProvider('waysToConfirm')]
    public function testAnAccountFromBeforeCanStillConfirmItsAddress(string $way): void
    {
        $id = self::xMemberFromBefore(true);
        self::assertSame(1, self::resend($way === 'code-in' ? $id : 0));
        [$code, $link] = self::lastMail();

        self::assertSame('ok', match ($way) {
            'code-in'  => self::verify(['email' => self::TYPED, 'code' => $code], $id),
            'code-out' => self::verify(['email' => self::TYPED, 'code' => $code]),
            default    => self::verify(['token' => $link]),
        });

        self::assertSame([$id], self::confirmedOwners());
        self::assertTrue(AccountRecoveryService::emailConfirmed($id));
    }

    // ── the honest member ───────────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function waysToConfirm(): iterable
    {
        yield 'the code, signed in'      => ['code-in'];
        yield 'the code, not signed in'  => ['code-out'];
        yield 'the link, another device' => ['link'];
    }

    #[DataProvider('waysToConfirm')]
    public function testConfirmingGivesTheMemberTheirAddress(string $way): void
    {
        $id = self::xMember('birdie');
        [$code, $link] = self::lastMail();

        $answer = match ($way) {
            'code-in'  => self::verify(['email' => self::TYPED, 'code' => $code], $id),
            'code-out' => self::verify(['email' => self::TYPED, 'code' => $code]),
            default    => self::verify(['token' => $link]),
        };

        self::assertSame('ok', $answer);
        self::assertSame([$id], self::confirmedOwners());
        self::assertNull(self::meta($id, PendingEmailService::META_PENDING_SIGNUP_EMAIL));
        self::assertTrue(AccountRecoveryService::emailConfirmed($id));
        self::assertCount(2, $GLOBALS['__bcc_ph']['mail'], 'the code, then the welcome');
        self::assertSame(self::TYPED, end($GLOBALS['__bcc_ph']['mail'])['to']);
        self::assertSame('bcc_already_verified', self::verify(['email' => self::TYPED, 'code' => $code], $id));
    }

    public function testSignedInTheOwnCodeWorksHoweverManyOthersWait(): void
    {
        for ($i = 1; $i <= PendingEmailService::MAX_PENDING_SIGNUP_HOLDERS; $i++) {
            self::xMember('earlier' . $i);
        }
        $me = self::xMember('birdie');
        self::assertNotContains($me, PendingEmailService::pendingSignupHolders(self::TYPED), 'past the bound');

        self::assertSame(1, self::resend($me), 'one mail: mine');
        self::assertSame('ok', self::verify(['email' => strtoupper(self::TYPED), 'code' => self::lastMail()[0]], $me));
        self::assertSame([$me], self::confirmedOwners());
    }

    public function testSignedInResendIsAboutTheOwnAccountEvenWhenTheAddressHasAnOwner(): void
    {
        $me = self::xMember('birdie');
        self::passwordSignup('alice', self::TYPED);
        $ownersCode = self::lastMail()[0];

        self::assertSame(1, self::resend($me));

        self::assertSame('bcc_conflict', self::verify(['email' => self::TYPED, 'code' => self::lastMail()[0]], $me));
        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => $ownersCode]), "the owner's code still stands");
    }

    /** Signed in as somebody whose address this is not: exactly as signed out. */
    public function testAnotherMembersSessionChangesNothing(): void
    {
        $me    = self::xMember('birdie');
        $code  = self::lastMail()[0];
        $other = self::xMember('other', 'other@example.test');

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => $code], $other));
        self::assertSame([$me], self::confirmedOwners());
        self::assertTrue(AccountRecoveryService::isPlaceholderEmail(self::email($other)));
    }

    // ── guessing ────────────────────────────────────────────────────────

    public function testGuessesForOneInboxShareOneBudgetSignedInToo(): void
    {
        $one = self::xMember('one');
        $two = self::xMember('two');
        $code = self::lastMail()[0];

        for ($i = 0; $i < AuthSupport::VERIFY_EMAIL_MAX_FAILURES; $i++) {
            self::verify(['email' => self::TYPED, 'code' => self::wrong($code)], $one);
        }

        self::assertSame('bcc_otp_exhausted', self::verify(['email' => self::TYPED, 'code' => $code], $two));
        self::assertSame([], self::confirmedOwners());
    }

    public function testAMemberWhoIsTheOnlyOneWaitingGetsAFreshCountWithANewCode(): void
    {
        $me   = self::xMember('birdie');
        $code = self::lastMail()[0];
        for ($i = 0; $i < AuthSupport::VERIFY_EMAIL_MAX_FAILURES; $i++) {
            $last = self::verify(['email' => self::TYPED, 'code' => self::wrong($code)], $me);
        }
        self::assertSame('bcc_otp_exhausted', $last);

        self::resend($me);

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => self::lastMail()[0]], $me));
    }

    // ── one address, one account ────────────────────────────────────────

    public function testOfTwoWaitingAccountsTheFirstToConfirmHasTheAddress(): void
    {
        $one = self::xMember('one');
        $oneCode = self::lastMail()[0];
        $two = self::xMember('two');
        $twoCode = self::lastMail()[0];

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => $twoCode], $two));
        self::assertSame('bcc_conflict', self::verify(['email' => self::TYPED, 'code' => $oneCode], $one));

        self::assertSame([$two], self::confirmedOwners());
        self::assertTrue(AccountRecoveryService::isPlaceholderEmail(self::email($one)));
    }

    /** The read says nothing about other accounts: its answer is the same whatever they do with the address. */
    public function testTheOwnAddressReadSaysNothingAboutOtherAccounts(): void
    {
        $one    = self::xMember('one');
        $before = [AccountRecoveryService::ownEmail($one), AccountRecoveryService::emailConfirmed($one)];
        self::assertSame([['email' => self::TYPED, 'email_confirmed' => false], false], $before);

        $two = self::xMember('two');
        self::assertSame($before, [AccountRecoveryService::ownEmail($one), AccountRecoveryService::emailConfirmed($one)], 'another account waits for it');

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => self::lastMail()[0]], $two));
        self::assertSame([$two], self::confirmedOwners(), 'control: another account has it');
        self::assertSame($before, [AccountRecoveryService::ownEmail($one), AccountRecoveryService::emailConfirmed($one)], 'another account has it');
    }

    /** What Settings reads (GET /me/account/email) follows each step of the member's own. */
    public function testTheOwnAddressReadFollowsTheWaitingAddress(): void
    {
        $none = ['email' => null, 'email_confirmed' => null];
        $one  = self::xMember('one');
        $oneCode = self::lastMail()[0];
        $two  = self::xMember('two');
        $twoCode = self::lastMail()[0];
        self::assertSame(['email' => self::TYPED, 'email_confirmed' => false], AccountRecoveryService::ownEmail($one));
        self::assertSame(['email' => self::TYPED, 'email_confirmed' => false], AccountRecoveryService::ownEmail($two));

        self::assertSame('ok', self::verify(['email' => self::TYPED, 'code' => $twoCode], $two));
        self::assertSame(['email' => self::TYPED, 'email_confirmed' => true], AccountRecoveryService::ownEmail($two));

        self::assertSame('bcc_conflict', self::verify(['email' => self::TYPED, 'code' => $oneCode], $one));
        self::assertSame($none, AccountRecoveryService::ownEmail($one), 'told, and the address is dropped');

        // Confirmed, then replaced.
        $GLOBALS['__bcc_ph']['users'][$two]['email'] = 'newer@example.com';
        self::assertSame(['email' => 'newer@example.com', 'email_confirmed' => true], AccountRecoveryService::ownEmail($two));
    }

    /** While this request waited for the address, the other one got it. */
    public function testTheAddressIsLookedUpOnlyOnceItIsHeld(): void
    {
        $one = self::xMember('one');
        $code = self::lastMail()[0];
        $two = self::xMember('two');
        $GLOBALS['__bcc_ph']['on_acquire'] = static function (string $key) use ($two): void {
            if (str_starts_with($key, 'bcc_address_')) {
                unset($GLOBALS['__bcc_ph']['on_acquire']);
                $GLOBALS['__bcc_ph']['users'][$two]['email'] = self::TYPED;
                $GLOBALS['__bcc_ph']['meta'][$two][AuthSupport::META_EMAIL_VERIFIED] = '1';
            }
        };

        self::assertSame('bcc_conflict', self::verify(['email' => self::TYPED, 'code' => $code], $one));
        self::assertSame([$two], self::confirmedOwners());
    }

    /** @return iterable<string, array{string}> */
    public static function whoeverWritesAnAddress(): iterable
    {
        yield 'confirming a waiting one' => ['waiting'];
        yield 'changing the address'     => ['change'];
        yield 'signing up with one'      => ['signup'];
    }

    #[DataProvider('whoeverWritesAnAddress')]
    public function testWhileTheAddressIsBusyNothingIsWritten(string $case): void
    {
        $me = self::xMember('birdie');
        $before = $GLOBALS['__bcc_ph']['users'];
        if ($case === 'change') {
            $code = PendingEmailService::stage($me, self::TYPED, PendingEmailService::PURPOSE_CHANGE);
        }
        $GLOBALS['__bcc_ph']['lock_deny'] = true;

        $answer = match ($case) {
            'waiting' => PendingEmailService::applyPendingSignupEmail($me),
            'change'  => PendingEmailService::confirm($me, $code, PendingEmailService::PURPOSE_CHANGE)['error'],
            default   => AccountRecoveryService::createAccount(['user_login' => 'x', 'user_email' => self::TYPED, 'user_pass' => 'p'], true)->get_error_code(),
        };

        self::assertSame(['waiting' => 'failed', 'change' => 'write_failed', 'signup' => 'bcc_address_busy'][$case], $answer);
        self::assertSame($before, $GLOBALS['__bcc_ph']['users']);
        self::assertSame(self::TYPED, self::meta($me, PendingEmailService::META_PENDING_SIGNUP_EMAIL), 'kept for the next try');
    }

    /** A sign-up that meets a busy address can be sent again as it is. */
    public function testASignUpMeetingABusyAddressSaysTryAgain(): void
    {
        $GLOBALS['__bcc_ph']['lock_deny'] = 'bcc_address_';
        AuthSupport::storeOauthProviderToken('busy', ['provider' => 'google', 'provider_id' => 'g-77', 'email' => self::TYPED, 'email_verified' => true, 'display_name' => 'B']);

        $provider = (new OAuthController())->oauthComplete(new \WP_REST_Request(['provider_token' => 'busy', 'handle' => 'birdie']));
        $password = (new PasswordAuthController())->signup(new \WP_REST_Request(['email' => self::TYPED, 'password' => 'a-fresh-one-9', 'handle' => 'birdie']));

        foreach ([$provider, $password] as $answer) {
            self::assertSame(503, $answer->get_status());
            self::assertSame('bcc_unavailable', $answer->get_data()['error']['code']);
        }
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'nothing created');
        self::assertNotNull(AuthSupport::peekOauthProviderToken('busy'), 'the token is intact for the next try');
    }

    public function testEveryWriterHoldsTheSameLockAndGivesItBack(): void
    {
        $me = self::xMember('birdie');
        $locks = [];
        foreach (['waiting', 'change', 'signup'] as $case) {
            $GLOBALS['__bcc_ph']['locks'] = [];
            match ($case) {
                'waiting' => PendingEmailService::applyPendingSignupEmail($me),
                'change'  => PendingEmailService::confirm($me, PendingEmailService::stage($me, self::TYPED, 'change'), 'change'),
                'signup'  => AccountRecoveryService::createAccount(['user_login' => 'x', 'user_email' => strtoupper(self::TYPED), 'user_pass' => 'p'], true),
            };
            $locks[$case] = $GLOBALS['__bcc_ph']['locks'];
        }

        self::assertCount(2, $locks['waiting']);
        self::assertStringStartsWith('acquire:bcc_address_', $locks['waiting'][0]);
        self::assertSame(str_replace('acquire:', 'release:', $locks['waiting'][0]), $locks['waiting'][1]);
        self::assertSame($locks['waiting'], $locks['change']);
        self::assertSame($locks['waiting'], $locks['signup'], 'letter case makes no other address');
    }
}
