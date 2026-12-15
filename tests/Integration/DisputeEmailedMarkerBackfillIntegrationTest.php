<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The `dispute_emailed_marker_v1` backfill stamps every reporter-result email
 * that already carries a claim as settled, so the first reconcile after deploy
 * does not re-mail past reporters. The REAL migration runs against a REAL table
 * made by the real installer.
 */
#[Group('integration')]
#[Group('mariadb')]
final class DisputeEmailedMarkerBackfillIntegrationTest extends TestCase
{
    private string $disputes = '';

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        require_once dirname(__DIR__, 2) . '/includes/database/migration-runner.php';
        require_once dirname(__DIR__, 2) . '/includes/database/backfill-dispute-emailed-marker.php';

        if (method_exists($wpdb, 'clearFaultInjection')) {
            $wpdb->clearFaultInjection();
        }
        $this->disputes = DisputeRepository::disputes_table();
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        DisputeRepository::install();
        self::assertSame('', (string) $wpdb->last_error, 'the real installer must create the table');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        if (method_exists($wpdb, 'clearFaultInjection')) {
            $wpdb->clearFaultInjection();
        }
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        parent::tearDown();
    }

    private function insert(?string $notifiedAt, ?string $emailedAt, string $status = 'accepted'): int
    {
        global $wpdb;
        $n = $notifiedAt === null ? 'NULL' : "'{$notifiedAt}'";
        $e = $emailedAt === null ? 'NULL' : "'{$emailedAt}'";
        $ok = $wpdb->query(
            "INSERT INTO `{$this->disputes}`
                (vote_id, page_id, voter_id, reporter_id, status, adjudication_status, resolved_at, resolved_notified_at, resolved_emailed_at)
             VALUES (1, 1, 1, 7, '{$status}', 'completed', '2026-01-01 00:00:00', {$n}, {$e})"
        );
        self::assertNotFalse($ok, 'fixture row must insert: ' . $wpdb->last_error);
        return (int) $wpdb->get_var("SELECT MAX(id) FROM `{$this->disputes}`");
    }

    private function emailedAt(int $id): ?string
    {
        global $wpdb;
        $v = $wpdb->get_var("SELECT resolved_emailed_at FROM `{$this->disputes}` WHERE id = {$id}");
        return $v === null ? null : (string) $v;
    }

    public function testEveryClaimedRowIsStampedWithItsOwnClaimTime(): void
    {
        $a = $this->insert('2026-01-01 00:01:00', null);
        $b = $this->insert('2026-02-02 00:02:00', null, 'rejected');
        $c = $this->insert('2026-03-03 00:03:00', null, 'timeout_no_quorum');

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, \bcc_trust_backfill_dispute_emailed_marker());

        self::assertSame('2026-01-01 00:01:00', $this->emailedAt($a));
        self::assertSame('2026-02-02 00:02:00', $this->emailedAt($b));
        self::assertSame('2026-03-03 00:03:00', $this->emailedAt($c));
    }

    /** An unclaimed row is genuinely unsent: it stays NULL so the normal sweep still mails it. */
    public function testAnUnclaimedRowIsLeftUnsent(): void
    {
        $unclaimed = $this->insert(null, null);

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, \bcc_trust_backfill_dispute_emailed_marker());

        self::assertNull($this->emailedAt($unclaimed));
    }

    public function testAnAlreadySettledRowKeepsItsOwnTime(): void
    {
        $id = $this->insert('2026-01-01 00:01:00', '2026-01-05 05:05:05');

        \bcc_trust_backfill_dispute_emailed_marker();

        self::assertSame('2026-01-05 05:05:05', $this->emailedAt($id));
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $id = $this->insert('2026-01-01 00:01:00', null);
        \bcc_trust_backfill_dispute_emailed_marker();

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, \bcc_trust_backfill_dispute_emailed_marker());
        self::assertSame('2026-01-01 00:01:00', $this->emailedAt($id));
    }

    public function testAnEmptyTableIsComplete(): void
    {
        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, \bcc_trust_backfill_dispute_emailed_marker());
    }

    /** The batch cap reports MORE, not COMPLETE, and the next run resumes where it stopped. */
    public function testTheBatchCapResumesOnTheNextRun(): void
    {
        global $wpdb;
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->insert('2026-01-01 00:01:00', null);
        }
        self::assertCount(5, array_unique($ids), 'fixture rows must exist');

        // 2 rows per batch, 2 batches per run: 4 of 5 rows, so rows remain.
        self::assertSame(BCC_TRUST_MIGRATION_MORE, \bcc_trust_backfill_dispute_emailed_marker(2, 2));
        self::assertSame(
            1,
            (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$this->disputes}` WHERE resolved_emailed_at IS NULL")
        );

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, \bcc_trust_backfill_dispute_emailed_marker(2, 2));
        self::assertSame(
            0,
            (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$this->disputes}` WHERE resolved_emailed_at IS NULL")
        );
    }

    /** A schema that has not got the column yet fails closed, never "complete". */
    public function testAMissingColumnIsIncompleteNotComplete(): void
    {
        global $wpdb;
        $wpdb->query("ALTER TABLE `{$this->disputes}` DROP COLUMN resolved_emailed_at");
        self::assertSame('', (string) $wpdb->last_error, 'fixture must drop the column');

        self::assertSame(BCC_TRUST_MIGRATION_INCOMPLETE, \bcc_trust_backfill_dispute_emailed_marker());
    }

    /** A failed statement fails closed too. */
    public function testAFailedUpdateIsIncomplete(): void
    {
        global $wpdb;
        $this->insert('2026-01-01 00:01:00', null);
        $wpdb->failQueriesMatching = '/UPDATE `?' . preg_quote($this->disputes, '/') . '`?\s+SET resolved_emailed_at/';

        self::assertSame(BCC_TRUST_MIGRATION_INCOMPLETE, \bcc_trust_backfill_dispute_emailed_marker());
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'the fault must actually have hit the update');
    }

    // ── registration ─────────────────────────────────────────────────────

    public function testTheMigrationIsRegisteredWithTheDoneOptionTheSchedulerGateReads(): void
    {
        $entries = array_values(array_filter(
            \bcc_trust_pending_migrations(),
            static fn (array $m): bool => $m['id'] === 'dispute_emailed_marker_v1'
        ));

        self::assertCount(1, $entries);
        self::assertSame(DisputeRepository::EMAILED_MARKER_DONE_OPTION, $entries[0]['done_option']);
        self::assertSame('bcc_trust_backfill_dispute_emailed_marker', $entries[0]['callback']);
        self::assertStringContainsString(
            "require_once BCC_TRUST_PATH . 'includes/database/backfill-dispute-emailed-marker.php';",
            (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php'),
            'the callback is loaded, or the runner skips it forever and the scheduler gate never opens'
        );
    }
}
