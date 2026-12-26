<?php

declare(strict_types=1);

/**
 * WordPress's actions for PeepSoBanExpiryIntegrationTest: every listener is
 * called in the order it was added, and what was fired is written down.
 * Required from setUp() of a separate-process class, never at file scope.
 */

namespace BCC\Trust\Core\Integration {
    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['bcc_itest_hooks'][$hook][] = $callback;
        return true;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['bcc_itest_fired'][] = [$hook, ...$args];
        foreach ($GLOBALS['bcc_itest_hooks'][$hook] ?? [] as $callback) {
            $callback(...$args);
        }
    }
}
