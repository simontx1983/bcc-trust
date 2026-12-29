<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\SessionController;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-282 (backend half) — POST /auth/refresh retires the token it replaces.
 *
 * Before, a refresh minted a new token and left the old one fully live
 * until exp + the refresh grace: a copy taken before the refresh (or one a
 * sign-out never reached) stayed usable for days. Pinned against the REAL
 * SessionController::refresh + JwtToken:
 *   - the old token keeps working for REFRESH_OVERLAP_SECONDS (other tabs
 *     and in-flight requests of the same session switch over; the frontend
 *     signs the member out when a refresh is refused), then fails decode()
 *     AND decodeForRefresh() with ERR_SUPERSEDED;
 *   - the new token is unaffected;
 *   - the FIRST retirement wins: refreshing the same token again during the
 *     overlap never pushes its cutoff later (no keep-alive loop);
 *   - a logout during the overlap still kills it at once;
 *   - the entry lives as long as the token could be used; expired entries
 *     are pruned; written under the per-user lock;
 *   - a refused refresh retires nothing.
 *
 * ## Isolation
 * Subprocess-only; setUp() loads tests/Stubs/auth-session-stubs.php, then
 * tests/Stubs/account-prehijack-stubs.php (its Permissions reads __bcc_susp).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RefreshRetiresOldTokenTest extends TestCase
{
    private const USER = 81;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/auth-session-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users'      => [self::USER => ['email' => 'u81@example.com', 'login' => 'u81', 'display' => 'U81']],
            'meta'       => [self::USER => ['bcc_handle' => 'handle81']],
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

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function refresh(string $token): array
    {
        $req = new \WP_REST_Request([]);
        $req->set_header('Authorization', 'Bearer ' . $token);
        $res  = (new SessionController())->refresh($req);
        $data = $res->get_data();
        self::assertIsArray($data);
        return [$res->get_status(), $data['data'] ?? $data];
    }

    /** @return array<string, array{from: int, until: int}> */
    private static function retired(): array
    {
        $raw = $GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private static function hashOf(string $token): string
    {
        return substr(hash('sha256', (string) JwtToken::decode($token)['payload']['jti']), 0, 40);
    }

    /** Move the overlap into the past, as if REFRESH_OVERLAP_SECONDS had elapsed. */
    private static function endOverlap(string $hash): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY][$hash]['from'] = time() - 1;
    }

    public function testTheOldTokenWorksThroughTheOverlapThenNeverAgain(): void
    {
        $old  = JwtToken::encodeNewSession(self::USER, 'handle81');
        $hash = self::hashOf($old);

        [$status, $data] = self::refresh($old);
        self::assertSame(200, $status);
        $new = (string) $data['token'];

        self::assertTrue(JwtToken::decode($old)['ok'], 'still usable during the overlap');
        $entry = self::retired()[$hash];
        self::assertEqualsWithDelta(time() + JwtToken::REFRESH_OVERLAP_SECONDS, $entry['from'], 2);

        self::endOverlap($hash);

        self::assertSame(['ok' => false, 'error' => JwtToken::ERR_SUPERSEDED], JwtToken::decode($old));
        self::assertSame(['ok' => false, 'error' => JwtToken::ERR_SUPERSEDED], JwtToken::decodeForRefresh($old), 'cannot be refreshed back to life');
        [$status] = self::refresh($old);
        self::assertSame(401, $status);

        self::assertTrue(JwtToken::decode($new)['ok'], 'the replacement is unaffected');
    }

    public function testRefreshingTheSameTokenAgainNeverExtendsItsLife(): void
    {
        $old  = JwtToken::encodeNewSession(self::USER, 'handle81');
        $hash = self::hashOf($old);

        self::refresh($old);
        // ONE time() call, captured. The test WRITES this cutoff and then
        // asserts the second refresh left it alone, so both halves must name
        // the same instant. Calling time() twice made the assertion fail
        // whenever the second boundary fell between the two calls -- a latent
        // 1-in-N flake that finally fired in CI, off by exactly one second.
        //
        // NOT assertEqualsWithDelta: a tolerance here would accept the cutoff
        // being pushed OUT by a second or two, which is precisely the bug this
        // test exists to catch. The value is the test's own, so it is readable
        // back exactly. (Line 106's delta is correct for the opposite reason --
        // there the value is computed by production from its own clock read.)
        $cutoff = time() + 5;
        $GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY][$hash]['from'] = $cutoff;

        [$status] = self::refresh($old);
        self::assertSame(200, $status, 'a second tab refreshing during the overlap still gets a token');
        self::assertSame($cutoff, self::retired()[$hash]['from'], 'the first cutoff stands');
    }

    public function testTheEntryLastsAsLongAsTheTokenCouldBeUsed(): void
    {
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        $exp = (int) JwtToken::decode($old)['payload']['exp'];

        self::refresh($old);

        self::assertGreaterThanOrEqual(
            $exp + JwtToken::SKEW_SECONDS + JwtToken::REFRESH_GRACE_SECONDS - 2,
            self::retired()[self::hashOf($old)]['until']
        );
    }

    public function testALogoutDuringTheOverlapStillEndsItAtOnce(): void
    {
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        self::refresh($old);

        JwtToken::logOut((array) JwtToken::decodeForRefresh($old)['payload']);

        self::assertSame(JwtToken::ERR_LOGGED_OUT, JwtToken::decode($old)['error'] ?? null);
    }

    public function testExpiredEntriesArePrunedAndTheWriteIsLocked(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY] = [
            'stale' => ['from' => time() - 100, 'until' => time() - 10],
            'live'  => ['from' => time() - 100, 'until' => time() + 600],
        ];

        self::refresh(JwtToken::encodeNewSession(self::USER, 'handle81'));

        self::assertArrayNotHasKey('stale', self::retired());
        self::assertArrayHasKey('live', self::retired());
        self::assertCount(2, self::retired());
        self::assertSame(['acquire:bcc_jwt_deny_81', 'release:bcc_jwt_deny_81'], $GLOBALS['__bcc_ph']['locks'] ?? []);
    }

    public function testARefusedRefreshRetiresNothing(): void
    {
        // Refused: the token was revoked (sign out everywhere, a password
        // change). Nothing new is minted, so nothing is retired.
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        JwtToken::revokeAllForUser(self::USER);

        [$status] = self::refresh($old);

        self::assertSame(401, $status);
        self::assertSame([], self::retired());
    }

    /** F-462: the token's state can't be read: 503, nothing minted, nothing retired. */
    public function testAnUnreadableTokenStateRefreshesNothing(): void
    {
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        $GLOBALS['__bcc_token_state'] = ['reads' => [], 'fail' => true];

        [$status, $data] = self::refresh($old);

        self::assertSame(503, $status);
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        self::assertArrayNotHasKey('token', $data);
        self::assertSame([], self::retired());
    }

    /**
     * F-462: readable at decode, but the retired list can't be re-read under
     * the lock: it must not be written (that would drop every other retired
     * token), and nothing is minted. The old token is retired BEFORE the new
     * one is minted, which is what makes this possible.
     */
    public function testAnUnreadableRetiredListMintsNothing(): void
    {
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        $GLOBALS['__bcc_token_state'] = ['reads' => [], 'fail_from' => 2];

        [$status, $data] = self::refresh($old);

        self::assertSame(503, $status);
        self::assertArrayNotHasKey('token', $data);
        self::assertSame([], self::retired());
        self::assertSame([self::USER, self::USER], $GLOBALS['__bcc_token_state']['reads'], 'decode, then the retire step; no mint after it');
    }

    public function testASuspendedMembersRefreshStillRetiresTheOldToken(): void
    {
        // F-305: a suspended member keeps a read-only session and may refresh.
        $GLOBALS['__bcc_susp'] = [self::USER => true];
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');

        [$status, $data] = self::refresh($old);

        self::assertSame(200, $status);
        self::assertTrue($data['suspended']);
        self::assertArrayHasKey(self::hashOf($old), self::retired());
    }

    public function testAMalformedEntryIsIgnored(): void
    {
        $old = JwtToken::encodeNewSession(self::USER, 'handle81');
        $GLOBALS['__bcc_ph']['meta'][self::USER][JwtToken::RETIRED_META_KEY] = [self::hashOf($old) => 'garbage'];

        self::assertTrue(JwtToken::decode($old)['ok']);
    }
}
