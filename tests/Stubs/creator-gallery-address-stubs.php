<?php
/**
 * Stubs for CreatorGalleryAddressTest ONLY, required from setUp() after
 * creator-gallery-visibility-stubs.php: a route capture, and the values real
 * WordPress gives for the slugs under test.
 *
 * ⚠ SUBPROCESS-ONLY. The two sanitize tables are RECORDED values (WordPress
 * 7.1.4), not an implementation; each throws on an input nobody recorded.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_REST_Server', false)) {
        class WP_REST_Server
        {
            public const READABLE = 'GET';
        }
    }

    if (!function_exists('sanitize_text_field')) {
        /** The one thing about it that matters here: it drops percent octets. */
        function sanitize_text_field(string $value): string
        {
            return trim((string) preg_replace('/%[a-f0-9]{2}/i', '', $value));
        }
    }

    if (!function_exists('sanitize_key')) {
        function sanitize_key(string $key): string
        {
            return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
        }
    }
}

namespace BCC\Trust\Core\REST {
    /** @param array<string, mixed> $args */
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
    {
        unset($namespace, $override);
        $GLOBALS['__bcc_gallery']['routes'][$route] = $args;

        return true;
    }
}

namespace BCC\Trust\Core\Services {
    /** Slugs WordPress stores, each its own sanitize_title(). */
    const BCC_CREATOR_SLUGS = [
        'solana-%f0%9f%9a%80',
        '%d1%83%d0%b7%d0%b5%d0%bb-%d1%81%d1%82%d0%b5%d0%b9%d0%ba%d0%b8%d0%bd%d0%b3',
    ];

    function sanitize_title(string $title): string
    {
        foreach (BCC_CREATOR_SLUGS as $slug) {
            if ($title === $slug || $title === rawurldecode($slug)) {
                return $slug;
            }
        }
        $refused = [
            'solana%zz'      => 'solanazz',
            'solana%2fadmin' => 'solana%2fadmin',
            'solana/admin'   => 'solana-admin',
        ];

        return $refused[$title] ?? throw new \RuntimeException('No recorded sanitize_title() value for ' . $title);
    }

    function sanitize_title_for_query(string $title): string
    {
        $lower = strtolower($title);
        if (in_array($lower, BCC_CREATOR_SLUGS, true) || in_array($lower, ['solana', 'admin'], true)) {
            return $lower;
        }

        throw new \RuntimeException('No recorded sanitize_title_for_query() value for ' . $title);
    }
}
