<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\CronHealthSnapshot;
use BCC\Trust\Rank\Services\RankScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A job's "last success" is the time of its last run that did the work.
 *
 * Runs the real registration (every hook in includes/cron-hooks.php) and the
 * real RankScheduler; only the rank services behind it are scripted.
 */
#[CoversClass(CronHealthSnapshot::class)]
#[CoversClass(RankScheduler::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CronHeartbeatTest extends TestCase
{
    /** An old stamp, so "kept" and "written" can't be confused. */
    private const OLD = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/cron-heartbeat-stubs.php';
        RankScheduler::boot();
        CronHealthSnapshot::registerHeartbeats();
    }

    private static function stampBefore(string $hook): void
    {
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;
    }

    private static function stamp(string $hook): int
    {
        return (int) (\HeartbeatWorld::$options[$hook . '_last_success'] ?? 0);
    }

    private static function assertStamped(string $hook): void
    {
        self::assertGreaterThan(self::OLD, self::stamp($hook), $hook . ' is stamped');
    }

    private static function assertKept(string $hook): void
    {
        self::assertSame(self::OLD, self::stamp($hook), $hook . ' keeps its old stamp');
    }

    /** @return array<string, array{string, mixed}> */
    public static function rankJobs(): array
    {
        return [
            'tier snapshot' => [RankScheduler::EVENT_DAILY_TIER_SNAPSHOT, true],
            'confirmation'  => [RankScheduler::EVENT_CONFIRMATION_SWEEP, 0],
            'evaluate'      => [RankScheduler::EVENT_DAILY_EVALUATE, null],
            'poll close'    => [RankScheduler::EVENT_POLL_CLOSE_SWEEP, ['closed' => 0, 'inconclusive' => 0]],
            'stewardship'   => [RankScheduler::EVENT_STEWARDSHIP_SWEEP, true],
        ];
    }

    #[DataProvider('rankJobs')]
    public function testAFinishedRunIsStampedAlsoWithNothingToDo(string $hook, mixed $answer): void
    {
        self::stampBefore($hook);
        \HeartbeatWorld::$ending = $answer;

        do_action($hook);

        self::assertStamped($hook);
    }

    #[DataProvider('rankJobs')]
    public function testAFailedRunKeepsTheOldStampAndTheNextGoodRunIsStamped(string $hook, mixed $answer): void
    {
        self::stampBefore($hook);
        \HeartbeatWorld::$ending = new \RuntimeException('failed');

        do_action($hook);

        self::assertKept($hook);
        self::assertEqualsWithDelta(time(), \HeartbeatWorld::$options[$hook . '_last_failed_run'], 5, 'only the time');
        self::assertCount(1, \HeartbeatWorld::$logs, 'the job logs its failure once, as before');
        self::assertLessThanOrEqual(1, count(\HeartbeatWorld::$metrics));

        \HeartbeatWorld::$ending = $answer;
        do_action($hook);

        self::assertStamped($hook);
        self::assertArrayNotHasKey($hook . '_last_failed_run', \HeartbeatWorld::$options, 'a good run clears it');
    }

    public function testARunThatDidNotFinishTheDayKeepsTheOldStampWithoutALogLine(): void
    {
        // Another run holds the lock, or the rest follows in a continuation.
        self::stampBefore(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);
        \HeartbeatWorld::$ending = false;

        do_action(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);

        self::assertKept(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);
        self::assertArrayNotHasKey(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT . '_last_failed_run', \HeartbeatWorld::$options, 'not a failure');
        self::assertSame([], \HeartbeatWorld::$logs);
        self::assertSame([], \HeartbeatWorld::$metrics);
    }

    public function testTheLastPartOfASplitDayStampsTheDailyJob(): void
    {
        self::stampBefore(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);

        \HeartbeatWorld::$ending = false;
        do_action(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);
        do_action(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT_CONTINUE);
        self::assertKept(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);

        \HeartbeatWorld::$ending = true;
        do_action(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT_CONTINUE);
        self::assertStamped(RankScheduler::EVENT_DAILY_TIER_SNAPSHOT);
    }

    public function testAFinishedContinuationOfTheEvaluateJobStampsTheDailyJob(): void
    {
        self::stampBefore(RankScheduler::EVENT_DAILY_EVALUATE);

        do_action(RankScheduler::EVENT_DAILY_EVALUATE_CONTINUE);

        self::assertStamped(RankScheduler::EVENT_DAILY_EVALUATE);
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function continuations(): array
    {
        return [
            'tier snapshot' => [RankScheduler::EVENT_DAILY_TIER_SNAPSHOT_CONTINUE, RankScheduler::EVENT_DAILY_TIER_SNAPSHOT, true],
            'evaluate'      => [RankScheduler::EVENT_DAILY_EVALUATE_CONTINUE, RankScheduler::EVENT_DAILY_EVALUATE, null],
        ];
    }

    #[DataProvider('continuations')]
    public function testAFailedContinuationShowsOnTheDailyJobUntilTheDayIsDone(string $continue, string $daily, mixed $answer): void
    {
        \HeartbeatWorld::$ending = new \RuntimeException('failed');
        do_action($continue);
        self::assertArrayHasKey($daily . '_last_failed_run', \HeartbeatWorld::$options);
        self::assertArrayNotHasKey($continue . '_last_failed_run', \HeartbeatWorld::$options);

        \HeartbeatWorld::$ending = $answer;
        do_action($continue);
        self::assertArrayNotHasKey($daily . '_last_failed_run', \HeartbeatWorld::$options);
    }

    public function testASkipDoesNotClearAnEarlierFailure(): void
    {
        $hook = RankScheduler::EVENT_DAILY_TIER_SNAPSHOT;
        \HeartbeatWorld::$options[$hook . '_last_failed_run'] = self::OLD;
        \HeartbeatWorld::$ending = false;

        do_action($hook);

        self::assertSame(self::OLD, \HeartbeatWorld::$options[$hook . '_last_failed_run']);
    }

    public function testThePageGetsTheFailureAndReadsEveryStampAtOnce(): void
    {
        $hook = RankScheduler::EVENT_DAILY_TIER_SNAPSHOT;
        \HeartbeatWorld::$ending = new \RuntimeException('failed');
        do_action($hook);

        $crons = CronHealthSnapshot::contribute([])['crons'];

        self::assertSame('pending', $crons['jobs'][$hook]['state'], 'never a good run');
        self::assertEqualsWithDelta(0, $crons['jobs'][$hook]['last_failed_age_seconds'], 5);
        self::assertNull($crons['jobs'][RankScheduler::EVENT_DAILY_EVALUATE]['last_failed_age_seconds']);
        self::assertSame(1, $crons['summary']['last_run_failed']);

        self::assertCount(1, \HeartbeatWorld::$primed);
        self::assertCount(2 * count($crons['jobs']), \HeartbeatWorld::$primed[0]);
        self::assertContains($hook . '_last_success', \HeartbeatWorld::$primed[0]);
        self::assertContains($hook . '_last_failed_run', \HeartbeatWorld::$primed[0]);
    }

    public function testAFailedContinuationNeitherStampsNorBlocksTheDailyJob(): void
    {
        self::stampBefore(RankScheduler::EVENT_DAILY_EVALUATE);

        \HeartbeatWorld::$ending = new \RuntimeException('failed');
        do_action(RankScheduler::EVENT_DAILY_EVALUATE_CONTINUE);
        self::assertKept(RankScheduler::EVENT_DAILY_EVALUATE);

        \HeartbeatWorld::$ending = null;
        do_action(RankScheduler::EVENT_DAILY_EVALUATE);
        self::assertStamped(RankScheduler::EVENT_DAILY_EVALUATE);
    }

    /** A job fires hooks of its own; an error in one of their listeners is this job's failure. */
    #[DataProvider('rankJobs')]
    public function testAnErrorInsideAnotherHookStillKeepsTheJobsOldStamp(string $hook, mixed $answer): void
    {
        self::stampBefore($hook);
        self::stampBefore('bcc_trust_daily_cleanup');
        add_action('bcc_trust_poll_closed', static function (): void {
            throw new \RuntimeException('failed');
        });
        \HeartbeatWorld::$ending = static function (): void {
            do_action('bcc_trust_poll_closed');
        };

        do_action($hook);
        self::assertKept($hook);
        self::assertArrayHasKey($hook . '_last_failed_run', \HeartbeatWorld::$options);

        // The next job in the same request, and this job's next good run.
        do_action('bcc_trust_daily_cleanup');
        self::assertStamped('bcc_trust_daily_cleanup');
        \HeartbeatWorld::$ending = $answer;
        do_action($hook);
        self::assertStamped($hook);
    }

    public function testAnUnfinishedRunAfterAnErrorItGotOverKeepsTheOldStamp(): void
    {
        $hook = RankScheduler::EVENT_DAILY_TIER_SNAPSHOT;
        self::stampBefore($hook);
        add_action('bcc_trust_poll_closed', static function (): void {
            throw new \RuntimeException('failed');
        });
        \HeartbeatWorld::$ending = static function (): bool {
            try {
                do_action('bcc_trust_poll_closed');
            } catch (\RuntimeException) {
            }
            return false;
        };

        do_action($hook);

        self::assertKept($hook);
    }

    public function testAStewardshipRunThatCouldNotJudgeAnyCommunityKeepsTheOldStamp(): void
    {
        self::stampBefore(RankScheduler::EVENT_STEWARDSHIP_SWEEP);
        \HeartbeatWorld::$ending = false;

        do_action(RankScheduler::EVENT_STEWARDSHIP_SWEEP);

        self::assertKept(RankScheduler::EVENT_STEWARDSHIP_SWEEP);
        self::assertArrayHasKey(RankScheduler::EVENT_STEWARDSHIP_SWEEP . '_last_failed_run', \HeartbeatWorld::$options);
        self::assertSame([], \HeartbeatWorld::$logs, 'the sweep logs its own reason');
    }

    public function testAnotherJobInTheSameRequestIsStampedAsUsual(): void
    {
        self::stampBefore(RankScheduler::EVENT_POLL_CLOSE_SWEEP);
        self::stampBefore('bcc_trust_daily_cleanup');
        \HeartbeatWorld::$ending = new \RuntimeException('failed');

        do_action(RankScheduler::EVENT_POLL_CLOSE_SWEEP);
        do_action('bcc_trust_daily_cleanup');

        self::assertKept(RankScheduler::EVENT_POLL_CLOSE_SWEEP);
        self::assertStamped('bcc_trust_daily_cleanup');
    }

    public function testAHandlerThatThrowsIsNotStamped(): void
    {
        self::stampBefore('bcc_trust_daily_cleanup');
        add_action('bcc_trust_daily_cleanup', static function (): void {
            throw new \RuntimeException('failed');
        });

        try {
            do_action('bcc_trust_daily_cleanup');
            self::fail('the error gets out');
        } catch (\RuntimeException) {
        }

        self::assertKept('bcc_trust_daily_cleanup');
    }

    /**
     * One skip because another run does the work is fine; a job that only
     * ever skips turns Stale after two of its intervals.
     */
    public function testOneSkipStaysOkAndSkipAfterSkipTurnsStale(): void
    {
        $hook  = RankScheduler::EVENT_DAILY_TIER_SNAPSHOT;
        $hooks = [$hook => ['interval' => 'daily', 'description' => '']];
        self::stampBefore($hook);
        \HeartbeatWorld::$ending = false;

        $states = [];
        foreach ([1, 2, 3] as $day) {
            do_action($hook);
            $out = CronHealthSnapshot::evaluate(
                $hooks,
                [$hook => self::stamp($hook)],
                ['daily' => 86400],
                self::OLD + $day * 86400 + 60
            );
            $states[$day] = $out['jobs'][$hook]['state'];
        }

        self::assertSame([1 => 'ok', 2 => 'stale', 3 => 'stale'], $states);
    }

    public function testThePluginRegistersTheHeartbeatsOnInit(): void
    {
        self::assertStringContainsString(
            "add_action('init', [\\BCC\\Trust\\Core\\Services\\CronHealthSnapshot::class, 'registerHeartbeats'], 5);",
            (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php')
        );
    }
}
