<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-550 prerequisite: the index run stores each Solana validator's vote
 * account (`vote_account`), the account a claim later reads the validator's
 * authorities from.
 *
 * Driven through ValidatorRepository::bulkUpsert() against a recording
 * $wpdb double, so these assert the statements actually sent:
 *   - a new row gets the vote account a fetcher sends (Solana), unless
 *     another row has it already;
 *   - a stored one is never replaced, filled in or cleared by a list entry,
 *     and an entry with another one changes nothing else in the row either,
 *     unless the decision about it says so (`accept_vote_account`);
 *   - the write names the identity and the vote account it was decided on;
 *   - a fetcher that doesn't send it (every other chain) never touches it;
 *   - only base58 ever reaches the SQL.
 */
#[CoversClass(ValidatorRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorVoteAccountWriteTest extends TestCase
{
    private const VOTE_A = 'Vote111111111111111111111111111111111111111';
    private const VOTE_B = 'Stake11111111111111111111111111111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-vote-account-stubs.php';
        $GLOBALS['wpdb'] = new \BccVoteAccountFakeWpdb();
    }

    private static function db(): \BccVoteAccountFakeWpdb
    {
        /** @var \BccVoteAccountFakeWpdb $db */
        $db = $GLOBALS['wpdb'];
        return $db;
    }

    /**
     * One validator as a fetcher returns it.
     *
     * @return array<string, mixed>
     */
    private static function incoming(string $addr, mixed $vote = 'absent', string $moniker = 'Alpha'): array
    {
        $row = [
            'operator_address'  => $addr,
            'chain_id'          => 41,
            'moniker'           => $moniker,
            'status'            => 'active',
            'commission_rate'   => 5.0,
            'total_stake'       => 100.0,
            'jailed_count'      => 0,
            'voting_power_rank' => 1,
        ];
        if ($vote !== 'absent') {
            $row['vote_account'] = $vote;
        }
        return $row;
    }

    /** The stored row as the bulk SELECT returns it, unchanged from incoming() unless a test says so. */
    private static function stored(string $addr, ?string $vote, string $moniker = 'Alpha'): object
    {
        return (object) [
            'id' => '7', 'operator_address' => $addr, 'moniker' => $moniker, 'status' => 'active',
            'commission_rate' => '5.00', 'total_stake' => '100.00000000', 'jailed_count' => '0',
            'voting_power_rank' => '1', 'enrichment_attempts' => '0',
            'fetched_at' => gmdate('Y-m-d H:i:s'), 'vote_account' => $vote,
        ];
    }

    /** @param list<array<string, mixed>> $validators @return array{total: int, new: int, updated: int, unchanged: int, refreshed: int} */
    private static function upsert(array $validators): array
    {
        return ValidatorRepository::bulkUpsert($validators, 3600);
    }

    public function testTheBulkReadSelectsTheStoredVoteAccount(): void
    {
        self::upsert([self::incoming('NodeA', self::VOTE_A)]);

        self::assertStringContainsString('fetched_at, vote_account', (string) preg_replace('/\s+/', ' ', self::db()->queries[0]));
    }

    public function testANewSolanaRowIsInsertedWithItsVoteAccount(): void
    {
        $stats = self::upsert([self::incoming('NodeA', self::VOTE_A)]);

        $writes = self::db()->writes();
        self::assertSame(1, $stats['new']);
        self::assertCount(1, $writes);
        self::assertStringContainsString('next_enrichment_at, vote_account)', $writes[0]);
        self::assertStringEndsWith(", '" . self::VOTE_A . "')", $writes[0]);
    }

    public function testANewRowFromAnotherChainIsInsertedWithNone(): void
    {
        self::upsert([self::incoming('cosmosvaloper1abc')]);

        self::assertStringEndsWith(', NULL)', self::db()->writes()[0]);
    }

    /** @return array<string, array{string|null, mixed}> stored, sent */
    public static function anotherVoteAccount(): array
    {
        return [
            'another one'                  => [self::VOTE_A, self::VOTE_B],
            'none for a stored one'        => [self::VOTE_A, null],
            'no readable one'              => [self::VOTE_A, 'Vote111'],
            'one where none is stored'     => [null, self::VOTE_A],
        ];
    }

    /** ⭐ An entry with another vote account is not this validator: nothing of it is written, the figures neither. */
    #[DataProvider('anotherVoteAccount')]
    public function testAnEntryWithAnotherVoteAccountChangesNothing(?string $stored, mixed $sent): void
    {
        self::db()->existing = [self::stored('NodeA', $stored)];

        $stats = self::upsert([self::incoming('NodeA', $sent, 'New name')]);

        self::assertSame([], self::db()->writes());
        self::assertSame([0, 1], [$stats['updated'], $stats['unchanged']]);
    }

    #[DataProvider('anotherVoteAccount')]
    public function testADecisionToTakeItWritesIt(?string $stored, mixed $sent): void
    {
        self::db()->existing = [self::stored('NodeA', $stored)];

        $stats = self::upsert([self::incoming('NodeA', $sent) + ['accept_vote_account' => true]]);

        $written = $sent === self::VOTE_A || $sent === self::VOTE_B ? "'{$sent}'" : 'NULL';
        self::assertSame(1, $stats['updated']);
        self::assertStringContainsString("vote_account = {$written},", self::db()->writes()[0]);
        self::assertStringEndsWith(
            "WHERE id = 7 AND operator_address = 'NodeA' AND vote_account " . ($stored === null ? 'IS NULL' : "= '{$stored}'"),
            self::db()->writes()[0],
            'only the row it was decided on'
        );
    }

    /** The same goes for an ordinary refresh; other chains' rows are found by id, as before. */
    public function testAnOrdinaryRefreshNamesTheRowItWasDecidedOn(): void
    {
        self::db()->existing = [self::stored('NodeA', self::VOTE_A, 'Old name')];
        self::upsert([self::incoming('NodeA', self::VOTE_A, 'New name')]);
        self::assertStringEndsWith("WHERE id = 7 AND operator_address = 'NodeA' AND vote_account = '" . self::VOTE_A . "'", self::db()->writes()[0]);

        $GLOBALS['wpdb']     = new \BccVoteAccountFakeWpdb();
        self::db()->existing = [self::stored('cosmosvaloper1abc', null, 'Old name')];
        self::upsert([self::incoming('cosmosvaloper1abc', 'absent', 'New name')]);
        self::assertStringEndsWith('WHERE id = 7', self::db()->writes()[0]);
    }

    /** A vote account another row has makes no second row for an address nobody has stored. */
    public function testAStoredVoteAccountMakesNoSecondRow(): void
    {
        self::db()->existing = [self::stored('NodeA', self::VOTE_A)];

        $stats = self::upsert([self::incoming('NodeB', self::VOTE_A), self::incoming('NodeC', self::VOTE_B)]);

        self::assertSame(1, $stats['new']);
        self::assertCount(1, self::db()->writes());
        self::assertStringContainsString("'NodeC'", self::db()->writes()[0]);
    }

    /** One row can keep its stored name while the rest of the list brings theirs. */
    public function testARowCanKeepItsStoredName(): void
    {
        self::db()->existing = [self::stored('NodeA', self::VOTE_A, 'Old name')];

        $stats = self::upsert([['total_stake' => 250.0, 'keep_stored_name' => true] + self::incoming('NodeA', self::VOTE_A, 'New name')]);

        self::assertSame(1, $stats['updated']);
        self::assertStringNotContainsString('New name', self::db()->writes()[0]);
    }

    public function testTheSameVoteAccountIsNoWrite(): void
    {
        self::db()->existing = [self::stored('NodeA', self::VOTE_A)];

        $stats = self::upsert([self::incoming('NodeA', self::VOTE_A)]);

        self::assertSame(1, $stats['unchanged']);
        self::assertSame([], self::db()->writes());
    }

    public function testAnotherChainNeverTouchesTheColumn(): void
    {
        // Something else changed (the moniker), so the row is rewritten, but
        // the vote account is kept as it is.
        self::db()->existing = [self::stored('cosmosvaloper1abc', null, 'Old name')];

        $stats = self::upsert([self::incoming('cosmosvaloper1abc', 'absent', 'New name')]);

        self::assertSame(1, $stats['updated']);
        self::assertStringContainsString('vote_account = vote_account', self::db()->writes()[0]);
    }

    public function testAnotherChainsUnchangedRowStaysUnwritten(): void
    {
        self::db()->existing = [self::stored('cosmosvaloper1abc', null)];

        $stats = self::upsert([self::incoming('cosmosvaloper1abc')]);

        self::assertSame(1, $stats['unchanged'], 'no vote account sent: no spurious change');
        self::assertSame([], self::db()->writes());
    }

    /** @return array<string, array{0: mixed}> */
    public static function notBase58(): array
    {
        return [
            'a quote'          => ["Vote1111111111111111111111111111111111111'"],
            'a percent'        => ['Vote1111111111111111111111111111111111111%s'],
            'a zero'           => ['0ote111111111111111111111111111111111111111'],
            'too short'        => ['Vote111'],
            'too long'         => [str_repeat('1', 45)],
            'not a string'     => [42],
            'empty'            => [''],
        ];
    }

    /** Only the base58 alphabet reaches the SQL: anything else is stored as none. */
    #[DataProvider('notBase58')]
    public function testOnlyBase58ReachesTheSql(mixed $vote): void
    {
        self::upsert([self::incoming('NodeA', $vote)]);

        $insert = self::db()->writes()[0];
        self::assertStringEndsWith(', NULL)', $insert);
        if (is_string($vote) && $vote !== '') {
            self::assertStringNotContainsString($vote, $insert);
        }
    }
}
