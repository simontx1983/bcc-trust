<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A wallet's points belong to the member who has it linked and verified now,
 * on a real server:
 *   - neither writer stores a row without that link, and the check and the
 *     write are one step (shown with a second connection);
 *   - the page's points leave out rows without a link, whatever a cache or a
 *     clean-up that failed left behind;
 *   - a row moves with the wallet, and the write names the member it left;
 *   - deleting a member's row never touches the next holder's.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(SignalRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PointsFollowTheWalletLinkIntegrationTest extends TestCase
{
    private const FIRST  = 971401;
    private const SECOND = 971402;
    private const PAGE   = 971411;
    private const WALLET = '0x9714019714019714019714019714019714019714';
    private const CHAIN  = 'points-test-on';
    private const OFF    = 'points-test-off';

    private MysqliWpdb $db;
    private ?\mysqli $other = null;
    private int $chain;
    private int $offChain;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        if (!defined('BCC_ONCHAIN_CACHE_HOURS')) {
            define('BCC_ONCHAIN_CACHE_HOURS', 24);
        }
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['__bcc_test_transients']   = [];

        $this->db = $GLOBALS['wpdb'];
        $table    = SignalRepository::table();
        if ($this->db->get_var($this->db->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            SignalRepository::install_own_table();
        }
        $this->purge();
        $this->chain    = $this->addChain(self::CHAIN, 1);
        $this->offChain = $this->addChain(self::OFF, 0);

        // The page's owner, as the resolver holds it. The harness's
        // pass-through apply_filters would otherwise resolve bcc-core's null one.
        $services = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $services->setValue(null, ['bcc.resolve.page_owner_resolver' => new PageOwnerResolver()] + (array) $services->getValue());
        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, [self::PAGE => [self::FIRST]]);
    }

    protected function tearDown(): void
    {
        $this->db->query('ROLLBACK');
        if ($this->other !== null) {
            $this->other->query('ROLLBACK');
            $this->other->close();
        }
        $this->db->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $members = self::FIRST . ', ' . self::SECOND;
        $this->db->query('DELETE FROM `' . SignalRepository::table() . "` WHERE user_id IN ({$members})");
        $this->db->query('DELETE FROM `' . WalletRepository::table() . "` WHERE user_id IN ({$members})");
        $this->db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug LIKE 'points-test-%'");
    }

    private function addChain(string $slug, int $active): int
    {
        self::assertNotFalse($this->db->insert(ChainRepository::table(), [
            'slug' => $slug, 'name' => $slug, 'chain_type' => 'evm', 'is_active' => $active,
        ]), $this->db->last_error);

        return $this->db->insert_id;
    }

    private function link(int $userId, ?int $chainId = null, ?string $verifiedAt = '2026-11-01 00:00:00', string $address = self::WALLET): void
    {
        $row = [
            'user_id' => $userId, 'post_id' => 0, 'wallet_address' => $address,
            'chain_id' => $chainId ?? $this->chain, 'wallet_type' => 'user',
        ];
        if ($verifiedAt !== null) {
            $row['verified_at'] = $verifiedAt;
        }
        self::assertNotFalse($this->db->insert(WalletRepository::table(), $row), $this->db->last_error);
    }

    private function unlink(int $userId): void
    {
        self::assertSame(1, $this->db->query('DELETE FROM `' . WalletRepository::table() . "` WHERE user_id = {$userId}"));
    }

    /** A stored row, put there directly: what an earlier version or a failed clean-up left. */
    private function storedRow(int $userId, float $points, string $chain = self::CHAIN, string $address = self::WALLET): void
    {
        self::assertNotFalse($this->db->insert(SignalRepository::table(), [
            'user_id' => $userId, 'wallet_address' => $address, 'chain' => $chain, 'role' => 'none',
            'score_contribution' => $points, 'fetched_at' => gmdate('Y-m-d H:i:s'),
        ]), $this->db->last_error);
    }

    /** @return array{stored: bool, moved_from: int} */
    private static function score(int $userId, float $points = 5.0, string $chain = self::CHAIN): array
    {
        return SignalRepository::upsert([
            'user_id' => $userId, 'wallet_address' => self::WALLET, 'chain' => $chain,
            'score_contribution' => $points, 'tx_count' => 10, 'first_tx_at' => '2024-01-01 00:00:00',
        ]);
    }

    /** @return array{0: int, 1: float}|null member and points of the wallet's row */
    private function row(string $chain = self::CHAIN): ?array
    {
        $r = $this->db->get_row($this->db->prepare(
            'SELECT user_id, score_contribution FROM `' . SignalRepository::table() . '` WHERE wallet_address = %s AND chain = %s',
            self::WALLET,
            $chain
        ));

        return $r === null ? null : [(int) $r->user_id, (float) $r->score_contribution];
    }

    private static function pagePoints(): float
    {
        return (float) array_sum(array_column(SignalRepository::get_for_page(self::PAGE), 'score_contribution'));
    }

    // ── the two writers ─────────────────────────────────────────────────

    public function testPointsAreStoredForTheMemberWhoHasTheWallet(): void
    {
        $this->link(self::FIRST);

        self::assertSame(['stored' => true, 'moved_from' => 0], self::score(self::FIRST));
        self::assertSame([self::FIRST, 5.0], $this->row());

        // Again, with new points: the same row.
        self::assertSame(['stored' => true, 'moved_from' => 0], self::score(self::FIRST, 7.5));
        self::assertSame([self::FIRST, 7.5], $this->row());
    }

    public function testNothingIsStoredOnceTheWalletIsGone(): void
    {
        self::assertSame(['stored' => false, 'moved_from' => 0], self::score(self::FIRST));
        self::assertNull($this->row());

        self::assertFalse(SignalRepository::upsertTrustSignal(self::FIRST, self::CHAIN, self::WALLET, 'none')['stored']);
        self::assertNull($this->row(), 'nor by the writer that runs at linking');
    }

    public function testNothingIsStoredForAnUnverifiedLinkOrAnotherChain(): void
    {
        $this->link(self::FIRST, null, null);
        self::assertFalse(self::score(self::FIRST)['stored']);
        self::assertFalse(SignalRepository::upsertTrustSignal(self::FIRST, self::CHAIN, self::WALLET, 'none')['stored']);
        self::assertNull($this->row());

        $this->link(self::FIRST, $this->offChain);
        self::assertFalse(self::score(self::FIRST)['stored'], 'the link is on the other chain');
        self::assertTrue(self::score(self::FIRST, 5.0, self::OFF)['stored'], 'a switched-off chain is still that chain');
    }

    public function testALateWriteForThePreviousHolderLeavesTheNewHoldersRow(): void
    {
        $this->link(self::SECOND);
        self::score(self::SECOND, 3.0);

        self::assertFalse(self::score(self::FIRST, 9.0)['stored']);
        self::assertFalse(SignalRepository::upsertTrustSignal(self::FIRST, self::CHAIN, self::WALLET, 'none')['stored']);
        self::assertSame([self::SECOND, 3.0], $this->row());
    }

    public function testTheRowMovesWithTheWalletAndNamesTheMemberItLeft(): void
    {
        $this->storedRow(self::FIRST, 5.0);
        $this->link(self::SECOND);

        self::assertSame(['stored' => true, 'moved_from' => self::FIRST], self::score(self::SECOND, 4.0));
        self::assertSame([self::SECOND, 4.0], $this->row());
        self::assertSame(0.0, self::pagePoints(), "the previous holder's page has no points left");
    }

    public function testTheWriterAtLinkingNamesTheMemberTheRowLeftToo(): void
    {
        $this->storedRow(self::FIRST, 5.0);
        $this->link(self::SECOND);

        self::assertSame(
            ['stored' => true, 'moved_from' => self::FIRST],
            SignalRepository::upsertTrustSignal(self::SECOND, self::CHAIN, self::WALLET, 'none')
        );
        self::assertSame([self::SECOND, 5.0], $this->row());
    }

    /**
     * The check holds the link until the write is done: a removal on another
     * connection waits, so its clean-up always comes after the row.
     */
    public function testTheCheckAndTheWriteAreOneStep(): void
    {
        $this->link(self::FIRST);
        $this->other = $this->connect();
        $remove      = 'DELETE FROM `' . WalletRepository::table() . '` WHERE user_id = ' . self::FIRST;

        $this->db->query('START TRANSACTION');
        self::assertTrue(self::score(self::FIRST)['stored']);
        self::assertFalse(@$this->other->query($remove), 'the removal must wait for the write');
        self::assertSame(1205, $this->other->errno, 'lock wait timeout: ' . $this->other->error);
        $this->db->query('COMMIT');

        self::assertTrue($this->other->query($remove));
        self::assertSame(1, $this->other->affected_rows, 'control: afterwards it goes through');
    }

    public function testAWriteDuringARemovalStoresNothing(): void
    {
        $this->link(self::FIRST);
        $this->other = $this->connect();
        $this->db->query('SET SESSION innodb_lock_wait_timeout = 1');

        // The removal has deleted the link and is not finished yet.
        $this->other->query('START TRANSACTION');
        self::assertTrue($this->other->query('DELETE FROM `' . WalletRepository::table() . '` WHERE user_id = ' . self::FIRST));

        self::assertFalse(self::score(self::FIRST)['stored']);
        $this->other->query('COMMIT');
        self::assertNull($this->row());
    }

    private function connect(): \mysqli
    {
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }

    // ── the readers ─────────────────────────────────────────────────────

    public function testAPageCountsOnlyWalletsItsOwnerHasNow(): void
    {
        $this->link(self::FIRST);
        $this->link(self::FIRST, $this->offChain);
        self::score(self::FIRST, 5.0);
        self::score(self::FIRST, 2.0, self::OFF);
        self::assertSame(7.0, self::pagePoints(), 'a switched-off chain keeps its points');

        // The link goes and the row stays, as after a clean-up that failed.
        $this->unlinkOn($this->chain);
        self::assertSame([self::FIRST, 5.0], $this->row(), 'precondition: the row is still there');
        self::assertSame(2.0, self::pagePoints(), 'read again, not answered from the first read');
    }

    private function unlinkOn(int $chainId): void
    {
        self::assertSame(1, $this->db->query('DELETE FROM `' . WalletRepository::table() . '` WHERE user_id = ' . self::FIRST . " AND chain_id = {$chainId}"));
    }

    public function testAFailedReadIsNotNoPoints(): void
    {
        $this->link(self::FIRST);
        self::score(self::FIRST);
        $table = WalletRepository::table();
        $this->db->query("RENAME TABLE `{$table}` TO `{$table}_away`");

        try {
            SignalRepository::get_for_page(self::PAGE);
            $threw = false;
        } catch (RepositoryReadFailure) {
            $threw = true;
        } finally {
            $this->db->query("RENAME TABLE `{$table}_away` TO `{$table}`");
        }

        self::assertTrue($threw, 'its callers write the bonus from the answer');
        self::assertSame(5.0, self::pagePoints());
    }

    public function testAStoredRowOfThePreviousHolderIsNotThisMembers(): void
    {
        $this->storedRow(self::FIRST, 5.0);
        $this->link(self::SECOND);

        self::assertNull(SignalRepository::get_permanent(self::SECOND, self::WALLET, self::CHAIN), 'so the first scoring runs');
        self::assertNull(SignalRepository::get_cached(self::SECOND, self::WALLET, self::CHAIN), 'so the daily refresh runs');
        self::assertNotNull(SignalRepository::get_permanent(self::FIRST, self::WALLET, self::CHAIN));
        self::assertNotNull(SignalRepository::get_cached(self::FIRST, self::WALLET, self::CHAIN));
    }

    public function testOnlyALinkedWalletMakesHasAWallet(): void
    {
        $this->storedRow(self::FIRST, 0.0);
        self::assertSame([], SignalRepository::getAllTrustSignalsForUser(self::FIRST));

        $this->link(self::FIRST);
        self::assertSame([self::CHAIN], array_keys(SignalRepository::getAllTrustSignalsForUser(self::FIRST)));
        $this->unlink(self::FIRST);
        self::assertSame([], SignalRepository::getAllTrustSignalsForUser(self::FIRST));
    }

    // ── the clean-up ────────────────────────────────────────────────────

    public function testACleanUpForThePreviousHolderLeavesTheNewHoldersRow(): void
    {
        $this->link(self::SECOND);
        self::score(self::SECOND, 3.0);

        self::assertSame(0, SignalRepository::deleteByWallet(self::FIRST, self::WALLET, self::CHAIN));
        self::assertSame([self::SECOND, 3.0], $this->row());
        self::assertSame(1, SignalRepository::deleteByWallet(self::SECOND, self::WALLET, self::CHAIN));
        self::assertNull($this->row());
    }
}
