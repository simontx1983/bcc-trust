<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\NoMoreMessagesRepository;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\REST\NoMoreMessagesEndpoint;
use BCC\Trust\Core\Services\NoMoreMessagesService;
use BCC\Trust\Core\Support\SiteRequestSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Who may save (our website, signed) and who may read the list (the key),
 * and that a signature for one door opens no other.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NoMoreMessagesEndpointTest extends TestCase
{
    private const SECRET   = 'test-bridge-secret-abc123';
    /** Exactly as long as a key must be. */
    private const LIST_KEY = 'made-up-list-key-for-tests-00001';
    private const CODE     = '0123456789ab';

    /** @var NoMoreMessagesRepository&object{codes: list<string>, fails: bool} */
    private NoMoreMessagesRepository $repository;
    private NoMoreMessagesEndpoint $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/no-more-messages-stubs.php';
        $GLOBALS['__bcc_nmm'] = ['log' => [], 'asked' => [], 'refuse' => [], 'transients' => []];

        $this->repository = new class extends NoMoreMessagesRepository {
            /** @var list<string> */
            public array $codes = [];
            public bool $fails = false;

            public function has(string $code): bool
            {
                return in_array($code, $this->codes, true);
            }

            public function highestId(): int
            {
                return count($this->codes);
            }

            public function add(string $code, string $utcTime): bool
            {
                if (!$this->fails) {
                    $this->codes[] = $code;
                }
                return !$this->fails;
            }

            public function after(int $afterId, int $limit): array
            {
                if ($this->fails) {
                    throw new \RuntimeException('the read did not run');
                }
                $rows = [];
                foreach ($this->codes as $i => $code) {
                    if ($i + 1 > $afterId) {
                        $rows[] = ['id' => $i + 1, 'code' => $code, 'created_at' => '2026-12-24 10:00:00'];
                    }
                }
                return $rows;
            }
        };
        $this->endpoint = new NoMoreMessagesEndpoint(new NoMoreMessagesService($this->repository));
    }

    private static function sign(string $timestamp, string $body, string $purpose = SiteRequestSignature::NO_MORE_MESSAGES): string
    {
        return hash_hmac('sha256', $timestamp . "\n" . $body, hash_hmac('sha256', $purpose, self::SECRET));
    }

    private static function signed(string $body, int $age = 0): WP_REST_Request
    {
        $timestamp = (string) (time() - $age);
        $request   = new WP_REST_Request();
        $request->set_body($body);
        $request->set_header('X-Bcc-Site-Timestamp', $timestamp);
        $request->set_header('X-Bcc-Site-Signature', self::sign($timestamp, $body));
        return $request;
    }

    private static function secretIsSet(): void
    {
        define('BCC_OAUTH_BRIDGE_SECRET', self::SECRET);
    }

    private static function errorCode(WP_REST_Response $response): string
    {
        return (string) ($response->get_data()['error']['code'] ?? '');
    }

    // ── Saving ───────────────────────────────────────────────────────────

    public function testASignedRequestSavesTheCode(): void
    {
        self::secretIsSet();

        $response = $this->endpoint->save(self::signed('{"code":"0123456789ab","network":""}'));

        self::assertSame(200, $response->get_status());
        self::assertSame(['saved' => true], $response->get_data()['data']);
        self::assertSame([self::CODE], $this->repository->codes);
        self::assertSame('no-store, private', $response->get_headers()['Cache-Control']);
    }

    /** @return iterable<string, array{0: int, 1?: array<string, string>, 2?: string}> */
    public static function forgeries(): iterable
    {
        yield 'no signature'      => [0, ['X-Bcc-Site-Signature' => '']];
        yield 'another signature' => [0, ['X-Bcc-Site-Signature' => str_repeat('a', 64)]];
        yield 'no time'           => [0, ['X-Bcc-Site-Timestamp' => '']];
        yield 'another time'      => [0, ['X-Bcc-Site-Timestamp' => (string) (time() - 60)]];
        yield 'too old'           => [302];
        yield 'from the future'   => [-330];
        yield 'another body'      => [0, [], '{"code":"ba9876543210","network":""}'];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('forgeries')]
    public function testAnythingElseIsRefusedAndSavesNothing(int $age, array $headers = [], ?string $body = null): void
    {
        self::secretIsSet();
        $request = self::signed('{"code":"0123456789ab","network":""}', $age);
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }
        if ($body !== null) {
            $request->set_body($body);
        }

        $this->assertRefused($request);
    }

    public function testASignatureForAnotherPurposeIsRefused(): void
    {
        self::secretIsSet();
        $body    = '{"code":"0123456789ab","network":""}';
        $request = self::signed($body);
        $request->set_header('X-Bcc-Site-Signature', self::sign((string) $request->get_header('X-Bcc-Site-Timestamp'), $body, 'bcc:something-else:v1'));

        $this->assertRefused($request);
    }

    private function assertRefused(WP_REST_Request $request): void
    {
        self::assertSame(401, $this->endpoint->save($request)->get_status());
        self::assertSame([], $this->repository->codes);
        self::assertSame([], $GLOBALS['__bcc_nmm']['asked'], 'the signature is checked before everything else');
    }

    public function testASignatureOfTheSignInBridgeIsRefusedHere(): void
    {
        self::secretIsSet();
        $body    = '{"code":"0123456789ab","network":""}';
        $time    = (string) time();
        // Both forms: the bridge's own text, and this door's text signed with the secret itself.
        foreach ([$time . "\nnonce\n" . $body, $time . "\n" . $body] as $text) {
            $request = self::signed($body);
            $request->set_header('X-Bcc-Site-Timestamp', $time);
            $request->set_header('X-Bcc-Site-Signature', hash_hmac('sha256', $text, self::SECRET));

            self::assertSame(401, $this->endpoint->save($request)->get_status());
        }
        self::assertSame([], $this->repository->codes);
    }

    public function testASignatureOfThisDoorIsRefusedAtTheSignInBridge(): void
    {
        require_once __DIR__ . '/../Stubs/oauth-bridge-stubs.php';
        $GLOBALS['__bcc_oauth_transients'] = [];
        $gate = new ReflectionMethod(OAuthController::class, 'oauthBridgeGate');
        $body = '{"provider":"google","provider_id":"g-1","email":"a@b.co"}';
        $time = (string) time();
        $ask  = static function (string $signature) use ($gate, $body, $time): mixed {
            $request = new WP_REST_Request();
            $request->set_body($body);
            $request->set_header('x-bcc-oauth-timestamp', $time);
            $request->set_header('x-bcc-oauth-nonce', 'nonce-1');
            $request->set_header('x-bcc-oauth-signature', $signature);
            return $gate->invoke(new OAuthController(), $request);
        };

        self::assertInstanceOf(WP_REST_Response::class, $ask(self::sign($time, $body)));
        self::assertInstanceOf(WP_REST_Response::class, $ask(self::sign($time, "nonce-1\n" . $body)));
        // The control: the bridge's own signature does open the bridge.
        self::assertNull($ask(hash_hmac('sha256', $time . "\nnonce-1\n" . $body, self::SECRET)));
    }

    public function testTheTimeWindowIsTheBridgesOwn(): void
    {
        self::assertSame(
            (new ReflectionClassConstant(OAuthController::class, 'OAUTH_BRIDGE_MAX_SKEW_SECONDS'))->getValue(),
            SiteRequestSignature::MAX_SKEW_SECONDS
        );
    }

    public function testWithoutTheSecretNoSignatureIsValid(): void
    {
        $body    = (string) json_encode(['code' => self::CODE, 'network' => '']);
        $time    = (string) time();
        $request = new WP_REST_Request();
        $request->set_body($body);
        $request->set_header('X-Bcc-Site-Timestamp', $time);
        $request->set_header('X-Bcc-Site-Signature', hash_hmac(
            'sha256',
            $time . "\n" . $body,
            hash_hmac('sha256', SiteRequestSignature::NO_MORE_MESSAGES, '')
        ));

        self::assertFalse(SiteRequestSignature::isValid(SiteRequestSignature::NO_MORE_MESSAGES, $request));
    }

    public function testWithoutTheSecretNothingIsSavedAndTheLogNamesTheConstant(): void
    {
        $response = $this->endpoint->save(self::signed('{"code":"0123456789ab","network":""}'));

        self::assertSame(503, $response->get_status());
        self::assertSame([], $this->repository->codes);
        self::assertCount(1, $GLOBALS['__bcc_nmm']['log']);
        self::assertStringContainsString('BCC_OAUTH_BRIDGE_SECRET', $GLOBALS['__bcc_nmm']['log'][0][1]);
    }

    /** @return iterable<string, array{string}> */
    public static function badBodies(): iterable
    {
        yield 'no code'      => ['{"network":""}'];
        yield 'a wrong code' => ['{"code":"0123456789AB"}'];
        yield 'a list'       => ['{"code":["0123456789ab"]}'];
        yield 'no JSON'      => ['code=0123456789ab'];
        yield 'nothing'      => [''];
    }

    #[DataProvider('badBodies')]
    public function testAWrongCodeSavesNothing(string $body): void
    {
        self::secretIsSet();

        $response = $this->endpoint->save(self::signed($body));

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', self::errorCode($response));
        self::assertSame([], $this->repository->codes);
    }

    public function testTheNetworkReachesTheLimitOnlyInItsExactForm(): void
    {
        self::secretIsSet();
        $network = str_repeat('0f', 32);

        $this->endpoint->save(self::signed('{"code":"0123456789ab","network":"' . $network . '"}'));
        $this->endpoint->save(self::signed('{"code":"ba9876543210","network":"203.0.113.7"}'));

        $buckets = array_column($GLOBALS['__bcc_nmm']['asked'], 0);
        self::assertSame('no_more_messages_network_' . $network, $buckets[0]);
        self::assertSame('no_more_messages_network_unknown', $buckets[2]);
    }

    public function testALimitAndAFailureAreNeverSaved(): void
    {
        self::secretIsSet();
        $request = self::signed('{"code":"0123456789ab","network":""}');

        $this->repository->fails = true;
        self::assertSame(503, $this->endpoint->save($request)->get_status());

        $GLOBALS['__bcc_nmm']['refuse'] = ['no_more_messages_everybody'];
        $response = $this->endpoint->save($request);
        self::assertSame(429, $response->get_status());
        self::assertSame('bcc_rate_limited', self::errorCode($response));
    }

    // ── The list ─────────────────────────────────────────────────────────

    private static function listRequest(?string $key, mixed $after = null): WP_REST_Request
    {
        $request = new WP_REST_Request();
        if ($key !== null) {
            $request->set_header('X-Bcc-List-Key', $key);
        }
        if ($after !== null) {
            $request->set_param('after', $after);
        }
        return $request;
    }

    /**
     * The body as it leaves the server. The callback closes every output
     * buffer before it prints, PHPUnit's included, so it is not run here;
     * its body is read from it.
     */
    private static function printed(): string
    {
        return (string) (new \ReflectionFunction($GLOBALS['__bcc_nmm']['serve']))->getStaticVariables()['body'];
    }

    public function testTheRightKeyGetsExactlyTheList(): void
    {
        define('BCC_NO_MORE_MESSAGES_LIST_KEY', self::LIST_KEY);
        $this->repository->codes = [self::CODE, 'ba9876543210'];

        $response = $this->endpoint->list(self::listRequest(self::LIST_KEY));

        self::assertSame(200, $response->get_status());
        self::assertSame('no-store, private', $response->get_headers()['Cache-Control']);
        self::assertSame(
            '{"items":[{"code":"0123456789ab","at":"2026-12-24T10:00:00Z"},{"code":"ba9876543210","at":"2026-12-24T10:00:00Z"}],"next":""}',
            self::printed()
        );

        $this->endpoint->list(self::listRequest(self::LIST_KEY, '1'));
        self::assertSame('{"items":[{"code":"ba9876543210","at":"2026-12-24T10:00:00Z"}],"next":""}', self::printed());
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function wrongKeys(): iterable
    {
        yield 'no key sent'                     => [self::LIST_KEY, null];
        yield 'an empty key sent'               => [self::LIST_KEY, ''];
        yield 'a wrong key sent'                => [self::LIST_KEY, 'made-up-list-key-for-tests-00002'];
        yield 'none on the server'              => [null, self::LIST_KEY];
        yield 'an empty one on the server'      => ['', ''];
        yield 'a short one on the server'       => ['short', 'short'];
        yield '31 characters on the server'     => [str_repeat('k', 31), str_repeat('k', 31)];
    }

    #[DataProvider('wrongKeys')]
    public function testEveryOtherKeyGetsTheSameEmpty401(?string $onServer, ?string $sent): void
    {
        if ($onServer !== null) {
            define('BCC_NO_MORE_MESSAGES_LIST_KEY', $onServer);
        }
        $this->repository->codes = [self::CODE];

        // A wrong place in the list doesn't change the answer either.
        $response = $this->endpoint->list(self::listRequest($sent, 'x'));

        self::assertSame(401, $response->get_status());
        self::assertSame('no-store, private', $response->get_headers()['Cache-Control']);
        self::assertNull($response->get_data());
        self::assertSame('', self::printed());
        self::assertSame([], $GLOBALS['__bcc_nmm']['log']);
    }

    public function testTheKeyInTheAddressOpensNothing(): void
    {
        define('BCC_NO_MORE_MESSAGES_LIST_KEY', self::LIST_KEY);
        $request = self::listRequest(null);
        foreach (['key', 'x-bcc-list-key', 'X-Bcc-List-Key'] as $name) {
            $request->set_param($name, self::LIST_KEY);
        }

        self::assertSame(401, $this->endpoint->list($request)->get_status());
    }

    public function testAWrongPlaceInTheListIsRefused(): void
    {
        define('BCC_NO_MORE_MESSAGES_LIST_KEY', self::LIST_KEY);

        foreach (['x', '-1', '1.5', ['1'], str_repeat('9', 19)] as $after) {
            self::assertSame(400, $this->endpoint->list(self::listRequest(self::LIST_KEY, $after))->get_status());
        }
    }

    public function testAListThatCannotBeReadIsNoEmptyList(): void
    {
        define('BCC_NO_MORE_MESSAGES_LIST_KEY', self::LIST_KEY);
        $this->repository->fails = true;

        $response = $this->endpoint->list(self::listRequest(self::LIST_KEY));

        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', self::errorCode($response));
    }
}
