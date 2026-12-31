<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\REST\DigestUnsubscribeEndpoint;
use BCC\Trust\Core\Services\DigestScheduler;
use BCC\Trust\Core\Services\DigestService;
use BCC\Trust\Core\Support\DigestSettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Admin-controlled email digest (replaces PeepSo's Email Digest add-on).
 *
 * Pins: on/off and the schedule; consent (only opt-ins, nothing inferred);
 * suspended/banned members skipped; paged recipients (no silent cap);
 * RFC 8058 one-click headers; the run record; preview/test never reach
 * anyone but the admin.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EmailDigestAdminControlsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/digest-env-stubs.php';
        require_once __DIR__ . '/../Stubs/digest-core-stubs.php';
        $GLOBALS['wpdb']           = new \DigestFakeWpdb();
        $GLOBALS['__dg_suspended'] = [];
        $GLOBALS['__dg_log']       = [];
    }

    private static function service(): DigestService
    {
        return new DigestService(new NotificationRepository());
    }

    private static function unread(string $msg): object
    {
        return (object) ['not_message' => $msg];
    }

    /** Opted-in member with an email and $n unread rows. */
    private static function member(int $id, int $n = 1): void
    {
        $GLOBALS['__dg_optins'][] = $id;
        $GLOBALS['__dg_digest_prefs'][$id]['bcc_notif_pref_email_digest'] = ['1'];
        $GLOBALS['__dg_users'][$id] = 'm' . $id . '@example.test';
        $GLOBALS['__dg_unread'][$id] = $n > 0
            ? array_map(static fn ($i) => self::unread('note ' . $i), range(1, $n))
            : [];   // range(1, 0) counts DOWN — [1, 0]
    }

    /** @return list<string> */
    private static function recipients(): array
    {
        return array_map(static fn ($m) => $m['to'], $GLOBALS['__dg_mail']);
    }

    // ── settings ────────────────────────────────────────────────────────

    public function testNeverSavedMeansEnabledOnTheInheritedSchedule(): void
    {
        $s = DigestSettings::get();
        self::assertTrue($s['enabled'], 'the digest ran before the page existed');
        self::assertFalse($s['custom_schedule']);
        self::assertSame(DigestSettings::WINDOW_DEFAULT, $s['window_days']);
        self::assertSame(DigestSettings::ITEMS_DEFAULT, $s['max_items']);
    }

    public function testSaveClampsEveryNumberAndMarksTheScheduleChosen(): void
    {
        $s = DigestSettings::save([
            'enabled' => false, 'weekday' => 9, 'hour' => -3, 'window_days' => 999, 'max_items' => 1,
        ]);
        self::assertSame(
            ['enabled' => false, 'custom_schedule' => true, 'weekday' => 6, 'hour' => 0,
             'window_days' => DigestSettings::WINDOW_MAX, 'max_items' => DigestSettings::ITEMS_MIN],
            $s
        );
        self::assertSame($s, DigestSettings::get());
    }

    public function testMaxItemsStaysUnderTheRepositoryCapWithTheSentinel(): void
    {
        // findUnreadSince() clamps to 50; the digest asks for max + 1.
        self::assertLessThan(50, DigestSettings::ITEMS_MAX + 1);
    }

    public function testNextRunIsTheChosenLocalWeekdayAndHour(): void
    {
        $tz  = new \DateTimeZone('America/Chicago');
        // Wed 2026-11-11 10:00 Chicago.
        $now = (new \DateTimeImmutable('2026-11-11 10:00', $tz))->getTimestamp();

        $mon9 = DigestSettings::nextRunTimestamp(1, 9, $now, $tz);
        self::assertSame('2026-11-16 09:00 Mon', (new \DateTimeImmutable('@' . $mon9))->setTimezone($tz)->format('Y-m-d H:i D'));

        // Same weekday, later hour → today.
        $wed15 = DigestSettings::nextRunTimestamp(3, 15, $now, $tz);
        self::assertSame('2026-11-11 15:00', (new \DateTimeImmutable('@' . $wed15))->setTimezone($tz)->format('Y-m-d H:i'));

        // Same weekday, hour already passed (or exactly now) → next week.
        $wed10 = DigestSettings::nextRunTimestamp(3, 10, $now, $tz);
        self::assertSame('2026-11-18 10:00', (new \DateTimeImmutable('@' . $wed10))->setTimezone($tz)->format('Y-m-d H:i'));
    }

    public function testRunHistoryKeepsTheNewestEight(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            DigestSettings::recordRun(['started_at' => $i]);
        }
        $runs = DigestSettings::runs();
        self::assertCount(DigestSettings::MAX_RUNS, $runs);
        self::assertSame(10, $runs[0]['started_at']);
        self::assertSame(3, $runs[7]['started_at']);
    }

    // ── scheduling ──────────────────────────────────────────────────────

    public function testSavingOffUnschedulesAndHidesTheHookFromCronOwnershipAndDrift(): void
    {
        $GLOBALS['__dg_cron'][DigestScheduler::HOOK] = 123;
        DigestSettings::save(['enabled' => false]);
        DigestScheduler::apply();

        self::assertArrayNotHasKey(DigestScheduler::HOOK, $GLOBALS['__dg_cron']);
        self::assertArrayNotHasKey(DigestScheduler::HOOK, DigestScheduler::filterOwnedJobs([DigestScheduler::HOOK => 'bcc_weekly']));
        self::assertArrayNotHasKey(DigestScheduler::HOOK, DigestScheduler::filterExpectedHooks([DigestScheduler::HOOK => []]));

        // The daily ensure() must not resurrect it.
        DigestScheduler::ensure();
        self::assertArrayNotHasKey(DigestScheduler::HOOK, $GLOBALS['__dg_cron']);
    }

    public function testSavingOnSchedulesTheChosenSlotAndEnsureRestoresItThere(): void
    {
        DigestSettings::save(['enabled' => true, 'weekday' => 1, 'hour' => 9]);
        DigestScheduler::apply();
        $slot = $GLOBALS['__dg_cron'][DigestScheduler::HOOK] ?? null;
        self::assertIsInt($slot);
        self::assertSame(DigestSettings::nextRunTimestamp(1, 9), $slot);

        unset($GLOBALS['__dg_cron'][DigestScheduler::HOOK]);
        DigestScheduler::ensure();
        self::assertSame($slot, $GLOBALS['__dg_cron'][DigestScheduler::HOOK] ?? null, 're-added at the chosen time, not time()');
    }

    public function testNeverSavedLeavesCronServiceInChargeOfTheHook(): void
    {
        $jobs = [DigestScheduler::HOOK => 'bcc_weekly'];
        self::assertSame($jobs, DigestScheduler::filterOwnedJobs($jobs));
        self::assertSame([DigestScheduler::HOOK => []], DigestScheduler::filterExpectedHooks([DigestScheduler::HOOK => []]));

        DigestScheduler::ensure();
        self::assertSame([], $GLOBALS['__dg_cron'], 'ensure() acts only after a save');
    }

    public function testRealignAfterTheAutumnChangeMovesToNextWeekNotOneHourLater(): void
    {
        // #496 review M1. Monday 09:00 New York. The previous run was Mon
        // 2026-10-26 09:00 EDT; WP-cron's +7×86400 lands on Mon 2026-11-02
        // 08:00 EST (clocks went back on Nov 1) and the hook runs THEN.
        $tz = new \DateTimeZone('America/New_York');
        DigestSettings::save(['enabled' => true, 'weekday' => 1, 'hour' => 9]);

        $firedAt = (new \DateTimeImmutable('2026-11-02 08:00', $tz))->getTimestamp();
        $GLOBALS['__dg_cron'][DigestScheduler::HOOK] = $firedAt + 7 * 86400;   // WP's rescheduled event

        DigestScheduler::realign($firedAt, $tz);

        $next = $GLOBALS['__dg_cron'][DigestScheduler::HOOK];
        self::assertSame(
            '2026-11-09 09:00 Mon',
            (new \DateTimeImmutable('@' . $next))->setTimezone($tz)->format('Y-m-d H:i D'),
            'next Monday 09:00 local — NOT today 09:00, which would send twice'
        );
        self::assertGreaterThan(6 * 86400, $next - $firedAt);
        self::assertLessThan(8 * 86400, $next - $firedAt);
    }

    public function testRealignAfterASpringRunPutsTheSlotBackOn0900(): void
    {
        // Spring: the run fires 10:00 EDT on Mon 2026-03-09 (clocks went
        // forward Mar 8); WP would next fire at 10:00 again. Realign → 09:00.
        $tz = new \DateTimeZone('America/New_York');
        DigestSettings::save(['enabled' => true, 'weekday' => 1, 'hour' => 9]);

        $firedAt = (new \DateTimeImmutable('2026-03-09 10:00', $tz))->getTimestamp();
        $GLOBALS['__dg_cron'][DigestScheduler::HOOK] = $firedAt + 7 * 86400;

        DigestScheduler::realign($firedAt, $tz);

        self::assertSame(
            '2026-03-16 09:00',
            (new \DateTimeImmutable('@' . $GLOBALS['__dg_cron'][DigestScheduler::HOOK]))->setTimezone($tz)->format('Y-m-d H:i')
        );
    }

    public function testRealignLeavesACorrectSlotAlone(): void
    {
        $tz = new \DateTimeZone('America/New_York');
        DigestSettings::save(['enabled' => true, 'weekday' => 1, 'hour' => 9]);
        $firedAt = (new \DateTimeImmutable('2026-06-01 09:00', $tz))->getTimestamp();
        $right   = (new \DateTimeImmutable('2026-06-08 09:00', $tz))->getTimestamp();
        $GLOBALS['__dg_cron'][DigestScheduler::HOOK] = $right;

        DigestScheduler::realign($firedAt, $tz);

        self::assertSame($right, $GLOBALS['__dg_cron'][DigestScheduler::HOOK]);
    }

    public function testRealignDoesNothingBeforeASaveOrWhileOff(): void
    {
        $GLOBALS['__dg_cron'][DigestScheduler::HOOK] = 12345;
        DigestScheduler::realign();
        self::assertSame(12345, $GLOBALS['__dg_cron'][DigestScheduler::HOOK], 'never saved: CronService owns it');

        DigestSettings::save(['enabled' => false]);
        DigestScheduler::realign();
        self::assertSame(12345, $GLOBALS['__dg_cron'][DigestScheduler::HOOK], 'off: realign does not schedule');
    }

    public function testTheOptInCountIsNullNotZeroWhenTheReadFails(): void
    {
        self::member(1);
        self::member(2);
        self::assertSame(2, \BCC\Trust\Core\Support\NotificationPrefs::countEmailDigestOptIns());

        $GLOBALS['__dg_count_fail'] = true;
        self::assertNull(\BCC\Trust\Core\Support\NotificationPrefs::countEmailDigestOptIns());
    }

    // ── sending ─────────────────────────────────────────────────────────

    public function testACronRunWhileSwitchedOffSendsNothingAndRecordsNothing(): void
    {
        self::member(1);
        DigestSettings::save(['enabled' => false]);

        self::assertSame(0, self::service()->sendWeeklyDigest(DigestService::TRIGGER_CRON));
        self::assertSame([], $GLOBALS['__dg_mail']);
        self::assertSame([], DigestSettings::runs());
    }

    public function testOnlyOptedInMembersInGoodStandingWithUnreadNotificationsAreMailed(): void
    {
        self::member(1);          // gets it
        self::member(2);          // suspended
        self::member(3);          // banned
        self::member(4, 0);       // nothing unread
        self::member(5);          // no email
        $GLOBALS['__dg_users'][5]  = '';
        $GLOBALS['__dg_suspended'] = [2];
        $GLOBALS['__dg_banned']    = [3];
        $GLOBALS['__dg_users'][99] = 'not-opted-in@example.test';   // never opted in
        $GLOBALS['__dg_unread'][99] = [self::unread('x')];

        $sent = self::service()->sendWeeklyDigest();

        self::assertSame(1, $sent);
        self::assertSame(['m1@example.test'], self::recipients());

        $run = DigestSettings::runs()[0];
        self::assertSame(
            ['trigger' => 'cron', 'opted_in' => 5, 'excluded' => 2, 'sent' => 1, 'no_unread' => 1, 'no_email' => 1, 'failed' => 0],
            array_intersect_key($run, array_flip(['trigger', 'opted_in', 'excluded', 'sent', 'no_unread', 'no_email', 'failed']))
        );
    }

    /**
     * A wallet sign-up's stand-in address is no inbox: nothing is mailed, the
     * member counts under "no email", and their window is still theirs once
     * they add an address.
     */
    public function testTheStandInAddressOfAWalletSignUpGetsNoDigest(): void
    {
        self::member(1);
        $GLOBALS['__dg_users'][1] = 'wallet-ab12cd34@noreply.bcc.local';

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame([], self::recipients());
        self::assertSame(
            ['sent' => 0, 'no_email' => 1, 'failed' => 0],
            array_intersect_key(DigestSettings::runs()[0], array_flip(['sent', 'no_email', 'failed']))
        );

        $GLOBALS['__dg_users'][1] = 'm1@example.test';
        self::assertSame(1, self::service()->sendWeeklyDigest(), 'the window was not spent');
    }

    /** @return array<string, array{?bool, int, int}> */
    public static function whyThereIsNoMemberRow(): array
    {
        return [
            'the account is gone'                 => [false, 1, 0],
            'the account is there, its row not'   => [true, 0, 1],
            'the read did not run at all'         => [null, 0, 1],
        ];
    }

    /** "Could not read" is a fault an operator sees, never "no email". */
    #[\PHPUnit\Framework\Attributes\DataProvider('whyThereIsNoMemberRow')]
    public function testAMemberWhoCouldNotBeReadIsFailedNotWithoutAnEmail(?bool $exists, int $noEmail, int $failed): void
    {
        self::member(1);
        unset($GLOBALS['__dg_users'][1]);
        $GLOBALS['__dg_account'] = $exists;

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(
            ['no_email' => $noEmail, 'failed' => $failed],
            array_intersect_key(DigestSettings::runs()[0], array_flip(['no_email', 'failed']))
        );
    }

    public function testRecipientsArePagedPastOneBatchNotSilentlyCapped(): void
    {
        for ($id = 1; $id <= 1203; $id++) {
            self::member($id);
        }

        self::assertSame(1203, self::service()->sendWeeklyDigest());
        self::assertSame(1203, DigestSettings::runs()[0]['opted_in']);
    }

    public function testEveryDigestCarriesOneClickUnsubscribeHeadersMatchingTheBodyLink(): void
    {
        self::member(1);
        self::service()->sendWeeklyDigest();

        $mail = $GLOBALS['__dg_mail'][0];
        self::assertContains('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $mail['headers']);
        $list = array_values(array_filter($mail['headers'], static fn ($h) => str_starts_with($h, 'List-Unsubscribe: <')));
        self::assertCount(1, $list);
        $url = substr($list[0], strlen('List-Unsubscribe: <'), -1);
        self::assertStringContainsString('digest/unsubscribe?uid=1', $url);
        self::assertStringContainsString($url, $mail['body'], 'header and body link are the same signed URL');
    }

    public function testAFailedSendIsCountedNotSwallowed(): void
    {
        self::member(1);
        $GLOBALS['__dg_mail_ok'] = false;

        self::assertSame(0, self::service()->sendWeeklyDigest(DigestService::TRIGGER_MANUAL));
        $run = DigestSettings::runs()[0];
        self::assertSame(1, $run['failed']);
        self::assertSame('manual', $run['trigger']);
    }

    public function testUnsubscribingDuringTheRunSkipsAnAlreadyListedRecipient(): void
    {
        self::member(1);
        self::member(2);
        $GLOBALS['__dg_query_url'] = true;
        $preview = self::service()->previewFor(2);
        self::assertNotNull($preview);
        self::assertSame(1, preg_match('/https:\/\/[^\s]*rest_route=[^\s]+/', $preview['body'], $links));
        parse_str((string) parse_url($links[0], PHP_URL_QUERY), $params);
        self::assertSame('/bcc/v1/digest/unsubscribe', $params['rest_route']);

        $GLOBALS['__dg_after_mail'] = static function () use ($params): void {
            $endpoint = new DigestUnsubscribeEndpoint();
            foreach ([1, 2] as $_) {
                $response = $endpoint->handle(new \WP_REST_Request($params));
                self::assertSame(200, $response->status);
                self::assertSame('no-store', $response->headers['Cache-Control']);
            }
        };

        self::assertSame(1, self::service()->sendWeeklyDigest());
        self::assertSame(['m1@example.test'], self::recipients());
        self::assertSame(1, DigestSettings::runs()[0]['excluded']);
        self::assertSame('0', get_user_meta(2, 'bcc_notif_pref_email_digest', true));

        // A second run in the same window mails nobody: member 1 already
        // had this week's digest, and member 2 is no longer listed at all.
        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(['m1@example.test'], self::recipients());
        $second = DigestSettings::runs()[0];
        self::assertSame(1, $second['opted_in'], 'the opt-out is saved, so member 2 is not listed again');
        self::assertSame(1, $second['already_sent']);
        self::assertSame(0, $second['excluded']);
    }

    /**
     * F-649: a preference that could not be READ is a fault, not the
     * member's choice. It lands in Failed (the column an operator looks
     * at), it is logged, and it does not spend the member's F-618 window:
     * once the read works again, the same window still mails them.
     */
    public function testUnreadableOptInIsFailedNotSkippedAndKeepsTheWindow(): void
    {
        self::member(1);
        $GLOBALS['__dg_gate_fail'] = true;

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame([], self::recipients());
        self::assertSame(
            ['excluded' => 0, 'failed' => 1],
            array_intersect_key(DigestSettings::runs()[0], array_flip(['excluded', 'failed']))
        );
        self::assertContains(
            ['warning', '[DigestService] opt-in could not be read; skipping member', ['user_id' => 1]],
            $GLOBALS['__dg_log']
        );

        $GLOBALS['__dg_gate_fail'] = false;
        self::assertSame(1, self::service()->sendWeeklyDigest(), 'the failed read did not spend the window');
        self::assertSame(['m1@example.test'], self::recipients());
    }

    /** The bail before flush() — false, no last_error — is the same fault, not "not opted in". */
    public function testAnOptInReadThatBailsBeforeFlushIsFailedNotSkipped(): void
    {
        self::member(1);
        $GLOBALS['__dg_gate_bail'] = true;

        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame([], self::recipients());
        self::assertSame(
            ['excluded' => 0, 'failed' => 1],
            array_intersect_key(DigestSettings::runs()[0], array_flip(['excluded', 'failed']))
        );
    }

    /**
     * A member who opted out and a member whose opt-in could not be read
     * both get no mail; the run record must not say the same thing about
     * them. The shape is AdminDashboardReadFailureIntegrationTest::
     * testAFailedUserCountAndAnEmptyTableDoNotLookAlike.
     */
    public function testAGenuineOptOutAndAnUnreadableOptInDoNotLookAlike(): void
    {
        self::member(1);
        $GLOBALS['__dg_digest_prefs'][1]['bcc_notif_pref_email_digest'] = ['0'];
        self::assertSame(0, self::service()->sendWeeklyDigest());
        $optedOut = array_intersect_key(DigestSettings::runs()[0], array_flip(['excluded', 'failed']));

        $GLOBALS['__dg_digest_prefs'][1]['bcc_notif_pref_email_digest'] = ['1'];
        $GLOBALS['__dg_gate_fail'] = true;
        self::assertSame(0, self::service()->sendWeeklyDigest());
        $unreadable = array_intersect_key(DigestSettings::runs()[0], array_flip(['excluded', 'failed']));

        self::assertSame([], self::recipients());
        self::assertSame(['excluded' => 1, 'failed' => 0], $optedOut, 'a choice');
        self::assertSame(['excluded' => 0, 'failed' => 1], $unreadable, 'a fault');
        self::assertNotSame($optedOut, $unreadable, 'no mail either way, different verdicts: that is the whole fix');
    }

    public function testUnsubscribeReportsFailureIfTheFlagWasNotSaved(): void
    {
        self::member(1);
        $GLOBALS['__dg_preference_write_fails'] = true;
        $expiry = time() + 60;

        $response = (new DigestUnsubscribeEndpoint())->handle(new \WP_REST_Request([
            'uid' => 1,
            'exp' => $expiry,
            'sig' => hash_hmac('sha256', '1|' . $expiry, wp_salt('auth')),
        ]));

        self::assertSame(503, $response->status);
        self::assertSame('1', get_user_meta(1, 'bcc_notif_pref_email_digest', true));
    }

    /**
     * F-649 scope fence: the write went through but the read-back could not
     * be trusted. That is still "not confirmed", so still 503 — never a
     * success page for a preference nobody could verify.
     */
    public function testUnsubscribeReportsFailureIfTheSavedFlagCannotBeReadBack(): void
    {
        self::member(1);
        $expiry  = time() + 60;
        $request = new \WP_REST_Request([
            'uid' => 1,
            'exp' => $expiry,
            'sig' => hash_hmac('sha256', '1|' . $expiry, wp_salt('auth')),
        ]);

        foreach (['__dg_gate_fail', '__dg_gate_bail'] as $fault) {
            $GLOBALS[$fault] = true;
            self::assertSame(503, (new DigestUnsubscribeEndpoint())->handle($request)->status, $fault);
            $GLOBALS[$fault] = false;
        }

        self::assertSame(200, (new DigestUnsubscribeEndpoint())->handle($request)->status, 'readable again: confirmed');
    }

    public function testConflictingPreferencesDoNotConfirmConsentOrUnsubscribe(): void
    {
        self::member(1);
        $GLOBALS['__dg_digest_prefs'][1]['bcc_notif_pref_email_digest'] = ['0', '1'];
        $GLOBALS['__dg_preference_write_fails'] = true;
        $expiry = time() + 60;

        $response = (new DigestUnsubscribeEndpoint())->handle(new \WP_REST_Request([
            'uid' => 1,
            'exp' => $expiry,
            'sig' => hash_hmac('sha256', '1|' . $expiry, wp_salt('auth')),
        ]));

        self::assertSame(503, $response->status);
        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame([], self::recipients());
        // Conflicting rows are a definite "not confirmed", not a fault.
        self::assertSame(1, DigestSettings::runs()[0]['excluded']);
        self::assertSame(0, DigestSettings::runs()[0]['failed']);
    }

    public function testDuplicateOptInRowsDispatchOnlyOnceAndCanBeUnsubscribedTwice(): void
    {
        self::member(1);
        $GLOBALS['__dg_optins'][] = 1;
        $GLOBALS['__dg_digest_prefs'][1]['bcc_notif_pref_email_digest'] = ['1', '1'];

        self::assertSame(1, \BCC\Trust\Core\Support\NotificationPrefs::countEmailDigestOptIns());
        self::assertSame(1, self::service()->sendWeeklyDigest());
        self::assertSame(['m1@example.test'], self::recipients());
        $expiry = time() + 60;
        $request = new \WP_REST_Request([
            'uid' => 1,
            'exp' => $expiry,
            'sig' => hash_hmac('sha256', '1|' . $expiry, wp_salt('auth')),
        ]);
        $endpoint = new DigestUnsubscribeEndpoint();

        self::assertSame(200, $endpoint->handle($request)->status);
        self::assertSame(200, $endpoint->handle($request)->status);
        self::assertSame(['0', '0'], get_user_meta(1, 'bcc_notif_pref_email_digest'));
        self::assertSame(0, self::service()->sendWeeklyDigest());
        self::assertSame(['m1@example.test'], self::recipients());
    }

    public function testMaxItemsCapsTheEmailAndNotesTheOverflow(): void
    {
        DigestSettings::save(['max_items' => 5]);
        self::member(1, 9);
        self::service()->sendWeeklyDigest(DigestService::TRIGGER_MANUAL);

        $mail = $GLOBALS['__dg_mail'][0];
        self::assertStringContainsString('— 5 notifications', $mail['subject']);
        self::assertSame(5, substr_count($mail['body'], "\n- note "));
        self::assertStringContainsString('capped at 5', $mail['body']);
    }

    // ── preview / test ──────────────────────────────────────────────────

    public function testPreviewSendsNothing(): void
    {
        self::member(1, 2);
        $p = self::service()->previewFor(1);

        self::assertNotNull($p);
        self::assertSame(2, $p['count']);
        self::assertSame([], $GLOBALS['__dg_mail']);
    }

    public function testTheTestEmailGoesOnlyToTheAdminEvenWithNothingUnread(): void
    {
        self::member(2);                                   // another member: must not be mailed
        $GLOBALS['__dg_users'][7] = 'admin@example.test';  // the admin, not opted in, nothing unread

        self::assertSame(DigestService::RESULT_SENT, self::service()->sendTestTo(7));
        self::assertSame(['admin@example.test'], self::recipients());
        self::assertStringStartsWith('[TEST] ', $GLOBALS['__dg_mail'][0]['subject']);
        $mail = $GLOBALS['__dg_mail'][0];
        self::assertStringContainsString('Unsubscribe (one click): ', $mail['body']);
        self::assertStringContainsString('digest/unsubscribe?uid=7', $mail['body']);
        self::assertSame([], DigestSettings::runs(), 'a test is not a run');
    }
}
