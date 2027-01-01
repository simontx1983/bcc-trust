<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\DelegationRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\WalletRemovalCleanup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The clean-up after a removed wallet, on a real server: everything of that
 * wallet goes, and nothing of anybody else's or of a wallet added again, also
 * when that happens on a second connection at the same moment.
 *
 * When the job repeats and when it stops: tests/Unit/WalletRemovalCleanupTest.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(WalletRemovalCleanup::class)]
#[CoversClass(SignalRepository::class)]
#[CoversClass(WalletRepository::class)]
#[CoversClass(ClaimRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletRemovalCleanupIntegrationTest extends TestCase
{
    private const FIRST  = 971501;
    private const SECOND = 971502;
    private const GONE   = 9715001; // the removed wallet's link id
    private const OTHER  = 9715002; // another wallet's
    private const WALLET = '0x9715019715019715019715019715019715019715';
    private const CHAIN  = 'cleanup-test-on';

    private MysqliWpdb $db;
    private MysqliWpdb $second;
    private \mysqli $connection;
    private int $chain;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-delegations.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-quest-log.php';
        if (!function_exists('wp_clear_scheduled_hook')) {
            eval('function wp_clear_scheduled_hook(string $hook, array $args = []): int { $GLOBALS["__ended"][] = $args; return 1; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []): int|false { return 1; }');
        }
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }
        $GLOBALS['__ended']                 = [];
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->db = $GLOBALS['wpdb'];
        bcc_onchain_create_delegations_table();
        bcc_trust_create_quest_log_table();
        if ($this->db->get_var($this->db->prepare('SHOW TABLES LIKE %s', SignalRepository::table())) !== SignalRepository::table()) {
            SignalRepository::install_own_table();
        }
        $this->connection = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $this->second = new MysqliWpdb($this->connection, $this->db->prefix);
        $this->second->query('SET SESSION innodb_lock_wait_timeout = 1');

        $this->purge();
        $this->insert(ChainRepository::table(), ['slug' => self::CHAIN, 'name' => self::CHAIN, 'chain_type' => 'evm', 'is_active' => 1]);
        $this->chain = $this->db->insert_id;
        foreach ([self::FIRST, self::SECOND] as $member) {
            $this->insert('wp_users', ['ID' => $member, 'user_login' => 'cleanup' . $member]);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->db;
        $this->db->clearFaultInjection();
        $this->db->query('ROLLBACK');
        $this->connection->close();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $members = self::FIRST . ', ' . self::SECOND;
        $links   = self::GONE . ', ' . self::OTHER;
        foreach ([SignalRepository::table(), WalletRepository::table(), ClaimRepository::table()] as $table) {
            $this->db->query("DELETE FROM `{$table}` WHERE user_id IN ({$members})");
        }
        $this->db->query("DELETE FROM `wp_users` WHERE ID IN ({$members})");
        foreach ([NftHoldingsRepository::table(), NftSelectionRepository::table(), DelegationRepository::table()] as $table) {
            $this->db->query("DELETE FROM `{$table}` WHERE wallet_link_id IN ({$links})");
        }
        $this->db->query('DELETE FROM `' . CollectionRepository::table() . "` WHERE contract_address LIKE 'cleanup-test-%'");
        $this->db->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE 'cleanup-test-%'");
        $this->db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug LIKE 'cleanup-test-%'");
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($this->db->insert($table, $row), "fixture {$table}: {$this->db->last_error}");
    }

    private function link(int $member, ?int $id = null, ?MysqliWpdb $on = null): bool
    {
        $row = [
            'user_id' => $member, 'post_id' => 0, 'wallet_address' => self::WALLET, 'chain_id' => $this->chain,
            'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00',
        ];

        return ($on ?? $this->db)->insert(WalletRepository::table(), $id === null ? $row : ['id' => $id] + $row) !== false;
    }

    /** The wallet's points row, as the removal left it. */
    private function points(int $member): int
    {
        $this->insert(SignalRepository::table(), [
            'user_id' => $member, 'wallet_address' => self::WALLET, 'chain' => self::CHAIN, 'role' => 'none',
            'score_contribution' => 5.0, 'fetched_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $this->db->insert_id;
    }

    private function pointsOwner(): int
    {
        return (int) $this->db->get_var($this->db->prepare(
            'SELECT user_id FROM `' . SignalRepository::table() . '` WHERE wallet_address = %s AND chain = %s',
            self::WALLET,
            self::CHAIN
        ));
    }

    private function rowsOf(string $table, int $link): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM `{$table}` WHERE wallet_link_id = {$link}");
    }

    /** One row under this link id in each of the five tables. */
    private function dataUnder(int $link): void
    {
        $now = '2026-12-01 00:00:00';
        $this->insert(NftHoldingsRepository::table(), ['wallet_link_id' => $link, 'chain_id' => $this->chain, 'contract_address' => '0xc', 'token_id' => '1', 'last_seen_block' => 1, 'confirmed_at' => $now]);
        $this->insert(NftSelectionRepository::table(), ['user_id' => self::FIRST, 'wallet_link_id' => $link, 'chain_id' => $this->chain, 'contract_address' => '0xc', 'token_id' => (string) $link]);
        $this->insert(DelegationRepository::table(), ['wallet_link_id' => $link, 'chain_id' => $this->chain, 'validator_address' => 'val', 'fetched_at' => $now, 'expires_at' => $now]);
        $this->insert(CollectionRepository::table(), ['wallet_link_id' => $link, 'chain_id' => $this->chain, 'contract_address' => 'cleanup-test-' . $link, 'expires_at' => $now]);
        $this->insert(ValidatorRepository::table(), ['wallet_link_id' => $link, 'chain_id' => $this->chain, 'operator_address' => 'cleanup-test-' . $link, 'expires_at' => $now]);
    }

    /** @return list<int> rows under this link id: holdings, selections, delegations, collections, validators */
    private function left(int $link): array
    {
        return array_map(fn (string $table): int => $this->rowsOf($table, $link), [
            NftHoldingsRepository::table(), NftSelectionRepository::table(), DelegationRepository::table(),
            CollectionRepository::table(), ValidatorRepository::table(),
        ]);
    }

    /** Run $then once, just before a statement that matches is sent. */
    private function before(string $pattern, \Closure $then): void
    {
        $GLOBALS['wpdb'] = new class ($this->db, $pattern, $then) {
            /** @var list<string> */
            public array $errorsSeen = [];

            public function __construct(private MysqliWpdb $real, private string $pattern, private ?\Closure $then)
            {
            }

            public function query(string $sql): mixed
            {
                if ($this->then !== null && preg_match($this->pattern, $sql) === 1) {
                    $then       = $this->then;
                    $this->then = null;
                    $then();
                }
                $answer = $this->real->query($sql);
                if ($answer === false) {
                    $this->errorsSeen[] = $this->real->last_error;
                }

                return $answer;
            }

            public function __get(string $name): mixed
            {
                return $this->real->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->real->$name = $value;
            }

            public function __isset(string $name): bool
            {
                return isset($this->real->$name);
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                return $this->real->$name(...$args);
            }
        };
    }

    /** @return array{stored: bool, moved_from: int} the score writer, on the second connection */
    private function scoreElsewhere(int $member): array
    {
        $mine            = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = $this->second;
        try {
            return SignalRepository::upsert([
                'user_id' => $member, 'wallet_address' => self::WALLET, 'chain' => self::CHAIN,
                'score_contribution' => 3.0, 'tx_count' => 1, 'first_tx_at' => '2024-01-01 00:00:00',
            ]);
        } finally {
            $GLOBALS['wpdb'] = $mine;
        }
    }

    // ── the whole job ───────────────────────────────────────────────────

    public function testEverythingOfTheRemovedWalletGoesAndNothingElse(): void
    {
        $this->dataUnder(self::GONE);
        $this->dataUnder(self::OTHER);
        $points = $this->points(self::FIRST);

        // It can run before the wallet is gone: then nothing happens.
        $this->link(self::FIRST, self::GONE);
        WalletRemovalCleanup::run(self::FIRST, self::GONE, [$points], 0);
        self::assertSame([1, 1, 1, 1, 1], $this->left(self::GONE));
        self::assertSame(self::FIRST, $this->pointsOwner());
        self::assertSame([], $GLOBALS['__ended'], 'it comes back');

        self::assertTrue(WalletRepository::delete(self::GONE, self::FIRST));
        WalletRemovalCleanup::run(self::FIRST, self::GONE, [$points], 1);

        self::assertSame([0, 0, 0, 0, 0], $this->left(self::GONE));
        self::assertSame(0, $this->pointsOwner());
        self::assertSame([[self::FIRST, self::GONE, [$points], 2, 0]], $GLOBALS['__ended'], 'read back, so it ends');
        self::assertSame([1, 1, 1, 1, 1], $this->left(self::OTHER), 'another wallet keeps everything');
        self::assertSame(
            2,
            (int) $this->db->get_var('SELECT COUNT(*) FROM `' . CollectionRepository::table() . "` WHERE contract_address LIKE 'cleanup-test-%'"),
            'a collection is not deleted, it only stops pointing at the wallet'
        );

        // Twice is the same as once.
        WalletRemovalCleanup::run(self::FIRST, self::GONE, [$points], 1);
        self::assertCount(2, $GLOBALS['__ended']);
        self::assertSame([1, 1, 1, 1, 1], $this->left(self::OTHER));
    }

    public function testADeleteThatDidNotRunIsNotTheEnd(): void
    {
        $tables = [
            NftHoldingsRepository::table(), NftSelectionRepository::table(), DelegationRepository::table(),
            CollectionRepository::table(), ValidatorRepository::table(),
        ];
        $this->dataUnder(self::GONE);
        foreach ($tables as $table) {
            $GLOBALS['__ended']              = [];
            $this->db->failQueriesMatching = '/^\s*(DELETE FROM|UPDATE) `' . $table . '`/';
            WalletRemovalCleanup::run(self::FIRST, self::GONE, [], 0);
            self::assertGreaterThan(0, $this->db->injectedFailures, $table);
            $this->db->clearFaultInjection();
            self::assertSame(1, $this->rowsOf($table, self::GONE), $table);
            self::assertSame([], $GLOBALS['__ended'], $table . ': still there, so it comes back');

            WalletRemovalCleanup::run(self::FIRST, self::GONE, [], 1);
            self::assertCount(1, $GLOBALS['__ended'], $table);
            $this->purgeData();
            $this->dataUnder(self::GONE);
        }
    }

    private function purgeData(): void
    {
        $this->db->query('DELETE FROM `' . CollectionRepository::table() . "` WHERE contract_address LIKE 'cleanup-test-%'");
        $this->db->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE 'cleanup-test-%'");
    }

    // ── points: whose row is it now? ────────────────────────────────────

    public function testTheRowOfAWalletThatMovedStaysWithItsNewMember(): void
    {
        $points = $this->points(self::FIRST);
        $this->link(self::SECOND);
        self::assertSame(self::FIRST, $this->scoreElsewhere(self::SECOND)['moved_from'], 'precondition: the row keeps its id and changes hands');
        self::assertSame($points, (int) $this->db->get_var('SELECT id FROM `' . SignalRepository::table() . '` WHERE user_id = ' . self::SECOND));

        SignalRepository::deleteUnlinkedRow($points, self::FIRST);

        self::assertSame(self::SECOND, $this->pointsOwner());
        self::assertFalse(SignalRepository::unlinkedRowLeftOrThrow($points, self::FIRST), 'for the first member it is gone');
    }

    /** Also on a chain that is switched off: it is still that chain. */
    public function testTheRowOfAWalletAddedAgainStays(): void
    {
        $points = $this->points(self::FIRST);
        $this->link(self::FIRST);

        SignalRepository::deleteUnlinkedRow($points, self::FIRST);
        self::assertSame(self::FIRST, $this->pointsOwner());

        $this->db->query('UPDATE `' . ChainRepository::table() . "` SET is_active = 0 WHERE id = {$this->chain}");
        SignalRepository::deleteUnlinkedRow($points, self::FIRST);
        self::assertSame(self::FIRST, $this->pointsOwner());
        self::assertFalse(SignalRepository::unlinkedRowLeftOrThrow($points, self::FIRST));
    }

    /** Added again after the clean-up looked for the wallet, and before it deletes. */
    public function testAWalletAddedAgainInBetweenKeepsItsPoints(): void
    {
        $points = $this->points(self::FIRST);
        $this->before('/^\s*DELETE/', function (): void {
            self::assertTrue($this->link(self::FIRST, null, $this->second), $this->second->last_error);
        });

        SignalRepository::deleteUnlinkedRow($points, self::FIRST);

        self::assertSame(self::FIRST, $this->pointsOwner());
    }

    /** Added again after the delete: the writer waits for the row and writes its own. */
    public function testAWalletAddedAgainRightAfterGetsANewRow(): void
    {
        $points = $this->points(self::FIRST);
        $linked = false;
        $wrote  = null;
        $this->before('/^COMMIT/', function () use (&$linked, &$wrote): void {
            $linked = $this->link(self::FIRST, null, $this->second);
            // At MySQL's default level the link itself has to wait already.
            $wrote  = $linked ? $this->scoreElsewhere(self::FIRST)['stored'] : false;
            self::assertStringContainsString('Lock wait timeout', $this->second->last_error);
        });

        SignalRepository::deleteUnlinkedRow($points, self::FIRST);
        self::assertFalse($wrote, 'not while the row is being deleted');
        self::assertSame(0, $this->pointsOwner());

        self::assertTrue($linked || $this->link(self::FIRST, null, $this->second));
        self::assertTrue($this->scoreElsewhere(self::FIRST)['stored']);
        self::assertSame(self::FIRST, $this->pointsOwner(), 'and nothing deletes it any more');
    }

    /**
     * Another query holds the row's address key and waits for the row; the
     * delete holds the row and needs that key. The server ends one of the
     * two, and the clean-up still gets there.
     */
    public function testADeadlockIsTriedAgain(): void
    {
        $points = $this->points(self::FIRST);
        $this->before('/^\s*DELETE/', function (): void {
            $this->connection->query('SET SESSION innodb_lock_wait_timeout = 20');
            $this->connection->query($this->db->prepare(
                'SELECT id FROM `' . SignalRepository::table() . '` FORCE INDEX (uq_wallet_chain) WHERE wallet_address = %s AND chain = %s FOR UPDATE',
                self::WALLET,
                self::CHAIN
            ), MYSQLI_ASYNC);
            usleep(500_000);
        });

        SignalRepository::deleteUnlinkedRow($points, self::FIRST);

        $theirError = '';
        try {
            $answer = $this->connection->reap_async_query();
            if ($answer instanceof \mysqli_result) {
                $answer->free();
            }
            $theirError = $this->connection->error;
        } catch (\mysqli_sql_exception $e) {
            $theirError = $e->getMessage();
        }
        self::assertStringContainsString('Deadlock', $theirError . implode(' ', $GLOBALS['wpdb']->errorsSeen), 'there was one');
        self::assertSame(0, $this->pointsOwner());
    }

    public function testWhatCannotBeReadOrDeletedThrowsAndKeepsTheRow(): void
    {
        $points = $this->points(self::FIRST);
        foreach (['/FOR UPDATE/', '/^SELECT l\.id/', '/^\s*DELETE/', '/^COMMIT/'] as $pattern) {
            $this->db->failQueriesMatching = $pattern;
            try {
                SignalRepository::deleteUnlinkedRow($points, self::FIRST);
                self::fail($pattern . ' must not look like "gone"');
            } catch (\RuntimeException) {
            }
            self::assertGreaterThan(0, $this->db->injectedFailures, $pattern);
            $this->db->clearFaultInjection();
            self::assertSame(self::FIRST, $this->pointsOwner(), $pattern);
        }
    }

    public function testItRunsInATransactionOfItsOwn(): void
    {
        $points = $this->points(self::FIRST);

        $this->expectException(\LogicException::class);
        \BCC\Trust\Core\Security\TransactionManager::run(static function () use ($points): bool {
            SignalRepository::deleteUnlinkedRow($points, self::FIRST);

            return true;
        });
    }

    // ── the strict reads ────────────────────────────────────────────────

    public function testTheIdsOfAWalletsPointsAreTheMembersOwn(): void
    {
        $points = $this->points(self::FIRST);

        self::assertSame([$points], SignalRepository::idsForWalletOrThrow(self::FIRST, self::WALLET, self::CHAIN));
        self::assertSame([], SignalRepository::idsForWalletOrThrow(self::SECOND, self::WALLET, self::CHAIN));
        self::assertSame([], SignalRepository::idsForWalletOrThrow(self::FIRST, self::WALLET, 'another-chain'));
    }

    public function testAFailedReadIsNeverAnAnswer(): void
    {
        $this->db->failQueriesMatching = '/./';
        foreach ([
            static fn () => WalletRepository::linkExistsOrThrow(self::GONE),
            static fn () => WalletRepository::linkDataLeftOrThrow(self::GONE),
            static fn () => SignalRepository::idsForWalletOrThrow(self::FIRST, self::WALLET, self::CHAIN),
            static fn () => SignalRepository::unlinkedRowLeftOrThrow(1, self::FIRST),
            static fn () => ClaimRepository::computePageClaimBonus(self::FIRST),
            static fn () => (new \BCC\Trust\Core\Repositories\ScoreRepository())->getPageIdForOwnerOrThrow(self::FIRST),
            static fn () => (new \BCC\Trust\Core\Repositories\QuestProgressRepository())->hasCompletionOrThrow(self::FIRST, 'connect_wallet'),
        ] as $i => $read) {
            try {
                $read();
                self::fail("read {$i} answered");
            } catch (RepositoryReadFailure) {
            }
        }
        self::assertSame(7, $this->db->injectedFailures);
    }

    public function testTheQuestIsReadPerMember(): void
    {
        $quests = new \BCC\Trust\Core\Repositories\QuestProgressRepository();
        $quests->insertCompletion(self::FIRST, 'connect_wallet');

        self::assertTrue($quests->hasCompletionOrThrow(self::FIRST, 'connect_wallet'));
        self::assertFalse($quests->hasCompletionOrThrow(self::SECOND, 'connect_wallet'));
        self::assertFalse(WalletRemovalCleanup::settleQuest(self::FIRST), 'no wallet, and nothing listens here: still there');
        $this->link(self::FIRST);
        self::assertTrue(WalletRemovalCleanup::settleQuest(self::FIRST), 'right with a wallet');

        $quests->deleteCompletion(self::FIRST, 'connect_wallet');
    }

    // ── the purge in the removal's own request ──────────────────────────

    private function claim(int $member): void
    {
        $this->insert(ClaimRepository::table(), [
            'user_id' => $member, 'entity_type' => 'validator', 'entity_id' => 9715000 + $member % 10, 'wallet_address' => self::WALLET,
            'chain_id' => $this->chain, 'claim_role' => 'operator', 'verification_method' => 'wallet', 'status' => 'revoked',
        ]);
    }

    private function claims(int $member): int
    {
        return (int) $this->db->get_var('SELECT COUNT(*) FROM `' . ClaimRepository::table() . "` WHERE user_id = {$member}");
    }

    private function purgeFirst(): int
    {
        return ClaimRepository::purgeDisconnectedWallet(self::FIRST, self::WALLET, $this->chain, self::CHAIN);
    }

    public function testThePurgeForTheFirstMemberLeavesTheNextOnesRow(): void
    {
        $this->claim(self::FIRST);
        $this->link(self::SECOND);
        $this->points(self::SECOND);

        self::assertSame(1, $this->purgeFirst());

        self::assertSame(0, $this->claims(self::FIRST));
        self::assertSame(self::SECOND, $this->pointsOwner());
    }

    public function testAPurgeThatDidNotRunKeepsEverythingAndSaysSo(): void
    {
        $this->claim(self::FIRST);
        $this->points(self::FIRST);
        foreach ([ClaimRepository::table(), SignalRepository::table(), 'COMMIT'] as $what) {
            $this->db->failQueriesMatching = $what === 'COMMIT' ? '/^COMMIT/' : '/^\s*DELETE FROM ' . $what . '/';
            try {
                $this->purgeFirst();
                self::fail($what . ': must not count as done');
            } catch (\RuntimeException) {
            }
            self::assertSame(1, $this->db->injectedFailures, $what);
            $this->db->clearFaultInjection();
            self::assertSame(1, $this->claims(self::FIRST), $what);
            self::assertSame(self::FIRST, $this->pointsOwner(), $what);
        }

        self::assertSame(1, $this->purgeFirst(), 'control: it works afterwards');
        self::assertSame(0, $this->pointsOwner());
    }
}
