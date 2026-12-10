<?php
/**
 * F-307 — administrator takedown of an announcement.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
 * The admin moderation queue could act only on feed activities. An
 * announcement is read through its own paths (list, detail, comments, the
 * page panel), none of which consulted the hidden-activity set, so a
 * reported notice could not be taken down at all: the queue force-dismissed
 * every announcement report whatever the admin chose. Product decision
 * 2026-11-12: a real takedown, human-only, honoured by every read.
 *
 * ── ONE SWITCH, TWO HALVES ──────────────────────────────────────────────
 *   1. The marker {@see AnnouncementVisibility::META_MODERATION_HIDDEN_AT}.
 *      {@see AnnouncementVisibility::publicPredicateSql()} — the ONE
 *      producer every public read composes — refuses a marked row, so list,
 *      detail/permalink, comments, the rotator and new feed projections all
 *      drop the notice in one place.
 *   2. The notice's ONE projected feed activity (§4.32.8) goes into the
 *      existing hidden-activity set, which every feed read already filters.
 *      No feed read code changes. The row's reason code is
 *      {@see self::REASON_TAKEDOWN}, so a restore removes only a hide this
 *      service wrote — never an unrelated one.
 *
 * ── WHAT IT DELIBERATELY DOES NOT DO ────────────────────────────────────
 * It is never called by auto-hide: {@see \BCC\Trust\Core\Announcements\AnnouncementModerationPolicy}
 * still keeps reports from hiding a notice on their own. It does not
 * archive, unpin or edit the notice: a restore returns it exactly as it was,
 * pin included. It decides nothing about reports — the moderation queue
 * owns report state and calls this for the visibility half only.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;

if (!defined('ABSPATH')) {
    exit;
}

final class AnnouncementModerationService
{
    /** Reason code on the projected activity's hidden row. */
    public const REASON_TAKEDOWN = 'announcement_takedown';

    /**
     * F-307 review — the author's bell is DEFERRED past the queue's 30 s undo
     * window, then sent only if the notice's state still warrants it. An
     * admin's misclick + undo therefore tells the author nothing, instead
     * of "hidden" followed by "restored" (or, with a bare no-notify undo, a
     * "hidden" bell about a notice that is in fact up).
     */
    public const NOTICE_HOOK          = 'bcc_announcement_moderation_notice';
    public const NOTICE_DELAY_SECONDS = 35;

    /** The last bell actually sent to the author: 'hidden' | 'restored'. */
    public const META_LAST_NOTICE = '_bcc_announcement_moderation_last_notice';

    public function __construct(
        private readonly HiddenActivityRepository $hiddenRepo,
        private readonly PeepSoActivityWriter $activityWriter
    ) {
    }

    /** Is this an announcement post at all? */
    public static function isAnnouncement(int $announcementId): bool
    {
        if ($announcementId <= 0) {
            return false;
        }
        $post = get_post($announcementId);
        return $post instanceof \WP_Post && $post->post_type === AnnouncementPostType::POST_TYPE;
    }

    /**
     * Is the notice currently taken down? CLOSED: a marker that cannot be
     * read answers "taken down" ({@see isTakenDown()}). The writes in this
     * class ask {@see isTakenDownOrUnknown()} instead, so they never claim
     * a state they could not read.
     */
    public function isHidden(int $announcementId): bool
    {
        return self::isTakenDown($announcementId);
    }

    /**
     * The ONE PHP reader of the takedown marker — static so a caller with no
     * instance (F-307 B2: AnnouncementWriteService's edit/pin refusals) reuses
     * it rather than writing a second predicate. Same rule as the SQL one in
     * {@see AnnouncementVisibility::publicPredicateSql()}: any non-empty
     * marker is a takedown.
     *
     * F-489: CLOSED. A marker that cannot be read is a takedown, so an edit,
     * a pin or a public read refuses rather than treats the notice as up.
     *
     * @phpstan-impure
     */
    public static function isTakenDown(int $announcementId): bool
    {
        return self::isTakenDownOrUnknown($announcementId) ?? true;
    }

    /**
     * The marker as a tri-state: true taken down, false up, null when the
     * read cannot be trusted. Through bcc-core's PostMetaRepository
     * (ProbesReads, never get_post_meta()), so a failed load is neither
     * cached nor read as "no marker". For the callers that must not act on
     * an unknown state: hide() and restore() refuse, the deferred bell is
     * skipped and logged.
     *
     * @phpstan-impure
     */
    public static function isTakenDownOrUnknown(int $announcementId): ?bool
    {
        if ($announcementId <= 0) {
            return false;
        }
        $rows = PostMetaRepository::valuesOrUnknown([$announcementId], [AnnouncementVisibility::META_MODERATION_HIDDEN_AT]);
        if ($rows === null) {
            return null;
        }
        foreach ($rows[$announcementId][AnnouncementVisibility::META_MODERATION_HIDDEN_AT] ?? [] as $value) {
            if (trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /** The notice's projected feed activity, or 0 when it has none. */
    public function projectedActId(int $announcementId): int
    {
        return $this->activityWriter->findActIdForExternal('announcement', $announcementId);
    }

    /**
     * Take the notice down. Idempotent: an already-hidden notice keeps its
     * original marker (who, when, which report).
     *
     * @return bool true when the notice is hidden afterwards
     */
    public function hide(int $announcementId, int $adminUserId, int $reportId): bool
    {
        if (!self::isAnnouncement($announcementId)) {
            return false;
        }
        $hidden = self::isTakenDownOrUnknown($announcementId);
        if ($hidden === null) {
            // F-489: an unreadable marker is not "already hidden". Refuse
            // rather than report a takedown nobody can confirm.
            Logger::error('[AnnouncementModerationService] takedown marker unreadable; hide refused', [
                'announcement_id' => $announcementId,
            ]);
            return false;
        }
        if ($hidden) {
            return true;
        }

        // The marker first: it is what every announcement read checks, so
        // the takedown is in force before anything else is touched.
        $at = gmdate('Y-m-d H:i:s');
        if (!update_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_AT, $at)) {
            Logger::error('[AnnouncementModerationService] takedown marker write failed', [
                'announcement_id' => $announcementId,
            ]);
            return false;
        }
        update_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_BY, (string) max(0, $adminUserId));
        update_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_REPORT, (string) max(0, $reportId));

        $actId = $this->projectedActId($announcementId);
        if ($actId > 0 && !$this->hiddenRepo->add($actId, $adminUserId, self::REASON_TAKEDOWN, $reportId > 0 ? $reportId : null)) {
            // The notice is down everywhere but the feed. Undo the marker
            // rather than leave a half-takedown the admin was told succeeded.
            $this->clearMarker($announcementId);
            Logger::error('[AnnouncementModerationService] takedown feed hide failed; marker rolled back', [
                'announcement_id' => $announcementId,
                'act_id'          => $actId,
            ]);
            return false;
        }

        do_action('bcc_announcement_moderation_hidden', $announcementId, $adminUserId, $reportId);
        return true;
    }

    /**
     * Lift the takedown. Removes only a feed hide this service wrote, and
     * re-projects the notice when it never got a feed activity (it was taken
     * down before it came due). Idempotent on a notice that is not hidden.
     *
     * @return bool true when the notice is not hidden afterwards
     */
    public function restore(int $announcementId, int $adminUserId): bool
    {
        if (!self::isAnnouncement($announcementId)) {
            return false;
        }
        $hidden = self::isTakenDownOrUnknown($announcementId);
        if ($hidden === null) {
            // F-489: an unreadable marker is not "not hidden". Refuse rather
            // than report a restore nobody can confirm.
            Logger::error('[AnnouncementModerationService] takedown marker unreadable; restore refused', [
                'announcement_id' => $announcementId,
            ]);
            return false;
        }
        if (!$hidden) {
            return true;
        }

        $actId = $this->projectedActId($announcementId);
        if ($actId > 0) {
            $row = $this->hiddenRepo->findByActId($actId);
            if ($row !== null && (string) ($row->reason_code ?? '') === self::REASON_TAKEDOWN) {
                $this->hiddenRepo->remove($actId);
            }
        }

        if (!$this->clearMarker($announcementId)) {
            Logger::error('[AnnouncementModerationService] takedown marker delete failed', [
                'announcement_id' => $announcementId,
            ]);
            return false;
        }

        if ($actId <= 0) {
            // Idempotent and gated by the public predicate + archival, so a
            // notice that is not due, not authorized or archived stays off
            // the feed.
            $post = get_post($announcementId);
            $authorId = $post instanceof \WP_Post ? (int) $post->post_author : 0;
            try {
                \BCC\Trust\Core\Plugin::instance()->activityStreamWriter()->handleAnnouncementPublished($authorId, $announcementId);
            } catch (\Throwable $e) {
                Logger::warning('[AnnouncementModerationService] re-projection after restore failed', [
                    'announcement_id' => $announcementId,
                    'error'           => $e->getMessage(),
                ]);
            }
        }

        do_action('bcc_announcement_moderation_restored', $announcementId, $adminUserId);
        return true;
    }

    /**
     * Queue the author's bell for after the undo window. One single event per
     * (notice, action), deduped with wp_next_scheduled(), so hide → restore →
     * re-hide inside the window queues one "hidden" and one "restored".
     */
    public static function scheduleOutcomeNotice(int $announcementId, bool $hidden): void
    {
        if ($announcementId <= 0) {
            return;
        }
        $args = [$announcementId, $hidden ? 1 : 0];
        if (wp_next_scheduled(self::NOTICE_HOOK, $args) !== false) {
            return;
        }
        $scheduled = wp_schedule_single_event(time() + self::NOTICE_DELAY_SECONDS, self::NOTICE_HOOK, $args);
        if ($scheduled !== true) {
            // F-307 review (Low): a dropped schedule means the author is never
            // told about a real takedown/restore. Not fatal to the moderation
            // action itself, but it must be visible.
            Logger::warning('[AnnouncementModerationService] moderation bell could not be scheduled', [
                'announcement_id' => $announcementId,
                'action'          => $hidden ? 'hidden' : 'restored',
                'error'           => $scheduled instanceof \WP_Error ? $scheduled->get_error_message() : 'false',
            ]);
        }
    }

    /**
     * Cron handler: send the bell only if the state, RE-READ NOW, still
     * warrants it. Late cron is harmless for the same reason.
     *
     *   - "hidden"   — the notice is taken down AND the author's last bell
     *                  was not already "hidden";
     *   - "restored" — the notice is up AND the author's last bell was
     *                  "hidden". An author who was never told it went down
     *                  (the hide was undone inside the window) is not told
     *                  it came back.
     *
     * Fails closed: a notice that cannot be read (gone, not an announcement)
     * gets no bell, and the skip is logged.
     *
     * @param (callable(int, bool): void)|null $send test seam; defaults to
     *        NotificationDispatcher::onAnnouncementModerated()
     * @return bool true when a bell was sent
     */
    public function deliverOutcomeNotice(int $announcementId, bool $hidden, ?callable $send = null): bool
    {
        if (!self::isAnnouncement($announcementId)) {
            Logger::warning('[AnnouncementModerationService] deferred moderation bell skipped: notice unreadable', [
                'announcement_id' => $announcementId,
                'hidden'          => $hidden,
            ]);
            return false;
        }

        $isHidden = self::isTakenDownOrUnknown($announcementId);
        if ($isHidden === null) {
            // F-489: fails closed like an unreadable notice: no bell on a
            // state nobody could read; a later delivery re-checks.
            Logger::warning('[AnnouncementModerationService] deferred moderation bell skipped: takedown marker unreadable', [
                'announcement_id' => $announcementId,
                'hidden'          => $hidden,
            ]);
            return false;
        }
        $last     = (string) get_post_meta($announcementId, self::META_LAST_NOTICE, true);

        $warranted = $hidden
            ? ($isHidden && $last !== 'hidden')
            : (!$isHidden && $last === 'hidden');
        if (!$warranted) {
            return false;
        }

        $send ??= static function (int $id, bool $h): void {
            \BCC\Trust\Core\Plugin::instance()->notificationDispatcher()->onAnnouncementModerated($id, $h);
        };

        // F-307 review (Low): SEND FIRST, record after. Recording first marked
        // a bell whose dispatch threw as sent, so no later delivery would ever
        // retry it. Now a throw leaves META_LAST_NOTICE untouched and a later
        // state check can still send it.
        try {
            $send($announcementId, $hidden);
        } catch (\Throwable $e) {
            Logger::warning('[AnnouncementModerationService] deferred moderation bell dispatch failed', [
                'announcement_id' => $announcementId,
                'hidden'          => $hidden,
                'error'           => $e->getMessage(),
            ]);
            return false;
        }

        update_post_meta($announcementId, self::META_LAST_NOTICE, $hidden ? 'hidden' : 'restored');
        return true;
    }

    private function clearMarker(int $announcementId): bool
    {
        delete_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_BY);
        delete_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_REPORT);
        delete_post_meta($announcementId, AnnouncementVisibility::META_MODERATION_HIDDEN_AT);
        clean_post_cache($announcementId);
        return !$this->isHidden($announcementId);
    }
}
