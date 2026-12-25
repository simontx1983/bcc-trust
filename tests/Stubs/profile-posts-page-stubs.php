<?php

declare(strict_types=1);

/** What ProfilePostsPage needs on top of onchain-admin-action-stubs.php. SUBPROCESS-ONLY. */

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['__bcc_options'][$name] ?? $default;
}

function update_option(string $name, mixed $value, ?bool $autoload = null): bool
{
    $GLOBALS['__bcc_options'][$name] = $value;
    return true;
}

function add_submenu_page(mixed ...$args): string
{
    $GLOBALS['__bcc_submenus'][] = $args;
    return 'hook';
}

if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . htmlspecialchars($action) . '">';
    }
}
if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }
}
if (!function_exists('esc_url')) {
    function esc_url(string $url): string
    {
        return $url;
    }
}
