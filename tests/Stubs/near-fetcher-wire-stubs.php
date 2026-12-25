<?php

declare(strict_types=1);

/** Extend the existing real retry/breaker harness with the POST wire (NEAR, EVM, Solana). */
namespace {
    require_once __DIR__ . '/enumeration-real-transport-stubs.php';

    if (!function_exists('wp_remote_post')) {
        /** @return array{code: int, body: string, headers?: array<string, string>}|\WP_Error */
        function wp_remote_post(string $url, array $args = [])
        {
            return \BccWire::next($url);
        }
    }

    if (!function_exists('add_query_arg')) {
        /** @param array<string, string> $args */
        function add_query_arg(array $args, string $url): string
        {
            return $args === [] ? $url : $url . '?' . http_build_query($args);
        }
    }

    if (!function_exists('wp_cache_incr')) {
        /** Nothing counted yet: the caller then starts at 1. */
        function wp_cache_incr(string $key, int $offset = 1, string $group = ''): false
        {
            return false;
        }
    }
}
