<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Disputes\Services\DisputeScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A member report's two emails keep their marks, and the reconcile job raises
 * no alarm about them.
 *
 * The marks have no "delivered" twin, so an old one is an email that went out,
 * not a stuck worker. Real queries on real tables, made by the real installer.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(DisputeScheduler::class)]
final class ReportMailMarkStaysIntegrationTest extends TestCase
{
    /** Years older than the job's cutoff of ten minutes. */
    private const SENT_AT = '2026-01-01 00:01:00';

    protected function setUp(): void
    {
        parent::setUp();
        if (!property_exists(Logger::class, 'lines')) {
            self::markTestSkipped('the integration Logger stub is not the one in play');
        }
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        if (method_exists($wpdb, 'clearFaultInjection')) {
            $wpdb->clearFaultInjection();
        }
        $this->dropTables();
        DisputeRepository::install();
        self::assertSame('', (string) $wpdb->last_error, 'the real installer must create the tables');

        update_option(DisputeRepository::EMAILED_MARKER_DONE_OPTION, time());
        Logger::reset();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        unset($GLOBALS['__bcc_test_options'][DisputeRepository::EMAILED_MARKER_DONE_OPTION]);
        parent::tearDown();
    }

    public function testAReportWhoseEmailsWentOutLongAgoRaisesNoAlarm(): void
    {
        $id = $this->reportWithBothEmailsSent();

        $this->releaseStuckClaims();

        self::assertSame([], $this->alarms());
        self::assertSame([self::SENT_AT, self::SENT_AT], $this->marks($id), 'both marks stay');
        self::assertFalse(
            UserReportRepository::markReportNotified($id, '2026-01-02 00:00:00'),
            'the reported member is not written to again'
        );
        self::assertFalse(
            UserReportRepository::markAdminReportNotified($id, '2026-01-02 00:00:00'),
            'the moderators are not written to again'
        );
    }

    /** Control: the alarm still rings for the email it is about, and counts only that one. */
    public function testAStuckDisputeResultEmailStillRaisesTheAlarm(): void
    {
        global $wpdb;
        $this->reportWithBothEmailsSent();
        $disputes = DisputeRepository::disputes_table();
        self::assertNotFalse($wpdb->query(
            "INSERT INTO `{$disputes}`
                (vote_id, page_id, voter_id, reporter_id, status, adjudication_status, resolved_at, resolved_notified_at)
             VALUES (1, 1, 1, 7, 'accepted', 'completed', '2026-01-01 00:00:00', '" . self::SENT_AT . "')"
        ), 'fixture row must insert: ' . $wpdb->last_error);

        $this->releaseStuckClaims();

        $alarms = $this->alarms();
        self::assertCount(1, $alarms);
        self::assertSame(['reporter_result_emails', 'cutoff'], array_keys($alarms[0]));
        self::assertSame(1, $alarms[0]['reporter_result_emails']);
        self::assertNull($wpdb->get_var("SELECT resolved_notified_at FROM `{$disputes}`"), 'released');
    }

    private function reportWithBothEmailsSent(): int
    {
        global $wpdb;
        $table = UserReportRepository::user_reports_table();
        self::assertNotFalse($wpdb->query(
            "INSERT INTO `{$table}` (reported_id, reporter_id, reason_key, reason_detail, status)
             VALUES (8, 7, 'spam', '', 'open')"
        ), 'fixture row must insert: ' . $wpdb->last_error);
        $id = (int) $wpdb->get_var("SELECT MAX(id) FROM `{$table}`");
        self::assertTrue(UserReportRepository::markReportNotified($id, self::SENT_AT));
        self::assertTrue(UserReportRepository::markAdminReportNotified($id, self::SENT_AT));
        return $id;
    }

    /** @return list<string|null> */
    private function marks(int $id): array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            'SELECT notified_at, admin_notified_at FROM `' . UserReportRepository::user_reports_table() . "` WHERE id = {$id}"
        );
        self::assertNotNull($row, 'row must exist');
        return [$row->notified_at, $row->admin_notified_at];
    }

    /** @return list<array<string, mixed>> */
    private function alarms(): array
    {
        return array_values(array_map(
            static fn (array $line): array => $line['context'],
            array_filter(
                Logger::$lines,
                static fn (array $line): bool => str_contains($line['message'], 'stuck_claims_released')
            )
        ));
    }

    private function releaseStuckClaims(): void
    {
        (new \ReflectionMethod(DisputeScheduler::class, 'releaseStuckClaims'))->invoke(null);
    }

    private function dropTables(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS `' . DisputeRepository::disputes_table() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
    }
}
