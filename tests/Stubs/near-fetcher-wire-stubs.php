<?php

declare(strict_types=1);

/** Extend the existing real retry/breaker harness with NEAR's POST wire. */
namespace {
    require_once __DIR__ . '/enumeration-real-transport-stubs.php';

    if (!function_exists('wp_remote_post')) {
        /** @return array{code: int, body: string, headers?: array<string, string>}|\WP_Error */
        function wp_remote_post(string $url, array $args = [])
        {
            return \BccWire::next($url);
        }
    }
}
