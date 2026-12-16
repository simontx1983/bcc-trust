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
 * left out; nothing else does.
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

    private const EARLIER = '2026-11-11 08:00:00';

    private function withAnEarlierCleanRun(int $chainId): void
    {
        \IndexRunRecorder::$options[self::OPTION] = [$chainId => [self::EARLIER]];
    }

    public function testTheSecondCleanRunRetiresWhatBothRunsLeftOut(): void
    {
        $this->chain(self::CHAIN_A, 'chain-a');
        $this->withAnEarlierCleanRun(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$retired = 3;

        ChainRefreshService::index_validators();

        self::assertSame([[self::CHAIN_A, self::EARLIER]], \IndexRunRecorder::callsOf('validators.retireUnlisted'), 'the cutoff is the run before this one');
        $info = array_map('strval', \IndexRunRecorder::callsOf('log.info'));
        self::assertCount(1, array_filter($info, static fn (string $m): bool => str_contains($m, '3 validator(s) no longer listed')));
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
        $this->withAnEarlierCleanRun(self::CHAIN_A);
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
        $this->withAnEarlierCleanRun(self::CHAIN_A);
        \IndexRunRecorder::$fetchResults[self::CHAIN_A] = self::validators(40);
        \IndexRunRecorder::$retired = null;

        ChainRefreshService::index_validators();

        $warnings = array_map('strval', \IndexRunRecorder::callsOf('log.warning'));
        self::assertCount(1, array_filter($warnings, static fn (string $w): bool => str_contains($w, 'Could not retire unlisted validators for Chain-a')));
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
