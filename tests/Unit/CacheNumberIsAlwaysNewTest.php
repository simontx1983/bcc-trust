<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\CacheGeneration;
use BCC\Trust\Core\Support\CacheNumberClock;
use LiteSpeedLikeCache as Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * After a change every new reader gets the changed answer, whatever other
 * requests did meanwhile, on an object cache whose incr goes on from the copy
 * a request took earlier.
 */
#[CoversClass(CacheGeneration::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CacheNumberIsAlwaysNewTest extends TestCase
{
    private const GROUP = 'g';
    private const START = 1_800_000_000_000_000;

    /** What the database holds. */
    private int $stored = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/litespeed-object-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/cache-number-clock-stub.php';
        Cache::reset(1_800_000_000);
        CacheNumberClock::$us   = self::START;
        CacheNumberClock::$step = 1;
    }

    /** What a new request answers: from the cache if it can, else from the database. */
    private function read(): int
    {
        Cache::newRequest();
        $key    = 'answer:' . CacheGeneration::get('number', self::GROUP);
        $cached = wp_cache_get($key, self::GROUP);
        if ($cached === false) {
            $cached = $this->stored;
            wp_cache_set($key, $cached, self::GROUP, 300);
        }

        return $cached;
    }

    private function change(): void
    {
        $this->stored++;
        CacheGeneration::bump('number', self::GROUP);
    }

    private function changeInANewRequest(): void
    {
        Cache::newRequest();
        $this->change();
    }

    private function number(): int
    {
        Cache::newRequest();

        return CacheGeneration::get('number', self::GROUP);
    }

    /** A request that has read the number and is still running. */
    private function slowRequest(): int
    {
        $request = Cache::newRequest();
        CacheGeneration::get('number', self::GROUP);

        return $request;
    }

    /** @return array<string, array{int}> */
    public static function changesInBetween(): array
    {
        return ['none' => [0], 'one' => [1], 'three' => [3]];
    }

    #[DataProvider('changesInBetween')]
    public function testAChangeIsSeenWhateverOtherRequestsChangedSinceTheNumberWasRead(int $others): void
    {
        self::assertSame(0, $this->read());
        $slow = $this->slowRequest();
        for ($i = 1; $i <= $others; $i++) {
            $this->changeInANewRequest();
            self::assertSame($i, $this->read());
        }

        Cache::resume($slow);
        $this->change();

        self::assertSame($others + 1, $this->read());
    }

    public function testALongRunThatChangesOftenNeverBringsAnOldAnswerBack(): void
    {
        $this->read();
        $cron = $this->slowRequest();
        for ($i = 0; $i < 20; $i++) {
            $this->changeInANewRequest();
            self::assertSame($this->stored, $this->read());
            Cache::resume($cron);
            $this->change();
            self::assertSame($this->stored, $this->read());
        }
    }

    public function testTheNumberOnlyGrowsAlsoWhenTheEntryIsDropped(): void
    {
        $seen = [$this->number()];
        $slow = $this->slowRequest();
        for ($i = 0; $i < 12; $i++) {
            if ($i % 3 === 0) {
                Cache::evict('number', self::GROUP);
            }
            if ($i % 4 === 0) {
                Cache::resume($slow);
                $this->change();
            } else {
                $this->changeInANewRequest();
            }
            $seen[] = $this->number();
        }

        $sorted = array_values(array_unique($seen));
        sort($sorted);
        self::assertSame($sorted, $seen);
    }

    /** @return array<string, array{int}> */
    public static function clockSteps(): array
    {
        return ['a microsecond apart' => [1], 'in the same microsecond' => [0]];
    }

    /** A second request changes, bumps and is read while the first is between its clock and its store. */
    #[DataProvider('clockSteps')]
    public function testTwoBumpsAtTheSameMomentLoseNoChange(int $step): void
    {
        $this->read();
        CacheNumberClock::$us  += 1000;
        CacheNumberClock::$step = $step;

        $first = Cache::newRequest();
        CacheNumberClock::$meanwhile = function () use ($first): void {
            $this->changeInANewRequest();
            self::assertSame(2, $this->read());
            Cache::resume($first);
        };
        $this->change();
        self::assertSame(2, $this->read());

        CacheNumberClock::$step = 1;
        $this->changeInANewRequest();
        self::assertSame(3, $this->read());
    }

    /** The clock is set back while the entry is there: the next numbers go on from the stored one. */
    public function testAClockThatIsSetBackRepeatsNothing(): void
    {
        $this->changeInANewRequest();
        $before = $this->number();
        CacheNumberClock::$us -= 5_000_000;

        $slow = $this->slowRequest();
        for ($i = 0; $i < 3; $i++) {
            $this->changeInANewRequest();
            self::assertSame($this->stored, $this->read());
        }
        Cache::resume($slow);
        $this->change();

        self::assertSame($this->stored, $this->read());
        self::assertSame($before + 4, $this->number());
    }
}
