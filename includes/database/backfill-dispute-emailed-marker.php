<?php
/**
 * One-shot backfill — mark already-claimed reporter-result emails as settled.
 *
 * `wp_bcc_disputes.resolved_notified_at` is the CLAIM marker of the
 * claim-before-send pattern. It used to double as the "sent" marker, which
 * is why the stuck-claim reset could not tell a delivered email from a dead
 * worker and re-mailed reporters. The new `resolved_emailed_at` column is the
 * SETTLED marker (delivered, or nothing to deliver to), and the reset now
 * touches only rows that are claimed and not settled.
 *
 * Every row that already carries a claim at deploy time is indistinguishable
 * from a delivered one, and mailing every past reporter a second time is the
 * worse error, so each such row is stamped settled with its own claim time.
 * Rows with no claim are untouched: they are genuinely unsent and the normal
 * reconcile still picks them up.
 *
 * Until this migration completes, the scheduler skips both the stuck-claim
 * reset and the pending-email sweep (DisputeRepository::emailedMarkerReady()),
 * so no tick can run between the column existing and the rows being stamped.
 *
 * Status contract (migration-runner callback):
 *   - DB error (including the column not existing yet) → INCOMPLETE (fail closed)
 *   - batch cap hit, rows may remain                   → MORE (resume next request)
 *   - zero rows remain                                 → COMPLETE
 *
 * Idempotent and bounded: explicit predicate, LIMITed batches, no wildcard.
 * The inventory log carries a count only, never ids.
 *
 * @package BCC_Trust
 * @subpackage Database
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bcc_trust_backfill_dispute_emailed_marker')) {

    /**
     * The runner calls this with no arguments; the parameters exist so a test
     * can drive the batch cap without thousands of rows.
     */
    function bcc_trust_backfill_dispute_emailed_marker(int $batchSize = 500, int $maxBatches = 20): string
    {
        global $wpdb;

        $table       = $wpdb->prefix . 'bcc_disputes';
        $predicate   = 'resolved_notified_at IS NOT NULL AND resolved_emailed_at IS NULL';

        // Read-only inventory first. A missing column makes this query fail,
        // which is the fail-closed signal (the schema pass has not run yet).
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $remaining = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$predicate}");
        if ($remaining === null || $wpdb->last_error !== '') {
            return BCC_TRUST_MIGRATION_INCOMPLETE;
        }
        $remaining = (int) $remaining;

        \BCC\Core\Log\Logger::info('[bcc-trust] dispute emailed-marker backfill inventory', [
            'table'     => $table,
            'predicate' => $predicate,
            'count'     => $remaining,
        ]);

        $stamped = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $affected = $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                    SET resolved_emailed_at = resolved_notified_at
                  WHERE {$predicate}
                  LIMIT %d",
                $batchSize
            ));
            if ($affected === false) {
                return BCC_TRUST_MIGRATION_INCOMPLETE;
            }
            $stamped += (int) $affected;
            if ((int) $affected < $batchSize) {
                \BCC\Core\Log\Logger::info('[bcc-trust] dispute emailed-marker backfill complete', [
                    'table'        => $table,
                    'rows_updated' => $stamped,
                ]);
                return BCC_TRUST_MIGRATION_COMPLETE;
            }
        }

        \BCC\Core\Log\Logger::info('[bcc-trust] dispute emailed-marker backfill: batch cap reached', [
            'table'        => $table,
            'rows_updated' => $stamped,
        ]);
        return BCC_TRUST_MIGRATION_MORE;
    }
}
