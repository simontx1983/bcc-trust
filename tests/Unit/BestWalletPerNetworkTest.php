<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\BonusService;
use BCC\Trust\Onchain\Services\SignalScorer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's wallet points: an unused wallet brings none, and on each network
 * the best wallet counts.
 */
#[CoversClass(BonusService::class)]
#[CoversClass(SignalScorer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BestWalletPerNetworkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'ABSPATH'                        => sys_get_temp_dir() . '/',
            'BCC_ONCHAIN_MAX_AGE_SCORE'      => 8,
            'BCC_ONCHAIN_MAX_DEPTH_SCORE'    => 7,
            'BCC_ONCHAIN_MAX_CONTRACT_SCORE' => 4.8,
            'BCC_ONCHAIN_MAX_TOTAL_BONUS'    => 20,
        ] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }

    /** @return array<string, array{array<string, mixed>, float}> */
    public static function wallets(): array
    {
        $solana = ['raw_data' => ['contract_count_unsupported' => true]];

        return [
            'unused'                        => [['wallet_age_days' => 0, 'tx_count' => 0, 'contract_count' => 0], 0.0],
            'unused, Solana'                => [['wallet_age_days' => 0, 'tx_count' => 0, 'contract_count' => 0] + $solana, 0.0],
            'nothing read'                  => [[], 0.0],
            'old, but no transactions'      => [['wallet_age_days' => 2000, 'tx_count' => 0, 'contract_count' => 0], 0.0],
            'one transaction today'         => [['wallet_age_days' => 0, 'tx_count' => 1, 'contract_count' => 0], 0.6],
            'one transaction today, Solana' => [['wallet_age_days' => 0, 'tx_count' => 1, 'contract_count' => 0] + $solana, 0.4],
            'the most on Ethereum'          => [['wallet_age_days' => 1825, 'tx_count' => 1000, 'contract_count' => 10], 19.8],
        ];
    }

    /** @param array<string, mixed> $signals */
    #[DataProvider('wallets')]
    public function testAnUnusedWalletBringsNoPoints(array $signals, float $expected): void
    {
        $breakdown = SignalScorer::breakdown($signals);

        self::assertEqualsWithDelta($expected, SignalScorer::score($signals), 0.0001);
        self::assertEqualsWithDelta(
            $expected,
            $breakdown['age_score'] + $breakdown['depth_score'] + $breakdown['contract_score'],
            0.0001,
            'the parts say the same as the total'
        );
    }

    /** @return array<string, array{list<array<string, mixed>>, float}> */
    public static function members(): array
    {
        return [
            'no wallet'                       => [[], 0.0],
            'one wallet'                      => [[self::row('solana', 7.2)], 7.2],
            'only unused ones'                => [array_fill(0, 5, self::row('solana', 0.0)), 0.0],
            'two on one network'              => [[self::row('solana', 3.4), self::row('solana', 7.2)], 7.2],
            'the better one first'            => [[self::row('solana', 7.2), self::row('solana', 3.4)], 7.2],
            'one on each network'             => [[self::row('ethereum', 5.0), self::row('solana', 7.2)], 12.2],
            'two on each network'             => [[self::row('ethereum', 5.0), self::row('solana', 7.2), self::row('ethereum', 4.0), self::row('solana', 7.2)], 12.2],
            'the network in another spelling' => [[self::row('Solana', 3.0), self::row('solana', 2.0)], 3.0],
            'points as stored, in text'       => [[self::row('solana', '3.40'), self::row('solana', '10.20')], 10.2],
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    #[DataProvider('members')]
    public function testOnEachNetworkTheBestWalletCounts(array $rows, float $expected): void
    {
        self::assertEqualsWithDelta($expected, BonusService::walletBonus($rows), 0.0001);
    }

    /** @return array<string, mixed> */
    private static function row(string $chain, float|string $points): array
    {
        return ['chain' => $chain, 'score_contribution' => $points];
    }
}
