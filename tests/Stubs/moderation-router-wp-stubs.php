<?php

declare(strict_types=1);

/** The WordPress functions the moderation router calls before it draws a view. */

if (!function_exists('add_action')) {
    function add_action(string $hook, callable|string $callback, int $priority = 10, int $args = 1): void
    {
    }
}
if (!function_exists('current_user_can')) {
    function current_user_can(string $capability): bool
    {
        return true;
    }
}
if (!function_exists('check_admin_referer')) {
    function check_admin_referer(string $action): bool
    {
        return true;
    }
}
if (!function_exists('absint')) {
    function absint(mixed $value): int
    {
        return abs((int) $value);
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $value): string
    {
        return $value;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key(string $value): string
    {
        return $value;
    }
}
