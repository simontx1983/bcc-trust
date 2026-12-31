<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\AutoHideService;
use BCC\Trust\Core\Services\BlogService;
use BCC\Trust\Core\Services\Feed\BlogStatusTransitionHandler;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Core\Services\UserSyncService;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Rank\Services\RankCredibilityGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * A blog article keeps ONE activity row for life. Its act_id is the key of
 * its reactions, reports, reach counters and moderation hide, so all of them
 * stay with it when the author unpublishes it and publishes it again. Only
 * the permanent deletion of the post removes the row.
 *
 * Real: every row, the status handler, the row insert, the feeds, the Blog
 * tab, the permalink, the comment and reaction gates, the moderation queue
 * and the auto-hide, and the `before_delete_post` listener. Doubled: the
 * WordPress functions, PeepSo's runtime classes, the session identity and
 * who counts as a credible reporter (pinned by RankCredibilityGateTest).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(BlogStatusTransitionHandler::class)]
#[CoversClass(PeepSoActivityWriter::class)]
#[CoversClass(UserLifecycleService::class)]
final class BlogKeepsActivityRowIntegrationTest extends TestCase
{
    private const AUTHOR   = 978101;
    private const STRANGER = 978102;
    private const ADMIN    = 978103;
    private const REPORTER = 978200; // + 1, + 2, …

    private const CLOSED_GROUP = 978900;

    /** The lookup of a blog's own row. */
    private const ROW_READ = '/SELECT act_id\s+FROM \S*peepso_activities\s+WHERE act_external_id = \d+\s+AND act_module_id/';

    /** @var list<int> */
    private array $postIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/blog-activity-row-stubs.php';

        $GLOBALS['__bcc_actions']      = [];
        $GLOBALS['__bcc_listeners']    = [];
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;
        $this->buildTables();
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        add_action('bcc_blog_post_created', [Plugin::instance()->activityStreamWriter(), 'handleBlogPostCreated'], 10, 2);
        // The real registration, so the before_delete_post hook is under test.
        (new UserLifecycleService(new UserSyncService(new UserInfoRepository()), new ScoreRepository()))->register();

        Logger::reset();
    }

    /** Only this suite's own rows; the shared schema is left alone. */
    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();

        $in    = implode(',', array_map('intval', array_merge($this->postIds, [self::CLOSED_GROUP])));
        $acts  = $wpdb->prefix . 'peepso_activities';
        $owned = "(SELECT act_id FROM {$acts} WHERE act_external_id IN ({$in}))";
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_hidden_activities WHERE act_id IN {$owned}");
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id IN {$owned}");
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_content_reports WHERE reporter_user_id > " . self::REPORTER . ' AND reporter_user_id < ' . (self::REPORTER + 100));
        $wpdb->query("DELETE FROM {$acts} WHERE act_external_id IN ({$in})");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})");

        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        unset($GLOBALS['__bcc_current_user']);
    }

    /** @return array<string, array{string}> */
    public static function waysToLeavePublish(): array
    {
        return ['draft' => ['draft'], 'trash' => ['trash'], 'private' => ['private']];
    }

    // ── one row for life ─────────────────────────────────────────────

    #[DataProvider('waysToLeavePublish')]
    public function testAnArticleKeepsItsRowThroughUnpublishAndPublish(string $status): void
    {
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);

        $this->setStatus($post, $status);
        self::assertSame([$act], $this->rowsOf($post), 'the row stays');

        $this->setStatus($post, 'publish');
        self::assertSame([$act], $this->rowsOf($post), 'the same row, and no second one');
        $this->assertReadable($post, $act);
    }

    public function testReachCountersComeBackWithTheArticle(): void
    {
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);
        PostReachRepository::incrementView($act, '2026-11-12', 'feed', true);

        $this->setStatus($post, 'draft');
        $this->setStatus($post, 'publish');

        self::assertSame(1, $this->reachRows($this->actOf($post)));
    }

    // ── nobody can read it meanwhile ─────────────────────────────────

    #[DataProvider('waysToLeavePublish')]
    public function testAnUnpublishedArticleIsOnNoSurface(string $status): void
    {
        $post  = $this->publishedBlog();
        $other = $this->publishedBlog();
        $act   = $this->actOf($post);
        $this->assertReadable($post, $act); // the control: every reader below finds it

        $this->setStatus($post, $status);

        self::assertNull(GroupInteractionGate::resolveLiveTarget($act), 'no reactions');
        foreach ([self::AUTHOR, self::STRANGER, 0] as $viewer) {
            self::assertNotContains($post, $this->feed($viewer), "feed, viewer {$viewer}");
            self::assertNotContains($post, $this->wall($viewer), "activity tab, viewer {$viewer}");
            self::assertNotContains($post, $this->blogTab($viewer), "blog tab, viewer {$viewer}");
            self::assertNull($this->permalink($act, $viewer), "by link, viewer {$viewer}");
            self::assertSame('bcc_not_found', $this->commentsError($act, $viewer), "comments, viewer {$viewer}");
        }
        // Not empty because a read broke: the neighbour is still there.
        self::assertContains($other, $this->feed(self::STRANGER));
        self::assertContains($other, $this->blogTab(self::STRANGER));
    }

    // ── moderation state ─────────────────────────────────────────────

    #[DataProvider('waysToLeavePublish')]
    public function testAStaffHideSurvivesUnpublishAndPublish(string $status): void
    {
        $post   = $this->publishedBlog();
        $act    = $this->actOf($post);
        $report = $this->report($act, 1);
        self::assertTrue($this->queue()->resolve($report, ModerationQueueService::ACTION_HIDE, self::ADMIN)['ok'] ?? false);
        self::assertNull($this->permalink($act, self::STRANGER), 'precondition: hidden');

        $this->setStatus($post, $status);
        $this->setStatus($post, 'publish');

        self::assertSame([$act], $this->rowsOf($post));
        $this->assertHidden($post, $act);
    }

    public function testAnAutomaticHideSurvivesUnpublishAndPublish(): void
    {
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);
        $this->credibleReports($act, 1, 2, 3);
        $row = (new HiddenActivityRepository())->findByActId($act);
        self::assertNotNull($row, 'precondition: hidden automatically');
        self::assertSame(AutoHideService::REASON_AUTOHIDE_THRESHOLD, (string) $row->reason_code);

        $this->setStatus($post, 'draft');
        $this->setStatus($post, 'publish');

        self::assertSame([$act], $this->rowsOf($post));
        $this->assertHidden($post, $act);
    }

    public function testOpenReportsStillCountAfterARepublish(): void
    {
        $post = $this->publishedBlog();
        $this->credibleReports($this->actOf($post), 1, 2);

        $this->setStatus($post, 'draft');
        $this->setStatus($post, 'publish');

        $act = $this->actOf($post);
        self::assertSame(2, (new ContentReportRepository())->countPendingForTarget('feed_item', $act));
        self::assertFalse((new HiddenActivityRepository())->exists($act), 'two are below the threshold');

        $this->credibleReports($act, 3);
        self::assertTrue((new HiddenActivityRepository())->exists($act), 'the third one is counted with the first two');
    }

    /** @return array<string, array{bool}> */
    public static function restoreMoments(): array
    {
        return ['while it is a draft' => [true], 'after it is published again' => [false]];
    }

    #[DataProvider('restoreMoments')]
    public function testStaffCanStillRestoreTheArticle(bool $whileDraft): void
    {
        $post   = $this->publishedBlog();
        $act    = $this->actOf($post);
        $hidden = $this->report($act, 1);
        $open   = $this->report($act, 2);
        $this->queue()->resolve($hidden, ModerationQueueService::ACTION_HIDE, self::ADMIN);

        $this->setStatus($post, 'draft');
        if (!$whileDraft) {
            $this->setStatus($post, 'publish');
        }

        self::assertTrue($this->queue()->resolve($open, ModerationQueueService::ACTION_RESTORE, self::ADMIN)['ok'] ?? false);

        if ($whileDraft) {
            self::assertNull($this->permalink($act, self::STRANGER), 'restored, but still a draft');
            $this->setStatus($post, 'publish');
        }
        self::assertSame([$act], $this->rowsOf($post));
        $this->assertReadable($post, $act);
    }

    // ── a publish the group refuses ──────────────────────────────────

    public function testARefusedFirstPublishWritesNoRow(): void
    {
        $post = $this->draftBlog();
        $this->parkInClosedGroup($post);

        $this->setStatus($post, 'publish');

        self::assertSame('draft', get_post_status($post), 'precondition: refused and put back to draft');
        self::assertSame([], $this->rowsOf($post));
        self::assertSame(0, $this->publishEvents());
    }

    public function testARefusedRepublishKeepsTheRowAndStaysUnread(): void
    {
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);
        $this->setStatus($post, 'draft');
        $this->parkInClosedGroup($post);
        $GLOBALS['__bcc_actions'] = [];

        $this->setStatus($post, 'publish');

        self::assertSame('draft', get_post_status($post), 'precondition: refused and put back to draft');
        self::assertSame([$act], $this->rowsOf($post));
        self::assertSame(0, $this->publishEvents());
        self::assertNull($this->permalink($act, self::STRANGER));
        self::assertNotContains($post, $this->feed(self::STRANGER));
    }

    // ── a lookup that fails ──────────────────────────────────────────

    public function testAFailedLookupOnRepublishNeverWritesASecondRow(): void
    {
        global $wpdb;
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);
        $this->setStatus($post, 'draft');
        Logger::reset();

        $wpdb->failQueriesMatching = self::ROW_READ;
        $this->setStatus($post, 'publish');
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the lookup did fail');
        $wpdb->clearFaultInjection();

        self::assertSame([$act], $this->rowsOf($post));
        $this->assertReadable($post, $act);
        self::assertSame(1, $this->loggedErrors('failed to insert blog activity'));
    }

    /** Only the caller's own lookup fails: the writer finds the row itself. */
    public function testTheWriterAnswersTheExistingRow(): void
    {
        $post = $this->publishedBlog();

        self::assertSame($this->actOf($post), (new PeepSoActivityWriter())->insert(self::AUTHOR, self::AUTHOR, 'blog', $post));
        self::assertCount(1, $this->rowsOf($post));
    }

    // ── permanent deletion ───────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function statusesBeforeDeletion(): array
    {
        return ['published' => ['publish'], 'draft' => ['draft'], 'trashed' => ['trash']];
    }

    #[DataProvider('statusesBeforeDeletion')]
    public function testPermanentDeletionRemovesExactlyItsOwnRow(string $status): void
    {
        global $wpdb;
        $post      = $this->publishedBlog();
        $neighbour = $this->publishedBlog();
        $act       = $this->actOf($post);
        $kept      = $this->actOf($neighbour);
        PostReachRepository::incrementView($act, '2026-11-12', 'feed', true);
        PostReachRepository::incrementView($kept, '2026-11-12', 'feed', true);
        self::assertSame(1, $this->reachRows($act), 'fixture: it has a reach row');
        // Same external id under PeepSo's own module, and a comment on the article.
        $native  = $this->activityRow(['act_module_id' => 1, 'act_external_id' => $post]);
        $comment = $this->activityRow([
            'act_module_id'         => 1,
            'act_external_id'       => $neighbour,
            'act_comment_object_id' => $post,
            'act_comment_module_id' => 204,
        ]);
        $this->setStatus($post, $status);

        self::assertNotFalse(wp_delete_post($post, true));

        self::assertNull(get_post($post));
        self::assertFalse($this->rowExists($act), 'its own row is gone');
        self::assertSame(0, $this->reachRows($act), 'and its reach went first, through that row');
        foreach ([$kept, $native, $comment] as $other) {
            self::assertTrue($this->rowExists($other), 'no other row is touched');
        }
        self::assertSame(1, $this->reachRows($kept));
    }

    public function testDeletingAnotherKindOfPostRemovesNoRow(): void
    {
        global $wpdb;
        $status = $this->draftBlog();
        self::assertNotFalse($wpdb->delete($wpdb->postmeta, ['post_id' => $status]));
        $act = $this->activityRow(['act_module_id' => 1, 'act_external_id' => $status]);

        self::assertNotFalse(wp_delete_post($status, true));

        self::assertTrue($this->rowExists($act), 'a status post belongs to PeepSo');
    }

    public function testAFailedRowDeletionIsLoggedAndDoesNotBlockTheDeletion(): void
    {
        global $wpdb;
        $post = $this->publishedBlog();

        $wpdb->failQueriesMatching = '/DELETE FROM \S*peepso_activities/';
        $deleted = wp_delete_post($post, true);
        self::assertSame(1, $wpdb->injectedFailures, 'control: the delete did fail');
        $wpdb->clearFaultInjection();

        self::assertNotFalse($deleted);
        self::assertNull(get_post($post), 'the post is deleted all the same');
        self::assertSame(1, $this->loggedErrors('blog activity row not removed'));
    }

    public function testAFailedReachReadIsLoggedAndTheRowIsStillRemoved(): void
    {
        global $wpdb;
        $post = $this->publishedBlog();
        $act  = $this->actOf($post);

        $wpdb->failQueriesMatching = '/SELECT act_id FROM \S*peepso_activities WHERE act_external_id = \d+\s*$/';
        $deleted = wp_delete_post($post, true);
        self::assertSame(1, $wpdb->injectedFailures, 'control: the read did fail');
        $wpdb->clearFaultInjection();

        self::assertNotFalse($deleted);
        self::assertNull(get_post($post));
        self::assertFalse($this->rowExists($act));
        self::assertSame(1, $this->loggedErrors('reach'));
    }

    // ── the readers ──────────────────────────────────────────────────

    private function assertReadable(int $post, int $act): void
    {
        self::assertSame($post, GroupInteractionGate::resolveLiveTarget($act), 'reactions');
        foreach ([self::AUTHOR, self::STRANGER, 0] as $viewer) {
            self::assertContains($post, $this->feed($viewer), "feed, viewer {$viewer}");
            self::assertContains($post, $this->wall($viewer), "activity tab, viewer {$viewer}");
            self::assertContains($post, $this->blogTab($viewer), "blog tab, viewer {$viewer}");
            self::assertSame('feed_' . $act, $this->permalink($act, $viewer)['id'] ?? null, "by link, viewer {$viewer}");
            self::assertNull($this->commentsError($act, $viewer), "comments, viewer {$viewer}");
        }
    }

    private function assertHidden(int $post, int $act): void
    {
        self::assertTrue((new HiddenActivityRepository())->exists($act));
        self::assertNull(GroupInteractionGate::resolveLiveTarget($act));
        self::assertNull($this->permalink($act, self::STRANGER));
        self::assertNotContains($post, $this->feed(self::STRANGER));
        self::assertNotContains($post, $this->wall(self::STRANGER));
        self::assertNotContains($post, $this->blogTab(self::STRANGER));
        self::assertSame('bcc_not_found', $this->commentsError($act, self::STRANGER));
    }

    /** @return list<int> */
    private function feed(int $viewer): array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return $this->postIdsOf(Plugin::instance()->feedRankingService()->getFeed($viewer, 'for_you', null, 50)['items']);
    }

    /** @return list<int> */
    private function wall(int $viewer): array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return $this->postIdsOf(Plugin::instance()->feedRankingService()->getActivityForAuthor(self::AUTHOR, $viewer, null, 50)['items']);
    }

    /** @return list<int> */
    private function blogTab(int $viewer): array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return $this->postIdsOf((new BlogService(new HiddenActivityRepository()))->getUserBlog(self::AUTHOR, $viewer, null, 20)['items']);
    }

    /** @return array<string, mixed>|null */
    private function permalink(int $act, int $viewer): ?array
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return Plugin::instance()->feedRankingService()->getActivityById($act, $viewer);
    }

    private function commentsError(int $act, int $viewer): ?string
    {
        $GLOBALS['__bcc_current_user'] = $viewer;

        return Plugin::instance()->commentService()->listByFeedId('feed_' . $act, $viewer, 'newest', null, 10)['error'] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<int>
     */
    private function postIdsOf(array $items): array
    {
        global $wpdb;

        return array_map(static fn (array $item): int => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_external_id FROM {$wpdb->prefix}peepso_activities WHERE act_id = %d",
            (int) substr((string) $item['id'], strlen('feed_'))
        )), $items);
    }

    // ── moderation ───────────────────────────────────────────────────

    private function queue(): ModerationQueueService
    {
        return Plugin::instance()->moderationQueueService();
    }

    private function report(int $act, int $n): int
    {
        $id = (new ContentReportRepository())->create(self::REPORTER + $n, 'feed_item', $act, 'spam', '');
        self::assertGreaterThan(0, $id);

        return $id;
    }

    /** Files reports and runs the real auto-hide after each one. */
    private function credibleReports(int $act, int ...$reporters): void
    {
        $autoHide = new AutoHideService(
            new ContentReportRepository(),
            new HiddenActivityRepository(),
            new class extends RankCredibilityGate {
                public function isCredible(
                    int $userId,
                    bool $requireRankState = true,
                    bool $requireTierNeutral = true,
                    bool $requireNotSuspended = true,
                    bool $requireNotInRecovery = false,
                    bool $requireFraudClear = true
                ): bool {
                    return true;
                }
            }
        );
        foreach ($reporters as $n) {
            $autoHide->onContentReported(self::REPORTER + $n, 'feed_item', $act, $this->report($act, $n), 'spam');
        }
    }

    // ── rows ─────────────────────────────────────────────────────────

    private function publishedBlog(): int
    {
        $post = $this->draftBlog();
        $this->setStatus($post, 'publish');

        return $post;
    }

    private function draftBlog(): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'     => 'peepso-post',
            'post_status'   => 'draft',
            'post_name'     => 'kept-row-' . count($this->postIds),
            'post_title'    => 'An article',
            'post_author'   => self::AUTHOR,
            'post_excerpt'  => 'excerpt',
            'post_content'  => 'body',
            'post_date_gmt' => '2026-02-01 12:00:00',
        ]), $wpdb->last_error);
        $post            = (int) $wpdb->insert_id;
        $this->postIds[] = $post;
        update_post_meta($post, '_bcc_activity_module', 'blog');

        return $post;
    }

    /** Runs the real BlogStatusTransitionHandler, as WordPress would. */
    private function setStatus(int $post, string $status): void
    {
        self::assertSame($post, wp_update_post(['ID' => $post, 'post_status' => $status]));
    }

    /** A group the author is not a member of, so the publish is refused. */
    private function parkInClosedGroup(int $post): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID'          => self::CLOSED_GROUP,
            'post_type'   => 'peepso-group',
            'post_status' => 'publish',
            'post_name'   => 'kept-row-group',
            'post_title'  => 'A closed group',
        ]), $wpdb->last_error);
        update_post_meta(self::CLOSED_GROUP, 'peepso_group_privacy', '1');
        update_post_meta($post, PostsService::BLOG_PENDING_GROUP_META, (string) self::CLOSED_GROUP);
        update_post_meta($post, PostsService::BLOG_PENDING_VISIBILITY_META, 'members_only');
    }

    /** @param array<string, int> $columns */
    private function activityRow(array $columns): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', ['act_owner_id' => self::AUTHOR] + $columns), $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function actOf(int $post): int
    {
        $rows = $this->rowsOf($post);
        self::assertCount(1, $rows, 'the article has exactly one activity row');

        return $rows[0];
    }

    /** @return list<int> the act ids of the article's own (module 204) rows */
    private function rowsOf(int $post): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_module_id = 204 AND act_external_id = %d ORDER BY act_id",
            $post
        ))));
    }

    private function rowExists(int $act): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}peepso_activities WHERE act_id = %d", $act)) === 1;
    }

    private function reachRows(int $act): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}bcc_trust_post_reach_daily WHERE post_id = %d", $act));
    }

    private function publishEvents(): int
    {
        return count(array_filter($GLOBALS['__bcc_actions'], static fn (array $a): bool => $a[0] === 'bcc_blog_post_created'));
    }

    private function loggedErrors(string $fragment): int
    {
        return count(array_filter(
            Logger::$lines,
            static fn (array $l): bool => $l['level'] === 'error' && str_contains($l['message'], $fragment)
        ));
    }

    private function buildTables(): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ([
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        $statements   = $adds === [] ? [] : ["ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)];
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
            blk_user_id BIGINT UNSIGNED NOT NULL,
            blk_blocked_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (blk_user_id, blk_blocked_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
            usr_id BIGINT UNSIGNED NOT NULL,
            usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
            usr_profile_acc TINYINT NOT NULL DEFAULT 10,
            PRIMARY KEY (usr_id)
        ) DEFAULT CHARSET=utf8mb4";
        $statements[] = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gm_group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            gm_joined DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00',
            PRIMARY KEY (gm_id)
        ) DEFAULT CHARSET=utf8mb4";
        foreach ($statements as $sql) {
            self::assertNotFalse($wpdb->query($sql), 'fixture: ' . $wpdb->last_error);
        }
        PeepSoActivitiesTable::ensure();

        $schema = dirname(__DIR__, 2) . '/includes/database/';
        require_once $schema . 'schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
        require_once $schema . 'schema-post-reach-daily.php';
        bcc_trust_create_post_reach_daily_table();
        require_once $schema . 'schema-post-view-dedupe.php';
        bcc_trust_create_post_view_dedupe_table();
        \BCC\Trust\Core\Database\TableRegistry::flushExistenceCache();
    }
}
