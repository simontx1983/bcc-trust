<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Security\TransactionManager;
use PHPUnit\Framework\TestCase;

/**
 * TransactionManager asks the connection whether a transaction is open
 * before starting or nesting one (bcc-core ChallengeRepository::
 * transactionState()), on every entry, on a real engine. CI runs this suite
 * on MySQL 8 and on MariaDB 11.8.
 *
 *   depth 0, nothing open    → run() opens the transaction (control)
 *   depth 0, already open    → refused, nothing started or nested, the
 *                              caller's own work stays the caller's
 *   depth 0, cannot tell     → refused (retryable), nothing started
 *   depth > 0, inside        → nested (a SAVEPOINT): the outer rollback
 *                              undoes the nested work too
 *   depth > 0, cannot tell   → still nested, never a new transaction
 *   depth > 0, nothing open  → a stale counter: reset, and run() opens the
 *                              transaction
 */
final class TransactionManagerConnectionProbeIntegrationTest extends TestCase
{
    private const MARK_OUTER  = 'bcc_tmprobe_outer';
    private const MARK_INNER  = 'bcc_tmprobe_inner';
    private const MARK_CALLER = 'bcc_tmprobe_caller';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->clean();
        Logger::reset();
        self::setDepth(0);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('ROLLBACK');
        self::setDepth(0);
        $this->clean();
    }

    public function testRunOpensATransactionWhenNoneIsOpen(): void
    {
        TransactionManager::run(function (): bool {
            $this->mark(self::MARK_OUTER);

            return true;
        });

        self::assertTrue($this->marked(self::MARK_OUTER));
        self::assertSame(0, self::depth());
    }

    /**
     * A transaction this class did not open is already active: refused,
     * loudly, and the caller's work is not committed by it (the caller's
     * own ROLLBACK still removes it).
     */
    public function testRunInsideATransactionItDidNotOpenIsRefused(): void
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        $this->mark(self::MARK_CALLER);

        $called = false;
        try {
            TransactionManager::run(static function () use (&$called): bool {
                $called = true;

                return true;
            });
            self::fail('run() inside a foreign transaction must be refused');
        } catch (\LogicException $e) {
            self::assertStringContainsString('did not open', $e->getMessage());
        }
        self::assertFalse($called, 'the callback never ran');
        self::assertSame(0, self::depth());
        self::assertTrue(self::logged('error', 'refused: a transaction it did not open'));

        $wpdb->query('ROLLBACK');
        self::assertFalse($this->marked(self::MARK_CALLER), 'nothing committed the caller\'s work');
    }

    public function testRunRefusesWhenTheConnectionCannotBeAsked(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/^SAVEPOINT bcc_txprobe_/';

        $called = false;
        try {
            TransactionManager::run(static function () use (&$called): bool {
                $called = true;

                return true;
            });
            self::fail('run() must refuse when the probe cannot answer');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not tell', $e->getMessage());
        }
        self::assertFalse($called);
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        self::assertSame(0, self::depth());
        self::assertTrue(self::logged('error', 'could not tell whether a transaction is open'));
    }

    /** Nested work belongs to the outer transaction: the outer rollback undoes both. */
    public function testANestedRunIsPartOfTheOuterTransaction(): void
    {
        try {
            TransactionManager::run(function (): bool {
                $this->mark(self::MARK_OUTER);
                TransactionManager::run(function (): bool {
                    $this->mark(self::MARK_INNER);

                    return true;
                });
                throw new TmProbeRollback();
            });
        } catch (TmProbeRollback $e) {
            // the outer run rolls back
        }

        self::assertFalse($this->marked(self::MARK_OUTER), 'outer work rolled back');
        self::assertFalse($this->marked(self::MARK_INNER), 'nested work rolled back with it');
        self::assertFalse(self::logged('warning', 'Stale transactionDepth reset'), 'a live nesting is never taken for a stale counter');
    }

    /** Inside a run, a probe that cannot answer keeps the nested call nested. */
    public function testANestedRunWhoseProbeCannotAnswerStaysNested(): void
    {
        global $wpdb;
        try {
            TransactionManager::run(function () use ($wpdb): bool {
                $this->mark(self::MARK_OUTER);
                $wpdb->failQueriesMatching = '/^SAVEPOINT bcc_txprobe_/';
                TransactionManager::run(function () use ($wpdb): bool {
                    $wpdb->clearFaultInjection();
                    $this->mark(self::MARK_INNER);

                    return true;
                });
                throw new TmProbeRollback();
            });
        } catch (TmProbeRollback $e) {
            // the outer run rolls back
        }

        self::assertFalse($this->marked(self::MARK_OUTER));
        self::assertFalse($this->marked(self::MARK_INNER), 'still nested: no new transaction was opened');
    }

    /** A counter left above zero with nothing open is reset, and run() opens the transaction. */
    public function testAStaleCounterIsResetAndTheTransactionOpened(): void
    {
        self::setDepth(2);

        try {
            TransactionManager::run(function (): bool {
                $this->mark(self::MARK_OUTER);
                throw new TmProbeRollback();
            });
        } catch (TmProbeRollback $e) {
            // a real transaction: the rollback undoes the write
        }

        self::assertFalse($this->marked(self::MARK_OUTER), 'it ran in a real transaction, which rolled back');
        self::assertTrue(self::logged('warning', 'Stale transactionDepth reset'));
        self::assertSame(0, self::depth());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function depth(): int
    {
        return (int) (new \ReflectionProperty(TransactionManager::class, 'transactionDepth'))->getValue();
    }

    private static function setDepth(int $depth): void
    {
        (new \ReflectionProperty(TransactionManager::class, 'transactionDepth'))->setValue(null, $depth);
    }

    private static function logged(string $level, string $needle): bool
    {
        foreach (Logger::$lines as $line) {
            if ($line['level'] === $level && str_contains($line['message'], $needle)) {
                return true;
            }
        }

        return false;
    }

    private function mark(string $name): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            '1'
        ));
    }

    private function marked(string $name): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $name)) !== null;
    }

    private function clean(): void
    {
        global $wpdb;
        foreach ([self::MARK_OUTER, self::MARK_INNER, self::MARK_CALLER] as $name) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $name));
        }
    }
}

/** Thrown to make TransactionManager::run() roll back. */
final class TmProbeRollback extends \RuntimeException
{
}
