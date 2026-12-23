<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Disputes\Services\DisputeScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The reporter-result email must not be sent again once it was delivered.
 *
 * `resolved_notified_at` is the claim marker. It used to double as the sent
 * marker, so the stuck-claim reset released EVERY completed dispute's claim
 * after the cutoff and the pending sweep re-enqueued each one, tick after tick.
 * `resolved_emailed_at` now records that the email is settled; the reset only
 * releases a claim that was never settled.
 *
 * The REAL queries run against a REAL table (created by the real installer), in
 * the order the scheduler runs them: reset, then the pending read.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(DisputeRepository::class)]
final class DisputeReporterEmailLoopIntegrationTest extends TestCase
{
    /** A cutoff in the future of every fixture claim, so all of them count as "old". */
    private const CUTOFF = '2030-01-01 00:00:00';

    private string $disputes = '';

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        if (method_exists($wpdb, 'clearFaultInjection')) {
            $wpdb->clearFaultInjection();
        }
        $this->disputes = DisputeRepository::disputes_table();

        // A fresh table from the REAL installer, so the column under test is
        // the one the migration path ships.
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . DisputeDecisionRepository::decisions_table() . '`');
        DisputeRepository::install();
        self::assertSame('', (string) $wpdb->last_error, 'the real installer must create the table');
        self::assertNotNull(
            $wpdb->get_var("SHOW COLUMNS FROM `{$this->disputes}` LIKE 'resolved_emailed_at'"),
            'the installer must create resolved_emailed_at'
        );

        unset($GLOBALS['__bcc_test_options'][DisputeRepository::EMAILED_MARKER_DONE_OPTION]);
        $GLOBALS['bcc_scheduled'] = [];
    }

    protected function tearDown(): void
    {
        global $wpdb;
        if (method_exists($wpdb, 'clearFaultInjection')) {
            $wpdb->clearFaultInjection();
        }
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . DisputeDecisionRepository::decisions_table() . '`');
        unset($GLOBALS['__bcc_test_options'][DisputeRepository::EMAILED_MARKER_DONE_OPTION]);
        $GLOBALS['bcc_scheduled'] = [];
        parent::tearDown();
    }

    private function insertDispute(?string $notifiedAt, ?string $emailedAt, string $status = 'accepted', string $adjudication = 'completed'): int
    {
        global $wpdb;
        $n = $notifiedAt === null ? 'NULL' : "'{$notifiedAt}'";
        $e = $emailedAt === null ? 'NULL' : "'{$emailedAt}'";
        $ok = $wpdb->query(
            "INSERT INTO `{$this->disputes}`
                (vote_id, page_id, voter_id, reporter_id, status, adjudication_status, resolved_at, resolved_notified_at, resolved_emailed_at)
             VALUES (1, 1, 1, 7, '{$status}', '{$adjudication}', '2026-01-01 00:00:00', {$n}, {$e})"
        );
        self::assertNotFalse($ok, 'fixture row must insert: ' . $wpdb->last_error);
        // The harness wpdb does not refresh insert_id after a raw query().
        $id = (int) $wpdb->get_var("SELECT MAX(id) FROM `{$this->disputes}`");
        self::assertSame($status, (string) $wpdb->get_var("SELECT status FROM `{$this->disputes}` WHERE id = {$id}"));
        return $id;
    }

    private function row(int $id): object
    {
        global $wpdb;
        $row = $wpdb->get_row("SELECT resolved_notified_at, resolved_emailed_at FROM `{$this->disputes}` WHERE id = {$id}");
        self::assertNotNull($row, 'row must exist');
        return $row;
    }

    /** @return list<int> */
    private function pendingIds(): array
    {
        return array_map(
            static fn (array $r): int => $r['dispute_id'],
            DisputeRepository::getPendingReporterResultEmails(self::CUTOFF, 100)
        );
    }

    /**
     * One scheduler tick's data work, in the scheduler's order: reset, then pending.
     *
     * @return array{released: int, pending: list<int>}
     */
    private function tick(): array
    {
        $released = DisputeRepository::resetStuckReporterResultClaims(self::CUTOFF);
        return ['released' => $released, 'pending' => $this->pendingIds()];
    }

    // ── the defect ───────────────────────────────────────────────────────

    /** ⭐ A delivered email is neither released nor re-selected, however many ticks pass. */
    public function testADeliveredEmailIsNotReleasedOrReselectedAfterTheCutoff(): void
    {
        $delivered = $this->insertDispute('2026-01-01 00:01:00', '2026-01-01 00:01:00');

        for ($i = 0; $i < 3; $i++) {
            $tick = $this->tick();
            self::assertSame(0, $tick['released'], "tick {$i}: a delivered claim must not be released");
            self::assertSame([], $tick['pending'], "tick {$i}: a delivered email must not be re-selected");
        }

        $row = $this->row($delivered);
        self::assertSame('2026-01-01 00:01:00', $row->resolved_notified_at);
        self::assertSame('2026-01-01 00:01:00', $row->resolved_emailed_at);
    }

    /** A claim whose worker died before settling is released, then selected exactly once. */
    public function testAClaimedButUnsentRowIsReleasedAndReselectedExactlyOnce(): void
    {
        $stuck = $this->insertDispute('2026-01-01 00:01:00', null);

        $first = $this->tick();
        self::assertSame(1, $first['released']);
        self::assertSame([$stuck], $first['pending'], 'the released row is selected for a resend');
        self::assertNull($this->row($stuck)->resolved_notified_at);

        // The resend: claim, then settle after the mail went out.
        self::assertTrue(DisputeRepository::markResolvedNotified($stuck, '2026-01-02 00:00:00'));
        self::assertTrue(DisputeRepository::markResolvedEmailed($stuck, '2026-01-02 00:00:00'));

        for ($i = 0; $i < 3; $i++) {
            $tick = $this->tick();
            self::assertSame(0, $tick['released'], "tick {$i}: the settled row must stay put");
            self::assertSame([], $tick['pending'], "tick {$i}: the settled row must not be sent a third time");
        }
    }

    /** A failed send clears its own claim and is retried; it is never settled. */
    public function testAFailedSendIsRetriedAndNeverSettled(): void
    {
        $id = $this->insertDispute(null, null);

        self::assertTrue(DisputeRepository::markResolvedNotified($id, '2026-01-02 00:00:00'));
        self::assertTrue(DisputeRepository::clearResolvedNotified($id, '2026-01-02 00:00:00'));

        self::assertNull($this->row($id)->resolved_emailed_at);
        self::assertSame([$id], $this->pendingIds());
    }

    /** No address to send to: settled, so it is not released and re-claimed forever. */
    public function testARowWithNoRecipientIsSettledAndLeftAlone(): void
    {
        $id = $this->insertDispute(null, null);
        self::assertTrue(DisputeRepository::markResolvedNotified($id, '2026-01-02 00:00:00'));
        self::assertTrue(DisputeRepository::markResolvedEmailed($id, '2026-01-02 00:00:00'));

        $tick = $this->tick();

        self::assertSame(0, $tick['released']);
        self::assertSame([], $tick['pending']);
    }

    // ── claim and settle guards ──────────────────────────────────────────

    public function testASettledRowCanNeverBeClaimedAgain(): void
    {
        $id = $this->insertDispute(null, '2026-01-01 00:00:00');

        self::assertFalse(DisputeRepository::markResolvedNotified($id, '2026-01-03 00:00:00'));
        self::assertNull($this->row($id)->resolved_notified_at);
        self::assertSame([], $this->pendingIds(), 'a settled row is never pending, even with no claim on it');
    }

    public function testSettlingIsScopedToTheWorkersOwnClaim(): void
    {
        $id = $this->insertDispute('2026-01-02 00:00:00', null);

        self::assertFalse(
            DisputeRepository::markResolvedEmailed($id, '2026-01-01 00:00:00'),
            'a worker whose claim was released must not stamp a row another worker owns'
        );
        self::assertNull($this->row($id)->resolved_emailed_at);
        self::assertTrue(DisputeRepository::markResolvedEmailed($id, '2026-01-02 00:00:00'));
        self::assertFalse(DisputeRepository::markResolvedEmailed($id, '2026-01-02 00:00:00'), 'settling twice changes nothing');
    }

    public function testOnlyCompletedTerminalDisputesAreReleased(): void
    {
        $inFlight  = $this->insertDispute('2026-01-01 00:01:00', null, 'accepted', 'pending');
        $dismissed = $this->insertDispute('2026-01-01 00:01:00', null, 'dismissed', 'completed');

        $released = DisputeRepository::resetStuckReporterResultClaims(self::CUTOFF);

        self::assertSame(0, $released);
        self::assertNotNull($this->row($inFlight)->resolved_notified_at);
        self::assertNotNull($this->row($dismissed)->resolved_notified_at);
    }

    public function testAClaimNewerThanTheCutoffIsLeftAlone(): void
    {
        $id = $this->insertDispute('2026-01-01 00:01:00', null);

        self::assertSame(0, DisputeRepository::resetStuckReporterResultClaims('2026-01-01 00:00:00'));
        self::assertNotNull($this->row($id)->resolved_notified_at);
    }

    // ── bounded ──────────────────────────────────────────────────────────

    public function testTheResetReleasesAtMostTheLimitPerCall(): void
    {
        global $wpdb;
        $extra  = 3;
        $total  = DisputeRepository::STUCK_CLAIM_RESET_LIMIT + $extra;
        $values = [];
        for ($i = 0; $i < $total; $i++) {
            $values[] = "(1, 1, 1, 7, 'accepted', 'completed', '2026-01-01 00:00:00', '2026-01-01 00:01:00', NULL)";
        }
        $wpdb->query(
            "INSERT INTO `{$this->disputes}`
                (vote_id, page_id, voter_id, reporter_id, status, adjudication_status, resolved_at, resolved_notified_at, resolved_emailed_at)
             VALUES " . implode(',', $values)
        );
        self::assertSame(
            $total,
            (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$this->disputes}` WHERE resolved_notified_at IS NOT NULL"),
            'fixture rows must exist'
        );

        $first  = DisputeRepository::resetStuckReporterResultClaims(self::CUTOFF);
        $second = DisputeRepository::resetStuckReporterResultClaims(self::CUTOFF);

        self::assertSame(DisputeRepository::STUCK_CLAIM_RESET_LIMIT, $first);
        self::assertSame($extra, $second, 'the remainder is released on the next call');
    }

    // ── the column reaches an existing table ─────────────────────────────

    /** A table installed before this change gains the column, with its rows intact. */
    public function testTheInstallerAddsTheColumnToAnExistingTableAndKeepsItsRows(): void
    {
        global $wpdb;
        $id = $this->insertDispute('2026-01-01 00:01:00', null);
        $wpdb->query("ALTER TABLE `{$this->disputes}` DROP COLUMN resolved_emailed_at");
        self::assertNull(
            $wpdb->get_var("SHOW COLUMNS FROM `{$this->disputes}` LIKE 'resolved_emailed_at'"),
            'fixture must model the pre-change table'
        );

        DisputeRepository::install();
        DisputeRepository::install(); // idempotent on a second pass

        self::assertNotNull($wpdb->get_var("SHOW COLUMNS FROM `{$this->disputes}` LIKE 'resolved_emailed_at'"));
        $row = $this->row($id);
        self::assertSame('2026-01-01 00:01:00', $row->resolved_notified_at, 'existing claims survive');
        self::assertNull($row->resolved_emailed_at, 'the new column starts empty; the backfill stamps it');
    }

    // ── the deploy window ────────────────────────────────────────────────

    public function testTheSchedulerHoldsTheResetUntilTheBackfillIsDone(): void
    {
        $stuck = $this->insertDispute('2026-01-01 00:01:00', null);

        // The scheduler's cutoff is "now - 10 minutes"; the fixture claim is years old.
        $this->invokeScheduler('releaseStuckClaims');
        self::assertNotNull($this->row($stuck)->resolved_notified_at, 'held: nothing is released before the backfill');

        update_option(DisputeRepository::EMAILED_MARKER_DONE_OPTION, time());
        $this->invokeScheduler('releaseStuckClaims');
        self::assertNull($this->row($stuck)->resolved_notified_at, 'released once the backfill is done');
    }

    public function testTheSchedulerHoldsThePendingSweepUntilTheBackfillIsDone(): void
    {
        $unsent = $this->insertDispute(null, null);

        $this->invokeScheduler('reconcilePendingReporterResultEmails');
        self::assertSame([], $GLOBALS['bcc_scheduled'], 'held: nothing is enqueued before the backfill');

        update_option(DisputeRepository::EMAILED_MARKER_DONE_OPTION, time());
        $this->invokeScheduler('reconcilePendingReporterResultEmails');

        $hooks = array_values(array_filter(
            $GLOBALS['bcc_scheduled'],
            static fn (array $e): bool => $e['hook'] === 'bcc_disputes_email_reporter_result'
        ));
        self::assertCount(1, $hooks);
        self::assertSame($unsent, $hooks[0]['args'][0]);
    }

    private function invokeScheduler(string $method): void
    {
        $m = new \ReflectionMethod(DisputeScheduler::class, $method);
        $m->invoke(null);
    }
}
