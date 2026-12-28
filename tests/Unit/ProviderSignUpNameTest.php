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
 * A Google, X or GitHub sign-up stores the display name the member typed. A
 * name left empty is the handle, as in the wallet and password sign-ups; the
 * provider's name is neither used nor kept.
 *
 * Against the REAL oauthLogin() (signed bridge gate included) and
 * oauthComplete().
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProviderSignUpNameTest extends TestCase
{
    private const PROVIDER_NAME = 'Pat Provider';

    protected function setUp(): void
    {
        parent::setUp();
        if (!\function_exists('wp_generate_password')) {
            eval('function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat("p", $length); }');
        }
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users' => [], 'meta' => [], 'passwords' => [], 'transients' => [],
            'mail' => [], 'actions' => [], 'audit' => [], 'locks' => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public string $last_error = '';

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }

            /** @return list<string> nobody holds the provider account yet */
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
    }

    /** @return iterable<string, array{string}> */
    public static function providers(): iterable
    {
        yield 'Google' => ['google'];
        yield 'X'      => ['twitter'];
        yield 'GitHub' => ['github'];
    }

    /** The first step, as the website's server calls it: returns the provider_token. */
    private static function firstStep(string $provider): string
    {
        $req = new \WP_REST_Request([
            'provider'       => $provider,
            'provider_id'    => 'id-1',
            'email'          => $provider === 'twitter' ? '' : 'newcomer@example.test',
            'email_verified' => $provider !== 'twitter',
            'display_name'   => self::PROVIDER_NAME,
        ]);
        $ts    = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $req->set_header('x-bcc-oauth-timestamp', $ts);
        $req->set_header('x-bcc-oauth-nonce', $nonce);
        $req->set_header(
            'x-bcc-oauth-signature',
            hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $req->get_body(), (string) BCC_OAUTH_BRIDGE_SECRET)
        );
        $data = (new OAuthController())->oauthLogin($req)->get_data();
        self::assertSame('handle_required', $data['data']['status'] ?? null);
        self::assertStringNotContainsString(self::PROVIDER_NAME, (string) json_encode($data), 'nor sent back');

        return (string) $data['data']['provider_token'];
    }

    /** The second step, as the sign-up page sends it: returns the stored display name. */
    private static function storedName(string $token, ?string $typed): string
    {
        $params = ['provider_token' => $token, 'handle' => 'newcomer', 'email' => 'newcomer@example.test'];
        if ($typed !== null) {
            $params['display_name'] = $typed;
        }
        $res = (new OAuthController())->oauthComplete(new \WP_REST_Request($params));
        self::assertSame(201, $res->get_status());
        $userId = (int) $res->get_data()['data']['user_id'];

        return (string) $GLOBALS['__bcc_ph']['users'][$userId]['display'];
    }

    #[DataProvider('providers')]
    public function testANameLeftEmptyIsTheHandle(string $provider): void
    {
        self::assertSame('newcomer', self::storedName(self::firstStep($provider), null));
    }

    public function testBlanksAreEmptyToo(): void
    {
        self::assertSame('newcomer', self::storedName(self::firstStep('google'), '   '));
    }

    #[DataProvider('providers')]
    public function testATypedNameIsKept(string $provider): void
    {
        self::assertSame('Newcomer N.', self::storedName(self::firstStep($provider), 'Newcomer N.'));
    }

    #[DataProvider('providers')]
    public function testTheProvidersNameIsNotKept(string $provider): void
    {
        self::firstStep($provider);

        self::assertNotSame([], $GLOBALS['__bcc_ph']['transients']);
        self::assertStringNotContainsString(
            self::PROVIDER_NAME,
            (string) json_encode([$GLOBALS['__bcc_ph']['transients'], $GLOBALS['__bcc_ph']['meta'], $GLOBALS['__bcc_ph']['users']])
        );
    }

    /** A sign-up that was started just before this release still carries the name. */
    public function testATokenThatStillCarriesTheProvidersNameDoesNotUseIt(): void
    {
        AuthSupport::storeOauthProviderToken('older-token', [
            'provider' => 'google', 'provider_id' => 'id-1', 'email' => 'newcomer@example.test',
            'email_verified' => true, 'display_name' => self::PROVIDER_NAME,
        ]);

        self::assertSame('newcomer', self::storedName('older-token', null));
    }
}
