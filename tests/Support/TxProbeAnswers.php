<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

/**
 * F-599: answers bcc-core DB\TransactionState's probe (SAVEPOINT, then
 * RELEASE SAVEPOINT) the way MySQL 8 and MariaDB do, for a $wpdb double whose
 * code reaches TransactionGuard:
 *   - START TRANSACTION / BEGIN open a transaction; COMMIT / ROLLBACK end it
 *     (tracked only: the double still answers and records them itself);
 *   - SAVEPOINT succeeds; RELEASE SAVEPOINT succeeds inside a transaction
 *     and, outside one, fails with "SAVEPOINT <name> does not exist" (error
 *     1305; a double has no mysqli link, so the probe reads the message).
 *
 * A double `use`s it and asks answerTxProbe() first in query(), returning
 * its answer when it is not null; the probe's own statements then never
 * reach the double's log. Set $txOpen for a transaction the test opened
 * elsewhere, or $txProbeFails for a probe that cannot tell (SAVEPOINT fails).
 *
 * The same semantics as bcc-core's tests/Stubs/challenge-tx-wpdb.php, which
 * tests the probe itself.
 */
trait TxProbeAnswers
{
    public bool $txOpen = false;
    public bool $txProbeFails = false;
    public bool $suppressErrors = false;
    public string $last_error = '';

    public function suppress_errors(bool $suppress = true): bool
    {
        $was                  = $this->suppressErrors;
        $this->suppressErrors = $suppress;
        return $was;
    }

    /**
     * The probe's answer for a probe statement, or null for any other
     * statement (the double answers it). Tracks START / COMMIT / ROLLBACK.
     */
    protected function answerTxProbe(string $sql): int|false|null
    {
        $flat = strtoupper(trim((string) preg_replace('/\s+/', ' ', $sql)));
        if ($flat === 'START TRANSACTION' || $flat === 'BEGIN') {
            $this->txOpen = true;
            return null;
        }
        if ($flat === 'COMMIT' || $flat === 'ROLLBACK') {
            $this->txOpen = false;
            return null;
        }
        if (preg_match('/\ASAVEPOINT\s+(\S+)\z/i', trim($sql))) {
            return $this->txProbeFails ? false : 0;
        }
        if (preg_match('/\ARELEASE\s+SAVEPOINT\s+(\S+)\z/i', trim($sql), $m)) {
            if ($this->txOpen) {
                return 0;
            }
            $this->last_error = 'SAVEPOINT ' . $m[1] . ' does not exist';
            return false;
        }
        return null;
    }
}
