<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\OAuthController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * POST /auth/oauth takes a provider's email exactly as it was sent, or not at
 * all: an address counts only when WordPress's cleaning leaves it as it is.
 *
 * Runs the REAL register() and oauthLogin(): each request first goes through
 * the arguments the route is registered with, as WordPress does it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProviderEmailAsSentTest extends TestCase
{
    private const MEMBER = 20;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/provider-email-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_routes'] = [];
        $GLOBALS['__bcc_ph'] = ['users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => []];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public string $last_error = '';

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }

            /** @return list<string> */
            public function get_col(string $sql): array
            {
                return [];
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
        OAuthController::register();
    }

    /** @return array<string, mixed> the answer to a signed bridge request */
    private static function signIn(string $provider, mixed $email): array
    {
        $sent = ['provider' => $provider, 'provider_id' => '4242', 'email' => $email, 'email_verified' => true];
        $body = (string) json_encode($sent);
        $args = $GLOBALS['__bcc_routes']['/auth/oauth']['args'];
        $params = $sent;
        foreach ($params as $key => $value) {
            if (isset($args[$key]['sanitize_callback'])) {
                $clean = $args[$key]['sanitize_callback'];
                // sanitize_key and sanitize_text_field leave these values as they are.
                $params[$key] = is_string($clean) && !function_exists($clean) ? $value : $clean($value);
            }
        }
        $request = new \WP_REST_Request($params, $body);
        $time    = (string) time();
        $request->set_header('x-bcc-oauth-timestamp', $time);
        $request->set_header('x-bcc-oauth-nonce', 'nonce-1');
        $request->set_header(
            'x-bcc-oauth-signature',
            hash_hmac('sha256', $time . "\nnonce-1\n" . $body, (string) BCC_OAUTH_BRIDGE_SECRET)
        );
        $response = (new OAuthController())->oauthLogin($request);
        self::assertSame(200, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertIsArray($data['data']);
        return $data['data'];
    }

    private static function member(string $email): void
    {
        $GLOBALS['__bcc_ph']['users'][self::MEMBER] = ['email' => $email, 'login' => 'u20', 'display' => 'Member'];
        $GLOBALS['__bcc_ph']['meta'][self::MEMBER]  = ['bcc_handle' => 'member', AuthSupport::META_EMAIL_VERIFIED => '1'];
    }

    /** @return array<string, mixed> what /auth/oauth-complete will read */
    private static function stored(string $token): array
    {
        $stored = AuthSupport::peekOauthProviderToken($token);
        self::assertIsArray($stored);
        return $stored;
    }

    /** @return iterable<string, array{string, string}> */
    public static function plainAddresses(): iterable
    {
        foreach (['google', 'github'] as $provider) {
            foreach (['me@example.com', 'Me+news@Example.com', 'first.last@mail.example.co.uk', 'me@xn--bcher-kva.example'] as $email) {
                yield "$provider, $email" => [$provider, $email];
            }
        }
    }

    #[DataProvider('plainAddresses')]
    public function testAPlainConfirmedAddressFindsItsMember(string $provider, string $email): void
    {
        self::member($email);

        $data = self::signIn($provider, $email);

        self::assertSame(self::MEMBER, $data['user_id'] ?? null);
        self::assertSame('4242', $GLOBALS['__bcc_ph']['meta'][self::MEMBER][AuthSupport::META_OAUTH_PREFIX . $provider] ?? null);
    }

    #[DataProvider('plainAddresses')]
    public function testAPlainConfirmedAddressWithoutAMemberIsKeptForTheSignUp(string $provider, string $email): void
    {
        $data = self::signIn($provider, $email);

        self::assertSame('handle_required', $data['status'] ?? null);
        self::assertSame($email, $data['email'] ?? null);
        $stored = self::stored((string) $data['provider_token']);
        self::assertSame($email, $stored['email'] ?? null);
        self::assertTrue($stored['email_verified'] ?? null);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function otherAddresses(): iterable
    {
        $cases = [
            'accented letter in the domain'  => "me@ex\u{e4}ample.com",
            'accented letter in the name'    => "me\u{e9}@example.com",
            'invisible character'            => "me@exam\u{200b}ple.com",
            'space in front'                 => ' me@example.com',
            'line break behind'              => "me@example.com\n",
            'dot behind'                     => 'me@example.com.',
            'two dots'                       => 'me@example..com',
            'hyphen at the end of a part'    => 'me@example-.com',
            'second @'                       => 'me@@example.com',
            'not a string'                   => ['me@example.com'],
            'nothing'                        => '',
            'null'                           => null,
        ];
        foreach (['google', 'github'] as $provider) {
            foreach ($cases as $label => $email) {
                yield "$provider, $label" => [$provider, $email];
            }
        }
    }

    #[DataProvider('otherAddresses')]
    public function testAnyOtherAddressIsNoAddress(string $provider, mixed $email): void
    {
        self::member('me@example.com');

        $data = self::signIn($provider, $email);

        self::assertArrayNotHasKey('token', $data);
        self::assertSame('handle_required', $data['status'] ?? null);
        self::assertSame('', $data['email'] ?? null, 'the sign-up asks for an address');
        self::assertArrayNotHasKey(AuthSupport::META_OAUTH_PREFIX . $provider, $GLOBALS['__bcc_ph']['meta'][self::MEMBER]);
        $stored = self::stored((string) $data['provider_token']);
        self::assertSame('', $stored['email'] ?? null);
        self::assertFalse($stored['email_verified'] ?? null);
    }

    #[DataProvider('otherAddresses')]
    public function testAMemberWhoSignsInWithThisProviderNeedsNoAddress(string $provider, mixed $email): void
    {
        self::member('me@example.com');
        $GLOBALS['__bcc_ph']['meta'][self::MEMBER][AuthSupport::META_OAUTH_PREFIX . $provider] = '4242';

        $data = self::signIn($provider, $email);

        self::assertSame(self::MEMBER, $data['user_id'] ?? null);
        self::assertNotEmpty($data['token'] ?? null);
    }
}
