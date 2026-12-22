<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\NearFetcher;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ProviderOutcomeReceipt;
use BCC\Trust\Onchain\ValueObjects\ProviderFailureKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real fetcher, retry and breaker; only the HTTP wire and storage are fake. */
#[CoversClass(NearFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NearFetcherSnapshotTest extends TestCase
{
    private const CHAIN = 41;
    private const ENDPOINT = 'https://near-rpc.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/near-fetcher-wire-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
        // Enrichment also reads each pool's fee, which is NearRewardFeeTest's
        // subject. Spend the run's fee reads so these count list reads only.
        (new \ReflectionProperty(NearFetcher::class, 'feeReads'))->setValue(null, (new \ReflectionClassConstant(NearFetcher::class, 'FEE_READS_PER_RUN'))->getValue());
    }

    private static function fetcher(int $chain = self::CHAIN, string $endpoint = self::ENDPOINT): NearFetcher
    {
        return new NearFetcher((object) [
            'id' => $chain,
            'slug' => 'near',
            'name' => 'NEAR',
            'chain_type' => 'near',
            'rpc_url' => $endpoint,
        ]);
    }

    /** @return array<string, mixed> */
    private static function validator(string $account, string $stake = '1000000000000000000000000'): array
    {
        return ['account_id' => $account, 'stake' => $stake, 'num_produced_blocks' => 9, 'num_expected_blocks' => 10];
    }

    /** @param mixed $validators
     *  @return array{code: int, body: string}
     */
    private static function snapshot(mixed $validators): array
    {
        return ['code' => 200, 'body' => (string) json_encode([
            'jsonrpc' => '2.0', 'id' => 'bcc', 'result' => ['current_validators' => $validators],
        ])];
    }

    private static function failures(): int
    {
        return (int) (\BccBreakerStore::$options['_bcc_cb_counter_' . self::CHAIN] ?? 0);
    }

    public function testEnrichmentReusesOneSnapshotAcrossFetcherInstances(): void
    {
        \BccWire::$always = self::snapshot([self::validator('alpha.poolv1.near'), self::validator('beta.poolv1.near')]);

        $first = self::fetcher()->enrich_validator('alpha.poolv1.near');
        $second = self::fetcher()->fetch_validator('beta.poolv1.near');

        self::assertSame('alpha.poolv1.near', $first['operator_address']);
        self::assertSame('beta.poolv1.near', $second['operator_address']);
        self::assertArrayNotHasKey('voting_power_rank', $first, 'one validator alone has no rank to report');
        self::assertArrayNotHasKey('voting_power_rank', $second);
        self::assertSame([self::ENDPOINT], \BccWire::$urls);
    }

    public function testOnlyTheWholeListCarriesAStakeRank(): void
    {
        \BccWire::$always = self::snapshot([
            self::validator('small.poolv1.near', '1000000000000000000000000'),
            self::validator('large.poolv1.near', '9000000000000000000000000'),
        ]);
        $fetcher = self::fetcher();

        $list = array_column($fetcher->fetch_all_validators(), 'voting_power_rank', 'operator_address');
        self::assertSame(['large.poolv1.near' => 1, 'small.poolv1.near' => 2], $list);

        foreach (['small.poolv1.near', 'large.poolv1.near'] as $account) {
            self::assertArrayNotHasKey('voting_power_rank', $fetcher->fetch_validator($account), $account);
            self::assertArrayNotHasKey('voting_power_rank', $fetcher->enrich_validator($account), $account);
        }
    }

    public function testUptimeIsRoundedDownSoAMissNeverReadsAsAll(): void
    {
        $rows = [];
        foreach (['nearly' => [99996, 100000], 'exact' => [29, 100], 'all' => [500, 500], 'none' => [0, 0]] as $name => [$made, $due]) {
            $rows[] = ['account_id' => $name, 'num_produced_blocks' => $made, 'num_expected_blocks' => $due] + self::validator($name);
        }
        \BccWire::$always = self::snapshot($rows);

        $uptime = array_column(self::fetcher()->fetch_all_validators(), 'uptime_30d', 'operator_address');

        self::assertSame(99.99, $uptime['nearly']);
        self::assertEquals(29, $uptime['exact'], 'an exact figure is not pushed down a step');
        self::assertEquals(100, $uptime['all']);
        self::assertNull($uptime['none'], 'nothing due is no figure, not 0');
    }

    /** Nothing due clears the figure of an earlier epoch; a count that is not there says nothing. */
    public function testOnlyACountOfZeroExpectedBlocksClearsTheStoredUptime(): void
    {
        $rows = [];
        foreach (['none-due' => [0, 0], 'missed-all' => [0, 40], 'signed-all' => [40, 40], 'null-count' => [0, null], 'text-count' => [0, '']] as $name => [$made, $due]) {
            $rows[] = ['account_id' => $name, 'num_produced_blocks' => $made, 'num_expected_blocks' => $due] + self::validator($name);
        }
        $bare = self::validator('no-count');
        unset($bare['num_expected_blocks']);
        $rows[] = $bare;
        \BccWire::$always = self::snapshot($rows);

        $clears = [];
        foreach (self::fetcher()->fetch_all_validators() as $row) {
            if (array_key_exists('uptime_clear', $row)) {
                $clears[$row['operator_address']] = $row['uptime_clear'];
            }
        }

        self::assertSame(['none-due' => true], $clears);
        self::assertTrue(self::fetcher()->enrich_validator('none-due')['uptime_clear'], 'the hourly read, which writes the figure, carries it too');
    }

    public function testSnapshotIsScopedToBothChainAndConfiguredEndpoint(): void
    {
        \BccWire::$always = self::snapshot([self::validator('alpha.poolv1.near')]);

        self::fetcher()->enrich_validator('alpha.poolv1.near');
        self::fetcher(self::CHAIN, 'https://another-near.example.test')->enrich_validator('alpha.poolv1.near');
        self::fetcher(self::CHAIN + 1)->enrich_validator('alpha.poolv1.near');

        self::assertCount(3, \BccWire::$urls);
    }

    public function testRateLimitIsDeferredForTheProcessAndChargedOnlyOnce(): void
    {
        \BccWire::$always = ['code' => 429, 'body' => '', 'headers' => ['retry-after' => '60']];
        $first = self::fetcher();
        $second = self::fetcher();

        self::assertSame([], $first->enrich_validator('alpha.poolv1.near'));
        self::assertSame([], $second->enrich_validator('beta.poolv1.near'));

        self::assertSame('HTTP 429 for validators', $first->last_fetch_error());
        self::assertSame($first->last_fetch_error(), $second->last_fetch_error());
        self::assertCount(1, \BccWire::$urls);
        self::assertSame(1, self::failures());
        self::assertSame([], \BccWire::$sleeps);
    }

    public function testCachedSuccessDoesNotClearANewerBreakerFailure(): void
    {
        \BccWire::$always = self::snapshot([self::validator('alpha.poolv1.near')]);
        self::fetcher()->enrich_validator('alpha.poolv1.near');
        OnchainCircuitBreaker::recordFailure(self::CHAIN, ProviderFailureKind::RATE_LIMITED);

        self::assertNotEmpty(self::fetcher()->enrich_validator('alpha.poolv1.near'));
        self::assertSame(1, self::failures());
        self::assertCount(1, \BccWire::$urls);
    }

    public function testEveryBulkFetchIsFreshEvenWithoutAReceipt(): void
    {
        \BccWire::$queue = [
            self::snapshot([self::validator('alpha.poolv1.near')]),
            self::snapshot([self::validator('beta.poolv1.near')]),
            self::snapshot([self::validator('gamma.poolv1.near')]),
        ];
        $fetcher = self::fetcher();
        $fetcher->enrich_validator('alpha.poolv1.near');

        self::assertSame('beta.poolv1.near', $fetcher->fetch_all_validators()[0]['operator_address']);
        self::assertSame('gamma.poolv1.near', $fetcher->fetch_all_validators()[0]['operator_address']);
        self::assertCount(3, \BccWire::$urls);
    }

    public function testFreshBulkFailureReplacesEnrichmentSnapshotAndKeepsItsOwnReceipt(): void
    {
        \BccWire::$queue = [self::snapshot([self::validator('alpha.poolv1.near')]), ['code' => 429, 'body' => '']];
        $fetcher = self::fetcher();
        $fetcher->enrich_validator('alpha.poolv1.near');
        $receipt = new ProviderOutcomeReceipt();

        self::assertSame([], $fetcher->fetch_all_validators($receipt));
        self::assertSame(ProviderOutcomeReceipt::FAILURE, $receipt->lastOutcome());
        self::assertSame(1, $receipt->failureCharges());
        self::assertFalse($receipt->domainMayCharge());
        $next = self::fetcher();
        self::assertSame([], $next->enrich_validator('alpha.poolv1.near'));
        self::assertSame('HTTP 429 for validators', $next->last_fetch_error());
        self::assertCount(2, \BccWire::$urls);
        self::assertSame(1, self::failures());
    }

    public function testFreshBulkSuccessClearsFailureAndRefreshesTheEnrichmentSnapshot(): void
    {
        \BccWire::$queue = [['code' => 429, 'body' => ''], self::snapshot([self::validator('alpha.poolv1.near')])];
        $fetcher = self::fetcher();
        $fetcher->enrich_validator('alpha.poolv1.near');
        $waiting = self::fetcher();
        self::assertSame([], $waiting->enrich_validator('alpha.poolv1.near'));
        self::assertNotNull($waiting->last_fetch_error());
        $receipt = new ProviderOutcomeReceipt();

        self::assertNotEmpty($fetcher->fetch_all_validators($receipt));
        self::assertNull($fetcher->last_fetch_error());
        self::assertSame(ProviderOutcomeReceipt::SUCCESS, $receipt->lastOutcome());
        self::assertSame(1, $receipt->successCredits());
        self::assertSame(0, $receipt->failureCharges());
        self::assertNotEmpty($waiting->enrich_validator('alpha.poolv1.near'));
        self::assertNull($waiting->last_fetch_error());
        self::assertCount(2, \BccWire::$urls);
    }

    public function testAValidEmptySnapshotIsCachedWithoutAnError(): void
    {
        \BccWire::$always = self::snapshot([]);
        $first = self::fetcher();
        $second = self::fetcher();

        self::assertSame([], $first->enrich_validator('alpha.poolv1.near'));
        self::assertSame([], $second->enrich_validator('beta.poolv1.near'));
        self::assertNull($first->last_fetch_error());
        self::assertNull($second->last_fetch_error());
        self::assertCount(1, \BccWire::$urls);
    }

    public function testAnAccountAbsentFromAReadableSnapshotIsNotAProviderFailure(): void
    {
        \BccWire::$always = self::snapshot([self::validator('alpha.poolv1.near')]);
        $fetcher = self::fetcher();

        self::assertSame([], $fetcher->fetch_validator('missing.poolv1.near'));
        self::assertNull($fetcher->last_fetch_error());
        self::assertNotEmpty($fetcher->fetch_validator('alpha.poolv1.near'));
        self::assertCount(1, \BccWire::$urls);
    }

    /** @return iterable<string, array{array{code: int, body: string}}> */
    public static function unreadableSnapshots(): iterable
    {
        yield 'not JSON' => [['code' => 200, 'body' => 'not JSON']];
        yield 'RPC error' => [['code' => 200, 'body' => '{"error":{"message":"provider detail"}}']];
        yield 'non-array result' => [['code' => 200, 'body' => '{"result":"not a result"}']];
        yield 'missing current set' => [['code' => 200, 'body' => '{"result":{}}']];
        yield 'non-list current set' => [self::snapshot(['key' => self::validator('alpha.poolv1.near')])];
        yield 'unreadable row' => [self::snapshot([self::validator('alpha.poolv1.near'), ['stake' => '10']])];
    }

    #[DataProvider('unreadableSnapshots')]
    public function testUnreadableSnapshotFailureIsReusedWithoutAnotherWireCall(array $response): void
    {
        \BccWire::$always = $response;
        $first = self::fetcher();
        $second = self::fetcher();

        self::assertSame([], $first->enrich_validator('alpha.poolv1.near'));
        self::assertNotNull($first->last_fetch_error());
        self::assertStringNotContainsString('provider detail', $first->last_fetch_error());
        self::assertSame([], $second->enrich_validator('beta.poolv1.near'));
        self::assertSame($first->last_fetch_error(), $second->last_fetch_error());
        self::assertCount(1, \BccWire::$urls);
    }

    public function testTransportErrorsExposeOnlyABoundedErrorAndResetAfterAValidEmptyFetch(): void
    {
        \BccWire::$always = new \WP_Error('http_request_failed', 'Transport failed for https://example.test/?token=test-only-detail');
        $fetcher = self::fetcher();

        self::assertSame([], $fetcher->enrich_validator('alpha.poolv1.near'));
        self::assertSame('Transport error for validators', $fetcher->last_fetch_error());
        self::assertStringNotContainsString('test-only-detail', $fetcher->last_fetch_error());
        $attempts = count(\BccWire::$urls);
        $next = self::fetcher();
        self::assertSame([], $next->enrich_validator('beta.poolv1.near'));
        self::assertSame($fetcher->last_fetch_error(), $next->last_fetch_error());
        self::assertCount($attempts, \BccWire::$urls);
        self::assertSame(1, self::failures());
        \BccWire::$always = self::snapshot([]);

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNull($fetcher->last_fetch_error());
    }
}
