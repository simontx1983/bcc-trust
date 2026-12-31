<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Admin\SessionsPage;
use BCC\Trust\Core\REST\Auth\SessionController;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * One sign-in lasts at most 90 days, however often it is renewed.
 *
 *   - counted from the real sign-in (`auth_time`), never from a renewal;
 *   - a token that continues a sign-in never ends after day 90, whichever
 *     route makes it;
 *   - past day 90 nothing is renewed: the answer of any ended sign-in, and
 *     nothing is written;
 *   - a token that doesn't say when its sign-in began is not renewed, but
 *     works until its own end;
 *   - `expires_in` says how long the new token really lives.
 *
 * Runs the REAL SessionController and JwtToken.
 *
 * ## Isolation
 * Subprocess-only; setUp() loads bcc-core's DegradationMetrics, then
 * tests/Stubs/auth-session-stubs.php and tests/Stubs/account-prehijack-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignInLastsAtMostNinetyDaysTest extends TestCase
{
    private const USER = 9090;
    private const DAY  = 86400;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Observability/DegradationMetrics.php');
        require_once __DIR__ . '/../Stubs/auth-session-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users'      => [self::USER => ['email' => 'u@example.com', 'login' => 'u9090', 'display' => 'U']],
            'meta'       => [self::USER => ['bcc_handle' => 'handle9090']],
            'transients' => [],
            'mail'       => [],
            'actions'    => [],
            'options'    => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    private static function refresh(string $token): \WP_REST_Response
    {
        $req = new \WP_REST_Request([]);
        $req->set_header('Authorization', 'Bearer ' . $token);

        return (new SessionController())->refresh($req);
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        return (array) json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    /** What the sign-in's renewals and sign-outs left in the member's data. @return array<string, mixed> */
    private static function memberData(): array
    {
        return $GLOBALS['__bcc_ph']['meta'][self::USER];
    }

    public function testTheLimitIsNinetyDays(): void
    {
        self::assertSame(90 * self::DAY, JwtToken::MAX_SESSION_SECONDS);
    }

    /** @return iterable<string, array{int, int}> days since the sign-in, days the new token lives */
    public static function renewals(): iterable
    {
        yield 'the first day'                  => [1, 7];
        yield 'the last full week'             => [83, 7];
        yield 'less than a week left'          => [86, 4];
        yield 'the last day'                   => [89, 1];
    }

    #[DataProvider('renewals')]
    public function testARenewedTokenNeverEndsAfterDayNinety(int $daysIn, int $daysLeft): void
    {
        $signedIn = time() - $daysIn * self::DAY;

        $answer = self::refresh(JwtToken::encode(self::USER, 'handle9090', ['auth_time' => $signedIn]));

        self::assertSame(200, $answer->get_status());
        $data = $answer->get_data()['data'];
        $new  = self::claims((string) $data['token']);
        self::assertLessThanOrEqual($signedIn + JwtToken::MAX_SESSION_SECONDS, $new['exp']);
        self::assertEqualsWithDelta(time() + $daysLeft * self::DAY, $new['exp'], 3);
        self::assertEqualsWithDelta($new['exp'] - $new['iat'], $data['expires_in'], 1, 'expires_in is the token\'s real life');
        self::assertSame($signedIn, $new['auth_time'], 'the count goes on from the same sign-in');
    }

    /** Renewed again and again, each time from the newest token: day 90 doesn't move. */
    public function testRenewingAgainAndAgainDoesNotMoveTheEnd(): void
    {
        $signedIn = time() - 85 * self::DAY;
        $token    = JwtToken::encode(self::USER, 'handle9090', ['auth_time' => $signedIn]);

        for ($i = 0; $i < 5; $i++) {
            $answer = self::refresh($token);
            self::assertSame(200, $answer->get_status());
            $token = (string) $answer->get_data()['data']['token'];
        }

        self::assertEqualsWithDelta($signedIn + JwtToken::MAX_SESSION_SECONDS, self::claims($token)['exp'], 3);
        self::assertLessThanOrEqual($signedIn + JwtToken::MAX_SESSION_SECONDS, self::claims($token)['exp']);
    }

    /** @return iterable<string, array{int, int}> seconds since the sign-in, seconds until the token's own end */
    public static function pastTheLimit(): iterable
    {
        yield 'to the second'                              => [90 * self::DAY, 3600];
        yield 'long past'                                  => [200 * self::DAY, 3600];
        yield 'ended with the limit, still in its grace'   => [90 * self::DAY + 600, -600];
    }

    #[DataProvider('pastTheLimit')]
    public function testPastDayNinetyNothingIsRenewedAndNothingIsWritten(int $sinceSignIn, int $untilEnd): void
    {
        $token  = JwtToken::encode(self::USER, 'handle9090', [
            'auth_time' => time() - $sinceSignIn,
            'exp'       => time() + $untilEnd,
        ]);
        $before = self::memberData();

        $answer = self::refresh($token);

        self::assertSame(401, $answer->get_status());
        $error = $answer->get_data()['error'];
        self::assertSame(['bcc_unauthorized', 'Token cannot be refreshed.'], [$error['code'], $error['message']]);
        self::assertSame($before, self::memberData());
        $kinds = array_column(array_column(array_filter(
            $GLOBALS['__bcc_ph']['audit_log'] ?? [],
            static fn (array $line): bool => $line[0] === '[bcc-trust] sign-in renewal refused'
        ), 1), 'kind');
        self::assertSame(['ended'], $kinds, 'counted as a sign-in that ended');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function withoutAStart(): iterable
    {
        yield 'no date at all'  => [[]];
        yield 'an unknown date' => [['auth_time' => 0]];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('withoutAStart')]
    public function testASignInWithoutADateRunsToItsOwnEndAndIsNotRenewed(array $claims): void
    {
        $token = JwtToken::encode(self::USER, 'handle9090', $claims);

        self::assertSame(401, self::refresh($token)->get_status());

        self::assertTrue(JwtToken::decode($token)['ok'], 'a refused renewal takes nothing away');
        self::assertEqualsWithDelta(time() + 7 * self::DAY, self::claims($token)['exp'], 2);
    }

    /** The other routes that make a token for the same sign-in (a new password, a removed wallet) keep the limit. */
    public function testEveryContinuedTokenKeepsTheLimit(): void
    {
        $signedIn = time() - 88 * self::DAY;
        $token    = JwtToken::encode(self::USER, 'handle9090', ['auth_time' => $signedIn]);

        [$new, $says] = self::continued($token);

        self::assertSame($signedIn, $new['auth_time']);
        self::assertEqualsWithDelta($signedIn + JwtToken::MAX_SESSION_SECONDS, $new['exp'], 2);
        self::assertEqualsWithDelta($new['exp'] - $new['iat'], $says, 1, 'the life it names is the token\'s real one');

        self::assertSame(0, JwtToken::continuationLifetime(['started_at' => time() - 91 * self::DAY, 'ends_at' => time() + self::DAY]), 'never a negative life');
    }

    /**
     * Continued again and again, a sign-in without a date still ends with the
     * token it had.
     *
     * @param array<string, mixed> $claims
     */
    #[DataProvider('withoutAStart')]
    public function testContinuingASignInWithoutADateDoesNotMoveItsEnd(array $claims): void
    {
        $end   = time() + 2 * self::DAY;
        $token = JwtToken::encode(self::USER, 'handle9090', ['exp' => $end] + $claims);

        for ($i = 0; $i < 3; $i++) {
            [$new, $says, $token] = self::continued($token);
            self::assertSame(0, $new['auth_time']);
            self::assertLessThanOrEqual($end, $new['exp']);
            self::assertEqualsWithDelta($end, $new['exp'], 3);
            self::assertEqualsWithDelta($new['exp'] - $new['iat'], $says, 1);
        }
        self::assertSame(401, self::refresh($token)->get_status(), 'and is not renewed');
    }

    /** Neither the start nor the end can be read: an hour, whatever the presented token said. */
    public function testAnUnreadableSignInGetsAnHour(): void
    {
        $dated = JwtToken::encode(self::USER, 'handle9090', ['auth_time' => time() - self::DAY]);
        $other = JwtToken::encode(self::USER + 1, 'other', ['auth_time' => time() - self::DAY]);

        foreach (['no token' => null, 'not a token' => $dated . 'x', 'somebody else\'s' => $other] as $case => $token) {
            [$new, $says] = self::continued($token);
            self::assertSame(0, $new['auth_time'], $case);
            self::assertSame(3600, $says, $case);
            self::assertEqualsWithDelta(time() + 3600, $new['exp'], 2, $case);
        }
    }

    /**
     * What the routes that continue a sign-in do: read the presented token,
     * then make the next one.
     *
     * @return array{array<string, mixed>, int, string} the new token's claims, the life it names, the token
     */
    private static function continued(?string $presented): array
    {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if ($presented !== null) {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $presented;
        }
        $new = JwtToken::encodeContinuation(self::USER, 'handle9090', JwtToken::presentedSession(self::USER));
        unset($_SERVER['HTTP_AUTHORIZATION']);

        return [self::claims($new['token']), $new['expires_in'], $new['token']];
    }

    /** Signing in again starts a new count. */
    public function testANewSignInStartsAgain(): void
    {
        $new = self::claims(JwtToken::encodeNewSession(self::USER, 'handle9090'));

        self::assertEqualsWithDelta(time(), $new['auth_time'], 2);
        self::assertEqualsWithDelta(time() + 7 * self::DAY, $new['exp'], 2);
    }

    /** The admin page that lists the sign-in times names this one too. */
    public function testTheAdminPageNamesTheLimit(): void
    {
        if (!function_exists('esc_html')) {
            eval('function esc_html(string $s): string { return $s; }');
        }
        ob_start();
        (new \ReflectionMethod(SessionsPage::class, 'renderJwtConfig'))->invoke(null);
        $html = (string) ob_get_clean();

        self::assertStringContainsString('MAX_SESSION_SECONDS</th><td><code>7776000</code>', $html);
        self::assertStringContainsString('(90d from the sign-in, renewals included)', $html);
    }
}
