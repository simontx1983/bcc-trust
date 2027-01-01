<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Services\AutoHideService;
use BCC\Trust\Core\Services\CommentService;
use BCC\Trust\Core\Services\ContentReportService;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Core\Support\FeedItemGate;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Services\RankCredibilityGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';
require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * The whole read of a comment thread for a member with blocks: the real
 * service, repositories and rows. The list, its reply counts and the post's
 * comment count leave out the same comments, and the number of statements does
 * not grow with the page. No reader's count enters the shared hot page.
 *
 * And a comment on its way out of the thread: reported, hidden, in the staff
 * queue, restored.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CommentService::class)]
#[CoversClass(ContentReportService::class)]
#[CoversClass(ModerationQueueService::class)]
final class CommentThreadBlocksIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const POSTER  = 979501;
    private const VIEWER  = 979502;
    private const BLOCKED = 979503;
    private const OTHER   = 979504;

    private const POST  = 979600;
    private const FIRST = 979610; // comments: act and post id

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/blog-activity-row-stubs.php';

        $this->buildTables();
        $this->clean();
        foreach ([self::POSTER, self::VIEWER, self::BLOCKED, self::OTHER] as $user) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $user, 'user_login' => 'u' . $user, 'display_name' => 'U' . $user]), $wpdb->last_error);
        }
        $this->row(self::POST, self::POSTER, 'peepso-post', 0);
        $this->seedBlock(self::VIEWER, self::BLOCKED);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->clean();
        $this->removePeepSoBlocksTable();
        unset($GLOBALS['__bcc_current_user'], $GLOBALS['__bcc_site_admins']);
    }

    public function testAReplyCountCountsTheRepliesTheReaderIsShown(): void
    {
        $this->comment(0, self::OTHER);
        $this->comment(1, self::OTHER, 0);
        $this->comment(2, self::BLOCKED, 0);

        self::assertSame(['comment_979610' => 2, 'comment_979611' => 0, 'comment_979612' => 0], $this->replyCounts(self::OTHER), 'control: without a block');
        self::assertSame(['comment_979610' => 1, 'comment_979611' => 0], $this->replyCounts(self::VIEWER));
    }

    public function testThePostsCountIsTheNumberOfCommentsItsReaderGets(): void
    {
        $this->comment(0, self::OTHER);
        $this->comment(1, self::BLOCKED);
        $this->comment(2, self::VIEWER);

        foreach ([self::VIEWER => 2, self::OTHER => 3, 0 => 3] as $viewer => $expected) {
            self::assertCount($expected, $this->replyCounts($viewer), "the thread, viewer {$viewer}");
            $post = Plugin::instance()->feedRankingService()->getActivityById(self::POST, $viewer);
            self::assertSame($expected, $post['comment_count'] ?? null, "the post, viewer {$viewer}");
        }
    }

    /**
     * A comment hidden by moderation is gone from the thread and from both
     * counts, for its writer and an administrator too; its reply stays. It is
     * still a comment to the gates that ask. Restored, everything is back.
     */
    public function testACommentHiddenByModerationIsGoneForEverybodyUntilItIsRestored(): void
    {
        $this->comment(0, self::OTHER);
        $this->comment(1, self::OTHER, 0);
        $this->comment(2, self::POSTER, 0);
        $this->comment(3, self::POSTER, 1);
        $GLOBALS['__bcc_site_admins'] = [self::VIEWER];
        $before = ['comment_979610' => 2, 'comment_979611' => 1, 'comment_979612' => 0, 'comment_979613' => 0];
        $during = ['comment_979610' => 1, 'comment_979612' => 0, 'comment_979613' => 0];
        $hidden = Plugin::instance()->hiddenActivityRepository();
        $repo   = Plugin::instance()->commentRepository();
        $check  = function (array $expected, string $when) use ($repo): void {
            foreach ([self::OTHER => 'its writer', self::VIEWER => 'an administrator', self::POSTER => 'the post\'s author', 0 => 'signed out'] as $viewer => $who) {
                foreach (['new', 'top', 'relevant'] as $sort) {
                    self::assertSame($expected, $this->replyCounts($viewer, $sort), "{$when}, {$who}, {$sort}");
                }
                $post = Plugin::instance()->feedRankingService()->getActivityById(self::POST, $viewer);
                self::assertSame(count($expected), $post['comment_count'] ?? null, "{$when}, the post, {$who}");
            }
            self::assertSame([self::POST => count($expected)], $repo->countsByParentPostIds([self::POST]), "{$when}, the count for nobody");
        };

        $check($before, 'before');
        self::assertTrue($hidden->add(self::FIRST + 1, self::VIEWER, 'admin_action'));
        try {
            $check($during, 'hidden');
            self::assertNotNull($repo->getCommentMeta(self::FIRST + 1));
            self::assertTrue(FeedItemGate::isCommentAct(self::FIRST + 1), 'never taken for a post');
            self::assertSame(
                (string) (self::FIRST + 1),
                (string) get_post_meta(self::FIRST + 3, CommentRepository::PARENT_META_KEY, true),
                'the reply keeps its link, so it goes back to its place'
            );
        } finally {
            self::assertTrue($hidden->remove(self::FIRST + 1));
        }
        $check($before, 'restored');
    }

    /** Not knowing whether the table is there is no reason to show a hidden comment. */
    public function testAnUnreadableTableProbeKeepsAHiddenCommentOut(): void
    {
        global $wpdb;
        $this->comment(0, self::OTHER);
        $this->comment(1, self::OTHER, 0);
        $hidden = Plugin::instance()->hiddenActivityRepository();
        $repo   = Plugin::instance()->commentRepository();
        self::assertTrue($hidden->add(self::FIRST + 1, 0, 'autohide_threshold'));
        try {
            TableRegistry::flushExistenceCache();
            $wpdb->failQueriesMatching = "/^SHOW TABLES LIKE '[^']*bcc_hidden_activities'$/";
            $rows    = $repo->listByParentPostId(self::POST, 'new', null, null, 50, 0);
            $count   = $repo->countsByParentPostIds([self::POST]);
            $replies = $repo->replyCountsByParentActIds(self::POST, [self::FIRST], 0);
            self::assertSame(3, $wpdb->injectedFailures, 'the fault must actually have fired, once per read');
        } finally {
            $wpdb->clearFaultInjection();
            self::assertTrue($hidden->remove(self::FIRST + 1));
        }
        self::assertSame([self::FIRST], array_map(static fn (object $row): int => (int) $row->act_id, $rows));
        self::assertSame([self::POST => 1], $count);
        self::assertSame([], $replies);
    }

    /** A page stays full: a hidden comment is left out before the page is cut. */
    public function testAHiddenCommentLeavesNoGapInAPage(): void
    {
        for ($n = 0; $n < 4; $n++) {
            $this->comment($n, self::OTHER);
        }
        $hidden = Plugin::instance()->hiddenActivityRepository();
        self::assertTrue($hidden->add(self::FIRST + 2, 0, 'autohide_threshold'));
        try {
            $first = Plugin::instance()->commentService()->listByFeedId('feed_' . self::POST, 0, 'new', null, 2);
            self::assertSame(['comment_979613', 'comment_979611'], array_column($first['items'], 'id'));
            $second = Plugin::instance()->commentService()->listByFeedId('feed_' . self::POST, 0, 'new', $first['next_cursor'], 2);
            self::assertSame(['comment_979610'], array_column($second['items'], 'id'));
        } finally {
            self::assertTrue($hidden->remove(self::FIRST + 2));
        }
    }

    /** It is built signed out, whoever asks first. */
    public function testTheSharedHotPageHoldsTheSignedOutCount(): void
    {
        $this->comment(0, self::OTHER);
        $this->comment(1, self::BLOCKED);

        foreach ([self::VIEWER, 0] as $viewer) {
            $GLOBALS['__bcc_test_object_cache'] = [];
            $GLOBALS['__bcc_current_user']      = $viewer;
            Plugin::instance()->feedRankingService()->getFeed($viewer, 'for_you', null, 20);
            Plugin::instance()->feedRankingService()->getHotFeed(null, 20, $viewer);

            $stored = [];
            array_walk_recursive($GLOBALS['__bcc_test_object_cache'], static function ($value, $key) use (&$stored): void {
                if ($key === 'comment_count') {
                    $stored[] = $value;
                }
            });
            self::assertContains(2, $stored, "control: the page is stored with its count, first asked by {$viewer}");
            self::assertNotContains(1, $stored, "and never with the reader's");
        }
    }

    public function testALongerThreadCostsNoMoreStatements(): void
    {
        global $wpdb;
        $this->comment(0, self::OTHER);
        $this->comment(1, self::BLOCKED);

        $cost = function () use ($wpdb): int {
            $GLOBALS['__bcc_test_object_cache'] = [];
            $wpdb->resetQueryCount();
            $this->replyCounts(self::VIEWER);

            return $wpdb->queryCount;
        };

        $cost(); // whatever is only read once per process
        $short = $cost();
        for ($n = 2; $n < 60; $n++) {
            $this->comment($n, $n % 2 === 0 ? self::OTHER : self::BLOCKED);
        }
        self::assertSame($short, $cost());
        self::assertCount(30, $this->replyCounts(self::VIEWER));
    }

    /** The rule of CommentService::deleteComment(): one's own, and every one for a site administrator. */
    public function testDeleteIsOfferedToTheWriterAndToAnAdministrator(): void
    {
        $this->comment(0, self::OTHER);
        $this->comment(1, self::POSTER);
        $GLOBALS['__bcc_site_admins'] = [self::VIEWER];

        $offered = function (int $viewer): array {
            $allowed = array_column($this->thread($viewer), 'permissions', 'id');
            ksort($allowed);

            return array_map(static fn (array $permissions): bool => $permissions['can_delete']['allowed'], array_values($allowed));
        };

        self::assertSame([true, true], $offered(self::VIEWER), 'an administrator');
        self::assertSame([true, false], $offered(self::OTHER), 'their own only');
        self::assertSame([false, true], $offered(self::POSTER), 'not everything under their own post');
        self::assertSame([false, false], $offered(self::BLOCKED), 'a member who wrote neither');
        self::assertSame([false, false], $offered(0), 'signed out');
    }

    /**
     * The post and its comments come with their helpful marks, each reader
     * with their own. When the marks cannot be read, both still come, without.
     */
    public function testThePostAndItsCommentsCarryTheirHelpfulMarks(): void
    {
        global $wpdb;
        $this->comment(0, self::OTHER);
        $this->comment(1, self::OTHER);
        $marks = Plugin::instance()->helpfulMarkRepository();
        foreach ([[self::POST, self::OTHER], [self::POST, self::VIEWER], [self::FIRST, self::VIEWER]] as [$act, $member]) {
            self::assertGreaterThan(0, $marks->addMark($act, $member));
        }
        $shown = function (int $viewer): array {
            $post = Plugin::instance()->feedRankingService()->getActivityById(self::POST, $viewer);
            self::assertNotNull($post);
            $rows = array_column([$post, ...$this->thread($viewer)], null, 'id');
            ksort($rows);

            return array_map(
                static fn (array $row): array => array_intersect_key($row, ['helpful_count' => 1, 'viewer_has_marked' => 1]),
                $rows
            );
        };
        $pair = static fn (int $count, bool $mine): array => ['helpful_count' => $count, 'viewer_has_marked' => $mine];
        $of   = static fn (array $first, array $second, array $post): array => ['comment_979610' => $first, 'comment_979611' => $second, 'feed_979600' => $post];

        self::assertSame($of($pair(1, true), $pair(0, false), $pair(2, true)), $shown(self::VIEWER));
        self::assertSame($of($pair(1, false), $pair(0, false), $pair(2, true)), $shown(self::OTHER));
        self::assertSame($of($pair(1, false), $pair(0, false), $pair(2, false)), $shown(0), 'signed out');

        $wpdb->failQueriesMatching = '/bcc_trust_helpful_marks/';
        self::assertSame($of([], [], []), $shown(self::VIEWER), 'the marks cannot be read');
        self::assertSame(2, $wpdb->injectedFailures, 'the fault must actually have fired, once per read');
    }

    public function testANewCommentComesBackAsTheListWouldShowIt(): void
    {
        $GLOBALS['__bcc_add_comment'] = function (): int {
            $this->comment(0, self::OTHER);

            return self::FIRST;
        };
        $GLOBALS['__bcc_current_user'] = self::OTHER;

        $created = Plugin::instance()->commentService()->createComment('feed_' . self::POST, self::OTHER, 'text')['comment'] ?? null;

        self::assertNotNull($created);
        [$listed] = $this->thread(self::OTHER);
        $counts   = ['helpful_count' => 0, 'viewer_has_marked' => false, 'stoke_count' => 0, 'viewer_has_stoked' => false];
        self::assertEquals($counts, array_intersect_key($created, $counts));
        self::assertEquals($counts, array_intersect_key($listed, $counts));
    }

    /** As on a post: a signed-in member, on what somebody else wrote. */
    public function testReportIsOfferedOnOtherPeoplesComments(): void
    {
        $this->comment(0, self::OTHER);
        $offered = fn (int $viewer): array => $this->thread($viewer)[0]['permissions']['can_report'];

        self::assertSame(['allowed' => true, 'unlock_hint' => null], $offered(self::POSTER));
        self::assertSame(['allowed' => false, 'unlock_hint' => null], $offered(self::OTHER));
        self::assertSame(['allowed' => false, 'unlock_hint' => 'Sign in to report.'], $offered(0));
    }

    // ── reported ─────────────────────────────────────────────────────

    /** Its own number is what is reported, counted, hidden and restored; the post is untouched. */
    public function testThreeReportsHideACommentUntilStaffRestoreIt(): void
    {
        $this->comment(0, self::BLOCKED);
        $this->comment(1, self::BLOCKED);
        $queue = Plugin::instance()->moderationQueueService();
        $shown = ['comment_979610' => 0, 'comment_979611' => 0];

        self::assertSame(
            ['error' => 'bcc_invalid_request', 'message' => "You can't report your own comment."],
            $this->report(self::BLOCKED, self::FIRST)
        );
        $reports = [];
        foreach ([self::OTHER, self::POSTER, self::VIEWER] as $reporter) { // VIEWER has blocked its writer
            self::assertSame($shown, $this->replyCounts(0), 'not hidden yet');
            $filed = $this->report($reporter, self::FIRST);
            self::assertSame('created', $filed['status'] ?? null, (string) ($filed['message'] ?? ''));
            $reports[] = $filed['report_id'];
        }
        self::assertSame(['comment_979611' => 0], $this->replyCounts(0), 'the other comment stays');
        self::assertSame('bcc_not_found', $this->report(self::OTHER + 1, self::FIRST)['error'] ?? null, 'nobody sees it any more');

        $restored = $queue->resolve($reports[0], ModerationQueueService::ACTION_RESTORE, self::POSTER);
        self::assertTrue($restored['ok'] ?? false);
        self::assertSame($shown, $this->replyCounts(0));

        $undone = $queue->undo((string) ($restored['undo']['token'] ?? ''), self::POSTER);
        self::assertTrue($undone['ok'] ?? false);
        self::assertSame(['comment_979611' => 0], $this->replyCounts(0), 'the restore undone');
    }

    /** Staff see a comment as one: its text or picture, its writer, and a link to the post it is under. */
    public function testTheStaffQueueShowsAReportedComment(): void
    {
        global $wpdb;
        $this->comment(0, self::BLOCKED);
        $this->comment(1, self::BLOCKED, 0);
        $picture = ['kind' => 'photo', 'url' => 'https://example.test/a.jpg', 'width' => 4, 'height' => 3];
        update_post_meta(self::FIRST + 1, CommentRepository::MEDIA_META_KEY, (string) json_encode($picture + ['attachment_id' => 12]));
        self::assertNotFalse($wpdb->update(
            $wpdb->posts,
            ['post_excerpt' => '', 'post_content' => \BCC\Core\PeepSo\PeepSoCommentWriter::EMPTY_BODY_PLACEHOLDER],
            ['ID' => self::FIRST + 1]
        ));
        foreach ([self::POST, self::FIRST, self::FIRST + 1] as $reported) {
            self::assertTrue($this->report(self::OTHER, $reported)['ok'] ?? false);
        }

        $all = $this->queue();
        self::assertSame('status', $all[self::POST]['target']['post_kind']);
        self::assertNull($all[self::POST]['target']['media']);
        self::assertNotSame('', $all[self::POST]['target']['post_url']);
        foreach ([self::FIRST => ['text', null], self::FIRST + 1 => ['', $picture]] as $id => [$text, $media]) {
            $target = $all[$id]['target'];
            self::assertSame(
                ['comment', $text, $media, self::BLOCKED, $all[self::POST]['target']['post_url']],
                [$target['post_kind'], $target['preview'], $target['media'], $target['author_id'], $target['post_url']]
            );
        }
        self::assertSame(
            [(string) self::POST],
            $wpdb->get_col('SELECT act_id FROM ' . TableRegistry::postShortcodes() . ' WHERE act_id BETWEEN 979600 AND 979699'),
            'a comment gets no link of its own'
        );

        self::assertSame([self::FIRST, self::FIRST + 1], array_keys($this->queue('comment')));
        self::assertSame([self::POST], array_keys($this->queue('status')));
    }

    /** A comment must not pass for a post because a read failed. */
    public function testTheStaffQueueWaitsWhenCommentsCannotBeTold(): void
    {
        global $wpdb;
        $this->comment(0, self::BLOCKED);
        self::assertTrue($this->report(self::OTHER, self::FIRST)['ok'] ?? false);

        $wpdb->failQueriesMatching = '/AS parent_author_id/';
        $this->expectException(RepositoryReadFailure::class);
        $this->queue();
    }

    /**
     * Somebody who reported a comment before reports it again. For a reason
     * staff must see first their one report takes it and is filed anew; for
     * every other reason, and for the same one again, nothing changes.
     */
    public function testAReasonStaffMustSeeFirstReplacesTheReportersEarlierOne(): void
    {
        global $wpdb;
        $this->comment(0, self::BLOCKED);
        $table = TableRegistry::contentReports();
        $row   = static fn (): array => get_object_vars($wpdb->get_results("SELECT id, reason_code, comment, status, resolved_by, resolved_at FROM {$table} WHERE target_id = " . self::FIRST)[0]);
        $file  = static function (string $reason, string $text = '') use ($wpdb): array {
            $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%bcc\\_rl\\_%' OR option_name LIKE '%throttle%'");

            return Plugin::instance()->contentReportService()->fileReport(self::OTHER, 'feed_item', self::FIRST, $reason, $text);
        };

        self::assertSame('created', $file('spam', 'First words.')['status'] ?? null);
        $id = (int) $row()['id'];
        $wpdb->query("UPDATE {$table} SET status = 2, resolved_by = 1, resolved_at = '2026-01-01 00:00:00', created_at = '2026-01-01 00:00:00' WHERE id = {$id}");

        self::assertSame(['ok' => true, 'report_id' => 0, 'status' => 'existing'], $file('hate', 'Other words.'));
        self::assertSame(['spam', '2'], [$row()['reason_code'], (string) $row()['status']]);

        self::assertSame(['ok' => true, 'report_id' => $id, 'status' => 'created'], $file('under_18', 'New words.'));
        self::assertSame(['id' => (string) $id, 'reason_code' => 'under_18', 'comment' => 'New words.', 'status' => '0', 'resolved_by' => null, 'resolved_at' => null], array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row()));
        self::assertSame(1, Plugin::instance()->contentReportRepository()->countFiledInLastDayOrUnknown(self::OTHER), 'it counts as filed now');

        self::assertSame('existing', $file('under_18', 'Again.')['status'] ?? null, 'the same one again');
        self::assertSame('New words.', $row()['comment']);
        self::assertSame(['ok' => true, 'report_id' => $id, 'status' => 'created'], $file('child_abuse'));
        self::assertNull($row()['comment']);

        $told = static fn (): array => array_values(array_filter($GLOBALS['__bcc_actions'] ?? [], static fn (mixed $a): bool => is_array($a) && $a[0] === 'bcc_content_reported'));
        $GLOBALS['__bcc_actions'] = [];
        foreach (['/SET reason_code/', '/SELECT id FROM \S*content_reports/'] as $broken) {
            $wpdb->failQueriesMatching = $broken;
            self::assertSame('bcc_unavailable', $file('intimate_picture')['error'] ?? null, 'not stored is never an ok: ' . $broken);
            $wpdb->clearFaultInjection();
            self::assertSame('child_abuse', $row()['reason_code'], $broken);
        }
        self::assertSame([], $told());
        self::assertSame(['ok' => true, 'report_id' => $id, 'status' => 'created'], $file('intimate_picture'), 'the next try');
        self::assertSame([['bcc_content_reported', self::OTHER, 'feed_item', self::FIRST, $id, 'intimate_picture']], $told(), 'announced once');
    }

    // ── fixture ──────────────────────────────────────────────────────

    /**
     * POST /me/reports, and then what its listener does. Every reporter here
     * is credible: who is has its own suite.
     *
     * @return array<string, mixed>
     */
    private function report(int $reporter, int $actId): array
    {
        $filed = Plugin::instance()->contentReportService()->fileReport($reporter, 'feed_item', $actId, 'spam', '');
        if (isset($filed['report_id'])) {
            $credible = $this->createStub(RankCredibilityGate::class);
            $credible->method('isCredible')->willReturn(true);
            (new AutoHideService(Plugin::instance()->contentReportRepository(), Plugin::instance()->hiddenActivityRepository(), $credible))
                ->onContentReported($reporter, 'feed_item', $actId, $filed['report_id'], 'spam');
        }

        return $filed;
    }

    /** @return array<int, array<string, mixed>> this suite's rows, by what was reported */
    private function queue(?string $kind = null): array
    {
        $items = Plugin::instance()->moderationQueueService()->getQueue(0, 1, 50, ['post_kind' => $kind])['items'];
        $items = array_combine(array_map(static fn (array $item): int => $item['target']['target_id'], $items), $items);
        ksort($items);

        return array_filter($items, static fn (int $id): bool => $id >= self::POST && $id < self::POST + 100, ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, int> comment id => reply count, by id */
    private function replyCounts(int $viewer, string $sort = 'new'): array
    {
        $counts = array_column($this->thread($viewer, $sort), 'reply_count', 'id');
        ksort($counts);

        return $counts;
    }

    /** @return list<array<string, mixed>> */
    private function thread(int $viewer, string $sort = 'new'): array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;
        $result = Plugin::instance()->commentService()->listByFeedId('feed_' . self::POST, $viewer, $sort, null, 50);
        self::assertArrayNotHasKey('error', $result, (string) ($result['message'] ?? ''));

        return $result['items'];
    }

    private function comment(int $n, int $author, ?int $replyTo = null): void
    {
        $this->row(self::FIRST + $n, $author, 'peepso-comment', self::POST);
        if ($replyTo !== null) {
            update_post_meta(self::FIRST + $n, CommentRepository::PARENT_META_KEY, (string) (self::FIRST + $replyTo));
        }
    }

    private function row(int $id, int $author, string $type, int $commentOn): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_author' => $author,
            'post_excerpt' => 'text', 'post_content' => 'text', 'post_date_gmt' => '2026-01-01 10:00:00',
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(PeepSoActivitiesTable::name(), [
            'act_id' => $id, 'act_external_id' => $id, 'act_module_id' => '1', 'act_owner_id' => $author,
            'act_comment_object_id' => $commentOn, 'act_comment_module_id' => $commentOn === 0 ? 0 : 1,
        ]), $wpdb->last_error);
    }

    private function buildTables(): void
    {
        global $wpdb;
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach (['post_excerpt' => 'TEXT NULL', 'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
            }
        }
        PeepSoActivitiesTable::ensure();
        $this->ensurePeepSoBlocksTable();
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL,
            usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
            usr_profile_acc TINYINT NOT NULL DEFAULT 10,
            PRIMARY KEY (usr_id)
        ) DEFAULT CHARSET=utf8mb4"), $wpdb->last_error);
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-post-shortcodes.php';
        bcc_trust_create_post_shortcodes_table();
        \BCC\Trust\Core\Database\TableRegistry::flushExistenceCache();
    }

    /** Only this suite's own rows. */
    private function clean(): void
    {
        global $wpdb;
        $acts = PeepSoActivitiesTable::name();
        foreach ([
            "{$wpdb->users} WHERE ID BETWEEN 979501 AND 979599",
            "{$wpdb->posts} WHERE ID BETWEEN 979600 AND 979699",
            "{$wpdb->postmeta} WHERE post_id BETWEEN 979600 AND 979699",
            "{$acts} WHERE act_id BETWEEN 979600 AND 979699",
            "{$wpdb->prefix}bcc_trust_helpful_marks WHERE act_id BETWEEN 979600 AND 979699",
            TableRegistry::contentReports() . ' WHERE target_id BETWEEN 979600 AND 979699',
            TableRegistry::hiddenActivities() . ' WHERE act_id BETWEEN 979600 AND 979699',
            TableRegistry::postShortcodes() . ' WHERE act_id BETWEEN 979600 AND 979699',
        ] as $rows) {
            self::assertNotFalse($wpdb->query("DELETE FROM {$rows}"), $wpdb->last_error);
        }
    }
}
