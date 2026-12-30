<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Disputes\Services\DisputeNotificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The reporter-result email handler records the right marker at each outcome.
 *
 * Claim before send (resolved_notified_at); settled only after the mail is out,
 * or when there is nobody to send to (resolved_emailed_at). A failed send is
 * never settled, so Action Scheduler's retry and the reconcile sweep still
 * deliver it. The REAL handler runs against a REAL table; only get_userdata()
 * and wp_mail() are stubbed (tests/Stubs/dispute-reporter-email-stubs.php).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DisputeReporterEmailSendIntegrationTest extends TestCase
{
    private const REPORTER = 7;

    private string $disputes = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/dispute-reporter-email-stubs.php';
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $this->disputes = DisputeRepository::disputes_table();
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . DisputeDecisionRepository::decisions_table() . '`');
        DisputeRepository::install();
        self::assertSame('', (string) $wpdb->last_error, 'the real installer must create the table');

        $GLOBALS['__bcc_users']   = [self::REPORTER => 'reporter@example.test', 8 => ''];
        $GLOBALS['__bcc_mail']    = [];
        $GLOBALS['__bcc_mail_ok'] = true;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS `{$this->disputes}`");
        $wpdb->query('DROP TABLE IF EXISTS `' . UserReportRepository::user_reports_table() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . DisputeDecisionRepository::decisions_table() . '`');
        parent::tearDown();
    }

    private function insertCompleted(int $reporterId = self::REPORTER, string $status = 'accepted'): int
    {
        global $wpdb;
        $ok = $wpdb->query(
            "INSERT INTO `{$this->disputes}` (vote_id, page_id, voter_id, reporter_id, status, adjudication_status, resolved_at)
             VALUES (1, 1, 1, {$reporterId}, '{$status}', 'completed', '2026-01-01 00:00:00')"
        );
        self::assertNotFalse($ok, 'fixture row must insert: ' . $wpdb->last_error);

        return (int) $wpdb->get_var("SELECT MAX(id) FROM `{$this->disputes}`");
    }

    private function row(int $id): object
    {
        global $wpdb;
        $row = $wpdb->get_row("SELECT resolved_notified_at, resolved_emailed_at FROM `{$this->disputes}` WHERE id = {$id}");
        self::assertNotNull($row);

        return $row;
    }

    /** @return list<int> */
    private function pendingIds(): array
    {
        return array_map(
            static fn (array $r): int => $r['dispute_id'],
            DisputeRepository::getPendingReporterResultEmails('2030-01-01 00:00:00', 100)
        );
    }

    public function testADeliveredEmailIsClaimedAndSettledAndNeverPendingAgain(): void
    {
        $id = $this->insertCompleted();

        DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'accepted');

        self::assertCount(1, $GLOBALS['__bcc_mail']);
        self::assertSame('reporter@example.test', $GLOBALS['__bcc_mail'][0]['to']);
        $row = $this->row($id);
        self::assertNotNull($row->resolved_notified_at);
        self::assertSame($row->resolved_notified_at, $row->resolved_emailed_at, 'settled with the claim it sent under');
        self::assertSame([], $this->pendingIds());
        // Even after the stuck-claim cutoff passes.
        self::assertSame(0, DisputeRepository::resetStuckReporterResultClaims('2030-01-01 00:00:00'));
        self::assertSame([], $this->pendingIds());
    }

    /** The stored page tells a review of a member from a page. */
    public function testBothResultMailsNameWhatTheDisputeIsAbout(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_users'][9] = 'voter@example.test';
        $review = MemberSelfPageService::selfPageId(self::REPORTER);

        foreach ([[1, 'your page', 'A page owner'], [$review, 'your profile', 'The member you reviewed']] as [$pageId, $yours, $who]) {
            $GLOBALS['__bcc_mail'] = [];
            $id                    = $this->insertCompleted(self::REPORTER, 'rejected');
            $wpdb->query("UPDATE `{$this->disputes}` SET page_id = {$pageId}, vote_id = {$id} WHERE id = {$id}");
            self::assertNotFalse($wpdb->insert(DisputeDecisionRepository::decisions_table(), [
                'dispute_id' => $id, 'decided_by' => 1, 'decided_at' => '2026-01-01 00:00:00', 'decision' => 'rejected', 'vote_outcome' => 'failed',
            ]), $wpdb->last_error);

            DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'rejected');
            DisputeNotificationService::emailVoterResult($id, 9, 'rejected', $pageId);

            self::assertCount(2, $GLOBALS['__bcc_mail']);
            self::assertStringContainsString("The downvote stays on {$yours}.", $GLOBALS['__bcc_mail'][0]['message']);
            self::assertStringContainsString("{$who} disputed a downvote you gave.", $GLOBALS['__bcc_mail'][1]['message']);
        }
    }

    /** The page comes with the job: a dispute that can't be read costs the writer no mail. */
    public function testTheWriterIsToldEvenWhenTheDisputeCannotBeRead(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_users'][9] = 'voter@example.test';
        $wpdb->query("DROP TABLE `{$this->disputes}`");
        $review = MemberSelfPageService::selfPageId(self::REPORTER);

        DisputeNotificationService::emailVoterDisputeOpened(1, 9, $review);
        DisputeNotificationService::emailVoterResult(1, 9, 'rejected', $review);

        self::assertCount(2, $GLOBALS['__bcc_mail'], 'each of the two once');
        foreach ($GLOBALS['__bcc_mail'] as $mail) {
            self::assertStringContainsString('The member you reviewed disputed a downvote you gave.', $mail['message']);
        }
    }

    /** @return array<string, array{string, int, int}> status, mails to the writer, mails to staff */
    public static function statuses(): array
    {
        return [
            'being voted on'     => ['reviewing', 1, 0],
            'waiting for staff'  => ['awaiting_staff', 1, 1],
            'ended by deletion'  => ['dismissed', 0, 0],
            'decided'            => ['rejected', 0, 0],
        ];
    }

    /** The mails go out a little later, and the writer can end the dispute at any moment. */
    #[DataProvider('statuses')]
    public function testNobodyIsAskedAboutADisputeThatHasEnded(string $status, int $writer, int $staff): void
    {
        $GLOBALS['__bcc_users'][9] = 'voter@example.test';
        $id                        = $this->insertCompleted(self::REPORTER, $status);

        DisputeNotificationService::emailVoterDisputeOpened($id, 9, 1);
        self::assertCount($writer, $GLOBALS['__bcc_mail']);

        $GLOBALS['__bcc_mail'] = [];
        DisputeNotificationService::emailStaffWaiting($id);
        self::assertCount($staff, $GLOBALS['__bcc_mail']);
    }

    public function testStaffAreToldEvenWhenTheDisputeCannotBeRead(): void
    {
        $GLOBALS['wpdb']->query("DROP TABLE `{$this->disputes}`");

        DisputeNotificationService::emailStaffWaiting(1);

        self::assertCount(1, $GLOBALS['__bcc_mail']);
    }

    public function testASecondDeliveryOfTheSameHookSendsNothing(): void
    {
        $id = $this->insertCompleted();

        DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'accepted');
        DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'accepted');

        self::assertCount(1, $GLOBALS['__bcc_mail'], 'exactly one email, however many times the hook fires');
    }

    public function testAFailedSendReleasesTheClaimAndIsNotSettled(): void
    {
        $id = $this->insertCompleted();
        $GLOBALS['__bcc_mail_ok'] = false;

        try {
            DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'accepted');
            self::fail('a failed send must throw so Action Scheduler retries');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("dispute={$id}", $e->getMessage());
        }

        $row = $this->row($id);
        self::assertNull($row->resolved_notified_at, 'the claim is released');
        self::assertNull($row->resolved_emailed_at, 'a failed send is never settled');
        self::assertSame([$id], $this->pendingIds());

        // The retry succeeds and settles.
        $GLOBALS['__bcc_mail_ok'] = true;
        DisputeNotificationService::emailReporterResult($id, self::REPORTER, 'accepted');
        self::assertNotNull($this->row($id)->resolved_emailed_at);
        self::assertSame([], $this->pendingIds());
    }

    /** A reporter with no address (or a deleted account): nothing to send, and nothing to retry. */
    public function testAReporterWithNoAddressIsSettledWithoutSending(): void
    {
        $noAddress = $this->insertCompleted(8);
        $deleted   = $this->insertCompleted(99);

        DisputeNotificationService::emailReporterResult($noAddress, 8, 'rejected');
        DisputeNotificationService::emailReporterResult($deleted, 99, 'rejected');

        self::assertSame([], $GLOBALS['__bcc_mail']);
        self::assertNotNull($this->row($noAddress)->resolved_emailed_at);
        self::assertNotNull($this->row($deleted)->resolved_emailed_at);
        self::assertSame(0, DisputeRepository::resetStuckReporterResultClaims('2030-01-01 00:00:00'), 'not released and re-claimed forever');
        self::assertSame([], $this->pendingIds());
    }
}
