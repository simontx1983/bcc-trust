<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\ThorchainFetcher;
use BCC\Trust\Onchain\Support\ApiRetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A THORChain address counts as a node only when the network reports it as
 * one. The real reader, with one queued answer on the wire.
 */
#[CoversClass(ThorchainFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ThorchainNodeStatusTest extends TestCase
{
    private const ADDRESS = 'thor1syntheticaddress0000000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/nft-indexer-stubs.php';
        ApiRetry::reset();
        \BCC\Core\Log\Logger::reset();
    }

    private static function thor(): ThorchainFetcher
    {
        return new ThorchainFetcher((object) [
            'id' => 31, 'slug' => 'thorchain', 'name' => 'THORChain', 'chain_type' => 'thorchain',
            'rest_url' => 'https://thornode.example',
        ]);
    }

    /** @param array<string, mixed> $over */
    private static function answer(array $over, int $code = 200): void
    {
        ApiRetry::$queue[] = ['code' => $code, 'body' => (string) json_encode($over + [
            'node_address'          => self::ADDRESS,
            'status'                => 'Active',
            'total_bond'            => '300000000',
            'node_operator_address' => 'thor1operator',
            'bond_providers'        => ['node_operator_fee' => '0', 'providers' => [['bond_address' => 'thor1operator', 'bond' => '100000000']]],
        ])];
    }

    /** The network's own record for an address without a node. */
    private static function noNode(string $address = self::ADDRESS): void
    {
        self::answer([
            'node_address' => $address, 'status' => 'Unknown', 'total_bond' => '0',
            'node_operator_address' => '', 'bond_providers' => ['node_operator_fee' => '0', 'providers' => null],
        ]);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function nodeStatuses(): iterable
    {
        yield 'Active'      => ['Active', 'active'];
        yield 'Ready'       => ['Ready', 'active'];
        yield 'Standby'     => ['Standby', 'inactive'];
        yield 'Whitelisted' => ['Whitelisted', 'inactive'];
        yield 'Disabled'    => ['Disabled', 'inactive'];
    }

    #[DataProvider('nodeStatuses')]
    public function testEveryStatusOfARealNodeIsRead(string $status, string $stored): void
    {
        self::answer(['status' => $status]);
        self::answer(['status' => $status]);

        $fetched  = self::thor()->fetch_validator(self::ADDRESS);
        $enriched = self::thor()->enrich_validator(self::ADDRESS);

        self::assertSame(self::ADDRESS, $fetched['operator_address']);
        self::assertSame($stored, $fetched['status']);
        self::assertSame(3.0, $fetched['total_stake']);
        self::assertSame($fetched, $enriched, 'the later reads map the same answer');
        self::assertArrayNotHasKey('voting_power_rank', $enriched, 'a rank is a position in the whole list');
        self::assertArrayNotHasKey('retired', $enriched);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function answersThatAreNoNode(): iterable
    {
        yield 'Unknown'               => [['status' => 'Unknown']];
        yield 'Unknown with a bond'   => [['status' => 'Unknown', 'total_bond' => '5']];
        yield 'a word not in the list' => [['status' => 'Paused']];
        yield 'another spelling'      => [['status' => 'active']];
        yield 'an empty status'       => [['status' => '']];
        yield 'no status'             => [['status' => null]];
        yield 'a status as a list'    => [['status' => ['Active']]];
        yield 'a status as a number'  => [['status' => 0]];
        yield 'a status that is true'  => [['status' => true]];
        yield 'an empty address'      => [['node_address' => '']];
        yield 'no address'            => [['node_address' => null]];
        yield 'an address as a list'  => [['node_address' => ['x']]];
        yield 'a node with another address' => [['node_address' => 'thor1another']];
    }

    /** @param array<string, mixed> $over */
    #[DataProvider('answersThatAreNoNode')]
    public function testAnythingElseIsNoValidator(array $over): void
    {
        self::answer($over);

        self::assertSame([], self::thor()->fetch_validator(self::ADDRESS));
    }

    public function testTheNetworksEmptyRecordIsNoValidator(): void
    {
        self::noNode();

        self::assertSame([], self::thor()->fetch_validator(self::ADDRESS));
    }

    public function testAStoredAddressWithoutANodeIsPassedOnAsRetiredWithoutFigures(): void
    {
        self::noNode();

        self::assertSame(
            ['operator_address' => self::ADDRESS, 'chain_id' => 31, 'retired' => true],
            self::thor()->enrich_validator(self::ADDRESS)
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: int}> */
    public static function readsThatSayNothing(): iterable
    {
        yield 'a refused request'          => [['status' => 'Unknown'], 503];
        yield 'another address'            => [['status' => 'Unknown', 'node_address' => 'thor1another'], 200];
        yield 'a node with another address' => [['node_address' => 'thor1another'], 200];
        yield 'Unknown without an address' => [['status' => 'Unknown', 'node_address' => null], 200];
        yield 'a word not in the list'     => [['status' => 'Paused'], 200];
        yield 'no status'                  => [['status' => null], 200];
    }

    /** @param array<string, mixed> $over */
    #[DataProvider('readsThatSayNothing')]
    public function testAReadThatSaysNothingStaysAFailure(array $over, int $code): void
    {
        self::answer($over, $code);

        self::assertSame([], self::thor()->enrich_validator(self::ADDRESS));
    }

    public function testAnAddressInCapitalsIsTheSameAddress(): void
    {
        $capitals = strtoupper(self::ADDRESS);
        self::answer([]);
        self::answer([]);
        self::noNode();

        self::assertSame(self::ADDRESS, self::thor()->fetch_validator($capitals)['operator_address'] ?? null);
        self::assertSame(self::ADDRESS, self::thor()->enrich_validator($capitals)['operator_address'] ?? null);
        self::assertTrue(self::thor()->enrich_validator($capitals)['retired'] ?? false);
    }

    /** The list follows the same rule, and a word we don't know drops nobody. */
    public function testTheNodeListLeavesOutARecordThatIsNoNode(): void
    {
        $item = static fn (string $address, string $status): array => [
            'node_address' => $address, 'status' => $status, 'total_bond' => '300000000',
            'node_operator_address' => 'thor1operator',
            'bond_providers' => ['node_operator_fee' => '0', 'providers' => []],
        ];
        ApiRetry::$queue[] = ['code' => 200, 'body' => (string) json_encode([
            $item('thor1active', 'Active'), $item('thor1none', 'Unknown'), $item('thor1gone', 'Disabled'), $item('thor1new', 'Paused'),
        ])];

        self::assertSame(['thor1active', 'thor1new'], array_column(self::thor()->fetch_all_validators(), 'operator_address'));
    }

    public function testALaterReadAsksTheNetworkOnce(): void
    {
        self::noNode();
        self::answer([]);

        self::assertTrue(self::thor()->enrich_validator(self::ADDRESS)['retired'] ?? false);
        self::assertCount(1, ApiRetry::$queue, 'the second answer is still waiting');
    }
}
