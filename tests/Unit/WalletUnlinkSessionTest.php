<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\EmailVerificationController;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Onchain\Controllers\WalletController;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The pre-hijack residual: after the rightful owner proves the email of an
 * account someone else created, that someone's WALLET is still linked. The
 * owner is prompted ("this account has a wallet linked — is it yours?") and
 * can remove it; removal must end the other party's sessions.
 *
 *   - POST /auth/verify-email reports linked_wallet_count (a count, never
 *     wallet detail), and a failed wallet read does not block verification.
 *   - DELETE /wallets/{id}, on a true removal of the caller's own wallet,
 *     returns a fresh token (always) and — with bcc_unlink_revokes_sessions
 *     ON — revokes every earlier one, right BEFORE the delete: when that
 *     fails, the wallet stays. OFF (the default) revokes nothing.
 *   - A foreign/absent id removes nothing, revokes nothing, returns no token.
 *   - After removal the wallet-login lookup no longer finds the account.
 *
 * ## Isolation
 * Subprocess-only; setUp() loads tests/Stubs/wallet-unlink-stubs.php (fake
 * wallet repositories, BEFORE the autoloader can load the real ones), then
 * tests/Stubs/account-prehijack-stubs.php (in-memory WordPress).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletUnlinkSessionTest extends TestCase
{
    private const OWNER    = 30;
    private const STRANGER = 31;
    private const CHAIN    = 4;
    private const ADDRESS  = 'cosmos1attackerwalletfixture';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-unlink-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        // The unlink's claim revoke lives in WalletLinkWriteService, which
        // implements this bcc-core interface (the checkout beside this plugin).
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Contracts/WalletLinkWriteInterface.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Cron/AsyncDispatcher.php');

        $GLOBALS['__bcc_ph'] = [
            'users'      => [],
            'meta'       => [],
            'transients' => [],
            'mail'       => [],
            'actions'    => [],
            'options'    => [],
        ];
        $GLOBALS['__bcc_wu'] = [
            'wallets'      => [],
            'current_user'  => self::OWNER,
            'read_fails'    => false,
            'revoke_throws' => false,
            'side_effects'  => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };

        // The owner: a real, verified email (so the last-wallet lockout guard
        // does not apply), and one wallet that someone else linked.
        $this->user(self::OWNER, 'owner@example.com');
        $this->wallet(501, self::OWNER, self::ADDRESS);
    }

    private static function switchOn(): void
    {
        $GLOBALS['__bcc_ph']['options'][WalletController::UNLINK_REVOKES_SESSIONS_OPTION] = '1';
    }

    /** A session of the owner that began at $start, presented with the next request. */
    private static function present(int $start): string
    {
        $token = JwtToken::encodeContinuation(self::OWNER, 'handle' . self::OWNER, ['started_at' => $start, 'ends_at' => 0])['token'];
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;

        return $token;
    }

    /** The removal answers "please try again", and the wallet can still sign in. */
    private static function assertNotRemoved(int $id = 501, string $address = self::ADDRESS): void
    {
        $res  = WalletController::rest_unlink_wallet(new \WP_REST_Request(['id' => $id]));
        $body = $res->get_data();
        self::assertIsArray($body);
        self::assertSame(503, $res->get_status());
        self::assertSame('bcc_unavailable', $body['error']['code'] ?? null);
        self::assertSame('This wallet was not removed. Please try again.', $body['error']['message'] ?? null);
        self::assertStringNotContainsString('token', (string) json_encode($body), 'no new session');
        self::assertSame(self::OWNER, WalletRepository::findUserIdByAddress(self::CHAIN, $address), 'the wallet is still linked');
        self::assertNotContains('bcc_wallet_disconnected', $GLOBALS['__bcc_ph']['actions']);
        self::assertNotContains('audit:wallet_unlinked', $GLOBALS['__bcc_wu']['side_effects']);
    }

    private function user(int $id, string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => $email, 'login' => 'u' . $id, 'display' => 'User ' . $id];
        $GLOBALS['__bcc_ph']['meta'][$id]  = ['bcc_handle' => 'handle' . $id];
    }

    private function wallet(int $id, int $userId, string $address): void
    {
        $GLOBALS['__bcc_wu']['wallets'][$id] = (object) [
            'id'             => $id,
            'user_id'        => $userId,
            'chain_id'       => self::CHAIN,
            'chain_slug'     => 'cosmos',
            'wallet_address' => $address,
            'verified_at'    => '2026-11-01 00:00:00',
        ];
    }

    /** @return array<string, mixed> */
    private static function unlink(int $id): array
    {
        $res = WalletController::rest_unlink_wallet(new \WP_REST_Request(['id' => $id]));
        self::assertSame(200, $res->get_status());
        $data = $res->get_data();
        self::assertIsArray($data);
        self::assertIsArray($data['data']);
        return $data['data'];
    }

    private static function decodeError(string $token): ?string
    {
        $r = JwtToken::decode($token);
        return $r['ok'] ? null : $r['error'];
    }

    // ── DELETE /wallets/{id} ────────────────────────────────────────────

    public function testWithTheSwitchOnUnlinkRevokesEveryEarlierSession(): void
    {
        $GLOBALS['__bcc_ph']['options'][WalletController::UNLINK_REVOKES_SESSIONS_OPTION] = '1';
        $walletLoginSession = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);
        self::assertNull(self::decodeError($walletLoginSession), 'control: valid before the unlink');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . JwtToken::encodeNewSession(self::OWNER, 'handle' . self::OWNER);

        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($walletLoginSession), 'the pre-unlink session is dead');
        self::assertIsString($data['token'] ?? null);
        self::assertNull(self::decodeError((string) $data['token']), "the caller's fresh token works");
        self::assertSame(JwtToken::TTL_SECONDS, $data['expires_in'] ?? null);
        self::assertSame('Bearer', $data['token_type'] ?? null);
    }

    public function testAfterUnlinkTheWalletLoginLookupNoLongerFindsTheAccount(): void
    {
        self::assertSame(self::OWNER, WalletRepository::findUserIdByAddress(self::CHAIN, self::ADDRESS), 'control');

        self::unlink(501);

        self::assertSame(0, WalletRepository::findUserIdByAddress(self::CHAIN, self::ADDRESS));
        self::assertContains('audit:wallet_unlinked', $GLOBALS['__bcc_wu']['side_effects'], 'existing unlink side effects still run');
        self::assertContains('bcc_wallet_disconnected', $GLOBALS['__bcc_ph']['actions']);
    }

    public function testWithTheSwitchOffByDefaultNothingIsRevokedButATokenIsReturned(): void
    {
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER, ['exp' => time() + 86400]);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $session;

        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        self::assertEqualsWithDelta(86400, $data['expires_in'], 5, 'no longer than the token it follows');
        self::assertNull(self::decodeError($session), 'default OFF: other sessions survive (frontend may not store the token yet)');
        self::assertNull(self::decodeError((string) ($data['token'] ?? '')), 'the token is returned regardless of the switch');
    }

    public function testWithTheSwitchOnTheWalletStaysWhenTheSessionsCannotBeEnded(): void
    {
        self::switchOn();
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);
        $GLOBALS['__bcc_ph']['fail_update'][JwtToken::TOKEN_VERSION_META_KEY] = true;

        self::assertNotRemoved();
        self::assertNull(self::decodeError($session), 'the session is still there, and so is its wallet');

        unset($GLOBALS['__bcc_ph']['fail_update']);
        self::assertTrue(self::unlink(501)['removed'], 'trying again works');
        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($session));
    }

    /** The sessions end first, so after a failed delete the member signs in again with the wallet. */
    public function testWithTheSwitchOnAFailedDeleteLeavesAWalletThatCanSignInAgain(): void
    {
        self::switchOn();
        $session = self::present(time() - 3600);
        $GLOBALS['__bcc_wu']['delete_fails'] = true;

        self::assertNotRemoved();
        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($session));

        $GLOBALS['__bcc_wu']['delete_fails'] = false;
        self::present(time());
        self::assertTrue(self::unlink(501)['removed'], 'after signing in again it can be removed');
    }

    /** A session that began between the end of the sessions and the delete ends with the wallet too. */
    public function testWithTheSwitchOnASessionThatBeganDuringTheRemovalEndsToo(): void
    {
        self::switchOn();
        $begun = '';
        $GLOBALS['__bcc_wu']['during_delete'] = static function () use (&$begun): void {
            $begun = JwtToken::encodeNewSession(self::OWNER, 'handle' . self::OWNER);
            self::assertNull(self::decodeError($begun), 'control: valid when it began');
        };

        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($begun));
        self::assertNull(self::decodeError((string) $data['token']), "the caller's fresh token works");
    }

    /** The wallet is gone by then, so the answer is still "removed". */
    public function testWithTheSwitchOnAFailedSecondEndDoesNotUndoTheRemoval(): void
    {
        self::switchOn();
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);
        $GLOBALS['__bcc_wu']['during_delete'] = static function (): void {
            $GLOBALS['__bcc_ph']['fail_update'][JwtToken::TOKEN_VERSION_META_KEY] = true;
        };

        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        self::assertSame(JwtToken::ERR_REVOKED, self::decodeError($session));
        self::assertNull(self::decodeError((string) $data['token']));
        self::assertNotEmpty($GLOBALS['__bcc_ph']['log_errors'] ?? [], 'logged');
    }

    /** Two devices remove two wallets: the one that waited was signed out meanwhile. */
    public function testWithTheSwitchOnARequestSignedOutWhileItWaitedChangesNothing(): void
    {
        self::switchOn();
        $this->wallet(502, self::OWNER, 'cosmos1second');
        $waiting = self::present(time() - 7200);
        self::present(time() - 3600);
        $first = self::unlink(501);
        self::assertTrue($first['removed']);
        $effects = $GLOBALS['__bcc_wu']['side_effects'];
        $GLOBALS['__bcc_ph']['actions'] = [];
        $GLOBALS['__bcc_wu']['side_effects'] = [];

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $waiting;
        self::assertNotRemoved(502, 'cosmos1second');
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects'], 'not even a claim was revoked');
        self::assertNull(self::decodeError((string) $first['token']), 'the first device stays signed in');
        self::assertContains('delete:501', $effects, 'control');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheMembersOwnSessionGoesOnWhateverTheSwitch(bool $on): void
    {
        if ($on) {
            self::switchOn();
        }
        $start = time() - 3600;
        self::present($start);

        $fresh = JwtToken::decode((string) self::unlink(501)['token']);

        self::assertTrue($fresh['ok']);
        self::assertSame($start, $fresh['payload']['auth_time'], 'the same session, not a new sign-in');
    }

    /** With the switch on, the sign-in is read before the removal ends it, so its end is still known. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheNewTokenEndsWithTheSignInWhateverTheSwitch(bool $on): void
    {
        if ($on) {
            self::switchOn();
        }
        self::present(time() - JwtToken::MAX_SESSION_SECONDS + 3 * 3600);

        self::assertEqualsWithDelta(3 * 3600, self::unlink(501)['expires_in'], 5);
    }

    public function testWithTheSwitchOnTheLastWayInIsStillRefusedAndNobodyIsSignedOut(): void
    {
        self::switchOn();
        $GLOBALS['__bcc_ph']['users'][self::OWNER]['email'] = AuthSupport::placeholderEmailForWallet(self::ADDRESS);
        $session = self::present(time() - 3600);

        $res = WalletController::rest_unlink_wallet(new \WP_REST_Request(['id' => 501]));

        self::assertSame(409, $res->get_status());
        self::assertSame(self::OWNER, WalletRepository::findUserIdByAddress(self::CHAIN, self::ADDRESS));
        self::assertNull(self::decodeError($session));
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects']);
    }

    /** Off, the removal asks nothing about sessions: neither ending them nor the caller's own. */
    public function testWithTheSwitchOffSessionsHaveNoSayInTheRemoval(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-session';
        $GLOBALS['__bcc_ph']['fail_update'][JwtToken::TOKEN_VERSION_META_KEY] = true;

        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        self::assertNull(self::decodeError((string) ($data['token'] ?? '')));
        self::assertNotContains(JwtToken::TOKEN_VERSION_META_KEY, $GLOBALS['__bcc_ph']['updates'] ?? []);
    }

    /** Off, the start of the session is read after the removal, as it always was. */
    public function testWithTheSwitchOffASessionThatEndedMeanwhileHasNoStartToKeep(): void
    {
        self::present(time() - 3600);
        $GLOBALS['__bcc_wu']['during_delete'] = static function (): void {
            JwtToken::revokeAllForUser(self::OWNER);
        };

        $fresh = JwtToken::decode((string) self::unlink(501)['token']);

        self::assertTrue($fresh['ok']);
        self::assertSame(0, $fresh['payload']['auth_time']);
    }

    public function testAForeignWalletRemovesNothingRevokesNothingAndReturnsNoToken(): void
    {
        $GLOBALS['__bcc_ph']['options'][WalletController::UNLINK_REVOKES_SESSIONS_OPTION] = '1';
        $this->user(self::STRANGER, 'stranger@example.com');
        $this->wallet(502, self::STRANGER, 'cosmos1strangerwallet');
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);

        $data = self::unlink(502);

        self::assertFalse($data['removed']);
        self::assertArrayNotHasKey('token', $data);
        self::assertNull(self::decodeError($session));
        self::assertSame(self::STRANGER, WalletRepository::findUserIdByAddress(self::CHAIN, 'cosmos1strangerwallet'));
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects'], "no claim of the stranger's is revoked, nothing is deleted");
    }

    // ── W-M1: claims are revoked before the link goes ───────────────────

    public function testTheWalletsClaimsAreRevokedBeforeItsLinkIsDeleted(): void
    {
        $data = self::unlink(501);

        self::assertTrue($data['removed']);
        $effects = $GLOBALS['__bcc_wu']['side_effects'];
        $revoke  = array_search('revoke:wallet_unlinked:' . self::ADDRESS . ':' . self::CHAIN, $effects, true);
        $delete  = array_search('delete:501', $effects, true);
        self::assertIsInt($revoke, "the wallet's claims are revoked, scoped to its address and chain: " . json_encode($effects));
        self::assertIsInt($delete, 'the link is deleted');
        self::assertLessThan($delete, $revoke, 'revoke first, then delete');
    }

    public function testAFailedRevokeRefusesTheUnlinkAndDeletesNothing(): void
    {
        $GLOBALS['__bcc_ph']['options'][WalletController::UNLINK_REVOKES_SESSIONS_OPTION] = '1';
        $GLOBALS['__bcc_wu']['revoke_throws'] = true;
        $session = JwtToken::encode(self::OWNER, 'handle' . self::OWNER);

        $res = WalletController::rest_unlink_wallet(new \WP_REST_Request(['id' => 501]));

        self::assertSame(503, $res->get_status());
        $body = $res->get_data();
        self::assertIsArray($body);
        self::assertSame('bcc_unavailable', $body['error']['code'] ?? null, 'retryable');
        self::assertSame('This wallet was not removed. Please try again.', $body['error']['message'] ?? null, 'true even when some claims were already revoked');
        self::assertSame(self::OWNER, WalletRepository::findUserIdByAddress(self::CHAIN, self::ADDRESS), 'the wallet is still linked');
        self::assertSame(
            ['job:bcc_wallet_removal_cleanup:[' . self::OWNER . ',501,[77],0,' . self::CHAIN . ']', 'revoke:wallet_unlinked:' . self::ADDRESS . ':' . self::CHAIN],
            $GLOBALS['__bcc_wu']['side_effects'],
            'no delete, NFT cleanup, audit or mail; the job finds the wallet still linked and ends'
        );
        self::assertNotContains('bcc_wallet_disconnected', $GLOBALS['__bcc_ph']['actions'], 'no disconnect event');
        self::assertNull(self::decodeError($session), 'no session is revoked');
        self::assertNotEmpty($GLOBALS['__bcc_ph']['log_errors'] ?? [], 'the refusal is logged');

        // Once the revoke works, the same request goes through.
        $GLOBALS['__bcc_wu']['revoke_throws'] = false;
        self::assertTrue(self::unlink(501)['removed']);
    }

    /** "Could not read" is not "already gone": the member must know the wallet is still there. */
    public function testAnUnreadableWalletRowIsNotDeleted(): void
    {
        $GLOBALS['__bcc_wu']['get_fails'] = true;

        self::assertNotRemoved();
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects'], 'no revoke, no delete');
    }

    /**
     * A wallet's claims are the ones stored with its exact address, and no
     * claim proven by a wallet is stored with a blank one, so a blank
     * address has nothing to revoke: the revoke is skipped (the claim read
     * would refuse it) and the link is still removed.
     */
    public function testABlankAddressRevokesNothingAndTheLinkIsStillRemoved(): void
    {
        $this->wallet(502, self::OWNER, '');

        $data = self::unlink(502);

        self::assertTrue($data['removed']);
        $effects = $GLOBALS['__bcc_wu']['side_effects'];
        self::assertContains('delete:502', $effects);
        self::assertSame([], array_values(array_filter($effects, static fn (string $e): bool => str_starts_with($e, 'revoke:'))), 'no revoke: ' . json_encode($effects));
    }

    public function testAnAbsentWalletRevokesNothingAndDeletesNothing(): void
    {
        $data = self::unlink(999);

        self::assertFalse($data['removed']);
        self::assertArrayNotHasKey('token', $data);
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects']);
    }

    // ── POST /auth/verify-email ─────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function verify(int $userId, string $email): array
    {
        $GLOBALS['__bcc_ph']['meta'][$userId][AuthSupport::META_EMAIL_VERIFIED] = '0';
        AuthSupport::beginEmailVerification($userId, $email);
        $html = (string) end($GLOBALS['__bcc_ph']['mail'])['html'];
        self::assertSame(1, preg_match('/>\s*(\d{6})\s*</', $html, $m));

        $res = (new EmailVerificationController())->verifyEmail(new \WP_REST_Request(['email' => $email, 'code' => $m[1]]));
        self::assertSame(200, $res->get_status(), 'verification completes');
        $data = $res->get_data();
        self::assertIsArray($data);
        return $data['data'];
    }

    public function testVerifyResponseCountsTheLinkedWallets(): void
    {
        $this->wallet(503, self::OWNER, 'cosmos1second');

        $data = self::verify(self::OWNER, 'owner@example.com');

        self::assertSame(2, $data['linked_wallet_count'] ?? null);
        self::assertArrayNotHasKey('wallets', $data, 'no wallet detail in an auth response');
        self::assertStringNotContainsString(self::ADDRESS, (string) json_encode($data));
    }

    public function testVerifyResponseIsZeroWhenNoWalletIsLinked(): void
    {
        $this->user(self::STRANGER, 'nowallet@example.com');

        $data = self::verify(self::STRANGER, 'nowallet@example.com');

        self::assertSame(0, $data['linked_wallet_count'] ?? null);
    }

    public function testAFailedWalletReadDoesNotBlockVerification(): void
    {
        $GLOBALS['__bcc_wu']['read_fails'] = true;

        $data = self::verify(self::OWNER, 'owner@example.com');

        self::assertSame(0, $data['linked_wallet_count'] ?? null);
        self::assertSame('1', $GLOBALS['__bcc_ph']['meta'][self::OWNER][AuthSupport::META_EMAIL_VERIFIED]);
    }
}
