<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-285: an unconfirmed email sign-up held its handle and email forever.
 * F-287: a password reset proved the inbox but sign-in still said "verify
 * your email".
 *
 * Both turn on one predicate (PasswordAuthController::isPendingEmailSignup):
 * a PURE email-signup account still waiting on confirmation — has_password
 * '1', _bcc_email_verified '0', no OAuth link, no wallet. It can never have
 * signed in.
 *   - F-285 (user-approved): after 7 days such an account stops holding its
 *     handle or email; the next sign-up that wants either hard-deletes it.
 *     Only one that still carries the sign-up marker, and never an account
 *     that may manage the site.
 *   - F-287 (approved): a successful reset confirms such an account. NOT a
 *     wallet / OAuth account, whose email may be someone else's (the
 *     pre-hijack case).
 *
 * Against the REAL signup() and resetPassword(), over the in-memory world
 * of handle-rename-identity-stubs.php + account-prehijack-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PendingEmailSignupTest extends TestCase
{
    private const STALE = 10;   // abandoned 8 days ago
    private const DAY   = 86400;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        require_once __DIR__ . '/../Stubs/signup-cleanup-stubs.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph'] = [
            'users'        => [],
            'meta'         => [],
            'passwords'    => [],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'audit'        => [],
            'deleted'      => [],
            'wallets'      => [],
            'reset_keys'   => [],
            'current_user' => 0,
        ];
        // The wpdb double the auth helpers fail open against.
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    /** An email sign-up that never confirmed, registered $ageSeconds ago. */
    private static function pending(int $id, string $handle, string $email, int $ageSeconds): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = [
            'email'      => $email,
            'login'      => AuthSupport::deriveLogin($handle),
            'display'    => $handle,
            'registered' => time() - $ageSeconds,   // epoch, as account-prehijack-stubs reads it
        ];
        $GLOBALS['__bcc_ph']['meta'][$id] = [
            HandleService::META_HANDLE                => $handle,
            AuthSupport::META_EMAIL_VERIFIED          => '0',
            AccountRecoveryService::META_HAS_PASSWORD => '1',
            AuthSupport::META_WELCOME_DUE             => '1',   // as markSignupAwaitingEmail() writes it
        ];
    }

    /** @return array{status: int, message: string} */
    private static function signup(string $handle, string $email, string $password = 'correct horse battery'): array
    {
        $req = new \WP_REST_Request([
            'handle' => $handle,
            'email' => $email,
            'password' => $password,
            'eligibility_token' => AuthSupport::issueSignupEligibilityToken(),
        ]);
        $resp = (new PasswordAuthController())->signup($req);
        $data = $resp->get_data();
        return [
            'status'  => $resp->get_status(),
            'message' => is_array($data) ? (string) ($data['error']['message'] ?? '') : '',
        ];
    }

    private static function reset(int $userId): int
    {
        $GLOBALS['__bcc_ph']['reset_keys'][$userId] = 'k-' . $userId;
        $req = new \WP_REST_Request([
            'key'      => 'k-' . $userId,
            'login'    => $GLOBALS['__bcc_ph']['users'][$userId]['login'],
            'password' => 'a brand new password',
        ]);
        return (new PasswordAuthController())->resetPassword($req)->get_status();
    }

    /** The breach list answers that $password IS listed. */
    private static function breached(string $password): void
    {
        $GLOBALS['__bcc_hibp']['response'] = [
            'response' => ['code' => 200],
            'body'     => substr(strtoupper(sha1($password)), 5) . ":12\r\n",
        ];
    }

    private static function verified(int $userId): string
    {
        return (string) ($GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_EMAIL_VERIFIED] ?? '');
    }

    // ── F-285 ────────────────────────────────────────────────────────────

    public function testAStaleUnconfirmedSignupFreesItsHandle(): void
    {
        self::pending(self::STALE, 'alice', 'typo@example.test', 8 * self::DAY);

        self::assertSame(201, self::signup('alice', 'alice@example.test')['status']);

        self::assertSame([self::STALE], $GLOBALS['__bcc_ph']['deleted']);
        self::assertSame('abandoned_signup_reclaimed', $GLOBALS['__bcc_ph']['audit'][0]['action'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_ph']['audit'][0]['context'] ?? null, 'audited by user id only');
    }

    public function testAStaleUnconfirmedSignupFreesItsEmail(): void
    {
        // Someone mistyped the real owner's address 8 days ago.
        self::pending(self::STALE, 'someone', 'realowner@example.test', 8 * self::DAY);

        self::assertSame(201, self::signup('realowner', 'realowner@example.test')['status']);
        self::assertSame([self::STALE], $GLOBALS['__bcc_ph']['deleted']);
    }

    public function testInsideSevenDaysItStillHoldsThemWithTheNewCopy(): void
    {
        self::pending(self::STALE, 'alice', 'typo@example.test', 6 * self::DAY);

        $byHandle = self::signup('alice', 'alice@example.test');
        $byEmail  = self::signup('alice2', 'typo@example.test');

        self::assertSame(409, $byHandle['status']);
        self::assertStringContainsString('unconfirmed sign-ups free up after 7 days', $byHandle['message']);
        self::assertSame(409, $byEmail['status']);
        self::assertStringStartsWith('An account with that email already exists.', $byEmail['message']);
        self::assertStringContainsString('unconfirmed sign-ups free up after 7 days', $byEmail['message']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** @return iterable<string, array{string}> */
    public static function liveAccounts(): iterable
    {
        foreach (['confirmed', 'legacy no marker', 'no password (wallet or OAuth signup)', 'Google linked', 'GitHub connection bound', 'doubled has-password record', 'wallet linked', 'wallet read fails'] as $case) {
            yield $case => [$case];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('liveAccounts')]
    public function testAnAccountWithAnyOtherWayInIsNeverReclaimed(string $case): void
    {
        self::pending(self::STALE, 'alice', 'alice-old@example.test', 30 * self::DAY);
        $meta = &$GLOBALS['__bcc_ph']['meta'][self::STALE];
        match ($case) {
            'confirmed'                            => $meta[AuthSupport::META_EMAIL_VERIFIED] = '1',
            'legacy no marker'                     => $meta[AuthSupport::META_EMAIL_VERIFIED] = '',
            'no password (wallet or OAuth signup)' => $meta[AccountRecoveryService::META_HAS_PASSWORD] = '0',
            'Google linked'                        => $meta[AuthSupport::META_OAUTH_PREFIX . 'google'] = 'sub-1',
            'GitHub connection bound'              => $meta[OAuthIdentityRepository::BOUND_PREFIX . 'github'] = '4242',
            // Core's '1' then the '0': a wallet or OAuth sign-up made before one row was written.
            'doubled has-password record'          => $meta[AccountRecoveryService::META_HAS_PASSWORD] = ['1', '0'],
            'wallet linked'                        => $GLOBALS['__bcc_ph']['wallets'][self::STALE] = [(object) ['id' => 1]],
            'wallet read fails'                    => $GLOBALS['__bcc_ph']['wallet_read_fails'] = true,
        };
        unset($meta);

        self::assertSame(409, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /**
     * The whole path of a real member: sign up, confirm, then the address
     * changes and waits for a new confirmation. Nobody else's sign-up may
     * remove the account, by handle, by first handle or by address.
     */
    public function testAConfirmedMemberWhoseAddressChangedIsNeverReclaimed(): void
    {
        self::assertSame(201, self::signup('alice', 'alice@example.test')['status']);
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);
        AuthSupport::finalizeVerification($id);
        self::assertSame('1', self::verified($id));
        self::assertArrayNotHasKey(AuthSupport::META_WELCOME_DUE, $GLOBALS['__bcc_ph']['meta'][$id], 'confirming ends the sign-up');

        $GLOBALS['__bcc_ph']['users'][$id]['registered'] = time() - 400 * self::DAY;
        $GLOBALS['__bcc_ph']['users'][$id]['email']      = 'alice-new@example.test';
        $GLOBALS['__bcc_ph']['meta'][$id][HandleService::META_HANDLE] = 'alice2';
        AuthSupport::revokeEmailVerification($id);
        self::assertSame('0', self::verified($id), 'the new address waits for its confirmation');

        self::assertSame(409, self::signup('alice2', 'other@example.test')['status']);
        self::assertSame(409, self::signup('alice', 'other@example.test')['status']);
        self::assertSame(409, self::signup('other', 'alice-new@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
        self::assertArrayHasKey($id, $GLOBALS['__bcc_ph']['users']);
    }

    /** The same member in the first days, ten minutes included: no answer but "taken", nothing changed. */
    public function testAConfirmedMemberWhoseAddressChangedInTheFirstDaysIsLeftAlone(): void
    {
        self::signup('alice', 'alice@example.test');
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);
        AuthSupport::finalizeVerification($id);
        $GLOBALS['__bcc_ph']['users'][$id]['email'] = 'alice-new@example.test';
        AuthSupport::revokeEmailVerification($id);

        foreach ([60, 2 * self::DAY] as $age) {
            $GLOBALS['__bcc_ph']['users'][$id]['registered'] = time() - $age;
            $before = [$GLOBALS['__bcc_ph']['users'], $GLOBALS['__bcc_ph']['meta'], $GLOBALS['__bcc_ph']['passwords'], $GLOBALS['__bcc_ph']['mail']];

            self::assertSame(409, self::signup('alice', 'alice-new@example.test', 'someone else entirely')['status']);
            self::assertSame(409, self::signup('bob', 'alice-new@example.test')['status']);

            self::assertSame($before, [$GLOBALS['__bcc_ph']['users'], $GLOBALS['__bcc_ph']['meta'], $GLOBALS['__bcc_ph']['passwords'], $GLOBALS['__bcc_ph']['mail']]);
        }
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** A changed address ends the sign-up by itself, also when nothing was confirmed before it. */
    public function testAChangedAddressEndsTheSignup(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', 30 * self::DAY);

        AuthSupport::revokeEmailVerification(self::STALE);

        self::assertArrayNotHasKey(AuthSupport::META_WELCOME_DUE, $GLOBALS['__bcc_ph']['meta'][self::STALE]);
        self::assertSame(409, self::signup('alice', 'other@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** @return iterable<string, array{?string}> */
    public static function notTheMarker(): iterable
    {
        yield 'no marker (an account from before it existed)' => [null];
        yield 'an empty marker'                               => [''];
        yield 'a zero'                                        => ['0'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notTheMarker')]
    public function testAnUnconfirmedAccountWithoutTheSignupMarkerIsNeverReclaimed(?string $marker): void
    {
        self::pending(self::STALE, 'alice', 'typo@example.test', 400 * self::DAY);
        unset($GLOBALS['__bcc_ph']['meta'][self::STALE][AuthSupport::META_WELCOME_DUE]);
        if ($marker !== null) {
            $GLOBALS['__bcc_ph']['meta'][self::STALE][AuthSupport::META_WELCOME_DUE] = $marker;
        }

        self::assertSame(409, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame(409, self::signup('someone', 'typo@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** Its sign-up was finished when the wallet was linked, whatever its other records say. */
    public function testAnAccountCreatedWithAWalletIsNeverReclaimed(): void
    {
        self::pending(self::STALE, 'alice', 'typo@example.test', 400 * self::DAY);
        $GLOBALS['__bcc_ph']['meta'][self::STALE][AccountRecoveryService::META_SIGNUP_WALLET_LINK] = '7';

        self::assertSame(409, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame(409, self::signup('someone', 'typo@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** Whatever its records say: a deletion is permanent. */
    public function testAnAccountThatMayManageTheSiteIsNeverReclaimed(): void
    {
        self::pending(self::STALE, 'alice', 'typo@example.test', 30 * self::DAY);
        $GLOBALS['__bcc_ph']['users'][self::STALE]['caps'] = ['manage_options'];

        self::assertSame(409, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);
    }

    /** A sign-up made by the real route, never confirmed: it goes after seven days, and only then. */
    public function testARealSignupThatWasNeverConfirmedStillGoesAfterSevenDays(): void
    {
        self::signup('alice', 'typo@example.test');
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);

        $GLOBALS['__bcc_ph']['users'][$id]['registered'] = time() - 6 * self::DAY;
        self::assertSame(409, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_ph']['deleted']);

        $GLOBALS['__bcc_ph']['users'][$id]['registered'] = time() - 8 * self::DAY;
        self::assertSame(201, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame([$id], $GLOBALS['__bcc_ph']['deleted']);
    }

    // ── F-287 ────────────────────────────────────────────────────────────

    public function testAResetConfirmsAPendingEmailSignup(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', 2 * self::DAY);
        $GLOBALS['__bcc_ph']['transients']['bcc_otp_' . self::STALE] = 'pending-code-hash';
        $GLOBALS['__bcc_ph']['meta'][self::STALE][AuthSupport::META_WELCOME_DUE] = '1';

        self::assertSame(200, self::reset(self::STALE));

        self::assertSame('1', self::verified(self::STALE));
        self::assertArrayNotHasKey(AuthSupport::META_WELCOME_DUE, $GLOBALS['__bcc_ph']['meta'][self::STALE], 'this path sends no welcome, so none stays owed');
        self::assertArrayNotHasKey('bcc_otp_' . self::STALE, $GLOBALS['__bcc_ph']['transients'], 'the pending code is burned');
        self::assertContains('bcc_email_verified', $GLOBALS['__bcc_ph']['actions']);
    }

    public function testAResetDoesNotConfirmAWalletAccountsUnprovenEmail(): void
    {
        // The pre-hijack shape: a wallet account carrying an email someone
        // typed. The inbox owner can reset the password, but the account
        // must not become Google-linkable by that email.
        self::pending(self::STALE, 'alice', 'victim@example.test', 2 * self::DAY);
        $GLOBALS['__bcc_ph']['wallets'][self::STALE] = [(object) ['id' => 1]];

        self::assertSame(200, self::reset(self::STALE));

        self::assertSame('0', self::verified(self::STALE));
    }

    public function testAResetLeavesAnAlreadyConfirmedAccountAlone(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', 2 * self::DAY);
        $GLOBALS['__bcc_ph']['meta'][self::STALE][AuthSupport::META_EMAIL_VERIFIED] = '1';

        self::assertSame(200, self::reset(self::STALE));

        self::assertNotContains('bcc_email_verified', $GLOBALS['__bcc_ph']['actions']);
    }

    // ── breached passwords ───────────────────────────────────────────────

    public function testABreachedPasswordIsRefusedAtSignupAndNoAccountIsMade(): void
    {
        self::breached('correct horse battery');

        $out = self::signup('alice', 'alice@example.test');

        self::assertSame(422, $out['status']);
        self::assertSame('This password has appeared in a data breach; please choose a different one.', $out['message']);
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'no account');
        self::assertCount(1, $GLOBALS['__bcc_hibp']['calls']);
    }

    public function testATakenHandleCostsNoBreachLookup(): void
    {
        $GLOBALS['__bcc_ph']['users'][7] = ['email' => 'bob@example.test', 'login' => AuthSupport::deriveLogin('bob'), 'display' => 'bob'];
        $GLOBALS['__bcc_ph']['meta'][7]  = [HandleService::META_HANDLE => 'bob', AuthSupport::META_EMAIL_VERIFIED => '1'];

        self::assertSame(409, self::signup('bob', 'other@example.test')['status']);
        self::assertSame([], $GLOBALS['__bcc_hibp']['calls']);
    }

    public function testSignupStillWorksWhenTheBreachListIsDown(): void
    {
        $GLOBALS['__bcc_hibp']['response'] = new \WP_Error('http_request_failed', 'timed out');

        self::assertSame(201, self::signup('alice', 'alice@example.test')['status']);
        self::assertSame(['password_breach_check/unavailable'], $GLOBALS['__bcc_hibp']['metrics']);
    }

    public function testABreachedPasswordIsRefusedAtResetAndTheLinkStillWorks(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', self::DAY);
        $GLOBALS['__bcc_ph']['passwords'][self::STALE] = 'the old password';
        self::breached('a brand new password');

        self::assertSame(422, self::reset(self::STALE));
        self::assertSame('the old password', $GLOBALS['__bcc_ph']['passwords'][self::STALE], 'unchanged');
        self::assertSame('k-' . self::STALE, $GLOBALS['__bcc_ph']['reset_keys'][self::STALE] ?? null, 'the key is not spent');

        unset($GLOBALS['__bcc_hibp']['response']);
        self::assertSame(200, self::reset(self::STALE));
        self::assertSame('a brand new password', $GLOBALS['__bcc_ph']['passwords'][self::STALE]);
    }

    /**
     * F-508: the reset revokes the old sessions FIRST. When that write does
     * not land, nothing changes: 503, the old password stands, the key is
     * unspent, and the same link works once the store is back.
     */
    public function testAResetWhoseRevocationFailsChangesNothingAndTheLinkStillWorks(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', self::DAY);
        $GLOBALS['__bcc_ph']['passwords'][self::STALE] = 'the old password';
        $GLOBALS['__bcc_ph']['fail_update']['bcc_token_version'] = true;

        self::assertSame(503, self::reset(self::STALE));
        self::assertSame('the old password', $GLOBALS['__bcc_ph']['passwords'][self::STALE], 'unchanged');
        self::assertSame('k-' . self::STALE, $GLOBALS['__bcc_ph']['reset_keys'][self::STALE] ?? null, 'the key is not spent');
        self::assertNotContains('password_reset_completed', $GLOBALS['__bcc_ph']['audit'] ?? []);

        unset($GLOBALS['__bcc_ph']['fail_update']);
        self::assertSame(200, self::reset(self::STALE));
        self::assertSame('a brand new password', $GLOBALS['__bcc_ph']['passwords'][self::STALE]);
        self::assertSame('1', (string) ($GLOBALS['__bcc_ph']['meta'][self::STALE]['bcc_token_version'] ?? ''), 'revoked on the retry');
    }

    /** @return iterable<string, array{bool}> */
    public static function resetAccounts(): iterable
    {
        yield 'a pending email sign-up (the reset confirms it)' => [false];
        yield 'a wallet account (the reset does not confirm it)' => [true];
    }

    /**
     * A verify link signs its account in, so every completed reset voids the
     * links mailed before it, like the bearer tokens it revokes, whether or
     * not the reset confirms the address. A link mailed after it works.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('resetAccounts')]
    public function testAResetVoidsEveryVerifyLinkMailedBeforeIt(bool $walletLinked): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', self::DAY);
        if ($walletLinked) {
            $GLOBALS['__bcc_ph']['wallets'][self::STALE] = [(object) ['id' => 1]];
        }
        $before = self::mailLink(self::STALE);

        self::assertSame(200, self::reset(self::STALE));
        self::assertSame($walletLinked ? '0' : '1', self::verified(self::STALE), 'the confirmation rule is unchanged');

        self::assertNull(AuthSupport::consumeVerifyToken($before), 'a link mailed before the reset no longer works');
        self::assertSame(self::STALE, AuthSupport::consumeVerifyToken(self::mailLink(self::STALE)), 'a link mailed after it does');
    }

    /**
     * The void is written before the password, like the revocation: when it
     * does not land, nothing changes (503, the old password stands, the key
     * is unspent) and the links still work until a retry succeeds.
     */
    public function testAResetWhoseLinkVoidFailsChangesNothingAndTheLinkStillWorks(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', self::DAY);
        $GLOBALS['__bcc_ph']['passwords'][self::STALE] = 'the old password';
        $first  = self::mailLink(self::STALE);
        $second = self::mailLink(self::STALE);
        $GLOBALS['__bcc_ph']['fail_update'][AuthSupport::META_VERIFY_LINK_GEN] = true;

        self::assertSame(503, self::reset(self::STALE));
        self::assertContains(AuthSupport::META_VERIFY_LINK_GEN, $GLOBALS['__bcc_ph']['failed_updates'] ?? [], 'the fault must actually have fired');
        self::assertSame('the old password', $GLOBALS['__bcc_ph']['passwords'][self::STALE], 'unchanged');
        self::assertSame('k-' . self::STALE, $GLOBALS['__bcc_ph']['reset_keys'][self::STALE] ?? null, 'the key is not spent');
        self::assertSame('0', self::verified(self::STALE), 'not confirmed');
        self::assertNotContains('password_reset_completed', $GLOBALS['__bcc_ph']['audit'] ?? []);
        self::assertSame(self::STALE, AuthSupport::consumeVerifyToken($first), 'the links still work');

        unset($GLOBALS['__bcc_ph']['fail_update']);
        self::assertSame(200, self::reset(self::STALE));
        self::assertSame('a brand new password', $GLOBALS['__bcc_ph']['passwords'][self::STALE]);
        self::assertNull(AuthSupport::consumeVerifyToken($second), 'voided on the retry');
    }

    /** A verify link mailed to the account's address now; returns its token. */
    private static function mailLink(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        AuthSupport::storeVerifyToken($token, $userId, $GLOBALS['__bcc_ph']['users'][$userId]['email']);
        return $token;
    }

    public function testAnInvalidResetKeyCostsNoBreachLookup(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', self::DAY);
        $req = new \WP_REST_Request(['key' => 'wrong', 'login' => AuthSupport::deriveLogin('alice'), 'password' => 'a brand new password']);

        self::assertSame(400, (new PasswordAuthController())->resetPassword($req)->get_status());
        self::assertSame([], $GLOBALS['__bcc_hibp']['calls']);
    }

    // ── F-294: an identical sign-up retry is the same sign-up ────────────

    public function testAnIdenticalRetryGetsTheSame201AndNoSecondAccountOrMail(): void
    {
        self::assertSame(201, self::signup('dana', 'dana@example.test')['status']);
        $users = count($GLOBALS['__bcc_ph']['users']);
        $mails = count($GLOBALS['__bcc_ph']['mail']);

        self::assertSame(201, self::signup('dana', 'dana@example.test')['status'], 'the double submit');

        self::assertCount($users, $GLOBALS['__bcc_ph']['users'], 'no second account');
        self::assertCount($mails, $GLOBALS['__bcc_ph']['mail'], 'no second mail');
    }

    /** A password sign-up starts unproven with the welcome owed, and the code that finishes it sends it once. */
    public function testPasswordSignupStartsUnprovenWithTheWelcomeOwed(): void
    {
        self::assertSame(201, self::signup('erin', 'erin@example.test')['status']);
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);

        self::assertSame('0', $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED] ?? null);
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_WELCOME_DUE] ?? null);
    }

    public function testAnAccountMadeWithoutAPasswordIsNeverTreatedAsARetry(): void
    {
        self::signup('dana', 'dana@example.test');
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);
        $GLOBALS['__bcc_ph']['meta'][$id][AccountRecoveryService::META_HAS_PASSWORD] = '0';

        self::assertSame(409, self::signup('dana', 'dana@example.test')['status']);
    }

    public function testADifferentPasswordIsADifferentSignup(): void
    {
        self::signup('dana', 'dana@example.test');

        self::assertSame(409, self::signup('dana', 'dana@example.test', 'another password entirely')['status']);
    }

    public function testADifferentHandleIsADifferentSignup(): void
    {
        self::signup('dana', 'dana@example.test');

        $retry = self::signup('dana2', 'dana@example.test');
        self::assertSame(409, $retry['status']);
        self::assertStringStartsWith('An account with that email already exists.', $retry['message']);
    }

    public function testARetryAfterTenMinutesIsNoLongerTheSameSignup(): void
    {
        self::signup('dana', 'dana@example.test');
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);
        $GLOBALS['__bcc_ph']['users'][$id]['registered'] = time() - 11 * 60;

        self::assertSame(409, self::signup('dana', 'dana@example.test')['status']);
    }

    public function testAConfirmedAccountIsNeverTreatedAsARetry(): void
    {
        self::signup('dana', 'dana@example.test');
        $id = (int) array_key_last($GLOBALS['__bcc_ph']['users']);
        $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED] = '1';

        self::assertSame(409, self::signup('dana', 'dana@example.test')['status']);
    }

    // ── F-294: the reset email says the newest link wins ─────────────────

    public function testTheResetEmailSaysOnlyTheMostRecentLinkWorks(): void
    {
        self::pending(self::STALE, 'alice', 'alice@example.test', 2 * self::DAY);

        \BCC\Trust\Core\Services\AuthMailer::sendPasswordResetEmail(self::STALE, 'alice@example.test', 'https://app.example.test/reset-password?key=k');

        self::assertCount(1, $GLOBALS['__bcc_ph']['mail']);
        self::assertStringContainsString('Only the most recent link works', (string) $GLOBALS['__bcc_ph']['mail'][0]['html']);
    }

    // ── F-458: the reserved placeholder domain is never a typed address ──

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function typedAddresses(): iterable
    {
        yield 'a real address'                   => ['alice@example.test', true];
        yield 'the reserved domain'              => ['alice@' . AccountRecoveryService::PLACEHOLDER_EMAIL_DOMAIN, false];
        yield 'the reserved domain, any case'    => ['alice@NoReply.BCC.Local', false];
        yield 'a subdomain is a different domain' => ['alice@x.noreply.bcc.local.example.test', true];
        yield 'not an address'                   => ['not-an-email', false];
        yield 'empty'                            => ['', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typedAddresses')]
    public function testTheSharedRuleForATypedAddress(string $email, bool $usable): void
    {
        self::assertSame($usable, AccountRecoveryService::isUsableEmail($email));
    }

    public function testPasswordSignupRefusesAnAddressOnTheReservedDomain(): void
    {
        $out = self::signup('alice', 'alice@NoReply.BCC.Local');

        self::assertSame(400, $out['status']);
        self::assertSame('A valid email is required.', $out['message'], 'the same answer as any unusable address');
        self::assertSame([], $GLOBALS['__bcc_ph']['users'], 'no account');
    }
}
