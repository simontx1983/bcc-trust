<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * `keep_moniker`: a fetcher whose names could not be read this run (Solana) asks
 * for a stored moniker to be left exactly as it is, against the REAL table.
 *
 *   - bulkUpsert(): a kept moniker is neither compared nor rewritten, a row that
 *     is otherwise unchanged stays "unchanged", and a name containing `%` or a
 *     quote survives the write byte for byte;
 *   - without the flag the chain's answer wins (an operator removing a name);
 *   - a NEW row still starts from the moniker it carries;
 *   - upsert() (the wallet-link seed) honours the flag for an existing row;
 *   - enrichByOperator() (the enrichment run) honours it too.
 */
#[Group('integration')]
#[Group('mariadb')]
final class ValidatorMonikerKeepIntegrationTest extends TestCase
{
    private const CHAIN = 990002; // a chain id no fixture elsewhere uses

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function incoming(string $addr, string $moniker, bool $keep = false, float $stake = 100.0): array
    {
        return [
            'operator_address'  => $addr,
            'chain_id'          => self::CHAIN,
            'moniker'           => $moniker,
            'status'            => 'active',
            'commission_rate'   => 5.0,
            'total_stake'       => $stake,
            'jailed_count'      => 0,
            'voting_power_rank' => 1,
            'keep_moniker'      => $keep,
        ];
    }

    private function moniker(string $addr): ?string
    {
        global $wpdb;
        $v = $wpdb->get_var($wpdb->prepare(
            'SELECT moniker FROM `' . $this->table() . '` WHERE chain_id = %d AND operator_address = %s LIMIT 1',
            self::CHAIN,
            $addr
        ));
        self::assertSame('', (string) $wpdb->last_error);

        return $v === null ? null : (string) $v;
    }

    public function testAFailedNamesReadNeverBlanksAStoredName(): void
    {
        ValidatorRepository::bulkUpsert([$this->incoming('keepA', 'Alpha Staking')], 3600);
        self::assertSame('Alpha Staking', $this->moniker('keepA'));

        $stats = ValidatorRepository::bulkUpsert([$this->incoming('keepA', 'keepA...', true)], 3600);

        self::assertSame('Alpha Staking', $this->moniker('keepA'), 'the placeholder did not overwrite the name');
        self::assertSame(1, $stats['unchanged'], 'a kept moniker is not a change');
    }

    public function testAKeptMonikerStillLetsEverythingElseUpdate(): void
    {
        ValidatorRepository::bulkUpsert([$this->incoming('keepB', 'Beta')], 3600);

        $stats = ValidatorRepository::bulkUpsert([$this->incoming('keepB', 'keepB...', true, 250.0)], 3600);

        self::assertSame(1, $stats['updated'], 'the stake changed, so the row is rewritten');
        self::assertSame('Beta', $this->moniker('keepB'), 'but the name is kept');
    }

    public function testWithoutTheFlagTheChainsAnswerWins(): void
    {
        ValidatorRepository::bulkUpsert([$this->incoming('keepC', 'Gamma')], 3600);

        $stats = ValidatorRepository::bulkUpsert([$this->incoming('keepC', 'keepC...')], 3600);

        self::assertSame(1, $stats['updated']);
        self::assertSame('keepC...', $this->moniker('keepC'), 'an operator that removed its name goes back to the short address');
    }

    public function testANewRowStartsFromItsMonikerEvenWhenKeeping(): void
    {
        ValidatorRepository::bulkUpsert([$this->incoming('keepD', 'keepD...', true)], 3600);

        self::assertSame('keepD...', $this->moniker('keepD'));
    }

    public function testANameWithPercentAndQuotesSurvivesTheWriteByteForByte(): void
    {
        $name = "100% O'Brien \"Stake\" %s %d";
        ValidatorRepository::bulkUpsert([$this->incoming('keepE', 'old')], 3600);

        ValidatorRepository::bulkUpsert([$this->incoming('keepE', $name)], 3600);
        self::assertSame($name, $this->moniker('keepE'), 'written through the update');

        ValidatorRepository::bulkUpsert([$this->incoming('keepE', 'short...', true, 300.0)], 3600);
        self::assertSame($name, $this->moniker('keepE'), 'and kept through a kept write');
    }

    public function testTheWalletLinkSeedKeepsAStoredNameWhenAsked(): void
    {
        global $wpdb;
        ValidatorRepository::bulkUpsert([$this->incoming('keepF', 'Zeta Validators')], 3600);
        $wpdb->insert(WalletRepository::table(), [
            'user_id' => 77, 'post_id' => 0, 'wallet_address' => 'keepFwallet', 'chain_id' => self::CHAIN,
        ], ['%d', '%d', '%s', '%d']);
        $link = (int) $wpdb->insert_id;

        $id = ValidatorRepository::upsert($this->incoming('keepF', 'keepF...', true), $link);
        self::assertIsInt($id);
        self::assertSame('Zeta Validators', $this->moniker('keepF'), 'kept');

        ValidatorRepository::upsert($this->incoming('keepF', 'Renamed'), $link);
        self::assertSame('Renamed', $this->moniker('keepF'), 'without the flag it is written');
    }

    public function testEnrichmentKeepsAStoredNameWhenAskedAndWritesItOtherwise(): void
    {
        global $wpdb;
        ValidatorRepository::bulkUpsert([$this->incoming('keepG', 'Alpha Staking')], 3600);

        self::assertTrue(ValidatorRepository::enrichByOperator($this->incoming('keepG', 'keepG...', true, 250.0)));
        self::assertSame('Alpha Staking', $this->moniker('keepG'), 'the placeholder did not overwrite the name');
        self::assertEquals(250.0, (float) $wpdb->get_var($wpdb->prepare(
            'SELECT total_stake FROM `' . $this->table() . '` WHERE chain_id = %d AND operator_address = %s',
            self::CHAIN,
            'keepG'
        )), 'everything else was still written');

        ValidatorRepository::enrichByOperator($this->incoming('keepG', 'Renamed'));
        self::assertSame('Renamed', $this->moniker('keepG'), 'without the flag it is written');
    }

    private function table(): string
    {
        return \BCC\Core\DB\DB::table('onchain_validators');
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . $this->table() . '` WHERE chain_id = %d', self::CHAIN));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . WalletRepository::table() . '` WHERE chain_id = %d', self::CHAIN));
    }
}
