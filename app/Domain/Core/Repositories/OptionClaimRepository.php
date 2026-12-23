<?php
/**
 * Option Claim Repository
 *
 * F-618. A time-windowed, ATOMIC "may I run this now?" claim stored in one
 * `wp_options` row, for jobs that must not start twice at once however many
 * doors can start them.
 *
 * ── WHY THIS EXISTS RATHER THAN get_option() + update_option() ───────
 * The read-then-write shape is a race, not a cooldown: two requests both
 * read the same stamp, both find it old enough, and both proceed. That is
 * the defect this class removes, and it removes it the way the codebase
 * already proves works — the `wp_options.option_name` UNIQUE key, which
 * InnoDB row-locks, so concurrent callers serialise:
 *
 *   1. `INSERT IGNORE` — 1 means first writer, this caller won.
 *   2. Row already there: ONE conditional `UPDATE` that re-stamps only
 *      while the stored stamp is older than the window. Affected-rows 1
 *      means this caller won; 0 means somebody else holds the window.
 *
 * Step 2 is the part the existing copies get wrong. The mechanism in step 1
 * is `AdjudicationClaimRepository::claim()` (`:46-57`), and the windowed
 * variant is `UserInfoRepository::dispatchFraudCrossingFanout()`
 * (`:431-455`) — but that one completes the window arm with a SELECT and a
 * separate UPDATE, so two workers can both pass its elapsed check and both
 * fire. Those two are migration candidates, not duplicates to keep in step:
 * the adjudication one additionally requires its claim to sit inside the
 * caller's transaction, so moving it is a behaviour change that needs its
 * own change and its own review.
 *
 * ── SEMANTICS, ALL DELIBERATE ────────────────────────────────────────
 *   - A DB error REFUSES the claim. For the jobs this gates (a mailer
 *     first), running twice is worse than not running.
 *   - A stored value that is not a plausible timestamp counts as 0, which
 *     is older than any window, so a garbage row self-heals into a valid
 *     stamp on the next claim instead of wedging the job forever.
 *     ⚠⚠ THE GUARD IS EXPLICIT BECAUSE THE ENGINES DISAGREE. A bare
 *     `CAST(option_value AS UNSIGNED)` over garbage is a truncation
 *     warning on MariaDB (value 0, statement succeeds) but an ERROR on
 *     MySQL under STRICT_TRANS_TABLES, which promotes warnings to errors
 *     inside a data-change statement. The UPDATE then fails, the claim
 *     refuses, and because the garbage is never overwritten EVERY later
 *     claim fails the same way — the job wedges permanently, which is the
 *     exact outcome this bullet promises it cannot. So the CAST is fed a
 *     value that is always numeric, and the digit bound keeps a very long
 *     digit string (which overflows UNSIGNED, the same promotion) out too.
 *     Found by the integration suite on MySQL while MariaDB passed; no
 *     unit test could see it, because the fake answers in PHP.
 *   - A stamp in the FUTURE (clock skew, a hand-edited row) blocks claims
 *     until it passes. That is the existing behaviour of every cooldown in
 *     this codebase and is the safe direction.
 *   - A window of 0 is not meaningful — "always allow" needs no claim —
 *     and is clamped to 1 second, because at 0 the conditional UPDATE
 *     would re-stamp the same value and MySQL reports 0 affected rows for
 *     an unchanged row, which would read as "denied" anyway.
 *
 * Raw SQL bypasses WP's option cache, so every winning write drops the
 * cached value, any stale "does not exist" entry and an autoloaded copy —
 * the invalidation `PageOwnershipAligner::freshPending()` documents. Reads
 * here go to the database for the same reason.
 *
 * @package BCC\Trust\Core\Repositories
 * @since F-618 (2026-12-02)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class OptionClaimRepository
{
    /** `wp_options.option_name` is VARCHAR(191) on a modern schema. */
    private const MAX_KEY_LENGTH = 191;

    /**
     * Claim $key for the next $windowSeconds, atomically.
     *
     * @param int|null $now Injectable clock for tests; defaults to time().
     * @return bool True only if THIS caller won the window. False means
     *              somebody else holds it, the input was unusable, or the
     *              database could not answer — all of which must be
     *              treated as "do not run".
     */
    public static function tryClaim(string $key, int $windowSeconds, ?int $now = null): bool
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH) {
            return false;
        }

        $now           = $now ?? time();
        $windowSeconds = max(1, $windowSeconds);

        global $wpdb;

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')",
            $key,
            (string) $now
        ));
        if ($inserted === false) {
            self::logFailure('claim_insert', $key);
            return false;
        }
        if ((int) $inserted === 1) {
            self::forgetOptionCache($key);
            return true;
        }

        // The row exists. Re-stamp it only while the stored stamp is older
        // than the window — one statement, so the compare and the write
        // cannot be interleaved by another caller.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s
             WHERE option_name = %s
               AND CAST(IF(option_value REGEXP '^[0-9]{1,18}$', option_value, '0') AS UNSIGNED) <= %d",
            (string) $now,
            $key,
            $now - $windowSeconds
        ));
        if ($updated === false) {
            self::logFailure('claim_update', $key);
            return false;
        }
        if ((int) $updated === 1) {
            self::forgetOptionCache($key);
            return true;
        }

        return false;
    }

    /**
     * The stored stamp, read past the option cache.
     *
     * @return int|null Null when the row is absent or unreadable — callers
     *                  that render this must say "unknown", not "never".
     */
    public static function lastClaimAt(string $key): ?int
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH) {
            return null;
        }

        global $wpdb;

        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $key
        ));

        return $raw === null ? null : (int) $raw;
    }

    /**
     * Drop the claim so the next caller wins immediately.
     *
     * Used when the claimed work turned out not to run at all, so the
     * window should not be spent.
     */
    public static function release(string $key): void
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH) {
            return;
        }

        global $wpdb;

        $wpdb->delete($wpdb->options, ['option_name' => $key], ['%s']);
        self::forgetOptionCache($key);
    }

    /**
     * Invalidate every cached view of one option: after a raw-SQL write, or
     * before a read that must see what another process has written since.
     *
     * Mirrors `PageOwnershipAligner::freshPending()`: the value itself, the
     * `notoptions` miss-list (without this, an option created by the INSERT
     * above still reads as absent through get_option for the rest of the
     * request) and an autoloaded copy.
     */
    public static function forgetOptionCache(string $key): void
    {
        wp_cache_delete($key, 'options');

        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$key])) {
            unset($notoptions[$key]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }

        $alloptions = wp_cache_get('alloptions', 'options');
        if (is_array($alloptions) && array_key_exists($key, $alloptions)) {
            wp_cache_delete('alloptions', 'options');
        }
    }

    private static function logFailure(string $what, string $key): void
    {
        global $wpdb;

        if (!class_exists('\\BCC\\Core\\Log\\Logger')) {
            return;
        }

        \BCC\Core\Log\Logger::error('[bcc-trust] option claim write failed', [
            'what'  => $what,
            'key'   => $key,
            'error' => (string) $wpdb->last_error,
        ]);
    }
}
