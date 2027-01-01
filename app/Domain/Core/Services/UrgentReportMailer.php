<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Security\Throttle;
use BCC\Core\Support\FrontendOriginConfig;
use BCC\Trust\Core\Support\UrgentReportReasons;
use BCC\Trust\Disputes\Domain\UserReportReasons;
use BCC\Trust\Disputes\Services\DisputeNotificationService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A mail to staff when a post, comment or announcement is reported for one of
 * {@see UrgentReportReasons::STAFF_FIRST}. Other reports of posts only ring the
 * bell ({@see ContentReportBellService}). For a reported member staff get a
 * mail whatever the reason ({@see DisputeNotificationService::emailAdminReport()}).
 *
 * The mail holds the report's number, the reason and a link: nobody's name,
 * no text and no picture. The job carries all it needs, so a failed read can
 * never cost the mail.
 */
final class UrgentReportMailer
{
    /** One-shot hook. In cron-hooks.php `cleanup_only`. */
    public const HOOK  = 'bcc_urgent_report_mail';
    public const GROUP = 'bcc-trust';

    /** Mails one member's reports can cause in 24 hours. Every report is stored and in the queue. */
    public const PER_REPORTER_PER_DAY = 10;

    /** After the auto-hide (30) and the bell (40): neither waits for this. */
    public static function register(): void
    {
        add_action('bcc_content_reported', [self::class, 'onReported'], 50, 5);
        add_action(self::HOOK, [self::class, 'send'], 10, 3);
    }

    /** Nothing that fails here may reach the reporter: their report is stored. */
    public static function onReported(int $reporterUserId, string $targetKind, int $targetId, int $reportId, string $reasonCode): void
    {
        if (!UrgentReportReasons::isStaffFirst($reasonCode)) {
            return;
        }
        $error = 'not queued';
        try {
            if (!Throttle::allow('urgent_report_mail', self::PER_REPORTER_PER_DAY, DAY_IN_SECONDS, "urgent_report_mail:{$reporterUserId}")) {
                $error = 'over the limit per member, or the limit could not be read';
            } elseif (AsyncDispatcher::enqueueAsync(self::HOOK, [$reportId, $targetKind, $reasonCode], self::GROUP)) {
                return;
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        Logger::error('[bcc-trust] no mail to staff about an urgent report', ['report_id' => $reportId, 'error' => $error]);
    }

    /** The background job. A failed send is thrown, so the job shows as failed. */
    public static function send(int $reportId, string $targetKind, string $reasonCode): void
    {
        $origin = FrontendOriginConfig::canonical();
        $sent   = wp_mail(
            (string) get_option('admin_email'),
            sprintf('[BCC] Urgent: report #%d', $reportId),
            sprintf(
                "%s was reported.\n\nReason: %s\n\nPlease look at it now and decide:\n%s\n",
                $targetKind === ContentReportService::KIND_ANNOUNCEMENT ? 'An announcement' : 'A post or a comment',
                UserReportReasons::label($reasonCode),
                $origin === null ? admin_url() : $origin . '/admin/moderation'
            )
        );
        if (!$sent) {
            Logger::error('[bcc-trust] no mail to staff about an urgent report', ['report_id' => $reportId, 'error' => 'wp_mail failed']);
            DisputeNotificationService::recordMailFailure('urgent_report_notification');
            throw new \RuntimeException("wp_mail failed for urgent report {$reportId}");
        }
    }
}
