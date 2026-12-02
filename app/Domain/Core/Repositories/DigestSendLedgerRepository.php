<?php
/**
 * Digest Send Ledger Repository
 *
 * F-618. Owns `bcc_trust_digest_sends` — one row per (member, weekly
 * digest window) recording that the §I1 digest was mailed to that member
 * for that window, so a retried, overlapping or resumed run cannot mail
 * the same member twice.
 *
 * The row IS the decision, not a note about it: {@see claimOrUnknown()}
 * performs an `INSERT IGNORE` whose PK collision is the "already sent"
 * answer, in one round-trip with no read-then-write race. Modelled on
 * `PostReachRepository::claimDailyViewer()`, which solves the same
 * problem with the same primitive.
 *
 * ⚠⚠ THE SAFE DIRECTION IS THE OPPOSITE OF POST-REACH'S, so do not copy
 * a caller across. There, an undecidable claim counts the view as
 * non-unique, because under-counting a metric beats over-counting it.
 * Here an undecidable claim means DO NOT SEND: a missed digest is one
 * quiet week, a duplicated digest is a second email in a real person's
 * inbox and the defect this ledger exists to stop. That matches the
 * stance `DigestService::isExcluded()` already takes in as many words —
 * "for a mailer, not sending is the safe failure".
 *
 * `TableRegistry::exists()` (not `existsOrUnknown()`) is the right probe
 * here for the same reason: it reads an untrustworthy answer as false,
 * and every missing-table branch below is the strict one.
 *
 * Every datetime here is UTC; the schema file's docblock says why this
 * table does not follow the site-local `created_at` convention.
 *
 * @package BCC\Trust\Core\Repositories
 * @since F-618 (2026-12-02)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class DigestSendLedgerRepository
{
    /**
     * Rows older than this are swept. A row only has to outlive its own
     * window, so two windows is already generous — deleting a row early
     * is the one failure here that could let a member be mailed twice,
     * and this leaves a full week of slack either side.
     *
     * Kept at two windows rather than longer on purpose: the ledger holds
     * one row per mailed member per window, so the horizon is what decides
     * the steady-state row count, and that count has to stay under the
     * alarm watermark named on self::MAX_ROWS.
     */
    public const MAX_AGE_SECONDS = 1209600; // 14 days = two windows

    /**
     * Row-cap backstop, per the retention contract in the schema docblock.
     *
     * ⚠⚠ THIS CAP MUST STAY BELOW `RetentionHealthSnapshot`'s watermark
     * (`DEFAULT_ALARM_THRESHOLD`, 250_000, overridable by
     * `BCC_RETENTION_ALARM_THRESHOLD`). That snapshot applies ONE threshold
     * to every table in `RetentionHealthRepository::rowCounts()`, and this
     * table is registered there — so a cap above the watermark would make a
     * perfectly healthy table read as permanently "overgrown" in
     * /system/health: an alarm that is always on, and therefore useless.
     * `PostReachRepository::DEDUPE_MAX_ROWS` records shipping exactly that
     * bug (a 500_000 cap against the 250_000 watermark), which is why this
     * one starts where it does.
     */
    public const MAX_ROWS = 200000;

    /**
     * F-618 item 5: the shortest gap allowed between two digests to the
     * same member. Six days, not seven, on purpose.
     *
     * A weekly cadence puts 7 days between scheduled sends, so a 6-day
     * floor never blocks one, and it keeps a day of slack for the drift
     * the schedule already documents: a cron that fires late, and the
     * DST hour where two runs can disagree about the slot. Exactly 7
     * days would make a send that drifted an hour early skip the whole
     * week. A manual run in the same week is hours or days from the last
     * send, so it is always inside the floor.
     */
    public const MIN_RESEND_INTERVAL_SECONDS = 518400; // 6 days

    private const CLEANUP_BATCH_SIZE     = 1000;
    private const CLEANUP_MAX_ITERATIONS = 50;

    private static function table(): string
    {
        return TableRegistry::digestSends();
    }

    private static function installed(): bool
    {
        return TableRegistry::exists(self::table());
    }

    /**
     * Claim the right to mail $userId their digest for $windowStart.
     *
     * @param string $windowStart UTC 'Y-m-d H:i:s' of the weekly slot this
     *                            run belongs to — a STABLE bucket, never
     *                            the run's own start time.
     * @return bool|null TRUE  = this caller won the claim and MUST send,
     *                   FALSE = already mailed for this window, so skip,
     *                   NULL  = undecidable (not installed, bad input, or
     *                           a DB error) — skip as well; see the class
     *                           docblock for why that is the direction.
     */
    public static function claimOrUnknown(int $userId, string $windowStart): ?bool
    {
        if ($userId <= 0 || $windowStart === '' || !self::installed()) {
            return null;
        }

        global $wpdb;
        $table = self::table();

        $affected = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table} (user_id, window_start, sent_at)
             VALUES (%d, %s, %s)",
            $userId,
            $windowStart,
            current_time('mysql', true)
        ));

        if ($affected === false) {
            self::logWriteFailure('claim');
            return null;
        }

        return (int) $affected === 1;
    }

    /**
     * Give a won claim back, so a later run may retry this member.
     *
     * Called ONLY when the send itself failed after the claim was won.
     * DigestService documents fail-soft delivery — "a wp_mail() failure
     * for one user logs but does not abort the cron. The next run sees the
     * same unread rows" — and a claim left behind by a failed send would
     * silently convert that documented retry into a permanent drop for the
     * rest of the window.
     *
     * @return bool False only on DB error, which this already logs.
     */
    public static function release(int $userId, string $windowStart): bool
    {
        if ($userId <= 0 || $windowStart === '' || !self::installed()) {
            return false;
        }

        global $wpdb;

        $deleted = $wpdb->delete(
            self::table(),
            ['user_id' => $userId, 'window_start' => $windowStart],
            ['%d', '%s']
        );

        if ($deleted === false) {
            self::logWriteFailure('release');
            return false;
        }

        return true;
    }

    /**
     * Sweep the ledger: age TTL first, then an overflow trim.
     *
     * Lifted from `PostReachRepository::sweepDedupe()` — same footgun (a
     * ledger quietly becoming an append-only junk drawer), the same
     * bounded batching so a stalled sweep cannot take one long lock that
     * blocks the send path's claims, and the same F-101 discipline: an
     * unreadable COUNT must not be treated as 0 and must never drive a
     * destructive trim.
     *
     * @return array{deleted_age: int, deleted_overflow: int, remaining: int|null}
     *         `remaining` is null when the count could not be read.
     */
    public static function sweep(
        int $maxAgeSeconds = self::MAX_AGE_SECONDS,
        int $maxRows = self::MAX_ROWS
    ): array {
        // ⚠ The floor is load-bearing: a caller — or a future "tidy up"
        // edit — passing a horizon shorter than one window would delete
        // live claims and reopen the duplicate send this table prevents.
        $maxAgeSeconds = max(8 * DAY_IN_SECONDS, $maxAgeSeconds);
        $maxRows       = max(1000, $maxRows);

        if (!self::installed()) {
            return ['deleted_age' => 0, 'deleted_overflow' => 0, 'remaining' => null];
        }

        global $wpdb;
        $table = self::table();

        $cutoff     = gmdate('Y-m-d H:i:s', time() - $maxAgeSeconds);
        $deletedAge = 0;
        for ($i = 0; $i < self::CLEANUP_MAX_ITERATIONS; $i++) {
            $n = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE window_start < %s LIMIT %d",
                $cutoff,
                self::CLEANUP_BATCH_SIZE
            ));
            if ($n === false) {
                self::logWriteFailure('sweep_age');
                break;
            }
            $deletedAge += (int) $n;
            if ((int) $n < self::CLEANUP_BATCH_SIZE) {
                break;
            }
        }

        // Overflow trim, sized from a REAL count. Oldest windows first,
        // which is also the only order that cannot delete a live claim
        // while an older one survives.
        $remaining       = self::countRows();
        $deletedOverflow = 0;

        if ($remaining !== null && $remaining > $maxRows) {
            $excess = $remaining - $maxRows;
            for ($i = 0; $i < self::CLEANUP_MAX_ITERATIONS && $excess > 0; $i++) {
                $batch = min($excess, self::CLEANUP_BATCH_SIZE);
                $n     = $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$table} ORDER BY window_start ASC LIMIT %d",
                    $batch
                ));
                if ($n === false) {
                    self::logWriteFailure('sweep_overflow');
                    break;
                }
                $deletedOverflow += (int) $n;
                $excess          -= (int) $n;
                if ((int) $n < $batch) {
                    break; // table drained faster than the estimate
                }
            }
            $remaining -= $deletedOverflow;
        }

        return [
            'deleted_age'      => $deletedAge,
            'deleted_overflow' => $deletedOverflow,
            'remaining'        => $remaining,
        ];
    }

    /**
     * Row count, or NULL when it could not be read. Null is not 0: the
     * overgrown-table alarm must be able to say "I don't know".
     */
    /**
     * Which of these members has been mailed since $sinceUtc?
     *
     * ⚠⚠ WHY A RECENCY FLOOR AND NOT THE WINDOW KEY ALONE. The window
     * key is the most recent slot at or before the run, so a manual run
     * BEFORE the slot and the scheduled run AT it land in DIFFERENT
     * buckets and the primary key cannot see the duplicate at all: a
     * Sunday 18:00 "Run now" followed by the Monday 09:00 cron mailed the
     * same member twice, fifteen hours apart. The owner's rule is one
     * digest per member per week HOWEVER it was sent, which the bucket
     * implements in one order only, so the run also refuses anyone mailed
     * within {@see self::MIN_RESEND_INTERVAL_SECONDS}. The PK remains the
     * backstop for the same-bucket case, for an overlapping run and for a
     * run resumed after a crash — it is the only guard that survives one.
     *
     * Batched deliberately: the run pages 500 opt-ins at a time, so this
     * is ONE read per page and not one per member.
     *
     * @param  list<int> $userIds
     * @return array<int, true>|null The set of members already mailed, or
     *         null when the ledger could not answer. A caller MUST treat
     *         null as "already mailed": for a mailer, not sending is the
     *         safe failure, which is the direction
     *         {@see \BCC\Trust\Core\Services\DigestService::isExcluded()}
     *         already takes for an unreadable standing check. The opposite
     *         choice would mail everyone again whenever this read broke.
     */
    public static function mailedSince(array $userIds, string $sinceUtc): ?array
    {
        $ids = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);

        if ($ids === [] || $sinceUtc === '') {
            return [];
        }
        if (!self::installed()) {
            return null;
        }

        global $wpdb;
        $table = self::table();

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // Variadic spread, not an args array: that is this codebase's
        // convention for a dynamic IN list (AttestationRepository.php:374),
        // which PHPStan types cleanly here (an ignore for it is reported as
        // unmatched, so do not add one back).
        $prepared = $wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$table}
              WHERE sent_at >= %s AND user_id IN ({$placeholders})",
            $sinceUtc,
            ...$ids
        );
        if (!is_string($prepared)) {
            return null;
        }

        self::clearLastError();
        $ok = $wpdb->query($prepared);

        if ($ok === false || self::readFailed()) {
            self::logWriteFailure('mailed_since');
            return null;
        }

        /** @var list<object{user_id?: int|numeric-string}>|mixed $rows */
        $rows = $wpdb->last_result;
        if (!is_array($rows)) {
            return null;
        }

        $mailed = [];
        foreach ($rows as $row) {
            $id = (int) ($row->user_id ?? 0);
            if ($id > 0) {
                $mailed[$id] = true;
            }
        }

        return $mailed;
    }

    public static function countRows(): ?int
    {
        if (!self::installed()) {
            return null;
        }

        global $wpdb;
        $table = self::table();

        self::clearLastError();
        $ok = $wpdb->query("SELECT COUNT(*) AS n FROM {$table}");

        if ($ok === false || self::readFailed()) {
            return null;
        }

        /** @var list<object{n?: int|numeric-string}>|mixed $rows */
        $rows = $wpdb->last_result;

        return is_array($rows) && isset($rows[0]) ? (int) ($rows[0]->n ?? 0) : 0;
    }

    /**
     * Clear `$wpdb->last_error` before a read.
     *
     * ⚠⚠ A METHOD, not an inline assignment, and that is the point:
     * assigning `$wpdb->last_error = ''` inline narrows the property to the
     * literal `''` for PHPStan, which then proves the later `!== ''` check
     * always false and fails level 8. It cannot see that `query()` mutates
     * the property in between. `PostReachRepository::clearLastError()`
     * carries the full rationale; this is the same shape, and Core uses this
     * idiom rather than the Onchain `GuardsReadFailures` trait by decision.
     */
    private static function clearLastError(): void
    {
        global $wpdb;

        $wpdb->last_error = '';
    }

    private static function readFailed(): bool
    {
        global $wpdb;

        return (string) $wpdb->last_error !== '';
    }

    private static function logWriteFailure(string $what): void
    {
        global $wpdb;

        if (!class_exists('\\BCC\\Core\\Log\\Logger')) {
            return;
        }

        \BCC\Core\Log\Logger::error('[bcc-trust] digest send ledger write failed', [
            'what'  => $what,
            'error' => (string) $wpdb->last_error,
        ]);
    }
}
