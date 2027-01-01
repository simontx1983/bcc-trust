<?php

declare(strict_types=1);

/**
 * What the Apprentice sweep needs besides the harness: the member's post, and
 * what the sweep announces. Required from setUp() of a separate-process class,
 * never at file scope, and before member-ban-integration-stubs.php, whose
 * do_action() keeps no arguments.
 */

namespace BCC\Trust\Rank\Services {
    if (!function_exists(__NAMESPACE__ . '\\get_post')) {
        /** Every post is published and written by the member the test names. */
        function get_post(int $id): object
        {
            return (object) ['ID' => $id, 'post_status' => 'publish', 'post_author' => (string) ($GLOBALS['bcc_itest_authors'][$id] ?? $GLOBALS['bcc_itest_author'])];
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\do_action')) {
        function do_action(string $hook, mixed ...$args): void
        {
            $GLOBALS['bcc_itest_told'][] = [$hook, ...$args];
        }
    }
}
