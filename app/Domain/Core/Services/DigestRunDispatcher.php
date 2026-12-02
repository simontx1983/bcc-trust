<?php
/**
 * DigestRunDispatcher — F-618. Queues ONE background §I1 digest run for the
 * admin "Run now" button, instead of mailing everybody inline inside the
 * admin's own request.
 *
 * ── WHY NOT INLINE ───────────────────────────────────────────────────
 * The run walks every opted-in member (keyset-paged, up to
 * `DigestService::OPT_IN_PAGE * MAX_PAGES` of them) and calls `wp_mail()`
 * for each. In one web request that is a PHP time limit waiting to
 * happen, and a timeout mid-walk used to leave members mailed with
 * nothing recorded, so the next run mailed them again. The send ledger is
 * what makes a resumed run safe; moving the walk off the request is what
 * stops it being cut short in the first place.
 *
 * ── A SEPARATE HOOK, DELIBERATELY ────────────────────────────────────
 * ⚠⚠ This must NOT reuse `DigestScheduler::HOOK`. Both
 * `DigestScheduler::apply()` (every settings save) and
 * `DigestScheduler::realign()` (after every cron run) call
 * `wp_clear_scheduled_hook()` on that hook, which would silently delete a
 * pending manual run. A one-shot of its own cannot be swept away by the
 * weekly slot's bookkeeping.
 *
 * ⚠ The hook belongs in `includes/cron-hooks.php` under `cleanup_only`,
 * never `recurring`: it must be cleared on deactivate/uninstall, but it is
 * fire-once, and that file states the rule — a "missing" fire-once hook
 * means "no recent queue activity", not drift. In `recurring` the drift
 * detector would report it MISSING forever.
 *
 * ── AT MOST ONE ──────────────────────────────────────────────────────
 * {@see queue()} refuses to stack runs, asking whichever backend
 * `AsyncDispatcher` will use. That check is a courtesy, not the
 * correctness guarantee: `DigestService::RUN_LOCK` means a second run that
 * does start sends nothing, and the send ledger means even a sequential
 * second run mails nobody twice. Three independent guards, because the
 * failure being prevented is a duplicate email to a real person.
 *
 * @package BCC\Trust\Core\Services
 * @since F-618 (2026-12-02)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

final class DigestRunDispatcher
{
    /** One-shot hook. Registered in cron-hooks.php `cleanup_only`. */
    public const HOOK = 'bcc_trust_digest_run_now';

    /** Action Scheduler group label, for filtering its admin UI. */
    public const GROUP = 'bcc-digest';

    public const QUEUED         = 'queued';
    public const ALREADY_QUEUED = 'already_queued';
    public const FAILED         = 'failed';

    /**
     * Queue one background run.
     *
     * @return string self::QUEUED when this call booked it,
     *                self::ALREADY_QUEUED when a run was already pending,
     *                self::FAILED when the backend refused the enqueue.
     */
    public static function queue(): string
    {
        if (self::pending()) {
            return self::ALREADY_QUEUED;
        }

        // AsyncDispatcher's bool return MUST be checked: its docblock warns
        // that a soft false strands the work with no retry.
        if (!AsyncDispatcher::enqueueAsync(self::HOOK, [], self::GROUP)) {
            // Logged, not recorded as a DegradationMetric. A new event name
            // would have to be registered in bcc-core's health map first
            // (DegradationMetricsCoreMapTest pins both directions), and this
            // surface is recoverable without one: the weekly cron tick still
            // sends, so a refused manual enqueue delays a run rather than
            // losing it. Worth a metric only if operators ask for one.
            Logger::error('[DigestRunDispatcher] could not queue a digest run', [
                'hook' => self::HOOK,
            ]);
            return self::FAILED;
        }

        return self::QUEUED;
    }

    /**
     * Is a run already waiting?
     *
     * Asks the backend `AsyncDispatcher` would actually use: Action
     * Scheduler does not de-dupe by (hook, args) the way the wp-cron arm
     * does, so checking only `wp_next_scheduled()` would miss a pending AS
     * action and stack a second run.
     */
    private static function pending(): bool
    {
        if (function_exists('as_has_scheduled_action')) {
            return (bool) as_has_scheduled_action(self::HOOK, [], self::GROUP);
        }

        return wp_next_scheduled(self::HOOK) !== false;
    }

    /**
     * The worker. Runs the digest as a MANUAL trigger, because that is what
     * it is: an admin asked for it, so it must send even while the weekly
     * schedule is switched off — the same intent the inline button had.
     */
    public static function runScheduled(): void
    {
        Plugin::instance()->digestService()->sendWeeklyDigest(DigestService::TRIGGER_MANUAL);
    }
}
