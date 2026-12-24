<?php

namespace BCC\Trust\Disputes\Services;

use BCC\Core\Contracts\DisputeAdjudicationInterface;
use BCC\Core\ServiceLocator;
use BCC\Trust\Disputes\DisputesPlugin;
use BCC\Trust\Disputes\Services\DisputeResolver;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Core\Log\Logger as CoreLogger;

if (!defined('ABSPATH')) {
    exit;
}

class DisputeScheduler
{
    const EVENT_AUTO_RESOLVE  = 'bcc_disputes_auto_resolve';
    const EVENT_RECONCILE     = 'bcc_disputes_reconcile_orphans';

    /** Cached count for waitingForStaffNotification(); cleared on every move and decision. */
    public const WAITING_CACHE_KEY = 'bcc_disputes_waiting_for_staff';

    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::EVENT_AUTO_RESOLVE)) {
            wp_schedule_event(time(), 'daily', self::EVENT_AUTO_RESOLVE);
        }
        // Reconciliation runs every 5 minutes to catch split-brain disputes.
        if (!wp_next_scheduled(self::EVENT_RECONCILE)) {
            wp_schedule_event(time(), 'bcc_five_minutes', self::EVENT_RECONCILE);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::EVENT_AUTO_RESOLVE);
        wp_clear_scheduled_hook(self::EVENT_RECONCILE);
    }

    public static function boot(): void
    {
        add_action(self::EVENT_AUTO_RESOLVE, [__CLASS__, 'auto_resolve_expired']);
        add_action(self::EVENT_RECONCILE, [__CLASS__, 'reconcileOrphanedDisputes']);
        add_action(DisputeDecisionService::CARRY_OUT_HOOK, [__CLASS__, 'handleCarryOut'], 10, 1);
        // Jobs queued before staff confirmed results. Nothing queues it any more.
        add_action('bcc_disputes_async_resolve', [__CLASS__, 'handleAsyncResolve'], 10, 6);

        // Admin health checks.
        // warnIfCronDisabled stays as a direct banner — DISABLE_WP_CRON
        // misconfiguration is a setup failure that should be loud.
        // The other two (warnIfAdjudicationDown + warnIfPermanentOrphans)
        // were moved to the NotificationCenter via *Notification() helpers
        // returning ?NotificationItem; see NotificationCenter::contributeBuiltins.
        add_action('admin_notices', [__CLASS__, 'warnIfCronDisabled']);

        // Self-healing: recreate scheduled events if they were deleted or
        // never registered (e.g. the original activation ran before the
        // cron_schedules filter was available because trust-engine hadn't
        // been loaded yet). schedule() is idempotent via wp_next_scheduled
        // so this is safe to run on every request.
        self::schedule();
    }

    /**
     * Register custom cron intervals used by this scheduler.
     *
     * Hooked into `cron_schedules` at plugin-load time (main plugin file)
     * so the interval is available during the activation hook AND at cron
     * run time — independently of plugin activation order.
     *
     * Idempotent: only adds the interval if another caller (e.g.
     * bcc-trust's Core CronService) hasn't already registered it.
     *
     * @param array<string, array{interval: int, display: string}> $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public static function registerIntervals(array $schedules): array
    {
        if (!isset($schedules['bcc_five_minutes'])) {
            $schedules['bcc_five_minutes'] = [
                'interval' => 300,
                'display'  => 'Every 5 Minutes (BCC Disputes)',
            ];
        }
        return $schedules;
    }

    /**
     * Async handler: carry out one staff decision. The id is all it gets;
     * DisputeResolver reads the rest from the database.
     *
     * @param int|string $decision_id
     */
    public static function handleCarryOut($decision_id): void
    {
        $decisionId = self::validatePositiveIntArg($decision_id);
        if ($decisionId === null) {
            CoreLogger::error('[bcc-disputes] carry_out_malformed_args', ['decision_id' => $decision_id]);
            return;
        }

        (new DisputeResolver())->carryOut($decisionId);
    }

    /**
     * A job from before staff confirmed results. The result it carries is not
     * used: if the vote is closed, the dispute goes to staff, and otherwise
     * members go on voting.
     *
     * @param int|string $dispute_id
     * @param int|string $vote_id
     * @param int|string $page_id
     * @param int|string $voter_id
     * @param int|string $reporter_id
     * @param string     $outcome
     */
    public static function handleAsyncResolve($dispute_id, $vote_id, $page_id, $voter_id, $reporter_id, $outcome): void
    {
        $disputeId = self::validatePositiveIntArg($dispute_id);
        CoreLogger::warning('[bcc-disputes] old_resolve_job_not_carried_out', ['dispute_id' => $dispute_id]);

        if ($disputeId !== null) {
            DisputesPlugin::instance()->disputeVoteService()->reconcileReviewingDispute($disputeId);
        }
    }

    /**
     * Coerce a scheduler argument to a positive int, or null if invalid.
     *
     * Accepts int and numeric string only. Rejects arrays, objects, null,
     * and non-numeric strings — all of which previously coerced silently
     * to 0 via (int).
     */
    private static function validatePositiveIntArg(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            $int = (int) $value;
            return $int > 0 ? $int : null;
        }

        return null;
    }

    /**
     * Daily backstop for the poll→dispute seam (Rank Phase 6): for every
     * dispute stuck in 'reviewing' past the grace period, reconcile it
     * against its poll — self-heal a missing poll, skip an open one
     * (the hourly engine sweep owns closing), hand a closed one whose close
     * hook was lost to staff. It never decides a dispute.
     */
    public static function auto_resolve_expired(): void
    {
        // Single atomic lock: MySQL advisory lock serialises across all PHP
        // processes on the same DB.  GET_LOCK(name, 0) is non-blocking — if
        // another process holds it we return immediately.
        //
        // The previous transient-based "outer lock" had a TOCTOU race: two
        // processes could both read the transient as empty, both set it, and
        // both proceed.  Worse, the losing process deleted the transient on
        // advisory-lock failure, opening a window for a third process.
        // The advisory lock alone is sufficient and race-free.
        if (!DisputeRepository::acquireAutoResolveLock()) {
            return;
        }

        // last_run  = heartbeat: cron fired and we entered the body (always written).
        // last_success / last_failure = outcome tracking.
        // Intent-guard and any health dashboard must consult `last_success`, not
        // `last_run` — "ran recently" is not the same as "succeeded recently".
        update_option('bcc_disputes_auto_resolve_last_run', time(), false);

        try {
            self::doAutoResolve();
            update_option('bcc_disputes_auto_resolve_last_success', time(), false);
        } catch (\Throwable $e) {
            update_option('bcc_disputes_auto_resolve_last_failure', [
                'ts'      => time(),
                'message' => $e->getMessage(),
                'class'   => get_class($e),
            ], false);
            CoreLogger::error('[bcc-disputes] auto_resolve failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
            throw $e;
        } finally {
            DisputeRepository::releaseAutoResolveLock();
        }
    }

    private static function doAutoResolve(): void
    {
        // One-hour grace: long enough that the submit-time poll open and
        // the poll-close hook have clearly had their chance; the sweep
        // only acts on missing/closed polls, so open polls are untouched
        // regardless of dispute age.
        $cutoff      = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        $voteService = DisputesPlugin::instance()->disputeVoteService();

        self::runBackstopBatch(
            $cutoff,
            self::BACKSTOP_BATCH_LIMIT,
            static function (int $disputeId) use ($voteService): void {
                $voteService->reconcileReviewingDispute($disputeId);
            }
        );
    }

    /** Backstop batch size — one daily run reconciles up to this many disputes. */
    private const BACKSTOP_BATCH_LIMIT = 50;

    /**
     * wp_option holding the backstop's wrap-around cursor: the highest
     * dispute id the previous run processed (0 = start from the beginning).
     * Non-autoloaded — read once per daily run, under the auto-resolve lock.
     */
    public const BACKSTOP_CURSOR_OPTION = 'bcc_disputes_backstop_cursor';

    /**
     * One backstop batch with a wrap-around keyset cursor (F-38).
     *
     * A dispute whose poll is still OPEN is skipped by reconcile and stays
     * 'reviewing'. Without a cursor, 50+ such disputes at the front of the
     * set were re-selected every run, and every stuck missing/closed-poll
     * dispute behind them was never reached. Each run now asks for the next
     * $limit reviewing disputes with id above the persisted cursor and moves
     * the cursor to the last id it processed; a short batch means the tail
     * was consumed, so the cursor wraps to 0 and the next run starts over.
     * Every reviewing dispute is therefore visited within
     * ceil(reviewing / $limit) runs. Same model as
     * StewardshipSweepService's cursor. Reconcile is idempotent, so
     * re-visiting an open-poll dispute on a later pass is harmless.
     *
     * Public (not private) only so the integration test can drive the real
     * query + cursor with a recording reconciler; production calls it from
     * doAutoResolve() under the auto-resolve advisory lock.
     *
     * A failed candidate read throws (fail-closed) BEFORE the cursor is
     * touched, so a DB error neither wraps the cursor nor reads as a
     * successful empty run.
     *
     * @param callable(int): void $reconcile
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function runBackstopBatch(string $cutoff, int $limit, callable $reconcile): void
    {
        $afterId    = max(0, (int) get_option(self::BACKSTOP_CURSOR_OPTION, 0));
        $candidates = DisputeRepository::listReviewingCreatedBefore($cutoff, $limit, $afterId);

        if ($candidates === []) {
            // End of the set reached from a non-zero cursor: wrap so the next
            // run starts over. (Zero cursor + no rows = nothing to do.)
            if ($afterId !== 0) {
                update_option(self::BACKSTOP_CURSOR_OPTION, 0, false);
            }
            return;
        }

        $lastId = $afterId;
        foreach ($candidates as $dispute) {
            // One dispute whose reconcile always throws must not abort the
            // batch before the cursor is persisted — that would re-select it
            // first every run and starve everything behind it, the exact
            // failure this cursor exists to prevent. Log it and move on; the
            // next full pass retries it.
            try {
                $reconcile($dispute->id);
            } catch (\Throwable $e) {
                CoreLogger::error('[bcc-disputes] backstop reconcile failed', [
                    'dispute_id' => $dispute->id,
                    'error'      => $e->getMessage(),
                    'class'      => get_class($e),
                ]);
            }
            $lastId = $dispute->id; // ORDER BY id ASC — monotonic.
        }

        $reachedEnd = count($candidates) < $limit;
        update_option(self::BACKSTOP_CURSOR_OPTION, $reachedEnd ? 0 : $lastId, false);
    }

    /**
     * Reconciliation cron: finish staff decisions that got stuck. It only
     * ever acts on a stored decision, under the id of whoever made it.
     *
     * The ones that started are disputes where:
     *   - a staff decision exists and the status is its result
     *   - adjudication_status is 'pending' or 'failed' (never completed)
     *   - resolved_at is > 2 minutes ago (grace period for in-flight)
     *   - reopen_count below BCC_DISPUTES_MAX_REOPEN_ATTEMPTS (circuit breaker)
     *
     * For each orphan, we retry the adjudication call. If it fails again,
     * we increment reopen_count. At the limit we leave it for manual admin
     * review.
     */
    public static function reconcileOrphanedDisputes(): void
    {
        if (!DisputeRepository::acquireReconcileLock()) {
            return; // Another process is running — skip this tick.
        }

        // Heartbeat (mirrors auto_resolve_expired): last_run = cron fired
        // and we entered the body; last_success = the sweep completed.
        // Without this, a stalled reconcile job is indistinguishable from
        // a healthy one — the hook-name split-brain that hid this job from
        // the monitor until 2026-07-06 also meant no heartbeat existed.
        update_option('bcc_disputes_reconcile_last_run', time(), false);

        try {
            self::doReconcile();
            update_option('bcc_disputes_reconcile_last_success', time(), false);
        } finally {
            DisputeRepository::releaseReconcileLock();
        }
    }

    private static function doReconcile(): void
    {
        // PHASE -1: Release stuck claim-before-send markers.
        //
        // The three notification paths (reporter-result, reported-user,
        // admin-report) all use the same "set notified_at before
        // wp_mail; clear on failure via try/finally" pattern.  The
        // finally does NOT run if the worker dies mid-send (OOM-killer,
        // Action Scheduler SIGKILL at timeout, memory_limit fatal inside
        // a wp_mail hook), leaving a timestamp set that LOOKS like a
        // confirmed delivery — invisible to the Phase 0.5 sweep which
        // only picks up rows where the marker is NULL.
        //
        // This phase clears markers older than $stuckClaimCutoff so the
        // later sweeps can re-enqueue.  The reporter-result path records
        // delivery separately (resolved_emailed_at), and only a claim that
        // was never settled is released, so a delivered email is not sent
        // again.  The remaining double-send window is a worker that died
        // AFTER wp_mail but BEFORE the settled stamp — one repeat, at most,
        // per such death.
        self::releaseStuckClaims();

        // PHASE 0.5: Re-enqueue reporter-result emails that were never sent.
        // Covers silent enqueue failures (AS returned 0,
        // wp_schedule_single_event returned false) AND wp_mail delivery
        // failures, for the "dispute resolved" email to the reporter.
        // resolved_notified_at is the claim-before-send marker and
        // resolved_emailed_at the settled marker.
        self::reconcilePendingReporterResultEmails();

        // PHASE A.5: Alert admins if adjudication has been unavailable for >1 hour.
        self::checkAdjudicationHealth();

        // PHASE A.6: Results from before staff confirmed them.
        // PHASE A.7: Staff decisions whose job was lost.
        // A failed read in one of them must not keep the others from running.
        foreach ([[UnfinishedResultRepair::class, 'run'], [self::class, 'startLostDecisions']] as $phase) {
            try {
                $phase();
            } catch (\Throwable $e) {
                CoreLogger::error('[bcc-disputes] reconcile_phase_failed', [
                    'phase' => $phase[0] . '::' . $phase[1],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // PHASE B: Retry staff decisions whose carrying out never completed.
        $orphans = DisputeRepository::getOrphanedDisputes(10);

        if (empty($orphans)) {
            return;
        }

        // Trust-adjudicator presence gate.
        // Without this, calls to executeAdjudication() below fall through to
        // the NullObject whose accept/reject methods return false, which
        // trips markAdjudicationFailedAndBumpReopen() and chews through the
        // circuit-breaker's 3-strike budget for a TEMPORARY trust-engine
        // outage. Skipping here leaves the orphan row untouched so the next
        // reconcile tick retries once the service is back.
        if (!ServiceLocator::hasRealService(DisputeAdjudicationInterface::class)) {
            CoreLogger::error('[bcc-disputes] reconcile_adjudicator_unavailable', [
                'orphan_count' => count($orphans),
            ]);
            return;
        }

        $resolver = new DisputeResolver();

        foreach ($orphans as $dispute) {
            $disputeId = (int) $dispute->id;

            CoreLogger::info('[bcc-disputes] reconcile_retry', [
                'dispute_id'   => $disputeId,
                'status'       => $dispute->status,
                'reopen_count' => $dispute->reopen_count,
            ]);

            $success = $resolver->adjudicate(
                $disputeId,
                $dispute->vote_id,
                $dispute->page_id,
                $dispute->voter_id,
                $dispute->reporter_id,
                $dispute->status,
                $dispute->decided_by,
                $dispute->apply_penalty
            );

            if ($success) {
                // Not finished = the status didn't stick; the next tick repeats it.
                if ($resolver->complete($disputeId, pageId: $dispute->page_id, reporterId: $dispute->reporter_id, voterId: $dispute->voter_id, outcome: $dispute->status)) {
                    CoreLogger::info('[bcc-disputes] reconcile_success', ['dispute_id' => $disputeId]);
                }
            } else {
                // Atomic: set status='failed' AND reopen_count+=1 in one
                // UPDATE. The two-write split (setAdjudicationStatus then
                // incrementReopenCount) allowed the circuit-breaker counter
                // to fall out of sync with the status when the second query
                // failed, leaving the dispute eligible for retry forever.
                $updated = DisputeRepository::markAdjudicationFailedAndBumpReopen($disputeId);

                if (!$updated) {
                    // DB error: leave the dispute in its prior state so the
                    // next reconcile tick retries. Failing loudly is the only
                    // signal ops will see; do NOT increment any metric here
                    // that assumes the write succeeded.
                    CoreLogger::error('[bcc-disputes] reconcile_failed_status_write_error', [
                        'dispute_id' => $disputeId,
                    ]);
                    continue;
                }

                CoreLogger::error('[bcc-disputes] reconcile_failed', [
                    'dispute_id'   => $disputeId,
                    'reopen_count' => (int) $dispute->reopen_count + 1,
                ]);
            }
        }
    }

    /** Decisions stored more than 2 minutes ago whose dispute still waits. */
    public static function startLostDecisions(): void
    {
        $resolver = new DisputeResolver();
        foreach (DisputeDecisionRepository::listNotStarted(gmdate('Y-m-d H:i:s', time() - 120), 10) as $decisionId) {
            $resolver->carryOut($decisionId);
        }
    }

    /**
     * Release claim-before-send markers that look stuck.
     *
     * See doReconcile() "PHASE -1" comment for the failure mode this
     * guards against.  The cutoff (10 minutes) is long enough to be
     * confident the original worker is dead (Action Scheduler retry
     * windows, PHP max_execution_time, SMTP timeouts all resolve in
     * well under 10 minutes) and short enough that a stuck row does not
     * silently rot for the full dispute TTL.
     *
     * Each reset method is bounded — it only touches rows whose downstream
     * state still allows the email to be meaningfully retried — and
     * returns the number of claims released so operators can graph it.
     */
    private static function releaseStuckClaims(): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 600); // 10 minutes

        // Held until the resolved_emailed_at backfill has stamped the claims
        // that already exist; before that, every delivered row would look
        // stuck and be released.
        $reporterResultReleased = DisputeRepository::emailedMarkerReady()
            ? DisputeRepository::resetStuckReporterResultClaims($cutoff)
            : 0;
        $reportedUserReleased  = UserReportRepository::resetStuckReportedUserClaims($cutoff);
        $adminReportReleased    = UserReportRepository::resetStuckAdminReportClaims($cutoff);

        $total = $reporterResultReleased + $reportedUserReleased + $adminReportReleased;

        if ($total === 0) {
            return;
        }

        // Non-zero release count is evidence that workers died mid-send
        // somewhere in the fleet.  Logged at error (not warning) because
        // it means users would have silently missed notifications without
        // this sweep — exactly the invisible failure this phase exists to
        // surface.
        CoreLogger::error('[bcc-disputes] stuck_claims_released', [
            'reporter_result_emails' => $reporterResultReleased,
            'reported_user_emails'   => $reportedUserReleased,
            'admin_report_emails'    => $adminReportReleased,
            'total'                  => $total,
            'cutoff'                 => $cutoff,
        ]);
    }

    /**
     * Reconcile reporter-result emails that were never delivered.
     *
     * Grace period (180s) gives the original async enqueue from
     * DisputeResolver::complete time to fire. Batch size is bounded
     * to keep each reconcile tick under the 5-minute cron interval.
     * emailReporterResult claims resolved_notified_at atomically BEFORE
     * calling wp_mail (and clears it on failure), and stamps
     * resolved_emailed_at once the mail is out, so repeated sweeps
     * cannot double-deliver even when concurrent AS workers race.
     *
     * Held until the resolved_emailed_at backfill has completed, so no
     * already-delivered row can be mistaken for an unsent one.
     */
    private static function reconcilePendingReporterResultEmails(): void
    {
        if (!DisputeRepository::emailedMarkerReady()) {
            return;
        }

        $cutoff  = gmdate('Y-m-d H:i:s', time() - 180);
        $pending = DisputeRepository::getPendingReporterResultEmails($cutoff, 20);

        if (empty($pending)) {
            return;
        }

        CoreLogger::info('[bcc-disputes] reconcile_pending_reporter_emails', [
            'count' => count($pending),
        ]);

        foreach ($pending as $row) {
            $enqueued = false;
            try {
                $enqueued = DisputeNotificationService::enqueueAsync(
                    'bcc_disputes_email_reporter_result',
                    [$row['dispute_id'], $row['reporter_id'], $row['outcome']]
                );
            } catch (\Throwable $e) {
                CoreLogger::error('[bcc-disputes] reconcile_reporter_email_enqueue_exception', [
                    'dispute_id'  => $row['dispute_id'],
                    'reporter_id' => $row['reporter_id'],
                    'error'       => $e->getMessage(),
                ]);
            }
            if (!$enqueued) {
                CoreLogger::error('[bcc-disputes] reconcile_reporter_email_enqueue_soft_failed', [
                    'dispute_id'  => $row['dispute_id'],
                    'reporter_id' => $row['reporter_id'],
                ]);
            }
        }
    }

    /**
     * Alert admins when the trust adjudication service has been unavailable
     * for over 1 hour.  Detected by checking for disputes resolved >1 hour
     * ago whose adjudication_status is still 'pending' or 'failed'.
     *
     * Sets a transient that triggers an admin notice on the next dashboard
     * load.  The transient auto-expires after 2 hours to self-clear once
     * the service recovers and reconciliation catches up.
     */
    private static function checkAdjudicationHealth(): void
    {
        $staleCount = DisputeRepository::countStaleAdjudications();

        if ($staleCount === 0) {
            delete_transient('bcc_disputes_adjudication_alert');
            return;
        }

        // Only log + set transient if not already alerting (avoid log spam).
        if (!get_transient('bcc_disputes_adjudication_alert')) {
            CoreLogger::error('[bcc-disputes] adjudication_unavailable_prolonged', [
                'stale_count' => $staleCount,
                'threshold'   => '1 hour',
            ]);
            set_transient('bcc_disputes_adjudication_alert', $staleCount, 2 * HOUR_IN_SECONDS);
        }
    }

    /**
     * NotificationCenter contributor — returns the adjudication-down item
     * when the alert transient is set, null when healthy.
     *
     * Companion to checkAdjudicationHealth() (called from reconciliation cron).
     * Previously emitted as a direct admin_notices banner; routed through
     * NotificationCenter as of the two-engineer audit follow-up so that
     * recurring health signals collect in one surface instead of stacking
     * on every wp-admin page.
     *
     * @return array{id:string,source:string,level:string,message:string}|null
     */
    public static function adjudicationDownNotification(): ?array
    {
        $staleCount = (int) get_transient('bcc_disputes_adjudication_alert');
        if ($staleCount === 0) {
            return null;
        }

        return [
            'id'      => 'disputes.adjudication_down',
            'source'  => 'BCC Disputes',
            'level'   => 'error',
            'message' => sprintf(
                '%d dispute(s) have been waiting over 1 hour for trust adjudication. '
                . 'The trust engine adjudication service may be unavailable. '
                . 'Check the <code>bcc-trust</code> plugin status.',
                $staleCount
            ),
        ];
    }

    /**
     * Show an admin notice if WP-Cron is disabled and the auto-resolve
     * cron hasn't fired recently. Without a system cron replacement,
     * disputes whose vote closed can get stuck and reconciliation won't run.
     */
    public static function warnIfCronDisabled(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
            return;
        }

        // Check if auto-resolve has fired within the last 48 hours.
        $lastRun = (int) get_option('bcc_disputes_auto_resolve_last_run', 0);
        if ($lastRun > 0 && (time() - $lastRun) < 2 * DAY_IN_SECONDS) {
            return; // System cron is working — no warning needed.
        }

        echo wp_kses_post(
            '<div class="notice notice-warning"><p>'
            . '<strong>BCC Disputes:</strong> '
            . 'DISABLE_WP_CRON is enabled but the daily dispute cron has not fired in over 48 hours. '
            . 'Please configure a system cron (<code>wp-cron.php</code>) so that closed votes reach staff and reconciliation runs.'
            . '</p></div>'
        );
    }

    /**
     * NotificationCenter contributor — disputes that wait for a staff
     * decision: how many, and since when the oldest. Stays until none waits.
     * Cached for 5 minutes, and cleared whenever a dispute starts to wait or
     * is decided.
     *
     * A count that can't be read is shown as that, never as "nothing waits".
     *
     * @return array{id:string,source:string,level:string,message:string,link:string}|null
     */
    public static function waitingForStaffNotification(): ?array
    {
        $item = [
            'id'      => 'disputes.waiting_for_staff',
            'source'  => 'BCC Disputes',
            'level'   => 'warning',
            'message' => 'The number of disputes that wait for a staff decision could not be read.',
            'link'    => admin_url('admin.php?page=bcc-disputes&dispute_status=awaiting_staff'),
        ];

        $waiting = get_transient(self::WAITING_CACHE_KEY);
        if (!is_array($waiting)) {
            try {
                $waiting = DisputeRepository::waitingForStaff();
            } catch (\Throwable) {
                return $item;
            }
            set_transient(self::WAITING_CACHE_KEY, $waiting, 5 * MINUTE_IN_SECONDS);
        }

        $count = (int) ($waiting['count'] ?? 0);
        if ($count === 0) {
            return null;
        }

        $since           = isset($waiting['oldest_at']) ? strtotime($waiting['oldest_at'] . ' UTC') : false;
        $item['message'] = sprintf(
            $count === 1 ? '%d dispute needs a staff decision.' : '%d disputes need a staff decision.',
            $count
        ) . ($since !== false ? sprintf(' The oldest has been waiting for %s.', human_time_diff($since)) : '');

        return $item;
    }

    /**
     * NotificationCenter contributor — returns an item when disputes that
     * were decided are still not finished an hour later (also after the last
     * retry), null when healthy. 30-min transient cache to avoid extra
     * queries on every admin page load.
     *
     * @return array{id:string,source:string,level:string,message:string,link:string}|null
     */
    public static function permanentOrphansNotification(): ?array
    {
        $cacheKey = 'bcc_disputes_not_carried_out_count';
        $count    = get_transient($cacheKey);
        if ($count === false) {
            try {
                $count = DisputeRepository::countNotCarriedOut(HOUR_IN_SECONDS);
            } catch (\Throwable) {
                return null; // Logged by the read; asked again on the next page.
            }
            set_transient($cacheKey, $count, 30 * MINUTE_IN_SECONDS);
        }

        if ((int) $count === 0) {
            return null;
        }

        $link = admin_url('admin.php?page=bcc-disputes');

        return [
            'id'      => 'disputes.permanent_orphans',
            'source'  => 'BCC Disputes',
            'level'   => 'error',
            'message' => sprintf(
                '%d dispute(s) were decided, but the decision is not carried out yet. '
                . 'It is tried again by itself up to 10 times. The details are in the bcc-trust log.',
                (int) $count
            ),
            'link'    => $link,
        ];
    }

}
