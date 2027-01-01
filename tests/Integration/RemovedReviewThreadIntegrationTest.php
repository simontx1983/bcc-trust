<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Repositories\GifRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\PostShortcodeRepository;
use BCC\Trust\Core\Repositories\ReviewReplyRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Repositories\WatchBatchRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\Feed\ActivityStreamWriter;
use BCC\Trust\Core\Services\Feed\RemovedReviewThread;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\ModerationQueueService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * A review written again after its member removed it starts fresh: a new feed
 * post, without the comments, the reactions and the owner's answer of the
 * removed one. Real votes, posts, activities, hidden list and reports.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(RemovedReviewThread::class)]
#[CoversClass(ActivityStreamWriter::class)]
#[CoversClass(VoteRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RemovedReviewThreadIntegrationTest extends TestCase
{
    private const AUTHOR = 971101;
    private const OTHER  = 971102;
    private const OWNER  = 971103;
    private const STAFF  = 971104;
    private const PAGE   = 971150;
    private const PAGE_2 = 971151;
    private const RANGE  = 'BETWEEN 971100 AND 971199';

    private bool $activitiesWasOurs = false;
    /** @var list<string> */
    private array $addedPostColumns = [];
    private ActivityStreamWriter $writer;
    private RemovedReviewThread $thread;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/removed-review-thread-stubs.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->activitiesWasOurs = PeepSoActivitiesTable::ensure();
        foreach (['post_excerpt' => "VARCHAR(255) NOT NULL DEFAULT ''", 'post_date' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'", 'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$wpdb->posts}` LIKE %s", $column)) === null) {
                self::assertNotFalse($wpdb->query("ALTER TABLE `{$wpdb->posts}` ADD COLUMN `{$column}` {$definition}"), $wpdb->last_error);
                $this->addedPostColumns[] = $column;
            }
        }
        $this->purge();
        $GLOBALS['__bcc_test_actions'] = [];
        $GLOBALS['__rrt_no_trash']     = [];
        $GLOBALS['__rrt_no_release']   = [];

        $this->writer = new ActivityStreamWriter(new WatchBatchRepository(), new PeepSoActivityWriter());
        $this->thread = new RemovedReviewThread(new VoteRepository(), new PeepSoActivityWriter(), new HiddenActivityRepository(), new ReviewReplyRepository());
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
    }

    // ── what a member does, in the order Plugin wires it ────────────────

    private function saveVote(int $author, int $page): int
    {
        $row = TransactionManager::run(static fn (): array => (new VoteRepository())->upsertRaw([
            'voter_user_id' => $author, 'page_id' => $page, 'category_id' => 0, 'vote_type' => 1, 'weight' => 1.0, 'vested_weight' => 1.0, 'status' => 1,
        ]));

        return $row['vote_id'];
    }

    private function announce(int $author, int $page, int $voteId): void
    {
        $this->thread->onReviewPublished($author, $page, $voteId);
        $this->writer->handleReviewPublished($author, $page, $voteId, 'a review');
    }

    /** @return array{vote: int, post: int, act: int} */
    private function review(int $author = self::AUTHOR, int $page = self::PAGE): array
    {
        $vote = $this->saveVote($author, $page);
        $this->announce($author, $page, $vote);

        return ['vote' => $vote] + $this->live($author, $vote);
    }

    /** @return array{post: int, act: int} the one live feed post of a review */
    private function live(int $author, int $vote): array
    {
        $posts = ActivityStreamWriter::backingPostIds($author, 'review', $vote, 5);
        self::assertCount(1, $posts);
        $act = (new PeepSoActivityWriter())->findActIdForExternal('review', $posts[0]);
        self::assertGreaterThan(0, $act);

        return ['post' => $posts[0], 'act' => $act];
    }

    private function remove(int $author = self::AUTHOR, int $page = self::PAGE): void
    {
        (new VoteRepository())->delete($author, $page);
        $this->thread->onVoteRemoved($author, $page);
    }

    private function answer(int $vote): int
    {
        $reply = $this->writer->publishReviewReply(self::OWNER, $vote, 'Thank you.');
        self::assertNotNull($reply);

        return $reply['post_id'];
    }

    /** Move everything of this suite into the past, as if it had happened then. */
    private function daysPass(int $days = 3): void
    {
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->posts} SET post_date = post_date - INTERVAL {$days} DAY WHERE post_author " . self::RANGE);
        $wpdb->query('UPDATE `' . TableRegistry::votes() . "` SET created_at = created_at - INTERVAL {$days} DAY WHERE voter_user_id " . self::RANGE);
    }

    private function hide(int $act): void
    {
        self::assertTrue((new HiddenActivityRepository())->add($act, self::STAFF, 'admin_action'));
    }

    /** @return list<string> */
    private function statuses(int ...$posts): array
    {
        return array_map(static fn (int $id): string => (string) get_post_status($id), $posts);
    }

    /** @return list<array<int, mixed>> */
    private function deletedEvents(): array
    {
        return array_values(array_map(
            static fn (array $fired): array => $fired[1],
            array_filter($GLOBALS['__bcc_test_actions'], static fn (array $fired): bool => $fired[0] === 'bcc_post_deleted')
        ));
    }

    // ── the rule ────────────────────────────────────────────────────────

    public function testRemovingEndsTheFeedPostAndTheOwnersAnswerAtOnce(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        self::assertTrue(FeedItemReportVisibility::isLiveWith(PeepSoActivityRepository::getById($review['act']), new HiddenActivityRepository()), 'control');

        $this->remove();

        self::assertSame(['trash', 'trash'], $this->statuses($review['post'], $answer));
        self::assertFalse(FeedItemReportVisibility::isLiveWith(PeepSoActivityRepository::getById($review['act']), new HiddenActivityRepository()), 'nothing under it can be read or reacted to');
        self::assertSame([], (new ReviewReplyRepository())->findByVoteIds([$review['vote']]));
        self::assertSame([[self::AUTHOR, $review['act'], 'owner', $review['post']]], $this->deletedEvents(), 'the same event as for a deleted post');
    }

    public function testTheNextReviewGetsItsOwnPostAndCanBeAnsweredAgain(): void
    {
        $first  = $this->review();
        $answer = $this->answer($first['vote']);
        $this->daysPass();
        $this->remove();

        $second = $this->review();

        self::assertSame($first['vote'], $second['vote'], 'control: the row is used again');
        self::assertNotSame($first['post'], $second['post']);
        self::assertNotSame($first['act'], $second['act']);
        self::assertNotSame($answer, $this->answer($second['vote']));
        self::assertCount(1, (new ReviewReplyRepository())->findByVoteIds([$second['vote']])[$second['vote']]);
    }

    public function testNobodyElsesReviewAndNoOtherPageIsTouched(): void
    {
        $mine     = $this->review();
        $others   = $this->review(self::OTHER, self::PAGE);
        $otherPage = $this->review(self::AUTHOR, self::PAGE_2);
        $answers  = [$this->answer($others['vote']), $this->answer($otherPage['vote'])];
        $this->daysPass();

        $this->remove();
        $this->review();

        self::assertSame(['trash', 'publish', 'publish', 'publish', 'publish'], $this->statuses($mine['post'], $others['post'], $otherPage['post'], ...$answers));
    }

    /** The answer of the row must match the member: a wrong pair ends nothing. */
    public function testAWrongMemberOrPageEndsNothing(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, self::PAGE);
        $this->thread->onVoteRemoved(self::OTHER, self::PAGE);
        $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE_2);
        $this->saveVote(self::AUTHOR, self::PAGE);
        $this->thread->onReviewPublished(self::OTHER, self::PAGE, $review['vote']);
        $this->thread->onReviewPublished(self::AUTHOR, self::PAGE_2, $review['vote']);

        self::assertSame(['publish', 'publish'], $this->statuses($review['post'], $answer));
    }

    /** An older page can hold one row per category: a new one is no news about the other. */
    public function testAnotherRowOfTheSameMemberOnTheSamePageDoesNotCount(): void
    {
        global $wpdb;
        $review = $this->review();
        $this->daysPass();
        self::assertNotFalse($wpdb->insert(TableRegistry::votes(), [
            'voter_user_id' => self::AUTHOR, 'page_id' => self::PAGE, 'category_id' => 7, 'vote_type' => 1, 'weight' => 1, 'status' => 1, 'created_at' => current_time('mysql'),
        ]), $wpdb->last_error);

        $this->announce(self::AUTHOR, self::PAGE, $review['vote']);

        self::assertSame(['publish'], $this->statuses($review['post']));
    }

    // ── left as it is ───────────────────────────────────────────────────

    public function testARemovalByStaffOrByADisputeEndsNothing(): void
    {
        global $wpdb;
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        foreach ([2, 3] as $status) {
            self::assertNotFalse($wpdb->update(TableRegistry::votes(), ['status' => $status], ['id' => $review['vote']]));
            $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE);
            self::assertSame(['publish', 'publish'], $this->statuses($review['post'], $answer), "status {$status}");
        }

        // Also when it happens between saving the review and telling the feed.
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = post_date - INTERVAL 9 DAY WHERE ID IN (%d, %d)", $review['post'], $answer));
        $this->thread->onReviewPublished(self::AUTHOR, self::PAGE, $review['vote']);
        self::assertSame(['publish', 'publish'], $this->statuses($review['post'], $answer));
    }

    public function testAReviewHiddenByModerationComesBackHidden(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        $this->hide($review['act']);
        $this->daysPass();

        $this->remove();
        self::assertSame(['publish', 'publish'], $this->statuses($review['post'], $answer));
        self::assertSame([], $this->deletedEvents());

        self::assertSame($review, $this->review(), 'the same post, which is still hidden');
        self::assertTrue((new HiddenActivityRepository())->exists($review['act']));
    }

    /** Hidden or not hidden can't be told: then it counts as hidden. */
    public function testWhatCannotBeReadIsLeftAsItIs(): void
    {
        global $wpdb;
        $review = $this->review();
        foreach (['/COUNT\(\*\) FROM ' . preg_quote(TableRegistry::hiddenActivities(), '/') . '/', '/SELECT act_id FROM ' . PeepSoActivitiesTable::name() . '/'] as $read) {
            (new VoteRepository())->delete(self::AUTHOR, self::PAGE);
            $wpdb->failQueriesMatching = $read;
            $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE);
            self::assertGreaterThan(0, $wpdb->injectedFailures, $read);
            $wpdb->clearFaultInjection();
            self::assertSame(['publish'], $this->statuses($review['post']), $read);
        }

        $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE);
        self::assertSame(['trash'], $this->statuses($review['post']), 'control');
    }

    public function testAHiddenAnswerGoesWithTheReviewAndStaysOnTheHiddenList(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        $act    = (new PeepSoActivityWriter())->findActIdForExternal('review_reply', $answer);
        $this->hide($act);

        $this->remove();

        self::assertSame(['trash', 'trash'], $this->statuses($review['post'], $answer));
        self::assertTrue((new HiddenActivityRepository())->exists($act));
    }

    // ── what a removal left behind ──────────────────────────────────────

    /** The clean-up failed, or the review was removed before there was one. */
    public function testWritingAgainEndsWhatIsLeftOfTheRemovedReview(): void
    {
        $first  = $this->review();
        $answer = $this->answer($first['vote']);
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, self::PAGE);

        $second = $this->review();

        self::assertNotSame($first['post'], $second['post']);
        self::assertSame(['trash', 'trash', 'publish'], $this->statuses($first['post'], $answer, $second['post']));
    }

    public function testAnEditEndsNothing(): void
    {
        $review = $this->review();
        $answer = $this->answer($review['vote']);
        $this->daysPass();

        self::assertSame($review, $this->review(), 'an active review saved again is the same review');

        // A review that took over an earlier one's post before this rule
        // existed: its comments of today belong to it.
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = post_date - INTERVAL 9 DAY WHERE ID IN (%d, %d)", $review['post'], $answer));
        self::assertSame($review, $this->review());
        self::assertSame(['publish', 'publish'], $this->statuses($review['post'], $answer));
    }

    public function testATrashThatFailsIsMadeUpForWhenTheReviewIsWrittenAgain(): void
    {
        $first = $this->review();
        $this->daysPass();
        $GLOBALS['__rrt_no_trash'] = [$first['post']];
        \BCC\Core\Log\Logger::reset();
        $this->remove();
        self::assertSame([[], ['publish']], [$this->deletedEvents(), $this->statuses($first['post'])]);
        self::assertContains('error', array_column(\BCC\Core\Log\Logger::$lines, 'level'));

        $GLOBALS['__rrt_no_trash'] = [];
        self::assertNotSame($first['post'], $this->review()['post']);
        self::assertSame(['trash'], $this->statuses($first['post']));
    }

    // ── two things at one moment ────────────────────────────────────────

    public function testTwoSavesAtOneMomentKeepTheNewPost(): void
    {
        $first = $this->review();
        $this->daysPass();
        $this->remove();

        $vote = $this->saveVote(self::AUTHOR, self::PAGE);
        self::assertSame($vote, $this->saveVote(self::AUTHOR, self::PAGE));
        $this->announce(self::AUTHOR, self::PAGE, $vote);
        $new    = $this->live(self::AUTHOR, $vote);
        $answer = $this->answer($vote);
        $this->announce(self::AUTHOR, self::PAGE, $vote);

        self::assertSame($new, $this->live(self::AUTHOR, $vote));
        self::assertSame(['publish'], $this->statuses($answer), 'an answer to the new review stays too');
        self::assertNotSame($first['post'], $new['post']);
    }

    /** The member writes again while the removal is still cleaning up. */
    public function testARemovalThatIsOvertakenDoesNotEndTheNewReview(): void
    {
        $first = $this->review();
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, self::PAGE);
        $second = null;
        $GLOBALS['__rrt_after_lookup'] = function () use (&$second): void {
            $second = $this->review();
        };

        $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE);

        self::assertNotNull($second);
        self::assertSame(['trash', 'publish'], $this->statuses($first['post'], $second['post']));
    }

    /** The same, when the lookup already finds the new review's post. */
    public function testAPostFoundUnderAnActiveReviewIsNotEnded(): void
    {
        $review = $this->review();
        (new VoteRepository())->delete(self::AUTHOR, self::PAGE);
        $GLOBALS['__rrt_after_lookup'] = function (): void {
            $this->saveVote(self::AUTHOR, self::PAGE);
        };

        $this->thread->onVoteRemoved(self::AUTHOR, self::PAGE);

        self::assertSame(['publish'], $this->statuses($review['post']));
    }

    // ── the wiring ──────────────────────────────────────────────────────

    public function testTheHooksRunBeforeTheFeedPostIsMade(): void
    {
        $GLOBALS['__rrt_hooks'] = [];
        RemovedReviewThread::registerHooks(fn (): RemovedReviewThread => $this->thread);
        self::assertSame(['bcc_trust_vote_removed' => [10], 'bcc_review_published' => [9]], array_map('array_keys', $GLOBALS['__rrt_hooks']));
        [$removed, $removedArgs]     = $GLOBALS['__rrt_hooks']['bcc_trust_vote_removed'][10][0];
        [$published, $publishedArgs] = $GLOBALS['__rrt_hooks']['bcc_review_published'][9][0];
        self::assertSame([2, 3], [$removedArgs, $publishedArgs]);

        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Plugin.php');
        self::assertSame(1, preg_match_all('/^\s*Services\\\\Feed\\\\RemovedReviewThread::registerHooks\(/m', $plugin));
        self::assertSame(1, preg_match('/->handleReviewPublished\((?:(?!add_action).)*?\}, (\d+), 4\);/s', $plugin, $writer));
        self::assertGreaterThan(9, (int) $writer[1]);

        $first = $this->review();
        $this->daysPass();
        (new VoteRepository())->delete(self::AUTHOR, self::PAGE);
        $removed(self::AUTHOR, self::PAGE);
        self::assertSame(['trash'], $this->statuses($first['post']));

        // Connected again by hand.
        $GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, ['post_status' => 'publish'], ['ID' => $first['post']]);
        update_post_meta($first['post'], '_bcc_activity_sidecar_id', $first['vote']);
        $published(self::AUTHOR, self::PAGE, $this->saveVote(self::AUTHOR, self::PAGE));
        self::assertSame(['trash'], $this->statuses($first['post']));
    }

    public function testAFailureIsLoggedAndNeverReachesTheMember(): void
    {
        $GLOBALS['__rrt_hooks'] = [];
        RemovedReviewThread::registerHooks(static fn (): RemovedReviewThread => throw new \RuntimeException('no database'));
        \BCC\Core\Log\Logger::reset();

        $GLOBALS['__rrt_hooks']['bcc_trust_vote_removed'][10][0][0](self::AUTHOR, self::PAGE);
        $GLOBALS['__rrt_hooks']['bcc_review_published'][9][0][0](self::AUTHOR, self::PAGE, 1);

        self::assertSame(['error', 'error'], array_column(\BCC\Core\Log\Logger::$lines, 'level'));
    }

    // ── staff ───────────────────────────────────────────────────────────

    public function testStaffCanStillReadAndCloseAnOpenReport(): void
    {
        $review  = $this->review();
        $reports = new ContentReportRepository();
        $ids     = array_map(static fn (int $by): int => $reports->create($by, 'feed_item', $review['act'], 'spam', 'Please look.'), [self::OTHER, self::OWNER, self::STAFF]);
        $queue   = new ModerationQueueService($reports, new HiddenActivityRepository(), new PostShortcodeRepository(), new GifRepository());
        $rows    = static fn (int $status): array => array_values(array_filter($queue->getQueue($status, 1, 50)['items'], static fn (array $row): bool => in_array($row['id'], $ids, true)));
        $before  = $rows(ModerationQueueService::STATUS_PENDING);
        self::assertCount(3, $before);

        $this->remove();

        self::assertSame($before, $rows(ModerationQueueService::STATUS_PENDING), 'the list says the same as before');
        self::assertSame(['review', self::AUTHOR, false], [$before[0]['target']['post_kind'], $before[0]['target']['author_id'], $before[0]['currently_hidden']]);

        self::assertTrue($queue->resolve($ids[0], ModerationQueueService::ACTION_DISMISS, self::STAFF)['ok'] ?? false);
        self::assertTrue($queue->resolve($ids[1], ModerationQueueService::ACTION_HIDE, self::STAFF)['ok'] ?? false);
        self::assertSame([], $rows(ModerationQueueService::STATUS_PENDING));
        self::assertTrue($queue->resolve($ids[1], ModerationQueueService::ACTION_RESTORE, self::STAFF)['ok'] ?? false);
        self::assertSame(['trash'], $this->statuses($review['post']), 'no button brings the removed review back');
    }

    /** @return iterable<string, array{bool}> */
    public static function moments(): iterable
    {
        yield 'after the next review was written'  => [true];
        yield 'before the next review was written' => [false];
    }

    /** What staff decide about the removed review is not about the next one. */
    #[DataProvider('moments')]
    public function testHidingTheRemovedReviewLeavesTheNextOneAlone(bool $writtenFirst): void
    {
        $first   = $this->review();
        $answer  = $this->answer($first['vote']);
        $reports = new ContentReportRepository();
        $hidden  = new HiddenActivityRepository();
        $queue   = new ModerationQueueService($reports, $hidden, new PostShortcodeRepository(), new GifRepository());
        $report  = $reports->create(self::OTHER, 'feed_item', $first['act'], 'spam', 'Please look.');
        $this->daysPass();
        $this->remove();

        $second = $writtenFirst ? $this->review() : null;
        self::assertTrue($queue->resolve($report, ModerationQueueService::ACTION_HIDE, self::STAFF)['ok'] ?? false);
        self::assertTrue($hidden->exists($first['act']), 'control');
        self::assertNull((new VoteRepository())->findReviewVoteByActivity($first['act']), 'no page to work out again');
        $second ??= $this->review();

        self::assertSame($first['vote'], $second['vote'], 'control: the row is used again');
        self::assertSame([true, 1, false, ['publish']], $this->shown($second));

        // Hiding the next review itself still works.
        $this->hide($second['act']);
        self::assertSame([false, 0, true, ['publish']], $this->shown($second));

        // For the way back by hand.
        self::assertSame([$first['vote'], $first['vote']], [(int) get_post_meta($first['post'], '_bcc_ended_sidecar_id', true), (int) get_post_meta($answer, '_bcc_ended_sidecar_id', true)]);
    }

    public function testANumberThatCannotBeTakenOffIsLogged(): void
    {
        $review = $this->review();
        $GLOBALS['__rrt_no_release'] = [$review['post']];
        \BCC\Core\Log\Logger::reset();

        $this->remove();

        self::assertSame(['trash'], $this->statuses($review['post']));
        self::assertCount(1, $this->deletedEvents());
        self::assertContains('error', array_column(\BCC\Core\Log\Logger::$lines, 'level'));
    }

    /**
     * @param array{vote: int, post: int, act: int} $review
     * @return array{bool, int, bool, list<string>} in the page's list, counted for its score, hidden in the feed, its post
     */
    private function shown(array $review): array
    {
        $votes = new VoteRepository();

        return [
            $votes->findReviewForReply($review['vote']) !== null,
            (int) $votes->getVoteAggregatesForPage(self::PAGE)->vote_count,
            (new HiddenActivityRepository())->exists($review['act']),
            $this->statuses($review['post']),
        ];
    }
}
