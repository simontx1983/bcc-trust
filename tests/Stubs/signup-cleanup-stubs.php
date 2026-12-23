<?php

declare(strict_types=1);

/**
 * user_can() for PendingEmailSignupTest, over the users of
 * account-prehijack-stubs.php: the `caps` of the seeded user, nothing by
 * default. A file of its own because several tests that load those stubs
 * bring their own user_can(). Load only in a separate process.
 */

namespace {
    if (!function_exists('user_can')) {
        function user_can(mixed $user, string $capability, mixed ...$args): bool
        {
            $id = $user instanceof \WP_User ? (int) $user->ID : (int) $user;

            return in_array($capability, $GLOBALS['__bcc_ph']['users'][$id]['caps'] ?? [], true);
        }
    }
}
