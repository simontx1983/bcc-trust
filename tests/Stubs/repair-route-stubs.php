<?php
/**
 * In-namespace WP stubs for RepairRoutesTest. RepairService resolves
 * add_action / current_user_can / wp_verify_nonce / wp_die in its own
 * namespace first, so these intercept without WordPress loaded.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services\Admin;

final class RepairRouteStubState
{
    /** @var array<string, callable> */
    public static array $actions = [];
    public static bool $canManage = true;
    public static bool $nonceOk = true;
    /** @var array<string, mixed> what a handler left for the screen */
    public static array $transients = [];
}

/** A handler reached its redirect; without WordPress it would `exit` next. */
final class RepairRouteRedirected extends \RuntimeException
{
}

final class RepairRouteDied extends \RuntimeException
{
}

if (!function_exists(__NAMESPACE__ . '\\add_action')) {
    function add_action(string $hook, callable $cb, int $priority = 10, int $args = 1): bool
    {
        RepairRouteStubState::$actions[$hook] = $cb;
        return true;
    }
}

if (!function_exists(__NAMESPACE__ . '\\current_user_can')) {
    function current_user_can(string $cap): bool
    {
        return RepairRouteStubState::$canManage;
    }
}

if (!function_exists(__NAMESPACE__ . '\\wp_verify_nonce')) {
    /** @param mixed $nonce */
    function wp_verify_nonce($nonce, string $action): bool
    {
        return RepairRouteStubState::$nonceOk;
    }
}

if (!function_exists(__NAMESPACE__ . '\\wp_die')) {
    /** @return never */
    function wp_die(string $message): void
    {
        throw new RepairRouteDied($message);
    }
}

if (!function_exists(__NAMESPACE__ . '\\set_transient')) {
    function set_transient(string $name, mixed $value, int $ttl = 0): bool
    {
        RepairRouteStubState::$transients[$name] = $value;
        return true;
    }
}

if (!function_exists(__NAMESPACE__ . '\\get_current_user_id')) {
    function get_current_user_id(): int
    {
        return 1;
    }
}

if (!function_exists(__NAMESPACE__ . '\\admin_url')) {
    function admin_url(string $path = ''): string
    {
        return $path;
    }
}

if (!function_exists(__NAMESPACE__ . '\\wp_safe_redirect')) {
    /** @return never */
    function wp_safe_redirect(string $url): void
    {
        throw new RepairRouteRedirected($url);
    }
}
