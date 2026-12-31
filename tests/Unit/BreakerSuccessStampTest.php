<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "Last successful fetch" is stored at most once a minute per chain.
 *
 * Its readers ask in hours and days, so a minute is precise enough. What a
 * success CLEARS (counter, open state, probe) is never rationed.
 */
#[CoversClass(OnchainCircuitBreaker::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BreakerSuccessStampTest extends TestCase
{
    private const CHAIN = 8;
    private const STAMP = 'bcc_onchain_last_success_8';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
        \BccBreakerStore::reset();
    }

    private function writes(): int
    {
        return \BccBreakerStore::$optionWrites[self::STAMP] ?? 0;
    }

    public function testTheFirstSuccessIsStored(): void
    {
        $before = time();
        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertSame(1, $this->writes());
        self::assertGreaterThanOrEqual($before, \BccBreakerStore::$options[self::STAMP]);
    }

    public function testAHundredSuccessesInARowDoNotStoreAHundredStamps(): void
    {
        for ($i = 0; $i < 100; $i++) {
            OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        }

        // Two, not one, so that a minute running out mid-loop cannot fail it.
        self::assertLessThanOrEqual(2, $this->writes());
    }

    public function testAStampYoungerThanAMinuteStays(): void
    {
        // As a string, which is how the options table hands it back.
        $recent = (string) (time() - 40);
        \BccBreakerStore::$options[self::STAMP] = $recent;

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertSame(0, $this->writes());
        self::assertSame($recent, \BccBreakerStore::$options[self::STAMP]);
    }

    /** @return array<string, array{0: int|string}> age in seconds, or a raw value */
    public static function stampsToRenew(): array
    {
        return [
            'exactly a minute old' => [60],
            'a day old'            => [86400],
            'in the future'        => [-3600],
            'empty'                => [''],
            'unreadable'           => ['soon'],
        ];
    }

    #[DataProvider('stampsToRenew')]
    public function testAnyOtherStampIsRenewed(int|string $stored): void
    {
        \BccBreakerStore::$options[self::STAMP] = is_int($stored) ? (string) (time() - $stored) : $stored;
        $before = time();

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertSame(1, $this->writes());
        self::assertGreaterThanOrEqual($before, \BccBreakerStore::$options[self::STAMP]);
        self::assertLessThanOrEqual(time(), \BccBreakerStore::$options[self::STAMP]);
    }

    public function testOneChainsStampSaysNothingAboutAnother(): void
    {
        OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        OnchainCircuitBreaker::recordSuccess(9);

        self::assertSame(1, \BccBreakerStore::$optionWrites['bcc_onchain_last_success_9'] ?? 0);
    }

    /** A recent stamp must not get in the way of a recovery. */
    public function testARecoveryClearsEverythingAlsoWithARecentStamp(): void
    {
        \BccBreakerStore::seedOpen(self::CHAIN, 7, time() - OnchainCircuitBreaker::COOLDOWN_SECONDS - 1);
        \BccBreakerStore::$options[self::STAMP] = time() - 5;
        self::assertFalse(OnchainCircuitBreaker::isOpen(self::CHAIN), 'this request is the probe');

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertNull(\BccBreakerStore::counter(self::CHAIN));
        self::assertSame(0, \BccBreakerStore::state(self::CHAIN)['failures'] ?? null);
        self::assertSame([], \BccBreakerStore::$locks, 'the probe is free again');
        self::assertSame(0, $this->writes());
    }

    /** A counter without a matching state is cleared too. */
    public function testASuccessClearsACounterThatHasNoState(): void
    {
        \BccBreakerStore::seedOrphanCounter(self::CHAIN, 3);
        \BccBreakerStore::$options[self::STAMP] = time() - 5;

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertNull(\BccBreakerStore::counter(self::CHAIN));
    }
}
