<?php

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Repositories\WalletSignalRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cron job handlers for the Trust Engine.
 *
 * Each public method corresponds to a WordPress cron hook.
 * All database access is delegated to repository classes.
 * Registered in bootstrap.php via Plugin::instance()->cronService().
 */
class CronService
{
    private VoteRepository $voteRepo;
    private ScoreRepository $scoreRepo;

    public function __construct(
        VoteRepository $voteRepo,
        ScoreRepository $scoreRepo
    ) {
        $this->voteRepo  = $voteRepo;
        $this->scoreRepo = $scoreRepo;
    }

    // ── Daily cleanup ───────────────────────────────────────────────────

    public function dailyCleanup(): void
    {
        if (!$this->acquireLock('bcc_cron_cleanup_lock', DAY_IN_SECONDS)) {
            return;
        }

        try {
        // The security log has two steps: archiveActivity() below moves rows
        // older than 90 days into the archive, and this deletes rows older than
        // 12 months for good, or empties the address in those that are kept.
        // It is first and has its own catch, so neither it nor the steps below
        // can hold the other up. applyRetention() logs a failed step itself.
        try {
            (new \BCC\Trust\Core\Repositories\AuditLogRepository())->applyRetention();
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[CronService] the retention of the security log failed', [
                'type'  => get_class($e),
                'error' => $e->getMessage(),
            ]);
        }

        // Clean old fingerprint records
        Plugin::instance()->deviceFingerprinter()->cleanOldRecords();

        // Clean old soft-deleted votes
        $this->voteRepo->cleanupOldDeleted();

        // Clean expired fraud analysis records
        $fraudRepo = Plugin::instance()->fraudAnalysisRepository();
        if ($fraudRepo->tableExists()) {
            $fraudRepo->deleteExpiredRecords();
        }

        // Clean expired behavior patterns
        $patternRepo = Plugin::instance()->patternRepository();
        if ($patternRepo->tableExists()) {
            $patternRepo->deleteExpired();
        }

        // Archive old activity logs (90+ days) to archive table.
        Plugin::instance()->userLifecycleService()->archiveActivity();

        // Retention sweep for the append-only trust ledgers. These tables
        // had no cleanup and grew unbounded under the daily recalc loop.
        // Each repo method is batched + capped + fail-loud and runs under
        // the bcc_cron_cleanup_lock already held above. Horizons in
        // includes/config/limits.php (score 90d, resolved reports 90d).
        // content_reports cleanup never touches pending rows.
        Plugin::instance()->scoreEventRepository()->cleanupOld();
        Plugin::instance()->contentReportRepository()->cleanupResolved();
        (new \BCC\Trust\Core\Repositories\FeedbackRepository())->cleanUp();

        // GitHub / X link flow: drop expired states and parked results (an
        // abandoned flow must not leave an encrypted token in user meta).
        (new OAuthLinkState())->purgeExpired();

        // Fraud scores come down day by day once the reason is gone. Last,
        // because it is the longest step: the ones above don't wait for it.
        (new FraudScoreDecay(Plugin::instance()->userInfoRepository()))->runDaily();
        } finally {
            $this->releaseLock('bcc_cron_cleanup_lock');
        }
    }

    // ── Hourly score recalculation ──────────────────────────────────────

    /**
     * Hourly safety-net recalculation.
     *
     * Processes pages that are stale (last_calculated_at > 1 hour) regardless
     * of the recalculate_required flag. This catches:
     *   - Pages where flagging failed
     *   - Pages that drifted without anyone noticing
     *   - Quarantined pages (resets their failure counter so they get a fresh retry)
     *
     * This is the ultimate drift guarantee: no page stays stale longer than
     * 1 hour even if the 5-minute processor is down, overloaded, or skipping
     * a specific page due to repeated failures.
     */
    public function hourlyRecalc(): void
    {
        // Unified advisory-lock key with processRecalculations() so the
        // two cron paths can never thunder on overlapping page sets
        // concurrently (earlier divergence: 'bcc_cron_recalc_lock' vs
        // 'bcc_recalc_lock' let both run simultaneously).
        if (!$this->acquireLock('bcc_recalc_lock', 2 * HOUR_IN_SECONDS)) {
            return;
        }

        try {
            // Reset quarantined pages so they get a fresh retry cycle.
            $resetCount = $this->scoreRepo->resetQuarantinedPages(self::RECALC_MAX_FAILURES);
            if ($resetCount > 0) {
                AuditLogger::log('recalc_quarantine_reset', 0, [
                    'pages_reset' => $resetCount,
                ], 'system');
            }

            // Process stale pages (regardless of flag)
            $stalePages = $this->scoreRepo->getStalePageIds(100);

            if (empty($stalePages)) {
                return;
            }

            // Wall-clock time budget. Without it one slow page's FOR UPDATE
            // transaction can starve the remaining 99 and exceed
            // max_execution_time on sites with hot rows.
            $deadline    = time() + (int) apply_filters('bcc_trust_hourly_recalc_budget', 120);
            $voteService = Plugin::instance()->voteService();
            $processed   = 0;
            $skipped     = 0;
            foreach ($stalePages as $page_id) {
                if (time() >= $deadline) {
                    $skipped = count($stalePages) - $processed;
                    \BCC\Core\Log\Logger::info('[CronService] hourlyRecalc hit time budget', [
                        'processed' => $processed,
                        'skipped'   => $skipped,
                        'total'     => count($stalePages),
                    ]);
                    break;
                }
                try {
                    // clearRecalcFlag=true: clear the recalculation flag
                    // inside the FOR UPDATE transaction to prevent the race
                    // where a live vote re-flags the page between COMMIT and
                    // an external flag-clearing UPDATE.
                    $voteService->recalculateScore((int) $page_id, true);
                    do_action('bcc_trust_score_recalculated', (int) $page_id);
                    $processed++;
                } catch (\Throwable $e) {
                    // Individual page failure should not stop the batch —
                    // \Throwable, not \Exception: a TypeError/Error from one
                    // page used to escape and abort the whole sweep (F-166).
                    \BCC\Core\Log\Logger::error('[CronService] hourlyRecalc failed', [
                        'page_id' => $page_id,
                        'type'    => get_class($e),
                        'error'   => $e->getMessage(),
                    ]);
                }
            }

            if ($processed > 0) {
                AuditLogger::log('hourly_recalc_complete', 0, [
                    'pages_processed'  => $processed,
                    'pages_skipped'    => $skipped,
                    'quarantine_reset' => $resetCount,
                ], 'system');
            }
        } finally {
            $this->releaseLock('bcc_recalc_lock');
        }
    }

    // ── Daily ML fraud update ───────────────────────────────────────────

    /**
     * Daily fraud score refresh for active users.
     *
     * Runs FraudDetector::getEnhancedFraudScore() on each active user, which:
     *  - Executes the full fraud analysis pipeline (behavioral, device, trust graph)
     *  - Stores results in user_info.fraud_score and fraud_analysis table
     *  - Returns the blended score (70% new analysis, 30% existing)
     *
     * High-risk users are flagged for admin review.
     */
    public function dailyFraudRefresh(): void
    {
        if (!$this->acquireLock('bcc_cron_fraud_refresh_lock', 2 * HOUR_IN_SECONDS)) {
            return;
        }

        try {
            $userInfoRepo = Plugin::instance()->userInfoRepository();

            // Rotate through all active users across successive runs.
            // Without the cursor, sites with >1000 active users saw the
            // same MySQL-heap-ordered subset processed forever while the
            // rest never got a fraud refresh.
            $cursorOption = 'bcc_trust_fraud_refresh_cursor';
            $afterId      = (int) get_option($cursorOption, 0);
            $active_users = $userInfoRepo->getActiveUserIds(30, 1000, $afterId);

            if (empty($active_users)) {
                // End of cursor — reset so the next run starts over.
                update_option($cursorOption, 0, false);
                return;
            }

            // Advance cursor to the largest returned id. If the batch was
            // short (< limit), reset to 0 so next run wraps to the start.
            $maxReturned = (int) max($active_users);
            $nextCursor  = count($active_users) < 1000 ? 0 : $maxReturned;
            update_option($cursorOption, $nextCursor, false);

            // Batch-fetch suspended user IDs to skip them.
            $suspended_ids = $userInfoRepo->getSuspendedUserIds($active_users);
            $suspended_set = array_flip($suspended_ids);

            // Time-budgeted processing: max 120 seconds to avoid cron timeout.
            $deadline  = time() + 120;
            $processed = 0;
            $affectedUserIds = [];

            foreach ($active_users as $user_id) {
                if (time() >= $deadline) {
                    \BCC\Core\Log\Logger::info('[bcc-trust] dailyFraudRefresh hit time budget', [
                        'processed' => $processed, 'total' => count($active_users),
                    ]);
                    break;
                }

                if (isset($suspended_set[(int) $user_id])) {
                    continue;
                }

                try {
                    $score = \BCC\Trust\Core\Security\FraudDetector::getEnhancedFraudScore((int) $user_id);
                } catch (\Throwable $e) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] Fraud refresh failed for user', [
                        'user_id' => $user_id, 'error' => $e->getMessage(),
                    ]);
                    continue;
                }

                $processed++;
                $affectedUserIds[] = (int) $user_id;

                // Bust fraud + user_info + eligibility caches so subsequent
                // reads use the freshly-computed score and the eligibility
                // gate re-evaluates on the next vote attempt.
                \BCC\Trust\Core\Security\FraudDetector::clearCache((int) $user_id);
                \BCC\Trust\Core\Support\CacheManager::delete(
                    "user_info_{$user_id}",
                    'bcc_trust',
                    'daily_fraud_refresh'
                );
                \BCC\Trust\Core\Services\Vote\VoteEligibilityChecker::invalidateForUser((int) $user_id);

                if ($score >= BCC_TRUST_FRAUD_HIGH) {
                    AuditLogger::log('daily_fraud_high_risk', (int) $user_id, [
                        'fraud_score' => $score,
                    ], 'user');
                }
            }

            // Bust page data caches and mark pages dirty for read model
            // sync so trust scores reflect the updated fraud weights.
            // Without this, pages owned by fraud-affected users show
            // stale scores until the next vote/action triggers a sync.
            //
            // Single batched IN() query replaces the prior per-user loop
            // (N get_posts queries + N mark-dirty loops) — both cache-bust
            // and dirty-mark now share the same page id list, eliminating
            // the N+1 pattern that starved the cron on sites with >500
            // fraud-affected users.
            $pageIds = Plugin::instance()->scoreRepository()->getPageIdsByOwners($affectedUserIds);
            \BCC\Trust\Core\Services\PageDataLoader::bustMany($pageIds);
            foreach ($pageIds as $pid) {
                PageReadModelSync::markDirty((int) $pid);
            }
        } finally {
            $this->releaseLock('bcc_cron_fraud_refresh_lock');
        }
    }

    // ── Daily graph update (batch PageRank) ─────────────────────────────

    /**
     * Daily graph analysis: PageRank recalculation + ring detection.
     *
     * Merged from the former separate hourlyRingDetection job — both
     * operations walk the trust graph, so running them together avoids
     * loading the edge set twice.
     */
    public function dailyGraphUpdate(): void
    {
        if (!$this->acquireLock('bcc_cron_graph_lock', 2 * HOUR_IN_SECONDS)) {
            return;
        }

        try {
            $graph = Plugin::instance()->trustGraph();

            // PageRank. F-574: the edge reads FAIL CLOSED. A read that cannot
            // be verified throws before any rank is computed or written, so
            // this run leaves every stored rank as it was and the next run
            // retries. Caught HERE only, so ring detection below still runs.
            try {
                $graph->batchCalculateAllRanks();
            } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] PageRank skipped: the edge graph could not be read; ranks unchanged', [
                    'error' => $e->getMessage(),
                ]);
            }

            // Ring / sybil detection (cache results for FraudDetector lookups)
            $ringMinSize = defined('BCC_TRUST_RING_MIN_SIZE') ? BCC_TRUST_RING_MIN_SIZE : 3;
            // F-209: the ring reads FAIL CLOSED. On a failed read do NOT
            // write ring_results — caching [] would hide every ring from
            // the admin dashboard and FraudDetector for a day. The last
            // good value stays until its own TTL; PageRank above is done.
            try {
                $rings = $graph->getSuspiciousClusters($ringMinSize);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] ring detection failed — ring_results left unchanged', [
                    'error' => $e->getMessage(),
                ]);
                return;
            }
            // Shared cache key with AdminDashboardRepository::getRingsData()
            wp_cache_set('ring_results', $rings, 'bcc_trust_admin', DAY_IN_SECONDS);
        } finally {
            $this->releaseLock('bcc_cron_graph_lock');
        }
    }

    /**
     * Weekly slow-ring endorsement scan — scale-hardening Phase 3.
     *
     * Detects paced reciprocal-vouch rings that evade the per-request
     * throttles on the cast path (MeAttestationsEndpoint Throttle +
     * AttestationService advisory-lock serialization) by spreading
     * casts over multiple days. Patience-evasion. Reads attestation
     * edges via AttestationRepository::getMutualVouchPairsInWindow.
     *
     * Why a separate weekly cron (not merged into dailyGraphUpdate):
     *   1. Different cadence — slow rings by definition don't need daily
     *      detection; weekly is honest about the signal class.
     *   2. Different lock domain — daily graph update holds its lock for
     *      up to 2h; this scan should never block the daily graph work.
     *   3. Cheap enough to be free — TrustGraph caches the result for
     *      one hour anyway; a second daily caller would be a cache hit.
     *
     * Soft-flag posture: detectSlowEndorsementRings stores patterns +
     * writes audit logs but does NOT auto-increment fraud_score. Ops
     * escalates rings to action manually after reviewing the pattern.
     */
    public function weeklySlowRingScan(): void
    {
        if (!$this->acquireLock('bcc_cron_slow_ring_lock', HOUR_IN_SECONDS)) {
            return;
        }

        try {
            $graph = Plugin::instance()->trustGraph();

            $windowDays = defined('BCC_TRUST_SLOW_RING_WINDOW_DAYS')
                ? (int) BCC_TRUST_SLOW_RING_WINDOW_DAYS
                : 14;

            // F-209: the read fails closed; a failed scan is logged as a
            // failure, never reported as "0 rings found".
            try {
                $rings = $graph->detectSlowEndorsementRings($windowDays);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] weekly slow-ring scan failed', [
                    'window_days' => $windowDays,
                    'error'       => $e->getMessage(),
                ]);
                return;
            }

            \BCC\Core\Log\Logger::info(
                '[bcc-trust] weekly slow-ring scan complete',
                [
                    'rings_found' => count($rings),
                    'window_days' => $windowDays,
                ]
            );
        } finally {
            $this->releaseLock('bcc_cron_slow_ring_lock');
        }
    }

    // ── Daily vote vesting — RETIRED (Rank Phase 2) ─────────────────────
    //
    // dailyVesting() graduated vote rows through the 5 stages by
    // recomputing vested_weight from the RAW weight column, which
    // overwrote every velocity-capped correctWeight() value and let the
    // next recalc re-sum uncapped (audit conflict #10). Deleted rather
    // than disabled; vote-TIME vesting (VoteWeightCalculator + the
    // trust-weights.php constants + the vesting columns) stays live until
    // the Phase 6 weight-formula cutover.

    // ── Nightly operator-reliability recompute (daily) ──────────────────

    /**
     * Recompute the operator-reliability cache (Slice 3).
     *
     * The AttestationOutcomeClassifier is expensive per operator, so the
     * /me/reliability + standing read paths memoize it in
     * bcc_attestor_reliability_cache. This sweep recomputes every active
     * attestor's row nightly, and the row of a member who has withdrawn
     * everything until it has settled: it pages forward by attestor user_id
     * (cursor option), classifies each operator, derives the §J.3.2
     * standing via ReliabilityStandingComputer::fromReliability, computes
     * the week-over-week trend, and upserts.
     *
     * Bounded + time-budgeted: batch size 200, $deadline = now + 300s.
     * The cursor persists each batch so a deadline-interrupted run resumes
     * next tick; a short final batch wraps the cursor to 0. Per-operator
     * failures are isolated (logged + counted) so one bad row never aborts
     * the sweep. The advisory lock is released in finally.
     */
    public function sweepAttestorReliability(): void
    {
        if (!$this->acquireLock('bcc_cron_reliability_sweep_lock', DAY_IN_SECONDS)) {
            return;
        }

        $plugin     = Plugin::instance();
        $attestRepo = $plugin->attestationRepository();
        $cacheRepo  = $plugin->attestorReliabilityCacheRepository();
        $classifier = $plugin->attestationOutcomeClassifier();

        $batchSize    = 200;
        $cursorOption = 'bcc_attestor_reliability_cursor';
        $cursor       = (int) get_option($cursorOption, 0);
        $deadline     = time() + 300;

        $highlyMin     = (float) apply_filters('bcc_reliability_highly_min', BCC_RELIABILITY_HIGHLY_MIN);
        $consistentMin = (float) apply_filters('bcc_reliability_consistent_min', BCC_RELIABILITY_CONSISTENT_MIN);
        $minForStanding = (int) apply_filters('bcc_reliability_min_for_standing', BCC_RELIABILITY_MIN_FOR_STANDING);
        $epsilon        = (float) apply_filters('bcc_reliability_trend_epsilon', BCC_RELIABILITY_TREND_EPSILON);

        $processed = 0;
        $failed    = 0;

        try {
            do {
                try {
                    $userIds = $attestRepo->listDistinctAttestorIdsAfter($cursor, $batchSize);
                } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
                    // Not the end of the list: the next run starts at the beginning.
                    update_option($cursorOption, 0, false);
                    \BCC\Core\Log\Logger::error('[bcc-trust] reliability sweep stopped: the list of members could not be read', [
                        'processed' => $processed,
                        'failed'    => $failed,
                        'error'     => $e->getMessage(),
                    ]);
                    return; // finally releases the lock
                }
                if ($userIds === []) {
                    // End of cursor — wrap to 0 so the next tick restarts.
                    if ($cursor > 0) {
                        update_option($cursorOption, 0, false);
                    }
                    break;
                }

                foreach ($userIds as $userId) {
                    try {
                        $this->recomputeAttestorReliabilityRow(
                            $userId,
                            $classifier,
                            $cacheRepo,
                            $highlyMin,
                            $consistentMin,
                            $minForStanding,
                            $epsilon
                        );
                        $processed++;
                    } catch (\Throwable $e) {
                        $failed++;
                        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                            \BCC\Core\Log\Logger::warning(
                                '[bcc-trust] reliability sweep: per-operator recompute failed',
                                ['user_id' => $userId, 'error' => $e->getMessage()]
                            );
                        }
                    }
                }

                // Advance + persist the cursor to the largest id returned so a
                // mid-run crash resumes instead of reprocessing.
                $cursor = (int) end($userIds);
                update_option($cursorOption, $cursor, false);

                if (count($userIds) < $batchSize) {
                    // Short batch — reached the end; wrap for the next run.
                    update_option($cursorOption, 0, false);
                    break;
                }

                if (time() >= $deadline) {
                    break; // cursor persisted; resume next tick.
                }
            } while (true);

            \BCC\Core\Log\Logger::info('[bcc-trust] Attestor reliability sweep complete', [
                'processed' => $processed,
                'failed'    => $failed,
                'cursor'    => $cursor,
            ]);
        } finally {
            $this->releaseLock('bcc_cron_reliability_sweep_lock');
        }
    }

    /**
     * §J.12 — nightly elite-eligibility gate recompute.
     *
     * Event subscriptions cover attestation casts/revokes and dispute
     * resolutions, but two gate inputs change with no event to hang off:
     * a member CROSSING the tenure threshold, and an upheld dispute AGEING
     * OUT of the trailing window. Both are silent state changes that only a
     * sweep can notice.
     *
     * Scoped to pages at or above the elite score threshold. Below it the gate
     * cannot alter the tier, so evaluating those rows would burn the entire
     * budget producing no observable change.
     */
    public function sweepEliteEligibility(): void
    {
        if (!$this->acquireLock('bcc_cron_elite_eligibility_lock', DAY_IN_SECONDS)) {
            return;
        }

        $plugin  = Plugin::instance();
        $service = $plugin->eliteEligibilityService();
        $scores  = $plugin->scoreRepository();

        $batchSize = 200;
        $deadline  = time() + 300;
        $minScore  = defined('BCC_TRUST_TIER_ELITE') ? (int) BCC_TRUST_TIER_ELITE : 80;

        // Re-evaluate anything not looked at in the last ~23h, so a daily
        // cadence never skips a row because the sweep drifted a few minutes.
        $staleBefore = gmdate('Y-m-d H:i:s', time() - (23 * HOUR_IN_SECONDS));

        $processed = 0;
        $failed    = 0;
        $offset    = 0;

        try {
            do {
                $pageIds = $scores->listPagesForEliteSweep($minScore, $staleBefore, $batchSize, $offset);
                if ($pageIds === []) {
                    break;
                }

                foreach ($pageIds as $pageId) {
                    try {
                        $service->recomputeFor($pageId);
                        $processed++;
                    } catch (\Throwable $e) {
                        $failed++;
                        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                            \BCC\Core\Log\Logger::warning(
                                '[bcc-trust] elite eligibility sweep: per-page recompute failed',
                                ['page_id' => $pageId, 'error' => $e->getMessage()]
                            );
                        }
                    }
                }

                // No cursor: recomputeFor() stamps elite_eligible_at, which
                // removes the row from the work-list query. Paging by offset
                // would then SKIP rows as the result set shrinks beneath us,
                // so the offset stays at 0 and each pass re-queries the
                // remaining stale set.
                if (count($pageIds) < $batchSize) {
                    break;
                }

                if (time() >= $deadline) {
                    break; // remaining rows are still stale; next tick picks them up.
                }
            } while (true);

            \BCC\Core\Log\Logger::info('[bcc-trust] Elite eligibility sweep complete', [
                'processed' => $processed,
                'failed'    => $failed,
            ]);
        } finally {
            $this->releaseLock('bcc_cron_elite_eligibility_lock');
        }
    }

    /**
     * Recompute + upsert one attestor's reliability cache row.
     *
     * Reads the existing cache row to resolve the week-over-week baseline:
     * when the baseline is unset or ≥ 7 days old, it rolls forward to the
     * PREVIOUS operator_reliability and re-stamps baseline_at=now. The
     * trend direction compares the freshly computed reliability against
     * that baseline within a ±$epsilon dead-band (steady), above
     * (improving), below (softening) — the §J.5 contract enum.
     *
     * A failed read throws before anything is saved, and so does a failed
     * save, so the member keeps the row they had; the sweep counts and logs
     * it and goes on.
     */
    private function recomputeAttestorReliabilityRow(
        int $userId,
        \BCC\Trust\Core\Services\AttestationOutcomeClassifier $classifier,
        \BCC\Trust\Core\Repositories\AttestorReliabilityCacheRepository $cacheRepo,
        float $highlyMin,
        float $consistentMin,
        int $minForStanding,
        float $epsilon
    ): void {
        $classification = $classifier->classifyForAttestor($userId, true);
        $reliability    = $classification['reliability'];
        $countedCasts   = $classification['counted'];
        $totalCasts     = (int) ($classification['track_record']['total_attestations'] ?? 0);

        // Slice 4 — Early Read sub-tracks (SELF-ONLY). Persisted so a cache
        // HIT serves the same /me/reliability sub-track values as a MISS.
        $consensusReliability = (float) ($classification['consensus_reliability'] ?? 0.0);
        $earlyReadAccuracy    = (float) ($classification['early_read_accuracy'] ?? 0.0);

        // The outcome breakdown — persisted so a cache HIT serves the same
        // /me/reliability track_record as a cache MISS (live classify).
        $rawOutcomes = $classification['track_record']['outcomes'] ?? [];
        $outcomes = [
            'targets_disputed_and_upheld'           => (int) ($rawOutcomes['targets_disputed_and_upheld'] ?? 0),
            'targets_disputed_and_dismissed'        => (int) ($rawOutcomes['targets_disputed_and_dismissed'] ?? 0),
            'targets_received_further_attestations' => (int) ($rawOutcomes['targets_received_further_attestations'] ?? 0),
            'targets_clean_and_active'              => (int) ($rawOutcomes['targets_clean_and_active'] ?? 0),
        ];

        $standing = ReliabilityStandingComputer::fromReliability(
            $reliability,
            $countedCasts,
            $highlyMin,
            $consistentMin,
            $minForStanding
        );

        $now    = gmdate('Y-m-d H:i:s');
        $nowTs  = time();
        $sevenDays = 7 * DAY_IN_SECONDS;

        $existing = $cacheRepo->getByUserId($userId, true);

        $baseline   = $reliability;   // default for a first-ever row
        $baselineAt = $now;

        if ($existing !== null) {
            $prevReliability = isset($existing->operator_reliability)
                ? (float) $existing->operator_reliability
                : 0.0;
            $prevBaseline = isset($existing->reliability_baseline)
                ? (float) $existing->reliability_baseline
                : $prevReliability;
            $prevBaselineAtRaw = isset($existing->baseline_at) && is_string($existing->baseline_at) && $existing->baseline_at !== ''
                ? (string) $existing->baseline_at
                : null;

            $baselineAge = null;
            if ($prevBaselineAtRaw !== null) {
                $parsed = strtotime($prevBaselineAtRaw . ' UTC');
                if ($parsed !== false) {
                    $baselineAge = $nowTs - $parsed;
                }
            }

            if ($prevBaselineAtRaw === null || $baselineAge === null || $baselineAge >= $sevenDays) {
                // Roll the baseline forward to the previous reliability and
                // re-stamp. This makes the trend a week-over-week comparison.
                $baseline   = $prevReliability;
                $baselineAt = $now;
            } else {
                // Within the current week — keep the standing baseline.
                $baseline   = $prevBaseline;
                $baselineAt = $prevBaselineAtRaw;
            }
        }

        // Direction enum is the §J.5 / api-contract-v1.md contract value:
        // "softening" | "steady" | "improving" (NOT "rising").
        $trend = 'steady';
        $delta = $reliability - $baseline;
        if ($delta > $epsilon) {
            $trend = 'improving';
        } elseif ($delta < -$epsilon) {
            $trend = 'softening';
        }

        $saved = $cacheRepo->upsert(
            $userId,
            $reliability,
            $standing,
            $totalCasts,
            $trend,
            $baseline,
            $baselineAt,
            $outcomes,
            $now,
            $consensusReliability,
            $earlyReadAccuracy
        );
        if (!$saved) {
            throw new \RuntimeException('the reliability row was not saved');
        }
    }

    // ── Process flagged recalculations (every 5 min) ────────────────────

    /** Maximum time budget per cron run (seconds). */
    private const RECALC_TIME_BUDGET = 120;

    /** Pages to fetch per DB round-trip. */
    private const RECALC_FETCH_SIZE = 100;

    /** After this many consecutive failures, stop retrying automatically. */
    private const RECALC_MAX_FAILURES = 3;

    /**
     * Process all flagged pages within a time budget.
     *
     * Adaptive batching: instead of a fixed LIMIT, fetches pages in chunks
     * and processes until the time budget is exhausted or the queue is empty.
     * This guarantees that a backlog of 200+ pages from a vesting batch is
     * cleared in a single cron run (≤2 minutes) rather than queuing across
     * 4+ runs over 20 minutes.
     *
     * Failure tracking: pages that throw during recalculation get their
     * recalc_failures counter incremented. After RECALC_MAX_FAILURES (3)
     * consecutive failures, the page is removed from the queue and logged.
     * This prevents one broken page from consuming a queue slot forever.
     *
     * Max drift guarantee: 10 minutes. Cron fires every 5 minutes.
     * Each run processes the full queue (time-bounded). A page flagged at
     * T=0 is processed by T=5 (next cron) or T=10 (if prior run was busy).
     */
    public function processRecalculations(): void
    {
        if (!$this->acquireLock('bcc_recalc_lock', 300)) {
            return;
        }

        try {
            $voteService = Plugin::instance()->voteService();
            $deadline    = time() + self::RECALC_TIME_BUDGET;
            $processed   = 0;
            $failed      = 0;
            $quarantined = 0;

            // Pages attempted THIS tick. A failed recalc rolls back its
            // transaction, so recalculate_required stays 1 and
            // last_calculated_at is unchanged — the page re-sorts to the front
            // of the very next getFlaggedPageIds fetch. Without this guard the
            // do-while would retry it back-to-back and burn all
            // RECALC_MAX_FAILURES inside one tick, quarantining a page over a
            // 1-3s transient. Attempt each page once per tick; its retries land
            // on subsequent 5-min ticks (the documented "3 consecutive
            // failures across runs" design), giving the transient time to
            // clear. [audit M-B2]
            $attempted = [];

            // Process in chunks until queue is empty or time budget exhausted
            do {
                $pageIds = $this->scoreRepo->getFlaggedPageIds(
                    self::RECALC_MAX_FAILURES,
                    self::RECALC_FETCH_SIZE
                );

                if (empty($pageIds)) {
                    break;
                }

                $progressed = false;

                foreach ($pageIds as $pageId) {
                    if (time() >= $deadline) {
                        break 2; // Exit both loops — time's up
                    }

                    $pid = (int) $pageId;
                    if (isset($attempted[$pid])) {
                        continue; // already tried this tick — retry next tick
                    }
                    $attempted[$pid] = true;
                    $progressed = true;

                    try {
                        $voteService->recalculateScore((int) $pageId, true);
                        do_action('bcc_trust_score_recalculated', (int) $pageId);
                        $processed++;

                    } catch (\Throwable $e) {
                        // \Throwable, not \Exception (F-166). A TypeError /
                        // Error used to escape here and abort the WHOLE tick
                        // without counting the failure, so the page was never
                        // quarantined, stayed first in the queue (ordered by
                        // last_calculated_at ASC) and starved every page
                        // behind it on every tick.
                        $failed++;

                        // Increment failure counter
                        $this->scoreRepo->incrementRecalcFailures((int) $pageId);

                        // Check if page has hit the failure threshold
                        $failures = $this->scoreRepo->getRecalcFailures((int) $pageId);

                        if ($failures >= self::RECALC_MAX_FAILURES) {
                            // Quarantine: remove from queue, log for investigation
                            $this->scoreRepo->clearRecalcFlag((int) $pageId);
                            $quarantined++;

                            AuditLogger::log('recalc_quarantined', (int) $pageId, [
                                'failures'  => $failures,
                                'last_error' => substr($e->getMessage(), 0, 255),
                            ], 'system');

                            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                                \BCC\Core\Log\Logger::error(
                                    '[bcc-trust] Page quarantined from recalculation queue',
                                    [
                                        'page_id'    => (int) $pageId,
                                        'failures'   => $failures,
                                        'error'      => $e->getMessage(),
                                    ]
                                );
                            }
                        }
                    }
                }

                // If the whole fetched batch was already attempted this tick
                // (e.g. a small queue of only failing pages), stop re-fetching
                // — otherwise the do-while spins on the same rows until the
                // deadline. Fresh pages, if any, are picked next tick.
                if (!$progressed) {
                    break;
                }
            } while (time() < $deadline);

            // Log batch summary if anything happened
            if ($processed > 0 || $failed > 0) {
                AuditLogger::log('recalc_batch_complete', 0, [
                    'processed'   => $processed,
                    'failed'      => $failed,
                    'quarantined' => $quarantined,
                    'time_used'   => time() + self::RECALC_TIME_BUDGET - $deadline,
                ], 'system');
            }

            // Heartbeat: record that the recalc cron completed successfully.
            // The bcc-core /system/ping endpoint reads this timestamp to
            // detect stalled cron (>15 min stale triggers HTTP 503).
            update_option('bcc_trust_last_recalc_run', time(), false);
        } finally {
            $this->releaseLock('bcc_recalc_lock');
        }
    }

    // ── Hot-feed warm (anon first page) ─────────────────────────────────

    /**
     * Minutely warm of the anonymous /feed/hot first page (§F2).
     *
     * Rebuilds the post-hydration `{items, pagination}` payload and
     * stores it unconditionally (refresh even on hit), so anonymous
     * cold hits never pay the inline build (~20s measured cold on
     * Local — docs/capacity-model.md baseline).
     *
     * No DegradationMetric subsystem here — deliberate scope cut: the
     * failure mode is benign (requests fall back to the inline build)
     * and a new subsystem would require the cross-repo canonical-map +
     * docs registration dance.
     */
    public function warmHotFeed(): void
    {
        try {
            Plugin::instance()->feedRankingService()->warmHotFeed(
                \BCC\Trust\Core\Services\Feed\FeedRankingService::HOT_WARM_LIMIT
            );
        } catch (\Throwable $e) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] hot-feed warm failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    // ── Cron scheduling ─────────────────────────────────────────────────

    /**
     * @param array<string, array{interval: int, display: string}> $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public static function addCronIntervals(array $schedules): array
    {
        // V2 Phase 1a: NftEthIndexerWorker ticks every minute. Tighter
        // than wp-core's 5-min default because chain indexing is
        // time-sensitive — also why the production-cron staleness
        // detector runs with a 5-min threshold instead of 15.
        if (!isset($schedules['bcc_one_minute'])) {
            $schedules['bcc_one_minute'] = [
                'interval' => 60,
                'display'  => 'Every Minute',
            ];
        }
        if (!isset($schedules['bcc_five_minutes'])) {
            $schedules['bcc_five_minutes'] = [
                'interval' => 300,
                'display'  => 'Every 5 Minutes',
            ];
        }
        // §I1 weekly digest cadence. WP core registered `weekly` only
        // recently and inconsistently across versions — registering our
        // own keeps the schedule stable.
        if (!isset($schedules['bcc_weekly'])) {
            $schedules['bcc_weekly'] = [
                'interval' => WEEK_IN_SECONDS,
                'display'  => 'Once Weekly (BCC)',
            ];
        }
        return $schedules;
    }

    /**
     * How often the state-aware health check may run when the version is
     * unchanged. Filterable so a site recovering from an incident can tighten
     * it without a deploy.
     */
    private const HEALTH_CHECK_INTERVAL = 3600; // one hour; literal, not
    // HOUR_IN_SECONDS, because a class constant referencing a WordPress
    // constant only fails at first use — and unit tests run without WP.

    /** Timestamp option for the health-check throttle. */
    private const HEALTH_CHECK_OPTION = 'bcc_trust_cron_health_checked_at';

    /**
     * The recurring hooks this service owns and will restore.
     *
     * Kept in step with `includes/cron-hooks.php` by
     * CronScheduleSelfHealTest::testEveryOwnedJobIsInTheCanonicalInventory —
     * the two drifted apart once already, which is how
     * `bcc_trust_weekly_slow_ring_scan` ended up scheduled here but filed
     * under `cleanup_only` there, invisible to the drift detector.
     *
     * @return array<string, string> hook => cron schedule slug
     */
    public static function ownedJobs(): array
    {
        $jobs = [
            'bcc_trust_daily_cleanup'          => 'daily',    // cleanup + archive + fraud decay
            'bcc_trust_hourly_recalc'          => 'hourly',   // stale page recalc
            'bcc_trust_daily_ml_update'        => 'daily',    // daily fraud refresh (renamed from ML)
            'bcc_trust_daily_graph_update'     => 'daily',    // PageRank + ring detection (merged)
            'bcc_trust_process_recalculations' => 'bcc_five_minutes', // recalc queue processor
            'bcc_trust_daily_maintenance'      => 'daily',            // read model sync safety net
            'bcc_trust_weekly_digest'          => 'bcc_weekly',       // §I1 email digest
            'bcc_trust_weekly_slow_ring_scan'  => 'bcc_weekly',       // scale-hardening: slow endorsement-ring detection
            'bcc_trust_daily_contribution_recovery' => 'daily',      // trust recovery through contribution
            'bcc_attestor_reliability_sweep'   => 'daily',           // Slice 3: nightly operator-reliability recompute
            'bcc_trust_elite_eligibility_sweep' => 'daily',          // §J.12: nightly elite-gate recompute
            'bcc_trust_feed_hot_warm'          => 'bcc_one_minute',  // anon /feed/hot first-page payload warm
            // F-324: the age TTL on post-view dedupe rows
            // (PostReachRepository::DEDUPE_MAX_AGE_SECONDS, 36h). Hourly, not
            // daily — the retention backs a privacy promise of deletion
            // within 48 hours, so the sweep must run far more often than the
            // window it enforces, AND the window is held below the promise so
            // that this interval plus cron drift still fits inside it.
            'bcc_trust_post_reach_dedupe_sweep' => 'hourly',
            // F-581: the PeepSo upkeep BCC depends on (trending hashtags,
            // expired mayfly rows, registration-avatar temp files), run by
            // BCC because PeepSo's own maintenance bundle is not run here.
            // See Integration\PeepSoUpkeep for what it does and never does.
            'bcc_trust_peepso_upkeep'          => 'bcc_five_minutes',
            // What deleted accounts left behind and the request could not
            // remove (MemberErasureJob).
            'bcc_trust_member_erasure'         => 'bcc_one_minute',
            // Ends PeepSo bans whose end date is reached (Integration\PeepSoBanExpiry).
            'bcc_trust_peepso_ban_expiry'      => 'hourly',
        ];

        /**
         * Filter the recurring hooks this service owns.
         *
         * Removing an entry opts a site out entirely: the hook is neither
         * scheduled by scheduleAll() nor treated as missing by the self-heal
         * check, so an intentionally disabled job is never resurrected.
         *
         * @param array<string, string> $jobs hook => cron schedule slug
         */
        $filtered = apply_filters('bcc_trust_owned_cron_jobs', $jobs);

        return is_array($filtered) ? $filtered : $jobs;
    }

    /**
     * Owned recurring hooks that are not currently scheduled.
     *
     * A hook that a site has deliberately disabled through the
     * `bcc_trust_owned_cron_jobs` filter is not "missing" — it is not owned,
     * so it never appears here and self-healing will not resurrect it.
     *
     * @return array<string, string> hook => schedule slug
     */
    public static function missingJobs(): array
    {
        $missing = [];
        foreach (self::ownedJobs() as $hook => $interval) {
            if (!wp_next_scheduled($hook)) {
                $missing[$hook] = $interval;
            }
        }
        return $missing;
    }

    public static function scheduleAll(): void
    {
        $jobs = self::ownedJobs();

        // Clear retired hooks so they don't fire orphaned actions.
        $retired = [
            'bcc_trust_hourly_graph_update',    // legacy alias for daily_graph_update — @retire-after: production confirms zero scheduled instances for 30+ days
            'bcc_trust_hourly_ring_detection',  // merged into daily_graph_update
            'bcc_trust_hourly_risk_refresh',    // user_risk table merged into user_info
            'bcc_trust_backfill_edges',         // fresh system, no history to backfill
            'bcc_trust_archive_activity_event', // merged into daily_cleanup
        ];
        foreach ($retired as $hook) {
            wp_clear_scheduled_hook($hook);
        }

        foreach ($jobs as $hook => $interval) {
            if (!wp_next_scheduled($hook)) {
                wp_schedule_event(time(), $interval, $hook);
            }
        }
    }

    /**
     * Keep the schedule correct — on version change AND on drift.
     *
     * The version gate alone was not enough. When bcc-core fails to load (a
     * missing GMP extension is the observed cause) this plugin never boots,
     * its `cron_schedules` filter never registers, and WP-Cron cannot
     * reschedule events whose interval slug it no longer recognises. Fifteen
     * recurring events dropped out within fifteen seconds of one such boot.
     * Once the extension was restored the version had NOT changed, so
     * scheduleAll() was skipped and the events stayed gone — permanently,
     * because nothing else re-registers them.
     *
     * So: a version change still schedules immediately, and otherwise a
     * throttled health check restores anything owned that has gone missing.
     *
     * Three properties this has to hold:
     *
     *  - **Cheap.** This runs on ordinary requests, not just cron. Both
     *    options it reads are written AUTOLOADED (F-117), so on a site with
     *    no persistent object cache they come from the one alloptions load
     *    instead of costing a SELECT each on every request (they used to be
     *    autoload=no: two extra queries per request). Existing rows flip on
     *    their next write — the health stamp within the hour, the version
     *    stamp at the next version bump. The drift scan is behind a
     *    timestamp throttle so it runs at most hourly.
     *  - **Concurrency-safe.** Two simultaneous requests could both pass the
     *    throttle. The repair itself is taken under the same advisory lock
     *    the other cron paths use, and re-checks under that lock, so a loser
     *    finds nothing to do. wp_schedule_event() is also guarded by
     *    wp_next_scheduled() inside scheduleAll(), making a duplicate
     *    impossible even if both somehow proceeded.
     *  - **Not cron-dependent.** Missing cron state is exactly what this
     *    repairs, so it cannot be driven by WP-Cron. It is wired to `init`
     *    and `admin_init` in bcc-trust.php — any request will do.
     */
    public static function maybeReschedule(): void
    {
        if (get_option('bcc_trust_cron_version') !== BCC_TRUST_VERSION) {
            self::healSchedule();
            update_option('bcc_trust_cron_version', BCC_TRUST_VERSION, true);
            return;
        }

        /**
         * Filter the minimum gap between drift checks.
         *
         * @param int $seconds Default one hour.
         */
        $interval = (int) apply_filters('bcc_trust_cron_health_interval', self::HEALTH_CHECK_INTERVAL);
        $last     = (int) get_option(self::HEALTH_CHECK_OPTION, 0);
        $now      = time();

        // A clock that moved backwards must not park the check forever.
        if ($last > $now) {
            $last = 0;
        }
        if ($last > 0 && ($now - $last) < $interval) {
            return;
        }

        // Stamp BEFORE scanning so a burst of concurrent requests collapses to
        // one scan even before the advisory lock is reached.
        update_option(self::HEALTH_CHECK_OPTION, $now, true);

        if (self::missingJobs() === []) {
            return;
        }

        self::healSchedule();
    }

    /**
     * Restore the owned schedule under the shared cron advisory lock.
     *
     * Re-reads the missing set inside the lock: by the time a second request
     * gets here the winner has usually already repaired everything, and this
     * turns the loser into a no-op instead of a redundant scheduleAll().
     */
    private static function healSchedule(): void
    {
        if (!\BCC\Core\DB\AdvisoryLock::acquire('bcc_cron_schedule_lock', 0)) {
            return; // another request is repairing; nothing to do
        }

        try {
            $missing = self::missingJobs();

            self::scheduleAll();

            if ($missing !== []) {
                \BCC\Core\Log\Logger::warning('[CronService] restored missing recurring events', [
                    'hooks' => array_keys($missing),
                    'count' => count($missing),
                ]);
                AuditLogger::log('cron_schedule_self_healed', 0, [
                    'hooks' => array_keys($missing),
                ], 'system');
            }
        } finally {
            \BCC\Core\DB\AdvisoryLock::release('bcc_cron_schedule_lock');
        }
    }

    // ── Cache invalidation hooks ────────────────────────────────────────

    public static function registerCacheInvalidation(): void
    {
        add_action('bcc_trust_vote_cast', function ($voterId, $pageId) {
            PageDataLoader::bust((int) $pageId);
        }, 10, 2);

        add_action('bcc_trust_vote_removed', function ($voterId, $pageId) {
            PageDataLoader::bust((int) $pageId);
        }, 10, 2);

        add_action('bcc_trust_vote_changed', function ($voterId, $pageId) {
            PageDataLoader::bust((int) $pageId);
        }, 10, 2);

        // Priority 5: run BEFORE the onchain-signals WalletSeedService listener
        // (priority 10) which makes network calls that could fail/throw.
        // This ensures the onchain_signals row and cache bust always happen
        // even if downstream seed calls hit a timeout.
        add_action('bcc_wallet_verified', function ($userId, $chain = '', $address = '') {
            try {
                PageDataLoader::bustForUser((int) $userId);

                // Ensure an onchain_signals row exists so wallets verified via
                // the Onchain domain's AJAX path still appear in trust scoring.
                // Without this, only wallets verified through the Core domain's
                // REST path would have scoring rows.
                if ($chain && $address) {
                    // Only a row whose wallet the member has now counts: one
                    // left behind by a removed wallet is not this one's.
                    if (!isset(WalletSignalRepository::getAllForUser((int) $userId)[$chain])) {
                        WalletSignalRepository::upsert(
                            (int) $userId,
                            $chain,
                            $address,
                            'none'  // No contract_address available from hook — role stays 'none'
                        );
                    }
                }
            } catch (\Throwable $e) {
                if (class_exists('BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::error('[bcc-trust] wallet_verified listener failed', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }, 5, 3);

        // The removed wallet's own row is deleted by
        // BonusService::handleWalletDisconnect(). The member's other wallets
        // on that chain keep theirs untouched.
        add_action('bcc_wallet_disconnected', function ($userId) {
            PageDataLoader::bustForUser((int) $userId);
        }, 10, 1);

        add_action('save_post', function ($postId, $post) {
            if (in_array($post->post_type, ['peepso-page', 'post', 'page'], true)) {
                PageDataLoader::bust((int) $postId);
            }
        }, 10, 2);
    }

    // ── Admin notices ───────────────────────────────────────────────────

    public static function systemRequirementsNotice(): void
    {
        global $wp_version;
        if (version_compare($wp_version, '5.8', '<')) {
            echo '<div class="notice notice-warning"><p>';
            echo 'BCC Trust Engine recommends WordPress 5.8 or higher for optimal performance.';
            echo '</p></div>';
        }

        $table_exists = Plugin::instance()->scoreRepository()->tableExists();
        if (!$table_exists) {
            echo '<div class="notice notice-error"><p>';
            echo 'BCC Trust Engine database tables were not created. Please deactivate and reactivate the plugin.';
            echo '</p></div>';
        }

        // Warn if DISABLE_WP_CRON is set but critical cron events haven't fired.
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            $criticalHook = 'bcc_trust_process_recalculations';
            $nextScheduled = wp_next_scheduled($criticalHook);
            // If the event is overdue by more than 15 minutes, system cron is likely missing.
            if ($nextScheduled && $nextScheduled < (time() - 900)) {
                echo '<div class="notice notice-error"><p>';
                echo '<strong>BCC Trust Engine:</strong> ';
                echo 'DISABLE_WP_CRON is enabled but the score recalculation cron is overdue. ';
                echo 'Trust scores will not update until a system cron is configured. ';
                echo 'Add to your server crontab: <code>*/5 * * * * curl -s ';
                echo esc_html(site_url('/wp-cron.php?doing_wp_cron'));
                echo ' >/dev/null 2>&1</code>';
                echo '</p></div>';
            }
        }
    }

    // ── Private helpers ─────────────────────────────────────────────────

    /**
     * Acquire a MySQL advisory lock (atomic, session-scoped).
     *
     * Unlike the previous transient-based lock, GET_LOCK is atomic:
     * two concurrent processes cannot both acquire the same lock.
     * The lock is automatically released if the PHP process crashes.
     *
     * @param string $key Lock name (max 64 chars).
     * @param int    $ttl Unused — advisory locks are session-scoped. Kept for API compat.
     */
    private function acquireLock(string $key, int $ttl = 0): bool
    {
        return \BCC\Core\DB\AdvisoryLock::acquire($key, 0);
    }

    private function releaseLock(string $key): void
    {
        \BCC\Core\DB\AdvisoryLock::release($key);
    }

}
