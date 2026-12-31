<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\CronHealthSnapshot;
use BCC\Trust\Core\Services\PageReadModelSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The jobs outside the rank group that know they skipped or failed: such a
 * run is no success on System Health.
 *
 * Runs the real callbacks: PageReadModelSync::register(), and the
 * registrations in bcc-trust.php, taken from the file as they stand there.
 */
#[CoversClass(CronHealthSnapshot::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CronHeartbeatOtherJobsTest extends TestCase
{
    private const OLD = 1000;

    private const DECAY     = 'bcc_trust_daily_attestation_decay';
    private const PROVISION = 'bcc_gated_group_provision';
    private const CHAIN_LOG = 'bcc_validator_relationship_log_health';
    private const PURGE     = 'bcc_validator_step_up_purge';
    private const HELIUS    = 'bcc_helius_dedupe_sweep';

    /** How each registration starts in bcc-trust.php. */
    private const REGISTRATIONS = [
        'add_action(\BCC\Trust\Core\Integration\PeepSoUpkeep::CRON_HOOK,',
        "add_action('bcc_trust_weekly_digest',",
        "add_action('" . self::PROVISION . "',",
        "add_action('" . self::DECAY . "',",
        'add_action(\BCC\Trust\Onchain\Services\RelationshipLogHealthCheck::HOOK,',
        "add_action('" . self::PURGE . "',",
        "add_action('" . self::HELIUS . "',",
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/cron-heartbeat-stubs.php';
        require_once __DIR__ . '/../Stubs/cron-heartbeat-jobs-stubs.php';
        defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
        $GLOBALS['wpdb'] = new \JobsWpdb();

        PageReadModelSync::register();
        $boot = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php'));
        foreach (self::REGISTRATIONS as $start) {
            self::assertSame(1, substr_count($boot, "\n" . $start), $start);
            eval(self::statement($boot, $start));
        }
        CronHealthSnapshot::registerHeartbeats();
    }

    /** One top-level statement of bcc-trust.php, from $start to its closing `);`. */
    private static function statement(string $boot, string $start): string
    {
        $code = '';
        foreach (explode("\n", substr($boot, (int) strpos($boot, "\n" . $start) + 1)) as $line) {
            $code .= $line . "\n";
            if (!str_starts_with($line, ' ') && str_ends_with($line, ');')) {
                break;
            }
        }
        return $code;
    }

    private static function assertStamped(string $hook): void
    {
        self::assertGreaterThan(self::OLD, (int) (\HeartbeatWorld::$options[$hook . '_last_success'] ?? 0), $hook . ' is stamped');
        self::assertArrayNotHasKey($hook . '_last_failed_run', \HeartbeatWorld::$options);
    }

    private static function assertKept(string $hook, bool $failed): void
    {
        self::assertSame(self::OLD, \HeartbeatWorld::$options[$hook . '_last_success'] ?? null, $hook . ' keeps its old stamp');
        self::assertSame($failed, isset(\HeartbeatWorld::$options[$hook . '_last_failed_run']), 'last run failed');
    }

    /** @return array<string, mixed> */
    private static function decay(string $status, int $failed = 0): array
    {
        return ['status' => $status, 'processed' => 5, 'failed' => $failed, 'reached_end' => $status === 'ok'];
    }

    /**
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private static function provision(bool $available, array $errors = [], int $contended = 0): array
    {
        return ['created' => 0, 'skipped' => 0, 'failed' => count($errors), 'contended' => $contended, 'errors' => $errors, 'available' => $available];
    }

    // ── the daily page sync ─────────────────────────────────────────

    public function testADailySyncWhosePageListFailedIsAFailedRunUntilTheNextGoodOne(): void
    {
        $hook = 'bcc_trust_daily_maintenance';
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;

        \HeartbeatWorld::$ending = ['synced' => 200, 'list_read' => false]; // a later part of the list
        do_action($hook);
        self::assertKept($hook, failed: true);
        self::assertCount(0, \HeartbeatWorld::$logs, 'the sync wrote its own line');

        \HeartbeatWorld::$ending = ['synced' => 0, 'list_read' => true]; // no pages at all
        do_action($hook);
        self::assertStamped($hook);
    }

    /** The first sync after activation is the same job under another hook. */
    public function testTheFirstSyncReportsAnUnreadableListUnderTheDailyJob(): void
    {
        $hook = 'bcc_trust_daily_maintenance';
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;
        \HeartbeatWorld::$ending = ['synced' => 0, 'list_read' => false];

        do_action('bcc_trust_initial_read_model_sync');

        self::assertKept($hook, failed: true);
    }

    // ── another run holds the lock ──────────────────────────────────

    /** @return array<string, array{string, mixed, int}> hook, a good ending, log lines of a skip */
    public static function lockJobs(): array
    {
        return [
            'PeepSo upkeep'    => ['bcc_trust_peepso_upkeep', null, 0],
            'daily read model' => ['bcc_trust_daily_maintenance', ['synced' => 3, 'list_read' => true], 0],
            'read model queue' => ['bcc_trust_deferred_rm_sync', null, 0],
            'weekly digest'    => ['bcc_trust_weekly_digest', null, 1], // its own line, as before
        ];
    }

    #[DataProvider('lockJobs')]
    public function testASkipBecauseOfTheLockKeepsTheOldStampAndIsNoFailure(string $hook, mixed $answer, int $logs): void
    {
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;
        \HeartbeatWorld::$ending = $answer;

        \JobsWorld::$lockFree = false;
        do_action($hook);
        self::assertKept($hook, failed: false);
        self::assertCount($logs, \HeartbeatWorld::$logs);

        \JobsWorld::$lockFree = true;
        do_action($hook);
        self::assertStamped($hook);
    }

    public function testADigestSwitchedOffIsAGoodRunEvenWhileTheLockIsHeld(): void
    {
        \HeartbeatWorld::$options['bcc_digest_settings'] = ['enabled' => false];
        \JobsWorld::$lockFree = false;

        do_action('bcc_trust_weekly_digest');

        self::assertStamped('bcc_trust_weekly_digest');
    }

    // ── the callbacks in bcc-trust.php ──────────────────────────────

    /** @return array<string, array{string, mixed}> */
    public static function goodRuns(): array
    {
        return [
            'decay'                            => [self::DECAY, self::decay('ok')],
            'decay, single targets failed'     => [self::DECAY, self::decay('ok', 3)],
            'decay, goes on tomorrow'          => [self::DECAY, ['reached_end' => false] + self::decay('ok')],
            'provisioning, nothing asked'      => [self::PROVISION, self::provision(true)],
            'provisioning, single rows'        => [self::PROVISION, self::provision(true, ['collection 1: x (y)'], 2)],
            'relationship log verified'        => [self::CHAIN_LOG, ['status' => 'ok']],
            'relationship log, no anchor'      => [self::CHAIN_LOG, ['status' => 'warning']],
            'relationship log found broken'    => [self::CHAIN_LOG, ['status' => 'broken']],
            'step-up purge, nothing to delete' => [self::PURGE, 0],
        ];
    }

    #[DataProvider('goodRuns')]
    public function testARunThatDidItsWorkIsStamped(string $hook, mixed $answer): void
    {
        \HeartbeatWorld::$ending = $answer;

        do_action($hook);

        self::assertStamped($hook);
    }

    public function testADecayRunSkippedByTheLockKeepsTheOldStampAndIsNoFailure(): void
    {
        \HeartbeatWorld::$options[self::DECAY . '_last_success'] = self::OLD;
        \HeartbeatWorld::$ending = self::decay('locked');

        do_action(self::DECAY);

        self::assertKept(self::DECAY, failed: false);
        self::assertSame([], \HeartbeatWorld::$logs);
    }

    /** @return array<string, array{string, mixed, mixed}> hook, the bad ending (null = an error), a good one */
    public static function failedRuns(): array
    {
        return [
            'decay, list not readable'      => [self::DECAY, self::decay('read_failed'), self::decay('ok')],
            'decay, error'                  => [self::DECAY, null, self::decay('ok')],
            'provisioning, queue not read'  => [self::PROVISION, self::provision(false, ['unreadable']), self::provision(true)],
            'relationship log not finished' => [self::CHAIN_LOG, ['status' => 'incomplete'], ['status' => 'ok']],
            'relationship log, error'       => [self::CHAIN_LOG, null, ['status' => 'ok']],
            'step-up purge, error'          => [self::PURGE, null, 0],
        ];
    }

    #[DataProvider('failedRuns')]
    public function testAFailedRunKeepsTheOldStampUntilTheNextGoodRun(string $hook, mixed $bad, mixed $good): void
    {
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;
        \HeartbeatWorld::$ending = $bad ?? new \RuntimeException('failed');

        do_action($hook);

        self::assertKept($hook, failed: true);
        self::assertCount($bad === null ? 1 : 0, \HeartbeatWorld::$logs, 'the callback logs only a caught error, as before');

        \HeartbeatWorld::$ending = $good;
        do_action($hook);
        self::assertStamped($hook);
    }

    /** An error in a listener of another hook leaves that hook on WordPress' stack. */
    #[DataProvider('failedRuns')]
    public function testTheSameAfterAnErrorInsideAnotherHook(string $hook, mixed $bad, mixed $good): void
    {
        self::assertSkipOrFailureSurvivesANestedError($hook, $bad, failed: true);
    }

    public function testADecaySkipAfterAnErrorInsideAnotherHook(): void
    {
        self::assertSkipOrFailureSurvivesANestedError(self::DECAY, self::decay('locked'), failed: false);
    }

    private static function assertSkipOrFailureSurvivesANestedError(string $hook, mixed $bad, bool $failed): void
    {
        \HeartbeatWorld::$options[$hook . '_last_success'] = self::OLD;
        add_action('a_hook_the_job_fires', static function (): void {
            throw new \RuntimeException('failed');
        });
        \HeartbeatWorld::$ending = static function () use ($bad): mixed {
            try {
                do_action('a_hook_the_job_fires');
            } catch (\RuntimeException $e) {
                return $bad ?? throw $e;
            }
            return null;
        };

        do_action($hook);

        self::assertKept($hook, $failed);
    }

    // ── Helius: the stored size of the table ────────────────────────

    public function testAHeliusSizeThatCannotBeReadIsNotStoredAsZero(): void
    {
        $size = 'bcc_helius_dedupe_size';

        \JobsWorld::$rows = null;
        do_action(self::HELIUS);
        self::assertArrayNotHasKey($size, \HeartbeatWorld::$options, 'no size known: the next run counts again');

        \HeartbeatWorld::$options[$size] = 50000; // over the cap, so the sweep counts
        do_action(self::HELIUS);
        self::assertSame(50000, \HeartbeatWorld::$options[$size], 'the old size stays');

        \JobsWorld::$rows = 7;
        do_action(self::HELIUS);
        self::assertSame(7, \HeartbeatWorld::$options[$size]);
    }
}
