<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\EnrichmentScheduler;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * One chain whose server does not answer must not use up the hourly run that
 * reads every other chain. The scheduler, the fetchers, the retry code and the
 * breaker are the real ones; only the clock, the wire and the database are not.
 */
#[CoversClass(EnrichmentScheduler::class)]
#[CoversClass(ApiRetry::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EnrichmentDeadChainTest extends TestCase
{
    private const DEAD = 5;
    private const ROWS = 12;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enrichment-dead-server-stubs.php';
    }

    /** Ten chains with rows due; chain 5 is of the given type and does not answer these paths. */
    private static function tenChains(string $type = 'cosmos', ?string $deadPaths = '##'): void
    {
        $chains             = array_fill(1, 10, 'cosmos');
        $chains[self::DEAD] = $type;
        \DeadServerRun::start($chains, self::ROWS);
        if ($deadPaths !== null) {
            \DeadServerRun::$dead[self::DEAD] = $deadPaths;
        }
    }

    /** @return int seconds the run took */
    private static function runJob(): int
    {
        $from = \DeadServerRun::$now;
        EnrichmentScheduler::run();

        return (int) round(\DeadServerRun::$now - $from);
    }

    private static function readOnTheOthers(): int
    {
        return count(\DeadServerRun::$read) - \DeadServerRun::readOn(self::DEAD);
    }

    /** The wait for one dead chain: no more than its one row, whatever reads it. */
    #[DataProvider('chainTypes')]
    public function testADeadChainCostsTheRunOneRowsTimeAndTheOthersAreAllRead(string $type): void
    {
        self::tenChains($type, null);
        $healthy = self::runJob();

        self::tenChains($type);
        $took = self::runJob();

        self::assertSame(9 * self::ROWS, self::readOnTheOthers());
        self::assertSame([self::DEAD * 1000], \DeadServerRun::$failed, 'its other rows keep their place in the queue');
        self::assertLessThanOrEqual($healthy + EnrichmentScheduler::ROW_TIME_LIMIT, $took);
    }

    /** @return iterable<string, array{string}> */
    public static function chainTypes(): iterable
    {
        yield 'Cosmos' => ['cosmos'];
        yield 'THORChain' => ['thorchain'];
        yield 'Polkadot' => ['polkadot'];
        yield 'NEAR, read from one list' => ['near'];
        yield 'Solana, read from one list' => ['solana'];
    }

    /** The breaker cannot see this one: every good answer sets its count back to 0. */
    public function testAServerThatAnswersOnlySomeRequestsIsLeftAloneToo(): void
    {
        self::tenChains('cosmos', '#/delegations/#');
        $took = self::runJob();

        self::assertSame(9 * self::ROWS, self::readOnTheOthers());
        self::assertSame(1, \DeadServerRun::readOn(self::DEAD), 'the row itself was read, without its self-stake');
        self::assertLessThan(180, $took);
    }

    public function testTheChainIsSetAsideForThisRunOnlyAndTheLogNamesIt(): void
    {
        self::tenChains();
        self::runJob();
        self::assertCount(1, array_filter(
            \BccBreakerStore::$log,
            static fn (string $l): bool => str_starts_with($l, 'warning: [Enrichment] chain 5: one read took ')
        ));

        // An hour later the server is back.
        \DeadServerRun::nextRun();
        \DeadServerRun::$dead = [];
        \DeadServerRun::$now += 3600;
        self::runJob();

        self::assertSame(self::ROWS, \DeadServerRun::readOn(self::DEAD));
    }

    /** Slow is not dead: a chain that needs a few seconds a row keeps its turns. */
    public function testASlowChainThatAnswersKeepsItsTurns(): void
    {
        self::tenChains('cosmos', null);
        \DeadServerRun::$slow[self::DEAD] = 4.0;
        self::runJob();

        self::assertSame(self::ROWS, \DeadServerRun::readOn(self::DEAD));
    }

    /** Solana's list took long but came: its other rows are answered from it at once. */
    public function testASlowListThatArrivedServesAllItsRows(): void
    {
        self::tenChains('solana', null);
        \DeadServerRun::$listed[self::DEAD] = self::ROWS;
        foreach (\DeadServerRun::$due[self::DEAD] as $i => $row) {
            $row->operator_address = 'v' . self::DEAD . '-' . ($i + 1);
            $row->vote_account     = $row->operator_address . 'v';
        }
        \DeadServerRun::$slow[self::DEAD] = 25.0;
        self::runJob();

        self::assertSame(self::ROWS, \DeadServerRun::readOn(self::DEAD));
    }

    /** The logo comes from another server, so it says nothing about the chain's. */
    public function testASlowLogoDoesNotSetTheChainAside(): void
    {
        self::tenChains('cosmos', null);
        \DeadServerRun::$logoSeconds[self::DEAD] = 25;
        self::runJob();

        self::assertSame(self::ROWS, \DeadServerRun::readOn(self::DEAD));
    }

    public function testAHealthyRunReadsEveryRowInTheQueuesOrder(): void
    {
        self::tenChains('cosmos', null);
        self::runJob();

        $expected = [];
        for ($turn = 0; $turn < self::ROWS; $turn++) {
            for ($chain = 1; $chain <= 10; $chain++) {
                $expected[] = $chain * 1000 + $turn;
            }
        }
        self::assertSame($expected, array_keys(\DeadServerRun::$read));
        self::assertSame([], \DeadServerRun::$failed);
    }

    // ── The limit itself ────────────────────────────────────────────────

    /** The list gets two tries, the second cut to what is left; the row's next request is not sent. */
    public function testARequestThatNoLongerFitsIsNotSentAndNotCharged(): void
    {
        self::tenChains();
        self::runJob();

        $sent = \DeadServerRun::sentTo(self::DEAD);
        self::assertSame([15, 13], array_column($sent, 'timeout'));
        self::assertSame(['/cosmos/staking/v1beta1/validators'], array_values(array_unique(array_column($sent, 'path'))));
        self::assertSame(1, \BccBreakerStore::counter(self::DEAD), 'one failed request, one charge');
    }

    /** Control: nothing changes for a caller outside a limit. */
    public function testWithoutALimitARequestKeepsItsFourTries(): void
    {
        self::tenChains();
        self::ask();

        self::assertSame([15, 15, 15, 15], array_column(\DeadServerRun::$sent, 'timeout'));
    }

    /** One limit for all requests together, not one each. */
    public function testTheLimitIsSharedByEveryRequestInside(): void
    {
        self::tenChains();
        ApiRetry::within(30, static function (): void {
            self::ask();
            self::ask();
        });

        self::assertSame([15, 13], array_column(\DeadServerRun::$sent, 'timeout'));
    }

    public function testTheSoonestLimitWins(): void
    {
        self::tenChains();
        ApiRetry::within(10, static fn () => ApiRetry::within(100, self::ask(...)));
        self::assertSame([10], array_column(\DeadServerRun::$sent, 'timeout'), 'a wider limit inside');

        \DeadServerRun::$sent = [];
        ApiRetry::within(100, static fn () => ApiRetry::within(10, self::ask(...)));
        self::assertSame([10], array_column(\DeadServerRun::$sent, 'timeout'), 'a tighter limit inside');

        \DeadServerRun::$sent = [];
        ApiRetry::within(100, static fn () => self::ask(['deadline_at' => (int) \DeadServerRun::$now + 10]));
        self::assertSame([10], array_column(\DeadServerRun::$sent, 'timeout'), "the request's own deadline is sooner");

        \DeadServerRun::$sent = [];
        ApiRetry::within(10, static fn () => self::ask(['deadline_at' => (int) \DeadServerRun::$now + 100]));
        self::assertSame([10], array_column(\DeadServerRun::$sent, 'timeout'), "the request's own deadline is later");
    }

    public function testTheOuterLimitStillHoldsAfterAnInnerOneEnded(): void
    {
        self::tenChains();
        ApiRetry::within(10, static function (): void {
            ApiRetry::within(100, static fn () => null);
            self::ask();
        });

        self::assertSame([10], array_column(\DeadServerRun::$sent, 'timeout'));
    }

    /** A limit left behind would stop every later request of the process. */
    public function testTheLimitEndsWithTheCallEvenWhenItThrows(): void
    {
        self::tenChains();
        self::assertSame('answer', ApiRetry::within(10, static fn (): string => 'answer'));
        try {
            ApiRetry::within(10, static fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        self::ask();

        self::assertCount(4, \DeadServerRun::$sent);
    }

    public function testABatchObeysTheLimit(): void
    {
        self::tenChains();
        $ask = static fn (): array => ApiRetry::getBatchSameHost(['https://chain5.test/a'], ['timeout' => 15], ['chain_id' => self::DEAD]);

        ApiRetry::within(8, $ask);
        $refused = ApiRetry::within(4, $ask);

        self::assertSame([8], array_column(\DeadServerRun::$sent, 'timeout'));
        self::assertSame('deadline_exceeded', $refused[0]->get_error_code());
        self::assertSame(OnchainCircuitBreaker::PHASE_CLOSED, OnchainCircuitBreaker::phase(self::DEAD));
    }

    public function testARequestMadeWithoutTheGetAndPostHelpersObeysItToo(): void
    {
        self::tenChains();
        $answer = ApiRetry::within(4, static fn () => ApiRetry::request(static fn (): \WP_Error => new \WP_Error('sent')));

        self::assertSame('deadline_exceeded', $answer->get_error_code());
    }

    /** @param array<string, mixed> $options */
    private static function ask(array $options = []): void
    {
        ApiRetry::get('https://chain5.test/x', ['timeout' => 15], ['chain_id' => self::DEAD, 'label' => 'test'] + $options);
    }
}
