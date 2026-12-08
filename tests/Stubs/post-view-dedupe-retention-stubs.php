<?php
/**
 * Stubs for PostViewDedupeRetentionTest.
 *
 * `CronService::ownedJobs()` runs its map through `apply_filters()` so a site
 * can opt out of a job. The test reads the real map, so the filter only has
 * to exist and be transparent. Guarded with `function_exists()` because many
 * suites declare this and PHPUnit shares one process.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('apply_filters')) {
        /**
         * @param  mixed $value
         * @param  mixed ...$args
         * @return mixed
         */
        function apply_filters(string $hook, $value, ...$args)
        {
            return $value;
        }
    }
}
