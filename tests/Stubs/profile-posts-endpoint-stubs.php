<?php

declare(strict_types=1);

/**
 * What ProfilePostsEndpoint needs on top of profile-post-stubs.php: the REST
 * classes and the handle lookup. SUBPROCESS-ONLY, like that file.
 */

namespace {
    require_once __DIR__ . '/profile-post-stubs.php';

    final class WP_REST_Server
    {
        public const READABLE  = 'GET';
        public const CREATABLE = 'POST';
        public const DELETABLE = 'DELETE';
    }

    final class WP_REST_Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private array $params)
        {
        }

        public function get_param(string $name): mixed
        {
            return $this->params[$name] ?? null;
        }
    }

    /** @param array<string, mixed> $args */
    function register_rest_route(string $namespace, string $route, array $args): bool
    {
        $GLOBALS['__bcc_routes'][$namespace . $route] = $args;
        return true;
    }
}

namespace BCC\Trust\Core\Support {
    final class UserSlugResolver
    {
        public static function resolve(string $slug): int
        {
            return ['mara' => 11, 'cranky' => 12, 'reader' => 13][$slug] ?? 0;
        }
    }

    final class ReactionTypeRegistry
    {
        /** @return array<string, int|null> */
        public static function all(): array
        {
            return [];
        }
    }
}
