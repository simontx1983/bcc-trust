<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A holdings write that fails is loud and leaves nothing behind, whichever of
 * the three writes it is; and a row the table can never hold is passed over,
 * so it cannot fail its batch on every retry.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(NftHoldingsRepository::class)]
final class NftHoldingsWriteFailureIntegrationTest extends TestCase
{
    private const WALLET   = 10;
    private const CONTRACT = '0xcccccccccccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['wpdb']->query('TRUNCATE TABLE `' . NftHoldingsRepository::table() . '`');
        \BCC\Core\Log\Logger::reset();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private static function upsert(array $o = []): array
    {
        return $o + [
            'wallet_link_id' => self::WALLET, 'chain_id' => 1, 'contract_address' => self::CONTRACT,
            'token_id' => '1', 'token_standard' => 'ERC-721', 'balance' => 1, 'metadata_status' => 0,
            'last_seen_block' => 100, 'confirmed_at' => '2026-01-01 00:00:00',
        ];
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private static function delta(array $o = []): array
    {
        return $o + [
            'wallet_link_id' => self::WALLET, 'chain_id' => 1, 'contract_address' => self::CONTRACT,
            'token_id' => '2', 'token_standard' => 'ERC-1155', 'delta' => 5, 'metadata_status' => 0,
            'last_seen_block' => 100, 'confirmed_at' => '2026-01-01 00:00:00',
        ];
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private static function out(array $o = []): array
    {
        return $o + [
            'wallet_link_id' => self::WALLET, 'contract' => self::CONTRACT, 'token_id' => '3',
            'block' => 200, 'chain_id' => 1, 'confirmed_at' => '2026-01-02 00:00:00', 'token_standard' => 'ERC-721',
        ];
    }

    /** @return array<string, int> token id => balance */
    private static function balances(): array
    {
        $out = [];
        foreach ($GLOBALS['wpdb']->get_results('SELECT token_id, balance FROM `' . NftHoldingsRepository::table() . '` ORDER BY token_id') as $r) {
            $out[(string) $r->token_id] = (int) $r->balance;
        }

        return $out;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function writes(): array
    {
        return [
            'the transfer-in'      => ["/INSERT INTO \S*nft_holdings.*VALUES\(balance\)/s", 'upsertMany'],
            'the ERC-1155 amount'  => ["/INSERT INTO \S*nft_holdings.*CAST\(balance/s", 'applyDeltas'],
            'the transfer-out'     => ["/INSERT INTO \S*nft_holdings.*, 0, balance\)/s", 'tombstoneByWalletAndToken'],
        ];
    }

    #[DataProvider('writes')]
    public function testAFailedWriteThrowsAndTheRetryStoresTheWholeBatch(string $statement, string $method): void
    {
        NftHoldingsRepository::ingestBatch([self::upsert(['token_id' => '3'])], []);
        $batch = [[self::upsert()], [self::out()], [self::delta()]];

        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching = $statement;
        try {
            NftHoldingsRepository::ingestBatch(...$batch);
            self::fail('a failed write must not be reported as stored');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($method, $e->getMessage());
        }
        self::assertSame(1, $wpdb->injectedFailures, 'exactly this write failed');
        $wpdb->clearFaultInjection();
        self::assertSame(['3' => 1], self::balances(), 'nothing of the batch stayed');

        self::assertSame(['inserts' => 2, 'deletes' => 1], NftHoldingsRepository::ingestBatch(...$batch));
        self::assertSame(['1' => 1, '2' => 5, '3' => 0], self::balances());

        // And the same batch once more adds nothing.
        NftHoldingsRepository::ingestBatch(...$batch);
        self::assertSame(['1' => 1, '2' => 5, '3' => 0], self::balances());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function rowsTheTableCannotHold(): array
    {
        return [
            'a contract that is too long' => [['contract_address' => str_repeat('a', 65), 'contract' => str_repeat('a', 65)]],
            'a token id that is too long' => [['token_id' => str_repeat('9', 129)]],
            'a token id that is no text'  => [['token_id' => "7\xff"]],
            'a date that does not exist'  => [['confirmed_at' => '2026-02-30 00:00:00']],
            'a date in another form'      => [['confirmed_at' => '2026-02-20T00:00:00Z']],
        ];
    }

    /** @param array<string, mixed> $bad */
    #[DataProvider('rowsTheTableCannotHold')]
    public function testARowTheTableCannotHoldIsPassedOverAndTheRestIsStored(array $bad): void
    {
        NftHoldingsRepository::ingestBatch([self::upsert(['token_id' => '3'])], []);

        NftHoldingsRepository::ingestBatch(
            [self::upsert($bad), self::upsert()],
            [self::out($bad), self::out()],
            [self::delta($bad), self::delta()]
        );

        self::assertSame(['1' => 1, '2' => 5, '3' => 0], self::balances());
        $lines = array_filter(
            \BCC\Core\Log\Logger::$lines,
            static fn (array $l): bool => str_contains((string) $l['message'], 'passed over')
        );
        self::assertCount(3, $lines, 'one line per kind of write, never silent');
    }

    /** The longest values the columns are made for still go in. */
    public function testTheLongestValuesAreStored(): void
    {
        $contract = str_repeat('a', 64);
        $token    = str_repeat('9', 128);
        NftHoldingsRepository::ingestBatch([self::upsert(['contract_address' => $contract, 'token_id' => $token])], []);

        self::assertSame([$token => 1], self::balances());
    }

    public function testAnAmountPastTheColumnStopsAtItsLimit(): void
    {
        $max = 4294967295; // INT UNSIGNED, written out: the constant itself is under test

        NftHoldingsRepository::ingestBatch([self::upsert(['balance' => $max + 1])], [], [self::delta(['delta' => 3 * $max])]);
        self::assertSame(['1' => $max, '2' => $max], self::balances());

        NftHoldingsRepository::ingestBatch([], [], [self::delta(['delta' => 7, 'last_seen_block' => 101])]);
        self::assertSame($max, self::balances()['2'], 'a sum past the limit is stored, not an error');

        NftHoldingsRepository::ingestBatch([], [], [self::delta(['delta' => -1_000_000 * $max, 'last_seen_block' => 102])]);
        self::assertSame(0, self::balances()['2']);
    }
}
