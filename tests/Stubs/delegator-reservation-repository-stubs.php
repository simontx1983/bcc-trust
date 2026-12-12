<?php

declare(strict_types=1);

namespace BCC\Core\Log {
    final class Logger { public static function error(string $message, array $context = []): void {} }
}
namespace {
    function wp_cache_delete(mixed $key, string $group = ''): bool { $GLOBALS['reservation_cache_deletes'][] = [$key, $group]; return true; }
}
