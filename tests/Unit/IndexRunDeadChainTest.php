<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\ChainRefreshService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The run that reads every chain's validator list, with a server that does not
 * answer. Two promises: that chain has a limited time and the others get their
 * turn, and a list that was cut short, or not read at all, never counts as
 * "these validators are gone".
 *
 * The run, the drivers, the retry code and the breaker are the real ones.
 */
#[CoversClass(ChainRefreshService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IndexRunDeadChainTest extends TestCase
{
    private const DEAD       = 3;
    private const LISTED     = 60;
    private const CLEAN_RUNS = 'bcc_onchain_validator_clean_runs';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
        // Loaded first, so that index-run-stubs.php does not fake them.
        class_exists(\BCC\Trust\Onchain\Factories\FetcherFactory::class);
        class_exists(\BCC\Trust\Onchain\Support\OnchainCircuitBreaker::class);
        class_exists(\BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns::class);
        require_once __DIR__ . '/../Stubs/index-run-stubs.php';
        require_once __DIR__ . '/../Stubs/enrichment-dead-server-stubs.php';
    }

    /**
     * Five chains, all indexed cleanly often enough that this run may mark
     * validators as gone. Chain 3 is of the given type.
     */
    private static function fiveChains(string $type = 'cosmos', ?string $dead = null): void
    {
        $chains             = array_fill(1, 5, 'cosmos');
        $chains[self::DEAD] = $type;
        \DeadServerRun::start($chains, 0);
        \IndexRunRecorder::reset();
        \IndexRunRecorder::$chains = array_map(\DeadServerRun::chain(...), array_keys($chains));

        $history = array_map(static fn (int $m): string => sprintf('2026-11-11 11:%02d:00', 59 - $m), range(1, ChainRefreshService::RETIRE_RUNS - 1));
        foreach (array_keys($chains) as $id) {
            \DeadServerRun::$listed[$id] = self::LISTED;
            \IndexRunRecorder::$options['bcc_onchain_indexer_stats']["chain-{$id}"] = [
                'last_good_total' => self::LISTED, 'last_good_at' => gmdate('Y-m-d H:i:s', \DeadServerRun::START - 3600),
            ];
            \IndexRunRecorder::$options[self::CLEAN_RUNS][$id] = $history;
        }
        \IndexRunRecorder::$options['bcc_onchain_dead_marking_enabled'] = true;
        if ($dead !== null) {
            \DeadServerRun::$dead[self::DEAD] = $dead;
        }
    }

    /** @return int seconds the run took */
    private static function runJob(): int
    {
        $from = \DeadServerRun::$now;
        ChainRefreshService::index_validators();

        return (int) round(\DeadServerRun::$now - $from);
    }

    /** @return list<int> the chains a recorded call was made for, in order */
    private static function chainsOf(string $call): array
    {
        return array_map(static fn (mixed $detail): int => is_array($detail) ? $detail[0] : $detail, \IndexRunRecorder::callsOf($call));
    }

    /** @return iterable<string, array{string, string}> chain type, requests its server does not answer */
    public static function cuts(): iterable
    {
        yield 'Cosmos, nothing answers' => ['cosmos', '##'];
        yield 'Cosmos, stops after the first page' => ['cosmos', '#PAGE2#'];
        yield 'THORChain' => ['thorchain', '##'];
        yield 'Solana' => ['solana', '##'];
        yield 'Polkadot, nothing answers' => ['polkadot', '##'];
        yield 'Polkadot, stops after the first page' => ['polkadot', '#"page":1#'];
        yield 'NEAR' => ['near', '##'];
    }

    /** Control: with every server answering, this same run does all of it on all five chains. */
    #[DataProvider('chainTypes')]
    public function testAHealthyRunReadsMarksAndSweepsEveryChain(string $type): void
    {
        self::fiveChains($type);
        self::runJob();

        // Solana's own rule decides what is stored; the stand-in for it holds one entry back.
        $expected             = array_fill(1, 5, self::LISTED);
        $expected[self::DEAD] = self::LISTED - ($type === 'solana' ? 1 : 0);
        $stored               = array_combine(self::chainsOf('validators.markIndexed'), \IndexRunRecorder::callsOf('validators.bulkUpsert'));
        ksort($stored);
        self::assertSame($expected, $stored);
        self::assertSame([1, 2, 3, 4, 5], self::sorted(self::chainsOf('validators.markIndexed')));
        self::assertSame([1, 2, 3, 4, 5], self::sorted(self::chainsOf('validators.retireUnlisted')));
        self::assertCount(1, \IndexRunRecorder::callsOf('markDeadValidators'));
    }

    /** @return iterable<string, array{string}> */
    public static function chainTypes(): iterable
    {
        foreach (['cosmos', 'thorchain', 'solana', 'polkadot', 'near'] as $type) {
            yield $type => [$type];
        }
    }

    #[DataProvider('cuts')]
    public function testAChainOutOfTimeCostsAMinuteAndTheOthersAreRead(string $type, string $dead): void
    {
        self::fiveChains($type, $dead);
        $took = self::runJob();

        self::assertSame([1, 2, 4, 5], self::sorted(self::chainsOf('validators.markIndexed')));
        self::assertLessThanOrEqual(ChainRefreshService::LIST_TIME_LIMIT + 10, $took);
    }

    #[DataProvider('cuts')]
    public function testNobodyIsMarkedAsGoneBecauseTheTimeRanOut(string $type, string $dead): void
    {
        self::fiveChains($type, $dead);
        $before = \IndexRunRecorder::$options[self::CLEAN_RUNS][self::DEAD];
        self::runJob();

        self::assertNotContains(self::DEAD, self::chainsOf('validators.retireUnlisted'));
        self::assertNotContains(self::DEAD, self::chainsOf('validators.countUnlisted'));
        self::assertSame([], \IndexRunRecorder::callsOf('markDeadValidators'), 'the sweep over all chains waits for a run without a doubt');
        self::assertSame($before, \IndexRunRecorder::$options[self::CLEAN_RUNS][self::DEAD], 'not one of the clean runs that a validator can be missing from');
        self::assertSame(array_fill(0, 4, self::LISTED), \IndexRunRecorder::callsOf('validators.bulkUpsert'), 'no half list is stored');
        self::assertSame(self::LISTED, \IndexRunRecorder::$options['bcc_onchain_indexer_stats']['chain-3']['last_good_total']);
    }

    /** One failed request is one charge, however the time ended. */
    #[DataProvider('cuts')]
    public function testTheBreakerIsChargedOnce(string $type, string $dead): void
    {
        self::fiveChains($type, $dead);
        self::runJob();

        self::assertSame(1, \BccBreakerStore::counter(self::DEAD));
    }

    /** Every page is answered, only slowly: our limit ended it, so the chain is not charged. */
    public function testASlowListCutByTheLimitIsNotTheChainsFailure(): void
    {
        self::fiveChains();
        \DeadServerRun::$slow[self::DEAD] = 57.0;
        self::runJob();

        self::assertNull(\BccBreakerStore::counter(self::DEAD));
        self::assertNotContains(self::DEAD, self::chainsOf('validators.markIndexed'));
        self::assertCount(1, array_filter(
            \BccBreakerStore::$log,
            static fn (string $l): bool => str_starts_with($l, 'warning: [Onchain] Validator index for Chain 3 stopped at its time budget')
        ));
    }

    /** Solana's names are optional: without them the list is still whole. */
    public function testSolanasListCountsWithoutTheNames(): void
    {
        self::fiveChains('solana', '#"method":"(?!getVoteAccounts)#');
        self::runJob();

        self::assertContains(self::DEAD, self::chainsOf('validators.markIndexed'));
    }

    // ── The order ───────────────────────────────────────────────────────

    /**
     * After a full run, the host stops the next one during chain 3. The run
     * after that starts with the chains it did not reach.
     */
    public function testAfterARunThatWasStoppedTheChainsItMissedGoFirst(): void
    {
        self::fiveChains();
        self::runJob();
        self::assertSame([1, 2, 3, 4, 5], self::chainsOf('validators.markIndexed'));

        self::fourHoursLater();
        \DeadServerRun::$dead[self::DEAD] = '##';
        \DeadServerRun::$cutAt = \DeadServerRun::$now + 20;
        $run = new \Fiber(ChainRefreshService::index_validators(...));
        $run->start();
        self::assertTrue($run->isSuspended());
        self::assertSame([1, 2], self::chainsOf('validators.markIndexed'));
        self::assertSame([], \IndexRunRecorder::callsOf('markDeadValidators'));
        unset($run);

        self::fourHoursLater();
        self::runJob();

        self::assertSame([4, 5, 1, 2], self::chainsOf('validators.markIndexed'));
        self::assertSame([4, 5, 1, 2, 3], array_values(array_unique(array_column(\DeadServerRun::$sent, 'chain'))));
    }

    private static function fourHoursLater(): void
    {
        \DeadServerRun::$cutAt = null;
        \DeadServerRun::nextRun();
        \BccBreakerStore::reset();
        \IndexRunRecorder::$calls = [];
        \DeadServerRun::$now += 4 * 3600;
    }

    /** @param list<int> $ids @return list<int> */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
