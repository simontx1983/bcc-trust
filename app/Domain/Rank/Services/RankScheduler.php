<?php
/**
 * RankScheduler — cron wiring for the Rank data planes.
 *
 * DisputeScheduler pattern: idempotent schedule() via wp_next_scheduled,
 * self-healing boot() on every request. Each job writes last_run when it
 * enters its body; its last_success is CronHealthSnapshot's heartbeat, which a
 * failed or unfinished run withholds, so health surfaces never mistake "ran"
 * for "succeeded".
 *
 * Hook is registered in includes/cron-hooks.php (the canonical registry
 * the drift detector, deactivation, and uninstall all consume).
 *
 * @package BCC\Trust\Rank\Services
 * @since Rank redesign Phase 1 (2026-07-31)
 */

declare(strict_types=1);

namespace BCC\Trust\Rank\Services;

use BCC\Trust\Core\Services\CronHealthSnapshot;

if (!defined('ABSPATH')) {
    exit;
}

final class RankScheduler
{
    public const EVENT_DAILY_TIER_SNAPSHOT  = 'bcc_rank_daily_tier_snapshot';
    public const EVENT_CONFIRMATION_SWEEP   = 'bcc_rank_confirmation_sweep';
    public const EVENT_DAILY_EVALUATE       = 'bcc_rank_daily_evaluate';
    public const EVENT_POLL_CLOSE_SWEEP     = 'bcc_rank_poll_close_sweep';
    public const EVENT_STEWARDSHIP_SWEEP    = 'bcc_rank_stewardship_sweep';

    /**
     * F-13: single-event continuations of a budget-cut daily sweep, so the
     * whole population is covered the same day. Each runs the same handler
     * as its daily event; the sweep resumes from its persisted cursor.
     */
    public const EVENT_DAILY_EVALUATE_CONTINUE      = 'bcc_rank_daily_evaluate_continue';
    public const EVENT_DAILY_TIER_SNAPSHOT_CONTINUE = 'bcc_rank_daily_tier_snapshot_continue';

    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::EVENT_DAILY_TIER_SNAPSHOT)) {
            wp_schedule_event(time(), 'daily', self::EVENT_DAILY_TIER_SNAPSHOT);
        }
        if (!wp_next_scheduled(self::EVENT_CONFIRMATION_SWEEP)) {
            wp_schedule_event(time(), 'bcc_five_minutes', self::EVENT_CONFIRMATION_SWEEP);
        }
        if (!wp_next_scheduled(self::EVENT_DAILY_EVALUATE)) {
            wp_schedule_event(time(), 'daily', self::EVENT_DAILY_EVALUATE);
        }
        if (!wp_next_scheduled(self::EVENT_POLL_CLOSE_SWEEP)) {
            wp_schedule_event(time(), 'hourly', self::EVENT_POLL_CLOSE_SWEEP);
        }
        if (!wp_next_scheduled(self::EVENT_STEWARDSHIP_SWEEP)) {
            wp_schedule_event(time(), 'bcc_weekly', self::EVENT_STEWARDSHIP_SWEEP);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::EVENT_DAILY_TIER_SNAPSHOT);
        wp_clear_scheduled_hook(self::EVENT_CONFIRMATION_SWEEP);
        wp_clear_scheduled_hook(self::EVENT_DAILY_EVALUATE);
        wp_clear_scheduled_hook(self::EVENT_POLL_CLOSE_SWEEP);
        wp_clear_scheduled_hook(self::EVENT_STEWARDSHIP_SWEEP);
        wp_clear_scheduled_hook(self::EVENT_DAILY_EVALUATE_CONTINUE);
        wp_clear_scheduled_hook(self::EVENT_DAILY_TIER_SNAPSHOT_CONTINUE);
    }

    public static function boot(): void
    {
        add_action(self::EVENT_DAILY_TIER_SNAPSHOT, [__CLASS__, 'runDailyTierSnapshot']);
        add_action(self::EVENT_CONFIRMATION_SWEEP, [__CLASS__, 'runConfirmationSweep']);
        add_action(self::EVENT_DAILY_EVALUATE, [__CLASS__, 'runDailyEvaluate']);
        add_action(self::EVENT_POLL_CLOSE_SWEEP, [__CLASS__, 'runPollCloseSweep']);
        add_action(self::EVENT_STEWARDSHIP_SWEEP, [__CLASS__, 'runStewardshipSweep']);
        add_action(self::EVENT_DAILY_EVALUATE_CONTINUE, [__CLASS__, 'runDailyEvaluate']);
        add_action(self::EVENT_DAILY_TIER_SNAPSHOT_CONTINUE, [__CLASS__, 'runDailyTierSnapshot']);

        // Self-healing: recreate the scheduled events if deleted or
        // never registered. schedule() is idempotent via wp_next_scheduled
        // so this is safe on every request (DisputeScheduler pattern).
        self::schedule();
    }

    public static function runConfirmationSweep(): void
    {
        $run = (string) current_action(); // before the work: see withhold()
        update_option('bcc_rank_confirmation_sweep_last_run', time(), false);

        try {
            \BCC\Trust\Core\Plugin::instance()->apprenticeReadinessService()->runConfirmationSweep();
        } catch (\Throwable $e) {
            CronHealthSnapshot::recordFailure(self::EVENT_CONFIRMATION_SWEEP, $run);
            \BCC\Core\Log\Logger::error('[bcc-trust] rank confirmation sweep failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
        }
    }

    public static function runDailyEvaluate(): void
    {
        $run = (string) current_action(); // before the work: see withhold()
        update_option('bcc_rank_daily_evaluate_last_run', time(), false);

        try {
            \BCC\Trust\Core\Plugin::instance()->rankPromotionEngine()->runDailyEvaluate();
            // A continuation runs under its own hook: it stamps the daily job.
            CronHealthSnapshot::record(self::EVENT_DAILY_EVALUATE);
        } catch (\Throwable $e) {
            CronHealthSnapshot::recordFailure(self::EVENT_DAILY_EVALUATE, $run);
            \BCC\Core\Log\Logger::error('[bcc-trust] rank daily evaluate failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
        }
    }

    public static function runPollCloseSweep(): void
    {
        $run = (string) current_action(); // before the work: see withhold()
        update_option('bcc_rank_poll_close_sweep_last_run', time(), false);

        try {
            \BCC\Trust\Core\Plugin::instance()->pollService()->closeDuePolls();
        } catch (\Throwable $e) {
            CronHealthSnapshot::recordFailure(self::EVENT_POLL_CLOSE_SWEEP, $run);
            \BCC\Core\Observability\DegradationMetrics::record('rank_scoring', 'poll_close_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] rank poll close sweep failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
        }
    }

    public static function runStewardshipSweep(): void
    {
        $run = (string) current_action(); // before the work: see withhold()
        update_option('bcc_rank_stewardship_sweep_last_run', time(), false);

        try {
            if (!\BCC\Trust\Core\Plugin::instance()->stewardshipSweepService()->run()) {
                CronHealthSnapshot::recordFailure(self::EVENT_STEWARDSHIP_SWEEP, $run); // logged there
            }
        } catch (\Throwable $e) {
            CronHealthSnapshot::recordFailure(self::EVENT_STEWARDSHIP_SWEEP, $run);
            // Reuse the existing rank_scoring evidence-ingest metric — the
            // sweep's whole job is minting evidence, and reusing it avoids a
            // cross-repo bcc-core map + docs bump for a new event name.
            \BCC\Core\Observability\DegradationMetrics::record('rank_scoring', 'evidence_ingest_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] rank stewardship sweep failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
        }
    }

    public static function runDailyTierSnapshot(): void
    {
        $run = (string) current_action(); // before the work: see withhold()
        update_option('bcc_rank_tier_snapshot_last_run', time(), false);

        try {
            if (\BCC\Trust\Core\Plugin::instance()->tierSnapshotService()->runDailySnapshot()) {
                // The last part of a split day runs under the continuation
                // hook: it stamps the daily job.
                CronHealthSnapshot::record(self::EVENT_DAILY_TIER_SNAPSHOT);
            } else {
                CronHealthSnapshot::withhold($run);
            }
        } catch (\Throwable $e) {
            CronHealthSnapshot::recordFailure(self::EVENT_DAILY_TIER_SNAPSHOT, $run);
            \BCC\Core\Observability\DegradationMetrics::record('rank_scoring', 'tier_snapshot_failed');
            \BCC\Core\Log\Logger::error('[bcc-trust] rank tier snapshot failed', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
            ]);
        }
    }
}
