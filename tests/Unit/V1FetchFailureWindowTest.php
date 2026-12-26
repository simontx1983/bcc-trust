<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\V1FetchFailureTracker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The failure rate is one hour's, on an object cache whose incr drops a key's lifetime. */
#[CoversClass(V1FetchFailureTracker::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class V1FetchFailureWindowTest extends TestCase
{
    /** The start of an hour. */
    private const START = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/litespeed-object-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/onchain-clock-and-options-stubs.php';
        \LiteSpeedLikeCache::reset(self::START);
    }

    private static function fetch(int $chain, bool $works): void
    {
        \LiteSpeedLikeCache::newRequest();
        V1FetchFailureTracker::recordAttempt($chain);
        if (!$works) {
            V1FetchFailureTracker::recordFailure($chain, 'no answer');
        }
    }

    /** @return array{attempts: int, failures: int} */
    private static function stats(int $chain): array
    {
        \LiteSpeedLikeCache::newRequest();

        return V1FetchFailureTracker::getStats($chain);
    }

    public function testRequestsOfOneHourAddUpPerChain(): void
    {
        self::fetch(1, false);
        \LiteSpeedLikeCache::$now += 3599;
        self::fetch(1, true);
        self::fetch(1, false);
        self::fetch(2, true);

        self::assertSame(['attempts' => 3, 'failures' => 2], self::stats(1));
        self::assertSame(['attempts' => 1, 'failures' => 0], self::stats(2));
    }

    public function testTheNextHourStartsAtZeroAndKeepsTheLastError(): void
    {
        self::fetch(1, false);
        self::fetch(1, false);
        \LiteSpeedLikeCache::$now += 3600;

        self::assertSame(['attempts' => 0, 'failures' => 0], self::stats(1));
        self::fetch(1, true);
        self::assertSame(['attempts' => 1, 'failures' => 0], self::stats(1));
        self::assertSame(['error' => 'no answer', 'at' => self::START], V1FetchFailureTracker::getLastErrors()['1']);
    }
}
