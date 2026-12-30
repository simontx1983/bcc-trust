<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\EmailVerificationController;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Account pre-hijack via an unverified email (wallet signup → Google link).
 *
 * The attack: sign up with a wallet, typing the victim's address as the
 * account email. Wallet signup used to mark that address verified ('1'), and
 * oauthLogin() links a Google sign-in into an existing account by email
 * whenever the flag is not '0'. So the victim's first Google sign-in landed
 * inside the attacker's account — attacker keeps wallet access.
 *
 * Pinned here, running the REAL oauthLogin (signed bridge gate included),
 * resendVerification, verifyEmail and the AuthSupport/AuthMailer helpers:
 *   - the attack sequence ends with NO link and NO JWT for that account;
 *   - once the inbox owner verifies (OTP from the mail), Google DOES link;
 *   - link-by-email requires exactly '1': '0', '' and junk fail closed;
 *   - resend serves '0' and legacy '' accounts, never '1' or placeholders;
 *   - beginEmailVerification is the one OTP+token+mail sequence, and every
 *     caller uses it (password signup, X signup, wallet signup, resend);
 *   - the mail tells a non-owner to ignore it.
 *
 * ## Isolation
 * Subprocess-only; setUp() pulls in tests/Stubs/account-prehijack-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountPreHijackTest extends TestCase
{
    private const VICTIM   = 'victim@gmail.com';
    private const ATTACKER = 10;
    private const OWNER    = 20;
    private const ROOT     = __DIR__ . '/../../app/Domain/Core/REST/Auth/';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/OAuthIdentityReads.php';
        require_once __DIR__ . '/../Stubs/current-user-stub.php';
        $GLOBALS['__bcc_ph'] = [
            'users'      => [],
            'meta'       => [],
            'transients' => [],
            'mail'       => [],
            'actions'    => [],
        ];
        // A successful sign-in resolves in_good_standing through the trust
        // repository, which fails OPEN on any Throwable (AuthSupport::
        // resolveInGoodStanding). A $wpdb double that throws on every query
        // exercises exactly that branch without a database.
        $GLOBALS['wpdb'] = new class {
            use \BCC\Trust\Core\Tests\Stubs\OAuthIdentityReads;

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    private static function addUser(int $id, string $email, ?string $flag): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => $email, 'login' => 'u' . $id, 'display' => 'User ' . $id];
        $GLOBALS['__bcc_ph']['meta'][$id]  = ['bcc_handle' => 'handle' . $id];
        if ($flag !== null) {
            $GLOBALS['__bcc_ph']['meta'][$id][AuthSupport::META_EMAIL_VERIFIED] = $flag;
        }
    }

    /** @return array<string, mixed> */
    private static function googleSignIn(
        string $email,
        string $providerId = 'google-sub-victim',
        mixed $emailVerified = true,
        string $provider = 'google'
    ): array {
        // Default: a Google email the provider VERIFIED (the bridge says so
        // explicitly) — so the account-side gate is what each case exercises.
        $params = ['provider' => $provider, 'provider_id' => $providerId, 'email' => $email, 'display_name' => 'Victim'];
        if ($emailVerified !== null) {
            $params['email_verified'] = $emailVerified;
        }
        $req    = new \WP_REST_Request($params);
        $ts     = (string) time();
        $nonce  = bin2hex(random_bytes(8));
        $req->set_header('x-bcc-oauth-timestamp', $ts);
        $req->set_header('x-bcc-oauth-nonce', $nonce);
        $req->set_header(
            'x-bcc-oauth-signature',
            hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $req->get_body(), (string) BCC_OAUTH_BRIDGE_SECRET)
        );

        $res = (new OAuthController())->oauthLogin($req);
        self::assertSame(200, $res->get_status(), 'the signed bridge request must pass the gate');
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertIsArray($data['data']);
        return $data['data'];
    }

    private static function oauthLink(int $userId): string
    {
        return (string) ($GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_OAUTH_PREFIX . 'google'] ?? '');
    }

    private static function flag(int $userId): string
    {
        return (string) ($GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_EMAIL_VERIFIED] ?? '');
    }

    /** @return list<array{to: string, subject: string, html: string}> */
    private static function mail(): array
    {
        return $GLOBALS['__bcc_ph']['mail'];
    }

    private static function otpFrom(string $html): string
    {
        self::assertSame(1, preg_match('/>\s*(\d{6})\s*</', $html, $m), 'the mail carries a 6-digit code');
        return $m[1];
    }

    private static function src(string $file): string
    {
        $s = file_get_contents(self::ROOT . $file);
        self::assertIsString($s);
        // Drop comments so prose mentioning a call cannot satisfy an assertion.
        $out = '';
        foreach (token_get_all($s) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($t) ? $t[1] : $t;
        }
        return $out;
    }

    // ── the attack ──────────────────────────────────────────────────────

    public function testWalletSignupWithAVictimAddressIsNeverLinkedByGoogleSignIn(): void
    {
        // Attacker's wallet signup, victim's address typed as the account email.
        self::addUser(self::ATTACKER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::ATTACKER, self::VICTIM);

        self::assertSame('0', self::flag(self::ATTACKER), 'a wallet signature does not verify an inbox');

        // Victim's first Google sign-in with that address.
        $data = self::googleSignIn(self::VICTIM);

        self::assertArrayNotHasKey('token', $data, 'NO JWT for the attacker account');
        self::assertArrayNotHasKey('user_id', $data);
        self::assertSame('handle_required', $data['status'] ?? null, 'falls through to the new-account path');
        self::assertSame('', self::oauthLink(self::ATTACKER), 'NO Google link written onto the attacker account');
        self::assertNotContains('bcc_user_login', $GLOBALS['__bcc_ph']['actions']);
    }

    public function testOnceTheInboxOwnerVerifiesGoogleSignInLinks(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);
        self::assertCount(1, self::mail());

        // The inbox owner enters the code from the mail.
        $code = self::otpFrom(self::mail()[0]['html']);
        $res  = (new EmailVerificationController())->verifyEmail(
            new \WP_REST_Request(['email' => self::VICTIM, 'code' => $code])
        );
        self::assertSame(200, $res->get_status());
        self::assertSame('1', self::flag(self::OWNER));

        $data = self::googleSignIn(self::VICTIM);

        self::assertSame(self::OWNER, $data['user_id'] ?? null);
        self::assertIsString($data['token'] ?? null);
        self::assertSame('google-sub-victim', self::oauthLink(self::OWNER));
    }

    /** @return array<string, array{0: ?string}> */
    public static function unprovenStarts(): array
    {
        return [
            "waiting for its code ('0')" => ['0'],
            'from before the flag'       => [null],
        ];
    }

    /**
     * GET /wallets reads `email_confirmed` straight from the account's own record on every
     * request (the response is no-store, no cache or generation counter sits on the path), so
     * the answer changes the moment the verify call returns: the Settings row disappears
     * without a reload.
     */
    #[DataProvider('unprovenStarts')]
    public function testEmailConfirmedIsTrueTheMomentTheCodeIsAccepted(?string $start): void
    {
        self::addUser(self::OWNER, self::VICTIM, $start);
        (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => self::VICTIM]));
        self::assertCount(1, self::mail());
        self::assertFalse(\BCC\Trust\Core\Services\AccountRecoveryService::emailConfirmed(self::OWNER), 'control: not confirmed yet');

        $res = (new EmailVerificationController())->verifyEmail(
            new \WP_REST_Request(['email' => self::VICTIM, 'code' => self::otpFrom(self::mail()[0]['html'])])
        );

        self::assertSame(200, $res->get_status());
        self::assertTrue(\BCC\Trust\Core\Services\AccountRecoveryService::emailConfirmed(self::OWNER));
    }

    // ── the welcome mail goes to a new sign-up, once, and to nobody else ──

    /** @return list<string> subjects of the welcome mails sent so far */
    private static function welcomeMails(): array
    {
        return array_values(array_filter(
            array_map(static fn (array $m): string => (string) $m['subject'], self::mail()),
            static fn (string $subject): bool => str_starts_with($subject, 'Welcome to ')
        ));
    }

    private static function verifyWithTheLatestCode(): \WP_REST_Response
    {
        $codes = array_values(array_filter(self::mail(), static fn (array $m): bool => !str_starts_with((string) $m['subject'], 'Welcome to ')));

        return (new EmailVerificationController())->verifyEmail(
            new \WP_REST_Request(['email' => self::VICTIM, 'code' => self::otpFrom((string) end($codes)['html'])])
        );
    }

    public function testTheCodeThatFinishesANewSignUpSendsTheWelcomeOnce(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);
        self::assertSame([], self::welcomeMails(), 'nothing before the code');

        self::assertSame(200, self::verifyWithTheLatestCode()->get_status());
        self::assertCount(1, self::welcomeMails());

        // The same finish again (a second verify) sends nothing.
        AuthSupport::finalizeVerification(self::OWNER);
        self::assertCount(1, self::welcomeMails());
    }

    /** The wallet sign-up's own start: '0' and the welcome owed, for a typed address and for a placeholder alike. */
    public function testAWalletSignUpStartsUnprovenWithTheWelcomeOwed(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);
        self::assertSame('0', self::flag(self::OWNER));
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_WELCOME_DUE] ?? null);

        $placeholder = 'wallet-abc@' . \BCC\Trust\Core\Services\AccountRecoveryService::PLACEHOLDER_EMAIL_DOMAIN;
        self::addUser(self::ATTACKER, $placeholder, null);
        AuthSupport::startWalletSignupEmailVerification(self::ATTACKER, $placeholder);
        self::assertSame('0', self::flag(self::ATTACKER));
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][self::ATTACKER][AuthSupport::META_WELCOME_DUE] ?? null, 'owed even though no code was mailed');
        self::assertCount(1, self::mail(), 'only the typed address got a code');
    }

    /**
     * ⭐ Two codes finishing the same sign-up at once: the key is claimed by the delete's own answer,
     * so the request whose delete removed nothing (the other one got there first) sends no welcome.
     */
    public function testARequestThatLostTheClaimOnTheWelcomeKeySendsNothing(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);
        $GLOBALS['__bcc_ph']['delete_lost'][AuthSupport::META_WELCOME_DUE] = true;

        self::assertSame(200, self::verifyWithTheLatestCode()->get_status(), 'the verification itself still succeeds');

        self::assertSame('1', self::flag(self::OWNER));
        self::assertSame([], self::welcomeMails());
    }

    /** The wallet controller's two calls, in order: the sign-up is marked before the wallet link, the code is mailed after it. */
    public function testTheWalletSignUpControllerMarksTheSignUpBeforeTheLinkAndMailsAfterIt(): void
    {
        $wallet = self::src('WalletAuthController.php');
        $mark   = strpos($wallet, 'AuthSupport::markSignupAwaitingEmail($userIdInt)');
        $link   = strpos($wallet, '->linkWallet(');
        $mail   = strpos($wallet, 'AuthSupport::startWalletSignupEmailVerification(');

        self::assertNotFalse($mark);
        self::assertNotFalse($link);
        self::assertNotFalse($mail);
        self::assertLessThan($link, $mark, 'marked before the link is written');
        self::assertLessThan($mail, $link, 'mailed only after the link committed');
    }

    public function testAStaleWelcomeKeyOnAnAlreadyProvenAccountSendsNothing(): void
    {
        self::addUser(self::OWNER, self::VICTIM, '1');
        $GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_WELCOME_DUE] = '1';

        AuthSupport::finalizeVerification(self::OWNER);

        self::assertSame([], self::welcomeMails());
        self::assertArrayNotHasKey(AuthSupport::META_WELCOME_DUE, $GLOBALS['__bcc_ph']['meta'][self::OWNER]);
    }

    public function testAMemberFromBeforeTheFlagConfirmingTheirAddressGetsNoWelcome(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null); // no marker: a legacy account
        (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => self::VICTIM]));

        self::assertSame(200, self::verifyWithTheLatestCode()->get_status());

        self::assertSame('1', self::flag(self::OWNER), 'confirmed');
        self::assertSame([], self::welcomeMails());
    }

    public function testConfirmingAgainAfterAnAddressChangeOutsideBccSendsNoSecondWelcome(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);
        self::verifyWithTheLatestCode();
        self::assertCount(1, self::welcomeMails());

        AuthSupport::revokeEmailVerification(self::OWNER);   // user_email changed in wp-admin: '0' again
        (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => self::VICTIM]));
        self::assertSame(200, self::verifyWithTheLatestCode()->get_status());

        self::assertCount(1, self::welcomeMails(), 'one welcome in the account\'s life');
    }

    public function testAnAddressChangeOutsideBccBeforeTheFirstCodeEndsTheSignUpWelcome(): void
    {
        self::addUser(self::OWNER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::OWNER, self::VICTIM);

        AuthSupport::revokeEmailVerification(self::OWNER);
        (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => self::VICTIM]));
        self::verifyWithTheLatestCode();

        self::assertSame([], self::welcomeMails(), 'the address is no longer the one the sign-up typed');
    }

    // ── revocation: sessions that predate the event must not survive ────

    private static function decodeError(string $token): ?string
    {
        $r = JwtToken::decode($token);
        return $r['ok'] ? null : $r['error'];
    }

    public function testFirstLinkByEmailRevokesEveryEarlierToken(): void
    {
        self::addUser(self::OWNER, self::VICTIM, '1');
        $before = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);
        self::assertNull(self::decodeError($before), 'control: valid before the link');

        $data = self::googleSignIn(self::VICTIM);

        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($before), 'a pre-link token is dead');
        self::assertIsString($data['token'] ?? null);
        self::assertNull(self::decodeError((string) $data['token']), "the caller's fresh token works");
    }

    public function testProviderIdSignInDoesNotRevoke(): void
    {
        self::addUser(self::OWNER, self::VICTIM, '1');
        self::googleSignIn(self::VICTIM);                    // first sign-in links (and revokes)
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);

        self::googleSignIn(self::VICTIM);                    // matched by provider id, no new link

        self::assertNull(self::decodeError($session), 'a routine sign-in must not log the user out elsewhere');
    }

    public function testEmailVerificationRevokesEveryEarlierToken(): void
    {
        // Pre-hijack: the account creator holds a session from signup.
        self::addUser(self::ATTACKER, self::VICTIM, null);
        AuthSupport::startWalletSignupEmailVerification(self::ATTACKER, self::VICTIM);
        $creatorSession = JwtToken::encode(self::ATTACKER, 'handle' . self::ATTACKER);
        self::assertNull(self::decodeError($creatorSession), 'control: valid before verification');

        // The inbox owner verifies.
        $res = (new EmailVerificationController())->verifyEmail(
            new \WP_REST_Request(['email' => self::VICTIM, 'code' => self::otpFrom(self::mail()[0]['html'])])
        );
        $data = $res->get_data();
        self::assertIsArray($data);

        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($creatorSession), 'the pre-verification session is dead');
        self::assertNull(self::decodeError((string) ($data['data']['token'] ?? '')), "the verifier's fresh token works");
        self::assertSame([], $GLOBALS['__bcc_ph']['auth_cookies'] ?? [], 'a bearer token only: no WordPress auth cookie (H3)');
    }

    /** @return array<string, array{0: ?string, 1: bool}> */
    public static function flagCases(): array
    {
        return [
            "'1' verified links"         => ['1', true],
            "'0' pending does not"       => ['0', false],
            "'' legacy does not"         => ['', false],
            'missing meta does not'      => [null, false],
            "junk 'yes' does not"        => ['yes', false],
            "' 1' (not exact) does not"  => [' 1', false],
        ];
    }

    #[DataProvider('flagCases')]
    public function testLinkByEmailRequiresExactlyVerified(?string $flag, bool $links): void
    {
        self::addUser(self::OWNER, self::VICTIM, $flag);

        $data = self::googleSignIn(self::VICTIM);

        self::assertSame($links, isset($data['token']));
        self::assertSame($links ? 'google-sub-victim' : '', self::oauthLink(self::OWNER));
        self::assertSame($links, AuthSupport::mayLinkOauthByEmail((string) $flag));
    }

    // ── the PROVIDER must have verified the email, explicitly ───────────

    /** @return array<string, array{0: mixed, 1: string, 2: bool}> */
    public static function providerClaimCases(): array
    {
        return [
            'google + email_verified true links'   => [true, 'google', true],
            'google, no email_verified field'      => [null, 'google', false],
            'google, email_verified false'         => [false, 'google', false],
            'google, email_verified "true" string' => ['true', 'google', false],
            'google, email_verified 1'             => [1, 'google', false],
            'twitter claiming true'                => [true, 'twitter', false],
            'github + email_verified true links'   => [true, 'github', true],
            'github, no email_verified field'      => [null, 'github', false],
            'github, email_verified false'         => [false, 'github', false],
            'github, email_verified "true" string' => ['true', 'github', false],
            'github, email_verified 1'             => [1, 'github', false],
        ];
    }

    #[DataProvider('providerClaimCases')]
    public function testLinkByEmailRequiresAnExplicitProviderVerification(mixed $claim, string $provider, bool $links): void
    {
        // A verified account — so only the provider-side claim decides.
        self::addUser(self::OWNER, self::VICTIM, '1');

        $data = self::googleSignIn(self::VICTIM, 'sub-claim', $claim, $provider);

        self::assertSame($links, isset($data['token']));
        self::assertSame(
            $links ? 'sub-claim' : '',
            (string) ($GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_OAUTH_PREFIX . $provider] ?? '')
        );
    }

    // ── GitHub sign-in: the identity rule (two stores, one rule) ────────

    /** The raw response of a signed bridge call, whatever its status. */
    private static function signInRes(string $provider, string $providerId, string $email = '', mixed $emailVerified = null): \WP_REST_Response
    {
        $params = ['provider' => $provider, 'provider_id' => $providerId, 'email' => $email, 'display_name' => 'Member'];
        if ($emailVerified !== null) {
            $params['email_verified'] = $emailVerified;
        }
        $req   = new \WP_REST_Request($params);
        $ts    = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $req->set_header('x-bcc-oauth-timestamp', $ts);
        $req->set_header('x-bcc-oauth-nonce', $nonce);
        $req->set_header(
            'x-bcc-oauth-signature',
            hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $req->get_body(), (string) BCC_OAUTH_BRIDGE_SECRET)
        );
        return (new OAuthController())->oauthLogin($req);
    }

    private static function link(int $userId, string $provider, string $providerId): void
    {
        $GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_OAUTH_PREFIX . $provider] = $providerId;
    }

    /** @return list<array{string, array<string, mixed>}> */
    private static function audits(string $message): array
    {
        return array_values(array_filter(
            $GLOBALS['__bcc_ph']['audit_log'] ?? [],
            static fn (array $e): bool => $e[0] === $message
        ));
    }

    public function testAProviderOutsideTheAllowlistIsRefused(): void
    {
        self::assertSame(400, self::signInRes('gitlab', '77', 'a@b.co', true)->get_status());
    }

    public function testAGitHubSignInLinkSignsTheMemberIn(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'github', '4242');

        $res = self::signInRes('github', '4242');

        self::assertSame(200, $res->get_status());
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertSame(self::OWNER, $data['data']['user_id']);
    }

    public function testAnUnverifiedGitHubEmailNeverLinksAnExistingAccount(): void
    {
        self::addUser(self::OWNER, self::VICTIM, '1');

        // Absent, false and look-alike claims: a new account is offered, nothing is linked.
        foreach ([null, false, 'true', 1] as $claim) {
            $res  = self::signInRes('github', '9001', self::VICTIM, $claim);
            $data = $res->get_data();
            self::assertIsArray($data);
            self::assertSame('handle_required', $data['data']['status'] ?? null);
        }
        self::assertSame('', (string) ($GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_OAUTH_PREFIX . 'github'] ?? ''));
    }

    public function testAVerifiedGitHubEmailLinksOnlyAProvenAccount(): void
    {
        self::addUser(self::ATTACKER, self::VICTIM, '0');

        $res  = self::signInRes('github', '9001', self::VICTIM, true);
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertSame('handle_required', $data['data']['status'] ?? null, 'a pending (0) account is never linked');
        self::assertArrayNotHasKey(AuthSupport::META_OAUTH_PREFIX . 'github', $GLOBALS['__bcc_ph']['meta'][self::ATTACKER]);

        self::addUser(self::OWNER, 'proven@example.test', '1');
        self::assertSame(200, self::signInRes('github', '9002', 'proven@example.test', true)->get_status());
        self::assertSame('9002', (string) $GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_OAUTH_PREFIX . 'github']);
    }

    public function testAConnectionMadeByTheGuardedStepSignsItsMemberIn(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::OWNER];

        $res = self::signInRes('github', '4242');

        self::assertSame(200, $res->get_status());
        self::assertSame(1, $GLOBALS['__bcc_ph']['conn_reads']);
    }

    public function testTheConnectionStoreIsNotReadForAPlaceholderOrNonNumericId(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::OWNER];

        foreach (['x_9999', 'user_77', '0', '007', '12ab'] as $id) {
            $data = self::signInRes('twitter', $id)->get_data();
            self::assertIsArray($data);
            self::assertSame('handle_required', $data['data']['status'] ?? null, $id);
        }
        self::assertArrayNotHasKey('conn_reads', $GLOBALS['__bcc_ph']);
    }

    public function testGoogleNeverReadsTheConnectionStore(): void
    {
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::OWNER];

        self::signInRes('google', '123456');

        self::assertArrayNotHasKey('conn_reads', $GLOBALS['__bcc_ph']);
    }

    public function testTwoMembersHoldingOneIdentityIsRefusedAndAudited(): void
    {
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::ATTACKER, 'github', '4242');
        self::link(self::OWNER, 'github', '4242');

        $res = self::signInRes('github', '4242');

        self::assertSame(409, $res->get_status());
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertArrayNotHasKey('token', (array) ($data['data'] ?? []));
        self::assertStringNotContainsString('4242', (string) json_encode($data), 'the answer is generic');
        $audit = self::audits('oauth_identity_ambiguous');
        self::assertCount(1, $audit);
        self::assertSame([self::ATTACKER, self::OWNER], $audit[0][1]['user_ids']);
        self::assertStringNotContainsString('4242', (string) $audit[0][1]['identity_hash']);
        // Nothing moved or removed.
        self::assertSame('4242', self::linkOf(self::ATTACKER, 'github'));
        self::assertSame('4242', self::linkOf(self::OWNER, 'github'));
    }

    public function testALinkOnOneMemberAndAConnectionOnAnotherIsRefused(): void
    {
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::ATTACKER, 'github', '4242');
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::OWNER];

        self::assertSame(409, self::signInRes('github', '4242')->get_status());
        self::assertCount(1, self::audits('oauth_identity_ambiguous'));
    }

    public function testALinkAndAConnectionOnTheSameMemberIsOneHolder(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'github', '4242');
        $GLOBALS['__bcc_ph']['conn_holders'] = [self::OWNER];

        self::assertSame(200, self::signInRes('github', '4242')->get_status());
        self::assertSame([], self::audits('oauth_identity_ambiguous'));
    }

    public function testAConnectionStoreThatCannotBeReadRefusesWithRetry(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'github', '4242');
        $GLOBALS['__bcc_ph']['conn_error'] = true;

        $res = self::signInRes('github', '4242');

        self::assertSame(503, $res->get_status(), 'unknown is never a sign-in');
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertArrayNotHasKey('token', (array) ($data['data'] ?? []));
    }

    public function testASignInLinkThatCannotBeReadRefusesWithRetry(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'google', 'g-1');
        $GLOBALS['__bcc_ph']['link_error'] = true;

        // Google has no connection store: this is the only read that can tell.
        $res = self::signInRes('google', 'g-1', 'new@example.test', true);

        self::assertSame(503, $res->get_status(), 'unknown is never "nobody has it"');
        self::assertSame('bcc_unavailable', self::errorOf($res)['code']);
    }

    // ── an account a former member has disconnected ──

    /** @return array<string, array{string, string, mixed}> */
    public static function signInsByAnotherPerson(): array
    {
        return [
            'nobody has that email'           => ['github', 'new@example.test', true],
            'the email of another account'    => ['github', 'o@example.test', true],
            'X, which sends no email'         => ['twitter', '', null],
        ];
    }

    #[DataProvider('signInsByAnotherPerson')]
    public function testASuspendedMembersDisconnectedAccountOpensNoOtherAccount(string $provider, string $email, mixed $claim): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_former']  = [self::ATTACKER];
        $GLOBALS['__bcc_susp'][self::ATTACKER] = true;

        $res = self::signInRes($provider, '4242', $email, $claim);

        self::assertSame(409, $res->get_status());
        self::assertSame(
            ['bcc_conflict', 'That account is already linked to a member. Sign in to that member first.'],
            [self::errorOf($res)['code'], self::errorOf($res)['message']],
            'the same answer as for any account that is taken'
        );
        self::assertSame('', self::linkOf(self::OWNER, $provider));
        self::assertArrayNotHasKey('released', $GLOBALS['__bcc_ph']);

        $GLOBALS['__bcc_susp'][self::ATTACKER] = null; // can't be read
        $res = self::signInRes($provider, '4242', $email, $claim);
        self::assertSame(503, $res->get_status());
        self::assertSame('', self::linkOf(self::OWNER, $provider));
    }

    public function testADisconnectedAccountIsOfferedANewOneOrLinkedByItsProvenEmail(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_former'] = [self::ATTACKER];

        $data = self::signInRes('github', '4242', 'new@example.test', true)->get_data();
        self::assertIsArray($data);
        self::assertSame('handle_required', $data['data']['status'] ?? null);
        self::assertArrayNotHasKey('released', $GLOBALS['__bcc_ph'], 'nothing is given up before there is an account');

        self::assertSame(200, self::signInRes('github', '4242', 'o@example.test', true)->get_status());
        self::assertSame('4242', self::linkOf(self::OWNER, 'github'));
        self::assertSame([self::ATTACKER], $GLOBALS['__bcc_ph']['released']);
    }

    public function testASuspendedMemberStillSignsInToTheirOwnAccount(): void
    {
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_susp'][self::ATTACKER] = true;
        self::link(self::ATTACKER, 'github', '4242'); // made with it, disconnected later
        $GLOBALS['__bcc_ph']['conn_former'] = [self::ATTACKER];

        $data = self::signInRes('github', '4242')->get_data();
        self::assertIsArray($data);
        self::assertSame([self::ATTACKER, true], [$data['data']['user_id'], $data['data']['suspended']]);
    }

    // ── connected GitHub earlier (a row with no marker), then "Continue with GitHub" ──

    /** @return array<string, mixed> */
    private static function errorOf(\WP_REST_Response $res): array
    {
        $body = $res->get_data();
        self::assertIsArray($body);
        return (array) ($body['error'] ?? []);
    }

    public function testAnEarlierConnectionWithNoMarkerAndAProvenEmailSignsInToTheSameAccount(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_rows'] = [self::OWNER]; // connected before the marker; does not sign in alone

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(200, $res->get_status());
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertSame(self::OWNER, $data['data']['user_id'], 'the same account, not a second one');
        self::assertSame('4242', self::linkOf(self::OWNER, 'github'));
    }

    /** @return array<string, array{string, mixed, ?string}> */
    public static function emailsThatDoNotProveTheOwner(): array
    {
        return [
            'email not verified by GitHub' => ['o@example.test', false, '1'],
            'no email sent'                => ['', null, '1'],
            'email matches no account'     => ['stranger@example.test', true, '1'],
            'account email not proven'     => ['o@example.test', true, '0'],
        ];
    }

    #[DataProvider('emailsThatDoNotProveTheOwner')]
    public function testAnEarlierConnectionWithNoMarkerAndNoProofIsRefusedAndOffersNoSecondAccount(string $email, mixed $claim, ?string $flag): void
    {
        self::addUser(self::OWNER, 'o@example.test', $flag);
        $GLOBALS['__bcc_ph']['conn_rows'] = [self::OWNER];

        $res = self::signInRes('github', '4242', $email, $claim);

        self::assertSame(409, $res->get_status());
        self::assertSame('bcc_conflict', self::errorOf($res)['code'] ?? null);
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertStringNotContainsString('provider_token', (string) json_encode($data), 'no second account is offered');
        self::assertStringNotContainsString((string) self::OWNER, (string) json_encode($data), 'the member is not named');
        self::assertSame('', self::linkOf(self::OWNER, 'github'), 'nothing is linked');
        self::assertSame([], $GLOBALS['__bcc_ph']['transients'] ? array_filter(array_keys($GLOBALS['__bcc_ph']['transients']), static fn ($k): bool => str_starts_with((string) $k, 'bcc_oauth_pt_')) : []);
    }

    public function testAnEarlierConnectionOnAnotherMemberBlocksTheEmailLink(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_rows'] = [self::ATTACKER]; // the connection is theirs, the proven email is another's

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(409, $res->get_status());
        self::assertSame('', self::linkOf(self::OWNER, 'github'));
        self::assertSame('', self::linkOf(self::ATTACKER, 'github'));
    }

    public function testAnEarlierConnectionAndAnotherClaimantTakenInsideTheLockIsAmbiguous(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_rows'] = [self::OWNER];
        // While this request waits for the lock, another member takes the identity as well.
        $GLOBALS['__bcc_ph']['on_acquire'] = static function (string $key): void {
            unset($GLOBALS['__bcc_ph']['on_acquire']);
            self::link(self::ATTACKER, 'github', '4242');
        };

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(409, $res->get_status());
        self::assertSame('', self::linkOf(self::OWNER, 'github'));
        self::assertCount(1, self::audits('oauth_identity_ambiguous'));
    }

    // ── members are told when a sign-in method is added ─────────────────

    /** @return list<array{to: string, subject: string, body: string}> */
    private static function securityMail(): array
    {
        return $GLOBALS['__bcc_ph']['security_mail'] ?? [];
    }

    public function testTheFirstLinkByEmailTellsTheMemberOnce(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');

        self::assertSame(200, self::signInRes('github', '4242', 'o@example.test', true)->get_status());

        self::assertCount(1, self::securityMail());
        $mail = self::securityMail()[0];
        self::assertSame('o@example.test', $mail['to']);
        self::assertStringContainsString('A new way to sign in was added to your account', $mail['subject']);
        self::assertStringContainsString('sign in with GitHub', $mail['body']);
        self::assertStringNotContainsString('remove the connection', $mail['body'], 'an email-match link has no setting to remove it under');
        self::assertStringNotContainsString('4242', $mail['body'], 'no provider account id');
    }

    public function testAPlainSignInWithAnExistingLinkSendsNothing(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'github', '4242');

        self::signInRes('github', '4242', 'o@example.test', true);
        self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame([], self::securityMail());
    }

    public function testASecondSignInAfterTheFirstLinkSendsNoSecondMail(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');

        self::signInRes('github', '4242', 'o@example.test', true);
        self::signInRes('github', '4242', 'o@example.test', true);

        self::assertCount(1, self::securityMail());
    }

    public function testNothingIsSentWhenTheLinkIsRefused(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '0');
        self::signInRes('github', '4242', 'o@example.test', true);

        self::addUser(self::ATTACKER, 'a@example.test', '1');
        $GLOBALS['__bcc_ph']['conn_rows'] = [self::OWNER];
        self::signInRes('github', '4242', 'a@example.test', true);

        self::assertSame([], self::securityMail());
    }

    /** @return array<string, array{string}> */
    public static function mailerFailures(): array
    {
        return ['send fails' => ['wp_mail_fail'], 'mailer throws' => ['wp_mail_throws']];
    }

    #[DataProvider('mailerFailures')]
    public function testAFailingMailerLeavesTheSignInAndTheLinkIntact(string $failure): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        $GLOBALS['__bcc_ph'][$failure] = true;

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(200, $res->get_status());
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertNotEmpty($data['data']['token']);
        self::assertSame('4242', self::linkOf(self::OWNER, 'github'));
    }

    public function testTheEmailLinkLooksAgainInsideTheIdentityLock(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::addUser(self::ATTACKER, 'a@example.test', '1');
        // While this request waits for the lock, another one takes the identity.
        $GLOBALS['__bcc_ph']['on_acquire'] = static function (string $key): void {
            unset($GLOBALS['__bcc_ph']['on_acquire']);
            self::link(self::ATTACKER, 'github', '4242');
        };

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(409, $res->get_status());
        self::assertSame('', self::linkOf(self::OWNER, 'github'), 'nothing was linked into the second account');
        self::assertSame('4242', self::linkOf(self::ATTACKER, 'github'));
        $locks = $GLOBALS['__bcc_ph']['locks'];
        self::assertStringStartsWith('acquire:bcc_oauth_id_', $locks[0]);
        self::assertSame(str_replace('acquire:', 'release:', $locks[0]), $locks[1], 'always released');
    }

    public function testTheEmailLinkIsRefusedWhenTheLockCannotBeTaken(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        $GLOBALS['__bcc_ph']['lock_deny'] = true;

        $res = self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame(503, $res->get_status());
        self::assertSame('', self::linkOf(self::OWNER, 'github'));
    }

    public function testTheEmailLinkNeedsNoLockForAnIdentityAlreadyHeld(): void
    {
        self::addUser(self::OWNER, 'o@example.test', '1');
        self::link(self::OWNER, 'github', '4242');

        self::signInRes('github', '4242', 'o@example.test', true);

        self::assertSame([], $GLOBALS['__bcc_ph']['locks'] ?? [], 'a provider-id sign-in writes nothing');
    }

    private static function linkOf(int $userId, string $provider): string
    {
        return (string) ($GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_OAUTH_PREFIX . $provider] ?? '');
    }

    /** @return array<string, mixed> */
    private static function providerToken(string $token): array
    {
        // Stored under a hash of the token, never the token itself.
        self::assertArrayNotHasKey('bcc_oauth_pt_' . $token, $GLOBALS['__bcc_ph']['transients']);
        $raw = $GLOBALS['__bcc_ph']['transients']['bcc_oauth_pt_' . AuthSupport::twoFaChallengeKey($token)] ?? null;
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    public function testTheProviderTokenCarriesTheVerifiedBitForOauthComplete(): void
    {
        // No existing account → handle_required + a provider token.
        $verified   = self::googleSignIn('new-verified@gmail.com', 'sub-a', true);
        $unverified = self::googleSignIn('new-unverified@gmail.com', 'sub-b', null);

        self::assertTrue(self::providerToken((string) $verified['provider_token'])['email_verified']);
        self::assertFalse(self::providerToken((string) $unverified['provider_token'])['email_verified']);
    }

    public function testOauthCompleteTrustsOnlyTheStoredVerifiedBit(): void
    {
        // oauth-complete needs the full WordPress user stack to run; pin the
        // decision it makes instead: '1' only from the token's explicit bit.
        $src = self::src('OAuthController.php');
        self::assertStringContainsString("\$emailProviderVerified = (\$data['email_verified'] ?? false) === true", $src);
        self::assertStringNotContainsString("\$emailProviderVerified = \$email !== '' && is_email(\$email);", $src);
        self::assertStringContainsString("AuthSupport::META_EMAIL_VERIFIED, \$emailProviderVerified ? '1' : '0'", $src);
        // An unproven typed address: its code finishes the sign-up and sends the welcome.
        self::assertStringContainsString("if (!\$emailProviderVerified) {", $src);
        self::assertStringContainsString("AuthSupport::META_WELCOME_DUE, '1'", $src);
    }

    // ── wallet signup email state ───────────────────────────────────────

    public function testWalletPlaceholderAddressIsUnverifiedAndNeverMailed(): void
    {
        $placeholder = 'wallet-0123456789abcdef@noreply.bcc.local';
        self::addUser(self::ATTACKER, $placeholder, null);

        AuthSupport::startWalletSignupEmailVerification(self::ATTACKER, $placeholder);

        self::assertSame('0', self::flag(self::ATTACKER));
        self::assertSame([], self::mail(), 'no mail to a placeholder alias');
    }

    // ── resendVerification ──────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: ?string, 2: bool}> */
    public static function resendCases(): array
    {
        return [
            "pending '0' is resent"           => ['a@example.com', '0', true],
            "legacy '' is resent (D1)"        => ['a@example.com', null, true],
            "verified '1' is skipped"         => ['a@example.com', '1', false],
            'placeholder is skipped'          => ['wallet-00ff00ff00ff00ff@noreply.bcc.local', '0', false],
        ];
    }

    #[DataProvider('resendCases')]
    public function testResendServesOnlyUnprovenRealAddresses(string $email, ?string $flag, bool $mailed): void
    {
        self::addUser(self::OWNER, $email, $flag);

        $res = (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => $email]));

        self::assertSame(200, $res->get_status(), 'always ok (anti-enumeration)');
        self::assertCount($mailed ? 1 : 0, self::mail());
        if ($mailed) {
            self::assertSame($email, self::mail()[0]['to']);
        }
    }

    public function testResendForAnUnknownAddressSendsNothing(): void
    {
        $res = (new EmailVerificationController())->resendVerification(new \WP_REST_Request(['email' => 'nobody@example.com']));

        self::assertSame(200, $res->get_status());
        self::assertSame([], self::mail());
    }

    // ── the shared sequence ─────────────────────────────────────────────

    public function testBeginEmailVerificationStoresOtpAndTokenAndMailsTheLink(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        self::assertCount(1, self::mail());
        $mail = self::mail()[0];
        self::assertSame('owner@example.com', $mail['to']);
        self::assertSame('[BCC] Verify your email address', $mail['subject']);

        // OTP: the mailed code is the one stored (as its HMAC), bound to the
        // address it was mailed to (H1, a keyed hash of the address).
        $addressMac = hash_hmac('sha256', 'bcc-verify-address|owner@example.com', 'test-salt-prehijack');
        self::assertSame(
            hash_hmac('sha256', self::otpFrom($mail['html']), 'test-salt-prehijack') . ':' . $addressMac,
            $GLOBALS['__bcc_ph']['transients']['bcc_otp_' . self::OWNER] ?? null
        );

        // Token: exactly one stored, mapped to the user, under a HASH of the
        // token in the link, never the token itself (a copy of the database
        // or the cache must not hold a working link).
        $tokens = array_values(array_filter(
            array_keys($GLOBALS['__bcc_ph']['transients']),
            static fn(string $k): bool => str_starts_with($k, 'bcc_vt_')
        ));
        self::assertCount(1, $tokens);
        self::assertSame(self::OWNER . ':0:' . $addressMac, $GLOBALS['__bcc_ph']['transients'][$tokens[0]]);
        self::assertSame(1, preg_match('#/verify-email\?token=([a-f0-9]{64})#', $mail['html'], $tm), 'the link carries a 256-bit token');
        $token = $tm[1];
        self::assertSame('bcc_vt_' . AuthSupport::twoFaChallengeKey($token), $tokens[0], 'stored under the hash of the mailed token');
        self::assertStringNotContainsString($token, $tokens[0], 'never under the token itself');
        // F-410: the token, and nothing but the token.
        self::assertStringContainsString(
            htmlspecialchars(
                'https://app.example.test/verify-email?token=' . $token,
                ENT_QUOTES,
                'UTF-8'
            ),
            $mail['html']
        );

        // It does not decide verification state — callers do.
        self::assertSame('0', self::flag(self::OWNER));
    }

    /**
     * ⭐ F-410: THE MAILED LINK CARRIES NO ADDRESS.
     *
     * A verification link travels further than the inbox it was sent to —
     * forwarded, pasted into a support chat, logged by a proxy or leaked
     * through a referrer. While it carried `email=`, every one of those was
     * a disclosure of whose account it is, on top of the token.
     *
     * Nothing server-side ever needed it there:
     * {@see \BCC\Trust\Core\REST\Auth\EmailVerificationController::verifyEmail()}
     * takes the token path BEFORE it reads `email`, and the token encodes the
     * user id. The address was only pre-filling the OTP form.
     *
     * ⚠ Asserted on the URL EXTRACTED from the mail, not on the body. A body
     * assertion would pass today for the wrong reason (this fixture's display
     * name and login are not the address) and would start failing the day the
     * template legitimately greets someone by address. The claim is about the
     * LINK.
     */
    public function testTheMailedVerifyLinkCarriesNoAddress(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        $url = self::verifyUrlFrom(self::mail()[0]['html']);

        // The token still arrives — otherwise "no address" is satisfied by a
        // link that verifies nothing, and every assertion below is vacuous.
        self::assertStringContainsString('token=', $url, 'the link must still carry its token');

        self::assertStringNotContainsString('email=', $url, 'no address parameter');
        self::assertStringNotContainsString('owner@example.com', $url, 'not in the clear');
        self::assertStringNotContainsString(
            rawurlencode('owner@example.com'),
            $url,
            'and not percent-encoded either'
        );
        self::assertStringNotContainsString('@', $url, 'no address in any form');

        // Exact shape, so an extra parameter cannot creep back in beside the
        // token without this failing; and the token is the one stored.
        self::assertSame(
            1,
            preg_match('#^https://app\.example\.test/verify-email\?token=([a-f0-9]{64})$#', $url, $m),
            'the link is the token and nothing else: ' . $url
        );
        self::assertSame(self::storedVerifyKey(), AuthSupport::twoFaChallengeKey($m[1]));
    }

    /** The one stored verify token's key (a hash of the token), without its transient prefix. */
    private static function storedVerifyKey(): string
    {
        $tokens = array_values(array_filter(
            array_keys($GLOBALS['__bcc_ph']['transients']),
            static fn(string $k): bool => str_starts_with($k, 'bcc_vt_')
        ));
        self::assertCount(1, $tokens, 'exactly one verify token should be stored');

        return substr($tokens[0], strlen('bcc_vt_'));
    }

    /**
     * The /verify-email URL as the recipient would follow it: pulled out of
     * the mail HTML and entity-decoded, so `&amp;` cannot hide a parameter
     * from the assertions above.
     */
    private static function verifyUrlFrom(string $html): string
    {
        self::assertSame(
            1,
            preg_match('#https?://[^\s"\'<>]*?/verify-email\?[^\s"\'<>]+#', $html, $m),
            'the mail should contain exactly one followable verify link'
        );

        return html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
    }

    public function testVerificationMailTellsANonOwnerToIgnoreIt(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        $html = self::mail()[0]['html'];
        self::assertStringContainsString('If you didn&rsquo;t create this account, ignore this email.', $html);
        self::assertStringNotContainsString('your address will not be used', $html);
    }

    public function testVerificationMailNamesTheAccountsHandle(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        self::assertStringContainsString(
            'This code confirms the email for <strong>@handle' . self::OWNER . '</strong>. If that isn&rsquo;t your account, ignore this email.',
            self::mail()[0]['html']
        );
    }

    public function testTheHandleInTheVerificationMailIsEscaped(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');
        $GLOBALS['__bcc_ph']['meta'][self::OWNER]['bcc_handle'] = '<b>x</b>';

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        $html = self::mail()[0]['html'];
        self::assertStringContainsString('<strong>@&lt;b&gt;x&lt;/b&gt;</strong>', $html);
        self::assertStringNotContainsString('<b>x</b>', $html);
    }

    public function testWithNoHandleTheVerificationMailLeavesTheAccountLineOut(): void
    {
        self::addUser(self::OWNER, 'owner@example.com', '0');
        unset($GLOBALS['__bcc_ph']['meta'][self::OWNER]['bcc_handle']);

        AuthSupport::beginEmailVerification(self::OWNER, 'owner@example.com');

        $html = self::mail()[0]['html'];
        self::assertStringNotContainsString('This code confirms the email for', $html);
        self::assertStringNotContainsString('<strong>@</strong>', $html);
        self::assertStringContainsString('If you didn&rsquo;t create this account, ignore this email.', $html, 'the rest of the mail is unchanged');
    }

    public function testEveryCallerUsesTheSharedSequence(): void
    {
        // Wallet signup: never marks the address verified, and starts verification.
        $wallet = self::src('WalletAuthController.php');
        self::assertDoesNotMatchRegularExpression("/META_EMAIL_VERIFIED,\s*'1'/", $wallet);
        // F-294: the code and link go to the typed address (held pending).
        self::assertStringContainsString('AuthSupport::startWalletSignupEmailVerification($userIdInt, $typedEmail !== \'\' ? $typedEmail : $email)', $wallet);

        // Password signup, X signup, resend: one sequence, no inline copies left.
        foreach (['PasswordAuthController.php', 'OAuthController.php', 'EmailVerificationController.php'] as $file) {
            $src = self::src($file);
            self::assertStringContainsString('AuthSupport::beginEmailVerification(', $src, $file);
            self::assertStringNotContainsString('storeVerifyToken(', $src, $file . ' still has an inline copy');
            self::assertStringNotContainsString('sendVerificationEmail(', $src, $file . ' still has an inline copy');
        }

        // oauthLogin's email fallback goes through the fail-closed predicate.
        self::assertStringContainsString('AuthSupport::mayLinkOauthByEmail($emailVerified)', self::src('OAuthController.php'));
    }
}
