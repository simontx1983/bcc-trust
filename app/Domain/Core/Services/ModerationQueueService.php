<?php
/**
 * Moderation Queue Service — §K1 Phase C admin-side composer.
 *
 * Two read surfaces:
 *   - Pending queue: status=0 reports awaiting decision
 *   - Resolved tab:  status=1 (action_taken) and 2 (dismissed)
 *
 * Each row is hydrated with:
 *   - reporter (handle, display_name)
 *   - target preview (post_kind, body excerpt, author handle, timestamps)
 *   - currently_hidden flag (whether the act_id has a bcc_hidden_activities row)
 *
 * Hydration is bulk per page — N reports → 2 batched lookups (users +
 * activities) + 1 read of which are comments + 1 hidden-set check. Linear in page size, not in
 * (page × hops).
 *
 * Admin-only contract: the endpoint enforces capability; this service
 * trusts its caller. No viewer-permission filter.
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, §K1 Phase C)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Trust\Core\Announcements\AnnouncementModerationPolicy;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\GifRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PostShortcodeRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\Mentions\MentionOverlayService;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class ModerationQueueService
{
    public const DEFAULT_PER_PAGE = 20;
    public const MAX_PER_PAGE     = 50;

    /**
     * Status values from the schema. Keep in lockstep with
     * ContentReportRepository's status semantics.
     */
    public const STATUS_PENDING   = 0;
    public const STATUS_RESOLVED  = 1;
    public const STATUS_DISMISSED = 2;

    /** Resolve actions exposed by the admin endpoint. */
    public const ACTION_HIDE     = 'hide';
    public const ACTION_DISMISS  = 'dismiss';
    public const ACTION_RESTORE  = 'restore';

    /**
     * Bounded recovery affordance for the §K1 admin queue.
     *
     * IMPORTANT — pattern-registry.md "Moderation recovery affordances":
     *   Undo is a moderation recovery affordance, NOT a historical
     *   correctness mechanism.
     *
     * The transient stores everything the inverse action needs and
     * NOTHING ELSE. Its name holds a hash of the token, never the token
     * (AuthSupport::twoFaChallengeKey). It is single-use; it self-consumes (immediately
     * deleted on read regardless of whether the inverse succeeds —
     * see `consumeUndoToken()`). It is short-lived (UNDO_TTL_SECONDS).
     * It validates current-state-matches-expected-post-action-state
     * before executing; on any divergence it FAILS CLOSED with
     * `bcc_undo_stale_state`. That stale-state guard is what prevents
     * recovery from becoming race-condition stomping.
     *
     * Failure modes — ALL fail closed:
     *   - missing transient        → bcc_undo_expired
     *   - expired transient TTL    → bcc_undo_expired (same path; WP auto-deletes)
     *   - token bound to a different admin → bcc_undo_forbidden
     *   - current state diverges from expected → bcc_undo_stale_state
     *   - second consumption attempt → bcc_undo_already_used
     *
     * Resist later pressure to grow this into a multi-step undo stack,
     * a persistence-across-reloads system, a generalised /admin/undo
     * endpoint, or any retry worker.
     */
    private const UNDO_TRANSIENT_PREFIX = 'bcc_mod_undo_';
    private const UNDO_TTL_SECONDS      = 30;

    /** F-307 — administrator takedown of announcements. */
    private readonly AnnouncementModerationService $announcements;

    public function __construct(
        private readonly ContentReportRepository $reportRepo,
        private readonly HiddenActivityRepository $hiddenRepo,
        private readonly PostShortcodeRepository $shortcodeRepo,
        private readonly GifRepository $gifRepo,
        ?AnnouncementModerationService $announcements = null,
        private readonly CommentRepository $comments = new CommentRepository()
    ) {
        $this->announcements = $announcements
            ?? new AnnouncementModerationService($hiddenRepo, new PeepSoActivityWriter());
    }

    /**
     * Hard ceiling on reporter_handle → user_id resolution. Mirrors
     * ContentReportRepository::REPORTER_IDS_MAX so the service and the
     * repo stay in lockstep on the IN-clause cap.
     */
    private const REPORTER_HANDLE_MAX_MATCHES = 50;

    /**
     * Hydrated paginated list for the admin queue.
     *
     * `$filters` accepts the raw user inputs from the endpoint:
     *
     *   - reason           string|null  one of the report reason codes
     *   - reporter_handle  string|null  partial bcc_handle (LIKE)
     *   - post_kind        string|null  one of status|blog|review|photo|gif|comment
     *   - since            string|null  ISO 8601 datetime
     *   - until            string|null  ISO 8601 datetime
     *
     * The service:
     *   - resolves reporter_handle → up to 50 user_ids (early-empty on 0 matches)
     *   - validates ISO 8601 datetimes and converts them to UTC MySQL strings
     *   - drops invalid filter values silently (keeps the queue useful even
     *     when the caller sends garbage; the contract enum still rejects
     *     unknown values up front)
     *   - hands a cleaned filter bag to the repo
     *
     * @param array{
     *   reason?: string|null,
     *   reporter_handle?: string|null,
     *   post_kind?: string|null,
     *   since?: string|null,
     *   until?: string|null
     * } $filters
     * @return array{
     *   items: list<array<string, mixed>>,
     *   pagination: array{
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     total_pages: int
     *   }
     * }
     * @throws RepositoryReadFailure when it can't be read which targets are comments
     */
    public function getQueue(?int $status, int $page, int $perPage, array $filters = []): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $offset  = ($page - 1) * $perPage;

        $repoFilters = $this->normalizeFilters($filters);

        // Early-empty when handle resolution returned no users — saves a
        // SQL roundtrip whose answer is guaranteed to be []/0.
        if ($repoFilters === null) {
            return [
                'items'      => [],
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => 0,
                    'total_pages' => 0,
                ],
            ];
        }

        $total = $this->reportRepo->countForAdmin($status, $repoFilters);
        if ($total === 0) {
            return [
                'items'      => [],
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => 0,
                    'total_pages' => 0,
                ],
            ];
        }

        $rows = $this->reportRepo->findForAdmin($status, $perPage, $offset, $repoFilters);

        $items = $this->hydrateRows($rows);

        return [
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * Translate the endpoint-shaped filter bag into the repo-shaped one.
     *
     * Returns null when reporter_handle was provided but resolved to
     * zero users — caller treats that as a guaranteed-empty result and
     * skips both SQL queries.
     *
     * @param array{
     *   reason?: string|null,
     *   reporter_handle?: string|null,
     *   post_kind?: string|null,
     *   since?: string|null,
     *   until?: string|null
     * } $filters
     * @return array{
     *   reason: string|null,
     *   reporter_user_ids: list<int>|null,
     *   post_kind: string|null,
     *   since_mysql: string|null,
     *   until_mysql: string|null
     * }|null
     */
    private function normalizeFilters(array $filters): ?array
    {
        $reason = isset($filters['reason']) && is_string($filters['reason']) && $filters['reason'] !== ''
            ? $filters['reason']
            : null;

        $postKind = isset($filters['post_kind']) && is_string($filters['post_kind']) && $filters['post_kind'] !== ''
            ? $filters['post_kind']
            : null;

        $sinceMysql = isset($filters['since']) && is_string($filters['since'])
            ? self::isoToMysqlUtc($filters['since'])
            : null;
        $untilMysql = isset($filters['until']) && is_string($filters['until'])
            ? self::isoToMysqlUtc($filters['until'])
            : null;

        $reporterUserIds = null;
        $handleRaw       = $filters['reporter_handle'] ?? null;
        if (is_string($handleRaw) && trim($handleRaw) !== '') {
            $resolved = self::resolveHandleToUserIds(trim($handleRaw));
            if ($resolved === []) {
                // Sentinel: caller skips the SQL entirely.
                return null;
            }
            $reporterUserIds = $resolved;
        }

        return [
            'reason'            => $reason,
            'reporter_user_ids' => $reporterUserIds,
            'post_kind'         => $postKind,
            'since_mysql'       => $sinceMysql,
            'until_mysql'       => $untilMysql,
        ];
    }

    /**
     * Look up user_ids whose bcc_handle LIKEs $handle. Bounded at
     * REPORTER_HANDLE_MAX_MATCHES so the repo's IN-clause cap is never
     * exceeded.
     *
     * @return list<int>
     */
    private static function resolveHandleToUserIds(string $handle): array
    {
        // Pass the RAW fragment. WP_Meta_Query's LIKE branch already does
        // `'%' . $wpdb->esc_like($meta_value) . '%'` (wp-includes/
        // class-wp-meta-query.php, case 'LIKE'), so it supplies the
        // substring wildcards itself. Wrapping here as well made the
        // pattern '%\%frag\%%': esc_like escaped OUR '%' into literal
        // percent signs, so the filter only matched handles that
        // contained a literal '%', which is never.
        //
        // A leading '@' is dropped because admins type handles the way
        // the UI shows them ("@alice"), while bcc_handle stores the bare
        // handle.
        $fragment = ltrim($handle, '@');
        if ($fragment === '') {
            return [];
        }
        $users = get_users([
            'meta_key'     => 'bcc_handle',
            'meta_compare' => 'LIKE',
            'meta_value'   => $fragment,
            'fields'       => 'ID',
            'number'       => self::REPORTER_HANDLE_MAX_MATCHES,
        ]);

        $out = [];
        foreach ($users as $u) {
            // get_users(fields=ID) returns scalars — could be int or
            // numeric-string depending on WP version. Coerce both ways.
            if (is_numeric($u)) {
                $id = (int) $u;
                if ($id > 0) {
                    $out[] = $id;
                }
            }
        }
        return $out;
    }

    /**
     * Convert a caller-supplied ISO 8601 datetime to a 'Y-m-d H:i:s'
     * UTC string suitable for compare against bcc_content_reports.created_at.
     * Returns null when the input doesn't parse — caller drops the filter.
     */
    private static function isoToMysqlUtc(string $iso): ?string
    {
        $iso = trim($iso);
        if ($iso === '') {
            return null;
        }
        // Try strict ISO 8601 first (handles 'Z' and ±HH:MM offsets).
        try {
            $dt = new \DateTimeImmutable($iso);
        } catch (\Exception $e) {
            return null;
        }
        $dt = $dt->setTimezone(new \DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    }

    /**
     * Apply an action to a single report.
     *
     * Action effects:
     *   - 'hide'    → hide the target activity + mark report status=resolved
     *   - 'dismiss' → leave activity alone + mark report status=dismissed
     *   - 'restore' → un-hide the target activity + mark report status=DISMISSED,
     *                 and move every other UPHELD (status 1) report on the
     *                 target to dismissed. A restore is the verdict "this
     *                 content is fine", so it must never read as upheld
     *                 (F-72: status 1 voided the author's Apprentice
     *                 confirmation and credited the reporter).
     *
     * @return array{
     *   ok: true,
     *   report_id: int,
     *   action: string,
     *   currently_hidden: bool,
     *   undo: array{token: string, expires_at: string, ttl_seconds: int}|null
     * }|array{error: string, message: string}
     */
    public function resolve(int $reportId, string $action, int $resolverUserId): array
    {
        if ($reportId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Report id required.'];
        }
        if (!in_array($action, [self::ACTION_HIDE, self::ACTION_DISMISS, self::ACTION_RESTORE], true)) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Unknown action.'];
        }

        $report = $this->reportRepo->findById($reportId);
        if ($report === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Report not found.'];
        }

        $targetKind = (string) $report->target_kind;
        $targetId   = (int) $report->target_id;

        // F-307 — a report filed against an announcement itself, and one
        // filed against its feed projection (feed_item, module 205), are the
        // SAME notice. Both take the takedown path, so the two report paths
        // cannot diverge. Before, an announcement report was force-dismissed
        // whatever the admin chose, and a projection report hid the feed
        // copy only while the notice stayed up everywhere else.
        $announcementId = $this->announcementIdFor($targetKind, $targetId);
        if ($announcementId > 0) {
            return $this->resolveAnnouncement($reportId, $targetKind, $targetId, $announcementId, $action, $resolverUserId);
        }

        if ($targetKind !== 'feed_item' || $targetId <= 0) {
            // V1 only knows feed_item targets — extend here when more
            // kinds land. Defensive: dismiss a report whose target
            // we don't understand rather than 500. NO undo token is
            // issued for this fallback path — the original action was
            // not the one the admin selected, so an inverse would be
            // misleading. Audit-log the defensive call so the trail
            // is unambiguous.
            $this->reportRepo->updateStatus($reportId, self::STATUS_DISMISSED, $resolverUserId);
            AuditLogger::log(
                'admin_dismiss_report_defensive',
                $reportId,
                ['target_kind' => $targetKind, 'requested_action' => $action],
                'content_report',
                $resolverUserId
            );
            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'action'           => self::ACTION_DISMISS,
                'currently_hidden' => false,
                'undo'             => null,
            ];
        }

        if ($action === self::ACTION_HIDE) {
            // F-306 — Hide is also the "uphold" verdict on a post that is
            // ALREADY hidden (an auto-hide, or an earlier admin hide). add()
            // is idempotent there and keeps the original hider and reason;
            // undo must then leave that hide in place, so remember it.
            $wasAlreadyHidden = $this->hiddenRepo->exists($targetId);
            $added = $this->hiddenRepo->add(
                $targetId,
                $resolverUserId,
                'admin_action',
                $reportId
            );
            if (!$added) {
                Logger::warning('[ModerationQueueService] failed to hide target', [
                    'report_id' => $reportId,
                    'target_id' => $targetId,
                ]);
                return ['error' => 'bcc_unavailable', 'message' => 'Could not hide the post.'];
            }
            $this->reportRepo->updateStatus($reportId, self::STATUS_RESOLVED, $resolverUserId);

            // F-306 — the verdict covers the whole target, the mirror of
            // F-73's restore: EVERY other pending report on it closes as
            // UPHELD (status 1). Before, only the clicked report closed; the
            // rest stayed pending on a hidden post, where the queue offers
            // only Restore and Dismiss, so the one way to clear them recorded
            // them as NOT upheld (no report_upheld credit for the reporters,
            // and hasUpheldForTargetOrUnknown() never saw them).
            $upheldIds = array_values(array_filter(
                $this->reportRepo->listIdsForTargetByStatus($targetKind, $targetId, self::STATUS_PENDING),
                static fn (int $id): bool => $id !== $reportId
            ));
            $upheldIds = $this->actuallyMoved(
                $upheldIds,
                $this->reportRepo->transitionStatus($upheldIds, self::STATUS_PENDING, self::STATUS_RESOLVED, $resolverUserId),
                self::STATUS_RESOLVED,
                $resolverUserId
            );
            // listIdsForTargetByStatus() is bounded at 500; anything still
            // pending after the bulk close means the target had more.
            $stillPending = $this->reportRepo->countPendingForTarget($targetKind, $targetId);
            AuditLogger::log(
                'admin_hide_report',
                $reportId,
                [
                    'target_id'          => $targetId,
                    'already_hidden'     => $wasAlreadyHidden,
                    'upheld_report_ids'  => $upheldIds,
                    'upheld_has_more'    => $stillPending > 0,
                ],
                'content_report',
                $resolverUserId
            );
            do_action('bcc_content_hidden_by_admin', $targetId, $resolverUserId, $reportId, $upheldIds);

            $undo = $this->issueUndoToken(
                $reportId,
                $resolverUserId,
                self::ACTION_HIDE,
                self::STATUS_RESOLVED,
                true,
                $targetId,
                null, // hide-undo doesn't need prior hidden-row metadata
                null,
                null,
                [],
                [],
                $upheldIds,
                $wasAlreadyHidden
            );

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'action'           => self::ACTION_HIDE,
                'currently_hidden' => true,
                'undo'             => $undo,
            ];
        }

        if ($action === self::ACTION_RESTORE) {
            // Capture the prior hidden row BEFORE remove() deletes it.
            // The undo path uses these to re-hide with the original
            // hider's identity + reason + related report, not the undoing
            // admin's (F-111) — an auto-hide stays an auto-hide.
            $prior = $this->hiddenRepo->findByActId($targetId);
            $priorHiderUserId     = $prior !== null && isset($prior->hidden_by_user_id) ? (int) $prior->hidden_by_user_id : null;
            $priorReasonCode      = $prior !== null && isset($prior->reason_code)       ? (string) $prior->reason_code : null;
            $priorRelatedReportId = $prior !== null && isset($prior->related_report_id) ? (int) $prior->related_report_id : null;

            // F-72 / F-111 — a restore is the verdict "this content is
            // fine". It is therefore NOT an upheld report:
            //   - every OTHER report on this target that was upheld
            //     (status 1 — e.g. the one an earlier admin Hide resolved)
            //     becomes dismissed, so hasUpheldForTargetOrUnknown() stops voiding
            //     the author's Apprentice confirmation and
            //     countUpheldByReporterSince() stops crediting reporters;
            //   - the clicked report is DISMISSED, never RESOLVED (status 1
            //     was read as "upheld" by both of those consumers).
            // The reporters' report_upheld Rank evidence is reversed by the
            // bcc_content_restored_by_admin listener (Plugin.php), which
            // receives the un-upheld ids below.
            $unupheldIds = array_values(array_filter(
                $this->reportRepo->listIdsForTargetByStatus($targetKind, $targetId, self::STATUS_RESOLVED),
                static fn (int $id): bool => $id !== $reportId
            ));
            // F-336: only what the guarded UPDATE really moved feeds the
            // credit reversal, the audit row and the undo token (same rule as
            // the hide, F-306 review).
            $unupheldIds = $this->actuallyMoved(
                $unupheldIds,
                $this->reportRepo->transitionStatus($unupheldIds, self::STATUS_RESOLVED, self::STATUS_DISMISSED, $resolverUserId),
                self::STATUS_DISMISSED,
                $resolverUserId
            );

            // F-73 — the verdict covers the whole target, so EVERY pending
            // report on it closes too. Before, only the clicked report
            // closed: the other pending ones still counted toward the
            // auto-hide threshold, and a single new report re-hid the post.
            // Plus a re-hide cooldown: auto-hide is withheld for
            // AutoHideService::REHIDE_COOLDOWN_SECONDS (reports still queue).
            $closedPendingIds = array_values(array_filter(
                $this->reportRepo->listIdsForTargetByStatus($targetKind, $targetId, self::STATUS_PENDING),
                static fn (int $id): bool => $id !== $reportId
            ));
            $closedPendingIds = $this->actuallyMoved(
                $closedPendingIds,
                $this->reportRepo->transitionStatus($closedPendingIds, self::STATUS_PENDING, self::STATUS_DISMISSED, $resolverUserId),
                self::STATUS_DISMISSED,
                $resolverUserId
            );

            // The cooldown starts BEFORE the hide is removed: a report that
            // lands in between must not find the post visible AND
            // cooldown-free, or it could auto-hide it again in the gap.
            $cooldownStarted = AutoHideService::startRehideCooldown($targetId);
            $this->hiddenRepo->remove($targetId);
            $this->reportRepo->updateStatus($reportId, self::STATUS_DISMISSED, $resolverUserId);
            // listIdsForTargetByStatus() is bounded at 500; anything still
            // pending after the bulk close means the target had more. Say so
            // in the audit rather than letting the cap pass silently.
            $stillPending = $this->reportRepo->countPendingForTarget($targetKind, $targetId);
            AuditLogger::log(
                'admin_restore_report',
                $reportId,
                [
                    'target_id'                 => $targetId,
                    'unupheld_report_ids'       => $unupheldIds,
                    'closed_pending_report_ids' => $closedPendingIds,
                    'closed_pending_has_more'   => $stillPending > 0,
                    'rehide_cooldown_started'   => $cooldownStarted,
                ],
                'content_report',
                $resolverUserId
            );
            do_action('bcc_content_restored_by_admin', $targetId, $resolverUserId, $reportId, $unupheldIds);

            $undo = $this->issueUndoToken(
                $reportId,
                $resolverUserId,
                self::ACTION_RESTORE,
                self::STATUS_DISMISSED,
                false,
                $targetId,
                $priorHiderUserId,
                $priorReasonCode,
                $priorRelatedReportId,
                $unupheldIds,
                $closedPendingIds
            );

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'action'           => self::ACTION_RESTORE,
                'currently_hidden' => false,
                'undo'             => $undo,
            ];
        }

        // Dismiss — leave the activity alone, just close the report.
        $this->reportRepo->updateStatus($reportId, self::STATUS_DISMISSED, $resolverUserId);
        AuditLogger::log(
            'admin_dismiss_report',
            $reportId,
            ['target_id' => $targetId],
            'content_report',
            $resolverUserId
        );
        do_action('bcc_content_report_dismissed', $reportId, $resolverUserId);

        $undo = $this->issueUndoToken(
            $reportId,
            $resolverUserId,
            self::ACTION_DISMISS,
            self::STATUS_DISMISSED,
            $this->hiddenRepo->exists($targetId),
            $targetId,
            null,
            null
        );

        return [
            'ok'               => true,
            'report_id'        => $reportId,
            'action'           => self::ACTION_DISMISS,
            'currently_hidden' => $this->hiddenRepo->exists($targetId),
            'undo'             => $undo,
        ];
    }

    /**
     * F-306 review — the candidates a guarded transitionStatus() actually
     * moved, so the Rank credit, the audit row and the undo token never name
     * a report this action did not change.
     *
     * transitionStatus() is ONE guarded UPDATE: -1 (a DB error) moved
     * nothing, and a full count moved every candidate. Only a PARTIAL count —
     * another moderator acted on some of them in between — needs a re-read,
     * and a row counts only if it now carries $toStatus AND this resolver.
     *
     * @param list<int> $candidates
     * @return list<int>
     */
    private function actuallyMoved(array $candidates, int $moved, int $toStatus, int $resolverUserId): array
    {
        if ($candidates === [] || $moved <= 0) {
            return [];
        }
        if ($moved >= count($candidates)) {
            return $candidates;
        }
        $out = [];
        foreach ($candidates as $id) {
            $row = $this->reportRepo->findById($id);
            if ($row !== null
                && (int) $row->status === $toStatus
                && (int) ($row->resolved_by ?? 0) === $resolverUserId
            ) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * F-307 — the announcement a report is about, or 0. Kind 'announcement'
     * carries the notice id; a 'feed_item' report on the notice's projection
     * carries its activity, whose external id is the notice.
     */
    private function announcementIdFor(string $targetKind, int $targetId): int
    {
        if ($targetId <= 0) {
            return 0;
        }
        if ($targetKind === 'announcement') {
            return AnnouncementModerationService::isAnnouncement($targetId) ? $targetId : 0;
        }
        if ($targetKind !== 'feed_item') {
            return 0;
        }
        if (PeepSoActivityRepository::getModuleIdByActId($targetId) !== AnnouncementModerationPolicy::ANNOUNCEMENT_MODULE_ID) {
            return 0;
        }
        $activity = PeepSoActivityRepository::getById($targetId);
        $postId   = $activity !== null && isset($activity->act_external_id) ? (int) $activity->act_external_id : 0;
        return AnnouncementModerationService::isAnnouncement($postId) ? $postId : 0;
    }

    /**
     * Every report target that names this notice: the notice itself and,
     * when it has one, its feed projection.
     *
     * @return list<array{0: string, 1: int}>
     */
    private function announcementTargets(int $announcementId): array
    {
        $targets = [['announcement', $announcementId]];
        $actId   = $this->announcements->projectedActId($announcementId);
        if ($actId > 0) {
            $targets[] = ['feed_item', $actId];
        }
        return $targets;
    }

    /**
     * Report ids in $status across every target naming the notice, minus
     * the clicked report.
     *
     * @return list<int>
     */
    private function announcementReportIds(int $announcementId, int $status, int $exceptReportId): array
    {
        $ids = [];
        foreach ($this->announcementTargets($announcementId) as [$kind, $id]) {
            foreach ($this->reportRepo->listIdsForTargetByStatus($kind, $id, $status) as $rid) {
                if ($rid !== $exceptReportId) {
                    $ids[$rid] = true;
                }
            }
        }
        return array_keys($ids);
    }

    /**
     * F-307 — hide / restore / dismiss for a report about an announcement.
     * Same report semantics as a feed post (F-306 hide upholds every pending
     * report on the notice; F-73 restore closes them all as not upheld), with
     * the visibility half done by AnnouncementModerationService. Auto-hide
     * never reaches here: AnnouncementModerationPolicy still excludes it.
     *
     * @return array{
     *   ok: true,
     *   report_id: int,
     *   action: string,
     *   currently_hidden: bool,
     *   undo: array{token: string, expires_at: string, ttl_seconds: int}|null
     * }|array{error: string, message: string}
     */
    private function resolveAnnouncement(
        int $reportId,
        string $targetKind,
        int $targetId,
        int $announcementId,
        string $action,
        int $resolverUserId
    ): array {
        if ($action === self::ACTION_HIDE) {
            $wasAlreadyHidden = $this->announcements->isHidden($announcementId);
            if (!$this->announcements->hide($announcementId, $resolverUserId, $reportId)) {
                return ['error' => 'bcc_unavailable', 'message' => 'Could not take the announcement down.'];
            }
            $this->reportRepo->updateStatus($reportId, self::STATUS_RESOLVED, $resolverUserId);
            $upheldIds = $this->announcementReportIds($announcementId, self::STATUS_PENDING, $reportId);
            // Only what the guarded UPDATE really moved is credited, audited
            // and reopened on undo (same rule as the feed hide).
            $upheldIds = $this->actuallyMoved(
                $upheldIds,
                $this->reportRepo->transitionStatus($upheldIds, self::STATUS_PENDING, self::STATUS_RESOLVED, $resolverUserId),
                self::STATUS_RESOLVED,
                $resolverUserId
            );
            AuditLogger::log(
                'admin_hide_announcement',
                $reportId,
                [
                    'announcement_id'   => $announcementId,
                    'target_kind'       => $targetKind,
                    'target_id'         => $targetId,
                    'already_hidden'    => $wasAlreadyHidden,
                    'upheld_report_ids' => $upheldIds,
                ],
                'content_report',
                $resolverUserId
            );
            // Rank: the reporters' report_upheld credit (same listener as posts).
            do_action('bcc_content_hidden_by_admin', $targetId, $resolverUserId, $reportId, $upheldIds);

            $undo = $this->issueUndoToken(
                $reportId,
                $resolverUserId,
                self::ACTION_HIDE,
                self::STATUS_RESOLVED,
                true,
                $targetId,
                null,
                null,
                null,
                [],
                [],
                $upheldIds,
                $wasAlreadyHidden,
                $announcementId
            );

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'action'           => self::ACTION_HIDE,
                'currently_hidden' => true,
                'undo'             => $undo,
            ];
        }

        if ($action === self::ACTION_RESTORE) {
            if (!$this->announcements->isHidden($announcementId)) {
                // Honest refusal: nothing was taken down, so nothing is
                // restored and the report is left as it is.
                return ['error' => 'bcc_invalid_request', 'message' => 'This announcement is not taken down, so there is nothing to restore.'];
            }
            $priorHider  = (int) get_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_BY, true);
            $priorReport = (int) get_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_REPORT, true);

            $unupheldIds      = $this->announcementReportIds($announcementId, self::STATUS_RESOLVED, $reportId);
            $closedPendingIds = $this->announcementReportIds($announcementId, self::STATUS_PENDING, $reportId);
            if (!$this->announcements->restore($announcementId, $resolverUserId)) {
                return ['error' => 'bcc_unavailable', 'message' => 'Could not restore the announcement.'];
            }
            // Only what the guarded UPDATEs really moved: the un-upheld list
            // drives the Rank credit reversal, and both feed the undo token.
            $unupheldIds = $this->actuallyMoved(
                $unupheldIds,
                $this->reportRepo->transitionStatus($unupheldIds, self::STATUS_RESOLVED, self::STATUS_DISMISSED, $resolverUserId),
                self::STATUS_DISMISSED,
                $resolverUserId
            );
            $closedPendingIds = $this->actuallyMoved(
                $closedPendingIds,
                $this->reportRepo->transitionStatus($closedPendingIds, self::STATUS_PENDING, self::STATUS_DISMISSED, $resolverUserId),
                self::STATUS_DISMISSED,
                $resolverUserId
            );
            $this->reportRepo->updateStatus($reportId, self::STATUS_DISMISSED, $resolverUserId);
            AuditLogger::log(
                'admin_restore_announcement',
                $reportId,
                [
                    'announcement_id'           => $announcementId,
                    'target_kind'               => $targetKind,
                    'target_id'                 => $targetId,
                    'unupheld_report_ids'       => $unupheldIds,
                    'closed_pending_report_ids' => $closedPendingIds,
                ],
                'content_report',
                $resolverUserId
            );
            do_action('bcc_content_restored_by_admin', $targetId, $resolverUserId, $reportId, $unupheldIds);

            $undo = $this->issueUndoToken(
                $reportId,
                $resolverUserId,
                self::ACTION_RESTORE,
                self::STATUS_DISMISSED,
                false,
                $targetId,
                $priorHider,
                AnnouncementModerationService::REASON_TAKEDOWN,
                $priorReport,
                $unupheldIds,
                $closedPendingIds,
                [],
                false,
                $announcementId
            );

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'action'           => self::ACTION_RESTORE,
                'currently_hidden' => false,
                'undo'             => $undo,
            ];
        }

        // Dismiss — the notice is left as it is; only this report closes.
        $this->reportRepo->updateStatus($reportId, self::STATUS_DISMISSED, $resolverUserId);
        AuditLogger::log(
            'admin_dismiss_report',
            $reportId,
            ['target_id' => $targetId, 'announcement_id' => $announcementId],
            'content_report',
            $resolverUserId
        );
        do_action('bcc_content_report_dismissed', $reportId, $resolverUserId);
        $hiddenNow = $this->announcements->isHidden($announcementId);

        $undo = $this->issueUndoToken(
            $reportId,
            $resolverUserId,
            self::ACTION_DISMISS,
            self::STATUS_DISMISSED,
            $hiddenNow,
            $targetId,
            null,
            null,
            null,
            [],
            [],
            [],
            false,
            $announcementId
        );

        return [
            'ok'               => true,
            'report_id'        => $reportId,
            'action'           => self::ACTION_DISMISS,
            'currently_hidden' => $hiddenNow,
            'undo'             => $undo,
        ];
    }

    /**
     * Reverse a moderation action issued in the last UNDO_TTL_SECONDS.
     *
     * MUST FAIL CLOSED on any uncertainty (see class-level constants
     * doc above). The four explicit failure codes (`bcc_undo_expired`,
     * `bcc_undo_forbidden`, `bcc_undo_stale_state`, `bcc_undo_already_used`)
     * collapse to: this token is no longer the right key for the
     * report's current state — the admin must re-evaluate visually.
     *
     * The transient is consumed (deleted) immediately on read, BEFORE
     * the inverse runs. That single-use guarantee survives even a
     * failed inverse — the alternative (delete only on success) would
     * let a misbehaving client retry forever.
     *
     * @return array{
     *   ok: true,
     *   report_id: int,
     *   undone_action: string,
     *   currently_hidden: bool
     * }|array{error: string, message: string}
     */
    public function undo(string $token, int $adminUserId): array
    {
        if ($token === '') {
            return ['error' => 'bcc_invalid_request', 'message' => 'Undo token required.'];
        }

        $undo = $this->consumeUndoToken($token);
        if ($undo === null) {
            // Either never existed or already consumed / expired. Treat
            // the two cases identically — leaking the difference would
            // let a caller distinguish "you already undid this" from
            // "you waited too long" and that distinction has zero
            // operational value while being a small information leak.
            return ['error' => 'bcc_undo_expired', 'message' => 'Undo window expired or token already used.'];
        }

        if ((int) ($undo['admin_user_id'] ?? 0) !== $adminUserId) {
            return ['error' => 'bcc_undo_forbidden', 'message' => 'This undo token belongs to a different admin.'];
        }

        $reportId = (int) ($undo['report_id'] ?? 0);
        if ($reportId <= 0) {
            return ['error' => 'bcc_undo_expired', 'message' => 'Undo token is malformed.'];
        }

        $report = $this->reportRepo->findById($reportId);
        if ($report === null) {
            // The report disappeared between forward and undo. Rare;
            // would require concurrent deletion. Treat as stale.
            return ['error' => 'bcc_undo_stale_state', 'message' => 'Report no longer exists.'];
        }

        // Stale-state guard — load-bearing. If anyone else acted on
        // this report between the forward action and now, refuse and
        // tell the admin to re-evaluate.
        $expectedStatus     = (int) ($undo['expected_status'] ?? -1);
        $expectedHidden     = (bool) ($undo['expected_currently_hidden'] ?? false);
        $currentStatus      = (int) $report->status;
        $targetId           = (int) $report->target_id;
        // F-307 — an announcement token checks (and reverses) the takedown,
        // never the hidden-activity row of an unrelated id.
        $announcementId     = (int) ($undo['announcement_id'] ?? 0);
        $currentlyHiddenNow = $announcementId > 0
            ? $this->announcements->isHidden($announcementId)
            : ($targetId > 0 && $this->hiddenRepo->exists($targetId));

        if ($currentStatus !== $expectedStatus || $currentlyHiddenNow !== $expectedHidden) {
            AuditLogger::log(
                'admin_undo_stale_state',
                $reportId,
                [
                    'action'          => (string) ($undo['action'] ?? ''),
                    'expected_status' => $expectedStatus,
                    'current_status'  => $currentStatus,
                    'expected_hidden' => $expectedHidden,
                    'current_hidden'  => $currentlyHiddenNow,
                ],
                'content_report',
                $adminUserId
            );
            return ['error' => 'bcc_undo_stale_state', 'message' => 'Another moderator has acted on this report.'];
        }

        $action = (string) ($undo['action'] ?? '');

        if ($action === self::ACTION_HIDE) {
            // Inverse: un-hide the activity AND return the report to
            // the queue (PENDING, resolved_at NULL).
            //
            // F-306 — only a hide THIS action created is removed. When the
            // post was already hidden (auto-hide, earlier admin hide), the
            // forward action only upheld the reports, so the undo only
            // reopens them: undo can never un-hide a post the forward
            // action did not hide. The sibling reports it upheld go back to
            // PENDING (from status 1 only, so one another moderator has
            // since moved is left alone).
            $wasAlreadyHidden = (bool) ($undo['was_already_hidden'] ?? false);
            $upheldIds        = self::idList($undo['upheld_report_ids'] ?? []);
            if (!$wasAlreadyHidden) {
                if ($announcementId > 0) {
                    $this->announcements->restore($announcementId, $adminUserId);
                } else {
                    $this->hiddenRepo->remove($targetId);
                }
            }
            $this->reportRepo->transitionStatus($upheldIds, self::STATUS_RESOLVED, self::STATUS_PENDING, $adminUserId);
            $this->reportRepo->setPending($reportId);
            AuditLogger::log(
                'admin_undo_hide',
                $reportId,
                [
                    'target_id'           => $targetId,
                    'already_hidden'      => $wasAlreadyHidden,
                    'reopened_report_ids' => $upheldIds,
                ],
                'content_report',
                $adminUserId
            );
            do_action('bcc_content_moderation_undone', $reportId, $adminUserId, self::ACTION_HIDE, $upheldIds);

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'undone_action'    => self::ACTION_HIDE,
                'currently_hidden' => $wasAlreadyHidden && ($announcementId > 0
                    ? $this->announcements->isHidden($announcementId)
                    : $this->hiddenRepo->exists($targetId)),
            ];
        }

        if ($action === self::ACTION_DISMISS) {
            // Inverse: just flip the report back to PENDING. No
            // activity state to restore — dismiss never touched the
            // activity in the first place.
            $this->reportRepo->setPending($reportId);
            AuditLogger::log(
                'admin_undo_dismiss',
                $reportId,
                ['target_id' => $targetId],
                'content_report',
                $adminUserId
            );
            do_action('bcc_content_moderation_undone', $reportId, $adminUserId, self::ACTION_DISMISS);

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'undone_action'    => self::ACTION_DISMISS,
                'currently_hidden' => $currentlyHiddenNow,
            ];
        }

        if ($action === self::ACTION_RESTORE) {
            // Inverse: put back the hide the restore removed AND return
            // the moderation state to where it was.
            //
            // F-111 — the hidden row is re-stamped with the ORIGINAL
            // hider, reason and related report the forward action
            // captured. Before this, it was re-attributed to the undoing
            // admin with reason 'admin_undo_restore', so undoing a
            // misclicked restore turned an AUTO-hide into an ADMIN hide.
            // This is still recovery, not reconstruction (pattern-registry
            // "Moderation recovery affordances"): three values the token
            // already carried, no snapshot. If nothing was hidden when the
            // restore ran, nothing is re-hidden — undo cannot hide a post
            // the forward action never un-hid.
            //
            // The un-upheld sibling reports return to status 1. The
            // reporters' report_upheld Rank evidence the restore reversed
            // is NOT re-credited: the ledger is append-only (INSERT IGNORE
            // on event_uid), so a reversed event is final — the
            // pattern-registry rule that effects downstream systems have
            // consumed are outside undo.
            $priorReason  = isset($undo['prior_reason_code']) && $undo['prior_reason_code'] !== ''
                ? (string) $undo['prior_reason_code']
                : null;
            $priorHider   = isset($undo['prior_hider_user_id']) ? (int) $undo['prior_hider_user_id'] : 0;
            $priorRelated = isset($undo['prior_related_report_id']) ? (int) $undo['prior_related_report_id'] : 0;
            $unupheldIds      = self::idList($undo['unupheld_report_ids'] ?? []);
            $closedPendingIds = self::idList($undo['closed_pending_report_ids'] ?? []);

            $rehidden = false;
            if ($priorReason !== null && $announcementId > 0) {
                // F-307 — put the takedown back, under the original admin.
                $rehidden = $this->announcements->hide($announcementId, $priorHider, $priorRelated);
            } elseif ($priorReason !== null) {
                $rehidden = $this->hiddenRepo->add(
                    $targetId,
                    $priorHider,
                    $priorReason,
                    $priorRelated > 0 ? $priorRelated : null
                );
            }
            $this->reportRepo->transitionStatus($unupheldIds, self::STATUS_DISMISSED, self::STATUS_RESOLVED, $adminUserId);
            // F-73 — reopen the pending reports the restore closed, and end
            // the re-hide cooldown it started.
            $this->reportRepo->transitionStatus($closedPendingIds, self::STATUS_DISMISSED, self::STATUS_PENDING, $adminUserId);
            if ($announcementId === 0) {
                // Feed posts only: the cooldown is keyed by activity id, and
                // announcements are never auto-hidden (F-307).
                AutoHideService::clearRehideCooldown($targetId);
            }
            $this->reportRepo->setPending($reportId);
            AuditLogger::log(
                'admin_undo_restore',
                $reportId,
                [
                    'target_id'               => $targetId,
                    'prior_hider_user_id'     => $priorHider,
                    'prior_reason_code'       => $priorReason ?? '',
                    'prior_related_report_id' => $priorRelated,
                    'reupheld_report_ids'     => $unupheldIds,
                    'reopened_report_ids'     => $closedPendingIds,
                ],
                'content_report',
                $adminUserId
            );
            do_action('bcc_content_moderation_undone', $reportId, $adminUserId, self::ACTION_RESTORE);

            return [
                'ok'               => true,
                'report_id'        => $reportId,
                'undone_action'    => self::ACTION_RESTORE,
                'currently_hidden' => $rehidden,
            ];
        }

        // Unknown action stored in the transient — should be impossible
        // (issueUndoToken validates), so fail loud rather than guess.
        Logger::warning('[ModerationQueueService] undo token with unknown action', [
            'report_id' => $reportId,
            'action'    => $action,
        ]);
        return ['error' => 'bcc_undo_expired', 'message' => 'Undo token is malformed.'];
    }

    /**
     * Build + store a 30s single-use undo descriptor. Returns the
     * client-visible {token, expires_at, ttl_seconds} block or null
     * when the transient write fails (forward action still committed —
     * the affordance just doesn't render).
     *
     * @param list<int> $unupheldReportIds restore only — sibling reports the
     *        restore moved from status 1 to 2, returned to 1 on undo
     * @param list<int> $closedPendingReportIds restore only — sibling reports
     *        the restore moved from status 0 to 2, returned to 0 on undo
     * @param list<int> $upheldReportIds hide only (F-306) — sibling reports
     *        the hide moved from status 0 to 1, returned to 0 on undo
     * @param bool $wasAlreadyHidden hide only (F-306) — the post was hidden
     *        before this hide, so undo must leave the hide in place
     * @param int $announcementId F-307 — the notice an announcement report is
     *        about (0 for a feed post); undo then acts on its takedown
     * @return array{token: string, expires_at: string, ttl_seconds: int}|null
     */
    private function issueUndoToken(
        int $reportId,
        int $adminUserId,
        string $action,
        int $expectedStatus,
        bool $expectedCurrentlyHidden,
        int $targetActId,
        ?int $priorHiderUserId,
        ?string $priorReasonCode,
        ?int $priorRelatedReportId = null,
        array $unupheldReportIds = [],
        array $closedPendingReportIds = [],
        array $upheldReportIds = [],
        bool $wasAlreadyHidden = false,
        int $announcementId = 0
    ): ?array {
        // 32 hex chars = 128 bits of randomness. wp_generate_password
        // with special_chars=false yields [A-Za-z0-9]; bin2hex(random_bytes(16))
        // is equally strong and shorter to validate. We use the latter
        // so the token character set is hex-only (easier to log + grep).
        try {
            $token = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            Logger::warning('[ModerationQueueService] random_bytes failed; skipping undo token', [
                'report_id' => $reportId,
            ]);
            return null;
        }

        $now = time();
        // The token itself is NOT stored, neither in the name (a hash) nor
        // here: a copy of the database or the cache must not hold a working
        // token. The lookup by its hash is the binding.
        $payload = [
            'report_id'                 => $reportId,
            'admin_user_id'             => $adminUserId,
            'action'                    => $action,
            'expected_status'           => $expectedStatus,
            'expected_currently_hidden' => $expectedCurrentlyHidden,
            'target_act_id'             => $targetActId,
            'prior_hider_user_id'       => $priorHiderUserId,
            'prior_reason_code'         => $priorReasonCode,
            'prior_related_report_id'   => $priorRelatedReportId,
            'unupheld_report_ids'       => $unupheldReportIds,
            'closed_pending_report_ids' => $closedPendingReportIds,
            'upheld_report_ids'         => $upheldReportIds,
            'was_already_hidden'        => $wasAlreadyHidden,
            'announcement_id'           => $announcementId,
            'issued_at'                 => $now,
        ];

        $stored = set_transient(self::UNDO_TRANSIENT_PREFIX . AuthSupport::twoFaChallengeKey($token), $payload, self::UNDO_TTL_SECONDS);
        if (!$stored) {
            // Forward action already committed; just no undo affordance.
            // NEVER attempt to roll back the forward action on token-write
            // failure — that turns a recovery affordance into a foot-cannon.
            Logger::warning('[ModerationQueueService] failed to persist undo token; affordance suppressed', [
                'report_id' => $reportId,
            ]);
            return null;
        }

        return [
            'token'       => $token,
            'expires_at'  => gmdate('Y-m-d\TH:i:s\Z', $now + self::UNDO_TTL_SECONDS),
            'ttl_seconds' => self::UNDO_TTL_SECONDS,
        ];
    }

    /**
     * Read + delete the undo transient atomically.
     *
     * The delete is unconditional and happens BEFORE the inverse
     * action runs — single-use, even on inverse-action failure. The
     * alternative (delete-on-success) would allow infinite retries of
     * a failing inverse, which the codebase has no operational reason
     * to support.
     *
     * @return array<string, mixed>|null
     */
    private function consumeUndoToken(string $token): ?array
    {
        // Cheap structural validation so a garbage string doesn't
        // become a transient-key probe vector.
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $key = self::UNDO_TRANSIENT_PREFIX . AuthSupport::twoFaChallengeKey($token);
        $payload = get_transient($key);
        delete_transient($key);

        if (!is_array($payload)) {
            return null;
        }
        return $payload;
    }

    // ─────────────────────────────────────────────────────────────────
    // Hydration — bulk lookups
    // ─────────────────────────────────────────────────────────────────

    /**
     * @param list<object{
     *   id: int|numeric-string,
     *   target_kind: string,
     *   target_id: int|numeric-string,
     *   reporter_user_id: int|numeric-string,
     *   reason_code: string,
     *   comment: string|null,
     *   status: int|numeric-string,
     *   created_at: string
     * }> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrateRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        // Bulk lookup the reporter ids (one query) and the target
        // act_ids (one query; only feed_item rows). All the lookups
        // ride on existing repo methods.
        $reporterIds = [];
        $actIds      = [];
        foreach ($rows as $row) {
            $reporterIds[(int) $row->reporter_user_id] = true;
            if ($row->target_kind === 'feed_item') {
                $actIds[(int) $row->target_id] = true;
            }
        }

        $activities = self::lookupActivitiesBulk(array_keys($actIds));
        $comments   = $this->comments->commentsAmong(array_keys($activities));

        // Target-author handles ride the same bulk user lookup as the
        // reporters — needed to compose the post permalink below.
        $userIds = $reporterIds;
        foreach ($comments as $comment) {
            if ($comment['parent_author_id'] > 0) {
                $userIds[$comment['parent_author_id']] = true;
            }
        }
        // What is on somebody's profile, post or comment, by its act_id: whose
        // profile, and which post. It opens there and has no permalink.
        $onProfiles = [];
        foreach ($activities as $actId => $activity) {
            $authorId = isset($activity->act_user_id) ? (int) $activity->act_user_id : 0;
            if ($authorId > 0) {
                $userIds[$authorId] = true;
            }
            $ownerId = $comments[$actId]['profile_owner_id'] ?? ProfilePostAccess::profileOwnerOf($activity);
            if ($ownerId > 0) {
                $onProfiles[$actId]  = ['owner_id' => $ownerId, 'post_act_id' => $comments[$actId]['parent_act_id'] ?? $actId];
                $userIds[$ownerId] = true;
            }
        }
        $users = self::lookupUsersBulk(array_keys($userIds));

        // Post permalinks: one batched ensureForActIds call (codes mint
        // lazily, same as FeedHydrationPipeline::hydrateLinks) + the
        // author handle → CardUrlMap::postUrl, the single LOCKED
        // permalink composer. Rows whose code or handle can't resolve
        // keep an empty post_url — degraded beats broken.
        // ⚠ A comment has no page of its own and must not get a code: its row
        // links to the post it is under. Nothing on a profile gets one either.
        $linkedActIds = array_diff(array_keys($activities), array_keys($comments), array_keys($onProfiles));
        foreach ($comments as $commentActId => $comment) {
            if ($comment['parent_act_id'] > 0 && !isset($onProfiles[$commentActId])) {
                $linkedActIds[] = $comment['parent_act_id'];
            }
        }
        $codesByAct = $linkedActIds === []
            ? []
            : $this->shortcodeRepo->ensureForActIds(array_values(array_unique($linkedActIds)));

        // GIF discrimination: status and GIF posts share act_module_id=1;
        // a `peepso_giphy` post-meta marks the GIF ones (same layer-2
        // override as FeedHydrationPipeline). One batched read.
        $statusPostIds = [];
        foreach ($activities as $activity) {
            $module = isset($activity->act_module_id) ? (string) $activity->act_module_id : '';
            $postId = isset($activity->act_external_id) ? (int) $activity->act_external_id : 0;
            if ($postId > 0 && (FeedItemNormalizer::MODULE_TO_KIND[$module] ?? '') === 'status') {
                $statusPostIds[] = $postId;
            }
        }
        $gifByPostId = $statusPostIds === [] ? [] : $this->gifRepo->findByPostIds($statusPostIds);

        $shownByPostId = self::shownTexts($statusPostIds);

        // Hidden-set probe is a single cached call.
        $hiddenSet = [];
        foreach ($this->hiddenRepo->getAllHiddenIds() as $hid) {
            $hiddenSet[$hid] = true;
        }

        $items = [];
        foreach ($rows as $row) {
            $reporterId = (int) $row->reporter_user_id;
            $actId      = (int) $row->target_id;
            $statusInt  = (int) $row->status;

            // F-307 — a report on the notice itself: show the notice (title,
            // text, link) and its takedown state. Before, the row read
            // "TARGET · DELETED" and its hidden flag was looked up in the
            // feed-activity set by the notice's post id — a different id
            // space.
            if ((string) $row->target_kind === 'announcement') {
                $items[] = [
                    'id'              => (int) $row->id,
                    'status'          => $statusInt,
                    'status_label'    => self::statusLabel($statusInt),
                    'reason_code'     => (string) $row->reason_code,
                    'comment'         => is_string($row->comment) ? $row->comment : '',
                    'created_at'      => self::toIso8601((string) $row->created_at),
                    'reporter'        => $users[$reporterId] ?? self::fallbackUser($reporterId),
                    'target'          => self::shapeAnnouncementTarget($actId),
                    'currently_hidden'=> $this->announcements->isHidden($actId),
                ];
                continue;
            }

            $activity     = $activities[$actId] ?? null;
            $comment      = $comments[$actId] ?? null;
            $authorId     = $activity !== null && isset($activity->act_user_id) ? (int) $activity->act_user_id : 0;
            // Whose post the link opens: for a comment, the post it is under.
            $authorHandle = $users[$comment['parent_author_id'] ?? $authorId]['handle'] ?? '';
            $shortCode    = $codesByAct[$comment['parent_act_id'] ?? $actId] ?? null;
            $onProfile    = $onProfiles[$actId] ?? null;
            $ownerHandle  = $onProfile === null ? '' : ($users[$onProfile['owner_id']]['handle'] ?? '');

            $items[] = [
                'id'              => (int) $row->id,
                'status'          => $statusInt,
                'status_label'    => self::statusLabel($statusInt),
                'reason_code'     => (string) $row->reason_code,
                'comment'         => is_string($row->comment) ? $row->comment : '',
                'created_at'      => self::toIso8601((string) $row->created_at),
                'reporter'        => $users[$reporterId] ?? self::fallbackUser($reporterId),
                'target'          => self::shapeTarget($row, $activity, $authorHandle, $shortCode, $gifByPostId, $shownByPostId, $comment, $ownerHandle === '' ? '' : CardUrlMap::profilePostUrl($ownerHandle, $onProfile['post_act_id'] ?? 0)),
                'currently_hidden'=> isset($hiddenSet[$actId]),
            ];
        }
        return $items;
    }

    /**
     * The status and GIF posts' texts with the mentions as readers get them
     * (§3.3.12), one lookup for the page. Done on the whole text: a preview is
     * cut to length afterwards, so a cut can't fall inside a stored name.
     *
     * @param list<int> $postIds
     * @return array<int, array{text: string, mentions: list<array<string, mixed>>}>
     */
    private static function shownTexts(array $postIds): array
    {
        $texts = [];
        foreach ($postIds as $postId) {
            $post = get_post($postId);
            if ($post instanceof \WP_Post) {
                $texts[$postId] = $post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content;
            }
        }

        return $texts === [] ? [] : (new MentionOverlayService())->forTexts($texts);
    }

    /**
     * @param list<int> $userIds
     * @return array<int, array{user_id: int, handle: string, display_name: string, profile_url: string}>
     */
    private static function lookupUsersBulk(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $users = get_users([
            'include' => $userIds,
            'fields'  => ['ID', 'display_name', 'user_login'],
            'number'  => count($userIds),
        ]);

        $out = [];
        foreach ($users as $u) {
            $id        = (int) $u->ID;
            $handle    = \BCC\Trust\Core\Support\PublicIdentity::handle($id, get_user_meta($id, 'bcc_handle', true));
            $out[$id]  = [
                'user_id'      => $id,
                'handle'       => $handle,
                'display_name' => \BCC\Trust\Core\Support\PublicIdentity::displayName($u->display_name, $u->user_login, $handle),
                'profile_url'  => $handle !== '' ? '/u/' . $handle : '',
            ];
        }
        return $out;
    }

    /**
     * Bulk lookup peepso_activities rows by act_id. The repo doesn't
     * expose a multi-id read; we walk getById per id since blogs +
     * status posts are the V1 targets and the page size is bounded
     * (≤ MAX_PER_PAGE = 50). When a richer multi-id read lands in
     * bcc-core, swap this in.
     *
     * @param list<int> $actIds
     * @return array<int, object{act_id: int|numeric-string, act_user_id: int|numeric-string, act_module_id: string, act_external_id: int|numeric-string, act_time: string}>
     */
    private static function lookupActivitiesBulk(array $actIds): array
    {
        $out = [];
        foreach ($actIds as $actId) {
            if ($actId <= 0) {
                continue;
            }
            $row = PeepSoActivityRepository::getById($actId);
            if ($row !== null) {
                $out[$actId] = $row;
            }
        }
        return $out;
    }

    /**
     * Queue post-kind vocabulary: the semantic feed kinds, with the
     * feed's 'blog_excerpt' collapsed to the queue/endpoint enum value
     * 'blog'. Kept as a tiny rename map (not a parallel module map) so
     * FeedItemNormalizer::MODULE_TO_KIND stays the single module→kind
     * authority.
     *
     * @var array<string, string>
     */
    private const FEED_KIND_TO_QUEUE_KIND = [
        'blog_excerpt' => 'blog',
    ];

    /**
     * @param object{
     *   target_kind: string,
     *   target_id: int|numeric-string
     * } $report
     * @param array<int, string> $gifByPostId peepso_giphy map (post_id → url)
     * @param array<int, array{text: string, mentions: list<array<string, mixed>>}> $shownByPostId
     *        the status and GIF posts' texts, and the comments' ({@see MentionOverlayService::forTexts()})
     * @param array{parent_act_id: int, parent_author_id: int, media: array<string, mixed>|null}|null $comment
     *        set when the target is a comment ({@see CommentRepository::commentsAmong()});
     *        $authorHandle and $shortCode are then those of the post it is under
     * @param string $profilePostUrl where a post on somebody's profile, or a comment under one, is read
     * @return array<string, mixed>
     */
    private static function shapeTarget(
        object $report,
        ?object $activity,
        string $authorHandle = '',
        ?string $shortCode = null,
        array $gifByPostId = [],
        array $shownByPostId = [],
        ?array $comment = null,
        string $profilePostUrl = ''
    ): array {
        $base = [
            'target_kind' => (string) $report->target_kind,
            'target_id'   => (int) $report->target_id,
            'preview'     => '',
            'media'       => null,
            'post_kind'   => null,
            'post_url'    => '',
            'author_id'   => null,
            'posted_at'   => null,
        ];
        if ($activity === null) {
            return $base;
        }

        // Semantic kind via the canonical module→kind map (bcc-core's
        // FeedItemNormalizer) — NOT the raw numeric act_module_id. The
        // raw id ("1") leaked into the response pre-2026-07-21, which
        // broke the queue's kind display, preview branch, and the
        // POST KIND filter chips simultaneously.
        $module   = isset($activity->act_module_id) ? (string) $activity->act_module_id : '';
        $feedKind = FeedItemNormalizer::MODULE_TO_KIND[$module] ?? 'status';
        // F-345: a review reply (206) is deliberately NOT in the canonical
        // map (that map is the feed allowlist), so it would fall to 'status'
        // here. Name it, so the queue shows what it is.
        $replyModule = \BCC\Trust\Core\Repositories\PeepSoActivityWriter::getNumericId(
            \BCC\Trust\Core\Repositories\ReviewReplyRepository::MODULE_NAME
        );
        if ($replyModule !== null && $module === (string) $replyModule) {
            $feedKind = 'review_reply';
        }
        if (ProfilePostAccess::isProfilePost($activity)) {
            $feedKind = 'profile_post'; // not in that map either, for the same reason
        }
        $postId   = isset($activity->act_external_id) ? (int) $activity->act_external_id : 0;

        if ($comment !== null) {
            $feedKind      = 'comment'; // it carries the module of a status post
            $base['media'] = $comment['media'] !== null ? CommentService::shapeMedia($comment['media']) : null;
        }

        // Layer-2 GIF promotion — status and GIF share module 1; the
        // peepso_giphy post-meta discriminates (same override as
        // FeedHydrationPipeline).
        if ($feedKind === 'status' && $postId > 0 && isset($gifByPostId[$postId])) {
            $feedKind = 'gif';
        }

        $base['post_kind'] = self::FEED_KIND_TO_QUEUE_KIND[$feedKind] ?? $feedKind;
        $base['author_id'] = isset($activity->act_user_id) ? (int) $activity->act_user_id : null;
        $base['posted_at'] = isset($activity->act_time)
            ? self::toIso8601((string) $activity->act_time)
            : null;

        // A reply has no permalink (it renders only under its review), so
        // no post_url: a /p/ link would 404. The preview below carries it.
        if ($feedKind !== 'review_reply' && $authorHandle !== '' && $shortCode !== null && $shortCode !== '') {
            $base['post_url'] = CardUrlMap::postUrl($authorHandle, $shortCode);
        }
        if ($profilePostUrl !== '') {
            $base['post_url'] = $profilePostUrl;
        }

        // Preview text: available cheaply where the wp_post is the body
        // source — status, blog, and gif (a status post whose text may
        // legitimately be empty). Other kinds get an empty preview —
        // admin can click through via post_url to view in full.
        if (in_array($feedKind, ['status', 'blog_excerpt', 'gif', 'review_reply', 'comment', 'profile_post'], true) && $postId > 0) {
            $post = get_post($postId);
            if ($post instanceof \WP_Post) {
                $excerpt = (string) $post->post_excerpt;
                $content = (string) $post->post_content;
                if ($feedKind === 'blog_excerpt') {
                    $excerpt = PlainTextFields::textFromStored($excerpt);
                    $content = PlainTextFields::textFromStored($content);
                }
                $text = $shownByPostId[$postId]['text'] ?? ($excerpt !== '' ? $excerpt : $content);
                $base['preview'] = $feedKind === 'comment'
                    ? self::truncate(CommentRepository::withoutPlaceholder($text), 240)
                    : ($excerpt !== '' ? $text : self::truncate($text, 240));
            }
        }

        return $base;
    }

    /**
     * F-307 — the queue's target block for a report on an announcement:
     * title and text as the preview, the canonical permalink, the author.
     * A notice that no longer exists keeps the empty base (degraded beats
     * broken), the same as a vanished feed post.
     *
     * @return array<string, mixed>
     */
    private static function shapeAnnouncementTarget(int $announcementId): array
    {
        $base = [
            'target_kind' => 'announcement',
            'target_id'   => $announcementId,
            'preview'     => '',
            'media'       => null,
            'post_kind'   => null,
            'post_url'    => '',
            'author_id'   => null,
            'posted_at'   => null,
        ];
        if (!AnnouncementModerationService::isAnnouncement($announcementId)) {
            return $base;
        }
        $post = get_post($announcementId);
        if (!$post instanceof \WP_Post) {
            return $base;
        }
        // As typed, after the tags an older notice may still hold are gone.
        $title = trim(PlainTextFields::textFromStored(wp_strip_all_tags((string) $post->post_title)));
        $text  = trim(PlainTextFields::textFromStored(wp_strip_all_tags((string) $post->post_content)));
        $page  = $post->post_parent > 0 ? get_post((int) $post->post_parent) : null;
        $slug  = $page instanceof \WP_Post ? (string) $page->post_name : '';

        $base['preview']   = self::truncate(trim($title . ($title !== '' && $text !== '' ? ' — ' : '') . $text), 240);
        $base['post_kind'] = 'announcement';
        $base['post_url']  = $slug !== '' ? AnnouncementViewService::permalinkFor($slug, $announcementId) : '';
        $base['author_id'] = (int) $post->post_author > 0 ? (int) $post->post_author : null;
        $base['posted_at'] = $post->post_date_gmt !== '0000-00-00 00:00:00'
            ? self::toIso8601((string) $post->post_date_gmt)
            : null;
        return $base;
    }

    private static function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }

    /**
     * @return array{user_id: int, handle: string, display_name: string, profile_url: string}
     */
    private static function fallbackUser(int $userId): array
    {
        return [
            'user_id'      => $userId,
            'handle'       => '',
            'display_name' => '(deleted user)',
            'profile_url'  => '',
        ];
    }

    /**
     * Positive int ids from an undo-payload list (transient data — never
     * trusted to be well-typed).
     *
     * @return list<int>
     */
    private static function idList(mixed $raw): array
    {
        $ids = [];
        foreach ((array) $raw as $v) {
            if (is_numeric($v) && (int) $v > 0) {
                $ids[] = (int) $v;
            }
        }
        return $ids;
    }

    private static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_PENDING   => 'PENDING',
            self::STATUS_RESOLVED  => 'RESOLVED',
            self::STATUS_DISMISSED => 'DISMISSED',
            default                => 'UNKNOWN',
        };
    }

    private static function toIso8601(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return '';
        }
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
