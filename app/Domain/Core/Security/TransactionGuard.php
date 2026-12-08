<?php
/**
 * Transaction guard: code that starts its own transaction asks the
 * connection first.
 *
 * @package BCC\Trust\Core\Security
 */

namespace BCC\Trust\Core\Security;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every direct START TRANSACTION in bcc-trust goes through here
 * (TransactionManager::run() aside, which manages its own), so it starts only
 * when the connection says no transaction is open: bcc-core's
 * DB\TransactionState::current(), never a PHP counter, so a transaction
 * opened anywhere is seen. A source-pin test (TransactionGuardWiringTest)
 * fails on a START TRANSACTION anywhere else.
 *
 * - A transaction already open: REFUSED with a LogicException, before
 *   anything is sent, so the open transaction is left exactly as it was.
 *   Counted as `db_transaction/nested_start_refused`, logged with the site.
 * - The connection cannot say: NOT started; the caller takes the path it
 *   takes when START TRANSACTION fails. Counted as
 *   `db_transaction/probe_unknown`, logged with the site. That includes a
 *   bcc-core without DB\TransactionState: deploy bcc-core first.
 * - No transaction open: START TRANSACTION, exactly as before.
 *
 * ⚠ Call mayStart() BEFORE the try whose catch rolls back, and take the
 * failed-start path there when it returns null; call start() where the START
 * TRANSACTION was. A refusal, or a "cannot say", handled inside that try
 * would reach its ROLLBACK, which rolls back a transaction this code did not
 * start, and some of those catches return instead of rethrowing. begin()
 * does both, for code with no such try.
 *
 * start() takes the token mayStart() returned, once: nothing sends START
 * TRANSACTION without a fresh "no transaction is open" from the connection.
 *
 * The other direction, inside(): code that must run INSIDE a transaction (a
 * SELECT … FOR UPDATE that must hold its lock, writes that must commit
 * together) asks the same connection, not TransactionManager's counter. So
 * a transaction opened anywhere counts, and a counter left over from a run
 * that is no longer open does not. Not open: counted as
 * `db_transaction/required_missing`; cannot say: `probe_unknown`. Each is
 * logged with the site, and the caller refuses as it always has.
 */
final class TransactionGuard
{
    /**
     * Tokens mayStart() has handed out that start() has not taken yet. Weak,
     * so a token dropped unused (an early return) is not kept.
     *
     * @var \WeakMap<object, true>|null
     */
    private static ?\WeakMap $tokens = null;

    /**
     * May this site start its own transaction?
     *
     * @param string $site who is asking (`Class::method`), for the log
     * @return object|null a token for start(): no transaction is open; null:
     *                     the connection could not say, so do not start (take
     *                     the failed-start path, before any try that rolls back)
     * @throws \LogicException when a transaction is already open
     */
    public static function mayStart(string $site): ?object
    {
        if (!class_exists(\BCC\Core\DB\TransactionState::class)) {
            \BCC\Core\Log\Logger::error('[TransactionGuard] bcc-core has no DB\\TransactionState; transaction not started (deploy bcc-core first)', [
                'site' => $site,
            ]);
            self::countProbeUnknown();
            return null;
        }

        $state = \BCC\Core\DB\TransactionState::current();
        if ($state === \BCC\Core\DB\TransactionState::OUTSIDE) {
            $token = new \stdClass();
            self::$tokens ??= new \WeakMap();
            self::$tokens[$token] = true;
            return $token;
        }
        if ($state === \BCC\Core\DB\TransactionState::INSIDE) {
            \BCC\Core\Log\Logger::error('[TransactionGuard] refused: this code starts its own transaction, and one is already open', [
                'site' => $site,
            ]);
            self::countNestedStartRefused();
            throw new \LogicException($site . ' starts its own transaction and must not run inside an open one');
        }

        \BCC\Core\Log\Logger::error('[TransactionGuard] could not tell whether a transaction is open; transaction not started', [
            'site' => $site,
        ]);
        self::countProbeUnknown();
        return null;
    }

    /**
     * START TRANSACTION, with the token mayStart() returned.
     *
     * @param object $token mayStart()'s token; each one starts once
     * @return bool false when the statement failed (no transaction is open)
     * @throws \LogicException for a token mayStart() did not hand out, or one
     *                         already used: nothing is sent
     */
    public static function start(object $token): bool
    {
        if (self::$tokens === null || !isset(self::$tokens[$token])) {
            \BCC\Core\Log\Logger::error('[TransactionGuard] refused: start() takes the token mayStart() returned, once; transaction not started');
            throw new \LogicException('TransactionGuard::start() takes the token mayStart() returned, once');
        }
        unset(self::$tokens[$token]);

        global $wpdb; // Exemption: transaction control statements cannot be abstracted behind a repository.
        return $wpdb->query('START TRANSACTION') !== false;
    }

    /**
     * mayStart() and start() together, for code whose START TRANSACTION is
     * not inside a try that rolls back.
     *
     * @param string $site who is asking (`Class::method`), for the log
     * @return bool false: not started (the connection could not say, or the
     *              statement failed)
     * @throws \LogicException when a transaction is already open
     */
    public static function begin(string $site): bool
    {
        $token = self::mayStart($site);
        return $token !== null && self::start($token);
    }

    /**
     * Is a transaction open on this connection, for code that must run
     * inside one?
     *
     * @param string $site who is asking (`Class::method`), for the log
     * @return bool true only when the connection says a transaction is open;
     *              false when none is, or the connection cannot say (logged
     *              and counted; the caller refuses as it always has)
     */
    public static function inside(string $site): bool
    {
        if (!class_exists(\BCC\Core\DB\TransactionState::class)) {
            \BCC\Core\Log\Logger::error('[TransactionGuard] bcc-core has no DB\\TransactionState; cannot tell whether a transaction is open (deploy bcc-core first)', [
                'site' => $site,
            ]);
            self::countProbeUnknown();
            return false;
        }

        $state = \BCC\Core\DB\TransactionState::current();
        if ($state === \BCC\Core\DB\TransactionState::INSIDE) {
            return true;
        }
        if ($state === \BCC\Core\DB\TransactionState::OUTSIDE) {
            \BCC\Core\Log\Logger::error('[TransactionGuard] refused: this code must run inside a transaction, and none is open', [
                'site' => $site,
            ]);
            self::countRequiredMissing();
            return false;
        }

        \BCC\Core\Log\Logger::error('[TransactionGuard] could not tell whether a transaction is open; refused', [
            'site' => $site,
        ]);
        self::countProbeUnknown();
        return false;
    }

    private static function countRequiredMissing(): void
    {
        if (class_exists(\BCC\Core\Observability\DegradationMetrics::class)) {
            \BCC\Core\Observability\DegradationMetrics::record('db_transaction', 'required_missing');
        }
    }

    private static function countNestedStartRefused(): void
    {
        if (class_exists(\BCC\Core\Observability\DegradationMetrics::class)) {
            \BCC\Core\Observability\DegradationMetrics::record('db_transaction', 'nested_start_refused');
        }
    }

    private static function countProbeUnknown(): void
    {
        if (class_exists(\BCC\Core\Observability\DegradationMetrics::class)) {
            \BCC\Core\Observability\DegradationMetrics::record('db_transaction', 'probe_unknown');
        }
    }
}
