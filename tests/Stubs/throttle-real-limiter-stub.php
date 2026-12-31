<?php

declare(strict_types=1);

/**
 * bcc-core's Throttle for the integration suite, which runs without bcc-core:
 * a caller with its own key goes straight to the real, database-backed
 * RateLimiter, as Throttle::allow() does. Load it in a separate process.
 */

namespace BCC\Core\Security;

final class Throttle
{
    public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
    {
        return \BCC\Trust\Core\Security\RateLimiter::allowByKey((string) $key, $limit, $window, $countDenied);
    }
}
