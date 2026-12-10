<?php

declare(strict_types=1);

if (!defined('BCC_TRUST_PATH')) {
    define('BCC_TRUST_PATH', dirname(__DIR__, 2) . '/');
}
if (!defined('BCC_TRUST_URL')) {
    define('BCC_TRUST_URL', 'https://cms.example/wp-content/plugins/bcc-trust/');
}
if (!defined('BCC_TRUST_VERSION')) {
    define('BCC_TRUST_VERSION', 'test');
}

final class BccAdminAssetsLog
{
    /** @var list<string> */
    public static array $styles = [];
    /** @var list<string> */
    public static array $scripts = [];
}

if (!function_exists('add_action')) {
    function add_action(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        return true;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }
}
if (!function_exists('wp_enqueue_style')) {
    /** @param list<string> $deps */
    function wp_enqueue_style(string $handle, string $src = '', array $deps = [], mixed $version = false, string $media = 'all'): void
    {
        BccAdminAssetsLog::$styles[] = $handle;
    }
}
if (!function_exists('wp_enqueue_script')) {
    /** @param list<string> $deps */
    function wp_enqueue_script(string $handle, string $src = '', array $deps = [], mixed $version = false, mixed $args = false): void
    {
        BccAdminAssetsLog::$scripts[] = $handle;
    }
}
if (!function_exists('wp_script_is')) {
    function wp_script_is(string $handle, string $status = 'enqueued'): bool
    {
        return false;
    }
}
if (!function_exists('wp_localize_script')) {
    /** @param array<string, mixed> $data */
    function wp_localize_script(string $handle, string $name, array $data): bool
    {
        return true;
    }
}
if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}
