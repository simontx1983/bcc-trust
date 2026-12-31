<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\ActivityFeedService;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\FeedItemReportVisibility;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "Following" asks bcc-core for the posts of the pages the viewer watches
 * AND may open; no other feed does. bcc-core's getFeed() is a recorder
 * (feed-f02-wiring-stubs.php), so this reads what it is asked for; which rows
 * that returns is bcc-core's ActivityWatchedPagesTest.
 */
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedWatchedPagesTest extends TestCase
{
    private const VIEWER = 7;
    private const OPEN   = 10;
    private const SECRET = 20;
    private const DRAFT  = 30;

    private \BccSecretPageListWpdb $db;

    private bool $failRead = false;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/feed-f02-wiring-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/user-info-read-stubs.php'; // the Logger a failed read writes to
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
        \bcc_spl_load_core();

        $GLOBALS['__bcc_f02feed'] = ['is_admin' => false, 'friend_ids' => [], 'calls' => []];
        $GLOBALS['__bcc_spl']     = ['secret' => [self::SECRET => true], 'posts' => [
            self::OPEN   => \bcc_spl_post(self::OPEN, 70),
            self::SECRET => \bcc_spl_post(self::SECRET, 70),
            self::DRAFT  => \bcc_spl_post(self::DRAFT, 70, 'peepso-page', 'draft'),
        ]];
        $this->db        = new \BccSecretPageListWpdb();
        $this->db->other = fn (string $sql): array => $this->answer($sql);
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_f02feed']);
    }

    public function testFollowingAsksForTheWatchedPagesTheViewerMayOpen(): void
    {
        $this->feed(self::VIEWER, 'following');

        self::assertSame([self::OPEN], $this->asked(), 'not the secret one, not the draft');
        self::assertCount(1, $this->watchReads());
        self::assertStringContainsString('LIMIT ' . ActivityFeedService::WATCHED_PAGES_MAX, $this->watchReads()[0]);
    }

    public function testAMemberOfTheSecretPageIsAskedForItToo(): void
    {
        $GLOBALS['__bcc_spl']['statuses'][self::SECRET][self::VIEWER] = ['member'];

        $this->feed(self::VIEWER, 'following');

        self::assertSame([self::OPEN, self::SECRET], $this->asked());
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function feedsWithoutWatchedPages(): iterable
    {
        yield 'For you'                  => [self::VIEWER, 'for_you'];
        yield 'signals'                  => [self::VIEWER, 'signals'];
        yield 'Following, signed out'    => [0, 'following'];
    }

    #[DataProvider('feedsWithoutWatchedPages')]
    public function testNoOtherFeedAsksOrReadsThem(int $viewerId, string $scope): void
    {
        $this->feed($viewerId, $scope);

        self::assertNull($this->asked());
        self::assertSame([], $this->watchReads());
    }

    public function testAFailedReadFailsTheFeedAndNeverLeavesThePagesOutSilently(): void
    {
        $this->failRead = true;

        $this->expectException(ActivityReadFailedException::class);
        $this->feed(self::VIEWER, 'following');
    }

    private function feed(int $viewerId, string $scope): void
    {
        (new FeedRankingService(
            new ActivityFeedService(),
            new ReputationRepository(),
            new HiddenActivityRepository(),
            new GroupContextResolver(),
            new FeedHydrationPipeline(),
            new FeedItemReportVisibility()
        ))->getFeed($viewerId, $scope);
    }

    /** @return list<int>|null */
    private function asked(): ?array
    {
        $args = $GLOBALS['__bcc_f02feed']['getfeed_args'] ?? [];
        self::assertCount(1, $args);

        return $args[0]['watchedPageIds'];
    }

    /** @return list<string> */
    private function watchReads(): array
    {
        return array_values(array_filter($this->db->queries, static fn (string $sql): bool => str_contains($sql, 'bcc_page_follows')));
    }

    /** @return list<object> */
    private function answer(string $sql): array
    {
        if (str_contains($sql, 'wp_bcc_page_follows')) {
            if ($this->failRead) {
                $this->db->last_error = 'MySQL server has gone away';
            }

            return array_map(static fn (int $id): object => (object) ['page_id' => (string) $id], [self::OPEN, self::SECRET, self::DRAFT]);
        }
        if (preg_match("/WHERE ID IN \(([\d,]+)\)\s+AND post_type = 'peepso-page'\s+AND post_status = 'publish'/", $sql, $m) === 1) {
            $rows = [];
            foreach (array_map('intval', explode(',', $m[1])) as $id) {
                $post = $GLOBALS['__bcc_spl']['posts'][$id] ?? null;
                if ($post?->post_status === 'publish') {
                    $rows[] = (object) ['ID' => (string) $id, 'post_title' => $post->post_title, 'post_name' => $post->post_name];
                }
            }

            return $rows;
        }

        return [];
    }
}
