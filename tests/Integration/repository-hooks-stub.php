<?php

declare(strict_types=1);

/**
 * do_action() and wp_next_scheduled() for the core repositories, which call
 * both unqualified. In their namespace, so they can't collide with a global
 * stand-in another suite installs.
 *
 * One file for all who need it: PHP keeps the first definition, so a second one
 * that records nothing would leave SuspendUserRowIntegrationTest blind.
 */

namespace BCC\Trust\Core\Repositories;

if (!function_exists(__NAMESPACE__ . '\\do_action')) {
    function do_action(string $hook, ...$args): void
    {
        $GLOBALS['bcc_itest_suspend_actions'][] = $hook;
    }
}

if (!function_exists(__NAMESPACE__ . '\\wp_next_scheduled')) {
    /** @param list<mixed> $args */
    function wp_next_scheduled(string $hook, array $args = []): bool
    {
        return false;
    }
}
