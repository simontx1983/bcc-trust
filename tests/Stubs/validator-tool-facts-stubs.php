<?php

declare(strict_types=1);

namespace {
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int { return $GLOBALS['tool_fact_viewer'] ?? 11; }
    }
}
namespace BCC\Trust\Onchain\Services {
    /** Lower authority boundary; actual composition/repositories stay real. */
    final class PagePowerAccess
    {
        public static array $calls = [];
        public static array $contexts = [];
        public static bool $unavailable = false;
        public static function readForPairs(array $pairs): array
        {
            self::$calls[] = $pairs;
            if (self::$unavailable) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'fixture unavailable');
            }
            return ['pages' => [], 'published_pages' => [], 'contexts' => self::$contexts];
        }
    }
}
