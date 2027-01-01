<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\AccountCredentialCheck;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A wrong current password in the account settings names its field
 * (`data.field`), so the website can mark the right box. No other refusal of
 * those routes names one, and neither does a signed-out route.
 */
#[CoversClass(AccountCredentialCheck::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WrongCurrentPasswordNamesItsFieldTest extends TestCase
{
    private const ID       = 10;
    private const PASSWORD = 'correct horse battery';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . (str_starts_with($this->name(), 'testASignedOut')
            ? '/../Stubs/handle-rename-identity-stubs.php'
            : '/../Stubs/pending-email-stubs.php');
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        if (!str_starts_with($this->name(), 'testASignedOut')) {
            require_once __DIR__ . '/../Stubs/wallet-confirm-stubs.php'; // PeepSo's "members may delete themselves"
        }
        require_once __DIR__ . '/../Stubs/breached-password-stubs.php';
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph']   = [
            'users'        => [self::ID => ['email' => 'alice@example.test', 'login' => AuthSupport::deriveLogin('alice'), 'display' => 'Alice']],
            'meta'         => [self::ID => [
                HandleService::META_HANDLE                => 'alice',
                AuthSupport::META_EMAIL_VERIFIED          => '1',
                AccountRecoveryService::META_HAS_PASSWORD => '1',
            ]],
            'passwords'    => [self::ID => self::PASSWORD],
            'reset_keys'   => [self::ID => 'k'],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'canary'       => [],
            'deleted'      => [],
            'wallets'      => [],
            'current_user' => self::ID,
        ];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function changes(): array
    {
        return [
            'email'    => ['patchEmail', ['email' => 'new@example.test']],
            'password' => ['patchPassword', ['password' => 'a brand new password']],
            'delete'   => ['deleteAccount', ['confirm' => 'DELETE']],
        ];
    }

    /** @param array<string, string> $params */
    #[DataProvider('changes')]
    public function testAWrongCurrentPasswordNamesItsField(string $method, array $params): void
    {
        foreach (['wrong', '   '] as $typed) {
            self::assertSame(
                [
                    'code'    => 'bcc_invalid_request',
                    'message' => 'Current password is incorrect.',
                    'status'  => 422,
                    'data'    => ['field' => 'current_password'],
                ],
                self::refusal((new MyAccountEndpoint())->$method(new \WP_REST_Request(['current_password' => $typed] + $params)))
            );
        }
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string}> */
    public static function otherRefusals(): array
    {
        $right = ['current_password' => self::PASSWORD];

        return [
            'no such email'      => ['patchEmail', $right + ['email' => 'nonsense'], 'Email address is not valid.'],
            'too short'          => ['patchPassword', $right + ['password' => 'short'], 'Password must be at least 8 characters.'],
            'not confirmed'      => ['deleteAccount', $right + ['confirm' => 'no'], 'Send `confirm: "DELETE"` to confirm account deletion.'],
            'no password at all' => ['deleteAccount', ['confirm' => 'DELETE'], 'Confirm with your current password.'],
        ];
    }

    /** @param array<string, string> $params */
    #[DataProvider('otherRefusals')]
    public function testAnotherRefusalNamesNoField(string $method, array $params, string $message): void
    {
        $error = self::refusal((new MyAccountEndpoint())->$method(new \WP_REST_Request($params)));

        self::assertSame([$message, 422], [$error['message'], $error['status']]);
        self::assertArrayNotHasKey('data', $error);
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string}> */
    public static function signedOut(): array
    {
        return [
            'sign-in, wrong password'  => ['login', ['identifier' => 'alice', 'password' => 'wrong'], 'bcc_invalid_credentials'],
            'sign-in, unknown member'  => ['login', ['identifier' => 'nobody', 'password' => 'wrong'], 'bcc_invalid_credentials'],
            'sign-in, a sent field'    => ['login', ['identifier' => 'alice', 'password' => 'wrong', 'current_password' => 'wrong'], 'bcc_invalid_credentials'],
            'reset, wrong link'        => ['resetPassword', ['key' => 'x', 'login' => 'alice', 'password' => 'a brand new password'], 'bcc_invalid_reset_token'],
            'reset, too short'         => ['resetPassword', ['key' => 'k', 'login' => 'alice', 'password' => 'short'], 'bcc_weak_password'],
            'sign-up, too short'       => ['signup', ['handle' => 'dana', 'email' => 'dana@example.test', 'password' => 'short'], 'bcc_invalid_request'],
        ];
    }

    /** @param array<string, string> $params */
    #[DataProvider('signedOut')]
    public function testASignedOutAnswerNamesNoField(string $method, array $params, string $code): void
    {
        $error = self::refusal((new PasswordAuthController())->$method(new \WP_REST_Request($params)));

        self::assertSame($code, $error['code']);
        self::assertArrayNotHasKey('data', $error);
    }

    /** @return array<string, mixed> */
    private static function refusal(\WP_REST_Response $response): array
    {
        $body = $response->get_data();
        self::assertIsArray($body);
        self::assertSame($response->get_status(), $body['error']['status'] ?? null);

        return $body['error'];
    }
}
