<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\TestCase;

/** An own stake of 0 replaces the stored amount; one that was not read leaves it. */
final class ValidatorOwnStakeZeroIntegrationTest extends TestCase
{
    private const ADDR = 'cosmosvaloper1ownstakezero00000000000000000000';

    private int $chainId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId, 'the chain registry must be seeded');
        $this->chainId = $chainId;
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $GLOBALS['wpdb']->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address = '" . self::ADDR . "'");
    }

    private function storedAfter(?float $ownStake): ?string
    {
        ValidatorRepository::enrichByOperator([
            'operator_address' => self::ADDR, 'chain_id' => $this->chainId, 'moniker' => 'Own stake', 'self_stake' => $ownStake,
        ], 3600);
        $wpdb  = $GLOBALS['wpdb'];
        $value = $wpdb->get_var('SELECT self_stake FROM `' . ValidatorRepository::table() . "` WHERE operator_address = '" . self::ADDR . "' LIMIT 1");
        self::assertSame('', (string) $wpdb->last_error);

        return $value === null ? null : (string) $value;
    }

    public function testZeroIsStoredAndNotReadIsNot(): void
    {
        ValidatorRepository::bulkUpsert([[
            'operator_address' => self::ADDR, 'chain_id' => $this->chainId, 'moniker' => 'Own stake', 'status' => 'active',
            'commission_rate' => 5.0, 'total_stake' => 100.0, 'jailed_count' => 0, 'voting_power_rank' => 1,
        ]], 3600);

        self::assertNull($this->storedAfter(null), 'never read stays unknown');
        self::assertSame('5.00000000', $this->storedAfter(5.0));
        self::assertSame('5.00000000', $this->storedAfter(null), 'not read: the amount stays');
        self::assertSame('0.00000000', $this->storedAfter(0.0), 'the chain said none');
        self::assertSame('0.00000000', $this->storedAfter(null));
    }
}
