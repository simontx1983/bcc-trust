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
 * The index run's half of "a validator its chain no longer lists reads
 * `unknown`", driven through the real ChainRefreshService::index_validators()
 * against the recording fakes in tests/Stubs/index-run-stubs.php.
 *
 * A CLEAN fetch stamps `last_indexed_at` on every row it returned and records
 * the run as that chain's clean run, both with the run's one instant. A
 * partial fetch does neither. A stamp that failed is not recorded, so it can
 * never make rows the chain still lists read unseen.
 *
 * Once a chain has two clean runs, the second one also retires the rows both
 * left out that no list has returned for 72 h; nothing else does. It retires
 * none when too many of those rows were read on their own lately.
 */
#[CoversClass(ChainRefreshService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IndexRunCleanRunStampTest extends TestCase
{
    private const CHAIN_A = 11;
    private const CHAIN_B = 12;
    private const RUN_AT  = '2026-11-11 12:00:00'; // the stubbed current_time()
    private const OPTION  = 'bcc_onchain_validator_clean_runs';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/index-run-stubs.php';
        \IndexRunRecorder::reset();
        \IndexRunRecorder::$options['bcc_onchain_indexer_stats'] = [
            'chain-a' => ['last_good_total' => 40, 'last_good_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
            'chain-b' => ['last_good_total' => 40, 'last_good_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
        ];
    }

    private function chain(int $id, string $slug): void
    {
        \IndexRunRecorder::$chains[] = (object) ['id' => $id, 'name' => ucfirst($slug), 'slug' => $slug, 'chain_type' => 'cosmos'];
    }

    /** @return list<array<string, mixed>> */
    private static function validators(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = ['operator_address' => 'cosmosvaloper1v' . $i, 'status' => 'active'];
        }
        return $out;
    }

    public function testACleanFetchStampsItsRowsAndRecordsTheRun(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);

        ChainRefreshService::index_validators();

        self::assertSame([[self::CHAIN_A, 40, self::RUN_AT]], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertSame([self::CHAIN_A => [self::RUN_AT]], \IndexRunRecorder::$options[self::OPTION] ?? null);
    }

    public function testAPartialFetchStampsNothingAndRecordsNothing(): void
    {
        // 10 of a 40 baseline: under 70%, so partial.
        $this->chain(self::CHAIN_A, 'chain-a');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(10);

        ChainRefreshService::index_validators();

        self::assertSame([10], \IndexRunRecorder::callsOf('validators.bulkUpsert'), 'the rows are still written');
        self::assertSame([], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertArrayNotHasKey(self::OPTION, \IndexRunRecorder::$options);
    }

    public function testAFailedStampIsNotCountedAsACleanRun(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$stampFails = [self::CHAIN_A];

        ChainRefreshService::index_validators();

        self::assertCount(1, \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertArrayNotHasKey(self::OPTION, \IndexRunRecorder::$options, 'not recorded');
        self::assertSame([self::CHAIN_A], \IndexRunRecorder::callsOf('breaker.recordSuccess'), 'the index itself still succeeded');
        $warnings = array_map('strval', \IndexRunRecorder::callsOf('log.warning'));
        self::assertCount(1, array_filter($warnings, static fn (string $w): bool => str_contains($w, 'Could not stamp last_indexed_at for Chain-a')));
    }

    public function testEveryChainInARunSharesTheRunsInstant(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->chain(self::CHAIN_B, 'chain-b');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$fetchResults[self::CHAIN_B] = self::validators(41);

        ChainRefreshService::index_validators();

        self::assertSame(
            [[self::CHAIN_A, 40, self::RUN_AT], [self::CHAIN_B, 41, self::RUN_AT]],
            \IndexRunRecorder::callsOf('validators.markIndexed')
        );
        self::assertSame([self::CHAIN_A => [self::RUN_AT], self::CHAIN_B => [self::RUN_AT]], \IndexRunRecorder::$options[self::OPTION] ?? null);
    }

    // ── Retiring what the list no longer returns ───────────────────────

    private const EARLIER = '2026-11-11 08:00:00'; // four hours before the run
    private const HORIZON = '2026-11-08 12:00:00'; // 72 h before the run

    /**
     * One clean run short of what retiring takes, so the run under test
     * completes the count. $oldest is the earliest of them.
     *
     * @return list<string> newest first
     */
    private static function history(string $oldest = self::EARLIER, int $count = ChainRefreshService::RETIRE_RUNS - 1): array
    {
        $runs = [];
        for ($i = 1; $i < $count; $i++) {
            $runs[] = sprintf('2026-11-11 11:%02d:00', 60 - $i);
        }
        $runs[] = $oldest;

        return $runs;
    }

    private function withEarlierCleanRuns(int $chainId, string $oldest = self::EARLIER): void
    {
        \IndexRunRecorder::$options[self::OPTION] = [$chainId => self::history($oldest)];
    }

    private function runTheDecidingCleanRun(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);

        ChainRefreshService::index_validators();
    }

    /** @return list<string> */
    private static function logged(string $level, string $containing): array
    {
        return array_values(array_filter(
            array_map('strval', \IndexRunRecorder::callsOf('log.' . $level)),
            static fn (string $m): bool => str_contains($m, $containing)
        ));
    }

    public function testRunsCloseTogetherRetireOnlyWhatHasBeenOffTheListFor72Hours(): void
    {
        \IndexRunRecorder::$unlisted = ['active' => 100, 'recent' => 2, 'unread' => 40];
        \IndexRunRecorder::$retired  = 42;

        $this->runTheDecidingCleanRun();

        self::assertSame([[self::CHAIN_A, self::HORIZON, self::HORIZON]], \IndexRunRecorder::callsOf('validators.countUnlisted'));
        self::assertSame([[self::CHAIN_A, self::HORIZON, 5]], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        self::assertSame(
            ['[Onchain] Chain-a: unlisted among 100 active validator(s): 2 read in the last 72 h (limit 5), 40 not read; 42 marked inactive (at most 5 a run)'],
            self::logged('info', 'unlisted among')
        );
    }

    public function testAnOlderOldestCountedRunIsItselfTheCutoff(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A, '2026-11-01 08:00:00');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);

        ChainRefreshService::index_validators();

        self::assertSame('2026-11-01 08:00:00', \IndexRunRecorder::callsOf('validators.retireUnlisted')[0][1]);
    }

    /** @return array<string, array{int, int, int, bool}> active, recently read, not read, retires */
    public static function limits(): array
    {
        return [
            '5% of 100, at the limit'      => [100, 5, 0, true],
            '5% of 100, one over'          => [100, 6, 0, false],
            'over, with a backlog waiting' => [100, 6, 80, false],
            'small chain, three'           => [10, 3, 0, true],
            'small chain, four'            => [10, 4, 0, false],
            'the share is rounded down'    => [139, 7, 0, false],
            'a backlog is not counted'     => [100, 0, 80, true],
        ];
    }

    #[DataProvider('limits')]
    public function testTooManyRecentlyReadRowsRetireNothing(int $active, int $recent, int $unread, bool $retires): void
    {
        \IndexRunRecorder::$unlisted = ['active' => $active, 'recent' => $recent, 'unread' => $unread];

        $this->runTheDecidingCleanRun();

        self::assertCount($retires ? 1 : 0, \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        $skipped = self::logged('warning', 'over the limit, none retired');
        self::assertCount($retires ? 0 : 1, $skipped);
        if (!$retires) {
            self::assertStringContainsString("{$recent} read in the last 72 h", $skipped[0]);
            self::assertStringContainsString("{$unread} not read", $skipped[0]);
        }
    }

    /** @return array<string, array{int, int}> active rows, the most one run retires */
    public static function perRunCaps(): array
    {
        return [
            'a large chain, 5%'        => [2000, 100],
            '5% of 100'                => [100, 5],
            'rounded down'             => [139, 6],
            'a small chain, three'     => [20, 3],
            'no active rows, still 3'  => [0, 3],
        ];
    }

    #[DataProvider('perRunCaps')]
    public function testOneRunRetiresOnlySoMany(int $active, int $cap): void
    {
        \IndexRunRecorder::$unlisted = ['active' => $active, 'recent' => 0, 'unread' => $active];

        $this->runTheDecidingCleanRun();

        self::assertSame([[self::CHAIN_A, self::HORIZON, $cap]], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
    }

    public function testAFailedCountRetiresNothing(): void
    {
        \IndexRunRecorder::$unlisted = null;

        $this->runTheDecidingCleanRun();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        self::assertCount(1, self::logged('warning', 'Could not count unlisted validators for Chain-a'));
    }

    public function testOneCleanRunShortOfTheCountRetiresNothing(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        \IndexRunRecorder::$options[self::OPTION] = [
            self::CHAIN_A => self::history(self::EARLIER, ChainRefreshService::RETIRE_RUNS - 2),
        ];
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);

        ChainRefreshService::index_validators();

        self::assertCount(ChainRefreshService::RETIRE_RUNS - 1, \IndexRunRecorder::$options[self::OPTION][self::CHAIN_A]);
        self::assertSame([], \IndexRunRecorder::callsOf('validators.countUnlisted'));
        self::assertSame([], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
    }

    public function testTheFirstCleanRunRetiresNothing(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);

        ChainRefreshService::index_validators();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
    }

    /** @return array<string, array{string}> */
    public static function readsThatChangeNothing(): array
    {
        return [
            'partial'                    => ['partial'],
            'empty'                      => ['empty'],
            'failed'                     => ['failed'],
            'stamp failed'               => ['stamp'],
            'no verified baseline'       => ['baseline'],
            'no addresses in the answer' => ['addresses'],
        ];
    }

    #[DataProvider('readsThatChangeNothing')]
    public function testAReadThatIsNotCompleteRetiresNothing(string $case): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = match ($case) {
            'partial'   => self::validators(10),
            'empty'     => [],
            'failed'    => new \RuntimeException('page 3 failed'),
            'addresses' => array_fill(0, 40, ['status' => 'active']),
            default     => self::validators(40),
        };
        if ($case === 'stamp') {
            \IndexRunRecorder::$stampFails = [self::CHAIN_A];
        }
        if ($case === 'baseline') {
            unset(\IndexRunRecorder::$options['bcc_onchain_indexer_stats']);
        }

        ChainRefreshService::index_validators();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
    }

    public function testAFailedRetireWriteIsLogged(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$retired = null;

        ChainRefreshService::index_validators();

        $warnings = array_map('strval', \IndexRunRecorder::callsOf('log.warning'));
        self::assertCount(1, array_filter($warnings, static fn (string $w): bool => str_contains($w, 'Could not retire unlisted validators for Chain-a')));
    }

    public function testAnEmptyAnswerAfterAnErrorIsNotACleanRunAndSaysWhy(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = [];
        \IndexRunRecorder::$fetchErrors[self::CHAIN_A]  = 'Validator list request failed (HTTP 403)';

        ChainRefreshService::index_validators();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertSame([self::CHAIN_A => self::history()], \IndexRunRecorder::$options[self::OPTION]);
        self::assertCount(1, self::logged('warning', 'returned empty for Chain-a: Validator list request failed (HTTP 403)'));
        self::assertCount(1, self::logged('info', '(Chain-a: Validator list request failed (HTTP 403))'));
    }

    public function testAChainTheBreakerSkipsGetsNoCleanRun(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withEarlierCleanRuns(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$resting = [self::CHAIN_A];

        ChainRefreshService::index_validators();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertSame([], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        self::assertSame([self::CHAIN_A => self::history()], \IndexRunRecorder::$options[self::OPTION]);
        self::assertCount(1, self::logged('info', 'Skipping index for Chain-a — circuit breaker open'));
    }

    public function testOneChainsPartialRunLeavesAnotherChainsCleanRunAlone(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->chain(self::CHAIN_B, 'chain-b');
        \IndexRunRecorder::$options[self::OPTION] = [self::CHAIN_A => self::history(), self::CHAIN_B => self::history()];
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(10);
        \IndexRunRecorder::$fetchResults[self::CHAIN_B] = self::validators(40);

        ChainRefreshService::index_validators();

        self::assertSame([[self::CHAIN_B, 40, self::RUN_AT]], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertSame(
            [self::CHAIN_A => self::history(), self::CHAIN_B => array_merge([self::RUN_AT], self::history())],
            \IndexRunRecorder::$options[self::OPTION]
        );
        self::assertSame([[self::CHAIN_B, self::HORIZON, 5]], \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        self::assertCount(1, self::logged('info', '(Chain-a: got 10 against baseline 40)'));
    }

    /** An empty or failed fetch is a partial: nothing stamped, nothing recorded. */
    public function testAnEmptyOrFailedFetchStampsNothing(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->chain(self::CHAIN_B, 'chain-b');
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = [];
        \IndexRunRecorder::$fetchResults[self::CHAIN_B] = new \RuntimeException('page 3 failed');

        ChainRefreshService::index_validators();

        self::assertSame([], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertArrayNotHasKey(self::OPTION, \IndexRunRecorder::$options);
    }
}
