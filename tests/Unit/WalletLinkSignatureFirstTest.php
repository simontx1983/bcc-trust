<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\WalletAuthController;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * E-351: POST /auth/wallet-link checks the signature before it says that a
 * wallet is already linked. Without a valid signature the answer is the same
 * whoever the wallet belongs to.
 *
 * Real: WalletAuthController::walletLink, WalletRepository and bcc-core's
 * WalletIdentityService, so the free wallet's answers are core's own.
 * Stand-ins: the challenge store, the signature check, the link writer.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletLinkSignatureFirstTest extends TestCase
{
    private const ME    = 42;
    private const OTHER = 43;
    private const ADDR  = '0xabcdef0000000000000000000000000000000001';
    private const KEY   = 'bcc_wc_42_';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-link-order-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once CoreSibling::require('src/Crypto/WalletChallenge.php');
        require_once CoreSibling::require('src/Wallet/WalletVerificationRequest.php');
        require_once CoreSibling::require('src/Wallet/WalletIdentityService.php');
        $GLOBALS['__bcc_ph'] = [
            'users' => [self::ME => ['email' => 'member@example.com', 'login' => 'u42', 'display' => 'User 42']],
            'meta' => [], 'transients' => [], 'security_mail' => [], 'actions' => [], 'options' => [],
        ];
        $GLOBALS['__bcc_lo'] = ['links' => [], 'valid' => ['evm|msg-7|good-sig', 'evm|msg-8|good-sig'], 'verified' => [], 'linked' => [], 'audit' => []];
        self::issue(7);
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return (str_contains($sql, 'user_id != %d') ? 'other' : 'mine') . json_encode($args);
            }

            public function get_var(string $sql): string
            {
                $others              = str_starts_with($sql, 'other');
                [$user, $chain, $at] = json_decode(substr($sql, $others ? 5 : 4), true);
                return (string) count(array_filter(
                    $GLOBALS['__bcc_lo']['links'],
                    static fn(array $l): bool => ($l[0] === $user) !== $others && $l[1] === $chain && $l[2] === $at
                ));
            }
        };
    }

    /** Store the member's challenge for an address, as GET /auth/nonce does. */
    private static function issue(int $chainId, string $purpose = 'verify', string $address = self::ADDR): void
    {
        $GLOBALS['__bcc_lo']['challenges'][self::KEY . md5($address)] = [
            'message'    => 'msg-' . $chainId,
            'chain_id'   => $chainId,
            'chain_slug' => [7 => 'ethereum', 8 => 'base', 9 => 'osmosis'][$chainId],
            'purpose'    => $purpose,
            'expires_at' => time() + 300,
        ];
    }

    /** @return array{int, mixed} status and body */
    private static function link(string $signature, string $address = self::ADDR): array
    {
        $response = (new WalletAuthController())->walletLink(
            new \WP_REST_Request(['wallet_address' => $address, 'signature' => $signature])
        );
        return [$response->get_status(), $response->get_data()];
    }

    /** @return array<string, array{int}> */
    public static function owners(): array
    {
        return ['my own account' => [self::ME], 'another account' => [self::OTHER]];
    }

    private static function assertNothingLinked(): void
    {
        self::assertSame([], $GLOBALS['__bcc_lo']['linked']);
        self::assertSame([], $GLOBALS['__bcc_lo']['audit']);
        self::assertSame([], $GLOBALS['__bcc_ph']['security_mail']);
    }

    #[DataProvider('owners')]
    public function testAWrongSignatureGetsTheAnswerOfAFreeWallet(int $owner): void
    {
        $free = self::link('junk');
        self::assertSame(403, $free[0]);

        self::issue(7);
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        self::assertSame($free, self::link('junk'));
        self::assertNothingLinked();
    }

    #[DataProvider('owners')]
    public function testASignedRequestIsToldThatTheWalletIsLinked(int $owner): void
    {
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        [$status, $body] = self::link('good-sig');

        self::assertSame(409, $status);
        self::assertSame('bcc_conflict', $body['error']['code']);
        self::assertSame(
            $owner === self::ME ? 'This wallet is already linked to your account.' : 'This wallet is already linked to another account.',
            $body['error']['message']
        );
        self::assertSame(['evm|msg-7|good-sig'], $GLOBALS['__bcc_lo']['verified'], 'checked once');
        self::assertNothingLinked();
    }

    #[DataProvider('owners')]
    public function testTheChallengeIsSpentByEitherAnswer(int $owner): void
    {
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        self::assertSame(409, self::link('good-sig')[0]);
        self::assertSame(400, self::link('good-sig')[0], 'the same signature again');

        self::issue(7);
        self::assertSame(403, self::link('junk')[0]);
        self::assertSame(400, self::link('good-sig')[0], 'a wrong signature spent it');
    }

    /** Two requests at once: the second finds the challenge gone between its look and the spending. */
    #[DataProvider('owners')]
    public function testALostRaceGetsTheAnswerOfAFreeWallet(int $owner): void
    {
        $GLOBALS['__bcc_lo']['on_consume'] = static function (string $key): void {
            unset($GLOBALS['__bcc_lo']['challenges'][$key]);
        };
        $free = self::link('good-sig');
        self::assertSame(403, $free[0]);

        self::issue(7);
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        self::assertSame($free, self::link('good-sig'));
        self::assertSame([], $GLOBALS['__bcc_lo']['verified']);
    }

    /** The signed text names its chain, so it proves nothing on another one. */
    #[DataProvider('owners')]
    public function testANewerChallengeForAnotherChainProvesNothingHere(int $owner): void
    {
        $GLOBALS['__bcc_lo']['on_consume'] = static fn() => self::issue(8);
        $free = self::link('good-sig');
        self::assertSame(403, $free[0]);

        self::issue(7);
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        self::assertSame($free, self::link('good-sig'));
    }

    #[DataProvider('owners')]
    public function testAChallengeForAnAccountChangeProvesNothingHere(int $owner): void
    {
        self::issue(7, 'confirm_account_delete');
        $free = self::link('good-sig');
        self::assertSame(403, $free[0]);

        self::issue(7, 'confirm_account_delete');
        $GLOBALS['__bcc_lo']['links'] = [[$owner, 7, self::ADDR]];

        self::assertSame($free, self::link('good-sig'));
    }

    /** An address in another chain's form is refused first, whoever has it linked: nothing is spent or checked. */
    #[DataProvider('owners')]
    public function testAnotherChainsAddressFormIsRefusedBeforeAnythingElse(int $owner): void
    {
        $address = 'cosmos1' . str_repeat('q', 38);
        self::issue(9, 'verify', $address);
        $free = self::link('good-sig', $address);
        self::assertSame([400, 'Invalid wallet address format.'], [$free[0], $free[1]['error']['message']]);

        $GLOBALS['__bcc_lo']['links'] = [[$owner, 9, $address]];

        self::assertSame($free, self::link('good-sig', $address));
        self::assertArrayHasKey(self::KEY . md5($address), $GLOBALS['__bcc_lo']['challenges'], 'not spent');
        self::assertSame([], $GLOBALS['__bcc_lo']['verified']);
        self::assertNothingLinked();
    }

    public function testAFreeWalletIsStillLinkedAndCheckedOnce(): void
    {
        // The same address on another chain is another wallet link.
        $GLOBALS['__bcc_lo']['links'] = [[self::OTHER, 8, self::ADDR]];

        self::assertSame(200, self::link('good-sig')[0]);
        self::assertSame([[self::ME, 'ethereum', self::ADDR]], $GLOBALS['__bcc_lo']['linked']);
        self::assertSame(['evm|msg-7|good-sig'], $GLOBALS['__bcc_lo']['verified']);
        self::assertSame(['wallet_linked'], $GLOBALS['__bcc_lo']['audit']);
        self::assertSame(['member@example.com'], array_column($GLOBALS['__bcc_ph']['security_mail'], 'to'), 'the member is told once');
    }
}
