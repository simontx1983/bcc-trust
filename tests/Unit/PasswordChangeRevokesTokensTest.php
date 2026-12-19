<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Core\Services\UserSyncService;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_User;

/**
 * Audit H-2 residual — password changes made OUTSIDE the BCC REST endpoints
 * (wp-admin user edit, PeepSo reset/profile) must still revoke bearer JWTs.
 *
 * UserLifecycleService listens on WP's `after_password_reset` (reset flow,
 * incl. PeepSo's reset shortcode) and `profile_update` (diffing the stored
 * hash so only a real change bumps the token version), both bumping
 * bcc_token_version via JwtToken::revokeAllForUser().
 *
 * Both hooks also end every emailed sign-in proof mailed before the new
 * password (AuthSupport::voidEmailProofsAfterRotation(): a bumped
 * verify-link generation, and the pending email code burned even when that
 * bump did not land), and a void that did not land is logged while the
 * tokens are still revoked. A non-password profile edit does neither.
 * That a bumped generation kills the older links is pinned in
 * OutOfBandEmailChangeTest; the in-app change and "sign out everywhere" in
 * RotationVoidsEmailProofsTest.
 *
 * ## Isolation
 * Own subprocess; setUp() pulls in tests/Stubs/password-change-stubs.php
 * (WP_User + get_userdata + one user-meta store + a transient store + a
 * Logger that records warnings), so the real JwtToken::revokeAllForUser()
 * and AuthSupport::voidEmailProofs() run and their effects are observable.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PasswordChangeRevokesTokensTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/password-change-stubs.php';
        $GLOBALS['__bcc_token_versions'] = [];
        $GLOBALS['__bcc_pw_fresh_user']  = null;
        $GLOBALS['__bcc_auth_meta_fail'] = false;
        $GLOBALS['__bcc_log_warnings']   = [];
        // A pending email code for member 7 (and one for member 8, who is
        // never touched): a rotation must burn 7's.
        $GLOBALS['__bcc_transients'] = ['bcc_otp_7' => 'pending-7', 'bcc_otp_8' => 'pending-8'];
    }

    /** Whether member $userId's pending email code is still there. */
    private static function codeStillPending(int $userId): bool
    {
        return isset($GLOBALS['__bcc_transients']['bcc_otp_' . $userId]);
    }

    /** UserLifecycleService with a no-op sync service injected. */
    private function service(): UserLifecycleService
    {
        $svc  = (new ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor();
        $sync = new class extends UserSyncService {
            public function __construct()
            {
            }
            public function sync(?int $userId = null): int
            {
                return 0;
            }
        };
        $prop = (new ReflectionClass(UserLifecycleService::class))->getProperty('syncService');
        $prop->setAccessible(true);
        $prop->setValue($svc, $sync);

        return $svc;
    }

    private function user(int $id, string $passHash): WP_User
    {
        $u            = new WP_User();
        $u->ID        = $id;
        $u->user_pass = $passHash;
        return $u;
    }

    private function tokenVersion(int $userId): int
    {
        return (int) ($GLOBALS['__bcc_token_versions'][$userId][JwtToken::TOKEN_VERSION_META_KEY] ?? 0);
    }

    public function testPasswordResetRevokesTokens(): void
    {
        $this->service()->onPasswordReset($this->user(7, 'new-hash'));
        self::assertSame(1, $this->tokenVersion(7), 'after_password_reset must bump the token version');
    }

    public function testPasswordResetIgnoresNonUser(): void
    {
        $this->service()->onPasswordReset(null);
        self::assertSame(0, $this->tokenVersion(7), 'a non-WP_User arg must be a no-op');
        self::assertNull($this->verifyLinkGeneration(7), 'a non-WP_User arg must void no links');
        self::assertTrue(self::codeStillPending(7), 'a non-WP_User arg must burn no code');
        self::assertSame([], $GLOBALS['__bcc_log_warnings']);
    }

    /** The account's verify-link generation; a link mailed under an older one no longer works. */
    private function verifyLinkGeneration(int $userId): ?string
    {
        $gen = $GLOBALS['__bcc_token_versions'][$userId][AuthSupport::META_VERIFY_LINK_GEN] ?? null;
        return $gen === null ? null : (string) $gen;
    }

    public function testPasswordResetVoidsVerifyLinksMailedBeforeIt(): void
    {
        // No generation recorded yet (absent = 0): the reset moves it to 1.
        $this->service()->onPasswordReset($this->user(7, 'new-hash'));
        self::assertSame('1', $this->verifyLinkGeneration(7), 'a reset must void every verify link mailed before it');

        // A later reset moves it on again, from wherever it stands.
        $GLOBALS['__bcc_token_versions'][7][AuthSupport::META_VERIFY_LINK_GEN] = '4';
        $this->service()->onPasswordReset($this->user(7, 'newer-hash'));
        self::assertSame('5', $this->verifyLinkGeneration(7));

        self::assertSame(2, $this->tokenVersion(7), 'each reset still revokes the bearer tokens');
        self::assertNull($this->verifyLinkGeneration(8), 'another account is untouched');
        self::assertSame([], $GLOBALS['__bcc_log_warnings'], 'a void that landed logs nothing');
    }

    public function testPasswordResetBurnsThePendingEmailCode(): void
    {
        $this->service()->onPasswordReset($this->user(7, 'new-hash'));

        self::assertFalse(self::codeStillPending(7), 'a reset must burn the email code mailed before it');
        self::assertTrue(self::codeStillPending(8), "another account's code is untouched");
    }

    public function testAVoidThatDidNotLandIsLoggedAndTheTokensAreStillRevoked(): void
    {
        // The password is already written when the hook runs, so nothing can
        // be refused: the tokens go anyway, and the failed void is logged.
        $GLOBALS['__bcc_auth_meta_fail'] = true;

        $this->service()->onPasswordReset($this->user(7, 'new-hash'));

        self::assertSame(1, $this->tokenVersion(7), 'a failed void must not stop the token revoke');
        self::assertNull($this->verifyLinkGeneration(7), 'the generation write did not land');
        self::assertFalse(self::codeStillPending(7), 'the reset already happened: the code is burned even when the link void did not land');
        self::assertTrue(self::codeStillPending(8));
        self::assertCount(1, $GLOBALS['__bcc_log_warnings']);
        [$message, $context] = $GLOBALS['__bcc_log_warnings'][0];
        self::assertStringContainsString('password reset: verify links not voided', $message);
        self::assertSame(['user_id' => 7], $context);
    }

    public function testProfileUpdateRevokesWhenPasswordChanged(): void
    {
        // Post-save hash differs from the pre-update snapshot → revoke.
        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'hash-AFTER');
        $this->service()->onProfileUpdate(7, $this->user(7, 'hash-BEFORE'));
        self::assertSame(1, $this->tokenVersion(7), 'a real password change must bump the token version');
    }

    public function testAPasswordSetByStaffEndsTheEmailedProofs(): void
    {
        // wp-admin user-edit / wp-cli: wp_update_user() writes the hash, and
        // profile_update sees it change.
        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'hash-AFTER');
        $this->service()->onProfileUpdate(7, $this->user(7, 'hash-BEFORE'));

        self::assertSame('1', $this->verifyLinkGeneration(7), 'a staff-set password must void the verify links');
        self::assertFalse(self::codeStillPending(7), 'a staff-set password must burn the email code');
        self::assertTrue(self::codeStillPending(8));
        self::assertSame([], $GLOBALS['__bcc_log_warnings']);
    }

    public function testAStaffSetPasswordWhoseVoidDidNotLandIsLoggedAndStillRevokes(): void
    {
        $GLOBALS['__bcc_auth_meta_fail'] = true;
        $GLOBALS['__bcc_pw_fresh_user']  = $this->user(7, 'hash-AFTER');

        $this->service()->onProfileUpdate(7, $this->user(7, 'hash-BEFORE'));

        self::assertSame(1, $this->tokenVersion(7), 'a failed void must not stop the token revoke');
        self::assertFalse(self::codeStillPending(7), 'the password is already set: the code is burned even when the link void did not land');
        self::assertCount(1, $GLOBALS['__bcc_log_warnings']);
        [$message, $context] = $GLOBALS['__bcc_log_warnings'][0];
        self::assertStringContainsString('password set outside the app: verify links not voided', $message);
        self::assertSame(['user_id' => 7], $context);
    }

    public function testProfileUpdateDoesNotRevokeWhenPasswordUnchanged(): void
    {
        // Same hash before and after → a non-password profile edit → no bump.
        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'same-hash');
        $this->service()->onProfileUpdate(7, $this->user(7, 'same-hash'));
        self::assertSame(0, $this->tokenVersion(7), 'a non-password profile edit must NOT log the user out');
        self::assertNull($this->verifyLinkGeneration(7), 'a non-password edit must void no links');
        self::assertTrue(self::codeStillPending(7), 'a non-password edit must burn no code');
    }

    private static function hasPasswordFlag(int $userId): ?string
    {
        return $GLOBALS['__bcc_user_meta'][$userId][\BCC\Trust\Core\Services\AccountRecoveryService::META_HAS_PASSWORD] ?? null;
    }

    public function testSettingAPasswordMarksTheAccountAsHavingOne(): void
    {
        // F-253: wp_set_password() (in-app change, core reset) means the
        // member now knows their password.
        $this->service()->onPasswordSet('plaintext-never-stored', 7);
        self::assertSame('1', self::hasPasswordFlag(7));
    }

    public function testAWpAdminPasswordChangeMarksTheAccountAndAnotherEditDoesNot(): void
    {
        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'same-hash');
        $this->service()->onProfileUpdate(7, $this->user(7, 'same-hash'));
        self::assertNull(self::hasPasswordFlag(7), 'a non-password edit says nothing about a password');

        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'hash-AFTER');
        $this->service()->onProfileUpdate(7, $this->user(7, 'hash-BEFORE'));
        self::assertSame('1', self::hasPasswordFlag(7));
    }

    public function testProfileUpdateWithoutOldDataDoesNotRevoke(): void
    {
        // No pre-update snapshot supplied → cannot diff → no bump.
        $GLOBALS['__bcc_pw_fresh_user'] = $this->user(7, 'whatever');
        $this->service()->onProfileUpdate(7, null);
        self::assertSame(0, $this->tokenVersion(7));
    }
}
