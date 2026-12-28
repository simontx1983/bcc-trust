<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\MyAccountEndpoint;
use BCC\Trust\Core\Services\AccountRecoveryService;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /me/account/email: the signed-in member's own address and whether it
 * is confirmed, for Settings → Account.
 *
 *   - only ever the caller's own; nothing in the request picks a member;
 *   - signed out 401, suspended 403, each without an address;
 *   - a wallet sign-up's placeholder is never sent: null;
 *   - what could not be read is a 503, never "no email";
 *   - `no-store`, a limit per member, no address in any log.
 *
 * Runs the REAL endpoint and AccountRecoveryService over the in-memory
 * WordPress of account-prehijack-stubs.php. Subprocess-only.
 */
#[CoversMethod(MyAccountEndpoint::class, 'getEmail')]
#[CoversMethod(AccountRecoveryService::class, 'ownEmail')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OwnEmailReadTest extends TestCase
{
    private const USER        = 40;
    private const OTHER       = 41;
    private const MINE        = 'me@example.com';
    private const THEIRS      = 'other@example.com';
    private const PLACEHOLDER = 'wallet-abc@noreply.bcc.local';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/pending-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';

        $GLOBALS['__bcc_ph'] = [
            'users'        => [],
            'meta'         => [],
            'transients'   => [],
            'mail'         => [],
            'actions'      => [],
            'options'      => [],
            'audit'        => [],
            'canary'       => [],
            'current_user' => self::USER,
        ];
        $GLOBALS['__bcc_susp'] = [];
        $this->user(self::USER, self::MINE, '1');
        $this->user(self::OTHER, self::THEIRS, '1');
    }

    private function user(int $id, string $email, ?string $confirmed): void
    {
        $GLOBALS['__bcc_ph']['users'][$id] = ['email' => $email, 'login' => 'u' . $id, 'display' => 'User ' . $id];
        $GLOBALS['__bcc_ph']['meta'][$id]  = $confirmed === null ? [] : [AuthSupport::META_EMAIL_VERIFIED => $confirmed];
    }

    /** @param array<string, mixed> $params */
    private static function read(array $params = []): \WP_REST_Response
    {
        return (new MyAccountEndpoint())->getEmail(new \WP_REST_Request($params));
    }

    /** @return array<string, mixed> */
    private static function answer(\WP_REST_Response $response): array
    {
        self::assertSame(200, $response->get_status());
        $body = $response->get_data();
        self::assertIsArray($body);

        return $body['data'];
    }

    /** An error with this status and code, and no address anywhere in it. */
    private static function assertRefused(int $status, string $code, \WP_REST_Response $response): void
    {
        $json = (string) json_encode($response->get_data());
        self::assertSame($status, $response->get_status(), $json);
        self::assertStringContainsString('"' . $code . '"', $json);
        self::assertStringNotContainsString('@', $json, 'no address in an error');
    }

    /** @return array<string, array{string, string|null, string|null, bool|null}> address, marker, expected email, expected state */
    public static function ownAddresses(): array
    {
        return [
            'confirmed'                    => [self::MINE, '1', self::MINE, true],
            'waiting for its code'         => [self::MINE, '0', self::MINE, false],
            'from before the marker'       => [self::MINE, null, self::MINE, false],
            'a wallet placeholder'         => [self::PLACEHOLDER, null, null, null],
            'a placeholder, marker 1'      => [self::PLACEHOLDER, '1', null, null],
            'a placeholder in capitals'    => [strtoupper(self::PLACEHOLDER), '1', null, null],
            'no address'                   => ['', '1', null, null],
            'an address that is no email'  => ['not-an-email', '0', null, null],
        ];
    }

    #[DataProvider('ownAddresses')]
    public function testTheMemberReadsTheirOwnAddressAndItsState(string $stored, ?string $marker, ?string $email, ?bool $confirmed): void
    {
        $this->user(self::USER, $stored, $marker);

        self::assertSame(['email' => $email, 'email_confirmed' => $confirmed], self::answer(self::read()));
        self::assertSame($confirmed, AccountRecoveryService::emailConfirmed(self::USER), 'the wallet list says the same');
    }

    public function testAWalletSignUpsTypedAddressIsNotTheAccountsYet(): void
    {
        $this->user(self::USER, self::PLACEHOLDER, '0');
        $GLOBALS['__bcc_ph']['meta'][self::USER][\BCC\Trust\Core\Services\PendingEmailService::META_PENDING_SIGNUP_EMAIL] = 'typed@example.com';

        self::assertSame(['email' => null, 'email_confirmed' => null], self::answer(self::read()));
    }

    public function testNothingInTheRequestPicksAnotherMember(): void
    {
        $asked = ['user_id' => self::OTHER, 'id' => self::OTHER, 'user' => self::OTHER, 'email' => self::THEIRS];
        self::assertSame(self::MINE, self::answer(self::read($asked))['email']);

        $GLOBALS['__bcc_ph']['current_user'] = self::OTHER;
        self::assertSame(self::THEIRS, self::answer(self::read())['email'], 'the other member reads their own');
    }

    public function testASignedOutVisitorGetsNothing(): void
    {
        $GLOBALS['__bcc_ph']['current_user'] = 0;

        self::assertRefused(401, 'bcc_unauthorized', self::read(['user_id' => self::USER]));
    }

    public function testASuspendedMemberIsRefused(): void
    {
        $GLOBALS['__bcc_susp'] = [self::USER => true];

        $response = self::read();
        self::assertRefused(403, 'bcc_forbidden', $response);
        self::assertStringContainsString('"account_suspended"', (string) json_encode($response->get_data()));
    }

    public function testWhatCouldNotBeReadIsAnErrorAndNeverNoEmail(): void
    {
        UserMetaRepository::$unreadable = [self::USER => true];
        self::assertRefused(503, 'bcc_unavailable', self::read());

        UserMetaRepository::$unreadable = [];
        self::assertSame(self::MINE, self::answer(self::read())['email'], 'control: readable again');

        unset($GLOBALS['__bcc_ph']['users'][self::USER]);
        self::assertRefused(503, 'bcc_unavailable', self::read());
        $this->user(self::USER, self::MINE, '1');

        $GLOBALS['__bcc_susp'] = [self::USER => null];
        self::assertRefused(503, 'bcc_unavailable', self::read());
    }

    public function testEachMemberHasTheirOwnLimit(): void
    {
        $GLOBALS['__bcc_ph']['throttle_counting'] = true;
        for ($i = 0; $i < 30; $i++) {
            self::answer(self::read());
        }
        self::assertRefused(429, 'bcc_rate_limited', self::read());

        $GLOBALS['__bcc_ph']['current_user'] = self::OTHER;
        self::answer(self::read());
        self::assertNotContains('account_email:' . self::USER, $GLOBALS['__bcc_ph']['throttle_keys'], 'reading leaves the change limit alone');
        self::assertSame([60], array_values(array_unique($GLOBALS['__bcc_ph']['throttle_windows'])));
    }

    public function testTheAnswerIsNotStoredAndNothingIsLogged(): void
    {
        $response = self::read();
        $headers  = (new \ReflectionProperty($response, 'headers'))->getValue($response);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);

        $GLOBALS['__bcc_susp'] = [self::USER => null];
        self::read();
        $GLOBALS['__bcc_susp']          = [];
        UserMetaRepository::$unreadable = [self::USER => true];
        self::read();

        self::assertSame([], $GLOBALS['__bcc_ph']['audit']);
        $logged = array_intersect_key($GLOBALS['__bcc_ph'], array_flip(['audit_log', 'log_info', 'log_warnings', 'log_errors']));
        self::assertStringNotContainsString('@', (string) json_encode($logged));
    }

    public function testItIsAReadBesideTheChange(): void
    {
        require_once __DIR__ . '/../Stubs/route-registration-stubs.php';
        $GLOBALS['__bcc_routes'] = [];

        MyAccountEndpoint::register();

        $byMethod = [];
        foreach ($GLOBALS['__bcc_routes'] as $route) {
            if ($route['route'] === '/me/account/email') {
                $byMethod[$route['args']['methods']] = $route['args']['callback'][1];
            }
        }
        self::assertSame(['GET' => 'getEmail', 'POST, PUT, PATCH' => 'patchEmail'], $byMethod);
    }
}
