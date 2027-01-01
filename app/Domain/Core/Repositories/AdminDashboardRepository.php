<?php
/**
 * Admin Dashboard Repository
 *
 * Handles all data-loading queries for the admin dashboard.
 * Migrated from includes/admin/dashboard-controller.php.
 *
 * @package BCC\Trust\Core\Repositories
 * @version 2.1.0
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Security\DeviceFingerprinter;
use BCC\Trust\Core\Support\FraudClassification;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

class AdminDashboardRepository
{
    use GuardsReadFailures;

    private const CACHE_GROUP = 'bcc_trust_admin';
    private const CACHE_TTL   = 300; // 5 minutes

    /**
     * The `details` column of both activity lists, in one place.
     *
     * It is the stored `meta` as it is: AuditMeta masked and shortened it when
     * it was written, and it is at most 4 KB a row. One action is left out: a
     * member's vote choice in a dispute stays in the ballot.
     */
    private const ACTIVITY_DETAILS_SQL = "CASE WHEN a.action = 'dispute_vote_cast' THEN NULL ELSE a.meta END AS details";

    /**
     * Persistent fallback for the overview aggregate snapshot (F4(c)).
     *
     * The object cache (CACHE_GROUP) is per-request without a persistent
     * backend (Redis), so on shared hosting `getOverviewData()` would
     * recompute ~10 COUNT/aggregate scans over million-row tables on EVERY
     * admin load. This option survives across requests and is refreshed at
     * most once per OVERVIEW_SNAPSHOT_TTL window, so the expensive scans run
     * occasionally instead of per-request. Stored with autoload=no.
     */
    private const OVERVIEW_SNAPSHOT_OPTION = 'bcc_trust_admin_overview_snapshot';
    private const OVERVIEW_SNAPSHOT_TTL    = 300; // 5 minutes
    private const OVERVIEW_REFRESH_LOCK    = 'overview_refresh_lock';

    /**
     * ⚠⚠ Set when any aggregate read in the CURRENT computation failed.
     *
     * ── WHY THIS EXISTS ─────────────────────────────────────────────────
     * Every aggregate here is `(int) $wpdb->get_var(...)`, and `get_var()`
     * returns null both for "no rows" and for "the query did not run".
     * `(int) null` is 0, so a failed read became the number 0 — and the
     * Overview tab paints a 0 for New High-Fraud and Suspensions GREEN.
     * A database the dashboard could not read was therefore displayed as
     * an all-clear, which is the one thing an operator must never be told
     * by mistake.
     *
     * It was then CACHED. `getOverviewData()` wrote the zeroed result into
     * the object cache AND into the OVERVIEW_SNAPSHOT_OPTION row with a
     * fresh `computed_at`, so the fabricated all-clear outlived the fault
     * and was served for the whole TTL window AFTER the database recovered.
     *
     * ⚠ The flag has to be accumulated per read, not checked once at the
     * end: `wpdb::query()` resets `last_error` at the start of every query,
     * so a failure in the third read is erased by the fourth read's
     * success. Checking after the batch would report a clean run.
     *
     * @var bool
     */
    private bool $readFailed = false;

    /**
     * Record whether the read that just ran failed. Call IMMEDIATELY after
     * each `$wpdb` read in a computation whose result may be cached.
     *
     * Deliberately fail-SAFE rather than throwing: this repository backs
     * ten admin tabs, and a throw here would turn a degraded panel into a
     * white screen. The verdict travels in the returned array instead, and
     * the caller decides whether to cache it and what to render.
     *
     * (The Onchain repositories express the same idea through the
     * GuardsReadFailures trait, whose own docblock names exactly this
     * failure class. It is not imported here: that trait lives in the
     * Onchain namespace with no Core consumer today, it decides per read
     * rather than accumulating across a batch, and Core already has its
     * own established `$wpdb->last_error` idiom in six repositories.
     * Promoting the trait to a home both domains can share is worth doing
     * and is deliberately NOT bundled into a dashboard fix.)
     */
    private function noteReadFailure(string $method): void
    {
        global $wpdb;

        if ($wpdb->last_error === '' || $wpdb->last_error === null) {
            return;
        }

        $this->readFailed = true;

        \BCC\Core\Log\Logger::error('[bcc-trust] admin dashboard read failed', [
            'method' => $method,
            'error'  => $wpdb->last_error,
        ]);
    }

    /**
     * Escape a string for use in a LIKE clause.
     *
     * Centralises `$wpdb->esc_like()` so admin templates do not need
     * `global $wpdb` for search-term escaping.
     *
     * @param string $value Raw search term.
     * @return string Escaped string safe for LIKE (still needs %s placeholder).
     */
    public static function escLike(string $value): string
    {
        global $wpdb;
        return $wpdb->esc_like($value);
    }

    /**
     * Batch-resolve PeepSo Page IDs to linked CPT Post IDs.
     *
     * @param int[] $pageIds Array of PeepSo page IDs.
     * @return array<int, array{cpt_id: int, cpt_type: string}> Map of peepso_page_id => [ 'cpt_id' => int, 'cpt_type' => string ].
     */
    public function getCptMap(array $pageIds): array
    {
        if (empty($pageIds)) {
            return [];
        }

        global $wpdb;

        $pageIds      = array_map('intval', $pageIds);
        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.meta_value AS peepso_page_id, p.ID AS cpt_id, p.post_type AS cpt_type
                 FROM {$wpdb->postmeta} pm
                 JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                 WHERE pm.meta_key = '_peepso_page_id'
                   AND pm.meta_value IN ({$placeholders})
                   AND p.post_type IN ('validators','builder','nft_project')
                   AND p.post_status != 'trash'",
                ...$pageIds
            )
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->peepso_page_id] = [
                'cpt_id'   => (int) $row->cpt_id,
                'cpt_type' => $row->cpt_type,
            ];
        }

        return $map;
    }

    /**
     * Get overview statistics for the dashboard.
     *
     * Three-tier read so the ~10 COUNT/aggregate scans never land on the
     * request path under steady state (F4(c) / F6):
     *   L1  object cache (fast; persistent only with Redis)
     *   L2  persistent option snapshot (survives without Redis; at most one
     *       recompute per OVERVIEW_SNAPSHOT_TTL window, shared across requests)
     *   L3  cold compute, single-flight — concurrent callers that can't take
     *       the lock serve the stale snapshot instead of stampeding.
     *
     * @return array<string, mixed> Dashboard overview data.
     */
    public function getOverviewData(): array
    {
        // L1 — object cache.
        $cached = wp_cache_get('overview_stats', self::CACHE_GROUP);
        if (is_array($cached)) {
            return $cached;
        }

        // L2 — persistent snapshot, if still fresh.
        $snapshot = get_option(self::OVERVIEW_SNAPSHOT_OPTION);
        $snapshotData = (is_array($snapshot) && isset($snapshot['data']) && is_array($snapshot['data']))
            ? $snapshot['data']
            : null;
        $snapshotAge = (is_array($snapshot) && isset($snapshot['computed_at']))
            ? (time() - (int) $snapshot['computed_at'])
            : PHP_INT_MAX;

        if ($snapshotData !== null && $snapshotAge < self::OVERVIEW_SNAPSHOT_TTL) {
            wp_cache_set('overview_stats', $snapshotData, self::CACHE_GROUP, self::CACHE_TTL);
            return $snapshotData;
        }

        // L3 — stale or missing. Single-flight: if another request already
        // holds the refresh lock and we have a stale snapshot, serve it
        // rather than pile a second full scan onto the DB. (The lock is a
        // no-op without a persistent cache, but on shared hosting concurrent
        // admin loads are effectively nil, so the snapshot still bounds the
        // recompute rate to once per TTL window.)
        if (
            $snapshotData !== null
            && wp_cache_add(self::OVERVIEW_REFRESH_LOCK, 1, self::CACHE_GROUP, 60) === false
        ) {
            return $snapshotData;
        }

        $data = $this->computeOverviewData();

        // ⚠⚠ A FAILED COMPUTATION IS NEVER CACHED OR SNAPSHOTTED.
        //
        // This is the half that made the bug outlive the fault. The old code
        // cached and snapshotted unconditionally, so a run in which every
        // aggregate had collapsed to a fabricated 0 was written to
        // wp_options with a fresh `computed_at` — and then served for the
        // whole TTL window, including after the database had recovered.
        // Measured: four tables renamed away, one page load, and the
        // dashboard kept reporting 0 of 3 tracked users for five minutes
        // after the tables came back.
        if (($data['ok'] ?? true) !== true) {
            // Prefer a stale-but-real snapshot over fabricated zeros, and say
            // which it is. A number an operator can date is worth more than a
            // number that is simply wrong.
            if ($snapshotData !== null) {
                $snapshotData['ok']        = true;
                $snapshotData['stale']     = true;
                $snapshotData['stale_age'] = $snapshotAge;

                return $snapshotData;
            }

            // Nothing real to fall back on. Hand the failure to the caller
            // rather than a clean-looking zero, and leave both caches alone
            // so the next request re-attempts instead of inheriting this.
            return $data;
        }

        wp_cache_set('overview_stats', $data, self::CACHE_GROUP, self::CACHE_TTL);
        update_option(
            self::OVERVIEW_SNAPSHOT_OPTION,
            ['data' => $data, 'computed_at' => time()],
            false
        );

        return $data;
    }

    /**
     * Compute the overview aggregates from source tables. Expensive at
     * scale (~10 COUNT/aggregate scans) — callers reach this only via the
     * L3 path in getOverviewData(); never call it directly on a hot path.
     *
     * @return array<string, mixed> Dashboard overview data.
     */
    private function computeOverviewData(): array
    {
        global $wpdb;

        $votesTable        = TableRegistry::votes();
        $attestationsTable = TableRegistry::trustAttestations();
        $userInfoTable     = TableRegistry::userInfo();
        $fingerprintTable  = TableRegistry::fingerprints();
        $fraudTable        = TableRegistry::fraudAnalysis();
        $readModelTable    = TableRegistry::pageReadModel();

        // READ MODEL ONLY — DO NOT BYPASS.
        // Page counts + tier counts come from bcc_page_read_model, the single
        // source of truth for frontend/API/admin page reads.
        // total_endorsements is attestation-backed (active kind=vouch rows)
        // since the legacy endorsements-table retirement.
        // ⚠ Reset per computation: the flag describes THIS batch of reads.
        $this->readFailed = false;

        $totalVotes        = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$votesTable} WHERE status = %d", 1));
        $this->noteReadFailure('computeOverviewData.total_votes');
        $totalEndorsements = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$attestationsTable} WHERE kind = 'vouch' AND revoked_at IS NULL");
        $this->noteReadFailure('computeOverviewData.total_endorsements');
        $totalPages        = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$readModelTable}");
        $this->noteReadFailure('computeOverviewData.total_pages');
        $totalUsers        = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$userInfoTable}");
        $this->noteReadFailure('computeOverviewData.total_users');

        // Risk distribution from canonical user_info table — 5-tier scheme
        // aligned with FraudClassification (Critical/High/Medium/Low/Minimal).
        $fraudCritical  = BCC_TRUST_FRAUD_CRITICAL;
        $fraudHigh      = BCC_TRUST_FRAUD_HIGH;
        $fraudMedium    = BCC_TRUST_FRAUD_MEDIUM;
        $fraudLow       = BCC_TRUST_FRAUD_LOW;

        $riskDist = $wpdb->get_row($wpdb->prepare(
            "SELECT
                COUNT(CASE WHEN fraud_score >= %d THEN 1 END) AS critical_risk,
                COUNT(CASE WHEN fraud_score >= %d AND fraud_score < %d THEN 1 END) AS high_risk,
                COUNT(CASE WHEN fraud_score >= %d AND fraud_score < %d THEN 1 END) AS medium_risk,
                COUNT(CASE WHEN fraud_score >= %d AND fraud_score < %d THEN 1 END) AS low_risk,
                COUNT(CASE WHEN fraud_score < %d THEN 1 END) AS minimal_risk
             FROM {$userInfoTable}
             WHERE fraud_score > 0",
            $fraudCritical,
            $fraudHigh, $fraudCritical,
            $fraudMedium, $fraudHigh,
            $fraudLow, $fraudMedium,
            $fraudLow
        ));

        $this->noteReadFailure('computeOverviewData.risk_distribution');

        // ⚠ `?? 0` is the same collapse as `(int) null`: a failed get_row
        // leaves $riskDist null and every bucket reads 0, which renders as
        // "no users at risk". noteReadFailure() above is what tells the
        // caller those zeros are not an answer.
        $criticalRiskUsers = (int) ($riskDist->critical_risk ?? 0);
        $highRiskUsers     = (int) ($riskDist->high_risk ?? 0);
        $mediumRiskUsers   = (int) ($riskDist->medium_risk ?? 0);
        $lowRiskUsers      = (int) ($riskDist->low_risk ?? 0);
        $minimalRiskUsers  = (int) ($riskDist->minimal_risk ?? 0);

        // Get device stats
        $uniqueDevices = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT fingerprint) FROM {$fingerprintTable}"
        );
        $this->noteReadFailure('computeOverviewData.total_devices');

        $automationHigh   = BCC_TRUST_AUTOMATION_HIGH;
        $automationMedium = BCC_TRUST_AUTOMATION_MEDIUM;

        $highAutomationDevices = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$fingerprintTable} WHERE automation_score >= %d",
            $automationHigh
        ));

        $this->noteReadFailure('computeOverviewData.high_automation_devices');

        $suspiciousDevices = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$fingerprintTable}
             WHERE automation_score >= %d AND automation_score < %d",
            $automationMedium,
            $automationHigh
        ));

        $this->noteReadFailure('computeOverviewData.suspicious_devices');

        // Get fraud analysis stats
        $totalFraudAnalyses  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$fraudTable}");
        $this->noteReadFailure('computeOverviewData.total_fraud_analyses');
        $recentFraudAnalyses = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$fraudTable}
                 WHERE analyzed_at > DATE_SUB(NOW(), INTERVAL %d HOUR)",
                24
            )
        );
        $this->noteReadFailure('computeOverviewData.recent_fraud_analyses');

        // READ MODEL ONLY — DO NOT BYPASS.
        // Tier distribution reads from the pre-computed reputation_tier column
        // in bcc_page_read_model. Classification logic lives in the sync pipeline
        // so the admin dashboard cannot drift from the canonical rule.
        // ⚠ `?: []` is the exact idiom the GuardsReadFailures docblock was
        // written about: get_results() returns null on a SQL error, and the
        // empty array it becomes is indistinguishable from "no pages".
        $tierRows = $wpdb->get_results(
            "SELECT reputation_tier, COUNT(*) AS cnt FROM {$readModelTable} GROUP BY reputation_tier"
        ) ?: [];
        $this->noteReadFailure('computeOverviewData.tier_distribution');
        $tierCounts = ['elite' => 0, 'trusted' => 0, 'neutral' => 0, 'caution' => 0, 'risky' => 0];
        foreach ($tierRows as $r) {
            if (isset($tierCounts[$r->reputation_tier])) {
                $tierCounts[$r->reputation_tier] = (int) $r->cnt;
            }
        }
        $elitePages   = $tierCounts['elite'];
        $trustedPages = $tierCounts['trusted'];
        $neutralPages = $tierCounts['neutral'];
        $cautionPages = $tierCounts['caution'];
        $riskyPages   = $tierCounts['risky'];

        $data = [
            // ⚠⚠ THE VERDICT, AND THE WHOLE POINT OF THE FLAG.
            //
            // false means at least one aggregate below is a fabricated zero
            // rather than a measurement. Two callers depend on it:
            // getOverviewData() must not cache or snapshot a false result,
            // and the Overview tab must not paint it green.
            'ok' => !$this->readFailed,
            'counts' => [
                'total_votes'           => $totalVotes,
                'total_endorsements'    => $totalEndorsements,
                'total_pages'           => $totalPages,
                'total_users'           => $totalUsers,
                'total_devices'         => $uniqueDevices,
                'total_fraud_analyses'  => $totalFraudAnalyses,
                'recent_fraud_analyses' => $recentFraudAnalyses,
            ],
            'risk_distribution' => [
                'critical_risk' => $criticalRiskUsers,
                'high_risk'     => $highRiskUsers,
                'medium_risk'   => $mediumRiskUsers,
                'low_risk'      => $lowRiskUsers,
                'minimal_risk'  => $minimalRiskUsers,
            ],
            'device_risk' => [
                'high_automation' => $highAutomationDevices,
                'suspicious'      => $suspiciousDevices,
                'normal'          => $uniqueDevices - ($highAutomationDevices + $suspiciousDevices),
            ],
            'tier_distribution' => [
                'elite'   => $elitePages,
                'trusted' => $trustedPages,
                'neutral' => $neutralPages,
                'caution' => $cautionPages,
                'risky'   => $riskyPages,
            ],
            'thresholds' => [
                'fraud_high'        => $fraudHigh,
                'fraud_medium'      => $fraudMedium,
                'fraud_low'         => $fraudLow,
                'automation_high'   => $automationHigh,
                'automation_medium' => $automationMedium,
                // Reference-only display of the canonical thresholds used by
                // the read-model sync pipeline. Counts above come from
                // bcc_page_read_model.reputation_tier (not from thresholds).
                'tier_elite'        => BCC_TRUST_TIER_ELITE,
                'tier_trusted'      => BCC_TRUST_TIER_TRUSTED,
                'tier_neutral'      => BCC_TRUST_TIER_NEUTRAL,
                'tier_caution'      => BCC_TRUST_TIER_CAUTION,
            ],
        ];

        return $data;
    }

    /**
     * Get top pages data sorted by trust score.
     *
     * @return array<string, mixed> Pages data with CPT map.
     */
    public function getPagesData(): array
    {
        global $wpdb;

        $rmTable = TableRegistry::pageReadModel();
        $limit   = BCC_TRUST_ADMIN_PAGES_LIMIT;

        // Use the denormalized read model — vote_count is pre-computed,
        // eliminating the correlated COUNT subquery on bcc_trust_votes.
        $this->readFailed = false;

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT rm.page_id, rm.owner_id AS page_owner_id,
                    rm.trust_score AS total_score, rm.reputation_tier,
                    rm.confidence_score, rm.positive_score, rm.negative_score,
                    rm.vote_count, rm.unique_voters, rm.endorsement_count,
                    rm.onchain_bonus,
                    p.post_title,
                    p.post_author
             FROM {$rmTable} rm
             LEFT JOIN {$wpdb->posts} p ON rm.page_id = p.ID
             ORDER BY rm.trust_score DESC
             LIMIT %d",
            $limit
        ));

        $this->noteReadFailure('getPagesData.pages');

        $pageIds = array_map(function ($p) { return (int) $p->page_id; }, $pages);
        $cptMap  = $this->getCptMap($pageIds);

        return [
            // false => the top-pages read did not run; an empty table is not "no tracked pages".
            'ok'      => !$this->readFailed,
            'pages'   => $pages,
            'cpt_map' => $cptMap,
            'total'   => count($pages),
            'limit'   => $limit,
        ];
    }

    /**
     * Get all PeepSo pages with optional trust score data.
     *
     * @return array<string, mixed> All pages data with CPT map.
     */
    public function getAllPagesData(): array
    {
        global $wpdb;

        $scoresTable = TableRegistry::scores();

        $limit = BCC_TRUST_ADMIN_ALL_PAGES_LIMIT;

        $this->readFailed = false;

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_author, p.post_title, p.post_name, p.post_status, p.post_type, p.post_date, s.total_score, s.reputation_tier, s.vote_count, s.confidence_score
             FROM {$wpdb->posts} p
             LEFT JOIN {$scoresTable} s ON p.ID = s.page_id AND s.category_id = 0
             WHERE p.post_type = 'peepso-page'
             ORDER BY p.ID DESC
             LIMIT %d",
            $limit
        ));

        $this->noteReadFailure('getAllPagesData.pages');

        $pageIds = array_map(function ($p) { return (int) $p->ID; }, $pages);
        $cptMap  = $this->getCptMap($pageIds);

        return [
            // false => the all-pages read did not run; an empty table is not "no pages".
            'ok'      => !$this->readFailed,
            'pages'   => $pages,
            'cpt_map' => $cptMap,
            'total'   => count($pages),
            'limit'   => $limit,
        ];
    }

    /**
     * Get users data sorted by fraud score descending.
     *
     * @return array<string, mixed> Users data with risk labels.
     */
    public function getUsersData(): array
    {
        global $wpdb;

        $userInfoTable = TableRegistry::userInfo();
        // Architecture A: tier/score from the member self-page; vote_weight is
        // vestigial (admin display only) so emit the default literal.
        $scoreTable = TableRegistry::scores();
        $idBase     = \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE;

        $limit = BCC_TRUST_ADMIN_USERS_LIMIT;

        $this->readFailed = false;

        $users = $wpdb->get_results($wpdb->prepare(
            "SELECT ui.id, ui.user_id, ui.user_login, ui.user_email, ui.display_name, ui.registered, ui.usr_last_activity, ui.usr_views, ui.usr_likes, ui.usr_role, ui.fraud_score, ui.peak_fraud_score, ui.trust_rank, ui.risk_level, ui.is_suspended, ui.is_verified, ui.votes_cast, ui.endorsements_given, ui.automation_score, ui.behavior_score, ui.device_fraud_probability, ui.signals_updated_at, ui.pages_owned, ui.groups_owned, ui.posts_created, ui.comments_made, ui.last_login, ui.last_ip_address, ui.device_fingerprint, ui.fraud_triggers, ui.page_ids_owned, ui.created_at, ui.updated_at,
                    r.total_score AS reputation_score,
                    r.reputation_tier as user_tier,
                    1.00 AS vote_weight,
                    u.display_name,
                    u.user_email,
                    u.user_registered
             FROM {$userInfoTable} ui
             LEFT JOIN {$scoreTable} r ON r.page_id = ({$idBase} + ui.user_id) AND r.category_id = 0
             LEFT JOIN {$wpdb->users} u ON ui.user_id = u.ID
             ORDER BY ui.fraud_score DESC
             LIMIT %d",
            $limit
        ));

        // Derive risk labels from FraudClassification (canonical source of truth).
        // These are presentation fields — do not branch on them.
        foreach ($users as &$user) {
            $score = (int) $user->fraud_score;
            $user->risk_label = FraudClassification::label($score);
            $user->risk_color = FraudClassification::color($score);
        }

        $this->noteReadFailure('getUsersData.users');

        return [
            // false => the user-trust read did not run; an empty table is not
            // a statement that no user is tracked.
            'ok'    => !$this->readFailed,
            'users' => $users,
            'total' => count($users),
            'limit' => $limit,
        ];
    }

    /**
     * Get recent activity/audit log entries.
     *
     * `details` is ACTIVITY_DETAILS_SQL.
     *
     * @return array<string, mixed> Activity data.
     */
    public function getActivityData(): array
    {
        global $wpdb;

        $auditTable = TableRegistry::activity();

        $limit = BCC_TRUST_ADMIN_ACTIVITY_LIMIT;

        $this->readFailed = false;

        $activity = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.user_id, a.action, a.target_type, a.target_id, a.ip_address, a.created_at, " . self::ACTIVITY_DETAILS_SQL . ", u.display_name as user_name
             FROM {$auditTable} a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             ORDER BY a.created_at DESC
             LIMIT %d",
            $limit
        ));

        $this->noteReadFailure('getActivityData.activity');

        return [
            // false => the activity read did not run; an empty log is not a
            // statement that nothing has happened.
            'ok'       => !$this->readFailed,
            'activity' => $activity,
            'total'    => count($activity),
            'limit'    => $limit,
        ];
    }

    /**
     * Get high-risk fraud users from the canonical user_info table.
     *
     * Joins wp_users for display_name/user_email and aggregates
     * fraud_analysis counts inline (recent_analyses, total_analyses).
     *
     * @return array<string, mixed> Fraud data with decoded signals.
     */
    public function getFraudData(): array
    {
        global $wpdb;

        $userInfoTable = TableRegistry::userInfo();
        $fraudTable    = TableRegistry::fraudAnalysis();

        $fraudHigh     = BCC_TRUST_FRAUD_HIGH;
        $fraudCritical = BCC_TRUST_FRAUD_CRITICAL;
        $limit         = BCC_TRUST_ADMIN_FRAUD_LIMIT;

        $this->readFailed = false;

        // ⚠⚠ A FAILED get_results IS AN EMPTY ARRAY, NOT NULL.
        //
        // `wpdb::get_results()` returns `last_result`, and `flush()` resets
        // that to `array()` at the start of every query — so a query that
        // never ran is indistinguishable from one that matched nothing.
        // `last_error` is the only thing that separates them, which is why
        // the guard below is not optional. (Checked against this build's
        // wp-includes/class-wpdb.php rather than assumed: it was worth
        // confirming, because `count(null)` would have been a FATAL and
        // that is a different, louder bug than the silent one this is.)
        //
        // The silent version is what the Fraud tab shipped: with the read
        // failing it rendered an EMPTY high-risk table and no warning.
        $users = $wpdb->get_results($wpdb->prepare(
            "SELECT ui.user_id, ui.fraud_score, ui.risk_level,
                    ui.automation_score, ui.behavior_score,
                    COALESCE(fa.recent_count, 0) AS recent_analyses,
                    COALESCE(fa.total_count, 0)  AS total_analyses,
                    ui.fraud_triggers,
                    ui.risk_label, ui.risk_color,
                    u.display_name, u.user_email,
                    ui.is_suspended, ui.is_verified,
                    ui.updated_at
             FROM {$userInfoTable} ui
             LEFT JOIN {$wpdb->users} u ON ui.user_id = u.ID
             LEFT JOIN (
                 SELECT user_id,
                        COUNT(*) AS total_count,
                        SUM(CASE WHEN analyzed_at > DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS recent_count
                 FROM {$fraudTable}
                 GROUP BY user_id
             ) fa ON ui.user_id = fa.user_id
             WHERE ui.fraud_score >= %d
             ORDER BY ui.fraud_score DESC
             LIMIT %d",
            $fraudHigh,
            $limit
        ));

        $this->noteReadFailure('getFraudData.fraud_users');

        $criticalCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$userInfoTable} WHERE fraud_score >= %d",
            $fraudCritical
        ));
        $this->noteReadFailure('getFraudData.critical_count');

        // Decode fraud signals from pre-stored JSON.
        foreach ($users as $u) {
            $u->signals = self::storedSignals((string) ($u->fraud_triggers ?? ''));
        }

        return [
            // false => at least one read above did not run, so an empty
            // `fraud_users` is not a statement that nobody is high-risk.
            'ok'                   => !$this->readFailed,
            'fraud_users'          => $users,
            'critical_count'       => $criticalCount,
            'high_risk_threshold'  => $fraudHigh,
            'critical_threshold'   => $fraudCritical,
            'total'                => count($users),
            'limit'                => $limit,
        ];
    }

    /**
     * The stored `fraud_triggers` as rows for the Fraud tab. The column holds
     * a plain list of names, named entries (a suspension adds its reason and
     * time), or both in one. Points are null when none are stored.
     *
     * @return list<array{type: string, description: string, points: int|null}>
     */
    private static function storedSignals(string $json): array
    {
        $stored  = json_decode($json, true);
        $signals = [];

        foreach (is_array($stored) ? $stored : [] as $name => $value) {
            // A full entry carries its own type, description and points.
            $entry = is_array($value) ? $value : (is_string($name) ? ['description' => $value] : ['type' => $value]);
            $entry = array_filter($entry, 'is_scalar');
            $type  = (string) ($entry['type'] ?? (is_string($name) ? $name : ''));
            if ($type !== '') {
                $signals[] = [
                    'type'        => $type,
                    'description' => (string) ($entry['description'] ?? ''),
                    'points'      => isset($entry['points']) ? (int) $entry['points'] : null,
                ];
            }
        }

        return $signals;
    }

    /**
     * Get device fingerprint data with automation labels.
     *
     * @return array<string, mixed> Devices data with automation labels.
     */
    public function getDevicesData(): array
    {
        global $wpdb;

        $fingerprintTable = TableRegistry::fingerprints();
        $userInfoTable    = TableRegistry::userInfo();

        $limit = BCC_TRUST_ADMIN_DEVICES_LIMIT;

        $automationHigh   = BCC_TRUST_AUTOMATION_HIGH;
        $automationMedium = BCC_TRUST_AUTOMATION_MEDIUM;

        $this->readFailed = false;

        $devices = $wpdb->get_results($wpdb->prepare(
            "SELECT f.id, f.user_id, f.fingerprint, f.automation_score, f.automation_signals, f.screen_resolution, f.first_seen, f.last_seen, f.ip_address, f.user_agent, f.risk_level AS fingerprint_risk_level,
                    u.display_name,
                    ui.fraud_score,
                    ui.risk_level,
                    COALESCE(fc.user_count, 1) as user_count
             FROM {$fingerprintTable} f
             LEFT JOIN {$wpdb->users} u ON f.user_id = u.ID
             LEFT JOIN {$userInfoTable} ui ON f.user_id = ui.user_id
             LEFT JOIN (
                 SELECT fingerprint, COUNT(*) as user_count
                 FROM {$fingerprintTable}
                 GROUP BY fingerprint
             ) fc ON f.fingerprint = fc.fingerprint
             ORDER BY f.last_seen DESC
             LIMIT %d",
            $limit
        ));

        // Add automation labels
        $this->noteReadFailure('getDevicesData.devices');

        foreach ($devices as &$device) {
            if ($device->automation_score >= $automationHigh) {
                $device->automation_label = 'High';
                $device->automation_color = '#dc3545';
            } elseif ($device->automation_score >= $automationMedium) {
                $device->automation_label = 'Medium';
                $device->automation_color = '#fd7e14';
            } elseif ($device->automation_score > 0) {
                $device->automation_label = 'Low';
                $device->automation_color = '#ffc107';
            } else {
                $device->automation_label = 'None';
                $device->automation_color = '#28a745';
            }
        }

        return [
            // false => the device read did not run, so an empty list is not
            // a statement that no device has been seen. The tab used to say
            // "No device records found" either way.
            'ok'         => !$this->readFailed,
            'devices'    => $devices,
            'total'      => count($devices),
            'limit'      => $limit,
            'thresholds' => [
                'high'   => $automationHigh,
                'medium' => $automationMedium,
            ],
        ];
    }

    /**
     * Get vote ring data from cached cron results.
     *
     * Ring detection is expensive (graph analysis). Results are computed
     * hourly by bcc_trust_run_ring_detection_cron() and stored as a transient.
     * Admin pages always read the cached snapshot.
     *
     * @return array<string, mixed> Rings data with thresholds.
     */
    public function getRingsData(): array
    {
        $ringMinSize   = BCC_TRUST_RING_MIN_SIZE;
        $ringMinMutual = BCC_TRUST_RING_MIN_MUTUAL;

        // ⚠⚠ A DIFFERENT FAILURE CLASS FROM THE OTHER TABS.
        //
        // Nothing here reads the database. Rings are computed hourly by
        // bcc_trust_run_ring_detection_cron() and this only reads that
        // snapshot — so an absent snapshot means "detection has not run",
        // which is NOT the same fact as "no rings exist". The tab rendered
        // both as "✓ No vote rings detected", complete with a tick, which
        // is the most confident of the three wrong answers on this
        // dashboard.
        //
        // `available` is deliberately not called `ok`: this is not an error
        // and must not be dressed as one. On a fresh install, or within the
        // first hour, "no snapshot yet" is the correct and expected state.
        $cached    = wp_cache_get('ring_results', self::CACHE_GROUP);
        $available = is_array($cached);
        $rings     = $available ? $cached : [];

        return [
            'available'  => $available,
            'rings'      => $rings,
            'thresholds' => [
                'min_size'   => $ringMinSize,
                'min_mutual' => $ringMinMutual,
            ],
        ];
    }

    /**
     * Get ML pattern detection data.
     *
     * @return array<string, mixed> Patterns data with type counts.
     */
    public function getMlData(): array
    {
        global $wpdb;

        $patternsTable = TableRegistry::patterns();

        $limit = BCC_TRUST_ADMIN_ML_LIMIT;

        $this->readFailed = false;

        $patterns = $wpdb->get_results($wpdb->prepare(
            "SELECT p.id, p.user_id, p.pattern_type, p.pattern_data, p.confidence, p.detected_at, p.expires_at, u.display_name
             FROM {$patternsTable} p
             LEFT JOIN {$wpdb->users} u ON p.user_id = u.ID
             ORDER BY p.detected_at DESC
             LIMIT %d",
            $limit
        ));

        $this->noteReadFailure('getMlData.patterns');

        $patternCounts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pattern_type, COUNT(*) as count
                 FROM {$patternsTable}
                 WHERE detected_at > DATE_SUB(NOW(), INTERVAL %d DAY)
                 GROUP BY pattern_type
                 ORDER BY count DESC",
                30
            )
        );

        $this->noteReadFailure('getMlData.pattern_counts');

        return [
            // false => "No patterns detected yet" would be a claim about a
            // table nobody managed to read.
            'ok'             => !$this->readFailed,
            'patterns'       => $patterns,
            'pattern_counts' => $patternCounts,
            'total'          => count($patterns),
            'limit'          => $limit,
        ];
    }

    /**
     * Get repair/diagnostic data for all trust engine tables.
     *
     * @return array<string, mixed> Table status, orphaned records, and cleanup config.
     */
    public function getRepairData(): array
    {
        global $wpdb;

        $tables      = TableRegistry::all();
        $tableStatus = [];

        foreach ($tables as $name => $table) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
            $count  = $exists ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}") : 0;

            $tableStatus[$name] = [
                'name'   => $table,
                'exists' => $exists,
                'count'  => $count,
            ];
        }

        // Get orphaned records
        $votesTable  = TableRegistry::votes();
        $scoresTable = TableRegistry::scores();

        $orphanedVotes = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$votesTable} v
                 LEFT JOIN {$scoresTable} s ON v.page_id = s.page_id
                 WHERE s.page_id IS NULL AND %d",
                1
            )
        );

        return [
            'repair_tools'   => true,
            'tables'         => $tableStatus,
            'orphaned_votes' => $orphanedVotes,
            'cleanup_days'   => [
                'fingerprints'   => BCC_TRUST_CLEANUP_FINGERPRINTS,
                'patterns'       => BCC_TRUST_CLEANUP_PATTERNS,
                'fraud_analysis' => BCC_TRUST_CLEANUP_FRAUD_ANALYSIS,
                'activity'       => BCC_TRUST_CLEANUP_ACTIVITY,
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Moderation — Single User Detail (moderation-user.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get user info row from bcc_trust_user_info.
     *
     * @param int $userId
     * @return object|null
     */
    public function getUserInfo(int $userId): ?object
    {
        global $wpdb;
        $table = TableRegistry::userInfo();

        return $wpdb->get_row($wpdb->prepare(
            "SELECT user_id, fraud_score, risk_level, trust_rank, automation_score,
                    behavior_score, votes_cast, endorsements_given, pages_owned,
                    groups_owned, posts_created, is_suspended, is_verified,
                    usr_last_activity, updated_at
             FROM {$table}
             WHERE user_id = %d",
            $userId
        ));
    }

    /**
     * Get suspension history for a user.
     *
     * @param int $userId
     * @return array<string, mixed>
     */
    public function getSuspensionHistory(int $userId, int $limit = 50, int $offset = 0): array
    {
        global $wpdb;
        $table = TableRegistry::suspensions();

        $limit  = max(1, min($limit, 500));
        $offset = max(0, $offset);

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, suspended_by, reason, notes,
                    fraud_score_at_time, suspended_at, unsuspended_at, unsuspended_by
             FROM {$table}
             WHERE user_id = %d
             ORDER BY suspended_at DESC
             LIMIT %d OFFSET %d",
            $userId,
            $limit,
            $offset
        )) ?: [];
    }

    /**
     * Get fraud analysis history for a user.
     *
     * @param int $userId
     * @param int $limit
     * @return array<string, mixed>
     */
    public function getFraudHistory(int $userId, int $limit = 20): array
    {
        global $wpdb;
        $table = TableRegistry::fraudAnalysis();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, fraud_score, risk_level, confidence,
                    triggers, details, analyzed_at, expires_at
             FROM {$table}
             WHERE user_id = %d
             ORDER BY analyzed_at DESC
             LIMIT %d",
            $userId,
            $limit
        )) ?: [];
    }

    /**
     * Get pages owned by a user with trust scores.
     *
     * @param int $userId
     * @return array<string, mixed>
     */
    public function getUserPages(int $userId, int $limit = 50, int $offset = 0): array
    {
        global $wpdb;
        $scoresTable = TableRegistry::scores();

        $limit  = max(1, min($limit, 500));
        $offset = max(0, $offset);

        return $wpdb->get_results($wpdb->prepare(
            "SELECT s.page_id, s.page_owner_id, s.total_score, s.reputation_tier,
                    s.vote_count, s.endorsement_count, s.confidence_score,
                    p.post_title
             FROM {$scoresTable} s
             JOIN {$wpdb->posts} p ON s.page_id = p.ID
             WHERE s.page_owner_id = %d
             ORDER BY s.total_score DESC
             LIMIT %d OFFSET %d",
            $userId,
            $limit,
            $offset
        )) ?: [];
    }

    /**
     * Get recent votes cast by a user.
     *
     * @param int $userId
     * @param int $limit
     * @return array<string, mixed>
     */
    public function getRecentVotesByUser(int $userId, int $limit = 20): array
    {
        global $wpdb;
        $votesTable = TableRegistry::votes();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT v.id, v.page_id, v.voter_user_id, v.vote_type, v.weight,
                    v.created_at, p.post_title AS page_title
             FROM {$votesTable} v
             LEFT JOIN {$wpdb->posts} p ON v.page_id = p.ID
             WHERE v.voter_user_id = %d AND v.status = 1
             ORDER BY v.created_at DESC
             LIMIT %d",
            $userId,
            $limit
        )) ?: [];
    }

    /**
     * Get recent activity log entries for a user.
     *
     * @param int $userId
     * @param int $limit
     * @return array<string, mixed>
     */
    public function getRecentActivityByUser(int $userId, int $limit = 20): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, action, target_id, target_type, created_at
             FROM {$table}
             WHERE user_id = %d
             ORDER BY created_at DESC
             LIMIT %d",
            $userId,
            $limit
        )) ?: [];
    }

    /**
     * Get IP addresses used by a user from the activity log.
     *
     * @param int $userId
     * @return array<string, mixed>
     */
    public function getUserIps(int $userId): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT ip_address, COUNT(*) AS count, MAX(created_at) AS last_seen
             FROM {$table}
             WHERE user_id = %d AND ip_address IS NOT NULL
             GROUP BY ip_address
             ORDER BY last_seen DESC",
            $userId
        )) ?: [];
    }

    /**
     * Get device fingerprints for a user.
     *
     * @param int $userId
     * @return array<string, mixed>
     */
    public function getUserFingerprints(int $userId): array
    {
        global $wpdb;
        $table = TableRegistry::fingerprints();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, fingerprint, automation_score, risk_level,
                    ip_address, first_seen, last_seen
             FROM {$table}
             WHERE user_id = %d
             ORDER BY last_seen DESC",
            $userId
        )) ?: [];
    }

    /**
     * Get average trust score for all pages owned by a user.
     *
     * @param int $userId
     * @return float|null
     */
    public function getUserPagesAvgScore(int $userId): ?float
    {
        global $wpdb;
        $table = TableRegistry::scores();

        $avg = $wpdb->get_var($wpdb->prepare(
            "SELECT AVG(total_score) FROM {$table} WHERE page_owner_id = %d",
            $userId
        ));

        return $avg !== null ? (float) $avg : null;
    }

    // ─────────────────────────────────────────────────────────────
    // Moderation — IP Investigation (moderation-ip.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get activity log entries for an IP address.
     *
     * @param string $ipBin Binary IP address (from inet_pton).
     * @param int    $limit
     * @return array<string, mixed>
     */
    public function getActivitiesByIp(string $ipBin, int $limit = 200): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.user_id, a.action, a.target_id, a.target_type,
                    a.ip_address, a.created_at,
                    u.user_login, u.display_name
             FROM {$table} a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             WHERE a.ip_address = %s
             ORDER BY a.created_at DESC
             LIMIT %d",
            $ipBin,
            $limit
        )) ?: [];
    }

    /**
     * Get users associated with an IP address.
     *
     * @param string $ipBin Binary IP address.
     * @return array<string, mixed>
     */
    public function getUsersByIp(string $ipBin): array
    {
        global $wpdb;
        $activityTable = TableRegistry::activity();
        $userInfoTable = TableRegistry::userInfo();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.user_id, u.user_login, u.display_name,
                    ui.fraud_score, ui.risk_level, ui.is_suspended,
                    COUNT(*) AS activity_count, MAX(a.created_at) AS last_seen
             FROM {$activityTable} a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             LEFT JOIN {$userInfoTable} ui ON a.user_id = ui.user_id
             WHERE a.ip_address = %s AND a.user_id IS NOT NULL
             GROUP BY a.user_id
             ORDER BY last_seen DESC",
            $ipBin
        )) ?: [];
    }

    /**
     * Get device fingerprints associated with an IP address.
     *
     * The device table holds no address, only a hash, so the address is
     * hashed the same way before the search.
     *
     * @param string $ipBin Binary IP address.
     * @return array<string, mixed>
     */
    public function getFingerprintsByIp(string $ipBin): array
    {
        global $wpdb;
        $table = TableRegistry::fingerprints();

        $ipHash = DeviceFingerprinter::storedIpHash((string) inet_ntop($ipBin));
        if ($ipHash === null) {
            return [];
        }

        // The highest risk by its meaning, not by the alphabet.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT fingerprint, COUNT(*) AS device_count,
                    MAX(automation_score) AS max_automation,
                    ELT(MAX(FIELD(risk_level, 'low', 'medium', 'high', 'critical')), 'low', 'medium', 'high', 'critical') AS risk_level,
                    MAX(last_seen) AS last_seen
             FROM {$table}
             WHERE ip_address = %s
             GROUP BY fingerprint
             ORDER BY last_seen DESC",
            $ipHash
        )) ?: [];
    }

    /**
     * Get votes cast from an IP address.
     *
     * @param string $ipBin Binary IP address.
     * @param int    $limit
     * @return array<string, mixed>
     */
    public function getVotesByIp(string $ipBin, int $limit = 50): array
    {
        global $wpdb;
        $votesTable = TableRegistry::votes();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT v.id, v.page_id, v.voter_user_id, v.vote_type, v.weight,
                    v.ip_address, v.created_at,
                    p.post_title AS page_title,
                    u.display_name AS voter_name
             FROM {$votesTable} v
             LEFT JOIN {$wpdb->posts} p ON v.page_id = p.ID
             LEFT JOIN {$wpdb->users} u ON v.voter_user_id = u.ID
             WHERE v.ip_address = %s AND v.status = 1
             ORDER BY v.created_at DESC
             LIMIT %d",
            $ipBin,
            $limit
        )) ?: [];
    }

    // ─────────────────────────────────────────────────────────────
    // Moderation — User List (moderation-list.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Count moderation users matching filters.
     *
     * @param string  $whereClause  SQL WHERE clause (e.g. "1=1 AND fraud_score >= %d").
     * @param mixed[] $params       Parameters for prepare().
     * @return int
     */
    public function getModerationUserCount(string $whereClause, array $params): int
    {
        global $wpdb;
        $userInfoTable = TableRegistry::userInfo();

        $sql = "SELECT COUNT(*) FROM {$userInfoTable} WHERE {$whereClause}";

        return (int) ($params
            ? $wpdb->get_var($wpdb->prepare($sql, $params))
            : $wpdb->get_var($sql));
    }

    /**
     * Get paginated moderation user list.
     *
     * @param string  $whereClause  SQL WHERE clause.
     * @param mixed[] $params       Parameters for prepare().
     * @param int     $perPage
     * @param int     $offset
     * @return object[]
     */
    public function getModerationUsers(string $whereClause, array $params, int $perPage, int $offset): array
    {
        global $wpdb;
        $userInfoTable   = TableRegistry::userInfo();
        $suspensionsTable = TableRegistry::suspensions();

        $sql = $wpdb->prepare(
            "SELECT ui.user_id, ui.display_name, ui.user_login, ui.user_email,
                    ui.fraud_score, ui.risk_level, ui.is_suspended, ui.is_verified,
                    ui.usr_last_activity,
                    (SELECT COUNT(*) FROM {$suspensionsTable} s
                     WHERE s.user_id = ui.user_id AND s.unsuspended_at IS NULL) AS active_suspensions
             FROM {$userInfoTable} ui
             WHERE {$whereClause}
             ORDER BY ui.fraud_score DESC
             LIMIT %d OFFSET %d",
            array_merge($params, [$perPage, $offset])
        );

        return $wpdb->get_results($sql) ?: [];
    }

    // ─────────────────────────────────────────────────────────────
    // Moderation — Device Fingerprint (moderation-device.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get all records for a given device fingerprint.
     *
     * @param string $fingerprint
     * @return array<string, mixed>
     */
    public function getFingerprintRecords(string $fingerprint, int $limit = 500): array
    {
        global $wpdb;
        $fpTable       = TableRegistry::fingerprints();
        $userInfoTable = TableRegistry::userInfo();

        $limit = max(1, min($limit, 2000));

        return $wpdb->get_results($wpdb->prepare(
            "SELECT f.id, f.user_id, f.fingerprint, f.automation_score,
                    f.risk_level, f.ip_address, f.first_seen, f.last_seen,
                    u.display_name AS user_name,
                    ui.fraud_score, ui.risk_level AS user_risk_level
             FROM {$fpTable} f
             LEFT JOIN {$wpdb->users} u ON f.user_id = u.ID
             LEFT JOIN {$userInfoTable} ui ON f.user_id = ui.user_id
             WHERE f.fingerprint = %s
             ORDER BY f.last_seen DESC
             LIMIT %d",
            $fingerprint,
            $limit
        )) ?: [];
    }

    // ─────────────────────────────────────────────────────────────
    // Moderation — Page List (moderation-pages.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Whether the page_flags table exists.
     *
     * @return bool|null null = could not be read; never read it as "no flags"
     */
    public function pageFlagsTableExists(): ?bool
    {
        global $wpdb;
        $flagsTable = TableRegistry::pageFlags();

        try {
            return self::runReadVar((string) $wpdb->prepare('SHOW TABLES LIKE %s', $flagsTable), __FUNCTION__, true) === $flagsTable;
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }
    }

    /**
     * A page's stored kind: its first `_bcc_page_type`, as the site reads it,
     * '' without one. Not the read model's `page_type`, which stores a page
     * without a kind as a project page. As bytes: PHP compares the word exactly,
     * and the column would take `Validator` for `validator`.
     */
    private function pageKindSql(): string
    {
        global $wpdb;

        return "COALESCE((SELECT CAST(pt.meta_value AS BINARY) FROM {$wpdb->postmeta} pt
                           WHERE pt.post_id = p.ID AND pt.meta_key = '_bcc_page_type'
                           ORDER BY pt.meta_id ASC LIMIT 1), '')";
    }

    /**
     * How many pages of the moderation list have each stored kind.
     *
     * @return array<string, int>|null by the stored word, '' = none stored; null = the read failed
     */
    public function getPageKindCounts(): ?array
    {
        global $wpdb;

        try {
            $rows = self::runRead(
                "SELECT sub.page_kind, COUNT(*) AS n
                   FROM (SELECT {$this->pageKindSql()} AS page_kind
                           FROM {$wpdb->posts} p
                          WHERE p.post_type = 'peepso-page') AS sub
                  GROUP BY sub.page_kind",
                __FUNCTION__,
                true
            );
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }

        $counts = [];
        foreach ($rows as $row) {
            $row = get_object_vars($row);
            $counts[(string) $row['page_kind']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Get the page list count for moderation with filters.
     *
     * @param string  $whereClause  WHERE clause for the outer (subquery) filter.
     * @param mixed[] $params       Parameters for prepare().
     * @param bool    $flagsExist   Whether page_flags table exists.
     * @return int|null null = could not be read
     */
    public function getPageListCount(string $whereClause, array $params, bool $flagsExist): ?int
    {
        global $wpdb;

        $selectSql = $this->buildPageListSelectSql($flagsExist);
        $countSql  = "SELECT COUNT(*) FROM ({$selectSql}) AS sub WHERE {$whereClause}";

        try {
            return (int) self::runReadVar($params ? (string) $wpdb->prepare($countSql, $params) : $countSql, __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }
    }

    /**
     * Get the paginated page list for moderation. Pages that are equal in the
     * chosen column follow their id, so that none is repeated or left out from
     * one page of the list to the next.
     *
     * @param string $whereClause
     * @param mixed[] $params
     * @param string $sortColumn
     * @param string $order
     * @param int    $perPage
     * @param int    $offset
     * @param bool   $flagsExist
     * @return list<object>|null null = could not be read, never "no pages"
     */
    public function getPageListData(
        string $whereClause,
        array $params,
        string $sortColumn,
        string $order,
        int $perPage,
        int $offset,
        bool $flagsExist
    ): ?array {
        global $wpdb;

        $selectSql = $this->buildPageListSelectSql($flagsExist);
        $dataSql   = "SELECT sub.page_id, sub.owner_id, sub.trust_score, sub.reputation_tier,
                             sub.confidence_score, sub.vote_count, sub.unique_voters,
                             sub.endorsement_count, sub.is_verified, sub.has_wallet,
                             sub.github_username, sub.last_vote_at, sub.updated_at,
                             sub.post_title, sub.owner_name, sub.flag_count, sub.page_kind
                      FROM ({$selectSql}) AS sub
                      WHERE {$whereClause}
                      ORDER BY {$sortColumn} {$order}, page_id ASC
                      LIMIT %d OFFSET %d";

        try {
            return self::runRead((string) $wpdb->prepare($dataSql, array_merge($params, [$perPage, $offset])), __FUNCTION__, true);
        } catch (RepositoryReadFailure) {
            return null; // logged there
        }
    }

    /**
     * Build the inner SELECT for the page list query.
     *
     * @param bool $flagsExist
     * @return string
     */
    private function buildPageListSelectSql(bool $flagsExist): string
    {
        global $wpdb;

        $rmTable    = TableRegistry::pageReadModel();
        $flagsTable = TableRegistry::pageFlags();

        $flagsJoin = '';
        $flagsCol  = '0 AS flag_count';
        if ($flagsExist) {
            $flagsJoin = "LEFT JOIN (
                              SELECT page_id, COUNT(*) AS cnt
                              FROM {$flagsTable}
                              GROUP BY page_id
                          ) fc ON p.ID = fc.page_id";
            $flagsCol  = 'COALESCE(fc.cnt, 0) AS flag_count';
        }

        return "SELECT p.ID AS page_id,
                       COALESCE(rm.owner_id, p.post_author) AS owner_id,
                       COALESCE(rm.trust_score, 50.00) AS trust_score, /* 50 = BCC_TRUST_NEUTRAL_SCORE */
                       COALESCE(rm.reputation_tier, 'neutral') AS reputation_tier,
                       COALESCE(rm.confidence_score, 0) AS confidence_score,
                       COALESCE(rm.vote_count, 0) AS vote_count,
                       COALESCE(rm.unique_voters, 0) AS unique_voters,
                       COALESCE(rm.endorsement_count, 0) AS endorsement_count,
                       COALESCE(rm.is_verified, 0) AS is_verified,
                       COALESCE(rm.has_wallet, 0) AS has_wallet,
                       rm.github_username,
                       rm.last_vote_at,
                       COALESCE(rm.updated_at, p.post_modified) AS updated_at,
                       p.post_title,
                       u.display_name AS owner_name,
                       {$flagsCol},
                       {$this->pageKindSql()} AS page_kind
                FROM {$wpdb->posts} p
                LEFT JOIN {$rmTable} rm ON p.ID = rm.page_id
                LEFT JOIN {$wpdb->users} u ON COALESCE(rm.owner_id, p.post_author) = u.ID
                {$flagsJoin}
                WHERE p.post_type = 'peepso-page'";
    }

    // ─────────────────────────────────────────────────────────────
    // Dashboard — Overview Tab (tab-overview.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get today's activity summary counts for the overview tab.
     *
     * ⚠ `ok` is false when at least one of the five reads below did not run,
     * which is why the return type is no longer uniformly int. The Overview
     * tab must consult it before colouring any of these numbers: a 0 it
     * paints green is a claim that nothing happened today.
     *
     * @return array{ok: bool, today_fraud: int, today_suspensions: int,
     *               today_verifications: int, today_votes: int,
     *               today_admin_actions: int}
     */
    public function getTodaySummary(): array
    {
        global $wpdb;

        $this->readFailed = false;

        $todayStart        = date('Y-m-d 00:00:00');
        $userInfoTable     = TableRegistry::userInfo();
        $suspensionsTable  = TableRegistry::suspensions();
        $votesTable        = TableRegistry::votes();
        $activityTable     = TableRegistry::activity();

        $todayFraud = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$userInfoTable}
             WHERE fraud_score >= %d AND updated_at >= %s",
            BCC_TRUST_FRAUD_HIGH,
            $todayStart
        ));
        $this->noteReadFailure('getTodaySummary.today_fraud');

        $todaySuspensions = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$suspensionsTable}
             WHERE suspended_at >= %s AND unsuspended_at IS NULL",
            $todayStart
        ));
        $this->noteReadFailure('getTodaySummary.today_suspensions');

        // Email verifications are sourced from the audit log: the PeepSo
        // bridge (PeepSoIntegration::onEmailVerified) emits `email_verified`
        // via AuditLogger on every successful PeepSo activation.
        $todayVerifications = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$activityTable}
             WHERE action = %s AND created_at >= %s",
            'email_verified',
            $todayStart
        ));
        $this->noteReadFailure('getTodaySummary.today_verifications');

        $todayVotes = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$votesTable}
             WHERE created_at >= %s AND status = 1",
            $todayStart
        ));
        $this->noteReadFailure('getTodaySummary.today_votes');

        $todayAdminActions = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$activityTable}
             WHERE action LIKE %s AND created_at >= %s",
            'admin_%',
            $todayStart
        ));
        $this->noteReadFailure('getTodaySummary.today_admin_actions');

        return [
            // ⚠ Same verdict as getOverviewData(). These five are the numbers
            // the Overview tab colours, and "New High-Fraud: 0" is painted
            // GREEN — so a failed read here is the one that reads as an
            // all-clear. Nothing is cached in this method, so there is no
            // snapshot to protect; the flag exists purely so the view can
            // refuse to colour a number it did not get.
            'ok'                  => !$this->readFailed,
            'today_fraud'         => $todayFraud,
            'today_suspensions'   => $todaySuspensions,
            'today_verifications' => $todayVerifications,
            'today_votes'         => $todayVotes,
            'today_admin_actions' => $todayAdminActions,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Dashboard — Activity Tab (tab-activity.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get admin-only activity log entries.
     *
     * @param int $limit
     * @return list<object>
     */
    /**
     * ⚠ Returns a BARE list, so it cannot carry an `ok` verdict without
     * changing its contract. Its one caller (tab-activity.php) renders it
     * beside getActivityData(), whose verdict covers the same table — so the
     * tab already degrades honestly. The read is still guarded, so a failure
     * is LOGGED rather than silent; reshaping this signature is a separate,
     * reviewable change and is deliberately not bundled here.
     *
     * ⚠ The @return is not decoration: adding a docblock WITHOUT one makes
     * PHPStan level 8 demand the iterable value type, and it caught exactly
     * that here. A docblock can break a build it was only meant to explain.
     *
     * @return list<object>
     */
    public function getAdminOnlyActivity(int $limit): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.user_id, a.action, a.target_id, a.target_type,
                    a.ip_address, a.created_at, " . self::ACTIVITY_DETAILS_SQL . ",
                    u.display_name AS user_name
             FROM {$table} a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             WHERE a.action LIKE %s
             ORDER BY a.created_at DESC
             LIMIT %d",
            'admin_%',
            $limit
        ));
        $this->noteReadFailure('getAdminOnlyActivity.rows');

        return $rows ?: [];
    }

    /**
     * Wallet audit counters for BCC System → Wallets.
     *
     * @return array{total: int, unique_users: int, oldest_linked_at: ?string, newest_linked_at: ?string}
     */
    public function getWalletAuditCounts(): array
    {
        global $wpdb;
        $table = \BCC\Core\DB\DB::table('wallet_links');

        $row = $wpdb->get_row(
            "SELECT
                COUNT(*)                    AS total,
                COUNT(DISTINCT user_id)     AS unique_users,
                MIN(created_at)             AS oldest_linked_at,
                MAX(created_at)             AS newest_linked_at
             FROM {$table}"
        );

        return [
            'total'            => (int)    ($row->total ?? 0),
            'unique_users'     => (int)    ($row->unique_users ?? 0),
            'oldest_linked_at' => $row && isset($row->oldest_linked_at) ? (string) $row->oldest_linked_at : null,
            'newest_linked_at' => $row && isset($row->newest_linked_at) ? (string) $row->newest_linked_at : null,
        ];
    }

    /**
     * Wallet counts grouped by chain. Bounded to known active chains.
     *
     * @return list<object>
     */
    public function getWalletCountsByChain(): array
    {
        global $wpdb;
        $walletsTable = \BCC\Core\DB\DB::table('wallet_links');
        $chainsTable  = \BCC\Core\DB\DB::table('chains');

        return $wpdb->get_results(
            "SELECT c.id, c.name, c.slug, c.chain_type, c.is_active,
                    COUNT(w.id)        AS wallet_count,
                    COUNT(DISTINCT w.user_id) AS unique_users
             FROM {$chainsTable} c
             LEFT JOIN {$walletsTable} w ON w.chain_id = c.id
             GROUP BY c.id
             ORDER BY wallet_count DESC, c.name ASC
             LIMIT 50"
        ) ?: [];
    }

    /**
     * Activity-log entries matching a SQL LIKE prefix. Used by the wallet-
     * audit and sessions admin surfaces to scope by action family
     * (e.g. 'wallet_%', 'account_%').
     *
     * @return list<object>
     */
    public function getRecentActivityByPrefix(string $prefix, int $limit): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.user_id, a.action, a.target_id, a.target_type,
                    a.ip_address, a.created_at,
                    u.display_name AS user_name
             FROM {$table} a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             WHERE a.action LIKE %s
             ORDER BY a.created_at DESC
             LIMIT %d",
            $prefix,
            $limit
        )) ?: [];
    }

    /**
     * Activity-log entries matching a list of exact action names. Used
     * by the sessions admin surface for the auth-event-family read
     * where a LIKE prefix would over-include adjacent actions.
     *
     * @param list<string> $actions
     * @return list<object>
     */
    public function getRecentActivityByActions(array $actions, int $limit): array
    {
        global $wpdb;
        $table = TableRegistry::activity();

        if ($actions === []) {
            return [];
        }

        // Bounded IN list — manually built from sanitized input rather
        // than %s placeholders since the count is variable.
        $placeholders = implode(',', array_fill(0, count($actions), '%s'));
        $params       = $actions;
        $params[]     = $limit;

        $sql = "SELECT a.id, a.user_id, a.action, a.target_id, a.target_type,
                       a.ip_address, a.created_at,
                       u.display_name AS user_name
                FROM {$table} a
                LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
                WHERE a.action IN ({$placeholders})
                ORDER BY a.created_at DESC
                LIMIT %d";

        /** @var list<object>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params));
        return $rows ?: [];
    }

    // ─────────────────────────────────────────────────────────────
    // Dashboard — Verified Tab (dashboard-verified.php)
    // ─────────────────────────────────────────────────────────────

    /**
     * Count verified users matching filters (GitHub active verifications).
     *
     * @param string $whereClause
     * @param mixed[] $params
     * @return int
     */
    /**
     * Everything the Verified panel needs, with ONE verdict for the page.
     *
     * ── WHY A WRAPPER AND NOT THREE SIGNATURE CHANGES ───────────────────
     * getVerifiedUsersCount() returns a bare `int` and
     * getVerifiedUsersFiltered() a bare `list`. Neither can carry a verdict
     * without changing its contract, and both are PUBLIC. Tracing every
     * caller first (there is exactly one each, includes/admin/dashboard-
     * verified.php) says a change would be safe today — but "safe today"
     * is not a reason to narrow a public signature when an additive
     * admin-specific reader does the job. The three originals are untouched
     * and still mean exactly what they meant.
     *
     * ⚠ The reset happens ONCE here, not inside the three callees. Three
     * reads feed one panel and the operator-facing question is "can I trust
     * this page"; the specific aggregate is named in the log. Resetting per
     * callee would make the last one's verdict the only one that counted.
     *
     * ⚠ getVerifiedSummaryStats() resets the flag itself, for its own
     * `ok`. It is therefore called FIRST and its verdict folded in
     * separately, exactly as the Ecosystem rollup has to do with
     * getOverviewData() — a nested reset silently erasing an earlier failure
     * is a real defect this codebase has already produced once.
     *
     * @param array<int, mixed> $params
     * @return array{ok: bool, total: int, users: list<object>, summary: array<string, mixed>}
     */
    public function getVerifiedPanelData(
        string $whereClause,
        array $params,
        string $orderbyCol,
        string $order,
        int $perPage,
        int $offset
    ): array {
        // First, and its verdict kept separately: this one resets the flag.
        $summary   = $this->getVerifiedSummaryStats();
        $summaryOk = ($summary['ok'] ?? true) === true;

        $this->readFailed = false;

        $total = $this->getVerifiedUsersCount($whereClause, $params);
        $this->noteReadFailure('getVerifiedPanelData.count');

        $users = $this->getVerifiedUsersFiltered(
            $whereClause,
            $params,
            $orderbyCol,
            $order,
            $perPage,
            $offset
        );
        $this->noteReadFailure('getVerifiedPanelData.rows');

        return [
            'ok'      => !$this->readFailed && $summaryOk,
            'total'   => $total,
            'users'   => $users,
            'summary' => $summary,
        ];
    }

    /**
     * Count verified users matching filters (GitHub active verifications).
     *
     * ⚠ Restored. Inserting getVerifiedPanelData() immediately above this
     * signature left THIS method's docblock attached to the new one, so it
     * lost its @param/@return and PHPStan level 8 demanded the iterable
     * value type. Third time an inserted docblock has displaced a
     * neighbour's in this series; the signature is unchanged.
     *
     * @param string $whereClause
     * @param mixed[] $params
     * @return int
     */
    public function getVerifiedUsersCount(string $whereClause, array $params): int
    {
        global $wpdb;
        $verifTable    = TableRegistry::userVerifications();
        $userInfoTable = TableRegistry::userInfo();

        $sql = "SELECT COUNT(*)
                FROM {$verifTable} v
                INNER JOIN {$userInfoTable} u ON u.user_id = v.user_id
                WHERE {$whereClause}";

        return (int) (empty($params)
            ? $wpdb->get_var($sql)
            : $wpdb->get_var($wpdb->prepare($sql, $params)));
    }

    /**
     * Get verified users with enhanced data for the dashboard verified tab.
     *
     * @param string $whereClause
     * @param mixed[] $params
     * @param string $orderbyCol  Safe column reference.
     * @param string $order       ASC or DESC.
     * @param int    $perPage
     * @param int    $offset
     * @return list<object>
     */
    public function getVerifiedUsersFiltered(
        string $whereClause,
        array $params,
        string $orderbyCol,
        string $order,
        int $perPage,
        int $offset
    ): array {
        global $wpdb;
        $verifTable    = TableRegistry::userVerifications();
        $userInfoTable = TableRegistry::userInfo();

        $sql = "SELECT
                    v.user_id,
                    u.display_name,
                    u.user_email,
                    u.fraud_score,
                    u.risk_level,
                    v.provider_username  AS github_username,
                    v.provider_avatar    AS github_avatar,
                    v.meta,
                    v.verified_at        AS github_verified_at,
                    v.trust_boost,
                    v.fraud_reduction,
                    (v.trust_boost - v.fraud_reduction) AS net_impact,
                    JSON_UNQUOTE(JSON_EXTRACT(v.meta, '$.followers')) AS followers,
                    JSON_UNQUOTE(JSON_EXTRACT(v.meta, '$.public_repos')) AS public_repos,
                    JSON_UNQUOTE(JSON_EXTRACT(v.meta, '$.org_count')) AS org_count,
                    JSON_UNQUOTE(JSON_EXTRACT(v.meta, '$.account_age_days')) AS account_age_days,
                    JSON_UNQUOTE(JSON_EXTRACT(v.meta, '$.has_verified_email')) AS has_verified_email
                FROM {$verifTable} v
                INNER JOIN {$userInfoTable} u ON u.user_id = v.user_id
                WHERE {$whereClause}
                ORDER BY {$orderbyCol} {$order}
                LIMIT %d OFFSET %d";

        $queryParams = array_merge($params, [$perPage, $offset]);

        return $wpdb->get_results($wpdb->prepare($sql, $queryParams)) ?: [];
    }

    /**
     * Get summary statistics for the verified users dashboard tab.
     *
     * ⚠ `ok` is false when at least one of the four reads did not run, which
     * is why the return type is no longer uniformly numeric. A 0 under a
     * green "Total Verified" heading is a measurement claim; the panel shows
     * a dash instead when this is false.
     *
     * @return array{ok: bool, total_verified: int, avg_net_impact: float,
     *               high_quality_count: int, recent_verifications: int}
     */
    public function getVerifiedSummaryStats(): array
    {
        global $wpdb;
        $verifTable = TableRegistry::userVerifications();

        $this->readFailed = false;

        $totalVerified = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$verifTable}
             WHERE type = 'github' AND status = 'active'"
        );

        $this->noteReadFailure('getVerifiedSummaryStats.total_verified');

        $avgNetImpact = $wpdb->get_var(
            "SELECT AVG(trust_boost - fraud_reduction) FROM {$verifTable}
             WHERE type = 'github' AND status = 'active'"
        );

        $this->noteReadFailure('getVerifiedSummaryStats.avg_net_impact');

        $highQualityCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$verifTable} v
             WHERE v.type = 'github' AND v.status = 'active'
             AND JSON_EXTRACT(v.meta, '$.followers') > %d",
            100
        ));

        $this->noteReadFailure('getVerifiedSummaryStats.high_quality_count');

        $recentVerifications = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$verifTable} v
             WHERE v.type = 'github' AND v.status = 'active'
             AND v.verified_at > DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );

        $this->noteReadFailure('getVerifiedSummaryStats.recent_verifications');

        return [
            // false => at least one of the four reads did not run, so a 0
            // here is not a count of anything.
            'ok'                   => !$this->readFailed,
            'total_verified'       => $totalVerified,
            'avg_net_impact'       => (float) ($avgNetImpact ?: 0),
            'high_quality_count'   => $highQualityCount,
            'recent_verifications' => $recentVerifications,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Debug Panel — Page Debug Data (TrustDebugService)
    // ─────────────────────────────────────────────────────────────

    /**
     * Get votes for a page with optional filter, voter search, and enriched
     * data (user display name, fraud score, trust rank, reputation tier).
     *
     * @param int         $pageId
     * @param string      $filter      'recent' | 'top_weight' | 'suspicious' | 'all'
     * @param int         $limit
     * @param string|null $searchVoter Optional voter ID or display name search.
     * @return array{items: list<object>, total: int, filter: string, limit: int}
     */
    public function getDebugVotes(int $pageId, string $filter = 'recent', int $limit = 10, ?string $searchVoter = null): array
    {
        global $wpdb;

        $votesTable = TableRegistry::votes();
        $userInfo   = TableRegistry::userInfo();

        $where = $wpdb->prepare("v.page_id = %d AND v.status = 1", $pageId);

        if ($searchVoter) {
            $where .= $wpdb->prepare(
                " AND (v.voter_user_id = %d OR u.display_name LIKE %s)",
                (int) $searchVoter,
                '%' . $wpdb->esc_like($searchVoter) . '%'
            );
        }

        switch ($filter) {
            case 'top_weight':
                $orderBy = 'v.vested_weight DESC';
                break;
            case 'suspicious':
                $where  .= $wpdb->prepare(" AND ui.fraud_score >= %d", BCC_TRUST_FRAUD_MEDIUM);
                $orderBy = 'ui.fraud_score DESC';
                break;
            case 'all':
                $orderBy = 'v.created_at DESC';
                $limit   = 500;
                break;
            case 'recent':
            default:
                $orderBy = 'v.created_at DESC';
                break;
        }

        // LIMIT %d at end of the prepared SQL; $limit is the sole placeholder.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT v.id, v.voter_user_id, v.vote_type, v.weight, v.vested_weight,
                    v.vesting_stage, v.fraud_score_at_vote, v.created_at,
                    u.display_name AS voter_name,
                    ui.fraud_score AS voter_fraud_score,
                    ui.trust_rank AS voter_trust_rank,
                    r.reputation_tier AS voter_tier
             FROM {$votesTable} v
             LEFT JOIN {$wpdb->users} u ON v.voter_user_id = u.ID
             LEFT JOIN {$userInfo} ui ON v.voter_user_id = ui.user_id
             LEFT JOIN " . TableRegistry::scores() . " r ON r.page_id = (" . \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE . " + v.voter_user_id) AND r.category_id = 0
             WHERE {$where}
             ORDER BY {$orderBy}
             LIMIT %d",
            $limit
        ));

        $totalCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$votesTable} WHERE page_id = %d AND status = 1",
            $pageId
        ));

        return [
            'items'  => $rows ?: [],
            'total'  => $totalCount,
            'filter' => $filter,
            'limit'  => $limit,
        ];
    }

    /**
     * Get active verifications for a user (GitHub, X, wallets).
     *
     * @param int $userId
     * @return list<object>  Rows with type, provider_id, trust_boost, fraud_reduction, status, verified_at, meta.
     * @phpstan-return list<object{
     *   type: string,
     *   provider_id: string|null,
     *   trust_boost: float|numeric-string|null,
     *   fraud_reduction: int|numeric-string|null,
     *   status: string,
     *   verified_at: string|null,
     *   meta: string|null
     * }>
     */
    public function getDebugVerifications(int $userId): array
    {
        global $wpdb;

        $table = TableRegistry::userVerifications();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT type, provider_id, trust_boost, fraud_reduction, status, verified_at, meta
             FROM {$table}
             WHERE user_id = %d AND status = 'active'",
            $userId
        )) ?: [];
    }

    /**
     * Get active endorsements (= vouch attestations) for a page with
     * attestor display names. Attestation-backed since the legacy
     * endorsements-table retirement; column ALIASES preserved so the
     * wp-admin debug template renders unchanged (vesting_stage is a
     * constant 0 — attestations don't vest; context carries the
     * attestation kind).
     *
     * @param int $pageId
     * @return list<object>  Rows with endorser_user_id, weight, vesting_stage, context, created_at, endorser_name.
     * @phpstan-return list<object{
     *   endorser_user_id: int|numeric-string,
     *   weight: float|numeric-string,
     *   vesting_stage: int|numeric-string,
     *   context: string,
     *   created_at: string,
     *   endorser_name: string|null
     * }>
     */
    public function getDebugEndorsements(int $pageId): array
    {
        global $wpdb;

        $table = TableRegistry::trustAttestations();
        [$kindsSql, $targetId] = self::attestationTargetPredicateForPage($pageId);

        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.attestor_user_id AS endorser_user_id, a.weight_at_time AS weight,
                    0 AS vesting_stage, a.kind AS context, a.created_at,
                    u.display_name AS endorser_name
             FROM {$table} a
             LEFT JOIN {$wpdb->users} u ON a.attestor_user_id = u.ID
             WHERE a.target_id = %d
               AND a.target_kind IN ({$kindsSql})
               AND a.kind = 'vouch'
               AND a.revoked_at IS NULL
             ORDER BY a.created_at DESC
             LIMIT 50",
            $targetId
        )) ?: [];
    }

    /**
     * Map a score-row page id onto the attestation target predicate:
     * member self-page ids (> ID_BASE) key user_profile rows on the RAW
     * member id; entity pages key the card kinds on the page id itself.
     * Kind strings are class-constant literals (never user input), so
     * inlining them quoted is prepare-safe.
     *
     * @return array{0: string, 1: int} [quoted target_kind IN-list SQL, target id]
     */
    private static function attestationTargetPredicateForPage(int $pageId): array
    {
        if (\BCC\Trust\Core\Services\MemberSelfPageService::isSelfPage($pageId)) {
            return [
                "'user_profile'",
                \BCC\Trust\Core\Services\MemberSelfPageService::ownerOfSelfPage($pageId),
            ];
        }

        $kinds = array_map(
            static fn(string $kind): string => "'" . $kind . "'",
            AttestationRepository::PAGE_TARGET_KINDS
        );
        return [implode(',', $kinds), $pageId];
    }

    /**
     * Get recent vote events for a page (timeline).
     *
     * @param int $pageId
     * @param int $limit
     * @return list<object>  Rows with event_type, actor_id, action, weight, created_at.
     * @phpstan-return list<object{
     *   event_type: string,
     *   actor_id: int|numeric-string,
     *   action: string,
     *   weight: float|numeric-string,
     *   created_at: string
     * }>
     */
    public function getDebugVoteTimeline(int $pageId, int $limit): array
    {
        global $wpdb;

        $votesTable = TableRegistry::votes();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT 'vote' AS event_type, voter_user_id AS actor_id,
                    CASE WHEN vote_type = 1 THEN 'upvote' ELSE 'downvote' END AS action,
                    vested_weight AS weight, created_at
             FROM {$votesTable}
             WHERE page_id = %d AND status = 1
             ORDER BY created_at DESC
             LIMIT %d",
            $pageId,
            $limit
        )) ?: [];
    }

    /**
     * Get recent endorsement (= vouch attestation) events for a page
     * (timeline). Attestation-backed since the legacy endorsements-table
     * retirement; event_type / action aliases preserved for the debug
     * template.
     *
     * @param int $pageId
     * @param int $limit
     * @return list<object>  Rows with event_type, actor_id, action, weight, created_at.
     * @phpstan-return list<object{
     *   event_type: string,
     *   actor_id: int|numeric-string,
     *   action: string,
     *   weight: float|numeric-string,
     *   created_at: string
     * }>
     */
    public function getDebugEndorsementTimeline(int $pageId, int $limit): array
    {
        global $wpdb;

        $table = TableRegistry::trustAttestations();
        [$kindsSql, $targetId] = self::attestationTargetPredicateForPage($pageId);

        return $wpdb->get_results($wpdb->prepare(
            "SELECT 'endorsement' AS event_type, attestor_user_id AS actor_id,
                    'endorsed' AS action, weight_at_time AS weight, created_at
             FROM {$table}
             WHERE target_id = %d
               AND target_kind IN ({$kindsSql})
               AND kind = 'vouch'
               AND revoked_at IS NULL
             ORDER BY created_at DESC
             LIMIT %d",
            $targetId,
            $limit
        )) ?: [];
    }

    // ────────────────────────────────────────────────────────────────────
    // §O5 Operator-Journal Ecosystem Rollup (shipped 2026-05-13).
    //
    // Single read-side composition that backs the wp-admin Ecosystem
    // tab. Operators read this weekly; the surface is trajectory-shaped,
    // not snapshot-shaped — sustained patterns matter, individual spikes
    // do not. NEVER public-facing; NEVER user-visible. Per the audit's
    // hard constraints: no popularity rankings, no leaderboards, no
    // engagement metrics, no DAU. Operator-only stewardship surface.
    //
    // Composes on existing producers (PatternRepository, DisputeRepository,
    // bcc_watch_meta + peepso_user_followers, wp_posts) — no parallel
    // observability store. Per §11 EXTEND-only doctrine.
    // ────────────────────────────────────────────────────────────────────

    /**
     * Consolidated 7-day (or configurable window) operator-journal
     * snapshot for the wp-admin Ecosystem tab. Cached for 5 minutes
     * (same TTL as the rest of the admin surface).
     *
     * Returns an associative array with stable section keys; sections
     * not yet wired in V1 (chain_activity, attention_gravity,
     * external_slot) return `null` so the tab renders an honest
     * "deferred — needs X" placeholder rather than fabricating data.
     *
     * Returned shape (keys stable; values vary per section):
     *   window_days: int
     *   generated_at: string (UTC mysql)
     *   slow_rings: array{total: int, by_type: array<string,int>, latest_slow_ring: ?array}
     *   dispute_flow: array{window_status_counts, opened_in_window, resolved_in_window,
     *                       timeout_rate_pct, all_time_status_counts}
     *   tier_movement: array{current_distribution: array<string,int>, wow_delta: null}
     *   watch_graph: array{new_pulls_in_window: int, top_gainers: list<array>}
     *   feed_dominance: array{total_posts: int, distinct_authors: int,
     *                         top_10_share_pct: float, by_kind: array<string,int>}
     *   chain_activity: null   (V1-deferred)
     *   attention_gravity: null (V1-deferred)
     *   external_slot: null    (V1-deferred)
     *
     * @param int $days Rolling window, clamped [1, 90].
     * @return array<string, mixed>
     */
    public function getEcosystemRollup(int $days = 7): array
    {
        $days = max(1, min($days, 90));

        $cacheKey = "ecosystem_rollup_{$days}d";
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);
        if (is_array($cached)) {
            return $cached;
        }

        // ⚠ Reset once for the WHOLE rollup, not per sub-helper. Five reads
        // across three helpers feed one panel, and the operator-facing
        // question is "can I trust this page", not "which of five queries
        // failed" — the specific aggregate is named in the log instead.
        $this->readFailed = false;

        $slowRings   = $this->ecosystemSlowRings($days);
        $disputeFlow = $this->ecosystemDisputeFlow($days);

        // ⚠⚠ THE SECTIONS ARE BUILT IN EXPLICIT ORDER, NOT IN AN ARRAY
        // LITERAL, BECAUSE ONE OF THEM RESETS THE FLAG UNDER US.
        //
        // ecosystemTierMovement() delegates to getOverviewData(), which on a
        // cache miss runs computeOverviewData() — and that resets
        // $readFailed to false for its own verdict. Called from inside an
        // array literal it therefore ERASED any failure recorded by the
        // sections before it, and whether it did so depended on whether the
        // overview snapshot happened to be warm. A rollup whose verdict
        // flips with unrelated cache state is worse than no verdict.
        //
        // So: capture the flag, let the nested call do what it likes, then
        // restore it and fold in the nested verdict separately. Overview
        // carries its own `ok` (added in #300), which is the right thing to
        // consult rather than a flag it is entitled to reset.
        $failedBeforeNested = $this->readFailed;
        $tierMovement       = $this->ecosystemTierMovement();
        $nestedOk           = ($tierMovement['overview_ok'] ?? true) === true;
        $this->readFailed   = $failedBeforeNested;

        $watchGraph     = $this->ecosystemWatchGraph($days);
        $feedDominance  = $this->ecosystemFeedDominance($days);

        $rollup = [
            'window_days'   => $days,
            'generated_at'  => gmdate('Y-m-d H:i:s'),
            'slow_rings'    => $slowRings,
            'dispute_flow'  => $disputeFlow,
            'tier_movement' => $tierMovement,
            'watch_graph'   => $watchGraph,
            'feed_dominance' => $feedDominance,

            // V1-deferred sections — designed in the audit, not wired this pass.
            // Each `null` is rendered as an honest "deferred" placeholder in the
            // tab template. Activating them when the producer lands is a one-line
            // change here (swap null for the sub-helper call).
            'chain_activity'    => null,  // Needs page→chain bridge (entity_category → chain_id).
            'attention_gravity' => null,  // Needs prior-period snapshot store for WoW deltas.
            'external_slot'     => null,  // Needs HighlightStrip fetch-rate instrumentation.
        ];

        // ⚠⚠ A FAILED ROLLUP IS NOT CACHED, for the same reason the overview
        // snapshot is not (#300): caching it freezes a half-empty panel in
        // for the TTL and keeps serving it after the database recovers. The
        // old code cached unconditionally.
        $rollup['ok'] = !$this->readFailed && $nestedOk;
        if ($rollup['ok'] !== true) {
            return $rollup;
        }

        wp_cache_set($cacheKey, $rollup, self::CACHE_GROUP, self::CACHE_TTL);
        return $rollup;
    }

    /**
     * Slow-ring (+ vote-ring + endorsement-ring) detection counts in
     * the window. Composes on PatternRepository — the soft-flag pattern
     * store TrustGraph writes to. Surfaces the bake-window gap the
     * audit identified: Phase 3 slow-ring detection ships output to a
     * log file operators don't habitually read; this lifts the signal
     * onto a tab they will.
     *
     * ⚠⚠ THIS SECTION READS THROUGH A DIFFERENT REPOSITORY, AND THAT IS WHY
     * ITS GUARDS LOOK MISPLACED. PatternRepository::getCountsByTypesSince()
     * returns `[]`-defaulted ZEROS and getLatestByType() returns NULL when
     * their query does not run — neither detects a read failure, and neither
     * can be changed here without altering a public contract with callers
     * outside this panel. So the failure is detected on THIS side, right
     * after each call, from the same global $wpdb those reads used.
     *
     * ⚠ Two guards, not one: wpdb::query() clears last_error at the START of
     * every query, so a failed count followed by a successful latest-row read
     * leaves no trace by the time the method returns. Checking once at the end
     * would miss exactly the interleaving that matters.
     *
     * @return array<string, mixed>
     *
     * @phpstan-impure — this helper mutates $readFailed through
     * noteReadFailure(), so the tag states a fact about it.
     *
     * ⚠ MEASURED, NOT ASSUMED: unlike the other three reading helpers, this
     * tag is NOT load-bearing today. Stripping it leaves PHPStan level 8 at
     * "[OK] No errors", because the three tagged helpers already run before
     * the verdict is computed and PHPStan therefore already knows the flag
     * may have changed. It is kept because the method really is impure and
     * because the day those three calls move or go away, an untagged impure
     * helper is how the verdict silently becomes structurally always-ok —
     * which is the failure the other three tags were added to fix.
     *
     * @phpstan-impure
     */
    private function ecosystemSlowRings(int $days): array
    {
        $patternRepo = \BCC\Trust\Core\Plugin::instance()->patternRepository();

        $types  = ['vote_ring', 'endorsement_ring', 'slow_endorsement_ring'];
        $counts = $patternRepo->getCountsByTypesSince($types, $days);
        $this->noteReadFailure('getEcosystemRollup.slow_ring_counts');

        $latestSlow = $patternRepo->getLatestByType('slow_endorsement_ring');
        $this->noteReadFailure('getEcosystemRollup.slow_ring_latest');
        $latest     = null;
        if ($latestSlow !== null) {
            $rawData = $latestSlow->pattern_data ?? null;
            $data    = is_string($rawData) ? json_decode($rawData, true) : null;
            $latest  = [
                'detected_at' => is_string($latestSlow->detected_at ?? null)
                    ? (string) $latestSlow->detected_at
                    : null,
                'confidence'  => isset($latestSlow->confidence)
                    ? round((float) $latestSlow->confidence, 2)
                    : null,
                'size'        => is_array($data) && isset($data['size'])
                    ? (int) $data['size']
                    : null,
                'strength'    => is_array($data) && isset($data['strength'])
                    ? round((float) $data['strength'], 2)
                    : null,
            ];
        }

        return [
            'total'            => (int) array_sum($counts),
            'by_type'          => $counts,
            'latest_slow_ring' => $latest,
        ];
    }

    /**
     * Dispute-flow health rollup: windowed status counts + the
     * "no decision" rate (`timeout_no_quorum / resolved`). Renamed from
     * ecosystemPanelDuty at the panel retirement (Rank Phase 6, D-7) —
     * the panel-spread metrics died with the panel columns.
     *
     * @return array<string, mixed>
     *
     * ⚠ @phpstan-impure — this helper MUTATES $readFailed through
     * noteReadFailure(). PHPStan otherwise treats it as pure, concludes that
     * $readFailed cannot have changed since getEcosystemRollup() reset it,
     * and reports the rollup's verdict as always-ok: "Negated boolean
     * expression is always true". It was right — without this tag the verdict
     * is structurally incapable of being false, which is worse than no
     * verdict at all.
     *
     * @phpstan-impure
     */
    private function ecosystemDisputeFlow(int $days): array
    {
        global $wpdb;

        $disputeTable = \BCC\Trust\Disputes\Repositories\DisputeRepository::disputes_table();

        // Windowed status counts — direct query because the existing
        // static helper is all-time scope.
        /** @var list<array{status: string, cnt: string|int}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS cnt
             FROM {$disputeTable}
             WHERE created_at > DATE_SUB(NOW(), INTERVAL %d DAY)
             GROUP BY status
             LIMIT 10",
            $days
        ), ARRAY_A);
        $this->noteReadFailure('getEcosystemRollup.dispute_flow');

        $statusCounts = [
            'reviewing'         => 0,
            'awaiting_staff'    => 0,
            'accepted'          => 0,
            'rejected'          => 0,
            'timeout_no_quorum' => 0,
        ];
        $totalInWindow = 0;
        foreach (($rows ?: []) as $row) {
            $status = (string) ($row['status'] ?? '');
            $cnt    = (int) ($row['cnt'] ?? 0);
            if ($status !== '') {
                $statusCounts[$status] = $cnt;
                $totalInWindow += $cnt;
            }
        }
        $resolvedInWindow = $statusCounts['accepted']
            + $statusCounts['rejected']
            + $statusCounts['timeout_no_quorum'];

        $timeoutRatePct = null;
        if ($resolvedInWindow > 0) {
            $timeoutRatePct = round(
                ($statusCounts['timeout_no_quorum'] / $resolvedInWindow) * 100,
                1
            );
        }

        return [
            'window_status_counts'  => $statusCounts,
            'opened_in_window'      => $totalInWindow,
            'resolved_in_window'    => $resolvedInWindow,
            'timeout_rate_pct'      => $timeoutRatePct,
            'all_time_status_counts' => \BCC\Trust\Disputes\Repositories\DisputeAdminRepository::getDisputeStatusCounts(),
        ];
    }

    /**
     * Tier-distribution snapshot (current state only — no WoW comparison
     * in V1 because no historical snapshot store exists yet). Composes
     * on the existing getOverviewData primitive so the tier histogram
     * stays consistent with the Overview tab.
     *
     * @return array<string, mixed>
     */
    private function ecosystemTierMovement(): array
    {
        $overview = $this->getOverviewData();

        return [
            'current_distribution' => $overview['tier_distribution'] ?? [],
            'wow_delta'            => null, // V1-deferred — see audit P4 design notes.
            // ⚠ Surfaced so getEcosystemRollup() can fold it in. This helper
            // reads nothing itself; it borrows the Overview tab's aggregates,
            // and getOverviewData() is entitled to reset the shared flag for
            // its own verdict — so its `ok` is what the rollup must consult,
            // not the flag it just cleared. `?? true` keeps a snapshot written
            // before #300 rendering as readable.
            'overview_ok'          => ($overview['ok'] ?? true) === true,
        ];
    }

    /**
     * Watch-graph activity in the window: total new watches + top-N
     * recipients (gainers). OPERATOR-ONLY — never user-visible.
     *
     * Composes on `bcc_watch_meta.watched_at` (indexed) JOIN
     * peepso_user_followers for recipient resolution. The
     * peepso_user_followers table has no date column; bcc_watch_meta is
     * the canonical "deliberate Keep-Tabs action" event log because the
     * watch is what WatchingService records with a timestamp.
     *
     * Top-N is capped at 5 and intentionally NOT ranked publicly.
     * Operators get a list; the platform never surfaces "who has the
     * most watchers" anywhere user-facing. Per Phase 4 audit
     * constraints: detect celebrity gravity early, never amplify it.
     *
     * @return array<string, mixed>
     *
     * ⚠ @phpstan-impure — this helper MUTATES $readFailed through
     * noteReadFailure(). PHPStan otherwise treats it as pure, concludes that
     * $readFailed cannot have changed since getEcosystemRollup() reset it,
     * and reports the rollup's verdict as always-ok: "Negated boolean
     * expression is always true". It was right — without this tag the verdict
     * is structurally incapable of being false, which is worse than no
     * verdict at all.
     *
     * @phpstan-impure
     */
    private function ecosystemWatchGraph(int $days): array
    {
        global $wpdb;

        $watchMetaTable = TableRegistry::watchMeta();
        $followersTable = $wpdb->prefix . 'peepso_user_followers';

        // Total deliberate-watch events in window.
        $totalPulls = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$watchMetaTable}
             WHERE watched_at > DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));

        $this->noteReadFailure('getEcosystemRollup.watch_pulls');

        // Top-5 recipients (operator-only; never user-surfaced).
        /** @var list<array{recipient_id: string|int, gained: string|int}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pf.uf_passive_user_id AS recipient_id,
                    COUNT(*) AS gained
             FROM {$watchMetaTable} pm
             INNER JOIN {$followersTable} pf ON pm.follow_id = pf.uf_id
             WHERE pm.watched_at > DATE_SUB(NOW(), INTERVAL %d DAY)
               AND pf.uf_follow = 1
             GROUP BY pf.uf_passive_user_id
             ORDER BY gained DESC
             LIMIT 5",
            $days
        ), ARRAY_A);

        $this->noteReadFailure('getEcosystemRollup.watch_graph');

        $topGainers = [];
        foreach (($rows ?: []) as $row) {
            $userId = (int) $row['recipient_id'];
            if ($userId <= 0) {
                continue;
            }
            $handleMeta = get_user_meta($userId, 'bcc_handle', true);
            $handle     = is_string($handleMeta) && $handleMeta !== '' ? $handleMeta : null;
            $topGainers[] = [
                'user_id' => $userId,
                'handle'  => $handle,
                'gained'  => (int) $row['gained'],
            ];
        }

        return [
            'new_pulls_in_window' => $totalPulls,
            'top_gainers'         => $topGainers,
        ];
    }

    /**
     * Feed dominance rollup — operator-only. Computes the top-10
     * author share of post creation in the window across BCC-relevant
     * post types. NEVER ranks individual authors publicly; the share
     * percentage is the load-bearing signal, not the names.
     *
     * If top-10 authors produce >40% of posts in the window, that's
     * the early signal of a power-poster graph emerging — operators
     * see it BEFORE users feel it. Threshold tuning lives in the tab
     * template (color/copy choice), not in this method.
     *
     * @return array<string, mixed>
     *
     * ⚠ @phpstan-impure — this helper MUTATES $readFailed through
     * noteReadFailure(). PHPStan otherwise treats it as pure, concludes that
     * $readFailed cannot have changed since getEcosystemRollup() reset it,
     * and reports the rollup's verdict as always-ok: "Negated boolean
     * expression is always true". It was right — without this tag the verdict
     * is structurally incapable of being false, which is worse than no
     * verdict at all.
     *
     * @phpstan-impure
     */
    private function ecosystemFeedDominance(int $days): array
    {
        global $wpdb;

        // BCC-relevant post types: status posts, photos, gifs, plus
        // long-form blog posts (default WP `post`). Reviews are tagged
        // as `post` with a review marker; treated as the same bucket
        // here. Comments excluded — they're conversation, not posts.
        $postTypes = ['peepso-activity-status', 'peepso-photo', 'peepso-gif', 'post'];
        $typePlaceholders = implode(',', array_fill(0, count($postTypes), '%s'));

        $params = $postTypes;
        $params[] = $days;

        // Per-author counts in window.
        /** @var list<array{post_author: string|int, c: string|int}>|null $authorRows */
        $authorRows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_author, COUNT(*) AS c
             FROM {$wpdb->posts}
             WHERE post_type IN ({$typePlaceholders})
               AND post_status = 'publish'
               AND post_date_gmt > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
             GROUP BY post_author
             ORDER BY c DESC
             LIMIT 1000",
            ...$params
        ), ARRAY_A);

        $this->noteReadFailure('getEcosystemRollup.feed_authors');

        $totalPosts = 0;
        $allAuthorCounts = [];
        foreach (($authorRows ?: []) as $row) {
            $count = (int) $row['c'];
            $allAuthorCounts[] = $count;
            $totalPosts += $count;
        }

        $top10Sum = (int) array_sum(array_slice($allAuthorCounts, 0, 10));
        $top10SharePct = $totalPosts > 0
            ? round(($top10Sum / $totalPosts) * 100, 1)
            : 0.0;

        // Post-type distribution — same window, grouped by type.
        $kindParams = $postTypes;
        $kindParams[] = $days;
        /** @var list<array{post_type: string, c: string|int}>|null $kindRows */
        $kindRows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_type, COUNT(*) AS c
             FROM {$wpdb->posts}
             WHERE post_type IN ({$typePlaceholders})
               AND post_status = 'publish'
               AND post_date_gmt > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
             GROUP BY post_type
             LIMIT 10",
            ...$kindParams
        ), ARRAY_A);

        $this->noteReadFailure('getEcosystemRollup.feed_kinds');

        $byKind = [
            'peepso-activity-status' => 0,
            'peepso-photo'           => 0,
            'peepso-gif'             => 0,
            'post'                   => 0,
        ];
        foreach (($kindRows ?: []) as $row) {
            $kind = (string) $row['post_type'];
            if (isset($byKind[$kind])) {
                $byKind[$kind] = (int) $row['c'];
            }
        }

        return [
            'total_posts'          => $totalPosts,
            'distinct_authors'     => count($allAuthorCounts),
            'top_10_share_pct'     => $top10SharePct,
            'by_kind'              => $byKind,
        ];
    }
}
