<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Idempotency-claim row storage for dispute adjudication.
 *
 * Owns the wp_options-backed claim marker that prevents double-adjudication
 * when the reconciliation cron retries a dispute whose resolve transaction
 * is still in flight.
 *
 * Design invariant: {@see claim()} MUST be called from inside the same
 * TransactionManager::run() closure that performs the actual adjudication
 * mutation. Because InnoDB row-locks the wp_options UNIQUE key, two
 * concurrent callers serialise: the second's INSERT IGNORE blocks until
 * the first commits (then sees the row and returns 0) or rolls back (then
 * its own claim row is rolled back with the mutation). A committed claim
 * therefore means "mutation also committed" — not "mutation is in flight".
 *
 * Extracting this out of the DisputeAdjudicator is purely an architecture
 * fix: raw $wpdb lives in Repositories/, never in the Application/ layer.
 * The SQL and its semantics are unchanged.
 */
final class AdjudicationClaimRepository
{
    use GuardsReadFailures;

    private const OPTION_PREFIX = '_bcc_adjudicated_dispute_';

    /**
     * Attempt to claim exclusive adjudication rights for a dispute.
     *
     * Atomic via the wp_options.option_name UNIQUE key: INSERT IGNORE
     * returns 1 on first-writer win, 0 on already-claimed.
     *
     * MUST be called inside the same transaction as the adjudication
     * mutation it gates. See class-level design invariant.
     *
     * Three answers, because "already claimed" means "already carried out":
     * a write that failed must never be read as that.
     *
     * @return bool True if this caller won the claim (first writer),
     *              false if a claim for the SAME outcome is already there.
     * @throws \RuntimeException when the claim could not be written, or one
     *                           for another outcome is there
     * @throws RepositoryReadFailure when the existing claim could not be read
     */
    public function claim(int $disputeId, string $outcome): bool
    {
        global $wpdb;

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')",
            self::OPTION_PREFIX . $disputeId,
            $outcome . ':' . time()
        ));
        if ($inserted === false) {
            throw new \RuntimeException('[bcc-trust] the adjudication claim could not be written: ' . (string) $wpdb->last_error);
        }
        if ($inserted === 1) {
            return true;
        }

        // IGNORE also turns other write errors into "0 rows", so the row
        // itself has to say that it is there.
        $existing = $this->claimedOutcomeForUpdate($disputeId);
        if ($existing !== $outcome) {
            throw new \RuntimeException(
                "[bcc-trust] the adjudication claim for dispute {$disputeId} is '" . ($existing ?? 'missing') . "', expected '{$outcome}'"
            );
        }

        return false;
    }

    /**
     * The outcome a committed claim was made for, or null when the dispute
     * has none. Read from the table with a lock (never get_option(), which
     * may answer from a cache), so it belongs inside a transaction.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public function claimedOutcomeForUpdate(int $disputeId): ?string
    {
        global $wpdb;

        $value = self::runReadVar((string) $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1 FOR UPDATE",
            self::OPTION_PREFIX . $disputeId
        ), __FUNCTION__, true);

        // Stored as "<outcome>:<unix time>".
        return $value === null ? null : explode(':', $value, 2)[0];
    }
}
