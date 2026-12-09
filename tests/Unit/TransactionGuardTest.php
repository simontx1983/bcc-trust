<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Security\TransactionGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-599: TransactionGuard, through bcc-core's real DB\TransactionState probe
 * (from the sibling checkout) over a $wpdb double that answers it as MySQL 8
 * and MariaDB do (tests/Support/TxProbeAnswers.php).
 *
 * The same cases on a real server: TransactionGuardIntegrationTest.
 */
#[CoversClass(TransactionGuard::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TransactionGuardTest extends TestCase
{
    private const SITE = 'Some\\Repository::write';

    private \BccTxGuardWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/transaction-guard-stubs.php';
        $this->db        = new \BccTxGuardWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    /** @return list<string> */
    private static function errorSites(): array
    {
        return array_map(
            static fn (array $l): string => (string) ($l['context']['site'] ?? ''),
            array_values(array_filter(Logger::$lines, static fn (array $l): bool => $l['level'] === 'error'))
        );
    }

    public function testOutsideATransactionItStartsOne(): void
    {
        self::assertTrue(TransactionGuard::begin(self::SITE));

        self::assertSame(['START TRANSACTION'], $this->db->sent);
        self::assertTrue($this->db->txOpen);
        self::assertSame([], Logger::$lines);
        self::assertSame([], DegradationMetrics::$recorded);
    }

    public function testMayStartThenStartIsTheSameStart(): void
    {
        $token = TransactionGuard::mayStart(self::SITE);
        self::assertNotNull($token, 'no transaction is open: a token');
        self::assertSame([], $this->db->sent, 'mayStart() only asks');

        self::assertTrue(TransactionGuard::start($token));
        self::assertSame(['START TRANSACTION'], $this->db->sent);
    }

    /** start() sends nothing without a token mayStart() handed out. */
    public function testStartRefusesATokenMayStartDidNotHandOut(): void
    {
        try {
            TransactionGuard::start(new \stdClass());
            self::fail('started without asking the connection');
        } catch (\LogicException $e) {
            self::assertSame('TransactionGuard::start() takes the token mayStart() returned, once', $e->getMessage());
        }

        self::assertSame([], $this->db->sent, 'no START TRANSACTION');
        self::assertCount(1, Logger::$lines, 'logged');
    }

    /** A token starts once: a second start() needs a fresh answer from the connection. */
    public function testATokenStartsOnce(): void
    {
        $token = TransactionGuard::mayStart(self::SITE);
        self::assertNotNull($token);
        self::assertTrue(TransactionGuard::start($token));
        $this->db->query('COMMIT');

        try {
            TransactionGuard::start($token);
            self::fail('a token started twice');
        } catch (\LogicException $e) {
            self::assertSame('TransactionGuard::start() takes the token mayStart() returned, once', $e->getMessage());
        }

        self::assertSame(['START TRANSACTION', 'COMMIT'], $this->db->sent, 'one START TRANSACTION');
        self::assertFalse($this->db->txOpen);
    }

    /** The open transaction is left exactly as it was: nothing at all is sent. */
    public function testInsideATransactionItIsRefusedBeforeAnythingIsSent(): void
    {
        $this->db->txOpen = true;

        try {
            TransactionGuard::mayStart(self::SITE);
            self::fail('a start inside an open transaction was allowed');
        } catch (\LogicException $e) {
            self::assertSame(self::SITE . ' starts its own transaction and must not run inside an open one', $e->getMessage());
        }

        self::assertSame([], $this->db->sent, 'no START, no ROLLBACK');
        self::assertTrue($this->db->txOpen, 'the open transaction is still open');
        self::assertSame([self::SITE], self::errorSites(), 'logged, naming the site');
        self::assertSame(['db_transaction.nested_start_refused'], DegradationMetrics::$recorded);
    }

    public function testBeginInsideATransactionIsRefusedToo(): void
    {
        $this->db->txOpen = true;

        $this->expectException(\LogicException::class);
        try {
            TransactionGuard::begin(self::SITE);
        } finally {
            self::assertSame([], $this->db->sent);
        }
    }

    /** A probe that cannot tell starts nothing: the caller takes its "START failed" path. */
    public function testAProbeThatCannotTellStartsNothing(): void
    {
        $this->db->txProbeFails = true;

        self::assertNull(TransactionGuard::mayStart(self::SITE), 'no token');
        self::assertFalse(TransactionGuard::begin(self::SITE));

        self::assertSame([], $this->db->sent, 'no START TRANSACTION');
        self::assertSame([self::SITE, self::SITE], self::errorSites());
        self::assertSame(['db_transaction.probe_unknown', 'db_transaction.probe_unknown'], DegradationMetrics::$recorded);
    }

    public function testAFailedStartIsFalse(): void
    {
        $this->db->startFails = true;

        self::assertFalse(TransactionGuard::begin(self::SITE));
        self::assertSame(['START TRANSACTION'], $this->db->sent);
        self::assertSame([], DegradationMetrics::$recorded, 'a driver error is the caller\'s to report, as before');
    }

    // ── inside(): code that must run inside a transaction ───────────────

    public function testInsideIsTrueOnlyWhenTheConnectionSaysATransactionIsOpen(): void
    {
        $this->db->txOpen = true;

        self::assertTrue(TransactionGuard::inside(self::SITE));
        self::assertSame([], $this->db->sent, 'it only asks');
        self::assertSame([], Logger::$lines);
        self::assertSame([], DegradationMetrics::$recorded);
    }

    /** No transaction open: false, logged with the site, counted. */
    public function testInsideIsFalseOutsideATransaction(): void
    {
        self::assertFalse(TransactionGuard::inside(self::SITE));

        self::assertSame([], $this->db->sent);
        self::assertSame([self::SITE], self::errorSites());
        self::assertSame(['db_transaction.required_missing'], DegradationMetrics::$recorded);
    }

    /** TransactionManager's counter does not count: only the connection does. */
    public function testInsideIgnoresTransactionManagersCounter(): void
    {
        $depth = new \ReflectionProperty(\BCC\Trust\Core\Security\TransactionManager::class, 'transactionDepth');
        $depth->setValue(null, 1); // a run that is no longer open on the connection

        try {
            self::assertFalse(TransactionGuard::inside(self::SITE));
        } finally {
            $depth->setValue(null, 0);
        }
    }

    public function testInsideIsFalseWhenTheConnectionCannotSay(): void
    {
        $this->db->txOpen       = true;
        $this->db->txProbeFails = true;

        self::assertFalse(TransactionGuard::inside(self::SITE));
        self::assertSame([self::SITE], self::errorSites());
        self::assertSame(['db_transaction.probe_unknown'], DegradationMetrics::$recorded);
    }

    /**
     * Against a bcc-core without DB\TransactionState (trust deployed first):
     * nothing is started, every time, and it says why.
     */
    public function testWithoutBccCoresProbeNothingStarts(): void
    {
        // The unit bootstrap loads TransactionState on demand; take that away
        // in this process, as an older bcc-core would.
        foreach (spl_autoload_functions() as $loader) {
            if ($loader instanceof \Closure && str_ends_with((string) (new \ReflectionFunction($loader))->getFileName(), 'bootstrap.php')) {
                spl_autoload_unregister($loader);
            }
        }
        self::assertFalse(class_exists(\BCC\Core\DB\TransactionState::class), 'fixture: no probe');

        self::assertNull(TransactionGuard::mayStart(self::SITE), 'no token');
        self::assertFalse(TransactionGuard::begin(self::SITE));
        $this->db->txOpen = true;
        self::assertFalse(TransactionGuard::inside(self::SITE), 'nor can code that must run inside one');

        self::assertSame([], $this->db->sent);
        // mayStart(), begin() (through mayStart()) and inside() each say why.
        self::assertSame([self::SITE, self::SITE, self::SITE], self::errorSites());
        self::assertStringContainsString('deploy bcc-core first', Logger::$lines[0]['message']);
        self::assertStringContainsString('deploy bcc-core first', Logger::$lines[1]['message']);
        self::assertStringContainsString('deploy bcc-core first', Logger::$lines[2]['message']);
        self::assertSame(['db_transaction.probe_unknown', 'db_transaction.probe_unknown', 'db_transaction.probe_unknown'], DegradationMetrics::$recorded);
    }
}
