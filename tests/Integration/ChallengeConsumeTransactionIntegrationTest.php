<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Observability\DegradationMetrics;
use BCC\Core\Wallet\ChallengeRepository;
use BCC\Trust\Core\Security\TransactionManager;
use PHPUnit\Framework\TestCase;

/**
 * bcc-core's challenge consumption against bcc-trust's TransactionManager,
 * on a real engine (real `$wpdb` shim over mysqli, real `wp_options`).
 *
 * ChallengeRepository asks the CONNECTION whether a transaction is open
 * (transactionState(): a SAVEPOINT / RELEASE probe, error 1305 read by
 * number through `$wpdb->dbh`). This pins that answer, and what each consume
 * path does with it, inside and outside TransactionManager::run():
 *
 *   - outside any transaction: consume() takes the challenge;
 *     consumeInTransaction() is refused;
 *   - inside run() (a real transaction) and inside a nested run() (a
 *     SAVEPOINT): the probe says inside; consume() is refused and the
 *     caller's own writes still roll back; consumeInTransaction() takes the
 *     challenge, and the caller's rollback restores it;
 *   - after a run() commits or rolls back: outside again;
 *   - with the server's messages in another language, the same answers
 *     (the probe reads the error number, not the text).
 *
 * Every production consume() caller in bcc-trust (wallet sign-in and
 * linking, the account credential confirmations) runs outside
 * TransactionManager::run(); the outside cases are theirs.
 */
final class ChallengeConsumeTransactionIntegrationTest extends TestCase
{
    private const KEY    = 'bcc_txint_challenge';
    private const MARKER = 'bcc_txint_marker';

    protected function setUp(): void
    {
        $this->clean();
        $GLOBALS['__bcc_test_transients'] = [];
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("SET SESSION lc_messages = 'en_US'");
        $this->clean();
    }

    public function testTheShimExposesTheConnectionAsWpdbDoes(): void
    {
        global $wpdb;
        self::assertTrue(isset($wpdb->dbh));
        self::assertInstanceOf(\mysqli::class, $wpdb->dbh);
    }

    public function testTheProbeFollowsTransactionManager(): void
    {
        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState(), 'nothing open');

        $seen = [];
        TransactionManager::run(static function () use (&$seen): bool {
            $seen['run'] = ChallengeRepository::transactionState();
            TransactionManager::run(static function () use (&$seen): bool {
                $seen['nested'] = ChallengeRepository::transactionState();

                return true;
            });
            $seen['after nested'] = ChallengeRepository::transactionState();

            return true;
        });
        self::assertSame(
            ['run' => ChallengeRepository::TX_INSIDE, 'nested' => ChallengeRepository::TX_INSIDE, 'after nested' => ChallengeRepository::TX_INSIDE],
            $seen
        );
        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState(), 'after the commit');

        try {
            TransactionManager::run(static function (): bool {
                throw new TxIntegrationRollback();
            });
            self::fail('the callback exception propagates');
        } catch (TxIntegrationRollback $e) {
            // rolled back
        }
        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState(), 'after the rollback');
        self::assertNoUnknownProbe();
    }

    public function testConsumeOutsideATransactionTakesTheChallengeOnce(): void
    {
        ChallengeRepository::store(self::KEY, ['nonce' => 'n1', 'expires_at' => time() + 600], 600);

        self::assertSame('n1', ChallengeRepository::consume(self::KEY)['nonce'] ?? null);
        self::assertNull(ChallengeRepository::consume(self::KEY), 'used once');
        self::assertNull(ChallengeRepository::peek(self::KEY));
    }

    /**
     * consume() opens its own transaction, so inside the caller's it is
     * refused: it must neither take the challenge nor commit the caller's
     * work on the way.
     */
    public function testConsumeInsideRunIsRefusedAndTheCallersWorkStillRollsBack(): void
    {
        ChallengeRepository::store(self::KEY, ['nonce' => 'n2', 'expires_at' => time() + 600], 600);

        $refused = false;
        try {
            TransactionManager::run(function () use (&$refused): bool {
                $this->writeMarker();
                try {
                    ChallengeRepository::consume(self::KEY);
                } catch (\LogicException $e) {
                    $refused = true;
                }
                throw new TxIntegrationRollback();
            });
        } catch (TxIntegrationRollback $e) {
            // the caller rolls back
        }

        self::assertTrue($refused, 'consume() inside run() is refused');
        self::assertFalse($this->markerExists(), 'the caller\'s write rolled back: nothing committed it');
        self::assertSame('n2', ChallengeRepository::peek(self::KEY)['nonce'] ?? null, 'the challenge is still there');
    }

    public function testConsumeInsideANestedRunIsRefusedToo(): void
    {
        ChallengeRepository::store(self::KEY, ['nonce' => 'n3', 'expires_at' => time() + 600], 600);

        $refused = false;
        TransactionManager::run(static function () use (&$refused): bool {
            TransactionManager::run(static function () use (&$refused): bool {
                try {
                    ChallengeRepository::consume(self::KEY);
                } catch (\LogicException $e) {
                    $refused = true;
                }

                return true;
            });

            return true;
        });

        self::assertTrue($refused);
        self::assertSame('n3', ChallengeRepository::peek(self::KEY)['nonce'] ?? null);
    }

    public function testConsumeInTransactionInsideRunTakesItAndARollbackRestoresIt(): void
    {
        ChallengeRepository::store(self::KEY, ['nonce' => 'n4', 'expires_at' => time() + 600], 600);

        $taken = null;
        try {
            TransactionManager::run(function () use (&$taken): bool {
                $this->writeMarker();
                $taken = ChallengeRepository::consumeInTransaction(self::KEY);
                throw new TxIntegrationRollback();
            });
        } catch (TxIntegrationRollback $e) {
            // the caller rolls back
        }
        self::assertSame('n4', $taken['nonce'] ?? null, 'taken inside the caller\'s transaction');
        self::assertSame('n4', ChallengeRepository::peek(self::KEY)['nonce'] ?? null, 'the rollback restored it');
        self::assertFalse($this->markerExists());

        TransactionManager::run(static function (): bool {
            return ChallengeRepository::consumeInTransaction(self::KEY) !== null;
        });
        self::assertNull(ChallengeRepository::peek(self::KEY), 'a commit keeps it consumed');
    }

    public function testConsumeInTransactionOutsideIsRefused(): void
    {
        ChallengeRepository::store(self::KEY, ['nonce' => 'n5', 'expires_at' => time() + 600], 600);

        $this->expectException(\LogicException::class);
        ChallengeRepository::consumeInTransaction(self::KEY);
    }

    /** The probe reads the error NUMBER: German server messages change nothing. */
    public function testTheAnswersHoldWithTheServersMessagesInAnotherLanguage(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query("SET SESSION lc_messages = 'de_DE'"), (string) $wpdb->last_error);

        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState());
        $inside = null;
        TransactionManager::run(static function () use (&$inside): bool {
            $inside = ChallengeRepository::transactionState();

            return true;
        });
        self::assertSame(ChallengeRepository::TX_INSIDE, $inside);

        ChallengeRepository::store(self::KEY, ['nonce' => 'n6', 'expires_at' => time() + 600], 600);
        self::assertSame('n6', ChallengeRepository::consume(self::KEY)['nonce'] ?? null);
        self::assertNoUnknownProbe();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function assertNoUnknownProbe(): void
    {
        self::assertSame(0, DegradationMetrics::readEvent('wallet_challenge', 'tx_probe_unknown', time()));
    }

    private function writeMarker(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::MARKER,
            '1'
        ));
    }

    private function markerExists(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", self::MARKER)) !== null;
    }

    private function clean(): void
    {
        global $wpdb;
        foreach (['_transient_' . self::KEY, '_transient_timeout_' . self::KEY, self::MARKER] as $name) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $name));
        }
    }
}

/** Thrown to make TransactionManager::run() roll back. */
final class TxIntegrationRollback extends \RuntimeException
{
}
