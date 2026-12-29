<?php
/**
 * For ProviderEmailAsSentTest, loaded BEFORE account-prehijack-stubs.php:
 *   - sanitize_email() as WordPress 7.0.2 has it (wp-includes/formatting.php),
 *     without its filter hook; the shared stub only trims;
 *   - register_rest_route(), which keeps the route's arguments, so a test can
 *     run a request through them the way WordPress does.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_REST_Server', false)) {
        final class WP_REST_Server
        {
            public const CREATABLE = 'POST';
        }
    }

    /** @param array<string, mixed> $args */
    function register_rest_route(string $namespace, string $route, array $args): bool
    {
        $GLOBALS['__bcc_routes'][$route] = $args;
        return true;
    }

    function sanitize_email(string $email): string
    {
        if (strlen($email) < 6 || strpos($email, '@', 1) === false) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);
        $local = (string) preg_replace('/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local);
        if ($local === '') {
            return '';
        }
        $domain = trim((string) preg_replace('/\.{2,}/', '', $domain), " \t\n\r\0\x0B.");
        $subs   = explode('.', $domain);
        if (count($subs) < 2) {
            return '';
        }
        $kept = [];
        foreach ($subs as $sub) {
            $sub = (string) preg_replace('/[^a-z0-9-]+/i', '', trim($sub, " \t\n\r\0\x0B-"));
            if ($sub !== '') {
                $kept[] = $sub;
            }
        }
        return count($kept) < 2 ? '' : $local . '@' . implode('.', $kept);
    }
}
