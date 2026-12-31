<?php
/**
 * get_current_user_id() for tests on account-prehijack-stubs.php: the member
 * of `$GLOBALS['__bcc_ph']['current_user']`, or nobody. A file of its own,
 * because several tests load those stubs and bring their own version.
 */

declare(strict_types=1);

if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['__bcc_ph']['current_user'] ?? 0);
    }
}
