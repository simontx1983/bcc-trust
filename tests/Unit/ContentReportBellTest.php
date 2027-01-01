<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\ContentReportBellService;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\NotificationViewService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Administrators hear about a report: who, how often, and what stops it.
 * The two reads run for real in ContentReportBellIntegrationTest; here each
 * answers what a test says, or fails.
 */
#[CoversClass(ContentReportBellService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ContentReportBellTest extends TestCase
{
    private const ADMIN    = 1;
    private const ADMIN_2  = 2;
    private const REPORTER = 9;
    private const ACT      = 700;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/content-report-bell-stubs.php';
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        $GLOBALS['__crb']     = ['admins' => [self::ADMIN, self::ADMIN_2], 'capable' => [self::ADMIN, self::ADMIN_2], 'filed' => 1, 'unread' => [], 'comments' => [], 'primed' => [], 'hooks' => []];
        $GLOBALS['wpdb']      = new \ReportBellWpdb();
    }

    private static function service(): ContentReportBellService
    {
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new ContentReportBellService(
            new ContentReportRepository(),
            new NotificationRepository(),
            new CommentRepository(),
            new NotificationDispatcher(
                $bare(PageOwnerResolver::class),
                new PushDispatcher($bare(PushSubscriptionRepository::class)),
                $bare(CommentRepository::class),
                static fn (int $actId, int $viewerId): bool => true
            )
        );
    }

    /** @return list<int> who was rung */
    private static function report(string $kind = 'feed_item', int $id = self::ACT, int $reporter = self::REPORTER): array
    {
        $GLOBALS['__bcc_mna']['bells'] = [];
        self::service()->onContentReported($reporter, $kind, $id);

        return array_column($GLOBALS['__bcc_mna']['bells'], 'to');
    }

    public function testEveryAdministratorIsToldInTheAppOnly(): void
    {
        self::assertSame([self::ADMIN, self::ADMIN_2], self::report());

        self::assertSame([
            'to' => self::ADMIN, 'from' => self::ADMIN, 'type' => 'bcc_content_report_filed', 'external_id' => self::ACT, 'act_id' => self::ACT,
            'message' => 'A post was reported. Open the reports queue to check it.',
        ], $GLOBALS['__bcc_mna']['bells'][0]);
        self::assertSame([self::ADMIN, self::ADMIN_2], array_column($GLOBALS['__bcc_mna']['bells'], 'from'), 'no other administrator is named');
        self::assertSame([[], []], [$GLOBALS['__bcc_mna']['pushes'], $GLOBALS['__bcc_mna']['logs']], 'no push, nothing to log');
        self::assertContains(NotificationType::CONTENT_REPORT_FILED, NotificationType::BELL_ONLY, 'and not in the email digest');
        self::assertSame([[self::ADMIN, self::ADMIN_2]], $GLOBALS['__crb']['primed'], 'the accounts are read once for all');
    }

    /** What the bell says and where it leads name no member, place or reason. */
    public function testTheSentenceFitsWhatWasReported(): void
    {
        $GLOBALS['__crb']['comments'] = [701];
        self::report('feed_item', 701);
        self::assertSame('A comment was reported. Open the reports queue to check it.', $GLOBALS['__bcc_mna']['bells'][0]['message']);
        self::assertSame([701, 701], [$GLOBALS['__bcc_mna']['bells'][0]['external_id'], $GLOBALS['__bcc_mna']['bells'][0]['act_id']]);

        self::report('announcement', 701);
        self::assertSame('An announcement was reported. Open the reports queue to check it.', $GLOBALS['__bcc_mna']['bells'][0]['message']);
        self::assertSame([701, 0], [$GLOBALS['__bcc_mna']['bells'][0]['external_id'], $GLOBALS['__bcc_mna']['bells'][0]['act_id']], 'never taken for the post with the same number');

        $link = new \ReflectionMethod(NotificationViewService::class, 'resolveLink');
        self::assertSame('/admin/moderation', $link->invoke(null, NotificationType::CONTENT_REPORT_FILED, 701, 0, 'someone'));
    }

    public function testOnlyThoseWhoMayOpenTheQueueAndNotTheReporter(): void
    {
        $GLOBALS['__crb']['capable'] = [self::ADMIN_2];
        self::assertSame([self::ADMIN_2], self::report());
        self::assertSame([], self::report(reporter: self::ADMIN_2));

        $GLOBALS['__crb']['admins'] = [];
        self::assertSame([], self::report());
        self::assertSame([], $GLOBALS['__bcc_mna']['logs']);
    }

    /** Each administrator on their own: one has read theirs, the other has not. */
    public function testOneBellPerThingUntilItIsRead(): void
    {
        $GLOBALS['__crb']['unread'] = [self::ADMIN];
        self::assertSame([self::ADMIN_2], self::report());

        $GLOBALS['__crb']['unread'] = [self::ADMIN, self::ADMIN_2];
        self::assertSame([], self::report());

        $GLOBALS['__crb']['unread'] = [];
        self::assertSame([self::ADMIN, self::ADMIN_2], self::report());
    }

    public function testOneMemberRingsForTenThingsADay(): void
    {
        $GLOBALS['__crb']['filed'] = 10;
        self::assertSame([self::ADMIN, self::ADMIN_2], self::report());
        $GLOBALS['__crb']['filed'] = 11;
        self::assertSame([], self::report());
    }

    /** ⭐ One failed check costs no bell, because the other still holds. Both failed: nothing would stop a flood. */
    public function testAFailedCheckRingsOnlyWhileTheOtherOneHolds(): void
    {
        $GLOBALS['__crb']['filed']  = null;
        $GLOBALS['__crb']['unread'] = [self::ADMIN];
        self::assertSame([self::ADMIN_2], self::report(), 'the count failed, the unread bell still counts');

        $GLOBALS['__crb']['filed']  = 10;
        $GLOBALS['__crb']['unread'] = null;
        self::assertSame([self::ADMIN, self::ADMIN_2], self::report(), 'the unread check failed');
        $GLOBALS['__crb']['filed'] = 11;
        self::assertSame([], self::report(), 'the limit still holds');

        $GLOBALS['__crb']['filed'] = null;
        self::assertSame([], self::report(), 'both failed');
        self::assertNotSame([], $GLOBALS['__bcc_mna']['logs']);
    }

    /** ⭐ The report is stored before; nothing here may reach the member who filed it. */
    public function testABellThatFailsNeverReachesTheReporter(): void
    {
        ContentReportBellService::register();
        self::assertSame([['bcc_content_reported', 40, 3]], array_map(static fn (array $h): array => [$h[0], $h[2], $h[3]], $GLOBALS['__crb']['hooks']));

        $plugin = (new \ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Plugin::class, 'instance'))->setValue(null, $plugin);
        $property = new \ReflectionProperty(Plugin::class, 'contentReportBellService');

        $property->setValue($plugin, self::service());
        ($GLOBALS['__crb']['hooks'][0][1])(self::REPORTER, 'feed_item', self::ACT);
        self::assertCount(2, $GLOBALS['__bcc_mna']['bells']);

        $GLOBALS['__crb']['throws'] = true;
        ($GLOBALS['__crb']['hooks'][0][1])(self::REPORTER, 'feed_item', self::ACT);
        self::assertCount(2, $GLOBALS['__bcc_mna']['bells']);
        self::assertSame(['[ContentReportBellService] report bell failed'], $GLOBALS['__bcc_mna']['logs']);
    }

    /** One bell that can't be written doesn't cost the next administrator theirs. */
    public function testOneFailedBellDoesNotCostTheNext(): void
    {
        $GLOBALS['__bcc_mna']['bell_write_throws_for'] = self::ADMIN;
        self::assertSame([self::ADMIN_2], self::report());
        self::assertSame(['[NotificationDispatcher] report bell failed'], $GLOBALS['__bcc_mna']['logs']);
    }
}
