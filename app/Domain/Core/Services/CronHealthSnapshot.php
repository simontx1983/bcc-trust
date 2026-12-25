<?php
/**
 * CronHealthSnapshot — projects per-cron last-success freshness into the
 * bcc-core /system/health surface (Phase 4 operational-visibility).
 *
 * The blind spot this closes: of ~22 recurring BCC cron hooks, only a few
 * wrote a heartbeat, so a silently-stalled cleanup/recalc/graph cron was
 * invisible until a secondary symptom (unbounded table growth, stale read
 * model) appeared. Phase 4 registers a uniform success-heartbeat per hook
 * (`<hook>_last_success`, written at PHP_INT_MAX priority so a throwing
 * handler halts do_action before it records — a failing cron stays stale).
 * A handler that returns normally without having done its work (it caught its
 * own error, or another run holds its lock) says so with withhold(), and the
 * heartbeat keeps its old time.
 * This snapshot reads those heartbeats and reports each job's age + a
 * pending/ok/stale state, mirroring the /system/ping recalc-freshness
 * precedent (0 ⇒ pending install-grace; age > threshold ⇒ stale).
 *
 * Contributed via the canonical `bcc_system_health` filter (the same seam
 * NftIndexerHealthSnapshot uses) — NOT a parallel endpoint. Reads only
 * wp_options (get_option) + the WP cron-schedule registry; touches no BCC
 * table, so it is not a Repository concern (§1).
 *
 * @package BCC\Trust\Core\Services
 * @since Phase 4 ops-visibility (2026-06-25)
 */

namespace BCC\Trust\Core\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type HookMeta array{interval?: string, description?: string, source?: string}
 * @phpstan-type JobHealth array{interval: string, description: string, last_success_ts: int|null, last_failed_age_seconds: int|null, age_seconds: int|null, threshold_seconds: int|null, state: string}
 */
final class CronHealthSnapshot
{
    /** Multiplier on a job's interval before its heartbeat is "stale". */
    private const STALE_INTERVAL_MULTIPLIER = 2;

    /** Floor so sub-10-minute crons don't flap on shared-host cron jitter. */
    private const STALE_FLOOR_SECONDS = 600;

    /** Option key suffix written by the per-hook success heartbeat. */
    public const HEARTBEAT_SUFFIX = '_last_success';

    /**
     * Option key suffix for the time of a failed last run; no row when the
     * last counted run was good. (Not `_last_failure`: DisputeScheduler keeps
     * an array under that name.)
     */
    public const FAILED_SUFFIX = '_last_failed_run';

    /**
     * Hooks whose current run does not count, until their heartbeat callback
     * has run. This request only.
     *
     * @var array<string, true>
     */
    private static array $withheld = [];

    /**
     * Put the heartbeat behind every expected recurring hook. PHP_INT_MAX: a
     * handler that throws ends do_action before it.
     */
    public static function registerHeartbeats(): void
    {
        foreach (array_keys((array) apply_filters('bcc_expected_cron_hooks', [])) as $hook) {
            $hookName = (string) $hook;
            add_action($hookName, static function () use ($hookName): void {
                self::record($hookName);
            }, PHP_INT_MAX);
        }
    }

    /**
     * This run of the hook $run does not count as a success.
     *
     * For a handler that returns normally although the work was not done: it
     * caught its own error, another run holds its lock, or the rest of the
     * work follows under another hook. NOT for "nothing to do" or "switched
     * off": those are healthy runs. Writes nothing and logs nothing; the
     * caller logs its own failure.
     *
     * @param string $run The hook that runs the handler, read with
     *                    current_action() BEFORE the work: when a listener of
     *                    another hook throws, WordPress leaves that hook on
     *                    its stack, so in a catch it can name the wrong one.
     */
    public static function withhold(string $run): void
    {
        self::$withheld[$run] = true;
    }

    /**
     * The run that is happening now failed: it doesn't count, and System
     * Health says that $hook's last run failed until its next good run. Only
     * the time is kept, never the error; the caller logs that.
     *
     * @param string $hook The job, also when its last part runs under another
     *                     hook.
     * @param string $run  The hook that runs it now: see withhold().
     */
    public static function recordFailure(string $hook, string $run): void
    {
        self::withhold($run);
        update_option($hook . self::FAILED_SUFFIX, time(), false);
    }

    /**
     * Record a finished run of $hook, unless this run was withheld. Called by
     * the heartbeat, and by a job whose last part runs under another hook.
     */
    public static function record(string $hook): void
    {
        if (isset(self::$withheld[$hook])) {
            unset(self::$withheld[$hook]);
            return;
        }

        update_option($hook . self::HEARTBEAT_SUFFIX, time(), false);
        if (get_option($hook . self::FAILED_SUFFIX) !== false) {
            delete_option($hook . self::FAILED_SUFFIX);
        }
    }

    /**
     * bcc_system_health filter contributor. Gathers the live WP data and
     * defers all logic to the pure evaluate() so the rules stay testable.
     *
     * @param array<string, mixed> $health
     * @return array<string, mixed>
     */
    public static function contribute(array $health): array
    {
        /** @var array<string, HookMeta> $hooks */
        $hooks = (array) apply_filters('bcc_expected_cron_hooks', []);

        // One read for all of them: neither option is autoloaded.
        $names = [];
        foreach (array_keys($hooks) as $hook) {
            $names[] = $hook . self::HEARTBEAT_SUFFIX;
            $names[] = $hook . self::FAILED_SUFFIX;
        }
        wp_prime_option_caches($names);

        $lastSuccess     = [];
        $lastFailed      = [];
        $intervalSeconds = [];
        $schedules       = wp_get_schedules();

        foreach ($hooks as $hook => $meta) {
            $lastSuccess[$hook] = (int) get_option($hook . self::HEARTBEAT_SUFFIX, 0);
            $lastFailed[$hook]  = (int) get_option($hook . self::FAILED_SUFFIX, 0);
            $slug = is_array($meta) && isset($meta['interval']) ? (string) $meta['interval'] : '';
            if ($slug !== '' && isset($schedules[$slug]['interval'])) {
                $intervalSeconds[$slug] = (int) $schedules[$slug]['interval'];
            }
        }

        $health['crons'] = self::evaluate($hooks, $lastSuccess, $intervalSeconds, time(), $lastFailed);

        return $health;
    }

    /**
     * Pure freshness evaluation — no WP calls, fully unit-testable.
     *
     * @param array<string, HookMeta> $hooks            hook => meta (interval slug + description)
     * @param array<string, int>      $lastSuccess      hook => last-success unix ts (0 = never)
     * @param array<string, int>      $intervalSeconds  interval slug => seconds
     * @param int                     $now              current unix time
     * @param array<string, int>      $lastFailed       hook => unix ts of a failed last run (0 = it didn't fail)
     * @return array{summary: array{total: int, ok: int, stale: int, pending: int, last_run_failed: int, has_stale: bool}, jobs: array<string, JobHealth>}
     */
    public static function evaluate(array $hooks, array $lastSuccess, array $intervalSeconds, int $now, array $lastFailed = []): array
    {
        $jobs    = [];
        $ok      = 0;
        $stale   = 0;
        $pending = 0;
        $failed  = 0;

        foreach ($hooks as $hook => $meta) {
            $slug        = is_array($meta) && isset($meta['interval']) ? (string) $meta['interval'] : '';
            $description = is_array($meta) && isset($meta['description']) ? (string) $meta['description'] : '';
            $intervalSec = $intervalSeconds[$slug] ?? null;
            $ts          = $lastSuccess[$hook] ?? 0;
            $failedTs    = $lastFailed[$hook] ?? 0;
            $failed     += $failedTs > 0 ? 1 : 0;

            $threshold = $intervalSec !== null
                ? max($intervalSec * self::STALE_INTERVAL_MULTIPLIER, self::STALE_FLOOR_SECONDS)
                : null;

            if ($ts <= 0) {
                // Never recorded a success yet — install grace, not an alarm
                // (mirrors /system/ping treating recalc-ts 0 as 'pending').
                $state = 'pending';
                $age   = null;
                $pending++;
            } else {
                $age = max(0, $now - $ts);
                if ($threshold !== null && $age > $threshold) {
                    $state = 'stale';
                    $stale++;
                } else {
                    $state = 'ok';
                    $ok++;
                }
            }

            $jobs[$hook] = [
                'interval'          => $slug,
                'description'       => $description,
                'last_success_ts'   => $ts > 0 ? $ts : null,
                'last_failed_age_seconds' => $failedTs > 0 ? max(0, $now - $failedTs) : null,
                'age_seconds'       => $age,
                'threshold_seconds' => $threshold,
                'state'             => $state,
            ];
        }

        return [
            'summary' => [
                'total'     => count($jobs),
                'ok'        => $ok,
                'stale'     => $stale,
                'pending'   => $pending,
                // Counted next to the three states, not instead of them.
                'last_run_failed' => $failed,
                'has_stale' => $stale > 0,
            ],
            'jobs' => $jobs,
        ];
    }
}
