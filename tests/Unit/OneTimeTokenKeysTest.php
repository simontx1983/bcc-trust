<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\EmailVerificationController;
use BCC\Trust\Core\Services\ModerationQueueService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * One-time tokens are kept only as a hash.
 *
 * The email verify link, the 2FA challenge, the OAuth hand-off and the
 * moderation undo token are bearer secrets: whoever holds one can use it.
 * Each is stored in a transient (an options row, or the object cache) under
 * AuthSupport::twoFaChallengeKey($token), a hash, so a copy of the database
 * or a listing of cache keys holds no working token. Nothing stores the
 * token in a value either.
 *
 * And once an address is verified, every other verify link still out for
 * the account stops working: an old link in an old mail is not a way in.
 *
 * ## Isolation
 * Subprocess-only; setUp() loads the in-memory WordPress of
 * tests/Stubs/account-prehijack-stubs.php (with the stubs the email
 * verification path needs first).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OneTimeTokenKeysTest extends TestCase
{
    private const USER = 4401;
    private const OWN  = 'one-time@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/out-of-band-email-stubs.php';
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';

        $GLOBALS['__bcc_ph'] = [
            'users'             => [],
            'meta'              => [],
            'transients'        => [],
            'mail'              => [],
            'actions'           => [],
            'options'           => [],
            'audit'             => [],
            'canary'            => [],
            'core_email_notice' => [],
            'log_audit'         => [],
            'current_user'      => self::USER,
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };

        $GLOBALS['__bcc_ph']['users'][self::USER] = ['email' => self::OWN, 'login' => 'u' . self::USER, 'display' => 'User'];
        $GLOBALS['__bcc_ph']['meta'][self::USER]  = ['bcc_handle' => 'onetime', AuthSupport::META_EMAIL_VERIFIED => '0'];
    }

    // ── stored only as a hash ───────────────────────────────────────────

    public function testTheVerifyLinkIsStoredOnlyAsAHashAndStillWorks(): void
    {
        $token = bin2hex(random_bytes(32));
        AuthSupport::storeVerifyToken($token, self::USER, self::OWN);

        self::assertArrayHasKey('bcc_vt_' . AuthSupport::twoFaChallengeKey($token), self::transients());
        self::assertTokenNowhere($token);

        self::assertSame(self::USER, AuthSupport::consumeVerifyToken($token));
        self::assertSame([], self::keysStartingWith('bcc_vt_'), 'consumed');
    }

    public function testThe2faChallengeIsStoredOnlyAsAHashAndStillWorks(): void
    {
        $token = bin2hex(random_bytes(32));
        AuthSupport::store2faChallenge($token, self::USER);

        self::assertArrayHasKey('bcc_2fa_ct_' . AuthSupport::twoFaChallengeKey($token), self::transients());
        self::assertTokenNowhere($token);

        self::assertSame(self::USER, AuthSupport::peek2faChallenge($token));
        self::assertTrue(AuthSupport::rearm2faChallenge($token, self::USER), 're-armed under the same hash');
        self::assertTokenNowhere($token);
        self::assertSame(self::USER, AuthSupport::peek2faChallenge($token));

        AuthSupport::consume2faChallenge($token);
        self::assertNull(AuthSupport::peek2faChallenge($token), 'consumed');
        self::assertSame([], self::keysStartingWith('bcc_2fa_ct_'));
    }

    public function testTheOauthHandOffIsStoredOnlyAsAHashAndStillWorks(): void
    {
        $token = bin2hex(random_bytes(32));
        $data  = ['provider' => 'github', 'provider_id' => '4242', 'email' => self::OWN, 'display_name' => 'User'];
        AuthSupport::storeOauthProviderToken($token, $data);

        self::assertArrayHasKey('bcc_oauth_pt_' . AuthSupport::twoFaChallengeKey($token), self::transients());
        self::assertTokenNowhere($token);

        self::assertSame($data, AuthSupport::peekOauthProviderToken($token));
        AuthSupport::consumeOauthProviderToken($token);
        self::assertNull(AuthSupport::peekOauthProviderToken($token), 'consumed');
    }

    public function testTheModerationUndoTokenIsStoredOnlyAsAHashAndStillWorks(): void
    {
        $service = (new ReflectionClass(ModerationQueueService::class))->newInstanceWithoutConstructor();

        /** @var array{token: string, expires_at: string, ttl_seconds: int}|null $undo */
        $undo = (new ReflectionMethod(ModerationQueueService::class, 'issueUndoToken'))
            ->invoke($service, 7, 9, 'hide', 1, true, 11, null, null);
        self::assertIsArray($undo);
        $token = $undo['token'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token, '128 random bits');

        self::assertArrayHasKey('bcc_mod_undo_' . AuthSupport::twoFaChallengeKey($token), self::transients());
        self::assertTokenNowhere($token);

        /** @var array<string, mixed>|null $payload */
        $payload = (new ReflectionMethod(ModerationQueueService::class, 'consumeUndoToken'))->invoke($service, $token);
        self::assertIsArray($payload);
        self::assertSame(7, $payload['report_id']);
        self::assertSame(9, $payload['admin_user_id']);
        self::assertSame([], self::keysStartingWith('bcc_mod_undo_'), 'consumed');
    }

    // ── a verified address voids the other links ────────────────────────

    public function testOnceOneLinkVerifiesTheOtherLinksStopWorking(): void
    {
        AuthSupport::beginEmailVerification(self::USER, self::OWN);
        $first = self::lastLinkToken();
        AuthSupport::beginEmailVerification(self::USER, self::OWN);
        $second = self::lastLinkToken();
        self::assertNotSame($first, $second);

        self::assertSame(200, self::verify(['token' => $second])->get_status());
        self::assertSame('1', self::flag());

        $res = self::verify(['token' => $first]);
        self::assertSame(400, $res->get_status(), 'the older link is void');
        self::assertSame('bcc_invalid_verify_token', self::errorCode($res));
    }

    public function testOnceTheCodeVerifiesTheLinkStopsWorking(): void
    {
        AuthSupport::beginEmailVerification(self::USER, self::OWN);
        $token = self::lastLinkToken();
        self::assertSame(1, preg_match('/>\s*(\d{6})\s*</', self::lastMail()['html'], $m));

        self::assertSame(200, self::verify(['email' => self::OWN, 'code' => $m[1]])->get_status());

        self::assertSame(400, self::verify(['token' => $token])->get_status(), 'the link mailed with the code is void');
    }

    public function testALinkMailedAfterTheAddressIsVerifiedStillWorks(): void
    {
        AuthSupport::beginEmailVerification(self::USER, self::OWN);
        self::assertSame(200, self::verify(['token' => self::lastLinkToken()])->get_status());

        // A later resend mails a link under the new generation: it works.
        $GLOBALS['__bcc_ph']['meta'][self::USER][AuthSupport::META_EMAIL_VERIFIED] = '0';
        AuthSupport::beginEmailVerification(self::USER, self::OWN);

        self::assertSame(200, self::verify(['token' => self::lastLinkToken()])->get_status());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function transients(): array
    {
        /** @var array<string, mixed> $t */
        $t = $GLOBALS['__bcc_ph']['transients'];
        return $t;
    }

    /** @return list<string> */
    private static function keysStartingWith(string $prefix): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys(self::transients())),
            static fn(string $k): bool => str_starts_with($k, $prefix)
        ));
    }

    /** The raw token is in no transient name and in no stored value. */
    private static function assertTokenNowhere(string $token): void
    {
        foreach (self::transients() as $key => $value) {
            self::assertStringNotContainsString($token, (string) $key, 'no raw token in a name');
            self::assertStringNotContainsString($token, serialize($value), 'no raw token in a value: ' . $key);
        }
    }

    /** @return array{to: string, subject: string, html: string} */
    private static function lastMail(): array
    {
        $mails = $GLOBALS['__bcc_ph']['mail'];
        self::assertNotEmpty($mails, 'a mail was sent');
        return end($mails);
    }

    private static function lastLinkToken(): string
    {
        self::assertSame(1, preg_match('#/verify-email\?token=([a-f0-9]{64})#', self::lastMail()['html'], $m));
        return $m[1];
    }

    /** @param array<string, string> $params */
    private static function verify(array $params): \WP_REST_Response
    {
        return (new EmailVerificationController())->verifyEmail(new \WP_REST_Request($params));
    }

    private static function errorCode(\WP_REST_Response $res): ?string
    {
        $data = $res->get_data();
        return is_array($data) ? ($data['error']['code'] ?? null) : null;
    }

    private static function flag(): string
    {
        return (string) ($GLOBALS['__bcc_ph']['meta'][self::USER][AuthSupport::META_EMAIL_VERIFIED] ?? '');
    }
}
