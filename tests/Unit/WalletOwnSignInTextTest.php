<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\WalletAuthController;
use BCC\Trust\Core\Services\HandleService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Signing in and up with a text of one's own (POST /auth/wallet-nonce), and
 * beside it the shared text for a website that sends no code yet:
 *   - with a code, only that text counts, and nothing falls back;
 *   - without the field, everything is as it was, plus one log line that
 *     holds neither address nor code;
 *   - every reason a text can't be used gives the same answer;
 *   - a try is counted before the limits and before the signature;
 *   - what is used up is asked again: no text, no sign-in.
 *
 * bcc-core's own tests (OwnSignInTextTest) run the texts themselves; here
 * they are the doubles of tests/Stubs/wallet-login-throttle-stubs.php.
 */
#[CoversClass(WalletAuthController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletOwnSignInTextTest extends TestCase
{
    private const ADDR  = '0xabcdef0000000000000000000000000000000001';
    private const OTHER = '0xabcdef0000000000000000000000000000000002';
    private const GONE  = [400, 'bcc_invalid_request', 'Challenge not found or expired. Please request a new nonce.'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-signup-stubs.php';
        require_once __DIR__ . '/../Stubs/wallet-login-throttle-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = [
            'users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'options' => [],
            'throttle_counting' => true,
        ];
        // A shared text is live for the same address in every test here.
        $GLOBALS['__bcc_wl'] = [
            'challenges' => [self::ADDR => [['chain_id' => 7, 'message' => 'shared']]],
            'valid'      => ['evm|shared|good-shared'],
            'consumed'   => [],
            'verified'   => [],
            'own'        => [],
            'own_calls'  => [],
        ];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                return $sql;
            }
            public function get_var(string $sql): ?string
            {
                return $GLOBALS['__bcc_wl']['user_id'] ?? null;
            }
            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('unexpected $wpdb->' . $name);
            }
        };
    }

    /** @return array<string, mixed> */
    private static function nonce(string $method = 'walletOwnNonce', string $address = self::ADDR): array
    {
        $response = (new WalletAuthController())->$method(new \WP_REST_Request(['chain_slug' => 'ethereum', 'wallet_address' => $address]));
        self::assertSame('no-store', self::header($response));

        return ['status' => $response->get_status()] + (array) $response->get_data();
    }

    /** A text of its own; the signature 'good' is right for it. */
    private static function code(string $address = self::ADDR): string
    {
        $data = self::nonce('walletOwnNonce', $address)['data'];
        $GLOBALS['__bcc_wl']['valid'][] = 'evm|' . $data['message'] . '|good';

        return $data['nonce'];
    }

    private static function header(\WP_REST_Response $response): ?string
    {
        // The double keeps its headers private.
        $headers = (new \ReflectionProperty($response, 'headers'))->getValue($response);

        return $headers['Cache-Control'] ?? null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, string, string} status, code, message ('' when it went well)
     */
    private static function send(string $route, array $body): array
    {
        $request  = new \WP_REST_Request($body + ['wallet_address' => self::ADDR, 'signature' => 'good'] + ($route === 'signup' ? ['handle' => 'newhandle'] : []));
        $response = $route === 'signup' ? (new WalletAuthController())->walletSignup($request) : (new WalletAuthController())->walletLogin($request);
        self::assertSame('no-store', self::header($response), 'refusals too');
        $error = $response->get_data()['error'] ?? ['code' => '', 'message' => ''];

        return [$response->get_status(), $error['code'], $error['message']];
    }

    /** Somebody has the wallet: what a sign-in needs, and a sign-up must not find. */
    private static function linked(string $route = 'login'): void
    {
        if ($route === 'signup') {
            return;
        }
        $GLOBALS['__bcc_wl']['user_id'] = '42';
        $GLOBALS['__bcc_ph']['meta'][42][HandleService::META_HANDLE] = 'alice';
    }

    /** @return array<string, array{string}> */
    public static function routes(): array
    {
        return ['sign-in' => ['login'], 'sign-up' => ['signup']];
    }

    // ── asking for a text ───────────────────────────────────────────────

    public function testTheTwoWaysToAskAnswerTheSameShapeAndShareOneLimit(): void
    {
        $own    = self::nonce();
        $shared = self::nonce('walletNonce');

        self::assertSame([200, 200], [$own['status'], $shared['status']]);
        self::assertSame(array_keys($shared['data']), array_keys($own['data']));
        self::assertSame('shared', $shared['data']['nonce'], 'GET keeps the shared text');
        for ($i = 2; $i < AuthSupport::WALLET_NONCE_RATE_LIMIT; $i++) {
            self::assertSame(200, self::nonce()['status']);
        }
        self::assertSame(429, self::nonce()['status'], 'ten together, not ten each');
        self::assertSame(429, self::nonce('walletNonce')['status']);
    }

    public function testATextThatWasNotStoredIsAnErrorAndNotAText(): void
    {
        $GLOBALS['__bcc_wl']['issue_fails'] = true;

        $answer = self::nonce();

        self::assertSame(503, $answer['status']);
        self::assertSame('bcc_unavailable', $answer['error']['code']);
        self::assertArrayNotHasKey('data', $answer);
    }

    // ── with a code ─────────────────────────────────────────────────────

    public function testASignInWithItsOwnTextWorksOnceAndLeavesTheSharedOneAlone(): void
    {
        self::linked();
        $code = self::code();

        self::assertSame(200, self::send('login', ['nonce' => $code])[0]);
        self::assertSame(['count', 'consume#7'], $GLOBALS['__bcc_wl']['own_calls']);
        self::assertSame([], $GLOBALS['__bcc_wl']['consumed'], 'the shared text is not touched');
        self::assertSame([], $GLOBALS['__bcc_ph']['log_info'] ?? [], 'and not counted as the old way');

        self::assertSame(self::GONE, self::send('login', ['nonce' => $code]));
    }

    public function testASignUpWithItsOwnTextUsesItUp(): void
    {
        $code = self::code();

        // The stand-in for creating the account fails, right after the text was used up.
        self::assertSame(500, self::send('signup', ['nonce' => $code])[0]);
        self::assertSame(['count', 'consume#7'], $GLOBALS['__bcc_wl']['own_calls']);
        self::assertSame([], $GLOBALS['__bcc_wl']['consumed']);
        self::assertSame(self::GONE, self::send('signup', ['nonce' => $code]));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function codesThatAreNone(): iterable
    {
        foreach (self::routes() as $name => [$route]) {
            foreach (['empty' => '', 'malformed' => 'x', 'unknown' => str_repeat('a', 32), 'null' => null, 'a number' => 5, 'a list' => ['a'], 'false' => false] as $what => $code) {
                yield "{$name}, {$what}" => [$route, $code];
            }
        }
    }

    /** The shared text is live and its signature is right: it must not help. */
    #[DataProvider('codesThatAreNone')]
    public function testAFieldThatIsThereNeverFallsBack(string $route, mixed $code): void
    {
        self::linked($route);

        self::assertSame(self::GONE, self::send($route, ['nonce' => $code, 'signature' => 'good-shared']));
        self::assertSame([], $GLOBALS['__bcc_wl']['verified'], 'no signature is checked');
        self::assertSame([], $GLOBALS['__bcc_wl']['consumed']);
        self::assertSame([], $GLOBALS['__bcc_ph']['log_info'] ?? []);
    }

    #[DataProvider('routes')]
    public function testACodeInTheAddressLineIsNotTaken(string $route): void
    {
        self::linked($route);
        $request = (new \WP_REST_Request(['wallet_address' => self::ADDR, 'signature' => 'good', 'handle' => 'newhandle']))->withQuery(['nonce' => self::code()]);

        $response = $route === 'signup' ? (new WalletAuthController())->walletSignup($request) : (new WalletAuthController())->walletLogin($request);

        self::assertSame(400, $response->get_status());
        self::assertSame([], $GLOBALS['__bcc_wl']['verified']);
    }

    #[DataProvider('routes')]
    public function testFiveTriesThenTheRightSignatureIsTheSameRefusal(string $route): void
    {
        self::linked($route);
        $code = self::code();
        for ($i = 1; $i <= AuthSupport::WALLET_LOGIN_CHALLENGE_MAX_FAILURES; $i++) {
            self::assertSame([401, 'bcc_signature_invalid', 'Signature verification failed.'], self::send($route, ['nonce' => $code, 'signature' => 'bad' . $i]));
        }

        $GLOBALS['__bcc_ph']['throttle_hits'] = []; // a minute later: sign-up has a limit of its own
        self::assertSame(self::GONE, self::send($route, ['nonce' => $code]));
        self::assertCount(5, $GLOBALS['__bcc_wl']['verified'], 'the right one is not checked any more');
    }

    #[DataProvider('routes')]
    public function testAnotherAddressIsTheSameRefusalAndCountsNothing(string $route): void
    {
        self::linked($route);
        $code = self::code();

        self::assertSame(self::GONE, self::send($route, ['nonce' => $code, 'wallet_address' => self::OTHER]));
        self::assertSame([], $GLOBALS['__bcc_wl']['verified']);
        self::assertSame($route === 'signup' ? 500 : 200, self::send($route, ['nonce' => $code])[0], 'its owner still gets in');
    }

    /** The signature was right, but somebody else used the text up first. */
    #[DataProvider('routes')]
    public function testATextUsedUpByAnotherRequestIsTheSameRefusal(string $route): void
    {
        self::linked($route);
        $code = self::code();
        $GLOBALS['__bcc_wl']['consume_fails'] = true;

        self::assertSame(self::GONE, self::send($route, ['nonce' => $code]));
        self::assertCount(1, $GLOBALS['__bcc_wl']['verified']);
    }

    /** The limits per wallet and in total stay, and only completed sign-ins fill them. */
    public function testTheLimitsOfSignInStay(): void
    {
        self::linked();
        $bucket = 'wallet_login:' . substr(hash('sha256', self::ADDR), 0, 32);

        self::send('login', ['nonce' => self::code(), 'signature' => 'bad']);
        self::assertSame(0, $GLOBALS['__bcc_ph']['throttle_hits'][$bucket] ?? 0);
        for ($i = 0; $i < AuthSupport::WALLET_LOGIN_RATE_LIMIT; $i++) {
            self::assertSame(200, self::send('login', ['nonce' => self::code()])[0]);
        }
        self::assertSame(429, self::send('login', ['nonce' => self::code()])[0]);
    }

    #[DataProvider('routes')]
    public function testNoLogLineHoldsTheAddressOrTheCode(string $route): void
    {
        $code = self::code();
        self::send($route, ['nonce' => $code, 'signature' => 'bad']);
        self::send($route, ['nonce' => 'unknown']);

        $logs = (string) json_encode([$GLOBALS['__bcc_ph']['log_warnings'] ?? [], $GLOBALS['__bcc_ph']['log_info'] ?? [], $GLOBALS['__bcc_ph']['log_errors'] ?? []]);
        self::assertStringContainsString('own text', $logs, 'the refusal is logged');
        self::assertStringNotContainsString(self::ADDR, $logs);
        self::assertStringNotContainsString($code, $logs);
    }

    // ── without the field: a website that doesn't send it yet ───────────

    #[DataProvider('routes')]
    public function testWithoutTheFieldTheSharedTextWorksAndIsCounted(string $route): void
    {
        self::linked($route);
        $ownCode = self::code();

        self::assertSame($route === 'signup' ? 500 : 200, self::send($route, ['signature' => 'good-shared'])[0]);

        self::assertSame([self::ADDR . '#7'], $GLOBALS['__bcc_wl']['consumed']);
        self::assertSame([], $GLOBALS['__bcc_wl']['own_calls'], 'an own text is not touched');
        self::assertArrayHasKey($ownCode, $GLOBALS['__bcc_wl']['own']);
        self::assertSame([['[bcc-trust] wallet sign-in text without a code', ['route' => $route]]], $GLOBALS['__bcc_ph']['log_info']);
    }
}
