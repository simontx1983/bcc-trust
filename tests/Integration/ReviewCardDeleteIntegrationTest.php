<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use BCC\Trust\Core\Services\Feed\RemovedReviewThread;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Core\Services\VoteService;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * Delete on a review's feed card does what the menu says: the writer removes
 * the whole review, staff hide it everywhere and can bring it back, and a
 * hidden review stays hidden. Real votes, score, posts, activities, hidden
 * list and reports, through {@see PostsService::deletePost()}.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(PostsService::class)]
#[CoversClass(ActivityStreamWriter::class)]
#[CoversClass(RemovedReviewThread::class)]
#[CoversClass(ContentReportRepository::class)]
#[CoversClass(HiddenActivityRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReviewCardDeleteIntegrationTest extends TestCase
{
    private const AUTHOR = 972101;
    private const OTHER  = 972102;
    private const OWNER  = 972103;
    private const STAFF  = 972104;
    private const RANGE  = 'BETWEEN 972100 AND 972199';
    private const TEXT   = 'What the member wrote.';

    private const NOT_FOUND   = ['error' => 'bcc_not_found', 'message' => 'Post not found.'];
    private const UNAVAILABLE = ['error' => 'bcc_unavailable', 'message' => 'Could not delete this post.'];

    private int $page;
    private bool $activitiesWasOurs = false;
    /** @var list<string> */
    private array $addedPostColumns = [];
    private ActivityStreamWriter $writer;
    private RemovedReviewThread $thread;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/review-card-delete-stubs.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->page              = MemberSelfPageService::ID_BASE + self::OWNER;
        $this->activitiesWasOurs = PeepSoActivitiesTable::ensure();
        foreach (['post_excerpt' => "VARCHAR(255) NOT NULL DEFAULT ''", 'post_date' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'", 'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$wpdb->posts}` LIKE %s", $column)) === null) {
                self::assertNotFalse($wpdb->query("ALTER TABLE `{$wpdb->posts}` ADD COLUMN `{$column}` {$definition}"), $wpdb->last_error);
                $this->addedPostColumns[] = $column;
            }
        }
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        DisputeRepository::install(); // A review asks for disputes about it.
        $this->purge();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', [
            'page_id' => $this->page, 'category_id' => 0, 'page_owner_id' => self::OWNER, 'positive_score' => 5, 'vote_count' => 1, 'unique_voters' => 1,
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_user_info', [
            'user_id' => self::AUTHOR, 'user_login' => 'author', 'user_email' => 'author@example.test', 'display_name' => 'Author',
        ]), $wpdb->last_error);

        $this->writer = Plugin::instance()->activityStreamWriter();
        $this->thread = Plugin::instance()->removedReviewThread();
        $GLOBALS['__rrt_hooks'] = [];
        RemovedReviewThread::registerHooks(fn (): RemovedReviewThread => $this->thread);
        $GLOBALS['__rrt_run_hooks'] = true;
        $this->reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
        if ($this->activitiesWasOurs) {
            $wpdb->query('DROP TABLE IF EXISTS ' . PeepSoActivitiesTable::name());
        }
        foreach ($this->addedPostColumns as $column) {
            $wpdb->query("ALTER TABLE `{$wpdb->posts}` DROP COLUMN `{$column}`");
        }
    }

    private function purge(): void
    {
        global $wpdb;
        $acts = PeepSoActivitiesTable::name();
        $wpdb->query('DELETE FROM ' . TableRegistry::hiddenActivities() . ' WHERE hidden_by_user_id ' . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_content_reports WHERE reporter_user_id " . self::RANGE);
        $wpdb->query("DELETE a FROM {$acts} a INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id WHERE p.post_author " . self::RANGE);
        $wpdb->query("DELETE m FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_author " . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_author " . self::RANGE);
        $wpdb->query('DELETE FROM `' . TableRegistry::votes() . '` WHERE voter_user_id ' . self::RANGE);
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_trust_user_info WHERE user_id " . self::RANGE);
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}bcc_trust_page_scores WHERE page_id = %d", $this->page));
    }

    private function reset(): void
    {
        $GLOBALS['__bcc_test_actions'] = [];
        \BCC\Core\Log\Logger::reset();
    }

    // ── what people do ──────────────────────────────────────────────────

    /** @return array{vote: int, post: int, act: int} */
    private function review(int $author = self::AUTHOR): array
    {
        $vote = $this->save($author);
        $post = ActivityStreamWriter::backingPostIds($author, 'review', $vote, 5);
        self::assertCount(1, $post);
        $act = (new PeepSoActivityWriter())->findActIdForExternal('review', $post[0]);
        self::assertGreaterThan(0, $act);

        return ['vote' => $vote, 'post' => $post[0], 'act' => $act];
    }

    private function save(int $author = self::AUTHOR): int
    {
        $page = $this->page;
        $vote = TransactionManager::run(static fn (): array => (new VoteRepository())->upsertRaw([
            'voter_user_id' => $author, 'page_id' => $page, 'category_id' => 0, 'vote_type' => 1, 'weight' => 1.0, 'vested_weight' => 1.0, 'status' => 1,
        ]))['vote_id'];
        (new VoteRepository())->setExplanation($vote, self::TEXT);
        $this->thread->onReviewPublished($author, $page, $vote);
        $this->writer->handleReviewPublished($author, $page, $vote, self::TEXT);

        return $vote;
    }

    /** @return array<string, mixed> */
    private function delete(int $act, int $who = self::AUTHOR): array
    {
        $GLOBALS['__rcd_member']    = $who;
        $GLOBALS['__bcc_test_caps'] = $who === self::STAFF ? ['manage_options'] : [];

        $votes = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        foreach (['voteRepo' => new VoteRepository(), 'scoreRepo' => new ScoreRepository(), 'attestationRepo' => new AttestationRepository()] as $name => $value) {
            (new \ReflectionProperty(VoteService::class, $name))->setValue($votes, $value);
        }

        return (new PostsService($votes, new VoteRepository()))->deletePost('feed_' . $act, $who);
    }

    private function answer(int $vote): int
    {
        $reply = $this->writer->publishReviewReply(self::OWNER, $vote, 'Thank you.');
        self::assertNotNull($reply);

        return $reply['post_id'];
    }

    private function report(int $act, int $by): int
    {
        $id = (new ContentReportRepository())->create($by, 'feed_item', $act, 'spam', 'Please look.');
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function hide(int $act): void
    {
        self::assertTrue((new HiddenActivityRepository())->add($act, self::STAFF, 'admin_action'));
    }

    private function daysPass(): void
    {
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->posts} SET post_date = post_date - INTERVAL 3 DAY WHERE post_author " . self::RANGE);
        $wpdb->query('UPDATE `' . TableRegistry::votes() . '` SET created_at = created_at - INTERVAL 3 DAY WHERE voter_user_id ' . self::RANGE);
    }

    // ── what is there ───────────────────────────────────────────────────

    /** @return array{int, string|null} status and text of the review */
    private function row(int $vote): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT status, explanation FROM `' . TableRegistry::votes() . '` WHERE id = %d', $vote));
        self::assertNotNull($row);

        return [(int) $row->status, $row->explanation];
    }

    /** @return array{bool, int, bool, string} on the page, counted for its score, hidden in the feed, the post's status */
    private function shown(array $review): array
    {
        $votes = new VoteRepository();

        return [
            $votes->findReviewForReply($review['vote']) !== null,
            (int) $votes->getVoteAggregatesForPage($this->page)->vote_count,
            (new HiddenActivityRepository())->exists($review['act']),
            (string) get_post_status($review['post']),
        ];
    }

    /** @return list<array{int, int, string, string}> reporter, status, reason, comment; oldest first */
    private function reports(int $act): array
    {
        global $wpdb;

        return array_map(
            static fn (object $r): array => [(int) $r->reporter_user_id, (int) $r->status, (string) $r->reason_code, (string) $r->comment],
            $wpdb->get_results($wpdb->prepare("SELECT reporter_user_id, status, reason_code, comment FROM {$wpdb->prefix}bcc_content_reports WHERE target_id = %d ORDER BY id", $act))
        );
    }

    /** @return list<array<int, mixed>> the arguments of every time it was fired */
    private function fired(string $hook): array
    {
        return array_values(array_map(static fn (array $f): array => $f[1], array_filter($GLOBALS['__bcc_test_actions'], static fn (array $f): bool => $f[0] === $hook)));
    }

    private function hasLoggedAnError(): bool
    {
        return in_array('error', array_column(\BCC\Core\Log\Logger::$lines, 'level'), true);
    }

    // ── the writer ──────────────────────────────────────────────────────

    public function testTheWriterRemovesTheWholeReview(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        self::assertSame([true, 1, false, 'publish'], $this->shown($review), 'control');
        $this->reset();

        self::assertSame(['ok' => true, 'feed_id' => 'feed_' . $review['act']], $this->delete($review['act']));

        self::assertSame([0, null], $this->row($review['vote']));
        self::assertSame([false, 0, false, 'trash'], $this->shown($review));
        self::assertSame('trash', get_post_status($answer));
        self::assertSame([[self::AUTHOR, $review['act'], 'owner', $review['post']]], $this->fired('bcc_post_deleted'), 'once');
        self::assertCount(1, $this->fired('bcc_trust_vote_removed'));
        self::assertSame([], $this->reports($review['act']));
    }

    public function testNothingInTheAnswerTellsThatAReviewIsHidden(): void
    {
        $review = $this->review();
        $this->hide($review['act']);

        self::assertSame(['ok' => true, 'feed_id' => 'feed_' . $review['act']], $this->delete($review['act']));
        self::assertSame(self::NOT_FOUND, $this->delete($review['act']));

        $open = $this->review(self::OTHER);
        self::assertSame(['ok' => true, 'feed_id' => 'feed_' . $open['act']], $this->delete($open['act'], self::OTHER));
        self::assertSame(self::NOT_FOUND, $this->delete($open['act'], self::OTHER));
    }

    public function testAHiddenReviewStaysHiddenAfterItsWriterDeletesIt(): void
    {
        $review = $this->review();
        $this->hide($review['act']);
        $this->daysPass();

        $this->delete($review['act']);
        self::assertSame([0, null], $this->row($review['vote']));
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));

        self::assertSame($review, $this->review(), 'written again: the same post');
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
    }

    /** Not half of it: the card stays as long as the review does. */
    public function testARemovalThatFailsLeavesEverything(): void
    {
        global $wpdb;
        $review = $this->review();
        $wpdb->failQueriesMatching = '/UPDATE `?' . preg_quote(TableRegistry::votes(), '/') . '`?/';

        $answer = $this->delete($review['act']);

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame('bcc_unavailable', $answer['error'] ?? null);
        self::assertSame([1, self::TEXT], $this->row($review['vote']));
        self::assertSame([true, 1, false, 'publish'], $this->shown($review));
    }

    /** @return iterable<string, array{string, int}> */
    public static function unreadable(): iterable
    {
        yield 'the review behind the card' => ['/SELECT v\.page_id, v\.voter_user_id/', self::AUTHOR];
        yield 'its status'                 => ['/SELECT id, status, created_at/', self::AUTHOR];
        yield 'its status, for staff'      => ['/SELECT id, status, created_at/', self::STAFF];
    }

    #[DataProvider('unreadable')]
    public function testAReviewThatCannotBeReadIsNotTouched(string $read, int $who): void
    {
        global $wpdb;
        $review = $this->review();
        $wpdb->failQueriesMatching = $read;

        self::assertSame(self::UNAVAILABLE, $this->delete($review['act'], $who));

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertTrue($this->hasLoggedAnError());
        self::assertSame([1, self::TEXT], $this->row($review['vote']));
        self::assertSame([true, 1, false, 'publish'], $this->shown($review));
    }

    /** Their own review, so it is the writer's way, also for staff. */
    public function testStaffRemoveTheirOwnReview(): void
    {
        $review = $this->review(self::STAFF);

        self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false);

        self::assertSame([0, null], $this->row($review['vote']));
        self::assertSame([[], 'trash'], [$this->reports($review['act']), get_post_status($review['post'])]);
    }

    /** @return iterable<string, array{int, int}> */
    public static function removedAlready(): iterable
    {
        yield 'a dispute, then the writer' => [2, self::AUTHOR];
        yield 'staff, then the writer'     => [3, self::AUTHOR];
        yield 'a dispute, then staff'      => [2, self::STAFF];
        yield 'staff, then staff'          => [3, self::STAFF];
    }

    #[DataProvider('removedAlready')]
    public function testTheCardOfAReviewThatWasRemovedAlreadyGoesToTheTrash(int $status, int $who): void
    {
        global $wpdb;
        $review = $this->review();
        self::assertSame(1, $wpdb->update(TableRegistry::votes(), ['status' => $status], ['id' => $review['vote']]));

        self::assertTrue($this->delete($review['act'], $who)['ok'] ?? false);

        self::assertSame([$status, self::TEXT], $this->row($review['vote']));
        self::assertSame([[], 'trash'], [$this->reports($review['act']), get_post_status($review['post'])]);
        self::assertSame([[$who, $review['act'], $who === self::STAFF ? 'admin' : 'owner', $review['post']]], $this->fired('bcc_post_deleted'));
        self::assertSame(self::NOT_FOUND, $this->delete($review['act'], $who));
    }

    public function testSomebodyElsesReviewIsRefusedAsBefore(): void
    {
        $review     = $this->review();
        $visibility = new class () extends \BCC\Trust\Core\Services\FeedItemReportVisibility {
            public function __construct()
            {
            }

            public function canSee(int $viewerId, object $activity): bool
            {
                return true;
            }
        };
        $GLOBALS['__bcc_test_caps'] = [];
        $service = (new \ReflectionClass(PostsService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PostsService::class, 'visibility'))->setValue($service, $visibility);

        self::assertSame('bcc_forbidden', $service->deletePost('feed_' . $review['act'], self::OTHER)['error'] ?? null);
        self::assertSame([true, 1, false, 'publish'], $this->shown($review));
    }

    /** Every other post goes to the trash as before. */
    public function testAnyOtherPostIsStillJustTrashed(): void
    {
        global $wpdb;
        foreach ([self::AUTHOR, self::STAFF] as $who) {
            $post = wp_insert_post(['post_type' => 'peepso-post', 'post_status' => 'publish', 'post_author' => self::AUTHOR]);
            $wpdb->insert(PeepSoActivitiesTable::name(), ['act_module_id' => 1, 'act_external_id' => $post, 'act_owner_id' => self::AUTHOR]);
            $act = (int) $wpdb->insert_id;

            self::assertTrue($this->delete($act, $who)['ok'] ?? false);

            self::assertSame([[], 'trash', false], [$this->reports($act), get_post_status($post), (new HiddenActivityRepository())->exists($act)]);
        }
    }

    // ── staff ───────────────────────────────────────────────────────────

    public function testStaffHideTheReviewEverywhereAndCanBringItBack(): void
    {
        $review = $this->review();

        self::assertSame(['ok' => true, 'feed_id' => 'feed_' . $review['act']], $this->delete($review['act'], self::STAFF));

        self::assertSame([1, self::TEXT], $this->row($review['vote']), 'nothing of it is lost');
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
        self::assertSame([[self::STAFF, ModerationQueueService::STATUS_RESOLVED, 'other', 'Deleted from its card in the feed.']], $this->reports($review['act']));
        self::assertSame([], $this->fired('bcc_post_deleted'));
        self::assertSame([], $this->fired('bcc_content_reported'), 'no member reported anything');

        $queue = Plugin::instance()->moderationQueueService();
        $rows  = array_values(array_filter($queue->getQueue(ModerationQueueService::STATUS_RESOLVED, 1, 50)['items'], static fn (array $row): bool => $row['target']['author_id'] === self::AUTHOR));
        self::assertSame([true, 'review'], [$rows[0]['currently_hidden'], $rows[0]['target']['post_kind']]);

        self::assertTrue($queue->resolve($rows[0]['id'], ModerationQueueService::ACTION_RESTORE, self::STAFF)['ok'] ?? false);
        self::assertSame([true, 1, false, 'publish'], $this->shown($review));

        // And once more, with the report that is there from the first time.
        self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false);
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
        self::assertSame([[self::STAFF, ModerationQueueService::STATUS_RESOLVED, 'other', 'Deleted from its card in the feed.']], $this->reports($review['act']));
    }

    /** One and the same decision, whichever button it was. */
    public function testDeleteOnTheCardIsTheSameAsHideInTheReportsList(): void
    {
        $told = [];
        foreach ([self::AUTHOR => false, self::OTHER => true] as $author => $onTheCard) {
            $review = $this->review($author);
            $first  = $this->report($review['act'], self::OWNER);
            $second = $this->report($review['act'], 972105);
            $this->reset();

            $onTheCard
                ? self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false)
                : self::assertTrue(Plugin::instance()->moderationQueueService()->resolve($first, ModerationQueueService::ACTION_HIDE, self::STAFF)['ok'] ?? false);

            self::assertSame([[self::OWNER, 1, 'spam', 'Please look.'], [972105, 1, 'spam', 'Please look.']], $this->reports($review['act']), 'both upheld, and no third');
            // The target comes first in each of them, then the staff member, then the reports.
            $told[] = array_map(
                static fn (array $f): array => [$f[0], $f[1][0] === $review['act'], $f[1][1] ?? null, ($f[1][2] ?? $first) === $first, ($f[1][3] ?? [$second]) === [$second]],
                $GLOBALS['__bcc_test_actions']
            );
        }

        self::assertSame([
            ['bcc_trust_activity_visibility_changed', true, null, true, true],
            ['bcc_content_hidden_by_admin', true, self::STAFF, true, true],
        ], $told[0]);
        self::assertSame($told[0], $told[1]);
    }

    public function testStaffDeletingAHiddenReviewClosesWhatIsOpenAndKeepsTheMark(): void
    {
        $review = $this->review();
        $this->hide($review['act']);
        $this->report($review['act'], self::OTHER);

        self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false);

        self::assertSame([[self::OTHER, 1, 'spam', 'Please look.']], $this->reports($review['act']));
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
    }

    /** The mark hangs on the post, so the post must not end in the trash. */
    public function testAHiddenReviewThatADisputeRemovedKeepsItsPostWhenStaffDeleteIt(): void
    {
        global $wpdb;
        $review = $this->review();
        $this->hide($review['act']);
        $wpdb->update(TableRegistry::votes(), ['status' => 2], ['id' => $review['vote']]);

        self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false);
        self::assertSame('publish', get_post_status($review['post']));
    }

    public function testAHideThatFailsIsSaidAndCanBeTriedAgain(): void
    {
        global $wpdb;
        $review = $this->review();
        $wpdb->failQueriesMatching = '/INSERT INTO `?' . preg_quote(TableRegistry::hiddenActivities(), '/') . '`?/';

        self::assertSame(self::UNAVAILABLE, $this->delete($review['act'], self::STAFF));

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame([true, 1, false, 'publish'], $this->shown($review));
        self::assertTrue($this->hasLoggedAnError());

        self::assertTrue($this->delete($review['act'], self::STAFF)['ok'] ?? false);
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
        self::assertCount(1, $this->reports($review['act']));
    }

    /** Only the report that Delete itself added earns nothing. */
    public function testTheReportThatDeleteAddsCountsForNobody(): void
    {
        $reports = new ContentReportRepository();
        $since   = '2000-01-01 00:00:00';
        $review  = $this->review();
        $this->delete($review['act'], self::STAFF);
        self::assertSame(0, $reports->countUpheldByReporterSince(self::STAFF, $since));

        $other = $this->review(self::OTHER);
        $this->report($other['act'], self::OWNER);
        $this->delete($other['act'], self::STAFF);
        self::assertSame(1, $reports->countUpheldByReporterSince(self::OWNER, $since), 'control: a member who reported is counted');

        $own   = $this->review(972105);
        $filed = $this->report($own['act'], self::STAFF);
        self::assertTrue(Plugin::instance()->moderationQueueService()->resolve($filed, ModerationQueueService::ACTION_HIDE, self::STAFF)['ok'] ?? false);
        self::assertSame(1, $reports->countUpheldByReporterSince(self::STAFF, $since), 'a report they filed themselves counts as before');
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare("UPDATE {$GLOBALS['wpdb']->prefix}bcc_content_reports SET comment = NULL WHERE id = %d", $filed));
        self::assertSame(1, $reports->countUpheldByReporterSince(self::STAFF, $since), 'also without a comment');
    }

    /** The listener as Plugin.php registers it, cut out of its boot method. */
    public function testTheRankCreditOfAnUpheldReportFollowsTheSameRule(): void
    {
        $plugin = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Plugin.php'));
        self::assertSame(1, preg_match("/\n        add_action\('bcc_content_hidden_by_admin', (function .*?\n        \}), 20, 4\);/s", $plugin, $found));

        $credits = [];
        $ingest  = new class ($credits) {
            /** @param list<array{int, string, int}> $credits */
            public function __construct(private array &$credits)
            {
            }

            public function ingest(int $userId, string $type, int $sourceId): void
            {
                $this->credits[] = [$userId, $type, $sourceId];
            }
        };
        $host = new class () {
            public function contentReportRepository(): ContentReportRepository
            {
                return new ContentReportRepository();
            }

            public function listener(string $code, callable $rankIngest): \Closure
            {
                return eval('return ' . $code . ';');
            }
        };
        $code     = str_replace('\BCC\Trust\Rank\Services\RankEvidenceIngestor $i', 'object $i', $found[1]);
        $listener = $host->listener($code, static function (callable $call) use ($ingest): void {
            $call($ingest);
        });

        $review = $this->review();
        $member = $this->report($review['act'], self::OTHER);
        $own    = $this->report($review['act'], self::STAFF);
        $listener($review['act'], self::STAFF, $member, [$own]);
        self::assertSame([[self::OTHER, 'report_upheld', $member], [self::STAFF, 'report_upheld', $own]], $credits);

        $added = (new ContentReportRepository())->create(972105, 'feed_item', $review['act'], 'other', ContentReportRepository::STAFF_DELETE_COMMENT);
        self::assertGreaterThan(0, $added);
        $listener($review['act'], self::STAFF, $added, []);
        self::assertCount(2, $credits);
    }

    // ── a card in the trash ─────────────────────────────────────────────

    public function testAHiddenReviewWhoseCardIsInTheTrashGetsThatCardBackHidden(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        $this->hide($review['act']);
        self::assertNotFalse(wp_trash_post($review['post']));
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, $this->page);
        $this->thread->onVoteRemoved(self::AUTHOR, $this->page);
        self::assertSame([$review['vote'], 'publish'], [ActivityStreamWriter::sidecarOf($review['post']), get_post_status($answer)], 'left as it is');

        self::assertSame($review, $this->review());
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
        self::assertSame([], $GLOBALS['__rrt_filters']['wp_untrash_post_status'], 'the filter is gone again');
    }

    public function testACardInTheTrashThatWasNotHiddenGivesUpTheNumber(): void
    {
        $first  = $this->review();
        $report = $this->report($first['act'], self::OTHER);
        self::assertNotFalse(wp_trash_post($first['post']));
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, $this->page);
        $this->thread->onVoteRemoved(self::AUTHOR, $this->page);
        self::assertSame(0, ActivityStreamWriter::sidecarOf($first['post']));

        $second = $this->review();
        self::assertNotSame($first['post'], $second['post']);
        self::assertTrue(Plugin::instance()->moderationQueueService()->resolve($report, ModerationQueueService::ACTION_HIDE, self::STAFF)['ok'] ?? false);
        self::assertSame([true, 1, false, 'publish'], $this->shown($second), 'a decision about the first one is not about this one');
    }

    /** The review was removed before a removal looked at the trash. */
    public function testWritingAgainTakesTheNumberOffAnOldCardToo(): void
    {
        $first = $this->review();
        self::assertNotFalse(wp_trash_post($first['post']));
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, $this->page);

        self::assertNotSame($first['post'], $this->review()['post']);
        self::assertSame(0, ActivityStreamWriter::sidecarOf($first['post']));
    }

    /** An edit of a review that stands is no removal, on the day it was written or later. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnEditAfterTheCardWasDeletedLeavesTheOldCard(bool $later): void
    {
        $first = $this->review();
        self::assertNotFalse(wp_trash_post($first['post']));
        if ($later) {
            $this->daysPass();
        }

        self::assertNotSame($first['post'], $this->review()['post']);
        self::assertSame($first['vote'], ActivityStreamWriter::sidecarOf($first['post']));
    }

    public function testNoFeedPostIsMadeWhileTheMarkCannotBeReadAndTheNextSaveMakesUpForIt(): void
    {
        global $wpdb;
        $review = $this->review();
        $this->hide($review['act']);
        self::assertNotFalse(wp_trash_post($review['post']));
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, $this->page);
        $this->reset();

        $wpdb->failQueriesMatching = '/SELECT DISTINCT p\.ID/';
        $vote = $this->save();
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame([], ActivityStreamWriter::backingPostIds(self::AUTHOR, 'review', $vote, 5));
        self::assertSame($review['vote'], ActivityStreamWriter::sidecarOf($review['post']));
        self::assertTrue($this->hasLoggedAnError());

        self::assertSame($review, $this->review());
    }

    /** @return iterable<string, array{bool, string}> */
    public static function lookups(): iterable
    {
        foreach (['standing' => false, 'in the trash' => true] as $where => $trashed) {
            yield "the mark, {$where}"      => [$trashed, '/SELECT DISTINCT p\.ID/'];
            yield "the feed post, {$where}" => [$trashed, '/SELECT p\.ID FROM/'];
        }
    }

    /** Whichever read fails: no second post, which would have no mark. */
    #[DataProvider('lookups')]
    public function testAHiddenReviewNeverGetsASecondFeedPost(bool $trashed, string $read): void
    {
        global $wpdb;
        $review = $this->review();
        $this->hide($review['act']);
        if ($trashed) {
            self::assertNotFalse(wp_trash_post($review['post']));
        }

        $wpdb->failQueriesMatching = $read;
        $this->save();
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();

        self::assertSame([(string) $review['post']], $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_author = " . self::AUTHOR));
        self::assertSame($review, $this->review());
        self::assertSame([false, 0, true, 'publish'], $this->shown($review));
    }

    /** Its post stands without a mark, next to an older one in the trash that has one. */
    public function testAReviewWhosePostIsNotHiddenKeepsIt(): void
    {
        global $wpdb;
        $old = $this->review();
        $this->hide($old['act']);
        $wpdb->update($wpdb->postmeta, ['meta_value' => '0'], ['post_id' => $old['post'], 'meta_key' => '_bcc_activity_sidecar_id']);
        $new = $this->review();
        $wpdb->update($wpdb->postmeta, ['meta_value' => (string) $old['vote']], ['post_id' => $old['post'], 'meta_key' => '_bcc_activity_sidecar_id']);
        self::assertNotFalse(wp_trash_post($old['post']));

        self::assertSame($new, $this->review());
        self::assertSame('trash', get_post_status($old['post']));

        // And it is repaired like any other review's: here its feed row is gone.
        $wpdb->delete(PeepSoActivitiesTable::name(), ['act_id' => $new['act']]);
        self::assertSame($new['post'], $this->review()['post']);
    }

    /** The mark of another member's review, or of another kind of post, says nothing about this one. */
    public function testOnlyTheMarkOnThisReviewsPostCounts(): void
    {
        global $wpdb;
        $review = $this->review();
        $other  = $this->review(self::OTHER);
        $this->hide($other['act']);
        $wpdb->insert($wpdb->posts, ['post_type' => 'peepso-post', 'post_author' => self::AUTHOR, 'post_status' => 'publish']);
        $post = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_sidecar_id', 'meta_value' => (string) $review['vote']]);
        $wpdb->insert(PeepSoActivitiesTable::name(), ['act_module_id' => 203, 'act_external_id' => $post, 'act_owner_id' => self::AUTHOR]);
        $this->hide((int) $wpdb->insert_id);
        $hidden = new HiddenActivityRepository();

        self::assertSame([], $hidden->hiddenPostsOf(self::AUTHOR, 'review', $review['vote']));
        self::assertSame([$other['post']], $hidden->hiddenPostsOf(self::OTHER, 'review', $other['vote']));
        self::assertSame([], $hidden->hiddenPostsOf(self::AUTHOR, 'review', $other['vote']));
    }

    public function testACardThatCannotBeBroughtBackIsNotReplacedByANewOne(): void
    {
        $review = $this->review();
        $this->hide($review['act']);
        self::assertNotFalse(wp_trash_post($review['post']));
        $GLOBALS['__rrt_no_untrash'] = [$review['post']];
        $this->reset();

        $this->save();

        self::assertSame([], ActivityStreamWriter::backingPostIds(self::AUTHOR, 'review', $review['vote'], 5));
        self::assertTrue($this->hasLoggedAnError());
        self::assertSame([], $GLOBALS['__rrt_filters']['wp_untrash_post_status']);
    }
}
