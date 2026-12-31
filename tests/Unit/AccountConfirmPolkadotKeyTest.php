<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Crypto\WalletChallenge;
use BCC\Core\Wallet\WalletIdentityService;
use BCC\Trust\Core\REST\AccountCredentialCheck;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use BCC\Trust\Core\REST\RecoveryEmailEndpoint;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * One Polkadot key has several written forms (SS58 prefixes). A link is
 * stored in the prefix-0 form; the wallet may show another one. Confirming
 * an account change, or adding a recovery email, goes by the KEY that
 * signed, as sign-in does, never by which form was sent.
 *
 * Pinned, over the real endpoints and AccountCredentialCheck:
 *   - every form of the member's own key confirms;
 *   - a signature by another key is refused, whichever form is sent;
 *   - another member's key is refused, even with a good signature;
 *   - an unverified or too new link is refused in every form;
 *   - the challenge is spent once, under the address it was issued for,
 *     and only for its own purpose;
 *   - for the stored form a refused link is still answered before the
 *     challenge is spent, so the same signature can be sent again.
 *
 * The other chains are pinned in AccountWalletConfirmTest.
 */
#[CoversClass(AccountCredentialCheck::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountConfirmPolkadotKeyTest extends TestCase
{
    private const USER  = 70;
    private const OTHER = 71;

    /** The member's key in three written forms; the link stores the first. */
    private const OWN_STORED = '1NthTCKurNHLW52mMa6iA8Gz7UFYW5UnM3yTSpVdGu4Th7h';
    private const OWN_42     = '5CSbZ7wG456oty4WoiX6a1J88VUbrCXLhrKVJ9q95BsYH4TZ';
    private const OWN_2      = 'CxDDSH8gS7jecsxaRL9Txf8H5kqesLXAEAEgp76Yz632J9M';

    /** Another member's key in two written forms. */
    private const FOREIGN_STORED = '15oF4uVJwmo4TdGW7VfQxNLavjCXviqxT9S1MgbjMNHr6Sp5';
    private const FOREIGN_42     = '5GrwvaEF5zXb26Fz9rcQpDWS57CtERHpNehXCPcNoHGKutQY';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/polkadot-confirm-stubs.php';
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        require_once __DIR__ . '/../Stubs/wallet-confirm-stubs.php';

        $GLOBALS['__bcc_dot'] = ['verified' => [], 'no_canonical' => false];
        $GLOBALS['__bcc_ph']  = [
            'users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'options' => [],
            'audit' => [], 'audit_meta' => [], 'canary' => [], 'current_user' => self::USER, 'passwords' => [],
        ];
        $GLOBALS['__bcc_wc'] = [
            'challenges' => [], 'consumed' => [], 'issued' => [], 'deleted' => [],
            'links' => [
                ['id' => 1, 'user_id' => self::USER, 'chain_id' => 7, 'address' => self::OWN_STORED, 'verified_at' => time() - 3 * 86400],
                ['id' => 2, 'user_id' => self::OTHER, 'chain_id' => 7, 'address' => self::FOREIGN_STORED, 'verified_at' => time() - 3 * 86400],
            ],
        ];

        foreach ([self::USER => 'me@example.com', self::OTHER => 'other@example.com'] as $id => $email) {
            $GLOBALS['__bcc_ph']['users'][$id] = ['email' => $email, 'login' => 'u' . $id, 'display' => 'User ' . $id];
            $GLOBALS['__bcc_ph']['meta'][$id]  = ['bcc_handle' => 'handle' . $id, '_bcc_email_verified' => '1'];
        }
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_HAS_PASSWORD] = '0';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . JwtToken::encode(self::USER, 'handle' . self::USER, ['auth_time' => time()]);
    }

    /** @return array<string, array{string}> */
    public static function ownForms(): array
    {
        return ['the stored form' => [self::OWN_STORED], 'prefix 42' => [self::OWN_42], 'prefix 2' => [self::OWN_2]];
    }

    /** @return array<string, array{string}> */
    public static function foreignForms(): array
    {
        return ['the stored form' => [self::FOREIGN_STORED], 'prefix 42' => [self::FOREIGN_42]];
    }

    /**
     * Ask for a challenge for $address and sign it with the key whose
     * prefix-0 form is $signer.
     *
     * @return array{wallet_address: string, chain_slug: string, signature: string}
     */
    private static function proof(string $address, string $signer = self::OWN_STORED, string $purpose = WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE): array
    {
        $c = WalletIdentityService::generateChallenge(self::USER, 'polkadot', 7, $address, $purpose);
        return ['wallet_address' => $address, 'chain_slug' => 'polkadot', 'signature' => 'sig-by:' . $signer . ':' . $c['message']];
    }

    /**
     * @param array<string, mixed> $proof
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function delete(array $proof): array
    {
        $res = (new MyAccountEndpoint())->deleteAccount(new \WP_REST_Request(['confirm' => 'DELETE'] + $proof));
        return [$res->get_status(), $res->get_data()['error'] ?? []];
    }

    #[DataProvider('ownForms')]
    public function testEveryFormOfTheMembersKeyConfirmsAndTheChallengeIsSpentOnce(string $address): void
    {
        $proof = self::proof($address);

        [$status] = self::delete($proof);

        self::assertSame(200, $status);
        self::assertSame([self::USER], $GLOBALS['__bcc_wc']['deleted']);
        self::assertSame(
            [['user' => self::USER, 'address' => strtolower($address), 'purpose' => WalletChallenge::PURPOSE_CONFIRM_ACCOUNT_DELETE]],
            $GLOBALS['__bcc_wc']['consumed'],
            'spent once, under the address it was issued for'
        );

        [$status, $err] = self::delete($proof);
        self::assertSame(400, $status, 'the same signature never works twice');
        self::assertSame('bcc_invalid_request', $err['code']);
        self::assertSame([self::USER], $GLOBALS['__bcc_wc']['deleted']);
        self::assertCount(1, $GLOBALS['__bcc_dot']['verified'], 'and is not even looked at');
    }

    #[DataProvider('ownForms')]
    public function testASignatureByAnotherKeyIsRefusedInEveryForm(string $address): void
    {
        [$status, $err] = self::delete(self::proof($address, self::FOREIGN_STORED));

        self::assertSame(401, $status);
        self::assertSame('bcc_signature_invalid', $err['code']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    #[DataProvider('foreignForms')]
    public function testAnotherMembersKeyIsRefusedEvenWithItsOwnGoodSignature(string $address): void
    {
        [$status, $err] = self::delete(self::proof($address, self::FOREIGN_STORED));

        self::assertSame(400, $status);
        self::assertSame('That wallet is not linked to your account.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    #[DataProvider('ownForms')]
    public function testAnUnverifiedLinkIsRefusedInEveryForm(string $address): void
    {
        $GLOBALS['__bcc_wc']['links'][0]['verified_at'] = null;

        [$status, $err] = self::delete(self::proof($address));

        self::assertSame(400, $status);
        self::assertSame('That wallet is not verified.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    #[DataProvider('ownForms')]
    public function testALinkYoungerThan48HoursIsRefusedInEveryForm(string $address): void
    {
        $verifiedAt = time() - 3600;
        $GLOBALS['__bcc_wc']['links'][0]['verified_at'] = $verifiedAt;

        [$status, $err] = self::delete(self::proof($address));

        self::assertSame(403, $status);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $verifiedAt + 48 * 3600), $err['data']['usable_at']);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
        self::assertCount(
            $address === self::OWN_STORED ? 0 : 1,
            $GLOBALS['__bcc_wc']['consumed'],
            'the stored form is found before the challenge is spent'
        );
    }

    #[DataProvider('ownForms')]
    public function testAChallengeForAnotherChangeIsRefusedInEveryForm(string $address): void
    {
        [$status, $err] = self::delete(self::proof($address, self::OWN_STORED, WalletChallenge::PURPOSE_CONFIRM_EMAIL_CHANGE));

        self::assertSame(400, $status);
        self::assertSame('Challenge not found or expired. Please request a new nonce.', $err['message']);
        self::assertSame([], $GLOBALS['__bcc_dot']['verified'], 'no signature check without a challenge');
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);
    }

    public function testWithoutThePrefix0FormTheAddressAsSentDecides(): void
    {
        // A verify route that does not return `canonical_address`.
        $GLOBALS['__bcc_dot']['no_canonical'] = true;

        [$status, $err] = self::delete(self::proof(self::OWN_42));
        self::assertSame(400, $status);
        self::assertSame('That wallet is not linked to your account.', $err['message']);

        [$status] = self::delete(self::proof(self::OWN_STORED));
        self::assertSame(200, $status);
    }

    #[DataProvider('ownForms')]
    public function testTheSignUpWalletAddsARecoveryEmailButConfirmsNoAccountChange(string $address): void
    {
        // Signed up an hour ago with this wallet: too new for an account
        // change, allowed for the account's first real email.
        $now = time();
        $GLOBALS['__bcc_ph']['users'][self::USER]['email']      = 'wallet-abc@noreply.bcc.local';
        $GLOBALS['__bcc_ph']['users'][self::USER]['registered'] = $now - 3600;
        $GLOBALS['__bcc_ph']['meta'][self::USER][AccountRecoveryService::META_SIGNUP_WALLET_LINK] = '1';
        $GLOBALS['__bcc_wc']['links'][0]['verified_at'] = $now - 3600;

        [$status] = self::delete(self::proof($address));
        self::assertSame(403, $status);
        self::assertSame([], $GLOBALS['__bcc_wc']['deleted']);

        $res = (new RecoveryEmailEndpoint())->requestRecoveryEmail(new \WP_REST_Request(
            ['email' => 'new@example.com'] + self::proof($address, self::OWN_STORED, WalletChallenge::PURPOSE_VERIFY)
        ));

        self::assertSame(200, $res->get_status(), (string) json_encode($res->get_data()));
    }
}
