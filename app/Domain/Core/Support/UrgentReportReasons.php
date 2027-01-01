<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reasons for a report that staff must see first, whatever was reported.
 * Staff get a mail at once, and a reported member gets none: staff decide
 * before anybody else is told.
 */
final class UrgentReportReasons
{
    public const STAFF_FIRST = ['under_18', 'intimate_picture', 'child_abuse'];

    public static function isStaffFirst(string $reason): bool
    {
        return in_array($reason, self::STAFF_FIRST, true);
    }
}
