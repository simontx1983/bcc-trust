<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\TransactionState;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Security\TransactionGuard;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Onchain\Repositories\ChainCheckpointRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\DelegationRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-599: direct transactions ask the connection whether a transaction is
 * open, on a real MySQL 8 / MariaDB server.
 *
 * A START TRANSACTION inside an open transaction COMMITS that transaction
 * first, so the guard must refuse before anything is sent, and leave the
 * open transaction exactly as it was. Each case writes a marker row inside
 * the open transaction, gets refused, rolls back, and checks the marker is
 * gone: a start that slipped through would have committed it.
 *
 * Per site class: the guard itself; DisputeRepositorySupport::beginTx
 * (UserReportRepository::createReport); an in-try start whose catch swallows
 * the error (ChainCheckpointRepository::addCuUsage,
 * DisputeRepository::cleanupForDeletedUser), which is why mayStart() is asked
 * before the try; an in-try start whose catch rethrows
 * (DelegationRepository::replaceForWalletLink); a start with no try
 * (WalletRepository::setPrimary). ClaimRepository::revoke and the stargaze
 * retirement are covered in ClaimRevokeIntegrationTest and
 * LegacyMigrationDataLossGuardsIntegrationTest, with their fixtures. The
 * OUTSIDE path of every site runs in that site's own suite.
 *
 * And the other direction (inside()): a method that must run inside a
 * transaction is allowed in any open transaction, and refused outside one,
 * including when TransactionManager's counter says otherwise.
 *
 * When the connection cannot say, an in-try site takes its failed-start path
 * BEFORE the try, so its catch never rolls back a transaction it did not
 * start: the two catches that swallow the error, and one that rethrows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(TransactionGuard::class)]
final class TransactionGuardIntegrationTest extends TestCase
{
    private const SITE = 'TransactionGuardIntegrationTest';

    private static function marker(): string
    {
        return $GLOBALS['wpdb']->prefix . 'bcc_txguard_marker';
    }

    public static function setUpBeforeClass(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('CREATE TABLE IF NOT EXISTS `' . self::marker() . '` (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    }

    public static function tearDownAfterClass(): void
    {
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS `' . self::marker() . '`');
    }

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $wpdb->query('ROLLBACK');
        $wpdb->query('DELETE FROM `' . self::marker() . '`');
        \BCC\Core\Log\Logger::reset();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $GLOBALS['wpdb']->query('ROLLBACK');
    }

    private static function mark(int $id): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query($wpdb->prepare('INSERT INTO `' . self::marker() . '` (id) VALUES (%d)', $id)), (string) $wpdb->last_error);
    }

    private static function marked(int $id): bool
    {
        $wpdb = $GLOBALS['wpdb'];
        return $wpdb->get_var($wpdb->prepare('SELECT id FROM `' . self::marker() . '` WHERE id = %d', $id)) !== null;
    }

    private static function eventCount(string $event): int
    {
        return DegradationMetrics::readEvent('db_transaction', $event, time());
    }

    /**
     * Inside a raw START TRANSACTION, with a marker written: $call is refused
     * with a LogicException naming $site, and the transaction is left open
     * and uncommitted.
     */
    private function assertRefusedInsideARawTransaction(callable $call, string $site): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        self::mark(7);
        $before = self::eventCount('nested_start_refused');

        try {
            $call();
            self::fail("{$site} started a transaction inside an open one");
        } catch (\LogicException $e) {
            self::assertStringContainsString($site, $e->getMessage());
        }

        self::assertSame(TransactionState::INSIDE, TransactionState::current(), 'the open transaction is left open');
        self::assertSame($before + 1, self::eventCount('nested_start_refused'));
        $wpdb->query('ROLLBACK');
        self::assertFalse(self::marked(7), 'and uncommitted: a start inside it would have committed the marker');
    }

    /**
     * Inside TransactionManager::run(), after a marker: $call is refused and
     * the refusal reaches run() (not swallowed by the site's catch), so the
     * whole run rolls back.
     */
    private function assertRefusedInsideARun(callable $call, string $site): void
    {
        try {
            TransactionManager::run(static function () use ($call): bool {
                self::mark(8);
                $call();
                return true;
            });
            self::fail("{$site} ran inside TransactionManager::run");
        } catch (\LogicException $e) {
            self::assertStringContainsString($site, $e->getMessage());
        }

        self::assertFalse(self::marked(8), 'the run rolled back: nothing was committed by a nested start');
        self::assertFalse(TransactionManager::isInRunTransaction());
        self::assertSame(TransactionState::OUTSIDE, TransactionState::current());
    }

    // ── the guard ────────────────────────────────────────────────────────

    public function testOutsideATransactionItStartsOne(): void
    {
        self::assertTrue(TransactionGuard::begin(self::SITE));
        self::assertSame(TransactionState::INSIDE, TransactionState::current());
        $GLOBALS['wpdb']->query('ROLLBACK');
        self::assertSame([], \BCC\Core\Log\Logger::$lines, 'nothing logged');
    }

    public function testInsideARawTransactionItIsRefused(): void
    {
        $this->assertRefusedInsideARawTransaction(static fn () => TransactionGuard::begin(self::SITE), self::SITE);

        $errors = array_values(array_filter(\BCC\Core\Log\Logger::$lines, static fn (array $l): bool => $l['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertSame(self::SITE, $errors[0]['context']['site'] ?? null, 'the log names the site');
    }

    public function testInsideATransactionManagerRunItIsRefused(): void
    {
        $this->assertRefusedInsideARun(static fn () => TransactionGuard::begin(self::SITE), self::SITE);
    }

    public function testAProbeThatCannotTellStartsNothing(): void
    {
        $wpdb   = $GLOBALS['wpdb'];
        $before = self::eventCount('probe_unknown');
        $wpdb->failQueriesMatching = '/^SAVEPOINT bcc_txprobe_/';

        self::assertFalse(TransactionGuard::begin(self::SITE));

        self::assertSame(1, $wpdb->injectedFailures, 'the fault hit the probe');
        $wpdb->clearFaultInjection();
        self::assertSame(TransactionState::OUTSIDE, TransactionState::current(), 'no START TRANSACTION was sent');
        self::assertSame($before + 1, self::eventCount('probe_unknown'));
    }

    // ── the sites, one per kind ──────────────────────────────────────────

    /** beginTx, the dispute domain's start, through a real caller. */
    public function testADisputeStartInsideAnOpenTransactionIsRefused(): void
    {
        $this->installDisputeTables();
        $this->assertRefusedInsideARawTransaction(
            static fn () => UserReportRepository::createReport(990301, 990302, 'spam', ''),
            'DisputeRepositorySupport::beginTx'
        );
    }

    /** In a try whose catch logs and returns 0: the refusal must reach the run, not be swallowed. */
    public function testCuUsageInsideARunIsRefusedNotSwallowed(): void
    {
        $this->assertRefusedInsideARun(
            static fn () => ChainCheckpointRepository::addCuUsage(990303, 5),
            'ChainCheckpointRepository::addCuUsage'
        );
    }

    /** In a try whose catch rolls back and returns committed=false: the same. */
    public function testDeletedUserCleanupInsideARunIsRefusedNotSwallowed(): void
    {
        $this->installDisputeTables();
        $this->assertRefusedInsideARun(
            static fn () => DisputeRepository::cleanupForDeletedUser(990304),
            'DisputeRepository::cleanupForDeletedUser'
        );
    }

    /** In a try whose catch rolls back and rethrows. */
    public function testDelegationReplaceInsideAnOpenTransactionIsRefused(): void
    {
        $this->assertRefusedInsideARawTransaction(
            static fn () => DelegationRepository::replaceForWalletLink(990305, 990306, []),
            'DelegationRepository::replaceForWalletLink'
        );
    }

    /** No try around the start. */
    public function testSetPrimaryInsideAnOpenTransactionIsRefused(): void
    {
        $this->assertRefusedInsideARawTransaction(
            static fn () => WalletRepository::setPrimary(990307, 990308),
            'WalletRepository::setPrimary'
        );
    }

    // ── inside(): code that must run inside a transaction ───────────────
    //
    // ClaimRepository::teamRoleOnPageForUpdate() stands for the methods that
    // must run inside a transaction (it asks first, then a non-positive id
    // returns null without reading anything).

    public function testInsideARawTransactionTheConnectionCounts(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query('START TRANSACTION'));

        self::assertTrue(TransactionGuard::inside(self::SITE));
        self::assertNull(ClaimRepository::teamRoleOnPageForUpdate(0, 0), 'allowed: not only a run() transaction counts');

        $wpdb->query('ROLLBACK');
    }

    public function testInsideARunItIsAllowed(): void
    {
        $result = TransactionManager::run(static fn () => ClaimRepository::teamRoleOnPageForUpdate(0, 0) ?? 'allowed');

        self::assertSame('allowed', $result);
    }

    public function testOutsideATransactionItIsRefusedAsBefore(): void
    {
        $before = self::eventCount('required_missing');

        try {
            ClaimRepository::teamRoleOnPageForUpdate(0, 0);
            self::fail('ran outside a transaction');
        } catch (\LogicException $e) {
            self::assertSame('ClaimRepository::teamRoleOnPageForUpdate() must run inside a TransactionManager transaction', $e->getMessage(), 'its own exception, unchanged');
        }

        self::assertSame($before + 1, self::eventCount('required_missing'));
    }

    /** A counter left over from a run the connection no longer has does not count. */
    public function testAStaleTransactionManagerCounterDoesNotCount(): void
    {
        $depth = new \ReflectionProperty(TransactionManager::class, 'transactionDepth');
        $depth->setValue(null, 1);

        try {
            self::assertTrue(TransactionManager::isInRunTransaction(), 'fixture: the counter says inside');
            self::assertSame(TransactionState::OUTSIDE, TransactionState::current(), 'fixture: the connection says outside');

            $this->expectException(\LogicException::class);
            ClaimRepository::teamRoleOnPageForUpdate(0, 0);
        } finally {
            $depth->setValue(null, 0);
        }
    }

    /**
     * The cost: each question is two statements (SAVEPOINT, RELEASE
     * SAVEPOINT) and nothing else. A vote write asks twice (VoteWriter:
     * upsertRaw() and applyVelocityCap()), so four statements per vote.
     */
    public function testEachQuestionCostsTwoStatements(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query('START TRANSACTION'));

        $before = $wpdb->queryCount;
        self::assertTrue(TransactionGuard::inside(self::SITE));
        self::assertSame(2, $wpdb->queryCount - $before);

        $wpdb->query('ROLLBACK');
    }

    public function testInsideRefusesWhenTheProbeCannotTell(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        $before = self::eventCount('probe_unknown');
        $wpdb->failQueriesMatching = '/^SAVEPOINT bcc_txprobe_/';

        self::assertFalse(TransactionGuard::inside(self::SITE));

        self::assertSame(1, $wpdb->injectedFailures, 'the fault hit the probe');
        $wpdb->clearFaultInjection();
        self::assertSame($before + 1, self::eventCount('probe_unknown'));
        $wpdb->query('ROLLBACK');
    }

    // ── the connection cannot say: the failed path, before the try ───────

    /**
     * Inside a raw START TRANSACTION, with a marker written, the probe fails:
     * $call takes its site's failed-start path, and the open transaction is
     * left exactly as it was: not rolled back (its catch is never reached),
     * not committed (nothing was started).
     */
    private function assertCannotSayLeavesTheOpenTransactionAlone(callable $call): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
        self::mark(9);
        $before = self::eventCount('probe_unknown');
        $wpdb->failQueriesMatching = '/^SAVEPOINT bcc_txprobe_/';

        $call();

        self::assertSame(1, $wpdb->injectedFailures, 'the fault hit the probe');
        $wpdb->clearFaultInjection();
        self::assertSame($before + 1, self::eventCount('probe_unknown'));
        self::assertTrue(self::marked(9), 'nothing was rolled back');
        self::assertSame(TransactionState::INSIDE, TransactionState::current(), 'the open transaction is still open');
        $wpdb->query('ROLLBACK');
        self::assertFalse(self::marked(9), 'and nothing was committed');
    }

    /** Its catch logs and returns 0: the same 0, without reaching it. */
    public function testCuUsageThatCannotStartRollsNothingBack(): void
    {
        $this->assertCannotSayLeavesTheOpenTransactionAlone(
            static fn () => self::assertSame(0, ChainCheckpointRepository::addCuUsage(990309, 5))
        );
    }

    /** Its catch rolls back and returns committed=false: the same answer, without reaching it. */
    public function testDeletedUserCleanupThatCannotStartRollsNothingBack(): void
    {
        $this->installDisputeTables();
        $this->assertCannotSayLeavesTheOpenTransactionAlone(
            static fn () => self::assertSame(
                ['affected_dispute_ids' => [], 'committed' => false],
                DisputeRepository::cleanupForDeletedUser(990310)
            )
        );
    }

    /** Its catch rolls back and rethrows: the same exception, without reaching it. */
    public function testDelegationReplaceThatCannotStartRollsNothingBack(): void
    {
        $this->assertCannotSayLeavesTheOpenTransactionAlone(static function (): void {
            try {
                DelegationRepository::replaceForWalletLink(990311, 990312, []);
                self::fail('replaced with no transaction');
            } catch (\RuntimeException $e) {
                self::assertSame('START TRANSACTION failed', $e->getMessage());
            }
        });
    }

    private function installDisputeTables(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        // The installer reads DB_NAME (wp-config defines it; the harness does not).
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', DisputeRepository::disputes_table())) !== DisputeRepository::disputes_table()) {
            DisputeRepository::install();
        }
    }
}
