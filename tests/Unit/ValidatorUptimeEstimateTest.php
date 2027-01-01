<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\NearFetcher;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Solana validators carry no uptime figure.
 *
 * getVoteAccounts() says whether a validator is voting, not how much of its
 * time it was up. The mapping used to fill `uptime_30d` anyway, 99.0 for any
 * validator with recent credits and 0.0 for a delinquent one, which presented
 * a guess as a measurement. It now sends null, and `status` says active or
 * not.
 *
 * NEAR is the control: it measures uptime (blocks produced over blocks
 * expected) and must still send a value, so a mapping change that nulled
 * every chain would fail here.
 *
 * ⚠ Reflection on the private mapValidator() is deliberate. Both
 * mappings are pure; reaching them through the RPC would need a stubbed
 * transport that has nothing to do with what is pinned here.
 */
#[CoversClass(SolanaFetcher::class)]
#[CoversClass(NearFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorUptimeEstimateTest extends TestCase
{
    private const NODE = 'NodePubkey1111111111111111111111111111111111';

    /**
     * A full chain row, as the fetchers' constructors type it.
     *
     * @return object{id: string, slug: string, name: string, chain_type: string, chain_id_hex: string|null, rpc_url: string|null, rest_url: string|null, explorer_url: string|null, native_token: string|null, decimals: string, bech32_prefix: string|null, icon_url: string|null, color: string|null, marketplace_template: string|null, description: string|null, is_testnet: string, is_active: string, bcc_supports_nft_collections: string, manual_collection_discovery_enabled: string, created_at: string}
     */
    private static function chainRow(int $id, string $slug, string $name): object
    {
        return (object) [
            'id' => (string) $id, 'slug' => $slug, 'name' => $name, 'chain_type' => $slug,
            'chain_id_hex' => null, 'rpc_url' => 'https://rpc.example.test', 'rest_url' => null,
            'explorer_url' => null, 'native_token' => null, 'decimals' => '9', 'bech32_prefix' => null,
            'icon_url' => null, 'color' => null, 'marketplace_template' => null, 'description' => null,
            'is_testnet' => '0', 'is_active' => '1', 'bcc_supports_nft_collections' => '0',
            'manual_collection_discovery_enabled' => '0', 'created_at' => '2026-01-01 00:00:00',
        ];
    }

    /**
     * @param array<string, mixed> $vote
     * @return array<string, mixed>
     */
    private static function solana(array $vote): array
    {
        $fetcher = new SolanaFetcher(self::chainRow(7, 'solana', 'Solana'));
        $m       = new \ReflectionMethod(SolanaFetcher::class, 'mapValidator');

        /** @var array<string, mixed> $row */
        $row = $m->invoke($fetcher, $vote, 0, null);
        return $row;
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function solanaVotes(): array
    {
        $credits = [[500, 9000, 8000], [501, 12000, 9000]];
        return [
            'voting recently (used to read 99.0)' => [
                ['nodePubkey' => self::NODE, 'activatedStake' => 5e12, 'commission' => 7, 'epochCredits' => $credits],
                'active',
            ],
            'delinquent (used to read 0.0)' => [
                ['nodePubkey' => self::NODE, 'activatedStake' => 5e12, 'commission' => 7, 'epochCredits' => $credits, '_delinquent' => true],
                'inactive',
            ],
            'no credits at all' => [
                ['nodePubkey' => self::NODE, 'activatedStake' => 5e12, 'commission' => 7, 'epochCredits' => []],
                'active',
            ],
        ];
    }

    /** @param array<string, mixed> $vote */
    #[DataProvider('solanaVotes')]
    public function testSolanaSendsNoUptime(array $vote, string $expectedStatus): void
    {
        $row = self::solana($vote);

        self::assertArrayHasKey('uptime_30d', $row, 'the key stays in the mapping so a reader sees an explicit null');
        self::assertNull($row['uptime_30d'], 'Solana must not send an estimated uptime');
        self::assertSame($expectedStatus, $row['status'], 'status still says active or not');
    }

    public function testTheRestOfTheSolanaMappingIsUnchanged(): void
    {
        $row = self::solana(['nodePubkey' => self::NODE, 'activatedStake' => 5e12, 'commission' => 7, 'epochCredits' => [[1, 2, 3]]]);

        self::assertSame(self::NODE, $row['operator_address']);
        self::assertSame(7, $row['chain_id'], 'chain id is taken from the chain row');
        self::assertEqualsWithDelta(7.0, $row['commission_rate'], 0.0001);
        self::assertEqualsWithDelta(5000.0, $row['total_stake'], 0.0001, 'lamports to SOL');
        self::assertSame(1, $row['voting_power_rank']);
    }

    public function testNearStillSendsItsMeasuredUptime(): void
    {
        $fetcher = new NearFetcher(self::chainRow(41, 'near', 'NEAR'));
        $m       = new \ReflectionMethod(NearFetcher::class, 'mapValidator');

        /** @var array<string, mixed> $row */
        $row = $m->invoke($fetcher, ['account_id' => 'alpha.poolv1.near', 'stake' => '1000000000000000000000000', 'num_produced_blocks' => 9, 'num_expected_blocks' => 10], 0, 10);

        self::assertEqualsWithDelta(90.0, $row['uptime_30d'], 0.0001, 'a chain that measures uptime still sends it');
    }
}
