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
 * Where the Solana gate stands in the index run: before the first write, told
 * how far the list can be relied on, and with everything after it working on
 * what it let through (here: all but one).
 */
#[CoversClass(ChainRefreshService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IndexRunSolanaGateTest extends TestCase
{
    private const CHAIN  = 11;
    private const RUN_AT = '2026-11-11 12:00:00'; // the stubbed current_time()

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/index-run-stubs.php';
        \IndexRunRecorder::reset();
    }

    private static function index(int $listed, ?int $lastGood, string $type = 'solana'): void
    {
        \IndexRunRecorder::$chains = [(object) ['id' => self::CHAIN, 'name' => 'Chain', 'slug' => 'chain', 'chain_type' => $type]];
        if ($lastGood !== null) {
            \IndexRunRecorder::$options['bcc_onchain_indexer_stats'] = ['chain' => ['last_good_total' => $lastGood, 'last_good_at' => gmdate('Y-m-d H:i:s', time() - 3600)]];
        }
        \IndexRunRecorder::$fetchResults[self::CHAIN] = array_map(static fn (int $i): array => ['operator_address' => 'v' . $i, 'status' => 'active'], range(1, $listed));

        ChainRefreshService::index_validators();
    }

    /** @return array<string, array{int, int|null, bool, bool}> listed, last good total, clean, may add */
    public static function lists(): array
    {
        return [
            'complete, against a fresh baseline' => [400, 410, true, true],
            'complete, with no baseline yet'     => [400, null, false, true],
            'cut short'                          => [100, 410, false, false],
        ];
    }

    #[DataProvider('lists')]
    public function testTheGateIsToldHowFarTheListCanBeReliedOn(int $listed, ?int $lastGood, bool $clean, bool $addNew): void
    {
        self::index($listed, $lastGood);

        self::assertSame([[self::CHAIN, $listed, $clean, $addNew, self::RUN_AT]], \IndexRunRecorder::callsOf('solanaGate.pass'));
        self::assertSame([$listed - 1], \IndexRunRecorder::callsOf('validators.bulkUpsert'));
    }

    /** The baseline counts what was listed; stamps and pages follow what was let through. */
    public function testOnlyWhatWasLetThroughIsStampedAndTheQuestionsComeLast(): void
    {
        self::index(400, 410);

        self::assertSame([[self::CHAIN, 399, self::RUN_AT]], \IndexRunRecorder::callsOf('validators.markIndexed'));
        self::assertSame(400, \IndexRunRecorder::$options['bcc_onchain_indexer_stats']['chain']['last_good_total'] ?? null);

        $steps = ['solanaGate.pass', 'validators.bulkUpsert', 'validators.markIndexed', 'solanaGate.settle'];
        self::assertSame($steps, array_values(array_intersect(array_column(\IndexRunRecorder::$calls, 0), $steps)));
    }

    /** @return array<string, array{bool}> */
    public static function brake(): array
    {
        return ['the brake is on' => [true], 'the brake is off' => [false]];
    }

    /** What the brake stops is listed, only not stamped: nobody is retired for that. The run still counts. */
    #[DataProvider('brake')]
    public function testUnderTheBrakeNobodyIsRetired(bool $braked): void
    {
        \IndexRunRecorder::$gateBraked = $braked;
        $before = array_map(static fn (int $i): string => gmdate('Y-m-d H:i:s', (int) strtotime(self::RUN_AT . ' UTC') - $i * 4 * 3600), range(1, 17));
        \IndexRunRecorder::$options['bcc_onchain_validator_clean_runs'] = [self::CHAIN => $before];

        self::index(400, 410);

        self::assertCount($braked ? 0 : 1, \IndexRunRecorder::callsOf('validators.retireUnlisted'));
        self::assertSame(self::RUN_AT, \IndexRunRecorder::$options['bcc_onchain_validator_clean_runs'][self::CHAIN][0]);
    }

    public function testWithNoAnswerFromTheGateNothingIsWritten(): void
    {
        \IndexRunRecorder::$gateThrows = true;

        self::index(400, 410);

        foreach (['validators.bulkUpsert', 'validators.markIndexed', 'mintMissing', 'solanaGate.settle'] as $step) {
            self::assertSame([], \IndexRunRecorder::callsOf($step), $step);
        }
    }

    public function testOtherChainsHaveNoGate(): void
    {
        self::index(400, 410, 'cosmos');

        self::assertSame([], \IndexRunRecorder::callsOf('solanaGate.pass'));
        self::assertSame([400], \IndexRunRecorder::callsOf('validators.bulkUpsert'));
    }
}
