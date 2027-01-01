<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\EnrichmentScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who gets a run's places, and what the run says about the rest. The order of
 * the rows is the query's, pinned on a real table in
 * {@see \BCC\Trust\Tests\Integration\ValidatorReadQueueIntegrationTest}.
 */
#[CoversClass(EnrichmentScheduler::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EnrichmentSchedulerPlacesTest extends TestCase
{
    private const PER_ROW = ['features' => ['validator']];
    private const LIST    = ['features' => ['validator', 'validator_list_read']];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enrichment-run-stubs.php';
    }

    /** $count due rows on a chain, addressed `<chain>-<n>`. */
    private static function due(int $chain, int $count, int $attempts = 0): void
    {
        for ($i = 0; $i < $count; $i++) {
            \EnrichmentRun::$due[$chain][] = (object) [
                'id' => $chain * 1000 + $i, 'chain_id' => (string) $chain, 'operator_address' => "{$chain}-{$i}",
                'wallet_link_id' => null, 'enrichment_attempts' => (string) $attempts,
            ];
        }
    }

    private static function readOn(int $chain): int
    {
        return count(array_filter(\EnrichmentRun::$read, static fn (string $a): bool => str_starts_with($a, $chain . '-')));
    }

    public function testListChainsHaveTheirOwnPlacesAndAreNotCharged(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 2 => self::PER_ROW, 3 => self::PER_ROW, 9 => self::LIST];
        foreach ([1, 2, 3, 9] as $chain) {
            self::due($chain, 100);
        }

        $result = EnrichmentScheduler::run();

        self::assertSame([40, 40, 40, 100], [self::readOn(1), self::readOn(2), self::readOn(3), self::readOn(9)]);
        self::assertSame(120, $result['api_calls'], 'the list rows cost no request of their own');
        self::assertSame(220, $result['processed']);
        self::assertSame(0, EnrichmentScheduler::getChainApiCount(9));
        self::assertSame('batch_complete', $result['stopped_reason']);
    }

    /** A driver has time to read only some fees a run, so none may wait behind the others for good. */
    public function testListRowsAreReadNeverAnsweredFirstThenOldestAndWhoIsReadStaysTheSame(): void
    {
        \EnrichmentRun::$chains = [9 => self::LIST];
        self::due(9, 102);
        foreach (\EnrichmentRun::$due[9] as $i => $row) {
            $row->commission_read_at = '2026-12-10 00:00:00';
        }
        \EnrichmentRun::$due[9][3]->commission_read_at  = '2026-12-01 00:00:00';
        \EnrichmentRun::$due[9][5]->commission_read_at  = null;
        \EnrichmentRun::$due[9][7]->commission_read_at  = null;
        // Past the chain's places: never answered, but not due long enough to have one.
        \EnrichmentRun::$due[9][101]->commission_read_at = null;

        EnrichmentScheduler::run();

        self::assertSame(['9-5', '9-7', '9-3', '9-0', '9-1'], array_slice(\EnrichmentRun::$read, 0, 5));
        self::assertCount(100, \EnrichmentRun::$read);
        self::assertNotContains('9-101', \EnrichmentRun::$read);
        self::assertNotContains('9-100', \EnrichmentRun::$read);
    }

    public function testOneChainTakesAtMostItsShareEvenWhenPlacesAreLeft(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 2 => self::PER_ROW];
        self::due(1, 100);
        self::due(2, 3);

        EnrichmentScheduler::run();

        self::assertSame([60, 3], [self::readOn(1), self::readOn(2)]);
    }

    /** Failed reads cost a request, so a chain whose reads all fail cannot run past its share either. */
    public function testFailedReadsCountAgainstTheChainsShare(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW];
        self::due(1, 80);
        \EnrichmentRun::$failing = array_map(static fn (int $i): string => "1-{$i}", range(0, 79));

        $result = EnrichmentScheduler::run();

        self::assertSame([0, 60], [$result['processed'], $result['failed']]);
        self::assertSame(60, $result['chains'][1]['failed']);
    }

    /** Nor can many failing chains together run past the run's places. */
    public function testFailedReadsUseUpTheRunsPlaces(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 2 => self::PER_ROW, 3 => self::PER_ROW];
        foreach ([1, 2, 3] as $chain) {
            self::due($chain, 80);
            foreach (range(0, 79) as $i) {
                \EnrichmentRun::$failing[] = "{$chain}-{$i}";
            }
        }

        $result = EnrichmentScheduler::run();

        self::assertSame([0, 120], [$result['processed'], $result['failed']]);
    }

    public function testChainsThatCannotBeReadAreLeftOutOfTheSelection(): void
    {
        \EnrichmentRun::$chains = [
            1 => self::PER_ROW,
            2 => self::PER_ROW + ['resting' => true],
            3 => self::PER_ROW + ['driver' => false],
            4 => ['features' => ['holdings_count']],
            9 => self::LIST,
        ];
        foreach ([1, 2, 3, 4, 9] as $chain) {
            self::due($chain, 2);
        }

        $result = EnrichmentScheduler::run();

        // The list chain gets no clean-run instant: its read cannot find an unlisted row.
        self::assertSame([[[9 => null], 100, 200], [[1 => '2026-12-01 00:00:00'], 60, 120]], \EnrichmentRun::$batches);
        self::assertSame(['9-0', '9-1', '1-0', '1-1'], \EnrichmentRun::$read);
        self::assertSame(0, $result['skipped']);
    }

    public function testSolanaLogosComeAfterTheQueueNotOnEachRowsRead(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 9 => self::LIST + ['type' => 'solana']];
        self::due(1, 2);
        self::due(9, 2);

        EnrichmentScheduler::run();

        self::assertSame([1000, 1001], \EnrichmentRun::$logosRefreshed);
        self::assertSame(1, \EnrichmentRun::$logoBatches);
    }

    public function testARunWithNothingDueStillFetchesLogos(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW];

        $result = EnrichmentScheduler::run();

        self::assertSame('no_work', $result['stopped_reason']);
        self::assertSame(1, \EnrichmentRun::$logoBatches);
    }

    /** The rows of a chain that starts resting mid-run are passed over, and others take the places. */
    public function testASkippedRowTakesNoPlace(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 2 => self::PER_ROW, 3 => self::PER_ROW, 4 => self::PER_ROW];
        foreach ([1, 2, 3, 4] as $chain) {
            self::due($chain, 70);
        }
        \EnrichmentRun::$restAfter = ['1-4'];

        $result = EnrichmentScheduler::run();

        self::assertSame(5, self::readOn(1));
        self::assertSame(120, $result['processed']);
        self::assertGreaterThan(0, $result['skipped']);
    }

    public function testARowThatGaveUpIsTriedAgainInAWeekAndItsCountStops(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW];
        self::due(1, 1, 8);
        self::due(1, 1, 9);
        self::due(1, 1, 10);
        \EnrichmentRun::$failing = ['1-0'];

        EnrichmentScheduler::run();

        $attempts = array_column(\EnrichmentRun::$failures, 1);
        $waits    = array_map(static fn (array $f): int => (int) strtotime($f[2] . ' UTC') - time(), \EnrichmentRun::$failures);
        self::assertSame([9, 10, 10], $attempts);
        self::assertEqualsWithDelta(DAY_IN_SECONDS, $waits[0], 5);
        self::assertEqualsWithDelta(7 * DAY_IN_SECONDS, $waits[1], 5);
        self::assertEqualsWithDelta(7 * DAY_IN_SECONDS, $waits[2], 5);
    }

    public function testTheStatsSayWhatIsStillWaitingAndALongWaitIsLogged(): void
    {
        \EnrichmentRun::$chains  = [1 => self::PER_ROW, 2 => self::PER_ROW, 9 => self::LIST];
        \EnrichmentRun::$backlog = [1 => ['waiting' => 7, 'longest_wait' => 90000], 2 => ['waiting' => 1, 'longest_wait' => 86399]];
        self::due(1, 2);

        $chains = EnrichmentScheduler::run()['chains'];

        self::assertEquals(['processed' => 2, 'failed' => 0, 'waiting' => 7, 'longest_wait' => 90000], $chains[1]);
        self::assertEquals(['processed' => 0, 'failed' => 0, 'waiting' => 0, 'longest_wait' => 0], $chains[9]);
        self::assertSame(['[Enrichment] chain 1: 7 validator(s) still waiting, the longest for 25h'], \EnrichmentRun::$warnings);
    }

    /** A backlog that could not be read is left unknown, never shown as nothing waiting. */
    public function testAnUnreadBacklogIsNotANothingWaiting(): void
    {
        \EnrichmentRun::$chains  = [1 => self::PER_ROW];
        \EnrichmentRun::$backlog = null;
        self::due(1, 1);

        self::assertSame(
            [1 => ['processed' => 1, 'failed' => 0, 'waiting' => null, 'longest_wait' => null]],
            EnrichmentScheduler::run()['chains']
        );
    }

    /** A queue that could not be read must not look like a run with nothing to do. */
    public function testAFailedQueueReadIsReported(): void
    {
        \EnrichmentRun::$chains         = [1 => self::PER_ROW];
        \EnrichmentRun::$queueReadFails = true;

        self::assertSame('queue_read_failed', EnrichmentScheduler::run()['stopped_reason']);
        self::assertCount(1, \EnrichmentRun::$errors);
    }
    /** A held Solana validator isn't read, and backs off like a failed one; its state is read once per run. */
    public function testAHeldSolanaValidatorIsNotRead(): void
    {
        \EnrichmentRun::$chains = [1 => self::PER_ROW, 9 => self::LIST + ['type' => 'solana']];
        self::due(1, 1);
        self::due(9, 3);
        \EnrichmentRun::$held = [9001 => true, 1000 => true];

        $result = EnrichmentScheduler::run();

        self::assertSame(['9-0', '9-2', '1-0'], \EnrichmentRun::$read, 'another chain is never asked about');
        self::assertSame([9001], array_column(\EnrichmentRun::$failures, 0));
        self::assertSame([3, 1], [$result['processed'], $result['failed']]);
        self::assertSame(1, \EnrichmentRun::$heldReads);

        \EnrichmentRun::$held = [];
        \EnrichmentRun::$read = [];
        EnrichmentScheduler::run();
        self::assertContains('9-1', \EnrichmentRun::$read, 'the next run asks again');
    }
}
