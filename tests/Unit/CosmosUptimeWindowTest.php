<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * THE INVARIANT: a Cosmos signing figure is measured over the chain's own
 * block window, or it is not stated at all.
 *
 * ── THE DEFECT THIS PINS ────────────────────────────────────────────────
 * The figure was `1 - missed / 10000`, clamped to 0..100, whatever the chain's
 * `signed_blocks_window` really is. On a chain with a longer window it read too
 * low (and clamped to 0), on a shorter one too high. It was also aged from the
 * row's `fetched_at`, which every sweep re-stamps.
 *
 * Only the wire is scripted: the fetcher, the retry loop and the parsing are
 * the real ones.
 */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosUptimeWindowTest extends TestCase
{
    private const CHAIN   = 93;
    private const VALOPER = 'cosmosvaloper1testtesttesttesttesttesttesttesttest';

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
     * @param array<string, mixed> $body
     * @return array{code: int, body: string}
     */
    private static function ok(array $body): array
    {
        return ['code' => 200, 'body' => (string) json_encode($body)];
    }

    /** @return array{code: int, body: string} */
    private static function params(string $window): array
    {
        return self::ok(['params' => ['signed_blocks_window' => $window]]);
    }

    /** @return array{code: int, body: string} */
    private static function signing(string $offset, string $missed): array
    {
        return self::ok(['val_signing_info' => ['index_offset' => $offset, 'missed_blocks_counter' => $missed]]);
    }

    /**
     * @param array{code: int, body: string} $params
     * @param array{code: int, body: string} $signing
     */
    private function arm(
        array $params,
        array $signing,
        string $status = 'BOND_STATUS_BONDED',
        bool $jailed = false,
        string $operator = self::VALOPER,
        ?string $consensusKey = null
    ): void {
        $validator = [
            'operator_address' => $operator,
            'consensus_pubkey' => ['key' => $consensusKey ?? base64_encode(str_repeat('k', 32))],
            'tokens'           => '1000000000',
            'status'           => $status,
            'jailed'           => $jailed,
            'description'      => ['moniker' => 'window'],
            'commission'       => ['commission_rates' => ['rate' => '0.05']],
        ];

        \BccWire::$routes = [
            ['/slashing/v1beta1/params', $params],
            ['/slashing/v1beta1/signing_infos/', $signing],
            ['/validators/' . $operator, self::ok(['validator' => $validator])],
            ['/cosmos/staking/v1beta1/validators?', self::ok([
                'validators' => $status === 'BOND_STATUS_BONDED' && !$jailed ? [$validator] : [],
                'pagination' => ['next_key' => null],
            ])],
        ];
        \BccWire::$always = ['code' => 200, 'body' => '{}'];
    }

    /** A stored row whose sweep stamp is NOW and whose figure was read at $readAt. */
    private function row(?string $readAt): object
    {
        return (object) [
            'fetched_at'         => gmdate('Y-m-d H:i:s'),
            'total_stake'        => 1000.0,
            'self_stake'         => 5.0,
            'uptime_30d'         => '99.50',
            'uptime_at'          => $readAt,
            'delegator_count'    => '12',
            'delegator_count_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    private function requests(string $needle): int
    {
        return count(array_filter(\BccWire::$urls, static fn (string $u): bool => str_contains($u, $needle)));
    }

    /** @param array<string, mixed> $out */
    private static function assertNotLearned(array $out): void
    {
        foreach (['uptime_30d', 'uptime_window_blocks', 'uptime_missed_blocks', 'uptime_read', 'uptime_clear'] as $key) {
            self::assertArrayNotHasKey($key, $out);
        }
    }

    public function testTheChainsOwnWindowIsUsed(): void
    {
        // 20,000 missed of 80,000. Over an assumed 10,000 this clamped to 0.
        $this->arm(self::params('80000'), self::signing('5000000', '20000'));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertSame(75.0, (float) $out['uptime_30d']);
        self::assertSame(80000, $out['uptime_window_blocks']);
        self::assertSame(20000, $out['uptime_missed_blocks']);
        self::assertTrue($out['uptime_read']);
    }

    // A Cronos POS validator as its public LCD gave it, and the consensus and
    // account addresses that LCD answered for.
    private const CRO_OPERATOR  = 'crocncl1qvhu7slzcdf3rer07y3au2xwxkwugr77xsylxv';
    private const CRO_KEY       = 'HEE3jCwlaosm0iKqO2zYewI4ZC9acNYn6WUKzTag4wg=';
    private const CRO_CONSENSUS = 'crocnclcons16akkp0c6j4xds26v6n53k954fy0qtfwrd9ty7c';
    private const CRO_ACCOUNT   = 'cro1qvhu7slzcdf3rer07y3au2xwxkwugr779a8kys';

    public function testACronosValidatorIsReadUnderItsOwnPrefixes(): void
    {
        $this->arm(self::params('5000'), self::signing('23228222', '5'), operator: self::CRO_OPERATOR, consensusKey: self::CRO_KEY);

        // No stored row, so its self-delegation is read too.
        $out = $this->fetcher()->enrich_validator(self::CRO_OPERATOR, null);

        self::assertSame(99.9, $out['uptime_30d']);
        self::assertSame(1, $this->requests('/signing_infos/' . self::CRO_CONSENSUS));
        self::assertSame(1, $this->requests('/delegations/' . self::CRO_ACCOUNT), 'its own stake, read from its account');
    }

    public function testAnUnlistedOperatorPrefixIsNotGuessed(): void
    {
        $operator = \BCC\Core\Crypto\Bech32::encode('abcncl', str_repeat('a', 20));
        $this->arm(self::params('5000'), self::signing('23228222', '5'), operator: $operator, consensusKey: self::CRO_KEY);

        $out = $this->fetcher()->enrich_validator($operator, $this->row(null));

        self::assertNotLearned($out);
        self::assertSame(0, $this->requests('/signing_infos/'));
        self::assertNull($this->fetcher()->valoperToAccountAddress($operator));
    }

    public function testAValidatorThatHasNotCoveredTheWindowIsMeasuredOverItsBlocks(): void
    {
        $this->arm(self::params('10000'), self::signing('500', '50'));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertSame(90.0, (float) $out['uptime_30d']);
        self::assertSame(500, $out['uptime_window_blocks']);
    }

    public function testOneMissedBlockNeverReadsAsAHundred(): void
    {
        $this->arm(self::params('100000'), self::signing('5000000', '1'));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertSame(99.99, $out['uptime_30d']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unreadable(): array
    {
        $good = '{"params":{"signed_blocks_window":"10000"}}';
        $info = '{"val_signing_info":{"index_offset":"50000","missed_blocks_counter":"5"}}';

        return [
            'settings without a window'     => ['{"params":{}}', $info],
            'a zero window'                 => ['{"params":{"signed_blocks_window":"0"}}', $info],
            'a signing record with nothing' => [$good, '{}'],
            'no offset'                     => [$good, '{"val_signing_info":{"missed_blocks_counter":"5"}}'],
            'no missed counter'             => [$good, '{"val_signing_info":{"index_offset":"50000"}}'],
            'more missed than covered'      => [$good, '{"val_signing_info":{"index_offset":"50000","missed_blocks_counter":"10001"}}'],
        ];
    }

    #[DataProvider('unreadable')]
    public function testAnythingUnreadableStatesNothing(string $params, string $signing): void
    {
        $this->arm(['code' => 200, 'body' => $params], ['code' => 200, 'body' => $signing]);

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertNotLearned($out);
    }

    /** Without the window there is nothing to divide by, so the record is not asked for. */
    public function testNoWindowMeansNoSigningRequest(): void
    {
        $this->arm(['code' => 503, 'body' => '{}'], self::signing('50000', '5'));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertNotLearned($out);
        self::assertSame(1, $this->requests('/slashing/v1beta1/params'), 'one attempt, no retries');
        self::assertSame(0, $this->requests('/signing_infos/'));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function notSigning(): array
    {
        return [
            'jailed'    => ['BOND_STATUS_UNBONDING', true],
            'unbonded'  => ['BOND_STATUS_UNBONDED', false],
            'bonded but flagged jailed' => ['BOND_STATUS_BONDED', true],
        ];
    }

    /** Its counter is frozen, or reset to 0 by the jailing: nothing is measured. */
    #[DataProvider('notSigning')]
    public function testAValidatorThatIsNotSigningHasItsFigureCleared(string $status, bool $jailed): void
    {
        $this->arm(self::params('10000'), self::signing('0', '0'), $status, $jailed);

        // A figure read a minute ago is still cleared.
        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(gmdate('Y-m-d H:i:s')));

        self::assertTrue($out['uptime_clear']);
        self::assertArrayNotHasKey('uptime_30d', $out);
        self::assertSame(0, $this->requests('/slashing/'));
    }

    public function testACounterThatHasCoveredNoBlockClears(): void
    {
        $this->arm(self::params('10000'), self::signing('0', '0'));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(null));

        self::assertTrue($out['uptime_clear']);
        self::assertArrayNotHasKey('uptime_30d', $out);
    }

    /** The clock is the figure's own, not the row's sweep stamp. */
    public function testTheFiguresOwnClockDecidesWhenItIsReadAgain(): void
    {
        $this->arm(self::params('10000'), self::signing('50000', '5'));
        $old = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS)));

        self::assertTrue($old['uptime_read']);

        \BccWire::reset();
        $this->arm(self::params('10000'), self::signing('50000', '5'));
        $fresh = $this->fetcher()->enrich_validator(self::VALOPER, $this->row(gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)));

        self::assertNotLearned($fresh);
        self::assertSame(0, $this->requests('/slashing/'));
    }

    public function testTheWindowIsReadOnceAndCached(): void
    {
        $this->arm(self::params('30000'), self::signing('50000', '3'));
        $fetcher = $this->fetcher();

        $fetcher->enrich_validator(self::VALOPER, $this->row(null));
        $second = $fetcher->enrich_validator(self::VALOPER, $this->row(null));

        self::assertSame(30000, $second['uptime_window_blocks']);
        self::assertSame(1, $this->requests('/slashing/v1beta1/params'));
        self::assertSame(2, $this->requests('/signing_infos/'));
    }

    public function testFailingReadsStopAfterTheCeiling(): void
    {
        $this->arm(self::params('10000'), ['code' => 503, 'body' => '{}']);
        $fetcher = $this->fetcher();

        for ($i = 0; $i < 6; $i++) {
            self::assertNotLearned($fetcher->enrich_validator(self::VALOPER, $this->row(null)));
        }

        self::assertSame(2, $this->requests('/signing_infos/'), 'one attempt each, two in the run');
    }

    /** ⭐ Both optional routes failing together must not rest the chain. */
    public function testBothOptionalRoutesFailingStayBelowTheBreakerThreshold(): void
    {
        $this->arm(self::params('10000'), ['code' => 503, 'body' => '{}']);
        array_unshift(\BccWire::$routes, ['/delegations', ['code' => 503, 'body' => '{}']]);
        $fetcher = $this->fetcher();
        $row     = $this->row(null);
        $row->delegator_count_at = null; // due

        for ($i = 0; $i < 6; $i++) {
            $fetcher->enrich_validator(self::VALOPER, $row);
        }

        self::assertSame(2, $this->requests('/delegations'));
        self::assertSame(2, $this->requests('/signing_infos/'));
        self::assertLessThan(5, \BccBreakerStore::counter(self::CHAIN) ?? 0, 'below the breaker threshold');
        self::assertSame(0, (int) (\BccBreakerStore::state(self::CHAIN)['opened_at'] ?? 0), 'the breaker is not open');
    }

    /** A window the column cannot hold is refused, not cut down. */
    public function testAWindowTooLargeToStoreIsNotLearned(): void
    {
        $this->arm(self::params('4294967296'), self::signing('50000', '5'));

        self::assertNotLearned($this->fetcher()->enrich_validator(self::VALOPER, $this->row(null)));
        self::assertSame(0, $this->requests('/signing_infos/'));
    }

    /** The single-validator read (a claim or a manual refresh) follows the same rules. */
    public function testFetchValidatorUsesTheSameFigure(): void
    {
        $this->arm(self::params('20000'), self::signing('50000', '200'));

        $out = $this->fetcher()->fetch_validator(self::VALOPER);

        self::assertSame(99.0, (float) $out['uptime_30d']);
        self::assertSame(20000, $out['uptime_window_blocks']);
        self::assertSame(200, $out['uptime_missed_blocks']);
        self::assertTrue($out['uptime_read']);
    }
}
