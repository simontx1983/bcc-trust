<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Services\CronService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-324 — the retention of the retired post-view dedupe table. Nothing writes
 * to it any more, but what it holds still has to go in time.
 *
 * The user-facing privacy copy promises that the dedupe code "deletes itself
 * automatically within 48 hours". The cutoff alone does not decide that: a
 * row inserted just after one sweep is not examined until the next, so what
 * a reader actually experiences is
 *
 *     cutoff + sweep interval + cron drift
 *
 * ⭐ SO THIS SUITE PINS THAT ARITHMETIC, NOT THE CONSTANT. Asserting
 * `DEDUPE_MAX_AGE_SECONDS === 129600` would keep passing for a value that
 * breaks the promise the moment the cadence is added back in — which is
 * exactly how a cutoff of exactly 48h passed review once already. A test
 * that pins the number proves the number; only the inequality proves the
 * promise.
 */
#[CoversClass(PostReachRepository::class)]
// The stub file declares a global apply_filters(): in a shared process it
// would stay the run's apply_filters for every later suite.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PostViewDedupeRetentionTest extends TestCase
{
    /** What the user-facing privacy copy promises. Not ours to move. */
    private const PROMISED_SECONDS = 48 * 3600;

    /**
     * Allowance for WP-cron drift. WP-cron is request-triggered, so on a
     * quiet site an "hourly" job can fire appreciably late; this is the
     * lateness the window is required to absorb and still keep the promise.
     */
    private const DRIFT_ALLOWANCE_SECONDS = 6 * 3600;

    private const SWEEP_HOOK = 'bcc_trust_post_reach_dedupe_sweep';

    /** WP + BCC schedule slugs in seconds, for the ones this map can hold. */
    private const SCHEDULE_SECONDS = [
        'bcc_thirty_seconds' => 30,
        'bcc_one_minute'     => 60,
        'bcc_five_minutes'   => 300,
        'hourly'             => 3600,
        'twicedaily'         => 43200,
        'daily'              => 86400,
        'bcc_weekly'         => 604800,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/post-view-dedupe-retention-stubs.php';
    }

    /**
     * The promise, as a reader experiences it.
     */
    public function testDeletionFitsInsideThePromisedWindowWithRoomForCronDrift(): void
    {
        $worstCase = PostReachRepository::DEDUPE_MAX_AGE_SECONDS
            + self::sweepIntervalSeconds()
            + self::DRIFT_ALLOWANCE_SECONDS;

        self::assertLessThan(
            self::PROMISED_SECONDS,
            $worstCase,
            sprintf(
                'A dedupe row can survive %ds (cutoff %ds + sweep interval %ds + %ds drift '
                . 'allowance), but the privacy copy promises deletion within %ds. Lower '
                . 'DEDUPE_MAX_AGE_SECONDS, or change the copy — it is a published promise.',
                $worstCase,
                PostReachRepository::DEDUPE_MAX_AGE_SECONDS,
                self::sweepIntervalSeconds(),
                self::DRIFT_ALLOWANCE_SECONDS,
                self::PROMISED_SECONDS
            )
        );
    }

    /**
     * ⚠ ANTI-VACUITY. The test above is only worth having if it can fail, and
     * the value it has to reject is the one this PR replaced: a cutoff of
     * exactly the promised window. If this ever stops failing the property,
     * the inequality above has been loosened into decoration.
     */
    public function testTheOldCutoffOfExactlyTheWholeWindowWouldFailThatProperty(): void
    {
        $oldCutoff = 172800; // the previous DEDUPE_MAX_AGE_SECONDS, 48h exactly

        self::assertGreaterThanOrEqual(
            self::PROMISED_SECONDS,
            $oldCutoff + self::sweepIntervalSeconds() + self::DRIFT_ALLOWANCE_SECONDS,
            'The old 48h cutoff must still be rejected by this suite, or the check is vacuous.'
        );
    }

    /**
     * The schedule the arithmetic above depends on. Changing the sweep to a
     * slower cadence silently eats the headroom, so it fails here by name
     * rather than by a stale comment.
     */
    public function testTheSweepIsStillScheduledHourlyAsTheWindowAssumes(): void
    {
        self::assertSame(
            'hourly',
            CronService::ownedJobs()[self::SWEEP_HOOK] ?? null,
            'The dedupe sweep cadence is part of the retention promise. If it must change, '
            . 'DEDUPE_MAX_AGE_SECONDS has to move with it.'
        );
    }

    /** The sweep's real interval, read from the map rather than assumed. */
    private static function sweepIntervalSeconds(): int
    {
        $slug = CronService::ownedJobs()[self::SWEEP_HOOK] ?? null;

        self::assertIsString($slug, 'The dedupe sweep is not in CronService::ownedJobs().');
        self::assertArrayHasKey(
            $slug,
            self::SCHEDULE_SECONDS,
            sprintf('Unknown cron schedule slug "%s" — add it to SCHEDULE_SECONDS.', $slug)
        );

        return self::SCHEDULE_SECONDS[$slug];
    }
}
