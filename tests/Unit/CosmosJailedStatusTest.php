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
 * A validator whose own chain record says `jailed: true` is stored as
 * `jailed` by every path that writes a status: the first read, the
 * enrichment and the index run. Its bond status reads unbonding or unbonded,
 * the same as a validator that left the set by choice, so the bond status
 * alone cannot tell the two apart.
 *
 * Only the wire is scripted; the fetcher and the retry loop are the real ones.
 */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosJailedStatusTest extends TestCase
{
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
            'id'         => 93,
            'slug'       => 'testchain',
            'chain_type' => 'cosmos',
            'rest_url'   => 'https://lcd.test',
            'rpc_url'    => '',
            'is_active'  => 1,
            'decimals'   => 6,
        ]);
    }

    /**
     * The chain's record of the validator; `$flag` null leaves `jailed` out.
     *
     * @return array<string, mixed>
     */
    private static function record(string $bondStatus, bool|string|null $flag): array
    {
        $record = [
            'operator_address' => self::VALOPER,
            'tokens'           => '1000000000',
            'status'           => $bondStatus,
            'description'      => ['moniker' => 'node'],
            'commission'       => ['commission_rates' => ['rate' => '0.05']],
        ];
        if ($flag !== null) {
            $record['jailed'] = $flag;
        }

        return $record;
    }

    /**
     * The bonded list holds `$listed`; the validator's own address answers
     * `$single`. Routes match in order, so the single read comes first.
     *
     * @param list<array<string, mixed>> $listed
     * @param array<string, mixed>       $single
     */
    private function arm(array $listed, array $single): void
    {
        \BccWire::$routes = [
            ['/delegations', ['code' => 200, 'body' => (string) json_encode(['pagination' => ['total' => '7']])]],
            ['/cosmos/staking/v1beta1/validators/' . self::VALOPER, [
                'code' => 200,
                'body' => (string) json_encode(['validator' => $single]),
            ]],
            ['/cosmos/staking/v1beta1/validators', [
                'code' => 200,
                'body' => (string) json_encode(['validators' => $listed, 'pagination' => ['next_key' => null]]),
            ]],
        ];
        \BccWire::$always = ['code' => 200, 'body' => '{}'];
    }

    /** @return iterable<string, array{string, bool|string|null, string, int}> */
    public static function records(): iterable
    {
        yield 'jailed, unbonding'          => ['BOND_STATUS_UNBONDING', true, 'jailed', 1];
        yield 'jailed, unbonded'           => ['BOND_STATUS_UNBONDED', true, 'jailed', 1];
        yield 'jailed, still bonded'       => ['BOND_STATUS_BONDED', true, 'jailed', 1];
        yield 'jailed, unreadable bond'    => ['', true, 'jailed', 1];
        yield 'left by choice, unbonding'  => ['BOND_STATUS_UNBONDING', false, 'inactive', 0];
        yield 'left by choice, unbonded'   => ['BOND_STATUS_UNBONDED', false, 'inactive', 0];
        yield 'bonded'                     => ['BOND_STATUS_BONDED', false, 'active', 0];
        yield 'no flag, unbonded'          => ['BOND_STATUS_UNBONDED', null, 'inactive', 0];
        yield 'unreadable bond, no jail'   => ['', false, 'unknown', 0];
        yield 'a text flag is not a yes'   => ['BOND_STATUS_BONDED', 'false', 'active', 0];
    }

    #[DataProvider('records')]
    public function testTheFirstReadStoresIt(string $bond, bool|string|null $flag, string $status, int $count): void
    {
        $this->arm([], self::record($bond, $flag));

        $out = $this->fetcher()->fetch_validator(self::VALOPER);

        self::assertSame([$status, $count], [$out['status'], $out['jailed_count']]);
    }

    #[DataProvider('records')]
    public function testTheEnrichmentStoresIt(string $bond, bool|string|null $flag, string $status, int $count): void
    {
        $this->arm([], self::record($bond, $flag));

        $out = $this->fetcher()->enrich_validator(self::VALOPER, (object) [
            'fetched_at'         => gmdate('Y-m-d H:i:s'),
            'status'             => 'active',
            'total_stake'        => 1000.0,
            'self_stake'         => 5.0,
            'uptime_30d'         => 99.5,
            'delegator_count'    => '7',
            'delegator_count_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::assertSame([$status, $count], [$out['status'], $out['jailed_count']]);
    }

    /** A validator can be jailed and still in the bonded list until the block ends. */
    #[DataProvider('records')]
    public function testTheIndexRunStoresIt(string $bond, bool|string|null $flag, string $status, int $count): void
    {
        $this->arm([self::record($bond, $flag)], []);

        $rows = $this->fetcher()->fetch_all_validators();

        self::assertCount(1, $rows);
        self::assertSame([$status, $count], [$rows[0]['status'], $rows[0]['jailed_count']]);
    }
}
