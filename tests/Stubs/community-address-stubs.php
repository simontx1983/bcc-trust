<?php
/**
 * Stubs for CommunityAddressTest: the halls-cache Plugin double, a route
 * capture, and the values real WordPress gives for the slugs under test.
 *
 * SUBPROCESS-ONLY, as halls-cache-stubs.php is.
 *
 * ⚠ The two sanitize tables are RECORDED values (WordPress 7.1.4), not an
 * implementation, for the reason CardIdAddressabilityTest gives; each throws
 * on an input nobody recorded.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/halls-cache-stubs.php';

    if (!class_exists('WP_REST_Server', false)) {
        class WP_REST_Server
        {
            public const READABLE  = 'GET';
            public const CREATABLE = 'POST';
            public const DELETABLE = 'DELETE';
        }
    }

    if (!function_exists('sanitize_text_field')) {
        /** The one thing about it that matters here: it drops percent octets. */
        function sanitize_text_field(string $value): string
        {
            return trim((string) preg_replace('/%[a-f0-9]{2}/i', '', $value));
        }
    }
}

namespace BCC\Trust\Core\REST {
    /** @param array<string, mixed> $args */
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
    {
        unset($namespace, $override);
        $GLOBALS['__bcc_community_routes'][$route] = $args;

        return true;
    }
}

namespace BCC\Trust\Core\Services {
    /** Slugs WordPress stores, each its own sanitize_title(). */
    const BCC_COMMUNITY_SLUGS = [
        'Node_Runners'          => 'node_runners',
        'Solana 🚀'             => 'solana-%f0%9f%9a%80',
        'Узел Стейкинг'         => '%d1%83%d0%b7%d0%b5%d0%bb-%d1%81%d1%82%d0%b5%d0%b9%d0%ba%d0%b8%d0%bd%d0%b3',
        '_underscore first'     => '_underscore-first',
        'Holders: Bored Apes 🐵' => 'holders-bored-apes-%f0%9f%90%b5',
        'Delegators: 日本バリデータ' => 'delegators-%e6%97%a5%e6%9c%ac%e3%83%90%e3%83%aa%e3%83%87%e3%83%bc%e3%82%bf',
        'Cosmos Hall'           => 'cosmos-hall',
    ];

    function sanitize_title(string $title): string
    {
        foreach (BCC_COMMUNITY_SLUGS as $slug) {
            // Recorded: the stored slug and its decoded text both give the slug.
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
        if (in_array($lower, BCC_COMMUNITY_SLUGS, true) || in_array($lower, ['solana', 'admin'], true)) {
            return $lower;
        }

        throw new \RuntimeException('No recorded sanitize_title_for_query() value for ' . $title);
    }
}
