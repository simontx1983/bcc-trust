<?php

/**
 * The onchain services on the clock of {@see litespeed-object-cache-stubs.php},
 * with options kept in memory. Load it in a separate process, after that file.
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

final class OnchainTestOptions
{
    /** @var array<string, mixed> */
    public static array $values = [];
}

function time(): int { return \LiteSpeedLikeCache::$now; }
function get_option(string $name, mixed $default = false): mixed { return OnchainTestOptions::$values[$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = true): bool { OnchainTestOptions::$values[$name] = $value; return true; }
