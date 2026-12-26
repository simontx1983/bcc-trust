<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\SignalScorer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The points a wallet's counts give, step by step. */
#[CoversClass(SignalScorer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignalScorerPointsTest extends TestCase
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
            'new, 1 transaction'   => [self::counts(0, 1, 0), 0.6],
            '1 contract'           => [self::counts(0, 1, 1), 0.9],
            '2 contracts'          => [self::counts(0, 1, 2), 1.4],
            '3 contracts'          => [self::counts(0, 1, 3), 3.4],
            '5 contracts'          => [self::counts(0, 1, 5), 4.4],
            '10 contracts'         => [self::counts(0, 1, 10), 5.2],
            '20 contracts'         => [self::counts(0, 1, 20), 5.2],
            '19 transactions'      => [self::counts(0, 19, 0), 0.6],
            '20 transactions'      => [self::counts(0, 20, 0), 1.4],
            '100 transactions'     => [self::counts(0, 100, 0), 3.4],
            '500 transactions'     => [self::counts(0, 500, 0), 5.4],
            '1000 transactions'    => [self::counts(0, 1000, 0), 7.4],
            '180 days'             => [self::counts(180, 1, 0), 0.9],
            'one year'             => [self::counts(365, 1, 0), 2.4],
            'two years'            => [self::counts(730, 1, 0), 3.4],
            'three years'          => [self::counts(1095, 1, 0), 6.4],
            'five years'           => [self::counts(1825, 1, 0), 8.4],
            'the most on Ethereum' => [self::counts(1825, 1000, 10), 19.8],
            'the most on Solana'   => [self::counts(1825, 1000, 10) + $solana, 15.0],
            'stored as text'       => [self::counts(1825, 1000, 10) + ['raw_data' => '{"contract_count_unsupported":true}'], 15.0],
        ];
    }

    /** @param array<string, mixed> $signals */
    #[DataProvider('wallets')]
    public function testPoints(array $signals, float $expected): void
    {
        self::assertEqualsWithDelta($expected, SignalScorer::score($signals), 0.001);
    }

    /** @return array<string, int> */
    private static function counts(int $days, int $transactions, int $contracts): array
    {
        return ['wallet_age_days' => $days, 'tx_count' => $transactions, 'contract_count' => $contracts];
    }
}
