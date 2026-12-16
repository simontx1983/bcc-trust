<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\NearFetcher;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\ValueObjects\ProviderFailureKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * NEAR's validator list carries no fees; enrichment reads each staking pool's
 * `get_reward_fee_fraction`. Real fetcher, retry and breaker; only the HTTP
 * wire and storage are fake. Each test runs in its own process, so the
 * per-run bounds start at zero.
 */
#[CoversClass(NearFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NearRewardFeeTest extends TestCase
{
    private const CHAIN = 41;
    private const ENDPOINT = 'https://near-rpc.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/near-fetcher-wire-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    private static function fetcher(): NearFetcher
    {
        return new NearFetcher((object) [
            'id' => self::CHAIN, 'slug' => 'near', 'name' => 'NEAR', 'chain_type' => 'near', 'rpc_url' => self::ENDPOINT,
        ]);
    }

    /** @return array{code: int, body: string} */
    private static function ok(mixed $result): array
    {
        return ['code' => 200, 'body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => $result])];
    }

    /** @return array{code: int, body: string} The list of `$count` pools, p0 … */
    private static function pools(int $count): array
    {
        $list = [];
        for ($i = 0; $i < $count; $i++) {
            $list[] = ['account_id' => "p{$i}.poolv1.near", 'stake' => '1000000000000000000000000', 'num_produced_blocks' => 9, 'num_expected_blocks' => 10];
        }

        return self::ok(['current_validators' => $list]);
    }

    /** @return array{code: int, body: string} A view result: the JSON's bytes. */
    private static function view(string $json): array
    {
        return self::ok(['result' => array_values((array) unpack('C*', $json)), 'logs' => []]);
    }

    private static function feeReads(): int
    {
        return count(\BccWire::$urls) - 1; // the one list read
    }

    /** @return iterable<string, array{string, float}> */
    public static function fees(): iterable
    {
        yield 'ten percent' => ['{"numerator":10,"denominator":100}', 10.0];
        yield 'basis points' => ['{"numerator":500,"denominator":10000}', 5.0];
        yield 'no fee is a real zero' => ['{"numerator":0,"denominator":100}', 0.0];
        yield 'everything' => ['{"numerator":1,"denominator":1}', 100.0];
    }

    #[DataProvider('fees')]
    public function testEnrichmentAddsThePoolsFeeAsAPercent(string $json, float $percent): void
    {
        \BccWire::$queue = [self::pools(1), self::view($json)];

        $data = self::fetcher()->enrich_validator('p0.poolv1.near');

        self::assertArrayHasKey('commission_rate', $data);
        self::assertSame($percent, $data['commission_rate']);
        self::assertSame(1, self::feeReads());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'server error' => [['code' => 500, 'body' => '']];
        yield 'rate limited' => [['code' => 429, 'body' => '']];
        yield 'the account has no such method' => [['code' => 200, 'body' => '{"result":{"error":"MethodNotFound","logs":[]}}']];
        yield 'RPC error' => [['code' => 200, 'body' => '{"error":{"message":"provider detail"}}']];
        yield 'not JSON' => [['code' => 200, 'body' => 'not JSON']];
        yield 'zero denominator' => [self::view('{"numerator":1,"denominator":0}')];
        yield 'more than everything' => [self::view('{"numerator":101,"denominator":100}')];
        yield 'negative' => [self::view('{"numerator":-1,"denominator":100}')];
        yield 'strings, not numbers' => [self::view('{"numerator":"10","denominator":"100"}')];
        yield 'bytes out of range' => [self::ok(['result' => [123, 999]])];
    }

    #[DataProvider('unreadable')]
    public function testAFeeThatCannotBeReadLeavesTheKeyOutAndKeepsTheRow(mixed $response): void
    {
        \BccWire::$queue = [self::pools(1), $response];

        $data = self::fetcher()->enrich_validator('p0.poolv1.near');

        self::assertSame('p0.poolv1.near', $data['operator_address'] ?? null);
        self::assertArrayNotHasKey('commission_rate', $data, 'absent, so the stored fee is kept');
        self::assertSame(1, self::feeReads(), 'one attempt, no retry');
        self::assertSame([], \BccWire::$sleeps);
    }

    public function testOnlyEnrichmentReadsTheFeeAndTheListCarriesNone(): void
    {
        \BccWire::$always = self::pools(2);

        $fetcher = self::fetcher();
        foreach ($fetcher->fetch_all_validators() as $row) {
            self::assertArrayNotHasKey('commission_rate', $row);
        }
        self::assertArrayNotHasKey('commission_rate', $fetcher->fetch_validator('p0.poolv1.near'));
        self::assertCount(1, \BccWire::$urls);
    }

    public function testARateLimitEndsTheRunsFeeReads(): void
    {
        \BccWire::$queue = [self::pools(3), ['code' => 429, 'body' => '']];
        \BccWire::$always = self::view('{"numerator":1,"denominator":100}');
        $fetcher = self::fetcher();

        foreach (['p0', 'p1', 'p2'] as $pool) {
            $data = $fetcher->enrich_validator("{$pool}.poolv1.near");
            self::assertNotSame([], $data, 'the rest of the row is still served');
            self::assertArrayNotHasKey('commission_rate', $data);
        }
        self::assertSame(1, self::feeReads());
    }

    public function testThreeFailuresInARowEndTheRunsFeeReadsAndASuccessResetsTheCount(): void
    {
        $bad  = ['code' => 500, 'body' => ''];
        $good = self::view('{"numerator":1,"denominator":100}');
        // Two failures, a success, then three failures: the sixth read is the last.
        \BccWire::$queue  = [self::pools(9), $bad, $bad, $good, $bad, $bad, $bad];
        \BccWire::$always = $good;
        $fetcher = self::fetcher();

        for ($i = 0; $i < 9; $i++) {
            // The breaker has its own threshold; this test is about the run's.
            \BccBreakerStore::reset();
            $fetcher->enrich_validator("p{$i}.poolv1.near");
        }

        self::assertSame(6, self::feeReads());
    }

    public function testOnlyAPoolThatAnsweredIsMarkedAsRead(): void
    {
        \BccWire::$queue = [
            self::pools(3),
            self::view('{"numerator":1,"denominator":100}'),
            self::view('"not a fraction"'),
            ['code' => 500, 'body' => ''],
        ];

        $marked = [];
        for ($i = 0; $i < 3; $i++) {
            \BccBreakerStore::reset();
            $marked[] = self::fetcher()->enrich_validator("p{$i}.poolv1.near")['commission_read'] ?? false;
        }

        self::assertSame([true, true, false], $marked);
    }

    public function testARunReadsAtMostAHundredFees(): void
    {
        \BccWire::$queue  = [self::pools(110)];
        \BccWire::$always = self::view('{"numerator":1,"denominator":100}');

        $with = 0;
        for ($i = 0; $i < 110; $i++) {
            $with += isset(self::fetcher()->enrich_validator("p{$i}.poolv1.near")['commission_rate']) ? 1 : 0;
        }

        self::assertSame(100, $with);
        self::assertSame(100, self::feeReads());
    }

    public function testASlowRunStopsReadingFeesOnceItsSecondsAreSpent(): void
    {
        \BccWire::$queue  = [self::pools(2)];
        \BccWire::$always = self::view('{"numerator":1,"denominator":100}');
        $spent = new \ReflectionProperty(NearFetcher::class, 'feeSeconds');

        $spent->setValue(null, 29.0);
        self::assertArrayHasKey('commission_rate', self::fetcher()->enrich_validator('p0.poolv1.near'), 'the control: budget left');
        self::assertGreaterThan(29.0, $spent->getValue(), 'the read is timed');

        $spent->setValue(null, 30.0);
        self::assertArrayNotHasKey('commission_rate', self::fetcher()->enrich_validator('p1.poolv1.near'));
        self::assertSame(1, self::feeReads());
    }

    public function testARestingBreakerMeansNoFeeRead(): void
    {
        \BccWire::$queue  = [self::pools(1)];
        \BccWire::$always = self::view('{"numerator":1,"denominator":100}');
        $fetcher = self::fetcher();
        self::assertNotSame([], $fetcher->fetch_validator('p0.poolv1.near')); // the list, before the outage
        for ($i = 0; $i < 20; $i++) {
            OnchainCircuitBreaker::recordFailure(self::CHAIN, ProviderFailureKind::RATE_LIMITED);
        }
        self::assertTrue(OnchainCircuitBreaker::isResting(self::CHAIN), 'the control: the breaker is resting');

        self::assertArrayNotHasKey('commission_rate', $fetcher->enrich_validator('p0.poolv1.near'));
        self::assertSame(0, self::feeReads());
    }
}
