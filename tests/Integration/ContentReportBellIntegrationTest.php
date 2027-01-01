<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Services\ContentReportBellService;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FeedActivityFixture.php';
require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * The administrators' bell for a report, over real tables: stored reports,
 * PeepSo's bell table, and the two reads that decide whether it rings.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ContentReportBellService::class)]
#[CoversClass(NotificationRepository::class)]
#[CoversClass(ContentReportRepository::class)]
final class ContentReportBellIntegrationTest extends TestCase
{
    use FeedActivityFixture;
    use PeepSoBlocksTableFixture;

    private const ACT        = 2500000101;
    private const ADMIN      = 975101;
    private const ADMIN_2    = 975102;
    private const REPORTER   = 975103;
    private const REPORTER_2 = 975104;

    protected function setUp(): void
    {
        eval('function get_users(array $args = []): array { return ($args["role"] ?? "") === "administrator" ? ["975101", "975102"] : []; }
              function user_can(int $userId, string $capability): bool { return $capability === "manage_options" && in_array($userId, [975101, 975102], true); }
              function cache_users(array $ids): void {}');
        require_once dirname(__DIR__) . '/Stubs/delegator-group-stubs.php';
        $GLOBALS['__bcc_usermeta']          = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->ensurePeepSoBlocksTable();

        global $wpdb;
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_notifications` (
                not_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                not_user_id BIGINT UNSIGNED NOT NULL,
                not_from_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_module_id INT NOT NULL,
                not_external_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_act_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_type VARCHAR(64) NOT NULL,
                not_message TEXT NOT NULL,
                not_timestamp DATETIME NOT NULL,
                not_read TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (not_id)
            )"
        ), $wpdb->last_error);
        $this->cleanUp();
        $this->seedFeedActivity(self::ACT, self::ACT);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->cleanUp();
        $this->removeFeedActivities();
        $this->removePeepSoBlocksTable();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}peepso_notifications` WHERE not_user_id IN (%d, %d)", self::ADMIN, self::ADMIN_2));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . TableRegistry::contentReports() . ' WHERE reporter_user_id IN (%d, %d)', self::REPORTER, self::REPORTER_2));
    }

    /** File it, then ring, as `bcc_content_reported` does. */
    private function report(int $reporter = self::REPORTER, string $kind = 'feed_item', int $id = self::ACT): void
    {
        self::assertGreaterThan(0, (new ContentReportRepository())->create($reporter, $kind, $id, 'spam', ''));
        Plugin::instance()->contentReportBellService()->onContentReported($reporter, $kind, $id);
    }

    /** @return list<string> "administrator thing/act: message", oldest first */
    private function bells(): array
    {
        global $wpdb;
        /** @var list<object> $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT not_user_id, not_external_id, not_act_id, not_message FROM `{$wpdb->prefix}peepso_notifications`
              WHERE not_user_id IN (%d, %d) AND not_type = %s ORDER BY not_id",
            self::ADMIN,
            self::ADMIN_2,
            NotificationType::CONTENT_REPORT_FILED
        ));

        return array_map(static fn (object $r): string => "{$r->not_user_id} {$r->not_external_id}/{$r->not_act_id}: {$r->not_message}", $rows);
    }

    /** ⭐ */
    public function testOneBellPerThingUntilThatAdministratorHasReadTheirs(): void
    {
        $post = self::ACT . '/' . self::ACT . ': A post was reported. Open the reports queue to check it.';

        $this->report();
        $first = [self::ADMIN . ' ' . $post, self::ADMIN_2 . ' ' . $post];
        self::assertSame($first, $this->bells());

        $this->report(self::REPORTER_2);
        self::assertSame($first, $this->bells(), 'both are unread');

        $repository = new NotificationRepository();
        $id         = (int) ($repository->findForUser(self::ADMIN, 10, 0)[0]->not_id ?? 0);
        self::assertTrue($repository->markRead(self::ADMIN, $id));
        Plugin::instance()->contentReportBellService()->onContentReported(self::REPORTER, 'feed_item', self::ACT);
        self::assertSame([...$first, self::ADMIN . ' ' . $post], $this->bells(), 'only the one who read theirs hears again');
    }

    /** An announcement and a post with the same number are two things. */
    public function testAnAnnouncementIsNotThePostWithItsNumber(): void
    {
        $this->report();
        $this->report(kind: 'announcement');

        self::assertCount(4, $this->bells());
        self::assertSame(self::ADMIN . ' ' . self::ACT . '/0: An announcement was reported. Open the reports queue to check it.', $this->bells()[2]);
    }

    public function testACommentIsCalledAComment(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update($wpdb->prefix . 'peepso_activities', ['act_comment_object_id' => 5, 'act_comment_module_id' => 1], ['act_id' => self::ACT]));
        $wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => self::ACT]);

        $this->report();

        self::assertStringEndsWith(': A comment was reported. Open the reports queue to check it.', $this->bells()[0]);
    }

    /** The day is the last 24 hours in the site's own time, in which reports are stored. Reports of other members don't count. */
    public function testTheCountIsTheReportersLastDay(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_test_site_utc_offset'] = -6 * 3600;
        $reports = new ContentReportRepository();
        foreach ([1, 2, 3] as $i) {
            $reports->create(self::REPORTER, 'feed_item', self::ACT + $i, 'spam', '');
        }
        $reports->create(self::REPORTER_2, 'feed_item', self::ACT + 1, 'spam', '');
        foreach ([1 => 25, 2 => 23] as $i => $hoursAgo) {
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . TableRegistry::contentReports() . ' SET created_at = DATE_SUB(%s, INTERVAL %d HOUR) WHERE reporter_user_id = %d AND target_id = %d',
                current_time('mysql'),
                $hoursAgo,
                self::REPORTER,
                self::ACT + $i
            ));
        }

        self::assertSame(2, $reports->countFiledInLastDayOrUnknown(self::REPORTER));
        self::assertSame(0, $reports->countFiledInLastDayOrUnknown(self::ADMIN));
        unset($GLOBALS['__bcc_test_site_utc_offset']);
    }

    /** The limit is on bells: the eleventh report is stored like the others. */
    public function testTheEleventhThingOfADayIsStoredWithoutABell(): void
    {
        for ($i = 0; $i <= 10; $i++) {
            $this->report(id: self::ACT + $i);
        }

        self::assertCount(20, $this->bells(), 'ten things, two administrators');
        self::assertSame(11, (new ContentReportRepository())->countFiledInLastDayOrUnknown(self::REPORTER));
        $this->report(self::REPORTER_2, id: self::ACT + 10);
        self::assertCount(22, $this->bells(), 'another member still rings');
    }

    /** ⭐ A read that did not run is never "nobody has one". */
    public function testAFailedReadSaysSo(): void
    {
        $this->report();

        $GLOBALS['wpdb']->failQueriesMatching = '/DISTINCT not_user_id|SELECT COUNT/';
        self::assertNull((new ContentReportRepository())->countFiledInLastDayOrUnknown(self::REPORTER));
        $this->report(self::REPORTER_2);
        try {
            (new NotificationRepository())->recipientsWithUnreadBell([self::ADMIN], NotificationType::CONTENT_REPORT_FILED, self::ACT, self::ACT);
            self::fail('expected a RepositoryReadFailure');
        } catch (RepositoryReadFailure) {
        }
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertCount(2, $this->bells(), 'both checks failed: nothing would stop a flood');
        self::assertSame([self::ADMIN], (new NotificationRepository())->recipientsWithUnreadBell([self::ADMIN, self::REPORTER], NotificationType::CONTENT_REPORT_FILED, self::ACT, self::ACT));
        self::assertSame([], (new NotificationRepository())->recipientsWithUnreadBell([self::ADMIN], NotificationType::REACTION, self::ACT, self::ACT), 'another kind of bell');
    }
}
