<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * THE INVARIANT: a Cosmos validator's delegator count comes due from the
 * moment the COUNT was last read, and from nothing else.
 *
 * ── THE DEFECT THIS PINS ────────────────────────────────────────────────
 * `enrich_validator()` aged the count from the row's `fetched_at`. That column
 * is re-stamped by every enrichment, by the index sweep (on every changed row
 * and on every unchanged row older than 6 h) and by upsert(), so once a count
 * held a value its age never reached the 5-9 day window and it was never read
 * again. The count now carries its own clock, `delegator_count_at`, which the
 * repository moves only when the fetcher reports `delegator_count_read`.
 *
 * ⚠ THE FIXTURE IS NOT THE PROOF OF THE PIPELINE. These rows are hand-built,
 * so they can only show what the fetcher does GIVEN a clock. That the sweep
 * and the enrichment writer move `fetched_at` and leave the clock alone is
 * pinned against the real table in
 * {@see \BCC\Trust\Tests\Integration\ValidatorDelegatorCountClockIntegrationTest}.
 *
 * Only the wire is scripted: the fetcher, the retry loop and the count parsing
 * are the real ones.
 */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosDelegatorCountClockTest extends TestCase
{
    private const CHAIN   = 93;
    private const VALOPER = 'cosmosvaloper1testtesttesttesttesttesttesttesttest';
    private const STORED  = 4321;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enumeration-real-transport-stubs.php';

        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    private function fetcher(): CosmosFetcher
    {
        return new CosmosFetcher((object) [
            'id'         => self::CHAIN,
            'slug'       => 'testchain',
            'chain_type' => 'cosmos',
            'rest_url'   => 'https://lcd.test',
            'rpc_url'    => '',
            'is_active'  => 1,
            'decimals'   => 6,
        ]);
    }

    /**
     * The chain answers the bonded set with this validator, and the
     * delegations read with `$delegations` (a wire answer, or the total).
     *
     * @param array{code: int, body: string}|\WP_Error|int $delegations
     */
    private function arm(array|\WP_Error|int $delegations): void
    {
        $validator = [
            'operator_address' => self::VALOPER,
            'tokens'           => '1000000000',
            'status'           => 'BOND_STATUS_BONDED',
            'jailed'           => false,
            'description'      => ['moniker' => 'clock'],
            'commission'       => ['commission_rates' => ['rate' => '0.05']],
        ];

        \BccWire::$routes = [
            ['/delegations', is_int($delegations)
                ? ['code' => 200, 'body' => (string) json_encode(['pagination' => ['total' => (string) $delegations]])]
                : $delegations],
            ['/cosmos/staking/v1beta1/validators', [
                'code' => 200,
                'body' => (string) json_encode(['validators' => [$validator], 'pagination' => ['next_key' => null]]),
            ]],
        ];
        \BccWire::$always = ['code' => 200, 'body' => '{}'];
    }

    /**
     * A stored row whose OTHER data is fresh, so the only thing under test is
     * the count's clock. `fetched_at` is deliberately NOW: it is what the index
     * sweep leaves on every row it passes over.
     */
    private function row(?int $count, ?string $countReadAt): object
    {
        return (object) [
            'fetched_at'         => gmdate('Y-m-d H:i:s'),
            'total_stake'        => 1000.0,
            'self_stake'         => 5.0,
            'uptime_30d'         => 99.5,
            'delegator_count'    => $count === null ? null : (string) $count,
            'delegator_count_at' => $countReadAt,
        ];
    }

    private static function ago(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() - $seconds);
    }

    private function delegationsRequests(): int
    {
        return count(array_filter(\BccWire::$urls, static fn (string $u): bool => str_contains($u, '/delegations')));
    }

    /**
     * THE CENTRAL CLAIM. The sweep has just stamped `fetched_at`; the count was
     * last READ ten days ago. It is due and is read. On the old code the fresh
     * `fetched_at` made it skip, for ever.
     */
    public function testACountReadTenDaysAgoIsReadAgainWhateverTheRowStampSays(): void
    {
        $this->arm(5000);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS)));

        self::assertSame(5000, $out['delegator_count']);
        self::assertTrue($out['delegator_count_read']);
        self::assertSame(1, $this->delegationsRequests());
    }

    /** A count that has never carried a clock (every row at deploy) is due. */
    public function testACountWithNoClockIsDue(): void
    {
        $this->arm(5000);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, null));

        self::assertSame(5000, $out['delegator_count']);
        self::assertTrue($out['delegator_count_read']);
        self::assertSame(1, $this->delegationsRequests());
    }

    /** A count read an hour ago is not read again: the window still applies. */
    public function testACountReadAnHourAgoIsLeftAlone(): void
    {
        $this->arm(5000);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(HOUR_IN_SECONDS)));

        self::assertSame(self::STORED, $out['delegator_count']);
        self::assertFalse($out['delegator_count_read'], 'a skipped read must not move the clock');
        self::assertSame(0, $this->delegationsRequests(), 'no request for a fresh count');
    }

    /**
     * A refused or failed read keeps the stored number AND reports "not read",
     * so the clock does not move and the count is still due next time.
     */
    public function testAFailedReadKeepsTheValueAndStaysDue(): void
    {
        $this->arm(['code' => 503, 'body' => '{"error":"busy"}']);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS)));

        self::assertSame(self::STORED, $out['delegator_count']);
        self::assertFalse($out['delegator_count_read'], 'a failed read must not move the clock');
        self::assertGreaterThanOrEqual(1, $this->delegationsRequests(), 'the read was attempted');
    }

    /** The same for a 200 that carries no usable total. */
    public function testAnAnswerWithNoTotalStaysDue(): void
    {
        $this->arm(['code' => 200, 'body' => '{"delegation_responses":[],"pagination":{"next_key":null}}']);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, null));

        self::assertSame(self::STORED, $out['delegator_count']);
        self::assertFalse($out['delegator_count_read']);
    }

    /** Anti-vacuity: the same fixture, same code, answers differently by clock. */
    public function testTheClockAloneDecides(): void
    {
        $this->arm(5000);
        $due = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS)));

        \BccWire::reset();
        $this->arm(5000);
        $fresh = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(60)));

        self::assertNotSame($due['delegator_count'], $fresh['delegator_count']);
    }

    /** A genuine zero is stored and is itself a successful read. */
    public function testAZeroTotalIsARead(): void
    {
        $this->arm(0);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, null));

        self::assertSame(0, $out['delegator_count']);
        self::assertTrue($out['delegator_count_read']);
    }

    /**
     * A stored 0 is "never fetched", so it is read even with a fresh clock.
     * Kept on purpose: a node that ignores `count_total` answers 200 with
     * total "0", which is stored as 0, and this repairs it at the next visit.
     */
    public function testAStoredZeroIsReadAgainWhateverItsClockSays(): void
    {
        $this->arm(5000);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(0, self::ago(60)));

        self::assertSame(5000, $out['delegator_count']);
        self::assertTrue($out['delegator_count_read']);
        self::assertSame(1, $this->delegationsRequests());
    }

    /** One attempt, not the transport's whole retry sequence. */
    public function testAFailingCountReadIsOneAttemptNotARetrySequence(): void
    {
        $this->arm(['code' => 503, 'body' => '{"error":"busy"}']);

        $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS)));

        self::assertSame(1, $this->delegationsRequests(), 'a 5xx on this optional read is not retried');
        self::assertSame([], \BccWire::$sleeps, 'and no backoff is slept');
    }

    /**
     * A provider that fails only this route: after the ceiling the count is not
     * tried again this run, so the run's time and the chain's breaker are safe.
     * The stored count is kept and the read is still due next run.
     */
    public function testFailedCountReadsStopAfterTheCeilingAndNeverTripTheBreaker(): void
    {
        $this->arm(['code' => 503, 'body' => '{"error":"busy"}']);
        $row = $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS));

        $outs = [];
        for ($i = 0; $i < 6; $i++) {
            $outs[] = $this->fetcher()->enrich_validator(self::VALOPER, $row);
        }

        self::assertSame(3, $this->delegationsRequests(), 'three failed reads, then no more this run');
        foreach ($outs as $out) {
            self::assertSame(self::STORED, $out['delegator_count'], 'the stored count is kept every time');
            self::assertFalse($out['delegator_count_read'], 'and stays due');
        }
        self::assertLessThan(5, \BccBreakerStore::counter(self::CHAIN) ?? 0, 'below the breaker threshold');
        self::assertSame(0, (int) (\BccBreakerStore::state(self::CHAIN)['opened_at'] ?? 0), 'the breaker is not open');

        $pause = array_filter(\BccBreakerStore::$log, static fn (string $l): bool => str_contains($l, 'count reads paused'));
        self::assertCount(1, $pause, 'logged once');
    }

    /** A read that works is not counted against the ceiling. */
    public function testSuccessfulReadsDoNotUseTheCeiling(): void
    {
        $this->arm(5000);

        for ($i = 0; $i < 6; $i++) {
            $this->fetcher()->enrich_validator(self::VALOPER, $this->row(self::STORED, self::ago(10 * DAY_IN_SECONDS)));
        }

        self::assertSame(6, $this->delegationsRequests());
    }
}
