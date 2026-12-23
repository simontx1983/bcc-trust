<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PeepSoHashtagRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\HashtagsEndpoint;
use BCC\Trust\Core\REST\TrendingTestCache;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /hashtags/trending: one request counts at a time, the others get the
 * last ranking or a 503, and neither a 503 nor an empty list is cached.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TrendingCountsOneAtATimeTest extends TestCase
{
    private const LOCK = 'bcc_trust:hashtags:trending_count';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/hashtags-left-out-stubs.php';
        PeepSoHashtagRepository::$found = [(object) ['ht_name' => 'found', 'ht_count' => 3]];
    }

    private static function ask(): \WP_REST_Response
    {
        return (new HashtagsEndpoint())->trending(new \WP_REST_Request());
    }

    /** @return list<string> */
    private static function tags(\WP_REST_Response $response): array
    {
        self::assertSame(200, $response->get_status());

        return array_column($response->get_data()['data']['items'], 'tag');
    }

    private static function assertUnavailable(\WP_REST_Response $response): void
    {
        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control']);
    }

    public function testASecondRequestDoesNotCountWhileTheFirstDoes(): void
    {
        $second = null;
        PeepSoHashtagRepository::$whileCounting = static function () use (&$second): void {
            self::assertSame([self::LOCK => 30], TrendingTestCache::$locks);
            Plugin::$fresh = [];
            $second = self::ask();
            self::assertSame([], Plugin::$fresh, 'the second reads no list');
            self::assertArrayHasKey(self::LOCK, TrendingTestCache::$locks, 'and leaves the lock to the first');
        };

        self::assertSame(['found'], self::tags(self::ask()));

        self::assertInstanceOf(\WP_REST_Response::class, $second);
        self::assertUnavailable($second);
        self::assertSame(1, PeepSoHashtagRepository::$counts);
        self::assertSame([], TrendingTestCache::$locks, 'released');
    }

    public function testTheSecondGetsTheLastRankingWhenThatMayBeShown(): void
    {
        TrendingTestCache::$locks = [self::LOCK => 30];
        PeepSoHashtagRepository::$last = [(object) ['ht_name' => 'last', 'ht_count' => 2]];

        self::assertSame(['last'], self::tags(self::ask()));
    }

    public function testTheNextRequestCountsAgain(): void
    {
        self::ask();
        self::ask();

        self::assertSame(2, PeepSoHashtagRepository::$counts);
    }

    public function testTheLockIsReleasedWhenTheCountThrows(): void
    {
        PeepSoHashtagRepository::$whileCounting = static fn () => throw new \RuntimeException('count');

        try {
            self::ask();
            self::fail('the throw is passed on');
        } catch (\RuntimeException) {
            self::assertSame([], TrendingTestCache::$locks);
        }
    }

    /** A cache that takes nothing is not another request counting. */
    public function testACacheThatRefusesTheLockDoesNotStopTheCount(): void
    {
        TrendingTestCache::$cacheDown = true;

        self::assertSame(['found'], self::tags(self::ask()));
    }

    public function testAStoredRankingNeedsNoLock(): void
    {
        TrendingTestCache::$locks = [self::LOCK => 30];
        PeepSoHashtagRepository::$stored = [(object) ['ht_name' => 'stored', 'ht_count' => 2]];

        $response = self::ask();

        self::assertSame(['stored'], self::tags($response));
        self::assertSame('public, max-age=300', $response->get_headers()['Cache-Control']);
    }

    public function testAnUnreadableListWithNoRankingIsUnavailableNotEmpty(): void
    {
        Plugin::$hidden = null;

        self::assertUnavailable(self::ask());
        self::assertSame([], TrendingTestCache::$locks, 'released');
    }

    public function testNoTagAtAllIsAnEmptyListThatNobodyCaches(): void
    {
        PeepSoHashtagRepository::$found = [];

        $response = self::ask();

        self::assertSame([], self::tags($response));
        self::assertSame('no-store', $response->get_headers()['Cache-Control']);
    }
}
