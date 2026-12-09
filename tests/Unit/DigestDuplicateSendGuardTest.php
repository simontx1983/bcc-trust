<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\DigestSendLedgerRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Repositories\OptionClaimRepository;
use BCC\Trust\Core\Services\DigestRunDispatcher;
use BCC\Trust\Core\Services\DigestService;
use BCC\Trust\Core\Services\RetentionHealthSnapshot;
use BCC\Trust\Core\Support\DigestSettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-618 — the digest is delivered AT MOST ONCE per member per window,
 * whichever door started the run and however the run ended.
 *
 * Three guards, pinned separately because each covers a case the others
 * do not:
 *   - the send ledger: a resumed or repeated run skips members already
 *     mailed for this window (the only guard that survives a crash);
 *   - the run lock: two concurrent runs do not interleave;
 *   - the atomic cooldown: two clicks do not both start a run.
 *
 * ⚠ Anti-vacuity matters more than usual here: a ledger that answered
 * "already sent" to everything, or a lock that never granted, would make
 * every "sends once" assertion below pass while sending NOTHING ever.
 * Each test that asserts a skip is therefore paired with one asserting a
 * real send, and `EmailDigestAdminControlsTest` still pins the ordinary
 * delivery path end to end.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DigestDuplicateSendGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/digest-env-stubs.php';
        require_once __DIR__ . '/../Stubs/digest-core-stubs.php';
        $GLOBALS['wpdb']            = new \DigestFakeWpdb();
        $GLOBALS['__dg_suspended']  = [];
        $GLOBALS['__dg_lock_held']  = [];
        $GLOBALS['__dg_lock_calls'] = [];
        $GLOBALS['__dg_enqueued']   = [];
        $GLOBALS['__dg_enqueue_ok'] = true;
        $GLOBALS['__dg_log']        = [];
    }

    private static function service(): DigestService
    {
        return new DigestService(new NotificationRepository());
    }

    /** Opted-in member with an email and $n unread rows. */
    private static function member(int $id, int $n = 1): void
    {
        $GLOBALS['__dg_optins'][]    = $id;
        // The opt-in is read again per member at send time, from the
        // member's own preference row, so a member has to have one.
        $GLOBALS['__dg_digest_prefs'][$id]['bcc_notif_pref_email_digest'] = ['1'];
        $GLOBALS['__dg_users'][$id]  = 'm' . $id . '@example.test';
        $GLOBALS['__dg_unread'][$id] = $n > 0
            ? array_map(static fn ($i) => (object) ['not_message' => 'note ' . $i], range(1, $n))
            : [];
    }

    /** @return list<string> */
    private static function recipients(): array
    {
        return array_map(static fn ($m) => $m['to'], $GLOBALS['__dg_mail']);
    }

    private static function mailCount(): int
    {
        return count($GLOBALS['__dg_mail']);
    }

    // ── the send ledger ─────────────────────────────────────────────────

    public function testTwoRunsInTheSameWindowMailEachMemberExactlyOnce(): void
    {
        self::member(11);
        self::member(12);

        $first  = self::service()->sendWeeklyDigest();
        $second = self::service()->sendWeeklyDigest();

        self::assertSame(2, $first, 'the first run mails both members');
        self::assertSame(0, $second, 'the second run in the same window mails nobody');
        self::assertSame(2, self::mailCount(), 'still two emails in total');
        self::assertSame(
            ['m11@example.test', 'm12@example.test'],
            self::recipients()
        );
    }

    public function testTheSecondRunReportsTheSkipRatherThanSilentlyCountingNothing(): void
    {
        self::member(21);

        self::service()->sendWeeklyDigest();
        self::service()->sendWeeklyDigest();

        $runs = DigestSettings::runs();
        self::assertCount(2, $runs, 'both runs are recorded');
        // runs() is newest-first.
        self::assertSame(1, (int) $runs[0]['already_sent'], 'the second run says why it sent nothing');
        self::assertSame(0, (int) $runs[0]['sent']);
        self::assertSame(1, (int) $runs[1]['sent'], 'the first run did send');
        self::assertSame(0, (int) $runs[1]['already_sent']);
    }

    public function testAnInterruptedRunResumesWithoutResendingAnyone(): void
    {
        // A run that mailed two members and then died: the ledger carries
        // their claims, nothing else does.
        self::member(31);
        self::member(32);
        self::service()->sendWeeklyDigest();
        self::assertSame(2, self::mailCount());

        // The resumed run sees a third member who was never reached.
        self::member(33);
        $sent = self::service()->sendWeeklyDigest();

        self::assertSame(1, $sent, 'only the member the interrupted run never reached');
        self::assertSame(
            ['m31@example.test', 'm32@example.test', 'm33@example.test'],
            self::recipients(),
            'nobody receives a second copy'
        );
    }

    public function testTheNextWindowMailsTheSameMemberAgain(): void
    {
        self::member(41);

        $settings = DigestSettings::get();
        $thisWeek = DigestSettings::currentWindowStart();
        $nextWeek = DigestSettings::currentWindowStart(time() + (7 * DAY_IN_SECONDS));
        self::assertNotSame($thisWeek, $nextWeek, 'the bucket advances weekly');

        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(41, $thisWeek));
        self::assertFalse(DigestSendLedgerRepository::claimOrUnknown(41, $thisWeek));
        self::assertTrue(
            DigestSendLedgerRepository::claimOrUnknown(41, $nextWeek),
            'a new window is a fresh claim — the ledger is not a permanent block'
        );
        self::assertSame(7, $settings['window_days'], 'content lookback is untouched by F-618');
    }

    public function testTheWindowIsStableWithinTheSameWeekSoCloseRunsAgree(): void
    {
        $now = 1764662400; // Tue 2025-12-02 08:00:00 UTC

        self::assertSame(
            DigestSettings::currentWindowStart($now),
            DigestSettings::currentWindowStart($now + 600),
            'two runs ten minutes apart must land in the same window'
        );
        self::assertSame(
            DigestSettings::currentWindowStart($now),
            DigestSettings::currentWindowStart($now + (2 * HOUR_IN_SECONDS)),
            'and two hours apart'
        );
    }

    public function testAMemberWithNothingUnreadIsNotClaimedAndStaysEligible(): void
    {
        self::member(51, 0);           // opted in, nothing unread
        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(0, self::mailCount());

        // Notifications arrive later in the SAME window.
        $GLOBALS['__dg_unread'][51] = [(object) ['not_message' => 'arrived later']];

        self::assertSame(
            1,
            self::service()->sendWeeklyDigest(),
            'claiming before composing would have marked them sent and skipped them'
        );
        self::assertSame(['m51@example.test'], self::recipients());
    }

    public function testAFailedSendGivesTheClaimBackSoTheNextRunRetries(): void
    {
        self::member(61);
        $GLOBALS['__dg_mail_ok'] = false;

        self::assertSame(0, self::service()->sendWeeklyDigest(), 'the send failed');
        self::assertSame(1, self::mailCount(), 'wp_mail was attempted');

        $GLOBALS['__dg_mail_ok'] = true;
        self::assertSame(
            1,
            self::service()->sendWeeklyDigest(),
            'the documented fail-soft retry still works — a kept claim would have blocked it'
        );
    }

    public function testAnUndecidableLedgerSendsNothingRatherThanRiskingASecondCopy(): void
    {
        self::member(71);
        $GLOBALS['__dg_db_fail'] = 'INSERT IGNORE INTO wp_bcc_trust_digest_sends';

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(0, self::mailCount(), 'for a mailer, not sending is the safe failure');

        $runs = DigestSettings::runs();
        self::assertSame(1, (int) $runs[0]['failed'], 'and it is reported as failed, not hidden');
    }

    public function testAMissingLedgerTableSendsNothing(): void
    {
        self::member(81);
        $GLOBALS['__dg_no_table'] = true;

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(0, self::mailCount());

        // And it must be VISIBLE as a fault. A missing table reaches the
        // page-level recency read first, so if that counted as "already had
        // it" the admin page would show a quiet week instead of a problem.
        $runs = DigestSettings::runs();
        self::assertSame(1, (int) $runs[0]['failed'], 'a broken ledger shows up in Failed');
        self::assertSame(0, (int) $runs[0]['already_sent'], 'and never as "Already had it"');
    }

    public function testATestSendNeverSpendsTheMembersWindow(): void
    {
        self::member(91);

        self::assertSame(DigestService::RESULT_SENT, self::service()->sendTestTo(91));
        self::assertSame(1, self::mailCount());
        self::assertStringContainsString('[TEST]', $GLOBALS['__dg_mail'][0]['subject']);

        self::assertSame(
            1,
            self::service()->sendWeeklyDigest(),
            'the test must not consume the real digest for that member'
        );
    }

    // ── the run lock ────────────────────────────────────────────────────

    public function testARunRefusedByTheLockSendsNothingAndRecordsNothing(): void
    {
        self::member(101);
        $GLOBALS['__dg_lock_held'] = [DigestService::RUN_LOCK];

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(0, self::mailCount());
        self::assertSame([], DigestSettings::runs(), 'a run that never ran is not a run');

        $messages = array_map(static fn ($l) => $l[1], $GLOBALS['__dg_log']);
        self::assertContains(
            '[DigestService] a run is already in progress; this one sent nothing',
            $messages,
            'and it says so, so an operator is not left guessing'
        );
    }

    public function testACronRunAndAManualRunCannotBothMailTheSameMember(): void
    {
        self::member(111);

        // The cron tick gets there first.
        self::assertSame(1, self::service()->sendWeeklyDigest(DigestService::TRIGGER_CRON));

        // The admin's manual run lands in the same window.
        self::assertSame(0, self::service()->sendWeeklyDigest(DigestService::TRIGGER_MANUAL));
        self::assertSame(1, self::mailCount(), 'one member, one email');
    }

    public function testTheLockIsReleasedExactlyOncePerAcquire(): void
    {
        self::member(121);
        self::service()->sendWeeklyDigest();

        self::assertSame(
            [['acquire', DigestService::RUN_LOCK], ['release', DigestService::RUN_LOCK]],
            $GLOBALS['__dg_lock_calls'],
            'GET_LOCK is reentrant per session, so an unmatched pair leaks the lock'
        );
    }

    public function testTheLockIsReleasedEvenWhenTheRunThrows(): void
    {
        self::member(131);
        // Break the opt-in read itself, which is outside dispatchToUser's
        // try/catch, so runDigest() unwinds.
        $GLOBALS['__dg_db_fail'] = 'SHOW TABLES LIKE';

        try {
            self::service()->sendWeeklyDigest();
        } catch (\Throwable) {
            // Whether it throws or degrades is not this test's business.
        }

        $calls = $GLOBALS['__dg_lock_calls'];
        self::assertSame(['acquire', DigestService::RUN_LOCK], $calls[0] ?? null);
        self::assertContains(
            ['release', DigestService::RUN_LOCK],
            $calls,
            'the finally must run, or the lock outlives the request'
        );
    }

    // ── the atomic cooldown ─────────────────────────────────────────────

    public function testTheCooldownIsClaimedByExactlyOneOfTwoSimultaneousCallers(): void
    {
        $now = 1764662400;

        self::assertTrue(OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now));
        self::assertFalse(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now),
            'the second caller in the same instant must lose'
        );
        self::assertFalse(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now + 299),
            'and must keep losing for the whole window'
        );
        self::assertTrue(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now + 300),
            'then win once the window has passed'
        );
    }

    public function testAGarbageStampSelfHealsRatherThanWedgingTheJobForever(): void
    {
        $GLOBALS['__dg_options']['bcc_test_claim'] = 'not-a-timestamp';

        self::assertTrue(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, 1764662400),
            'an unparseable stamp is older than any window'
        );
        self::assertSame('1764662400', $GLOBALS['__dg_options']['bcc_test_claim']);
    }

    public function testReleasingAClaimLetsTheNextCallerWinImmediately(): void
    {
        $now = 1764662400;
        self::assertTrue(OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now));

        OptionClaimRepository::release('bcc_test_claim');

        self::assertTrue(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now),
            'a window that was never spent is handed back'
        );
    }

    public function testTheStampIsReadableForTheRefusalMessage(): void
    {
        $now = 1764662400;
        self::assertNull(OptionClaimRepository::lastClaimAt('bcc_test_claim'), 'absent is unknown, not zero');

        OptionClaimRepository::tryClaim('bcc_test_claim', 300, $now);

        self::assertSame($now, OptionClaimRepository::lastClaimAt('bcc_test_claim'));
    }

    public function testAnUnwritableClaimRefusesRatherThanRunningTwice(): void
    {
        $GLOBALS['__dg_db_fail'] = 'INSERT IGNORE INTO wp_options';

        self::assertFalse(
            OptionClaimRepository::tryClaim('bcc_test_claim', 300, 1764662400),
            'a database that cannot answer must not grant the window'
        );
    }

    // ── the background run ──────────────────────────────────────────────

    public function testRunNowQueuesExactlyOneBackgroundRun(): void
    {
        self::assertSame(DigestRunDispatcher::QUEUED, DigestRunDispatcher::queue());
        self::assertCount(1, $GLOBALS['__dg_enqueued']);
        self::assertSame(DigestRunDispatcher::HOOK, $GLOBALS['__dg_enqueued'][0]['hook']);

        self::assertSame(
            DigestRunDispatcher::ALREADY_QUEUED,
            DigestRunDispatcher::queue(),
            'a second click must not stack a second run'
        );
        self::assertCount(1, $GLOBALS['__dg_enqueued'], 'and must not even try to enqueue');
    }

    public function testTheBackgroundHookIsNotTheWeeklyHookTheSchedulerClears(): void
    {
        self::assertNotSame(
            \BCC\Trust\Core\Services\DigestScheduler::HOOK,
            DigestRunDispatcher::HOOK,
            'apply()/realign() clear the weekly hook and would delete a pending manual run'
        );
    }

    public function testASoftEnqueueFailureIsReportedNotSwallowed(): void
    {
        $GLOBALS['__dg_enqueue_ok'] = false;

        self::assertSame(DigestRunDispatcher::FAILED, DigestRunDispatcher::queue());

        $messages = array_map(static fn ($l) => $l[1], $GLOBALS['__dg_log']);
        self::assertContains('[DigestRunDispatcher] could not queue a digest run', $messages);
    }

    // ── retention ───────────────────────────────────────────────────────

    public function testTheSweepDropsOldWindowsAndKeepsTheLiveOne(): void
    {
        $live = DigestSettings::currentWindowStart();
        $old  = gmdate('Y-m-d H:i:s', time() - (60 * DAY_IN_SECONDS));

        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(141, $live));
        $GLOBALS['__dg_ledger']['142|' . $old] = $old;

        $result = DigestSendLedgerRepository::sweep();

        self::assertSame(1, $result['deleted_age'], 'the stale window is gone');
        self::assertSame(1, $result['remaining'], 'the live claim survives');
        self::assertFalse(
            DigestSendLedgerRepository::claimOrUnknown(141, $live),
            'and still blocks a second send'
        );
    }

    public function testTheSweepNeverTrimsOnAnUnreadableCount(): void
    {
        $live = DigestSettings::currentWindowStart();
        DigestSendLedgerRepository::claimOrUnknown(151, $live);

        $GLOBALS['__dg_db_fail'] = 'COUNT(*) AS n FROM wp_bcc_trust_digest_sends';
        $result = DigestSendLedgerRepository::sweep();

        self::assertNull($result['remaining'], 'an unreadable count says so');
        self::assertSame(0, $result['deleted_overflow'], 'and drives no destructive trim');
        self::assertCount(1, $GLOBALS['__dg_ledger']);
    }

    public function testTheSweepHorizonCannotBeShortenedBelowOneWindow(): void
    {
        $live = DigestSendLedgerRepository::claimOrUnknown(161, DigestSettings::currentWindowStart());
        self::assertTrue($live);

        // A caller asking for a one-hour horizon would otherwise delete the
        // live claim and reopen the duplicate send.
        DigestSendLedgerRepository::sweep(HOUR_IN_SECONDS, DigestSendLedgerRepository::MAX_ROWS);

        self::assertCount(1, $GLOBALS['__dg_ledger'], 'the floor protected the live claim');
    }

    public function testTheRowCapStaysBelowTheOvergrownAlarmWatermark(): void
    {
        // Shipping a cap above the shared watermark makes a healthy table
        // read as permanently overgrown. PostReachRepository shipped exactly
        // that bug once; this pins that this table did not repeat it.
        self::assertLessThan(
            RetentionHealthSnapshot::DEFAULT_ALARM_THRESHOLD,
            DigestSendLedgerRepository::MAX_ROWS
        );
    }

    // ── F-618 item 5: one digest per member per week, in BOTH orders ──
    //
    // ⚠ The window key alone could not do this. It is the most recent
    // slot at or before the run, so a manual run BEFORE the slot claims the
    // previous bucket and the scheduled run opens a new one — a Sunday
    // 18:00 "Run now" then the Monday 09:00 cron mailed the same member
    // twice, fifteen hours apart. These seed the ledger directly rather
    // than trying to move the clock: the defect is about two DIFFERENT
    // buckets holding one recent send, which is exactly what a seeded row
    // in another bucket represents.

    public function testAManualRunBeforeTheSlotStopsTheNextScheduledRunMailingAgain(): void
    {
        self::member(151);

        // The manual run reached this member 15 hours ago, and because it
        // ran before the slot it recorded the PREVIOUS window's key.
        $previous = DigestSettings::currentWindowStart(time() - (7 * DAY_IN_SECONDS));
        $GLOBALS['__dg_ledger']['151|' . $previous] = gmdate('Y-m-d H:i:s', time() - (15 * HOUR_IN_SECONDS));

        self::assertSame(
            0,
            self::service()->sendWeeklyDigest(DigestService::TRIGGER_CRON),
            'the scheduled run must skip a member the manual run already reached'
        );
        self::assertSame(0, self::mailCount(), 'a second email is the whole defect');

        $runs = DigestSettings::runs();
        self::assertSame(1, (int) $runs[0]['already_sent'], 'and it reports WHY it sent nothing');
    }

    public function testAManualRunAfterTheScheduledOneIsAlsoSkipped(): void
    {
        self::member(152);

        // Same week, same bucket: the order the window key already handled.
        // Asserted so the new floor cannot regress it.
        $current = DigestSettings::currentWindowStart();
        $GLOBALS['__dg_ledger']['152|' . $current] = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));

        self::assertSame(0, self::service()->sendWeeklyDigest(DigestService::TRIGGER_MANUAL));
        self::assertSame(0, self::mailCount());
    }

    public function testAMemberLastMailedOverAWeekAgoIsSentTheDigest(): void
    {
        self::member(153);

        // Anti-vacuity: without this the two tests above would also pass
        // against a run that had simply stopped sending to anyone.
        $old = DigestSettings::currentWindowStart(time() - (14 * DAY_IN_SECONDS));
        $GLOBALS['__dg_ledger']['153|' . $old] = gmdate('Y-m-d H:i:s', time() - (8 * DAY_IN_SECONDS));

        self::assertSame(
            1,
            self::service()->sendWeeklyDigest(DigestService::TRIGGER_CRON),
            'a send 8 days ago is outside the 6-day floor, so this week is due'
        );
        self::assertSame(1, self::mailCount());
    }

    public function testAnUnreadableRecentSendsReadMailsNobody(): void
    {
        self::member(154);
        $GLOBALS['__dg_db_fail'] = 'SELECT DISTINCT user_id FROM wp_bcc_trust_digest_sends';

        self::assertSame(
            0,
            self::service()->sendWeeklyDigest(DigestService::TRIGGER_CRON),
            'a ledger that cannot report recent sends must not license a second email'
        );
        self::assertSame(0, self::mailCount());

        $runs = DigestSettings::runs();
        self::assertSame(1, (int) $runs[0]['failed'], 'an unreadable ledger is a fault, not a quiet week');
        self::assertSame(0, (int) $runs[0]['already_sent']);
    }

    public function testAccountErasureDeletesTheMembersLedgerRows(): void
    {
        // The schema docblock promises the row goes with the member on
        // erasure. Nothing deleted it: the TTL only aged it out, up to two
        // windows later. Pinned on the PROPERTY (the table appears in the
        // purge map, mapped to a column) and not on the literal line, so a
        // reformat of the map does not fail this while a REMOVAL still
        // does. The column pair itself is exercised against a real
        // database by DigestDuplicateSendIntegrationTest.
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/app/Domain/Core/Services/UserLifecycleService.php'
        );
        $flat = (string) preg_replace('/\s+/', ' ', $source);

        self::assertMatchesRegularExpression(
            '/PageReadModelRepository::deleteUserData\([^;]*TableRegistry::digestSends\(\)\s*=>\s*.user_id./',
            $flat,
            'the digest send ledger must be purged with the member, not left to the TTL'
        );
    }

    /**
     * The per-member opt-in check and the send ledger, together: a member
     * who is listed but no longer opted in when their turn comes is skipped
     * WITHOUT using up their window, so opting back in the same week still
     * gets them the digest.
     */
    public function testAMemberSkippedAsOptedOutKeepsTheirWindow(): void
    {
        self::member(1);
        self::member(2);
        // Listed on the page of opt-ins, but the preference row now says no.
        $GLOBALS['__dg_digest_prefs'][2]['bcc_notif_pref_email_digest'] = ['0'];

        self::assertSame(1, self::service()->sendWeeklyDigest());
        self::assertSame(['m1@example.test'], self::recipients());
        $first = DigestSettings::runs()[0];
        self::assertSame(1, $first['excluded']);
        self::assertSame(0, $first['failed']);

        $GLOBALS['__dg_digest_prefs'][2]['bcc_notif_pref_email_digest'] = ['1'];

        self::assertSame(1, self::service()->sendWeeklyDigest(), 'member 2 is still owed this window');
        self::assertSame(['m1@example.test', 'm2@example.test'], self::recipients());
        $second = DigestSettings::runs()[0];
        self::assertSame(1, $second['already_sent'], 'member 1 is not mailed twice');
        self::assertSame(0, $second['excluded']);
    }
}
