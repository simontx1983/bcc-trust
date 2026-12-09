<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit {

    use BCC\Trust\Core\Announcements\AnnouncementPostType;
    use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
    use BCC\Trust\Core\Services\AnnouncementModerationService as Svc;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * F-307 review: the author's takedown / restore bell is deferred past the
     * 30 s undo window and sent only if the RE-READ state still warrants it.
     * An admin's misclick + undo tells the author nothing; a real decision
     * tells them exactly once; a flip-flop inside the window tells them only
     * the final state.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class AnnouncementModerationNoticeDeferralTest extends TestCase
    {
        private const ID = 4242;

        private Svc $svc;

        /** @var list<array{0: int, 1: bool}> bells actually sent */
        private array $sent = [];

        protected function setUp(): void
        {
            // Child process only (see the stub file's header).
            require_once dirname(__DIR__) . '/Stubs/announcement-moderation-notice-stubs.php';
            \BCC\Core\Repositories\PostMetaRepository::reset();
            $GLOBALS['__f307'] = ['posts' => [], 'meta' => [], 'cron' => [], 'logs' => []];
            $post = new \WP_Post();
            $post->ID = self::ID;
            $post->post_type = AnnouncementPostType::POST_TYPE;
            $post->post_author = 7;
            $GLOBALS['__f307']['posts'][self::ID] = $post;
            // Only isHidden()/meta are exercised; the repos are not touched.
            $this->svc  = (new \ReflectionClass(Svc::class))->newInstanceWithoutConstructor();
            $this->sent = [];
        }

        private function setHidden(bool $hidden): void
        {
            $GLOBALS['__f307']['meta'][self::ID][Vis::META_MODERATION_HIDDEN_AT] = $hidden ? '2026-11-12 00:00:00' : '';
        }

        /** Fire every queued bell event once, as cron would after the delay. */
        private function runCron(): void
        {
            $events = $GLOBALS['__f307']['cron'];
            $GLOBALS['__f307']['cron'] = [];
            foreach ($events as $e) {
                self::assertSame(Svc::NOTICE_HOOK, $e['hook']);
                $this->svc->deliverOutcomeNotice((int) $e['args'][0], (bool) $e['args'][1], function (int $id, bool $h): void {
                    $this->sent[] = [$id, $h];
                });
            }
        }

        public function testTheBellIsQueuedPastTheUndoWindowNotSentNow(): void
        {
            $before = time();
            Svc::scheduleOutcomeNotice(self::ID, true);

            self::assertCount(1, $GLOBALS['__f307']['cron']);
            self::assertGreaterThan(30, $GLOBALS['__f307']['cron'][0]['at'] - $before, 'after the 30 s undo window');
            self::assertSame([self::ID, 1], $GLOBALS['__f307']['cron'][0]['args']);
            self::assertSame([], $this->sent);
        }

        public function testAnUndoInsideTheWindowSendsNoBellAtAll(): void
        {
            // Misclick Hide, then Undo (restore) inside the window.
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->setHidden(false);
            Svc::scheduleOutcomeNotice(self::ID, false);

            $this->runCron();

            self::assertSame([], $this->sent, 'the author was never told it went down, so is told nothing');
        }

        public function testANoUndoTakedownSendsExactlyOneBell(): void
        {
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);

            $this->runCron();
            self::assertSame([[self::ID, true]], $this->sent);

            // A duplicate delivery (late or repeated cron) sends nothing more.
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->runCron();
            self::assertSame([[self::ID, true]], $this->sent);
        }

        public function testHideRestoreReHideInsideTheWindowSendsOnlyTheFinalStatesBell(): void
        {
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->setHidden(false);
            Svc::scheduleOutcomeNotice(self::ID, false);
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);

            self::assertCount(2, $GLOBALS['__f307']['cron'], 'one deduped event per (notice, action)');

            $this->runCron();
            self::assertSame([[self::ID, true]], $this->sent);
        }

        public function testALaterRealRestoreIsTold(): void
        {
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->runCron();

            $this->setHidden(false);
            Svc::scheduleOutcomeNotice(self::ID, false);
            $this->runCron();

            self::assertSame([[self::ID, true], [self::ID, false]], $this->sent);
        }

        public function testAnUnreadableNoticeGetsNoBell(): void
        {
            unset($GLOBALS['__f307']['posts'][self::ID]);
            Svc::scheduleOutcomeNotice(self::ID, true);

            $this->runCron();

            self::assertSame([], $this->sent, 'an unreadable notice fails closed: no bell');
            self::assertNotEmpty($GLOBALS['__f307']['logs'], 'the skip is logged');
        }

        // ── F-489: the marker is read through bcc-core's guarded post-meta read ──

        /** A marker nobody could read warrants no bell; the skip is logged and a later delivery re-checks. */
        public function testAnUnreadableTakedownMarkerSendsNoBell(): void
        {
            $this->setHidden(true);
            Svc::scheduleOutcomeNotice(self::ID, true);
            \BCC\Core\Repositories\PostMetaRepository::$failAll = true;

            $this->runCron();

            self::assertSame([], $this->sent, 'no bell on a state nobody could read');
            self::assertNotEmpty($GLOBALS['__f307']['logs'], 'the skip is logged');
            self::assertArrayNotHasKey(Svc::META_LAST_NOTICE, $GLOBALS['__f307']['meta'][self::ID] ?? [], 'not marked as sent');

            // Readable again: the bell is still owed, and goes out once.
            \BCC\Core\Repositories\PostMetaRepository::$failAll = false;
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->runCron();
            self::assertSame([[self::ID, true]], $this->sent);
        }

        /** The read gates (edit, pin, every public read) fail CLOSED: unreadable is taken down. */
        public function testAnUnreadableMarkerReadsAsTakenDownForTheGates(): void
        {
            self::assertFalse(Svc::isTakenDown(self::ID), 'no marker: up');
            self::assertFalse(Svc::isTakenDownOrUnknown(self::ID));

            $this->setHidden(true);
            self::assertTrue(Svc::isTakenDown(self::ID));
            self::assertTrue(Svc::isTakenDownOrUnknown(self::ID));

            \BCC\Core\Repositories\PostMetaRepository::$failAll = true;
            self::assertTrue(Svc::isTakenDown(self::ID), 'closed: a gate refuses on an unreadable marker');
            self::assertNull(Svc::isTakenDownOrUnknown(self::ID), 'the writes see the unknown, not a verdict');
            self::assertTrue($this->svc->isHidden(self::ID));
        }

        /** hide() and restore() never claim a state they could not read: both refuse, write nothing, and log. */
        public function testHideAndRestoreRefuseWhenTheMarkerCannotBeRead(): void
        {
            \BCC\Core\Repositories\PostMetaRepository::$failAll = true;

            self::assertFalse($this->svc->hide(self::ID, 3, 9));
            self::assertFalse($this->svc->restore(self::ID, 3));

            self::assertArrayNotHasKey(Vis::META_MODERATION_HIDDEN_AT, $GLOBALS['__f307']['meta'][self::ID] ?? [], 'no marker written');
            self::assertCount(2, $GLOBALS['__f307']['logs']);
            self::assertStringContainsString('hide refused', $GLOBALS['__f307']['logs'][0]);
            self::assertStringContainsString('restore refused', $GLOBALS['__f307']['logs'][1]);
        }

        /** F-307 B2 (Low a): a scheduler refusal is logged, not swallowed. */
        public function testAFailedScheduleIsLogged(): void
        {
            $GLOBALS['__f307']['schedule_fails'] = true;
            Svc::scheduleOutcomeNotice(self::ID, true);

            self::assertSame([], $GLOBALS['__f307']['cron']);
            self::assertCount(1, $GLOBALS['__f307']['logs']);
            self::assertStringContainsString('could not be scheduled', $GLOBALS['__f307']['logs'][0]);
        }

        /** A successful schedule logs nothing. */
        public function testASuccessfulScheduleLogsNothing(): void
        {
            Svc::scheduleOutcomeNotice(self::ID, true);
            self::assertSame([], $GLOBALS['__f307']['logs']);
        }

        /**
         * F-307 B2 (Low b): a dispatch that throws does NOT mark the bell as
         * sent, so a later delivery still sends it.
         */
        public function testAThrowingDispatchLeavesTheBellUnsentForALaterDelivery(): void
        {
            $this->setHidden(true);

            $sent = $this->svc->deliverOutcomeNotice(self::ID, true, static function (int $id, bool $h): void {
                throw new \RuntimeException('dispatcher down');
            });

            self::assertFalse($sent);
            self::assertArrayNotHasKey(Svc::META_LAST_NOTICE, $GLOBALS['__f307']['meta'][self::ID] ?? []);
            self::assertNotEmpty($GLOBALS['__f307']['logs'], 'the failure is logged');

            // The retry still warrants and sends the bell, then records it.
            Svc::scheduleOutcomeNotice(self::ID, true);
            $this->runCron();
            self::assertSame([[self::ID, true]], $this->sent);
            self::assertSame('hidden', $GLOBALS['__f307']['meta'][self::ID][Svc::META_LAST_NOTICE] ?? null);
        }
    }
}
