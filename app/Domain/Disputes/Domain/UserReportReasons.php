<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The reasons for reporting a member (POST /report-user), with the words staff
 * read in the list and the mail. Reasons for reporting a post are
 * {@see \BCC\Trust\Core\Services\ContentReportService::REASON_CODES}.
 */
final class UserReportReasons
{
    public const LABELS = [
        'spam'             => 'Spam or unsolicited content',
        'harassment'       => 'Harassment or bullying',
        'fraud'            => 'Fraudulent activity or scam',
        'misinformation'   => 'False or misleading information',
        'inappropriate'    => 'Inappropriate content',
        'impersonation'    => 'Impersonating another person',
        'under_18'         => 'May be under 18',
        'intimate_picture' => 'Intimate picture',
        'child_abuse'      => 'Child abuse material',
        'other'            => 'Other',
    ];

    /** A key this list doesn't know is shown as it is stored. */
    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? $key;
    }
}
