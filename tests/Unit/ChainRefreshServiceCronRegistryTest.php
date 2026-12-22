<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every job ChainRefreshService schedules is in the canonical cron registry,
 * with the interval it is actually scheduled at.
 *
 * `includes/cron-hooks.php` feeds the `bcc_expected_cron_hooks` drift
 * detector and uninstall.php. The three jobs below were scheduled and handled
 * but never listed, so a refresh job that went missing was invisible to the
 * detector and an uninstall left the events in the cron array.
 *
 * Source analysis, like RecurringCronIntervalCoverageTest: it reads the real
 * `$jobs` map out of ChainRefreshService::schedule_crons() and the real
 * registry, so neither side can drift from this test. It proves the two
 * lists agree; it does not run WordPress cron.
 */
final class ChainRefreshServiceCronRegistryTest extends TestCase
{
    /** @return array<string, string> hook => interval, as schedule_crons() schedules them */
    private static function scheduledJobs(): array
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Onchain/Services/ChainRefreshService.php');

        self::assertSame(
            1,
            preg_match('/function schedule_crons\(\): void\s*\{\s*\$jobs = \[(.*?)\];/s', $src, $block),
            'schedule_crons() must keep a literal $jobs map this test can read'
        );
        preg_match_all("/'(bcc_[a-z_]+)'\\s*=>\\s*'([a-z_0-9]+)'/", $block[1], $pairs, PREG_SET_ORDER);

        $jobs = [];
        foreach ($pairs as $pair) {
            $jobs[$pair[1]] = $pair[2];
        }
        // Anti-vacuity: the three known jobs, so an unreadable map cannot pass by being empty.
        self::assertGreaterThanOrEqual(3, count($jobs));

        return $jobs;
    }

    /** @return array{recurring: array<string, array{interval: string, description: string}>, cleanup_only: list<string>} */
    private static function registry(): array
    {
        /** @var array{recurring: array<string, array{interval: string, description: string}>, cleanup_only: list<string>} $lists */
        $lists = require dirname(__DIR__, 2) . '/includes/cron-hooks.php';

        return $lists;
    }

    public function testEveryScheduledJobIsDriftTrackedAtItsRealInterval(): void
    {
        $recurring = self::registry()['recurring'];

        foreach (self::scheduledJobs() as $hook => $interval) {
            self::assertArrayHasKey($hook, $recurring, "{$hook} is scheduled but not drift-tracked");
            self::assertSame($interval, $recurring[$hook]['interval'], "{$hook} is registered at a different interval than it is scheduled at");
        }
    }

    public function testTheThreeKnownJobsAreRead(): void
    {
        self::assertSame(
            [
                'bcc_refresh_validators'  => 'hourly',
                'bcc_refresh_collections' => 'every_4_hours',
                'bcc_index_validators'    => 'every_4_hours',
            ],
            self::scheduledJobs()
        );
    }

    /** uninstall.php clears array_keys(recurring) + cleanup_only, so a listed hook is cleared there. */
    public function testTheJobsAreNotAlsoCleanupOnly(): void
    {
        $cleanup = self::registry()['cleanup_only'];

        foreach (array_keys(self::scheduledJobs()) as $hook) {
            self::assertNotContains($hook, $cleanup, "{$hook} must not be both drift-tracked and cleanup-only");
        }
    }
}
