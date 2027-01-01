<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Onchain\Controllers\WalletController;
use BCC\Trust\Onchain\Services\WalletLinkWriteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * DELETE /wallets/{id} never takes away a member's last way to sign in.
 *
 * An account without a usable recovery email signs in with a wallet only, so
 * its last wallet that can sign in stays linked: also when two removals
 * overlap, and also when another wallet is left on a chain that is switched
 * off (wallet sign-in knows active chains only).
 *
 * Real: WalletController::rest_unlink_wallet(), WalletLinkWriteService,
 * AccountRecoveryService::hasRecoveryEmailOrUnknown(). Stand-ins: the wallet table,
 * the claim revoke, the lock (tests/Stubs/wallet-unlink-stubs.php) and
 * WordPress. The real count and the real lock are in
 * tests/Integration/WalletRemovalLockIntegrationTest.php.
 */
#[CoversClass(WalletController::class)]
#[CoversClass(WalletLinkWriteService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletRemovalKeepsAWayInTest extends TestCase
{
    private const MEMBER   = 30;
    private const ACTIVE   = 4;
    private const INACTIVE = 9;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-unlink-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Contracts/WalletLinkWriteInterface.php');
        require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/Cron/AsyncDispatcher.php');

        $GLOBALS['__bcc_ph'] = ['users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'options' => []];
        $GLOBALS['__bcc_wu'] = [
            'wallets'         => [],
            'current_user'    => self::MEMBER,
            'inactive_chains' => [self::INACTIVE],
            'side_effects'    => [],
            'locks'           => [],
            'lock_log'        => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };

        // A wallet sign-up: only the undeliverable placeholder address.
        $this->emailIs(AuthSupport::placeholderEmailForWallet('cosmos1firstexample'));
    }

    private function emailIs(string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][self::MEMBER] = ['email' => $email, 'login' => 'u_example', 'display' => 'Example'];
        $GLOBALS['__bcc_ph']['meta'][self::MEMBER]  = ['bcc_handle' => 'example'];
    }

    private function wallet(int $id, int $chainId = self::ACTIVE): void
    {
        $GLOBALS['__bcc_wu']['wallets'][$id] = (object) [
            'id'             => $id,
            'user_id'        => self::MEMBER,
            'chain_id'       => $chainId,
            'chain_slug'     => 'chain-' . $chainId,
            'wallet_address' => 'cosmos1example' . $id,
            'verified_at'    => '2026-11-01 00:00:00',
        ];
    }

    /** @return array{0: int, 1: string|bool} the status, and the error code or `removed` */
    private static function remove(int $id): array
    {
        $res  = WalletController::rest_unlink_wallet(new \WP_REST_Request(['id' => $id]));
        $body = $res->get_data();
        self::assertIsArray($body);

        return [$res->get_status(), $body['error']['code'] ?? $body['data']['removed']];
    }

    /** @return list<int> */
    private static function left(): array
    {
        return array_keys($GLOBALS['__bcc_wu']['wallets']);
    }

    // ── the plain rule ──────────────────────────────────────────────────

    public function testTheOnlyWalletWithoutAnEmailIsRefusedAndNothingIsTouched(): void
    {
        $this->wallet(501);

        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(501));
        self::assertSame([501], self::left());
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects']);
    }

    public function testTheOnlyWalletWithARealEmailIsRemoved(): void
    {
        $this->emailIs('member@example.test');
        $this->wallet(501);

        self::assertSame([200, true], self::remove(501));
    }

    public function testAnEmailStillWaitingForItsCodeIsNotAWayBackIn(): void
    {
        $this->emailIs('member@example.test');
        $GLOBALS['__bcc_ph']['meta'][self::MEMBER][AuthSupport::META_EMAIL_VERIFIED] = '0';
        $this->wallet(501);

        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(501));
    }

    public function testOfTwoWalletsOneCanGoAndTheOtherStays(): void
    {
        $this->wallet(501);
        $this->wallet(502);

        self::assertSame([200, true], self::remove(501));
        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(502));
        self::assertSame([502], self::left());
    }

    // ── two removals at the same moment ─────────────────────────────────

    public function testTwoOverlappingRemovalsLeaveOneWallet(): void
    {
        $this->wallet(501);
        $this->wallet(502);
        $second = null;
        $GLOBALS['__bcc_wu']['during_revoke'] = static function () use (&$second): void {
            $second = self::remove(502);
        };

        $first = self::remove(501);

        self::assertSame([200, true], $first);
        self::assertSame([503, 'bcc_unavailable'], $second, 'the second waits, then asks to try again');
        self::assertSame([502], self::left());
        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(502), 'trying again gets the real answer');
    }

    /** Tapped twice: the second one finds the wallet gone and changes nothing. */
    public function testTheSameWalletRemovedTwiceIsRemovedOnce(): void
    {
        $this->wallet(501);
        $this->wallet(502);

        self::assertSame([200, true], self::remove(501));
        $effects = $GLOBALS['__bcc_wu']['side_effects'];
        self::assertSame([200, false], self::remove(501));
        self::assertSame($effects, $GLOBALS['__bcc_wu']['side_effects']);
    }

    public function testTheLockIsPerMemberAndReleasedWhateverTheAnswer(): void
    {
        $lock = WalletLinkWriteService::removalLockName(self::MEMBER);
        self::assertNotSame($lock, WalletLinkWriteService::removalLockName(self::MEMBER + 1));
        self::assertLessThanOrEqual(64, strlen(WalletLinkWriteService::removalLockName(PHP_INT_MAX)), 'MySQL refuses a longer name');

        $this->wallet(501);
        self::remove(501);                                  // refused: the last one
        self::remove(999);                                  // absent
        $this->wallet(502);
        $GLOBALS['__bcc_wu']['revoke_throws'] = true;
        self::remove(501);                                  // the revoke fails
        $GLOBALS['__bcc_wu']['revoke_throws'] = false;
        self::remove(501);                                  // removed

        self::assertSame(
            ['acquire:' . $lock, 'release:' . $lock, 'acquire:' . $lock, 'release:' . $lock, 'acquire:' . $lock, 'release:' . $lock, 'acquire:' . $lock, 'release:' . $lock],
            $GLOBALS['__bcc_wu']['lock_log']
        );
    }

    // ── the clean-up job ────────────────────────────────────────────────

    /** Stored before anything changes, and without the wallet's address. */
    public function testTheCleanUpJobIsStoredFirst(): void
    {
        $this->wallet(501);
        $this->wallet(502);

        self::assertSame([200, true], self::remove(501));
        self::assertSame(
            ['job:bcc_wallet_removal_cleanup:[30,501,[77],0,4]', 'revoke:wallet_unlinked:cosmos1example501:4', 'delete:501'],
            array_slice($GLOBALS['__bcc_wu']['side_effects'], 0, 3)
        );
    }

    public function testWithoutTheJobNothingIsRemoved(): void
    {
        $this->wallet(501);
        $this->wallet(502);
        foreach (['job_refused', 'points_unreadable'] as $why) {
            $GLOBALS['__bcc_wu'][$why] = true;
            self::assertSame([503, 'bcc_unavailable'], self::remove(501), $why);
            $GLOBALS['__bcc_wu'][$why] = false;
        }

        self::assertSame([501, 502], self::left());
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects'], 'no claim was revoked either');
    }

    /** WordPress refuses the same job twice within ten minutes: a second try must still work. */
    public function testAJobThatIsAlreadyWaitingIsEnough(): void
    {
        $this->wallet(501);
        $this->wallet(502);
        $GLOBALS['__bcc_wu']['job_refused'] = true;
        $GLOBALS['__bcc_wu']['job_waiting'] = true;

        self::assertSame([200, true], self::remove(501));
    }

    // ── a switched-off chain ────────────────────────────────────────────

    public function testAWalletOnASwitchedOffChainIsNotAWayBackIn(): void
    {
        $this->wallet(501);
        $this->wallet(502, self::INACTIVE);

        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(501));
        self::assertSame([501, 502], self::left());
    }

    public function testAWalletOnASwitchedOffChainCanGoWhileAWorkingOneStays(): void
    {
        $this->wallet(501);
        $this->wallet(502, self::INACTIVE);

        self::assertSame([200, true], self::remove(502));
        self::assertSame([501], self::left());
    }

    // ── what can't be read or written refuses ───────────────────────────

    public function testAnUnreadableCountRefusesTheRemoval(): void
    {
        $this->wallet(501);
        $this->wallet(502);
        $GLOBALS['__bcc_wu']['count_fails'] = true;

        self::assertSame([503, 'bcc_unavailable'], self::remove(501));
        self::assertSame([501, 502], self::left());
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects']);
    }

    /** Is the address proven? Not known is not yes: this could be the last way in. */
    public function testAnUnreadableEmailMarkRefusesTheRemoval(): void
    {
        $this->emailIs('member@example.test');
        $GLOBALS['__bcc_ph']['meta'][self::MEMBER][AuthSupport::META_EMAIL_VERIFIED] = '0';
        $this->wallet(501);
        UserMetaRepository::$unreadableKeys[AuthSupport::META_EMAIL_VERIFIED] = true;

        self::assertSame([503, 'bcc_unavailable'], self::remove(501));
        self::assertSame([501], self::left());
        self::assertSame([], $GLOBALS['__bcc_wu']['side_effects']);

        UserMetaRepository::$unreadableKeys = [];
        self::assertSame([409, 'bcc_last_recovery_method'], self::remove(501));
        self::assertTrue(end(UserMetaRepository::$calls)['fresh'], 'asked from the database, not from memory');
    }

    /** The wallet is still linked, so the answer must not read as success. */
    public function testAFailedDeleteIsNotReportedAsDone(): void
    {
        $this->wallet(501);
        $this->wallet(502);
        $GLOBALS['__bcc_wu']['delete_fails'] = true;

        self::assertSame([503, 'bcc_unavailable'], self::remove(501));
        self::assertNotContains('bcc_wallet_disconnected', $GLOBALS['__bcc_ph']['actions']);
        self::assertNotContains('audit:wallet_unlinked', $GLOBALS['__bcc_wu']['side_effects']);
    }
}
