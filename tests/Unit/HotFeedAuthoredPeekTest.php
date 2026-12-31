<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What the landing page's "ON THE FLOOR RIGHT NOW" peek actually returns.
 *
 * The audit that prompted this found the section showing three items:
 * "Started watching 3 cards.", a test account's post, and "Started watching
 * 1 card." — system activity with no engagement under a "right now" banner,
 * which reads as nobody being there. The peek now asks for posts PEOPLE
 * WROTE.
 *
 * ⭐ THIS FILE OWNS THE PAGE CONTENT. `HotFeedAuthoredVariantTest` owns the
 * cache key space (the variant is its own entry, and both sweeps reach it);
 * `AuthoredPostKindsTest` owns which kinds count as authored and the
 * anti-drift check against bcc-core's map; `FeedExclusionReadFailureTest`
 * owns the fail-closed posture of the three lists this build reads. Here:
 * the filter, the over-fetch, the slice, and the cursor.
 *
 * ⚠ The over-fetch is the part worth pinning rather than trusting. The
 * filter runs on the HYDRATED page, not in the candidate query (bcc-core's
 * `ActivityFeedService::getFeed()` derives its module list from the scope
 * and takes no caller override), so a peek that read only `$limit`
 * candidates would come back near-empty exactly when the floor is busy with
 * automatic items — the situation the variant exists for. These tests assert
 * the candidate limit that was actually requested, not just the page that
 * came back, because the two can only be told apart that way.
 */
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HotFeedAuthoredPeekTest extends TestCase
{
    /** What the landing peek asks for. */
    private const PEEK = 3;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/feed-f02-wiring-stubs.php';
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
        $GLOBALS['__bcc_f02feed'] = [
            'is_admin'   => false,
            'friend_ids' => [],
            'calls'      => [],
            'feed_rows'  => [],
        ];
        // The rows name their author, as real ones do, so the suspension read
        // runs. It answers: nobody.
        $GLOBALS['wpdb'] = new class () {
            public string $prefix     = 'wp_';
            public string $usermeta   = 'wp_usermeta';
            public string $last_error = '';

            public function query(string $sql): int
            {
                unset($sql);

                return 0;
            }

            /** @return list<string> */
            public function get_col(?string $sql): array
            {
                unset($sql);

                return [];
            }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_f02feed'], $GLOBALS['wpdb']);
        parent::tearDown();
    }

    // ── 1. the filter ───────────────────────────────────────────────────

    /**
     * ⚠⚠ THE HEADLINE, and the audit's finding in one assertion: the
     * automatic items are gone and the written ones are kept.
     */
    public function testThePeekKeepsWrittenPostsAndDropsTheAutomaticOnes(): void
    {
        $this->rows([
            ['watch_1', 'watch_batch'],
            ['status_1', 'status'],
            ['claim_1', 'page_claim'],
            ['review_1', 'review'],
            ['dispute_1', 'dispute_signed'],
        ]);

        $page = $this->peek();

        self::assertSame(['status_1', 'review_1'], array_column($page['items'], 'id'));
    }

    /**
     * ⚠ Anti-vacuity, and the control that would catch a filter applied to
     * the wrong variant: the DEFAULT hot feed still shows everything. The
     * signed-in hot feed's automatic items are not what the audit asked to
     * remove, and removing them there would be a silent regression nothing
     * else in this suite would notice.
     */
    public function testTheDefaultHotFeedStillShowsAutomaticItems(): void
    {
        $this->rows([
            ['watch_1', 'watch_batch'],
            ['status_1', 'status'],
        ]);

        $page = $this->service()->getHotFeed(null, self::PEEK, 0);

        self::assertSame(['watch_1', 'status_1'], array_column($page['items'], 'id'));
    }

    /**
     * A floor that is genuinely all automatic activity returns NOTHING,
     * rather than falling back to showing it anyway. The client hides the
     * section below three items, so an empty page is the designed outcome.
     */
    public function testAFloorOfOnlyAutomaticItemsReturnsAnEmptyPage(): void
    {
        $this->rows([
            ['watch_1', 'watch_batch'],
            ['watch_2', 'watch_batch'],
            ['claim_1', 'page_claim'],
        ]);

        self::assertSame([], $this->peek()['items']);
    }

    /**
     * ⚠ An item with no `post_kind` is dropped, not admitted. A malformed or
     * legacy row must not reach a public page by default — see
     * AuthoredPostKinds' fail-closed note.
     */
    public function testAnItemWithNoKindIsDropped(): void
    {
        $GLOBALS['__bcc_f02feed']['feed_rows'] = [
            ['id' => 'bare_1'],
            ['id' => 'status_1', 'post_kind' => 'status'],
        ];

        self::assertSame(['status_1'], array_column($this->peek()['items'], 'id'));
    }

    // ── 2. the over-fetch ───────────────────────────────────────────────

    /**
     * ⚠⚠ The peek reads MORE candidates than it returns. Without this the
     * filter would have 3 rows to work with and the section would be empty
     * most of the time.
     */
    public function testThePeekReadsMoreCandidatesThanItReturns(): void
    {
        $this->peek();

        self::assertSame(
            self::PEEK * FeedRankingService::HOT_AUTHORED_OVERFETCH,
            $this->requestedLimit(),
            'the authored peek must over-fetch candidates'
        );
    }

    /**
     * ⚠ And the default variant does NOT, so the over-fetch cost is paid
     * only by the surface that needs it. A 20-item signed-in hot feed
     * reading 200 candidates would be a real regression.
     */
    public function testTheDefaultVariantDoesNotOverFetch(): void
    {
        $this->service()->getHotFeed(null, self::PEEK, 0);

        self::assertSame(self::PEEK, $this->requestedLimit());
    }

    /**
     * ⚠ The over-fetch is capped, so a large page cannot ask bcc-core for a
     * limit it clamps anyway (`getFeed()` caps at 50) — and cannot ask for a
     * page outside the range the cache sweeps know about.
     */
    public function testTheOverFetchIsCappedAtTheLargestCacheablePage(): void
    {
        $this->service()->getHotFeed(null, 20, 0, true);

        self::assertSame(FeedRankingService::HOT_CACHE_MAX_LIMIT, $this->requestedLimit());
        self::assertLessThanOrEqual(
            FeedRankingService::HOT_CACHE_MAX_LIMIT,
            $this->requestedLimit(),
            '20 * OVERFETCH would be 200, which bcc-core would clamp silently'
        );
    }

    // ── 3. the slice and the cursor ─────────────────────────────────────

    public function testThePageIsCutBackToTheSizeAskedFor(): void
    {
        $this->rows([
            ['s1', 'status'], ['s2', 'status'], ['s3', 'status'],
            ['s4', 'status'], ['s5', 'status'],
        ]);

        $page = $this->peek();

        self::assertSame(['s1', 's2', 's3'], array_column($page['items'], 'id'));
    }

    /**
     * ⚠⚠ The cursor is dropped on the authored page, deliberately.
     *
     * `has_more` / `next_cursor` describe the CANDIDATE page, and the filter
     * removed rows from inside it — so following that cursor would resume
     * after the last candidate read and silently skip every authored post
     * the filter had no room for. "There is no next page" is the only
     * honest answer without a second read, and the peek has no load-more.
     */
    public function testTheAuthoredPageReportsNoNextPage(): void
    {
        $this->rows([['s1', 'status'], ['s2', 'status'], ['s3', 'status'], ['s4', 'status']]);

        $page = $this->peek();

        self::assertFalse($page['pagination']['has_more']);
        self::assertNull($page['pagination']['next_cursor']);
    }

    /**
     * ⚠ A short page is returned SHORT, with no refill — the same choice
     * `dropFilteredItems()` already makes for its own filters. A refill
     * would cost a second candidate read on every build.
     */
    public function testAShortPageIsNotRefilled(): void
    {
        $this->rows([
            ['s1', 'status'],
            ['watch_1', 'watch_batch'],
            ['watch_2', 'watch_batch'],
        ]);

        $page = $this->peek();

        self::assertCount(1, $page['items']);
        self::assertCount(1, $GLOBALS['__bcc_f02feed']['getfeed_args'], 'exactly one candidate read');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @param list<array{string, string}> $kinds id + post_kind pairs */
    private function rows(array $kinds): void
    {
        $rows = [];
        foreach ($kinds as [$id, $kind]) {
            $rows[] = ['id' => $id, 'post_kind' => $kind, 'author' => ['id' => 42]];
        }
        $GLOBALS['__bcc_f02feed']['feed_rows'] = $rows;
    }

    /** @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}} */
    private function peek(): array
    {
        return $this->service()->getHotFeed(null, self::PEEK, 0, true);
    }

    /** The candidate `limit` the service actually asked bcc-core for. */
    private function requestedLimit(): int
    {
        $args = $GLOBALS['__bcc_f02feed']['getfeed_args'] ?? [];
        self::assertNotSame([], $args, 'no candidate read happened');

        return (int) $args[0]['limit'];
    }

    private function service(): FeedRankingService
    {
        return new FeedRankingService(
            new \BCC\Core\Feed\ActivityFeedService(),
            new \BCC\Trust\Core\Repositories\ReputationRepository(),
            new \BCC\Trust\Core\Repositories\HiddenActivityRepository(),
            new \BCC\Trust\Core\Services\GroupContextResolver(),
            new \BCC\Trust\Core\Services\Feed\FeedHydrationPipeline(),
            new \BCC\Trust\Core\Services\FeedItemReportVisibility()
        );
    }
}
