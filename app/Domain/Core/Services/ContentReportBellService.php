<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Support\AdminRecipients;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tells the site's administrators that something was reported: who is told,
 * and when. Subscriber for `bcc_content_reported`; the report is stored by
 * then, whatever happens here.
 *
 *   - Who: administrators who may open the reports queue, except the one who
 *     filed the report.
 *   - One bell per reported thing until it is read. A report on it after
 *     that rings again.
 *   - One member rings for at most MAX_PER_REPORTER_PER_DAY things in 24
 *     hours. This limits bells only: every report is stored and in the queue.
 *   - Either of the two checks can fail without costing the bell, because the
 *     other one still holds. When BOTH fail, nothing is left to stop a flood,
 *     so there is no bell.
 *
 * The sentence names no member, no place and no reason, so it gives nothing
 * away about something hidden or secret.
 *
 * @package BCC\Trust\Core\Services
 */
final class ContentReportBellService
{
    public const MAX_PER_REPORTER_PER_DAY = 10;

    public const POST_MESSAGE         = 'A post was reported. Open the reports queue to check it.';
    public const COMMENT_MESSAGE      = 'A comment was reported. Open the reports queue to check it.';
    public const ANNOUNCEMENT_MESSAGE = 'An announcement was reported. Open the reports queue to check it.';

    public function __construct(
        private readonly ContentReportRepository $reports,
        private readonly NotificationRepository $notifications,
        private readonly CommentRepository $comments,
        private readonly NotificationDispatcher $dispatcher
    ) {
    }

    /** After the auto-hide (30): hiding a post must not wait for a bell. */
    public static function register(): void
    {
        add_action('bcc_content_reported', [self::class, 'onHook'], 40, 3);
    }

    /** A bell that fails must not reach the reporter: their report is stored. */
    public static function onHook(int $reporterUserId, string $targetKind, int $targetId): void
    {
        try {
            Plugin::instance()->contentReportBellService()->onContentReported($reporterUserId, $targetKind, $targetId);
        } catch (\Throwable $e) {
            Logger::error('[ContentReportBellService] report bell failed', [
                'target_kind' => $targetKind,
                'target_id'   => $targetId,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    public function onContentReported(int $reporterUserId, string $targetKind, int $targetId): void
    {
        $adminIds = self::adminsToTell($reporterUserId);
        if ($adminIds === [] || $targetId <= 0) {
            return;
        }

        $filed = $this->reports->countFiledInLastDayOrUnknown($reporterUserId);
        if ($filed !== null && $filed > self::MAX_PER_REPORTER_PER_DAY) {
            return;
        }

        // A post and an announcement can have the same number. Only the post's
        // bell carries an activity id, which keeps the two apart.
        $actId = $targetKind === ContentReportService::KIND_FEED_ITEM ? $targetId : 0;
        try {
            $told = $this->notifications->recipientsWithUnreadBell($adminIds, NotificationType::CONTENT_REPORT_FILED, $targetId, $actId);
        } catch (RepositoryReadFailure) {
            if ($filed === null) {
                return; // both reads failed and are logged
            }
            $told = [];
        }

        $adminIds = array_values(array_diff($adminIds, $told));
        if ($adminIds !== []) {
            $this->dispatcher->onContentReportFiled($this->message($targetKind, $targetId), $targetId, $actId, $adminIds);
        }
    }

    /** @return list<int> */
    private static function adminsToTell(int $reporterUserId): array
    {
        $ids = AdminRecipients::ids();
        if ($ids === []) {
            return [];
        }
        cache_users($ids);

        return array_values(array_filter(
            $ids,
            static fn (int $id): bool => $id !== $reporterUserId && BearerAuth::userIsAdmin($id)
        ));
    }

    /** A comment is reported as a feed item, by its own act id. */
    private function message(string $targetKind, int $targetId): string
    {
        if ($targetKind === ContentReportService::KIND_ANNOUNCEMENT) {
            return self::ANNOUNCEMENT_MESSAGE;
        }

        return $this->comments->getCommentMeta($targetId) !== null ? self::COMMENT_MESSAGE : self::POST_MESSAGE;
    }
}
