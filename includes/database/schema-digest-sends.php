<?php
/**
 * Digest Sends Table Schema
 *
 * F-618. One row per (member, digest window) recording that the §I1 weekly
 * email digest was actually mailed to that member for that window. The row
 * IS the "already sent" answer: the PRIMARY KEY collision is what makes a
 * second send a no-op rather than a second email.
 *
 * ── WHY A LEDGER AND NOT A CURSOR ────────────────────────────────────
 * {@see \BCC\Trust\Core\Services\DigestService} documents the opposite
 * stance — "cursor by timestamp, not by last digest at" — and that stance
 * is still right for CHOOSING CONTENT: each run reads the trailing window
 * of unread rows, so a member who catches up between runs correctly gets
 * nothing. What a content cursor cannot do is answer "was this member
 * already mailed for this window", and that is a different question with a
 * different failure mode: the unread rows are still unread after a send,
 * so a second run over the same window composes the same email again.
 * This table answers only the second question. The DigestService docblock
 * carries the same note so the two cannot be read as contradicting.
 *
 * ── THE WINDOW KEY ───────────────────────────────────────────────────
 * `window_start` is the digest's weekly SLOT — the most recent occurrence
 * of the admin-chosen weekday + hour at or before the run — not the run's
 * own start time and not the lookback cutoff. A stable bucket is the whole
 * point: two runs ten minutes apart have different "now" and different
 * lookback cutoffs, and would therefore both send if either of those were
 * the key. It follows the SEND cadence (weekly), never the configurable
 * lookback window, which may be anywhere from 1 to 30 days.
 *
 * Consequence, decided by the project owner (2026-12-02): one digest per
 * member per week however it was sent, so a manual "Run now" counts as
 * that week's digest for the members it reached and the scheduled run
 * skips them.
 *
 * ⚠⚠ THAT RULE TAKES TWO GUARDS, AND THIS KEY IS ONLY ONE OF THEM.
 * `window_start` is the most recent slot at or before the run, so it
 * holds only when the manual run comes AFTER the slot. A manual run
 * BEFORE it records the previous slot's key, the scheduled run then opens
 * a new one, and the primary key cannot see the duplicate at all: a
 * Sunday 18:00 "Run now" followed by the Monday 09:00 cron mailed the
 * same member twice, fifteen hours apart. So the run ALSO skips anyone
 * whose `sent_at` is inside
 * `DigestSendLedgerRepository::MIN_RESEND_INTERVAL_SECONDS`, which holds
 * in both orders. This key remains the backstop for the same-bucket case,
 * for two overlapping runs, and for a run resumed after a crash — it is
 * the only one of the two that survives one.
 *
 * ⚠⚠ EVERY DATETIME IN THIS TABLE IS UTC. `window_start` is
 * `gmdate()` of the slot timestamp and `sent_at` is written explicitly as
 * `current_time('mysql', true)`. This is deliberately NOT the site-local
 * `created_at` convention some older BCC tables use (F-87 L3), because
 * `window_start` is an identity rather than an observation and must not
 * shift under a timezone change. Compare it against UTC cutoffs only;
 * `SiteClock` helpers do not belong here.
 *
 * ── RETENTION ────────────────────────────────────────────────────────
 * Rows are only needed until their window has passed, so this follows the
 * belt-and-suspenders contract `schema-post-view-dedupe.php` documents:
 * an age TTL *and* a row cap, swept in bounded batches, with the table
 * registered in `RetentionHealthRepository` so a stalled prune has
 * something watching it. The TTL is two windows, which leaves a full week
 * of slack around the one week correctness needs — deleting a row early
 * is the one failure here that could let a member be mailed twice. It is
 * not longer than that because the horizon decides the steady-state row
 * count, and that count has to stay under the shared overgrown-table
 * watermark; `DigestSendLedgerRepository::MAX_ROWS` carries the arithmetic.
 *
 * Unlike the post-view dedupe table this one holds a real `user_id`: it
 * records a mail this member was sent, which the site must be able to
 * account for. There is nothing to pseudonymise — a one-way hash would
 * make the ledger unusable for its only purpose — and the row is deleted
 * with the member on account erasure along with the rest of their data:
 * the table is listed in the purge map `UserLifecycleService::onUserDeleted()`
 * hands to `PageReadModelRepository::deleteUserData()`, so erasure removes it
 * immediately rather than waiting for the TTL to age it out up to two
 * windows later.
 *
 * @package BCC_Trust
 * @subpackage Database
 * @since F-618 (2026-12-02)
 */

if (!defined('ABSPATH')) {
    exit;
}

function bcc_trust_create_digest_sends_table(): void {
    global $wpdb;

    $table   = $wpdb->prefix . 'bcc_trust_digest_sends';
    $charset = $wpdb->get_charset_collate();

    // PRIMARY KEY (user_id, window_start): the collision IS the "already
    // sent this window" answer, so the uniqueness is load-bearing and not
    // merely an index. `idx_window_start` serves both the age cutoff
    // (`WHERE window_start < %s`) and the row-cap trim
    // (`ORDER BY window_start ASC LIMIT %d`).
    $sql = "CREATE TABLE {$table} (
        user_id BIGINT UNSIGNED NOT NULL,
        window_start DATETIME NOT NULL,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, window_start),
        KEY idx_window_start (window_start)
    ) ENGINE=InnoDB {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    \BCC\Core\Log\Logger::info('[bcc-trust] Digest sends table installed', []);
}
