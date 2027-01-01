<?php

declare(strict_types=1);

/**
 * Stubs for DisputeReporterEmailSendIntegrationTest and MemberDisputeTitleTest.
 *
 * get_userdata() and wp_mail() are shared WordPress functions, so they are
 * defined HERE and required from the suite's setUp(), never from the shared
 * integration bootstrap. The suite runs in separate processes so the first
 * definition cannot leak into another suite.
 *
 *   $GLOBALS['__bcc_users']   user id => email string ('' = a user with no address)
 *   $GLOBALS['__bcc_mail']    every wp_mail() call, in order
 *   $GLOBALS['__bcc_mail_ok'] what wp_mail() returns
 */

if (!function_exists('get_userdata')) {
    function get_userdata($id)
    {
        $users = $GLOBALS['__bcc_users'] ?? [];
        if (!array_key_exists((int) $id, $users)) {
            return false;
        }

        return (object) ['ID' => (int) $id, 'display_name' => 'Name ' . $id, 'user_email' => (string) $users[(int) $id]];
    }
}

if (!function_exists('wp_mail')) {
    /** @param string|string[] $to */
    function wp_mail($to, string $subject, string $message): bool
    {
        $GLOBALS['__bcc_mail'][] = ['to' => $to, 'subject' => $subject, 'message' => $message];

        return (bool) ($GLOBALS['__bcc_mail_ok'] ?? true);
    }
}

if (!function_exists('add_query_arg')) {
    /** @param array<string, string|int> $args */
    function add_query_arg(array $args, string $url): string
    {
        return $url . '?' . http_build_query($args);
    }
}
