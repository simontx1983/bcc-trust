<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\FeedEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /feed/hot and GET /feed/tag each answer 60 requests per 60 s, as the
 * contract says: per member when signed in, per network when signed out.
 * Which of the two is Throttle's own choice, so the routes must not pass a
 * key of their own.
 *
 * The real handlers run. A request that passes the limit stops at the
 * handler's own 400 (no tag; authored_only with a cursor), so no query runs
 * here.
 *
 * Subprocess-only; read() loads tests/Stubs/cards-search-throttle-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedEndpoint::class)]
final class OpenFeedRequestLimitTest extends TestCase
{
    /** @return iterable<string, array{string, string, int}> */
    public static function readers(): iterable
    {
        yield 'hot, signed out' => ['hot', 'feed_hot', 0];
        yield 'hot, signed in'  => ['hot', 'feed_hot', 7];
        yield 'tag, signed out' => ['tagFeed', 'feed_tag', 0];
        yield 'tag, signed in'  => ['tagFeed', 'feed_tag', 7];
    }

    #[DataProvider('readers')]
    public function testOverTheLimitIs429BeforeAnyWork(string $method, string $bucket, int $userId): void
    {
        $res = $this->read($method, $userId, true);

        self::assertSame(429, $res->get_status());
        self::assertSame('bcc_rate_limited', $res->get_data()['error']['code'] ?? null);
        self::assertSame([[$bucket, 60, 60, null]], $GLOBALS['__bcc_cst']['throttle_calls']);
        self::assertSame('no-store', $res->get_headers()['Cache-Control'] ?? null, 'a refusal is never shared');
    }

    #[DataProvider('readers')]
    public function testWithinTheLimitTheRequestGoesOn(string $method, string $bucket, int $userId): void
    {
        $res = $this->read($method, $userId, false);

        self::assertSame(400, $res->get_status(), 'past the limit, the handler refuses the incomplete request');
        self::assertCount(1, $GLOBALS['__bcc_cst']['throttle_calls'], 'counted once');
    }

    private function read(string $method, int $userId, bool $throttled): \WP_REST_Response
    {
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        $GLOBALS['__bcc_cst'] = [
            'user_id'        => $userId,
            'throttle_allow' => !$throttled,
            'throttle_calls' => [],
        ];

        $request = new \WP_REST_Request($method === 'hot' ? ['authored_only' => true, 'cursor' => 'abc'] : []);

        return (new FeedEndpoint())->{$method}($request);
    }
}
