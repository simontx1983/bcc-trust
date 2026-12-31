<?php

declare(strict_types=1);

/**
 * get_current_user_id() for the security classes, which call it unqualified.
 * The same body as in the suites that bring their own (RateLimit…,
 * AuditLoggerMetaWrite…), so it doesn't matter which one PHP loads first.
 */

namespace BCC\Trust\Core\Security;

if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['bcc_itest_current_user'] ?? 0);
    }
}
