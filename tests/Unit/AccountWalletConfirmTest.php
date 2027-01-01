<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Crypto\WalletChallenge;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Core\Wallet\WalletIdentityService;
use BCC\Trust\Core\REST\AccountCredentialCheck;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\WalletAuthController;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use BCC\Trust\Core\REST\RecoveryEmailEndpoint;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\MemberErasure;
use BCC\Trust\Core\Services\PendingEmailService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-253 (user decisions 2026-11-12): a member confirms an email change, a
 * password change or an account delete with their current password. A
 * member with NO password (a wallet/OAuth signup that never set one) can't,
 * so they confirm with a signature from one of their own verified wallets —
 * an ESTABLISHED one: verified 48h+ ago and before the current sign-in, so
 * a stolen session can't link its own wallet and take the account.
 *
 * Pinned, running the REAL MyAccountEndpoint, RecoveryEmailEndpoint,
 * WalletAuthController::nonce and AccountCredentialCheck over bcc-core's
 * wallet seam (tests/Stubs/wallet-confirm-stubs.php; the purpose-binding of
 * the real consume is pinned in core's WalletChallengePurposeTest):
 *   - each change accepts a signature over a challenge issued for THAT
 *     change, and asks core to consume it with that purpose;
 *   - a challenge for another change (or plain wallet verify) is refused;
 *   - a foreign or unverified wallet is refused before the challenge is
 *     spent; a bad signature is refused after;
 *   - cheap input errors are answered before the challenge is spent;
 *   - the password path is unchanged; neither credential is a clear 422;
 *   - the audit row records which credential confirmed;
 *   - an account with a password (or possibly one) must type it;
 *   - the proving wallet is verified 48h+ ago and before the sign-in
 *     (auth_time, kept across refresh); a relinked wallet starts over;
 *   - GET /auth/nonce issues per purpose, defaults to verify, refuses an
 *     unknown one;
 *   - recovery-email refuses once the account has a real email (#16);
 *   - has_password: '1' / '0' / placeholder email / unknown;
 *   - a wallet is added only in its chain's own address form.
 *
 * Subprocess-only; setUp() loads the stubs before anything autoloads.
 */
#[CoversClass(AccountCredentialCheck::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountWalletConfirmTest extends TestCase
{
    private const USER     = 70;
    private const OTHER    = 71;
    private const PASSWORD = 'correct horse battery staple';
    private const WALLET   = '0x00000000000000000000000000000000000000aa';
    private const FOREIGN  = '0x00000000000000000000000000000000000000bb';
    private const UNVERIFIED = '0x00000000000000000000000000000000000000cc';
    private const PLACEHOLDER = 'wallet-abc@noreply.bcc.local';

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->name() === 'testAnOlderCoreRefusesTheWalletPathButThePasswordPathStillWorks') {
            // bcc-core from before F-253: WalletChallenge has no purposes.
            require_once __DIR__ . '/../Stubs/wallet-challenge-pre-f253-stub.php';
        }
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/wallet-confirm-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];

        $GLOBALS['__bcc_ph'] = [
            'users'        => [],
            'meta'         => [],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'audit_meta'   => [],
            'canary'       => [],
            'current_user' => self::USER,
            // The wallet-only member's random password: they never saw it.
            'passwords'    => [self::USER => 'random-never-shown'],
        ];
        $GLOBALS['__bcc_wc'] = [
            'challenges' => [],
            'consumed'   => [],
            'issued'     => [],
            'deleted'    => [],
            'links'      => [
                ['id' => 1, 'user_id' => self::USER, 'chain_id' => 1, 'address' => self::WALLET, 'verified_at' => time() - 3 * 86400],
                ['id' => 2, 'user_id' => self::OTHER, 'chain_id' => 1, 'address' => self::FOREIGN, 'verified_at' => time() - 3 * 86400],
                ['id' => 3, 'user_id' => self::USER, 'chain_id' => 1, 'address' => self::UNVERIFIED, 'verified_at' => null],
            ],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** Push-subscription cleanup on a password change. */
            public function delete(string $table, array $where, array $format = []): int
            {
                return 0;
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('unexpected $wpdb->' . $name . ' in unit test');
            }
        };

        $this->user(self::USER, 'me@example.com');
        $this->user(self::OTHER, 'other@example.com');
        // The member under test signed up with a wallet: no password.
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '0';
        // ... and signed in just now (the wallet predates this sign-in).
        self::signIn();
    }

    /** Present a bearer token for the member, as the frontend does. */
    private static function signIn(array $claims = []): void
    {
        // A real sign-in stamps auth_time = now (encodeNewSession).
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \BCC\Trust\Core\Support\JwtToken::encode(
            self::USER,
            'handle' . self::USER,
            array_merge(['auth_time' => time()], $claims)
        );
    }

    /**
     * Stamp link $linkId as verified $seconds ago and return that instant,
     * so an assertion derives from the SAME value the code reads (one clock
     * read): a second time() later can land on the next second.
     */
    private static function verifiedAgo(int $linkId, int $seconds): int
    {
        $verifiedAt = time() - $seconds;
        foreach ($GLOBALS['__bcc_wc']['links'] as $i => $l) {
            if ($l['id'] === $linkId) {
                $GLOBALS['__bcc_wc']['links'][$i]['verified_at'] = $verifiedAt;
            }
        }
        return $verifiedAt;
    }

    private function user(int $id, string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => $email, 'login' => 'u' . $id, 'display' => 'User ' . $id];
        $GLOBALS['__bcc_ph']['meta'][$id]  = ['bcc_handle' => 'handle' . $id, '_bcc_email_verified' => '1'];
    }

    /** Issue a challenge as GET /auth/nonce would; returns the matching signature. */
    private static function sign(string $purpose, string $address = self::WALLET): string
    {
        $c = WalletIdentityService::generateChallenge(self::USER, 'ethereum', 1, $address, $purpose);
        return 'sig-of:' . $c['message'];
    }

    /** @return array<string, mixed> */
    private static function walletProof(string $signature, string $address = self::WALLET): array
    {
        return ['wallet_address' => $address, 'chain_slug' => 'ethereum', 'signature' => $signature];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function call(callable $handler, array $params): array
    {
        $res  = $handler(new \WP_REST_Request($params));
        $data = $res->get_data();
        self::assertIsArray($data);
        return [$res->get_status(), $data['data'] ?? ($data['error'] ?? $data)];
    }

    private static function challengeIsLive(string $address = self::WALLET): bool
    {
        return isset($GLOBALS['__bcc_wc']['challenges'][self::USER . ':' . strtolower($address)]);
    }

    /** @return list<string> */
    private static function consumedPurposes(): array
    {
        return array_column($GLOBALS['__bcc_wc']['consumed'], 'purpose');
    }

    // ── Email change ────────────────────────────────────────────────────

    public function testAWalletSignatureConfirmsAnEmailChange(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status, $data] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertTrue($data['pending']);
        self::assertSame([WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE], self::consumedPurposes());
        self::assertSame(['confirmed_by' => 'wallet'], $GLOBALS['__bcc_ph']['audit_meta']['account_email_change_requested']);
        self::assertSame('me@example.com', $GLOBALS['__bcc_ph']['users'][self::USER]['email'], 'still verify-before-promote');
    }

    public function testThePasswordPathIsUnchangedAndAudited(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '1';
        $GLOBALS['__bcc_ph']['passwords'][self::USER] = self::PASSWORD;

        [$status] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com', 'current_password' => self::PASSWORD]);
        self::assertSame(200, $status);
        self::assertSame(['confirmed_by' => 'password'], $GLOBALS['__bcc_ph']['audit_meta']['account_email_change_requested']);
        self::assertSame([], self::consumedPurposes(), 'no wallet involved');

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new2@example.com', 'current_password' => 'wrong']);
        self::assertSame(422, $status);
        self::assertSame('Current password is incorrect.', $err['message']);
    }

    public function testNeitherCredentialIsAClear422NamingTheOneThisAccountUses(): void
    {
        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com']);
        self::assertSame(422, $status);
        self::assertSame('bcc_invalid_request', $err['code']);
        self::assertSame('Confirm with a signature from one of your verified wallets.', $err['message']);

        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '1';
        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com']);
        self::assertSame(422, $status);
        self::assertSame('Confirm with your current password.', $err['message']);
    }

    // ── Who may use the wallet path (session-theft guard) ───────────────

    public function testAnAccountWithAPasswordMustTypeIt(): void
    {
        // A stolen session links the thief's own wallet; it must not then
        // stand in for the password.
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '1';
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status, $err] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertSame('bcc_forbidden', $err['code']);
        self::assertSame('Your account has a password. Confirm with your current password.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
        self::assertTrue(self::challengeIsLive(), 'refused before anything is spent');
    }

    public function testAnAccountThatMightHaveAPasswordIsTreatedAsHavingOne(): void
    {
        // has_password null: an older account with a real email.
        unset($GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD]);
        self::assertNull(AccountRecoveryService::hasPassword(self::USER));
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testAWalletVerifiedAnHourAgoCannotConfirmYet(): void
    {
        $verifiedAt = self::verifiedAgo(1, 3600);
        $sig        = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        $res = (new MyAccountEndpoint())->deleteAccount(new \WP_REST_Request(['confirm' => 'DELETE'] + self::walletProof($sig)));
        $err = $res->get_data()['error'];

        self::assertSame(403, $res->get_status());
        self::assertSame('bcc_forbidden', $err['code']);
        self::assertStringContainsString('verified too recently', $err['message']);
        // usable_at = verified_at + 48 h. Derived from the stamped instant,
        // not a fresh time(): that raced the code's own read across a
        // second boundary on CI (#656: expected :23Z, got :22Z).
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $verifiedAt + 48 * 3600), $err['data']['usable_at']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
        self::assertTrue(self::challengeIsLive(), 'checked before the challenge is spent');
    }

    public function testAWalletVerified49HoursAgoBeforeThisSignInConfirms(): void
    {
        self::verifiedAgo(1, 49 * 3600);
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertSame([self::USER], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testAWalletVerifiedAfterThisSignInCannotConfirmEvenWhenOld(): void
    {
        // The thief's session began 60h ago; they linked their wallet 49h
        // ago. Old enough, but newer than the sign-in it is used from.
        self::verifiedAgo(1, 49 * 3600);
        self::signIn(['auth_time' => time() - 60 * 3600]);
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertSame('This wallet was verified after you signed in. Sign out, sign back in, and try again.', $err['message']);
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testATokenWithoutAuthTimeNeverDatesAWallet(): void
    {
        // A token minted before auth_time existed: a pre-deploy refresh
        // re-minted its iat = now, so iat can postdate a mid-session link.
        // Missing auth_time counts as 0 — even a 3-day-old wallet is "after".
        $jwt = \BCC\Trust\Core\Support\JwtToken::class;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt::encode(self::USER, 'handle' . self::USER);
        self::assertSame(0, $jwt::sessionStartedAt($jwt::decode(substr($_SERVER['HTTP_AUTHORIZATION'], 7))['payload']));
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status, $err] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertSame('This wallet was verified after you signed in. Sign out, sign back in, and try again.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testUnlinkingAndRelinkingAWalletRestartsItsClock(): void
    {
        // Relinking creates a new row with a fresh verified_at: the old
        // row's age is not inherited.
        $GLOBALS['__bcc_wc']['links'] = array_values(array_filter($GLOBALS['__bcc_wc']['links'], static fn (array $l): bool => $l['id'] !== 1));
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 9, 'user_id' => self::USER, 'chain_id' => 1, 'address' => self::WALLET, 'verified_at' => time() - 60];
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertStringContainsString('verified too recently', $err['message']);
    }

    public function testNoBearerSessionMeansNoWalletConfirmation(): void
    {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig));

        self::assertSame(401, $status);
        self::assertTrue(self::challengeIsLive());
    }

    /**
     * F-495: the session check reads the token's state again. When that read
     * fails the token is UNKNOWN, not invalid: the door's 503 (keep the
     * session, try again), never "sign in again".
     */
    public function testAnUnreadableTokenStateIsTheDoors503NotSignInAgain(): void
    {
        self::verifiedAgo(1, 49 * 3600);
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);
        $GLOBALS['__bcc_token_state']['fail'] = true;

        $res  = (new MyAccountEndpoint())->patchEmail(new \WP_REST_Request(['email' => 'new@example.com'] + self::walletProof($sig)));
        $data = $res->get_data();

        self::assertSame(503, $res->get_status());
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        $headers = new \ReflectionProperty($res, 'headers');
        $headers->setAccessible(true);
        self::assertSame('private, no-store', $headers->getValue($res)['Cache-Control'] ?? null);
        self::assertTrue(self::challengeIsLive(), 'nothing spent');
    }

    /**
     * Every token mint in the plugin, and whether it is a real sign-in
     * (auth_time = now) or a continuation of the caller's session (keeps
     * auth_time). A wallet unlink or a credential change is NOT a sign-in:
     * re-minting there with a fresh auth_time would let a wallet linked
     * mid-session count as linked before the sign-in.
     *
     * @return array<string, array{string, string, int}>
     */
    public static function mintSites(): array
    {
        return [
            'password sign-in'     => ['app/Domain/Core/REST/Auth/PasswordAuthController.php', 'encodeNewSession', 1],
            'oauth sign-in/up'     => ['app/Domain/Core/REST/Auth/OAuthController.php', 'encodeNewSession', 2],
            'wallet sign-in/up'    => ['app/Domain/Core/REST/Auth/WalletAuthController.php', 'encodeNewSession', 2],
            '2fa completion'       => ['app/Domain/Core/REST/Auth/TwoFactorController.php', 'encodeNewSession', 1],
            'email-verify sign-in' => ['app/Domain/Core/REST/Auth/AuthSupport.php', 'encodeNewSession', 1],
            'refresh'              => ['app/Domain/Core/REST/Auth/SessionController.php', 'encodeContinuation', 1],
            'email + password'     => ['app/Domain/Core/REST/MyAccountEndpoint.php', 'encodeContinuation', 2],
            'wallet unlink'        => ['app/Domain/Onchain/Controllers/WalletController.php', 'encodeContinuation', 1],
            'recovery-email confirm' => ['app/Domain/Core/REST/RecoveryEmailEndpoint.php', 'encodeContinuation', 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mintSites')]
    public function testEachMintSiteSaysWhetherItIsASignIn(string $rel, string $helper, int $count): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
        self::assertSame($count, substr_count($src, 'JwtToken::' . $helper . '('), $rel);
        self::assertStringNotContainsString('JwtToken::encode(', $src, 'no mint without a session decision');
    }

    public function testNoOtherCodeMintsTokensDirectly(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        $it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() === 'php' && !str_ends_with($f->getPathname(), 'JwtToken.php')
                && str_contains((string) file_get_contents($f->getPathname()), 'JwtToken::encode(')
            ) {
                $hits[] = $f->getPathname();
            }
        }
        self::assertSame([], $hits);
    }

    public function testASignInStartsNowAndAContinuationKeepsTheStart(): void
    {
        $jwt = \BCC\Trust\Core\Support\JwtToken::class;

        $before = time();
        $fresh  = $jwt::decode($jwt::encodeNewSession(self::USER, 'h'))['payload'];
        // Bracketed, not assertSame(time(), …): the encoder's own clock read
        // can fall in the previous second.
        self::assertGreaterThanOrEqual($before, $fresh['auth_time']);
        self::assertLessThanOrEqual(time(), $fresh['auth_time']);

        $cont = $jwt::decode($jwt::encodeContinuation(self::USER, 'h', ['started_at' => time() - 1234, 'ends_at' => 0])['token'])['payload'];
        self::assertEqualsWithDelta(time() - 1234, $jwt::sessionStartedAt($cont), 2);
        self::assertGreaterThan($cont['auth_time'], $cont['iat'], 'iat is the mint time; only auth_time is kept');

        self::signIn(['auth_time' => 4321]);
        self::assertSame(4321, $jwt::presentedSessionStartedAt(self::USER));
        self::assertSame(0, $jwt::presentedSessionStartedAt(self::OTHER), 'a token for someone else counts for nothing');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        self::assertSame(0, $jwt::presentedSessionStartedAt(self::USER), 'unknown → 0: no wallet predates it (fail closed)');
    }

    public function testAnInSessionReMintKeepsTheSessionStart(): void
    {
        // The re-mint after a credential change (here: a wallet-only member
        // setting a password with their wallet) continues the SAME session.
        self::verifiedAgo(1, 89 * 86400);
        $authTime = time() - 88 * 86400;
        self::signIn(['auth_time' => $authTime]);
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status, $data] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(200, $status);
        $payload = \BCC\Trust\Core\Support\JwtToken::decode($data['token'])['payload'];
        self::assertSame($authTime, $payload['auth_time'], 'the continuation keeps the sign-in start');
        self::assertEqualsWithDelta(2 * 86400, $data['expires_in'], 5, 'two days are left of the ninety');
    }

    public function testAWalletLinkedMidSessionStillCannotConfirmAfterAReMint(): void
    {
        // The attack: a stolen session (signed in 60h ago) links wallet W
        // 49h ago, then gets a re-minted token (unlink, refresh, ...). The
        // re-mint keeps auth_time, so W is still "after the sign-in".
        self::verifiedAgo(1, 49 * 3600);
        $start = time() - 60 * 3600;
        $reMinted = \BCC\Trust\Core\Support\JwtToken::encodeContinuation(self::USER, 'handle' . self::USER, ['started_at' => $start, 'ends_at' => 0])['token'];
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $reMinted;
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testAChallengeForAnotherChangeIsRefused(): void
    {
        foreach ([WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE, WalletChallenge::PURPOSE_VERIFY] as $other) {
            $sig = self::sign($other);
            [$status] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig));
            self::assertSame(400, $status, $other . ' must not approve an email change');
        }
        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);
        self::assertSame([], $GLOBALS['__bcc_ph']['mail'], 'no code mailed');
    }

    public function testAForeignOrUnverifiedWalletIsRefusedWithoutSpendingTheChallenge(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE, self::FOREIGN);
        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig, self::FOREIGN));
        self::assertSame(400, $status);
        self::assertSame('That wallet is not linked to your account.', $err['message']);

        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE, self::UNVERIFIED);
        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof($sig, self::UNVERIFIED));
        self::assertSame(400, $status);
        self::assertSame('That wallet is not verified.', $err['message']);

        self::assertSame([], $GLOBALS['__bcc_wc']['consumed'], 'refused before the point of no return');
    }

    public function testABadSignatureIsRefusedAndSpendsTheChallenge(): void
    {
        self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com'] + self::walletProof('sig-of:something-else'));

        self::assertSame(401, $status);
        self::assertSame('bcc_signature_invalid', $err['code']);
        self::assertFalse(self::challengeIsLive(), 'single-use');
        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);
    }

    public function testAChallengeForOneChainIsNotSpentOnAnother(): void
    {
        // The same EVM address, linked and verified on both chains; the
        // challenge (and the message the member signed) names ethereum.
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 4, 'user_id' => self::USER, 'chain_id' => 2, 'address' => self::WALLET, 'verified_at' => time() - 3 * 86400];
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status, $err] = self::call(
            [new MyAccountEndpoint(), 'patchEmail'],
            ['email' => 'new@example.com', 'wallet_address' => self::WALLET, 'chain_slug' => 'base', 'signature' => $sig]
        );

        self::assertSame(400, $status);
        self::assertSame('Challenge was issued for another chain. Please request a new nonce.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);
    }

    public function testAnInvalidEmailIsAnsweredBeforeTheChallengeIsSpent(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'not-an-email'] + self::walletProof($sig));

        self::assertSame(422, $status);
        self::assertTrue(self::challengeIsLive(), 'a typo keeps the signed challenge');
    }

    // ── Password change ─────────────────────────────────────────────────

    public function testAWalletOnlyMemberSetsAPasswordWithTheirWallet(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status, $data] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertNotEmpty($data['token']);
        self::assertSame('a brand new passphrase', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
        self::assertSame([WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE], self::consumedPurposes());
        self::assertSame(['confirmed_by' => 'wallet'], $GLOBALS['__bcc_ph']['audit_meta']['account_password_changed']);
    }

    /**
     * The change voids the emailed verify links first (RotationVoidsEmailProofsTest).
     * When that write does not land, it answers 503 with nothing changed, as
     * a failed revocation does (contract v1.212 / v1.220): the signed
     * challenge is already spent, so the retry signs a new one, and works.
     */
    public function testAWalletConfirmedChangeWhoseLinkVoidFailsIsRetriedWithANewChallenge(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);
        $GLOBALS['__bcc_ph']['fail_update'][\BCC\Trust\Core\REST\Auth\AuthSupport::META_VERIFY_LINK_GEN] = true;

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(503, $status);
        self::assertSame('bcc_unavailable', $err['code'] ?? null);
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER], 'the password is unchanged');
        self::assertNotContains('bcc_token_version', $GLOBALS['__bcc_ph']['updates'] ?? [], 'no session was signed out');
        self::assertSame([WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE], self::consumedPurposes(), 'the challenge was spent');
        self::assertFalse(self::challengeIsLive());

        unset($GLOBALS['__bcc_ph']['fail_update']);

        // The spent signature cannot be sent again...
        [$again] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));
        self::assertNotSame(200, $again);
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);

        // ...a new challenge, signed, changes the password.
        $fresh = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);
        [$retry, $data] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($fresh));

        self::assertSame(200, $retry);
        self::assertNotEmpty($data['token']);
        self::assertSame('a brand new passphrase', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testATooShortPasswordIsAnsweredBeforeTheChallengeIsSpent(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'short'] + self::walletProof($sig));

        self::assertSame(422, $status);
        self::assertTrue(self::challengeIsLive());
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testABreachedPasswordIsAnsweredBeforeTheChallengeIsSpent(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);
        $GLOBALS['__bcc_hibp']['response'] = [
            'response' => ['code' => 200],
            'body'     => substr(strtoupper(sha1('a brand new passphrase')), 5) . ":3\r\n",
        ];

        [$status, $err] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(422, $status);
        self::assertSame('bcc_password_breached', $err['code'] ?? null);
        self::assertTrue(self::challengeIsLive(), 'the signed challenge survives for another try');
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testAnEmailChangeChallengeCannotChangeThePassword(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'a brand new passphrase'] + self::walletProof($sig));

        self::assertSame(400, $status);
        self::assertSame('random-never-shown', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    // ── Delete ──────────────────────────────────────────────────────────

    public function testAWalletSignatureConfirmsAccountDeletion(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status, $data] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertTrue($data['deleted']);
        self::assertSame([self::USER], $GLOBALS['__bcc_wc']['deleted']);
        self::assertSame([WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE], self::consumedPurposes());
        self::assertSame(['confirmed_by' => 'wallet'], $GLOBALS['__bcc_ph']['audit_meta']['account_deleted']);
    }

    /** ⭐ The notice goes to the address on the record that is deleted, whatever a read of our own would answer. */
    public function testTheDeletionNoticeUsesTheDeletedRecordsAddress(): void
    {
        $address = $GLOBALS['__bcc_ph']['users'][self::USER]['email'];
        $sig     = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);
        $GLOBALS['__bcc_ph']['unreadable'] = [self::USER];

        [$status] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertSame(['accountDeleted:' . $address], $GLOBALS['__bcc_ph']['canary']);
        self::assertSame([], $GLOBALS['__bcc_ph']['filters']['delete_user'], 'listens during this deletion only');
    }

    /** The account is still there, or nobody could check: they stay signed in and can try again. */
    public function testADeletionThatIsNotProvenSaysNoGoodbye(): void
    {
        foreach ([false, true] as $proven) {
            MemberErasure::$proven = $proven;
            $sig                   = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

            [$status, $data] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));

            self::assertSame($proven ? 200 : 500, $status);
            self::assertSame($proven, $data['deleted'] ?? false);
            self::assertCount((int) $proven, $GLOBALS['__bcc_ph']['canary'], 'the mail');
            self::assertSame((int) $proven, $GLOBALS['__bcc_wc']['logouts'] ?? 0);
            self::assertSame($proven, isset($GLOBALS['__bcc_ph']['audit_meta']['account_deleted']));
        }
    }

    public function testAMissingConfirmWordKeepsTheChallengeAndDeletesNothing(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE);

        [$status] = self::call([new MyAccountEndpoint(), 'deleteAccount'], self::walletProof($sig));

        self::assertSame(422, $status);
        self::assertTrue(self::challengeIsLive());
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testOnlyADeleteChallengeCanDelete(): void
    {
        foreach ([WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE, WalletChallenge::PURPOSE_VERIFY] as $other) {
            $sig = self::sign($other);
            [$status] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));
            self::assertSame(400, $status, $other);
        }
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testAnOlderCoreRefusesTheWalletPathButThePasswordPathStillWorks(): void
    {
        $sig = self::sign(AccountCredentialCheck::PURPOSE_ACCOUNT_DELETE);
        [$status, $err] = self::call([new MyAccountEndpoint(), 'deleteAccount'], ['confirm' => 'DELETE'] + self::walletProof($sig));
        self::assertSame(503, $status, 'an older core would accept a plain verify signature: refuse');
        self::assertSame('bcc_unavailable', $err['code']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
        self::assertSame([], $GLOBALS['__bcc_wc']['consumed']);

        [$status] = self::call([new WalletAuthController(), 'nonce'], ['chain_slug' => 'ethereum', 'wallet_address' => self::WALLET, 'purpose' => 'confirm_account_delete']);
        self::assertSame(503, $status, 'no confirmation challenge with the wrong words');

        $GLOBALS['__bcc_ph']['passwords'][self::USER] = self::PASSWORD;
        [$status] = self::call([new MyAccountEndpoint(), 'patchEmail'], ['email' => 'new@example.com', 'current_password' => self::PASSWORD]);
        self::assertSame(200, $status, 'the password path never depends on core');
    }

    // ── GET /auth/nonce ─────────────────────────────────────────────────

    public function testTheNonceIsIssuedForTheAskedPurposeAndDefaultsToVerify(): void
    {
        $nonce = [new WalletAuthController(), 'nonce'];

        [$status, $data] = self::call($nonce, ['chain_slug' => 'ethereum', 'wallet_address' => self::WALLET, 'purpose' => 'confirm_account_delete']);
        self::assertSame(200, $status);
        self::assertSame('confirm_account_delete', $data['purpose']);

        [$status, $data] = self::call($nonce, ['chain_slug' => 'ethereum', 'wallet_address' => self::WALLET]);
        self::assertSame(200, $status);
        self::assertSame('verify', $data['purpose']);

        self::assertSame(['confirm_account_delete', 'verify'], array_column($GLOBALS['__bcc_wc']['issued'], 'purpose'));

        foreach (['sign_in', 'delete'] as $bad) {
            [$status, $err] = self::call($nonce, ['chain_slug' => 'ethereum', 'wallet_address' => self::WALLET, 'purpose' => $bad]);
            self::assertSame(422, $status, $bad);
            self::assertSame('Unknown purpose.', $err['message']);
        }
        self::assertCount(2, $GLOBALS['__bcc_wc']['issued'], 'nothing issued for a refused purpose');
    }

    // ── Recovery email (#16) ────────────────────────────────────────────

    public function testRecoveryEmailRefusesOnceTheAccountHasARealEmail(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_VERIFY);

        [$status, $err] = self::call([new RecoveryEmailEndpoint(), 'requestRecoveryEmail'], ['email' => 'new@example.com'] + self::walletProof($sig));

        self::assertSame(409, $status);
        self::assertStringContainsString('already has an email address', $err['message']);
        self::assertTrue(self::challengeIsLive(), 'refused before the challenge is spent');
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);
    }

    /** @return iterable<string, array{0: string, 1: string}> each route that takes a new address, and a proof that fails */
    public static function failedProofs(): iterable
    {
        foreach (['recovery', 'change'] as $route) {
            foreach (['no proof', 'not linked', 'not verified', 'verified too recently', 'no challenge', 'challenge for something else', 'wrong signature'] as $proof) {
                yield "{$route}: {$proof}" => [$route, $proof];
            }
        }
    }

    /** Whether an address is in use is answered only to a member who has proved it is them. */
    #[DataProvider('failedProofs')]
    public function testAFailedProofAnswersTheSameForAFreeAndATakenAddress(string $route, string $proof): void
    {
        $answers = [];
        foreach (['free@example.com', 'taken@example.com'] as $email) {
            $GLOBALS['__bcc_wc']['challenges'] = [];
            $answers[$email] = self::askForAddress($route, $email, $proof);
        }

        self::assertGreaterThanOrEqual(400, $answers['free@example.com'][0], 'precondition: the proof fails');
        self::assertNotSame(429, $answers['free@example.com'][0], 'precondition: not the limit');
        self::assertSame($answers['free@example.com'], $answers['taken@example.com']);
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);
        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);
    }

    public function testAProvenMemberIsToldThatARecoveryEmailIsInUse(): void
    {
        [$status, $err] = self::askForAddress('recovery', 'taken@example.com', 'good');

        self::assertSame(409, $status);
        self::assertSame('bcc_conflict', $err['code']);
        self::assertSame('That email is already in use.', $err['message']);
        self::assertFalse(self::challengeIsLive(), 'answered after the proof');
        self::assertSame([], $GLOBALS['__bcc_ph']['mail'], 'nothing is staged or mailed');
        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);

        [$status] = self::askForAddress('recovery', 'free@example.com', 'good');
        self::assertSame(200, $status, 'control: a free address, with a new signature');
    }

    /** The member's own address, stored but not confirmed yet, is not somebody else's. */
    public function testTheMembersOwnUnconfirmedAddressIsNotInUse(): void
    {
        self::newWalletAccount(600);
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'first@example.com';
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = '0';

        [$status] = self::addRecoveryEmail();

        self::assertSame(200, $status);
    }

    /** A typing mistake is still answered before the signature is spent. */
    public function testAnUnusableRecoveryEmailDoesNotSpendTheChallenge(): void
    {
        foreach (['', 'not-an-address', self::PLACEHOLDER] as $email) {
            [$status] = self::askForAddress('recovery', $email, 'good');
            self::assertSame(422, $status, $email);
            self::assertTrue(self::challengeIsLive(), $email);
        }
    }

    /**
     * Ask one of the two routes for $email with the named kind of proof.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function askForAddress(string $route, string $email, string $proof): array
    {
        $recovery = $route === 'recovery';
        $GLOBALS['__bcc_ph']['users'][self::OTHER] = ['email' => 'taken@example.com', 'login' => 'u71', 'display' => 'User 71'];
        // Neither account has a password, so both routes take the wallet proof.
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '0';
        if ($recovery) {
            $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        }
        if ($proof === 'verified too recently') {
            self::verifiedAgo(1, 3600);
        }

        $address = ['not linked' => self::FOREIGN, 'not verified' => self::UNVERIFIED][$proof] ?? self::WALLET;
        $purpose = $recovery === ($proof === 'challenge for something else')
            ? WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE
            : WalletChallenge::PURPOSE_VERIFY;
        $sig = $proof === 'no challenge' ? 'sig-of:nothing' : self::sign($purpose, $address);
        if ($proof === 'wrong signature') {
            $sig = 'not-a-signature';
        }

        return self::call(
            $recovery ? [new RecoveryEmailEndpoint(), 'requestRecoveryEmail'] : [new MyAccountEndpoint(), 'patchEmail'],
            ['email' => $email] + ($proof === 'no proof' ? [] : self::walletProof($sig, $address))
        );
    }

    /**
     * The "proven" mark can't be read: "try again", not "you already have an
     * email address", and nothing is spent or changed.
     */
    public function testAnUnreadableEmailMarkIsTryAgainOnBothRecoveryEmailRoutes(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER][AuthSupport::META_EMAIL_VERIFIED] = '0';
        $sig = self::sign(WalletChallenge::PURPOSE_VERIFY);
        $otp = PendingEmailService::stage(self::USER, 'first@example.com', PendingEmailService::PURPOSE_RECOVERY);
        UserMetaRepository::$unreadableKeys[AuthSupport::META_EMAIL_VERIFIED] = true;

        foreach ([
            ['requestRecoveryEmail', ['email' => 'first@example.com'] + self::walletProof($sig)],
            ['verifyRecoveryEmail', ['code' => $otp]],
        ] as [$route, $params]) {
            [$status, $err] = self::call([new RecoveryEmailEndpoint(), $route], $params);
            self::assertSame(503, $status, $route);
            self::assertSame('bcc_unavailable', $err['code'] ?? null, $route);
            self::assertStringContainsString('try again', $err['message'] ?? '', $route);
        }
        self::assertTrue(self::challengeIsLive(), 'the signature can be used again');
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);
        self::assertSame('me@example.com', $GLOBALS['__bcc_ph']['users'][self::USER]['email']);

        UserMetaRepository::$unreadableKeys = [];
        [$status] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => $otp]);
        self::assertSame(200, $status, 'the same code works afterwards');
    }

    public function testRecoveryEmailNeedsAnEstablishedWalletToo(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::verifiedAgo(1, 3600);
        $sig = self::sign(WalletChallenge::PURPOSE_VERIFY);

        [$status, $err] = self::call([new RecoveryEmailEndpoint(), 'requestRecoveryEmail'], ['email' => 'first@example.com'] + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertStringContainsString('verified too recently', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);

        self::verifiedAgo(1, 49 * 3600);
        self::signIn(['auth_time' => time() - 60 * 3600]);
        [$status] = self::call([new RecoveryEmailEndpoint(), 'requestRecoveryEmail'], ['email' => 'first@example.com'] + self::walletProof($sig));
        self::assertSame(403, $status, 'and verified before this sign-in');
    }

    // ── Signup-wallet exception (recovery email, first email only) ──────

    /**
     * A wallet-only account created $agoSeconds ago, still on its placeholder
     * email, whose signup wallet (link 1) was verified $linkedAfter seconds
     * after creation.
     */
    private static function newWalletAccount(int $agoSeconds, int $linkedAfter = 30): int
    {
        $registered = time() - $agoSeconds;
        $GLOBALS['__bcc_ph']['users'][self::USER]['email']      = self::PLACEHOLDER;
        $GLOBALS['__bcc_ph']['users'][self::USER]['registered'] = $registered;
        self::verifiedAgo(1, $agoSeconds - $linkedAfter);
        // POST /auth/wallet-signup marks link 1 as the signup wallet.
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_SIGNUP_WALLET_LINK] = '1';
        return $registered;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function addRecoveryEmail(string $address = self::WALLET): array
    {
        $sig = self::sign(WalletChallenge::PURPOSE_VERIFY, $address);
        return self::call(
            [new RecoveryEmailEndpoint(), 'requestRecoveryEmail'],
            ['email' => 'first@example.com'] + self::walletProof($sig, $address)
        );
    }

    public function testTheSignupWalletAddsTheFirstEmailRightAfterSignUp(): void
    {
        // (a) ten minutes after sign-up, the wallet is only minutes old.
        self::newWalletAccount(600);

        [$status, $data] = self::addRecoveryEmail();

        self::assertSame(200, $status);
        self::assertTrue($data['ok']);
        self::assertNotEmpty($GLOBALS['__bcc_ph']['mail'], 'the code went out');
    }

    public function testNoSessionTimeConditionAppliesToTheSignupWallet(): void
    {
        // (h) the session began before the wallet was verified, which the
        // full rule refuses; the signup wallet's own signature is the proof.
        self::newWalletAccount(600);
        self::signIn(['auth_time' => time() - 3600]);

        [$status] = self::addRecoveryEmail();

        self::assertSame(200, $status);
    }

    public function testTheExceptionEndsFortyEightHoursAfterSignUp(): void
    {
        // (b) 49h after sign-up the full rule applies; this session began
        // before the wallet was verified, so the full rule refuses.
        $registered = self::newWalletAccount(49 * 3600);
        self::signIn(['auth_time' => $registered]);

        [$status, $err] = self::addRecoveryEmail();

        self::assertSame(403, $status);
        self::assertSame('This wallet was verified after you signed in. Sign out, sign back in, and try again.', $err['message']);
    }

    public function testAWalletLinkedAfterSignUpGetsTheFullRule(): void
    {
        // (c) a second wallet, linked 30 minutes after sign-up.
        $registered = self::newWalletAccount(3600);
        $second = '0x00000000000000000000000000000000000000dd';
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 4, 'user_id' => self::USER, 'chain_id' => 1, 'address' => $second, 'verified_at' => $registered + 1800];

        [$status, $err] = self::addRecoveryEmail($second);

        self::assertSame(403, $status);
        self::assertStringContainsString('verified too recently', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_ph']['mail']);
    }

    public function testAWalletLinkedRightAfterAnOauthSignUpIsNotASignupWallet(): void
    {
        // An OAuth / password account links a wallet two minutes after
        // signing up: verified close to user_registered, earliest, inside
        // 48h — but not created by wallet sign-up, so no marker.
        self::newWalletAccount(600, 120);
        unset($GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_SIGNUP_WALLET_LINK]);

        [$status] = self::addRecoveryEmail();

        self::assertSame(403, $status);
    }

    public function testOnlyTheEarliestWalletCountsAsTheSignupWallet(): void
    {
        // (d) the marked link, but another wallet was verified earlier.
        $registered = self::newWalletAccount(3600, 200);
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 5, 'user_id' => self::USER, 'chain_id' => 1, 'address' => '0x00000000000000000000000000000000000000ee', 'verified_at' => $registered + 10];

        [$status] = self::addRecoveryEmail();

        self::assertSame(403, $status);
    }

    public function testARelinkedSignupWalletIsNotTheSignupWallet(): void
    {
        // (e) unlinked, then linked again an hour after sign-up: a new row.
        $registered = self::newWalletAccount(7200);
        $GLOBALS['__bcc_wc']['links'] = array_values(array_filter($GLOBALS['__bcc_wc']['links'], static fn (array $l): bool => $l['id'] !== 1));
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 6, 'user_id' => self::USER, 'chain_id' => 1, 'address' => self::WALLET, 'verified_at' => $registered + 3600];
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_SIGNUP_WALLET_LINK], 'the marker still names the old row');

        [$status] = self::addRecoveryEmail();

        self::assertSame(403, $status);
    }

    public function testTheExceptionNeverReachesAnAccountWithARealEmail(): void
    {
        // (f) the first-email guard answers before any wallet check.
        self::newWalletAccount(600);
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'real@example.com';

        [$status] = self::addRecoveryEmail();

        self::assertSame(409, $status);
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function confirmRoutes(): array
    {
        return [
            // Plain strings: providers run before setUp() loads the core stubs.
            'email change'    => ['patchEmail', ['email' => 'new@example.com'], 'confirm_email_change'],
            'password change' => ['patchPassword', ['password' => 'a brand new passphrase'], 'confirm_password_change'],
            'delete'          => ['deleteAccount', ['confirm' => 'DELETE'], 'confirm_account_delete'],
        ];
    }

    /** @param array<string, string> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('confirmRoutes')]
    public function testTheConfirmRoutesNeverTakeTheSignupException(string $method, array $input, string $purpose): void
    {
        // (g) same new account, same signup wallet: still the full rule.
        self::newWalletAccount(600);
        $sig = self::sign($purpose);

        [$status, $err] = self::call([new MyAccountEndpoint(), $method], $input + self::walletProof($sig));

        self::assertSame(403, $status);
        self::assertStringContainsString('verified too recently', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    // ── F-332: an email given at wallet sign-up; recovery availability ──

    private static function verifyCode(string $email, string $code): int
    {
        return (new \BCC\Trust\Core\REST\Auth\EmailVerificationController())->verifyEmail(
            new \WP_REST_Request(['email' => $email, 'code' => $code])
        )->get_status();
    }

    public function testAnEmailGivenAtWalletSignUpCountsOnlyOnceItsCodeIsVerified(): void
    {
        // Wallet sign-up with an email: user_email set, flag '0', code mailed.
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'typed@example.com';
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = '0';
        \BCC\Trust\Core\REST\Auth\AuthSupport::storeOtpForUser(self::USER, '123456', 'typed@example.com');
        self::assertFalse(AccountRecoveryService::hasRecoveryEmail(self::USER), 'pending: not a way back in yet');

        self::assertNotSame(200, self::verifyCode('typed@example.com', '000000'));
        self::assertFalse(AccountRecoveryService::hasRecoveryEmail(self::USER), 'a wrong code changes nothing');

        self::assertSame(200, self::verifyCode('typed@example.com', '123456'));
        self::assertTrue(AccountRecoveryService::hasRecoveryEmail(self::USER));
    }

    public function testAnExpiredCodeLeavesThePendingEmailUncounted(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'typed@example.com';
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = '0';
        // No stored code: expired (or never sent).

        self::assertNotSame(200, self::verifyCode('typed@example.com', '123456'));
        self::assertFalse(AccountRecoveryService::hasRecoveryEmail(self::USER));
    }

    public function testALegacyEmailWithNoFlagStillCounts(): void
    {
        unset($GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified']);
        self::assertTrue(AccountRecoveryService::hasRecoveryEmail(self::USER));

        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::assertFalse(AccountRecoveryService::hasRecoveryEmail(self::USER), 'the placeholder never counts');
    }

    public function testAPendingTypoCanBeReplacedThroughTheRecoveryRoute(): void
    {
        // Signed up with a wallet and a mistyped email that was never verified.
        self::newWalletAccount(600);
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'typo@exmaple.com';
        $GLOBALS['__bcc_ph']['meta'][self::USER]['_bcc_email_verified'] = '0';

        [$status, $data] = self::addRecoveryEmail();

        self::assertSame(200, $status);
        self::assertTrue($data['ok']);
    }

    /**
     * "Available now": exactly $reason, at an instant bracketed by two clock
     * reads. Not assertSame(['at' => time(), …]): that time() is read BEFORE
     * the call, and the code's own read can land in the next second (F-577).
     */
    private static function assertAvailableNow(string $reason): void
    {
        $before       = time();
        $availability = AccountCredentialCheck::recoveryEmailAvailability(self::USER);
        $after        = time();

        self::assertSame(['at', 'reason'], array_keys($availability));
        self::assertSame($reason, $availability['reason']);
        self::assertGreaterThanOrEqual($before, $availability['at']);
        self::assertLessThanOrEqual($after, $availability['at']);
    }

    public function testAvailabilityIsNowForTheSignupWallet(): void
    {
        self::newWalletAccount(600);

        self::assertAvailableNow('signup_wallet');
    }

    public function testAvailabilityWaitsFor48HoursOnANewWallet(): void
    {
        // A placeholder account whose only wallet (not a signup wallet)
        // was verified an hour ago, before this sign-in.
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        // Derived from the stamped instant, not a fresh time() (F-577).
        $verifiedAt = self::verifiedAgo(1, 3600);

        self::assertSame(
            ['at' => $verifiedAt + 48 * 3600, 'reason' => 'wallet_age'],
            AccountCredentialCheck::recoveryEmailAvailability(self::USER)
        );
    }

    public function testAvailabilityIsNowForAnOldWallet(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;

        self::assertAvailableNow('wallet_age');
    }

    public function testAvailabilityTakesTheEarliestQualifyingWallet(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::verifiedAgo(1, 10 * 3600);
        $earliest = time() - 20 * 3600;
        $GLOBALS['__bcc_wc']['links'][] = ['id' => 7, 'user_id' => self::USER, 'chain_id' => 1, 'address' => '0x00000000000000000000000000000000000000ff', 'verified_at' => $earliest];

        self::assertSame($earliest + 48 * 3600, AccountCredentialCheck::recoveryEmailAvailability(self::USER)['at']);
    }

    public function testAvailabilityIsNullForAWalletVerifiedAfterThisSignIn(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::verifiedAgo(1, 3600);
        self::signIn(['auth_time' => time() - 2 * 3600]);

        self::assertSame(['at' => null, 'reason' => null], AccountCredentialCheck::recoveryEmailAvailability(self::USER));
    }

    public function testAvailabilityIsNullOnceTheAccountHasARecoveryEmail(): void
    {
        self::assertTrue(AccountRecoveryService::hasRecoveryEmail(self::USER));
        self::assertSame(['at' => null, 'reason' => null], AccountCredentialCheck::recoveryEmailAvailability(self::USER));
    }

    public function testTheWalletsPostureRendersAvailabilityAsIsoOrNull(): void
    {
        $render = new \ReflectionMethod(\BCC\Trust\Onchain\Controllers\WalletController::class, 'recoveryAvailability');
        $render->setAccessible(true);

        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        $verifiedAt = self::verifiedAgo(1, 3600);
        self::assertSame(
            ['available_at' => gmdate('Y-m-d\TH:i:s\Z', $verifiedAt + 48 * 3600), 'available_reason' => 'wallet_age'],
            $render->invoke(null, self::USER)
        );

        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'real@example.com';
        self::assertSame(['available_at' => null, 'available_reason' => null], $render->invoke(null, self::USER));
    }

    public function testRecoveryEmailStillAttachesAFirstEmailToAPlaceholderAccount(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        $sig = self::sign(WalletChallenge::PURPOSE_VERIFY);

        [$status, $data] = self::call([new RecoveryEmailEndpoint(), 'requestRecoveryEmail'], ['email' => 'first@example.com'] + self::walletProof($sig));

        self::assertSame(200, $status);
        self::assertTrue($data['ok']);
        self::assertSame([WalletChallenge::PURPOSE_VERIFY], self::consumedPurposes(), 'the ordinary verify challenge, as before');
    }

    public function testARecoveryStagedOnThePlaceholderCannotOverwriteARealEmailSetSince(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        $otp = PendingEmailService::stage(self::USER, 'first@example.com', PendingEmailService::PURPOSE_RECOVERY);
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'real@example.com';

        [$status] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => $otp]);

        self::assertSame(409, $status);
        self::assertSame('real@example.com', $GLOBALS['__bcc_ph']['users'][self::USER]['email']);
    }

    public function testConfirmingARecoveryEmailSignsOutOtherSessionsAndContinuesThisOne(): void
    {
        // Parity with the email-change confirm and the verify-email
        // sign-in: the account gained the email it can be recovered through.
        $jwt = \BCC\Trust\Core\Support\JwtToken::class;
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        $otherDevice = $jwt::encodeNewSession(self::USER, 'handle' . self::USER);
        $start = time() - 88 * 86400;
        self::signIn(['auth_time' => $start]);
        $otp = PendingEmailService::stage(self::USER, 'first@example.com', PendingEmailService::PURPOSE_RECOVERY);

        [$status, $data] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => $otp]);

        self::assertSame(200, $status);
        self::assertSame('first@example.com', $data['email']);
        self::assertSame('Bearer', $data['token_type']);
        self::assertEqualsWithDelta(2 * 86400, $data['expires_in'], 5, 'two days are left of the ninety');

        $fresh = $jwt::decode($data['token']);
        self::assertTrue($fresh['ok'], 'the fresh token works');
        self::assertSame($start, $fresh['payload']['auth_time'], 'it continues this session: the sign-in time is kept');

        self::assertSame($jwt::ERR_REVOKED, $jwt::decode($otherDevice)['error'] ?? null, 'every earlier session is signed out');
        self::assertSame($jwt::ERR_REVOKED, $jwt::decode(substr($_SERVER['HTTP_AUTHORIZATION'], 7))['error'] ?? null, 'including the token it replaced');
    }

    public function testAWrongRecoveryCodeSignsNobodyOut(): void
    {
        $jwt = \BCC\Trust\Core\Support\JwtToken::class;
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        $otherDevice = $jwt::encodeNewSession(self::USER, 'handle' . self::USER);
        $otp = PendingEmailService::stage(self::USER, 'first@example.com', PendingEmailService::PURPOSE_RECOVERY);

        [$status, $err] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => $otp === '000000' ? '111111' : '000000']);

        self::assertSame(422, $status);
        // F-294: the same code as /auth/verify-email and the email-change
        // confirm ("stay on the code form"), not bcc_invalid_request.
        self::assertSame('bcc_invalid_otp', $err['code'] ?? null);
        self::assertSame('Incorrect code. Check the latest email and try again.', $err['message'] ?? null);
        self::assertTrue($jwt::decode($otherDevice)['ok'], 'no credential changed, so no session ends');

        [$status] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => $otp]);
        self::assertSame(200, $status, 'the pending entry survives a wrong code: the right one still works');
    }

    public function testARecoveryConfirmWithNothingPendingSaysStartAgain(): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;

        [$status, $err] = self::call([new RecoveryEmailEndpoint(), 'verifyRecoveryEmail'], ['code' => '123456']);

        self::assertSame(400, $status);
        self::assertSame('bcc_invalid_request', $err['code'] ?? null, 'expired or never requested: start again, not "retry the code"');
    }

    // ── has_password ────────────────────────────────────────────────────

    public function testHasPasswordReadsTheFlagThenThePlaceholderThenUnknown(): void
    {
        $meta = AccountRecoveryService::META_HAS_PASSWORD;

        $GLOBALS['__bcc_ph']['meta'][self::USER][$meta] = '1';
        self::assertTrue(AccountRecoveryService::hasPassword(self::USER));

        $GLOBALS['__bcc_ph']['meta'][self::USER][$meta] = '0';
        self::assertFalse(AccountRecoveryService::hasPassword(self::USER));

        unset($GLOBALS['__bcc_ph']['meta'][self::USER][$meta]);
        self::assertNull(AccountRecoveryService::hasPassword(self::USER), 'an older account with a real email: unknown');

        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::assertFalse(AccountRecoveryService::hasPassword(self::USER), 'an older wallet signup no reset could ever reach');

        AccountRecoveryService::markHasPassword(self::USER);
        self::assertTrue(AccountRecoveryService::hasPassword(self::USER));
    }

    // ── email_confirmed ─────────────────────────────────────────────────

    /** @return array<string, array{string|null, string, bool|null}> */
    public static function emailConfirmedCases(): array
    {
        return [
            'proven'                     => ['1', 'real@example.com', true],
            'waiting for its code'       => ['0', 'real@example.com', false],
            'from before the flag'       => [null, 'real@example.com', false],
            'a wallet placeholder'       => [null, self::PLACEHOLDER, null],
            'a placeholder, marker 0'    => ['0', self::PLACEHOLDER, null],
            'a placeholder, marker 1'    => ['1', self::PLACEHOLDER, null],
            'no address'                 => ['1', '', null],
            'an address that is no email' => ['0', 'not-an-email', null],
        ];
    }

    #[DataProvider('emailConfirmedCases')]
    public function testEmailConfirmedTellsProvenFromUnprovenFromNothingToConfirm(?string $marker, string $email, ?bool $expected): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = $email;
        unset($GLOBALS['__bcc_ph']['meta'][self::USER][\BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED]);
        if ($marker !== null) {
            $GLOBALS['__bcc_ph']['meta'][self::USER][\BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED] = $marker;
        }

        self::assertSame($expected, AccountRecoveryService::emailConfirmed(self::USER));
        self::assertNull(AccountRecoveryService::emailConfirmed(0), 'no account, nothing to confirm');
    }

    public function testTheWalletsRecoveryBlockCarriesEmailConfirmedAndNoAddress(): void
    {
        $posture = new \ReflectionMethod(\BCC\Trust\Onchain\Controllers\WalletController::class, 'recoveryPosture');
        $posture->setAccessible(true);
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = 'real@example.com';
        unset($GLOBALS['__bcc_ph']['meta'][self::USER][\BCC\Trust\Core\REST\Auth\AuthSupport::META_EMAIL_VERIFIED]); // from before the flag

        $block = $posture->invoke(null, self::USER, 2);

        self::assertFalse($block['email_confirmed'], 'unproven, though it already counts as a recovery email');
        self::assertTrue($block['has_recovery_email']);
        self::assertSame(2, $block['verified_wallet_count']);
        self::assertSame(
            ['available_at', 'available_reason', 'email_confirmed', 'has_password', 'has_recovery_email', 'verified_wallet_count'],
            (static function (array $b): array { ksort($b); return array_keys($b); })($block),
            'the existing fields, plus email_confirmed'
        );
        self::assertStringNotContainsString('real@example.com', (string) json_encode($block), 'the address is not in the block');
    }

    /** F-294 (user decision): settings accept the same 8-character minimum as sign-up and reset. */
    public function testAnEightCharacterPasswordIsAcceptedLikeAtSignup(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'eightchr'] + self::walletProof($sig));

        self::assertSame(200, $status, 'settings used to demand 10');
        self::assertSame('eightchr', $GLOBALS['__bcc_ph']['passwords'][self::USER]);
    }

    public function testSevenCharactersAreStillTooShort(): void
    {
        $sig = self::sign(WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE);

        [$status] = self::call([new MyAccountEndpoint(), 'patchPassword'], ['password' => 'sevench'] + self::walletProof($sig));

        self::assertSame(422, $status);
    }

    // ── A wallet is added only in the form of its own chain ─────────────

    private const TAIL = 'qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq';

    /** @return array<string, array{string, string, int}> chain, address, status */
    public static function chainForms(): array
    {
        return [
            'own form'                    => ['cosmos', 'cosmos1' . self::TAIL, 200],
            'own form, THORChain'         => ['thorchain', 'thor1' . self::TAIL, 200],
            'another form'                => ['cosmos', 'osmo1' . self::TAIL, 400],
            'another form, THORChain'     => ['thorchain', 'cosmos1' . self::TAIL, 400],
            'the chain has no prefix yet' => ['jackal', 'jkl1' . self::TAIL, 503],
            'no prefix on this family'    => ['ethereum', self::WALLET, 200],
        ];
    }

    #[DataProvider('chainForms')]
    public function testTheTextForAddingAWalletIsIssuedOnlyForTheChainsOwnForm(string $chain, string $address, int $expected): void
    {
        [$status] = self::call([new WalletAuthController(), 'nonce'], ['chain_slug' => $chain, 'wallet_address' => $address]);

        self::assertSame($expected, $status);
        self::assertCount($expected === 200 ? 1 : 0, $GLOBALS['__bcc_wc']['issued']);
    }

    /** Asked again at the link itself: a text may be older than the rule. */
    #[DataProvider('chainForms')]
    public function testLinkingAsksForTheChainsOwnForm(string $chain, string $address, int $expected): void
    {
        $GLOBALS['__bcc_wc']['links'] = [];
        WalletIdentityService::generateChallenge(self::USER, $chain, 0, $address);

        [$status] = self::call([new WalletAuthController(), 'walletLink'], ['wallet_address' => $address, 'signature' => 'sig']);

        self::assertSame($expected === 200 ? 403 : $expected, $status, '403 = the stub refuses every link it is asked for');
        self::assertCount($expected === 200 ? 1 : 0, $GLOBALS['__bcc_wc']['linked'] ?? []);
        self::assertSame([], $GLOBALS['__bcc_wc']['consumed'], 'a refusal uses nothing up');
    }

    /** Confirming a change uses a wallet that is linked already, in whatever form. */
    public function testAWalletStoredEarlierInAnotherFormStillGetsAConfirmationText(): void
    {
        [$status] = self::call([new WalletAuthController(), 'nonce'], [
            'chain_slug'     => 'cosmos',
            'wallet_address' => 'osmo1' . self::TAIL,
            'purpose'        => WalletChallenge::PURPOSE_CONFIRM_PASSWORD_CHANGE,
        ]);

        self::assertSame(200, $status);
    }

    /** @return array<string, array{string, int, string, int}> chain, its id in the stubs, address, status when it is not the caller's link there */
    public static function linkedInAnUnusualForm(): array
    {
        return [
            'another form'                => ['cosmos', 4, 'osmo1' . self::TAIL, 400],
            'the chain has no prefix yet' => ['jackal', 9, 'jkl1' . self::TAIL, 503],
        ];
    }

    private static function link(int $userId, int $chainId, string $address): void
    {
        $GLOBALS['__bcc_wc']['links'][] = [
            'id' => 50, 'user_id' => $userId, 'chain_id' => $chainId, 'address' => $address, 'verified_at' => time() - 3 * 86400,
        ];
    }

    /** A wallet-only member adds a first recovery email, from the text to the code. */
    #[DataProvider('linkedInAnUnusualForm')]
    public function testAWalletLinkedEarlierStillAddsTheFirstRecoveryEmail(string $chain, int $chainId, string $address, int $otherwise): void
    {
        $GLOBALS['__bcc_ph']['users'][self::USER]['email'] = self::PLACEHOLDER;
        self::link(self::USER, $chainId, $address);

        [$status, $text] = self::call([new WalletAuthController(), 'nonce'], ['chain_slug' => $chain, 'wallet_address' => $address]);
        self::assertSame(200, $status);

        [$status, $data] = self::call([new RecoveryEmailEndpoint(), 'requestRecoveryEmail'], [
            'email'          => 'first@example.com',
            'wallet_address' => $address,
            'chain_slug'     => $chain,
            'signature'      => 'sig-of:' . $text['message'],
        ]);
        self::assertSame(200, $status);
        self::assertTrue($data['ok']);
        self::assertSame([WalletChallenge::PURPOSE_VERIFY], self::consumedPurposes());
    }

    /** Member, chain and address together: nobody else's link and no other chain opens it. */
    #[DataProvider('linkedInAnUnusualForm')]
    public function testOnlyTheCallersOwnLinkOnThatChainGetsTheText(string $chain, int $chainId, string $address, int $otherwise): void
    {
        self::link(self::OTHER, $chainId, $address);
        self::link(self::USER, $chainId + 1000, $address);

        [$status] = self::call([new WalletAuthController(), 'nonce'], ['chain_slug' => $chain, 'wallet_address' => $address]);

        self::assertSame($otherwise, $status);
        self::assertSame([], $GLOBALS['__bcc_wc']['issued']);
    }

    /** The text proves the link that exists; it can't make one. */
    #[DataProvider('linkedInAnUnusualForm')]
    public function testThatTextCannotLinkTheWallet(string $chain, int $chainId, string $address, int $otherwise): void
    {
        self::link(self::USER, $chainId, $address);
        [$status, $text] = self::call([new WalletAuthController(), 'nonce'], ['chain_slug' => $chain, 'wallet_address' => $address]);
        self::assertSame(200, $status);
        // Removed meanwhile, so "already linked" can't be what refuses it.
        $GLOBALS['__bcc_wc']['links'] = [];

        [$status] = self::call([new WalletAuthController(), 'walletLink'], ['wallet_address' => $address, 'signature' => 'sig-of:' . $text['message']]);

        self::assertSame($otherwise, $status);
        self::assertCount(0, $GLOBALS['__bcc_wc']['linked'] ?? []);
        self::assertSame([], $GLOBALS['__bcc_wc']['consumed']);
    }
}
