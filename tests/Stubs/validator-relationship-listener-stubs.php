<?php

declare(strict_types=1);

/**
 * WordPress's hook mechanics, only as far as this test needs them: a
 * registry that KEEPS the accepted-args count, and a `do_action()` that
 * SLICES the arguments to it.
 *
 * ⚠⚠ The slicing is the whole point. `wp-includes/plugin.php` passes
 * `array_slice($args, 0, $accepted_args)` to each callback, so a
 * registration that asks for six arguments never receives a seventh — the
 * parameter keeps its default and the caller cannot tell. A stub that
 * ignored the count would record it without testing it, and the mutant
 * this file exists to kill (7 back to 6) would survive.
 *
 * Priority is honoured for the same reason: order is part of what a
 * registration asks for.
 */

if (!function_exists('add_action')) {
    /**
     * @param callable|array{0: class-string|object, 1: string} $callback
     */
    function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['__bcc_vrl']['hooks'][$hook][] = [
            'callback' => $callback,
            'priority' => $priority,
            'accepted' => $acceptedArgs,
        ];

        return true;
    }
}

if (!function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void
    {
        /** @var list<array{callback: mixed, priority: int, accepted: int}> $listeners */
        $listeners = $GLOBALS['__bcc_vrl']['hooks'][$hook] ?? [];
        usort($listeners, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

        foreach ($listeners as $listener) {
            /** @var callable $callback */
            $callback = $listener['callback'];
            $callback(...array_slice($args, 0, $listener['accepted']));
        }
    }
}

if (!function_exists('add_filter')) {
    /** @param callable|array{0: class-string|object, 1: string} $callback */
    function add_filter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        unset($hook, $callback, $priority, $acceptedArgs);

        return true;
    }
}
