<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\SendOnce;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** One press of "send" stores one text, however often the request arrives. */
#[CoversClass(SendOnce::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SendOnceTest extends TestCase
{
    private const PRESS   = '0123456789abcdef0123456789abcdef';
    private const PRESS_2 = 'fedcba9876543210fedcba9876543210';

    /** @var list<string> the text of every send that reached the route */
    private array $stored = [];
    /** @var list<mixed> what the route answers, in order; empty: a normal success */
    private array $answers = [];
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/send-once-stubs.php';
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->tmp);
    }

    /**
     * One request, as WordPress dispatches it.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $files
     */
    private function send(array $params = [], array $files = [], string $path = '/bcc/v1/posts', string $route = '/bcc/v1/posts', string $method = 'POST'): mixed
    {
        $around = \SendOnceWorld::$missed; // a request inside another one's wait doesn't change what that one knows
        \SendOnceWorld::$missed = [];
        $request  = new \WP_REST_Request($method, $path, $params + ['content' => 'Hello', 'send_id' => self::PRESS], $files);
        $callback = function (\WP_REST_Request $request): mixed {
            $this->stored[] = (string) $request->get_param('content');
            if ($this->answers !== []) {
                $answer = array_shift($this->answers);
                return $answer instanceof \Throwable ? throw $answer : $answer;
            }
            return new \WP_REST_Response(['data' => ['id' => count($this->stored)]], 201, ['Cache-Control' => 'no-store']);
        };

        try {
            return SendOnce::filter(null, $request, $route, ['callback' => $callback]) ?? $callback($request);
        } finally {
            \SendOnceWorld::$missed = $around;
        }
    }

    private static function assertAnswer(int $id, mixed $response): void
    {
        self::assertInstanceOf(\WP_REST_Response::class, $response);
        self::assertSame([['data' => ['id' => $id]], 201, ['Cache-Control' => 'no-store']], [$response->get_data(), $response->get_status(), $response->get_headers()]);
    }

    public function testARepeatGetsTheFirstAnswerAndStoresNothing(): void
    {
        self::assertAnswer(1, $this->send());
        self::assertAnswer(1, $this->send());
        self::assertSame(['Hello'], $this->stored);
        self::assertSame([], AdvisoryLock::$held);
    }

    /** The repeat arrives while the first still runs, waits, and then looks. */
    public function testARepeatThatWaitedGetsTheFirstAnswer(): void
    {
        $first = null;
        AdvisoryLock::$whileWaiting = function () use (&$first): void { $first = $this->send(); };

        self::assertAnswer(1, $this->send());
        self::assertAnswer(1, $first);
        self::assertSame(['Hello'], $this->stored);
    }

    public function testStillBusyStoresNothingAndTheNextTryGetsTheAnswer(): void
    {
        self::assertAnswer(1, $this->send());
        AdvisoryLock::$free = false;

        $busy = $this->send();
        self::assertInstanceOf(\WP_REST_Response::class, $busy);
        self::assertSame(503, $busy->get_status());
        self::assertSame('bcc_unavailable', $busy->get_data()['error']['code']);

        AdvisoryLock::$free = true;
        self::assertAnswer(1, $this->send());
        self::assertSame(['Hello'], $this->stored);
    }

    public function testItWaitsFiveSecondsForALockWhoseNameTheDatabaseAccepts(): void
    {
        $this->send();
        self::assertSame(5, AdvisoryLock::$asked[0][1]);
        self::assertLessThanOrEqual(64, strlen(AdvisoryLock::$asked[0][0]));
    }

    /** The limit is for a flood: after a normal send its repeats get the first answer. */
    public function testRepeatsAfterANormalSendAreNotRefusedByTheLimit(): void
    {
        for ($request = 1; $request <= 30; $request++) {
            self::assertAnswer(1, $this->send());
        }
        self::assertSame(['Hello'], $this->stored);
        self::assertSame(429, $this->send()->get_status(), 'the 31st in one minute');
    }

    public function testTooManyMarkedRequestsAreRefusedBeforeTheyWait(): void
    {
        self::assertAnswer(1, $this->send());
        Throttle::$allows = false;

        $refused = $this->send();
        self::assertInstanceOf(\WP_REST_Response::class, $refused);
        self::assertSame([429, 'bcc_rate_limited'], [$refused->get_status(), $refused->get_data()['error']['code']]);
        self::assertSame(['Hello'], $this->stored);
        self::assertCount(1, AdvisoryLock::$asked, 'no lock was asked for');
        self::assertSame(['send_once:7', 30, 60, 0], Throttle::$asked[0], 'per member, 30 in a minute, before the lock');

        Throttle::$allows = true;
        self::assertAnswer(1, $this->send());
    }

    /** @return iterable<string, array{int}> */
    public static function refusals(): iterable
    {
        foreach ([400, 401, 403, 409, 429, 500, 503] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('refusals')]
    public function testARefusalIsNotKeptSoTheNextTryRuns(int $status): void
    {
        $this->answers = [ApiResponse::error('bcc_unavailable', 'No.', $status)];

        $refused = $this->send();
        self::assertInstanceOf(\WP_REST_Response::class, $refused);
        self::assertSame($status, $refused->get_status());
        self::assertAnswer(2, $this->send());
        self::assertAnswer(2, $this->send());
        self::assertCount(2, $this->stored);
    }

    public function testAWordPressErrorIsPassedOnAndNotKept(): void
    {
        $this->answers = [new \WP_Error()];
        self::assertInstanceOf(\WP_Error::class, $this->send());
        self::assertAnswer(2, $this->send());
    }

    public function testACrashInTheRouteFreesTheLock(): void
    {
        $this->answers = [new \RuntimeException('boom')];
        try {
            $this->send();
            self::fail('the exception goes on');
        } catch (\RuntimeException) {
        }
        self::assertSame([], AdvisoryLock::$held);
        self::assertAnswer(2, $this->send());
    }

    /** WordPress runs the route itself when the filter answers null. */
    public function testARouteThatAnswersNothingStillRunsOnce(): void
    {
        $this->answers = [null];
        self::assertInstanceOf(\WP_REST_Response::class, $this->send());
        self::assertCount(1, $this->stored);
    }

    public function testTheSameTextInTwoPressesIsStoredTwice(): void
    {
        self::assertAnswer(1, $this->send());
        self::assertAnswer(2, $this->send(['send_id' => self::PRESS_2]));
        self::assertCount(2, array_unique(array_column(AdvisoryLock::$asked, 0)), 'two locks, so neither waits for the other');
    }

    public function testNobodyGetsAnotherMembersAnswer(): void
    {
        self::assertAnswer(1, $this->send());
        \SendOnceWorld::$user = 8;
        self::assertAnswer(2, $this->send());
    }

    public function testAnotherTextOrAnotherAddressIsAnotherSend(): void
    {
        $route = '/bcc/v1/posts/(?P<feed_id>[a-z0-9_]+)/comments';
        self::assertAnswer(1, $this->send());
        self::assertAnswer(2, $this->send(['content' => 'Hello again']));
        self::assertAnswer(3, $this->send([], [], '/bcc/v1/posts/feed_1/comments', $route));
        self::assertAnswer(4, $this->send([], [], '/bcc/v1/posts/feed_2/comments', $route));
        self::assertAnswer(3, $this->send([], [], '/BCC/v1/posts/feed_1/comments', $route), 'WordPress ignores capitals in an address');
    }

    public function testTheOrderOfTheFieldsDoesNotMatter(): void
    {
        self::assertAnswer(1, $this->send(['a' => '1', 'b' => '2']));
        self::assertAnswer(1, $this->send(['b' => '2', 'a' => '1']));
    }

    /** @return array<string, mixed> one upload, under a new temporary name each time */
    private function photo(string $bytes): array
    {
        $this->tmp[] = $path = (string) tempnam(sys_get_temp_dir(), 'once');
        file_put_contents($path, $bytes);
        return ['photo' => ['name' => 'a.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => 0, 'size' => strlen($bytes)]];
    }

    public function testTheSamePhotoAgainIsARepeat(): void
    {
        $at = ['/bcc/v1/posts/photo', '/bcc/v1/posts/photo'];
        self::assertAnswer(1, $this->send([], $this->photo(self::png("\xff\x00\x00")), ...$at));
        self::assertAnswer(1, $this->send([], $this->photo(self::png("\xff\x00\x00")), ...$at));
    }

    /** Same name, type, size and caption, and the same press: only the bytes tell them apart. */
    public function testTwoPhotosThatDifferOnlyInTheirBytesAreTwoPosts(): void
    {
        $at    = ['/bcc/v1/posts/photo', '/bcc/v1/posts/photo'];
        $red   = $this->photo(self::png("\xff\x00\x00"));
        $green = $this->photo(self::png("\x00\xff\x00"));
        foreach (['name', 'type', 'size'] as $same) {
            self::assertSame($red['photo'][$same], $green['photo'][$same]);
        }

        self::assertAnswer(1, $this->send([], $red, ...$at));
        self::assertAnswer(2, $this->send([], $green, ...$at));
        self::assertCount(2, $this->stored);
    }

    /** A real picture of one pixel in this colour. */
    private static function png(string $rgb): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', 1, 1, 8, 2, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress("\0" . $rgb, 0)) . $chunk('IEND', '');
    }

    /** @return iterable<string, array{mixed}> */
    public static function badMarks(): iterable
    {
        yield 'none'       => [null];
        yield 'empty'      => [''];
        yield 'too short'  => [substr(self::PRESS, 1)];
        yield 'too long'   => [self::PRESS . '0'];
        yield 'capitals'   => [strtoupper(self::PRESS)];
        yield 'a new line' => [self::PRESS . "\n"];
        yield 'a list'     => [[self::PRESS]];
        yield 'a number'   => [12];
    }

    #[DataProvider('badMarks')]
    public function testAMarkOfAnotherFormCountsAsNone(mixed $mark): void
    {
        self::assertAnswer(1, $this->send(['send_id' => $mark]));
        self::assertAnswer(2, $this->send(['send_id' => $mark]));
        self::assertSame([], AdvisoryLock::$asked);
        self::assertSame([], Throttle::$asked);
    }

    public function testEverythingElseIsLeftAlone(): void
    {
        $request = new \WP_REST_Request('POST', '/bcc/v1/posts', ['send_id' => self::PRESS]);
        $handler = ['callback' => static fn (): never => self::fail('the route is not run here')];
        $filter  = static fn (mixed ...$with): mixed => SendOnce::filter(...($with + [null, $request, '/bcc/v1/posts', $handler]));

        self::assertSame('earlier', $filter('earlier'), 'an earlier answer stands');
        self::assertNull($filter(null, new \WP_REST_Request('GET', '/bcc/v1/posts', ['send_id' => self::PRESS])));
        self::assertNull($filter(null, $request, '/bcc/v1/me/blocks'), 'a route that is not on the list');
        self::assertNull($filter(null, $request, '/bcc/v1/posts', []));
        \SendOnceWorld::$user = 0;
        self::assertNull($filter(), 'signed out: the route refuses');
        \SendOnceWorld::$user = 7;
        \SendOnceWorld::$sharedCache = false;
        self::assertNull($filter(), 'no shared cache: the text is still sent');
        self::assertSame([], AdvisoryLock::$asked);
    }

    public function testAnAnswerIsKeptForTenMinutes(): void
    {
        self::assertAnswer(1, $this->send());
        \SendOnceWorld::$now += 599;
        self::assertAnswer(1, $this->send());
        \SendOnceWorld::$now += 1;
        self::assertAnswer(2, $this->send());
    }

    /** After sign-in and the gate for suspended members, before the route's own code. */
    public function testItRunsWhereWordPressDispatches(): void
    {
        SendOnce::register();
        self::assertSame([['rest_dispatch_request', [SendOnce::class, 'filter'], 10, 4]], \SendOnceWorld::$filters);
        self::assertStringContainsString('\BCC\Trust\Core\Support\SendOnce::register();', (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php'));
    }

    /** A route that changes its pattern has to change it in the list too. */
    public function testEveryRouteOnTheListExists(): void
    {
        require_once __DIR__ . '/../Stubs/route-registration-stubs.php';
        $GLOBALS['__bcc_routes'] = [];
        \BCC\Trust\Core\REST\PostsEndpoint::register();
        \BCC\Trust\Core\REST\CommentsEndpoint::register();
        \BCC\Trust\Core\REST\MessagesEndpoint::register();
        \BCC\Trust\Core\REST\RepostEndpoint::register();
        \BCC\Trust\Core\REST\AnnouncementWriteEndpoint::register();
        \BCC\Trust\Core\REST\AnnouncementCommentsEndpoint::register();

        $post = [];
        foreach ($GLOBALS['__bcc_routes'] as $entry) {
            $handlers = isset($entry['args']['callback']) ? [$entry['args']] : $entry['args'];
            foreach ($handlers as $handler) {
                if (is_array($handler) && ($handler['methods'] ?? '') === 'POST') {
                    $post[] = '/' . $entry['namespace'] . $entry['route'];
                }
            }
        }
        self::assertCount(9, SendOnce::ROUTES);
        self::assertSame([], array_values(array_diff(SendOnce::ROUTES, $post)));
    }
}
