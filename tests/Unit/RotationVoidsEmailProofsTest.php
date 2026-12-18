<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\SessionController;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A credential rotation ends every emailed sign-in proof of the account: the
 * verify links mailed so far (a bumped link generation) and the pending email
 * code (burned). Each one completes a verification, which signs the account
 * in, so neither may outlive the rotation (AuthSupport::voidEmailProofs()).
 *
 * Pinned here against the REAL routes:
 *   - PATCH /me/account/password voids FIRST, before the revoke and the
 *     password write, so a void that did not land answers the existing 503
 *     with nothing changed, and the retry works;
 *   - POST /auth/logout-everywhere voids beside its revoke; a void that did
 *     not land is logged, and the route answers as before;
 *   - a refused request (throttled, wrong password) voids and burns nothing.
 * And the guarded generation read behind it (bcc-core UserMetaRepository,
 * here its unit double):
 *   - a generation that cannot be read is not taken as 0: the void jumps to
 *     a value no link can have recorded, and a link presented meanwhile is
 *     refused;
 *   - a write answered false because another void already stored the same
 *     value counts as landed.
 * The reset and staff-set paths (UserLifecycleService) are pinned in
 * PasswordChangeRevokesTokensTest, the wallet-confirmed change's retry in
 * AccountWalletConfirmTest.
 *
 * ## Isolation
 * Subprocess-only; setUp() loads tests/Stubs/pending-email-stubs.php, then
 * tests/Stubs/account-prehijack-stubs.php and breached-password-stubs.php,
 * as PushSubscriptionsOnRevokeAllTest does.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RotationVoidsEmailProofsTest extends TestCase
{
    private const USER     = 81;
    private const EMAIL    = 'u81@example.com';
    private const PASSWORD = 'correct horse battery';
    private const GEN      = AuthSupport::META_VERIFY_LINK_GEN;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users'        => [self::USER => ['email' => self::EMAIL, 'login' => 'u81', 'display' => 'U81']],
            'meta'         => [self::USER => ['bcc_handle' => 'handle81']],
            // A pending email code for the member, and one for another
            // account that no rotation here may touch.
            'transients'   => ['bcc_otp_' . self::USER => 'pending', 'bcc_otp_82' => 'pending'],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'canary'       => [],
            'current_user' => self::USER,
            'passwords'    => [self::USER => self::PASSWORD],
            'deletes'      => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            public string $last_error = '';

            /**
             * @param array<string, mixed> $where
             * @param list<string>         $format
             * @return int
             */
            public function delete(string $table, array $where, array $format = [])
            {
                $GLOBALS['__bcc_ph']['deletes'][] = [$table, $where, $format];
                return 1;
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('unexpected $wpdb->' . $name . ' in unit test');
            }
        };
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function changePassword(string $current = self::PASSWORD): \WP_REST_Response
    {
        return (new MyAccountEndpoint())->patchPassword(new \WP_REST_Request([
            'current_password' => $current,
            'password'         => 'a brand new long password',
        ]));
    }

    private static function logoutEverywhere(): \WP_REST_Response
    {
        return (new SessionController())->logoutEverywhere(new \WP_REST_Request([]));
    }

    private static function generation(): ?string
    {
        $gen = $GLOBALS['__bcc_ph']['meta'][self::USER][self::GEN] ?? null;
        return $gen === null ? null : (string) $gen;
    }

    private static function codeStillPending(int $userId = self::USER): bool
    {
        return isset($GLOBALS['__bcc_ph']['transients']['bcc_otp_' . $userId]);
    }

    /** @return list<string> the meta keys written, in order */
    private static function updates(): array
    {
        return $GLOBALS['__bcc_ph']['updates'] ?? [];
    }

    /** A verify link as one is mailed: stored now, under today's generation. */
    private static function mailVerifyLink(): string
    {
        $token = bin2hex(random_bytes(32));
        AuthSupport::storeVerifyToken($token, self::USER, self::EMAIL);
        return $token;
    }

    // ── PATCH /me/account/password ──────────────────────────────────────

    public function testAPasswordChangeVoidsTheLinksAndBurnsTheCodeBeforeItRevokes(): void
    {
        $link = self::mailVerifyLink();

        $res = self::changePassword();

        self::assertSame(200, $res->get_status());
        self::assertSame('1', self::generation(), 'the verify links are void');
        self::assertFalse(self::codeStillPending(), 'the pending code is burned');
        self::assertTrue(self::codeStillPending(82), "another account's code is untouched");
        self::assertNull(AuthSupport::consumeVerifyToken($link), 'a link mailed before the change no longer signs in');

        $updates = self::updates();
        $void    = array_search(self::GEN, $updates, true);
        $revoke  = array_search('bcc_token_version', $updates, true);
        self::assertIsInt($void);
        self::assertIsInt($revoke);
        self::assertLessThan($revoke, $void, 'void first, then revoke: a failed void must change nothing');
    }

    public function testAPasswordChangeWhoseVoidDidNotLandChangesNothingAndTheRetryWorks(): void
    {
        $link = self::mailVerifyLink();
        $GLOBALS['__bcc_ph']['fail_update'][self::GEN] = true;

        $res  = self::changePassword();
        $data = $res->get_data();

        self::assertSame(503, $res->get_status());
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        self::assertStringContainsString('could not be changed', (string) ($data['error']['message'] ?? ''));
        $headers = new \ReflectionProperty($res, 'headers');
        $headers->setAccessible(true);
        self::assertSame('private, no-store', $headers->getValue($res)['Cache-Control'] ?? null);

        self::assertSame([self::GEN], $GLOBALS['__bcc_ph']['failed_updates'] ?? null, 'control: the void was attempted');
        self::assertSame(self::PASSWORD, $GLOBALS['__bcc_ph']['passwords'][self::USER] ?? null, 'the password is unchanged');
        self::assertNotContains('bcc_token_version', self::updates(), 'no session was signed out');
        self::assertTrue(self::codeStillPending(), 'the code is burned only once the links are void');
        self::assertSame([], $GLOBALS['__bcc_ph']['deletes'], 'push subscriptions untouched');
        self::assertNotContains('account_password_changed', $GLOBALS['__bcc_ph']['audit'] ?? []);

        // The member tries again, with the same current password.
        unset($GLOBALS['__bcc_ph']['fail_update'][self::GEN]);
        $retry = self::changePassword();

        self::assertSame(200, $retry->get_status());
        self::assertSame('a brand new long password', $GLOBALS['__bcc_ph']['passwords'][self::USER] ?? null);
        self::assertFalse(self::codeStillPending());
        self::assertNull(AuthSupport::consumeVerifyToken($link));
    }

    public function testAThrottledPasswordChangeVoidsAndBurnsNothing(): void
    {
        $GLOBALS['__bcc_ph']['throttle_deny'] = true;

        self::assertSame(429, self::changePassword()->get_status());
        self::assertNull(self::generation());
        self::assertTrue(self::codeStillPending());
    }

    public function testAWrongCurrentPasswordVoidsAndBurnsNothing(): void
    {
        self::assertNotSame(200, self::changePassword('wrong')->get_status());
        self::assertNull(self::generation());
        self::assertTrue(self::codeStillPending());
    }

    // ── POST /auth/logout-everywhere ────────────────────────────────────

    public function testSignOutEverywhereVoidsTheLinksAndBurnsTheCode(): void
    {
        $link = self::mailVerifyLink();

        $res = self::logoutEverywhere();

        self::assertSame(200, $res->get_status());
        self::assertSame('1', self::generation());
        self::assertFalse(self::codeStillPending());
        self::assertTrue(self::codeStillPending(82));
        self::assertNull(AuthSupport::consumeVerifyToken($link));
        self::assertSame([], $GLOBALS['__bcc_ph']['log_warnings'] ?? []);
    }

    public function testSignOutEverywhereWhoseVoidDidNotLandIsLoggedAndStillSignsOut(): void
    {
        $GLOBALS['__bcc_ph']['fail_update'][self::GEN] = true;

        $res = self::logoutEverywhere();

        self::assertSame(200, $res->get_status(), 'the revoke landed: the route answers as before');
        self::assertContains('bcc_token_version', self::updates(), 'the tokens are revoked');
        self::assertContains('sessionsRevokedAll:' . self::USER, $GLOBALS['__bcc_ph']['canary']);
        self::assertTrue(self::codeStillPending(), 'the code is burned only once the links are void');
        self::assertCount(1, $GLOBALS['__bcc_ph']['log_warnings'] ?? []);
        [$message, $context] = $GLOBALS['__bcc_ph']['log_warnings'][0];
        self::assertStringContainsString('sign out everywhere: email proofs not voided', $message);
        self::assertSame(['user_id' => self::USER], $context);
    }

    public function testAThrottledSignOutEverywhereVoidsAndBurnsNothing(): void
    {
        $GLOBALS['__bcc_ph']['throttle_deny'] = true;

        self::assertSame(429, self::logoutEverywhere()->get_status());
        self::assertNull(self::generation());
        self::assertTrue(self::codeStillPending());
    }

    // ── the guarded generation read ─────────────────────────────────────

    public function testAVoidReadsTheGenerationGuardedAndFresh(): void
    {
        UserMetaRepository::$calls = [];

        self::assertTrue(AuthSupport::voidVerifyLinks(self::USER));

        self::assertSame(
            [['users' => [self::USER], 'keys' => [self::GEN], 'fresh' => true]],
            UserMetaRepository::$calls
        );
    }

    public function testAnUnreadableGenerationIsNotTakenAsZero(): void
    {
        // The stored generation is 3. A read that fails must not move it to
        // 1 (an unguarded read answers 0): a link mailed at generation 1
        // would work again.
        $GLOBALS['__bcc_ph']['meta'][self::USER][self::GEN] = '3';
        UserMetaRepository::$unreadableKeys = [self::GEN => true];
        $before = (int) floor(microtime(true) * 1000);

        self::assertTrue(AuthSupport::voidVerifyLinks(self::USER));

        self::assertGreaterThanOrEqual($before, (int) self::generation(), 'it jumps to the current time in ms, past any recorded generation');
    }

    public function testALinkIsRefusedWhileTheGenerationCannotBeRead(): void
    {
        $link = self::mailVerifyLink();
        UserMetaRepository::$unreadableKeys = [self::GEN => true];

        self::assertNull(AuthSupport::consumeVerifyToken($link), 'refused, not compared with 0');
    }

    public function testControlALinkIsAcceptedWhenTheGenerationIsRead(): void
    {
        $link = self::mailVerifyLink();

        self::assertSame(self::USER, AuthSupport::consumeVerifyToken($link));
    }

    public function testAWriteAnsweredFalseBecauseAnotherVoidStoredTheSameValueCountsAsLanded(): void
    {
        // The first read sees 4; another void stores 5 before this one's
        // write, which WordPress then answers false (value unchanged).
        UserMetaRepository::$rows[self::USER] = new class implements \ArrayAccess {
            private int $reads = 0;

            public function offsetExists(mixed $offset): bool
            {
                return $offset === AuthSupport::META_VERIFY_LINK_GEN;
            }

            /** @return list<string> */
            public function offsetGet(mixed $offset): mixed
            {
                return ++$this->reads === 1 ? ['4'] : ['5'];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
        $GLOBALS['__bcc_ph']['fail_update'][self::GEN] = true;

        self::assertTrue(AuthSupport::voidVerifyLinks(self::USER));
    }

    public function testControlAWriteThatDidNotLandIsReportedAsSuch(): void
    {
        $GLOBALS['__bcc_ph']['meta'][self::USER][self::GEN] = '4';
        $GLOBALS['__bcc_ph']['fail_update'][self::GEN]       = true;

        self::assertFalse(AuthSupport::voidVerifyLinks(self::USER));
        self::assertFalse(AuthSupport::voidEmailProofs(self::USER));
        self::assertTrue(self::codeStillPending(), 'no code burned behind a void that did not land');
    }
}
