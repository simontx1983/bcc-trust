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
 * GET /feed/tag answers 60 requests per 60 s, as the contract says: per
 * member when signed in, per network when signed out. Which of the two is
 * Throttle's own choice, so the route must not pass a key of its own.
 *
 * The real handler runs. A request that passes the limit stops at the
 * handler's "a tag is required" (400), so no query runs here.
 *
 * Subprocess-only; setUp() loads tests/Stubs/suspension-gate-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedEndpoint::class)]
final class TagFeedRequestLimitTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function readers(): iterable
    {
        yield 'signed out' => [0];
        yield 'signed in'  => [7];
    }

    #[DataProvider('readers')]
    public function testOverTheLimitIs429BeforeAnyWork(int $userId): void
    {
        $res = $this->read($userId, true);

        self::assertSame(429, $res->get_status());
        self::assertSame('bcc_rate_limited', $res->get_data()['error']['code'] ?? null);
        self::assertSame([['feed_tag', 60, 60, null]], $GLOBALS['__bcc_susp_fixture']['throttle_calls']);
    }

    #[DataProvider('readers')]
    public function testWithinTheLimitTheRequestGoesOn(int $userId): void
    {
        $res = $this->read($userId, false);

        self::assertSame(400, $res->get_status(), 'past the limit, the missing tag is refused');
        self::assertCount(1, $GLOBALS['__bcc_susp_fixture']['throttle_calls'], 'counted once');
    }

    private function read(int $userId, bool $throttled): \WP_REST_Response
    {
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'        => $userId,
            'suspended'      => false,
            'user_meta'      => [],
            'bypass_args'    => [],
            'throttled'      => $throttled,
            'throttle_calls' => [],
        ];

        return (new FeedEndpoint())->tagFeed(new \WP_REST_Request());
    }
}
