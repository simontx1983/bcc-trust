<?php
/**
 * Doubles for CardWatchersProfileGateTest (F-26) and HiddenWatcherNumberTest: the REAL
 * CardWatchersService::listWatchers() and the REAL ProfileAccess gate.
 *
 * Builds on profile-access-stubs.php (PeepSoUser + Permissions doubles and
 * the __bcc_profile_access fixture). Adds:
 *   $GLOBALS['__bcc_cw']['posts'][id] => object{post_type, post_status, post_author}
 *   $GLOBALS['__bcc_cw']['meta'][id]  => _bcc_page_type
 *
 * The test's $wpdb answers "0 watchers", so an ALLOWED call returns before
 * member-card hydration: the test is about the gate, not the cards.
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope (profile-access-stubs.php is subprocess-only).
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/profile-access-stubs.php';
}

namespace BCC\Trust\Core\Services {
    if (!function_exists(__NAMESPACE__ . '\\get_post')) {
        function get_post(int $postId): ?object
        {
            return $GLOBALS['__bcc_cw']['posts'][$postId] ?? null;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return $GLOBALS['__bcc_cw']['meta'][$postId] ?? '';
        }
    }
}
