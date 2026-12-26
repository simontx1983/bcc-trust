<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\EnrichmentScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A chain gets 60 reads per ten minutes and per run, and its places back
 * afterwards, on an object cache whose incr drops a key's lifetime.
 */
#[CoversClass(EnrichmentScheduler::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EnrichmentChainLimitWindowTest extends TestCase
{
    /** The start of a ten-minute window. */
    private const START = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/litespeed-object-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/onchain-clock-and-options-stubs.php';
        require_once __DIR__ . '/../Stubs/enrichment-run-stubs.php';
        \LiteSpeedLikeCache::reset(self::START);
        \EnrichmentRun::$chains = [1 => ['features' => ['validator']]];
    }

    /** A new PHP process: only the shared cache is left of the one before. */
    private static function newProcess(): void
    {
        \LiteSpeedLikeCache::newRequest();
        $class = new \ReflectionClass(EnrichmentScheduler::class);
        $class->setStaticPropertyValue('staticGlobalCount', 0);
        $class->setStaticPropertyValue('staticChainCounts', []);
        \EnrichmentRun::$read = [];
    }

    /** @return int how many rows of chain 1 a run in a new process reads */
    private static function runWith(int $due): int
    {
        self::newProcess();
        \EnrichmentRun::$due[1] = [];
        for ($i = 0; $i < $due; $i++) {
            \EnrichmentRun::$due[1][] = (object) [
                'id' => 1000 + $i, 'chain_id' => '1', 'operator_address' => "1-{$i}",
                'wallet_link_id' => null, 'enrichment_attempts' => '0',
            ];
        }
        EnrichmentScheduler::run();

        return count(\EnrichmentRun::$read);
    }

    public function testEveryHourlyRunReadsWhatIsDue(): void
    {
        $read = [];
        for ($hour = 0; $hour < 12; $hour++) {
            \LiteSpeedLikeCache::$now = self::START + $hour * 3600;
            $read[] = self::runWith(10);
        }

        self::assertSame(array_fill(0, 12, 10), $read);
    }

    public function testAFullShareIsFreeAgainInTheNextRun(): void
    {
        self::assertSame(60, self::runWith(100));
        \LiteSpeedLikeCache::$now += 3600;
        self::assertSame(60, self::runWith(100));
    }

    public function testASecondRunInTheSameTenMinutesGetsOnlyWhatIsLeft(): void
    {
        self::assertSame(40, self::runWith(40));
        \LiteSpeedLikeCache::$now += 599;
        self::assertSame(20, self::runWith(40));
        self::assertSame(0, self::runWith(40));
        \LiteSpeedLikeCache::$now += 1;
        self::assertSame(40, self::runWith(40));
    }

    /** What a killed run had read still counts for the one started right after it. */
    public function testTheReadsOfARunThatDiedCount(): void
    {
        for ($i = 0; $i < 35; $i++) {
            EnrichmentScheduler::trackApiCall(1);
        }

        self::assertSame(25, self::runWith(100));
    }

    public function testARunThatGoesOnIntoTheNextTenMinutesKeepsToOneShare(): void
    {
        \LiteSpeedLikeCache::$now += 300;
        \EnrichmentRun::$onRead = static function (): void { \LiteSpeedLikeCache::$now += 7; };

        self::assertSame(60, self::runWith(100));
        self::assertGreaterThan(self::START + 600, \LiteSpeedLikeCache::$now);
    }

    public function testChainsAreCountedApart(): void
    {
        for ($i = 0; $i < 60; $i++) {
            EnrichmentScheduler::trackApiCall(2);
        }
        self::newProcess();

        self::assertTrue(EnrichmentScheduler::isChainBudgetExceeded(2));
        self::assertSame(60, self::runWith(100));
    }

    public function testNothingIsReadWhileAnotherRunHoldsTheLock(): void
    {
        \EnrichmentRun::$lockHeld = true;

        self::assertSame(0, self::runWith(10));
    }

    /** The staff page shows this number as the calls of ten minutes. */
    public function testTheCountOnTheStaffPageStartsAgain(): void
    {
        self::runWith(10);
        self::newProcess();
        self::assertSame(10, EnrichmentScheduler::getChainApiCount(1));

        \LiteSpeedLikeCache::$now += 600;
        self::newProcess();
        self::assertSame(0, EnrichmentScheduler::getChainApiCount(1));
    }
}
