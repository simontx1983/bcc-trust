<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Feed\ActivityFeedService;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\Feed\RepostEngagementSource;
use BCC\Trust\Core\Services\GroupContextResolver;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-346 read side, through the REAL FeedRankingService (the seam every feed
 * surface shares), on the same harness as {@see SecretPageFeedProjectionTest}.
 *
 * Pins what the unit test of the stage cannot: that the stage is on every
 * surface, and that the ONE shared, cached `/feed/hot` payload carries
 * nothing viewer-specific while the per-viewer filter after it still removes
 * a root the reader blocked.
 *
 *   - a repost reads its root on the feed, the hot feed, a wall and the
 *     permalink (one stage, one wrapper);
 *   - the shared hot payload holds the ANONYMOUS answer: the root an anonymous
 *     reader may see, `viewer_has_reposted` false;
 *   - a signed-in reader who blocked the root's author loses a plain repost
 *     of it and keeps a quote of it, neutral and without the root's numbers,
 *     and the cached page itself is not touched by that;
 *   - a deleted root is swept out of the cached page the same two ways.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RepostFeedReadSideTest extends TestCase
{
    private const READER = 5;
    private const POSTER = 42;
    private const AUTHOR = 3;   // the ROOT's author
    private const ROOT   = 10;
    private const PLAIN  = 20;  // a plain repost of ROOT
    private const QUOTE  = 21;  // a quote of ROOT
    private const OTHER  = 30;

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-feed-stubs.php';
        \bcc_spl_load_core();

        $GLOBALS['__bcc_spl'] = ['secret' => [], 'statuses' => [], 'posts' => []];
        $GLOBALS['__bcc_spf'] = [
            'pages'   => [],
            'by_id'   => [],
            'blocked' => [],
            'parents' => [],
            'reads'   => [],
            'cache'   => [],
        ];

        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $wpdb            = new \BccSecretPageListWpdb();
        $wpdb->other     = \Closure::fromCallable('bcc_spf_parents_sql');
        $GLOBALS['wpdb'] = $wpdb;

        // The page: a plain repost, a quote and an ordinary post; ROOT is readable.
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([
            self::repost(self::PLAIN, ''),
            self::repost(self::QUOTE, 'my words'),
            self::post(self::OTHER),
        ])];
        $GLOBALS['__bcc_spf']['by_id'][self::ROOT] = self::post(self::ROOT, self::AUTHOR);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_spl'], $GLOBALS['__bcc_spf']);
        $GLOBALS['wpdb'] = $this->priorWpdb;
    }

    // ── every surface goes through the stage ─────────────────

    public function testTheForYouFeedNestsTheRoot(): void
    {
        $items = $this->service()->getFeed(self::READER, 'for_you')['items'];

        self::assertSame(['feed_20', 'feed_21', 'feed_30'], array_column($items, 'id'));
        self::assertSame('feed_10', $items[0]['repost_of']['id']);
        self::assertSame('feed_10', $items[1]['repost_of']['id']);
        self::assertNull($items[2]['repost_of']);
    }

    public function testTheWallAndTheHotFeedAndThePermalinkNestItToo(): void
    {
        $service = $this->service();
        $wall    = $service->getActivityForAuthor(self::POSTER, self::READER)['items'];
        $hot     = $service->getHotFeed(null, 20, 0)['items'];
        $GLOBALS['__bcc_spf']['by_id'][self::PLAIN] = self::repost(self::PLAIN, '');
        $link    = $service->getActivityById(self::PLAIN, self::READER);

        self::assertSame('feed_10', $wall[0]['repost_of']['id']);
        self::assertSame('feed_10', $hot[0]['repost_of']['id']);
        self::assertSame('feed_10', $link['repost_of']['id'] ?? null);
    }

    public function testAnUnreadableRootDropsThePlainRepostAndNeutralisesTheQuoteOnTheFeed(): void
    {
        unset($GLOBALS['__bcc_spf']['by_id'][self::ROOT]);

        $items = $this->service()->getFeed(self::READER, 'for_you')['items'];

        self::assertSame(['feed_21', 'feed_30'], array_column($items, 'id'));
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable']);
        self::assertStringNotContainsString('feed_10', (string) json_encode($items[0]));
    }

    // ── the shared hot payload ────────────────────────────

    public function testTheSharedHotPayloadHoldsOnlyTheAnonymousAnswer(): void
    {
        $service = $this->service(mine: [self::ROOT => true]);

        // The signed-in reader reposted the root; the page is built for nobody.
        $service->getHotFeed(null, 20, self::READER);

        $cached = array_values(array_filter($GLOBALS['__bcc_spf']['cache'], 'is_array'));
        self::assertCount(1, $cached);
        $plain = $cached[0]['items'][0];
        self::assertSame('feed_10', $plain['repost_of']['id']);
        self::assertFalse($plain['viewer_has_reposted'], 'no reader-specific flag in the shared payload');
        self::assertFalse($plain['repost_of']['viewer_has_reposted']);
        self::assertNotContains(0, $this->source->viewerIds, 'the viewer-specific read is never asked for the shared build');
    }

    public function testAReaderWhoBlockedTheRootsAuthorLosesThePlainRepostAndKeepsTheQuoteNeutral(): void
    {
        $GLOBALS['__bcc_spf']['blocked'] = [self::AUTHOR];
        $service = $this->service();

        $items = $service->getHotFeed(null, 20, self::READER)['items'];

        self::assertSame(['feed_21', 'feed_30'], array_column($items, 'id'));
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable']);
        self::assertNull($items[0]['repost_count']);
        self::assertNull($items[0]['quote_count']);
        self::assertFalse($items[0]['viewer_has_reposted']);
        self::assertSame('my words', $items[0]['body']['text']);
        self::assertStringNotContainsString('feed_10', (string) json_encode($items[0]));

        // The shared page is untouched, so everyone else still sees the root.
        $cached = array_values(array_filter($GLOBALS['__bcc_spf']['cache'], 'is_array'));
        self::assertSame(['feed_20', 'feed_21', 'feed_30'], array_column($cached[0]['items'], 'id'));
        self::assertSame('feed_10', $cached[0]['items'][1]['repost_of']['id']);
        self::assertSame(['feed_20', 'feed_21', 'feed_30'], array_column($service->getHotFeed(null, 20, 0)['items'], 'id'));
    }

    public function testABlockOnSomeoneElseChangesNothing(): void
    {
        $GLOBALS['__bcc_spf']['blocked'] = [999];

        $items = $this->service()->getHotFeed(null, 20, self::READER)['items'];

        self::assertSame(['feed_20', 'feed_21', 'feed_30'], array_column($items, 'id'));
        self::assertSame('feed_10', $items[0]['repost_of']['id']);
    }

    // ── the staff "not for public surfaces" list reaches nested roots ────

    public function testTheHotFeedDoesNotNestARootByAStaffExcludedAccount(): void
    {
        $GLOBALS['__bcc_spf']['public_excluded'] = [self::AUTHOR];

        $items = $this->service()->getHotFeed(null, 20, 0)['items'];

        self::assertSame(['feed_21', 'feed_30'], array_column($items, 'id'), 'the plain repost goes');
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable'], 'the quote stays, neutral');
        self::assertStringNotContainsString('feed_10', (string) json_encode($items));
        $cached = array_values(array_filter($GLOBALS['__bcc_spf']['cache'], 'is_array'));
        self::assertStringNotContainsString('feed_10', (string) json_encode($cached[0]['items']), 'nor in the shared page');
    }

    public function testTheStaffListIsAHotFeedRuleAndNotAFeedRule(): void
    {
        $GLOBALS['__bcc_spf']['public_excluded'] = [self::AUTHOR];

        $items = $this->service()->getFeed(self::READER, 'for_you')['items'];

        self::assertSame('feed_10', $items[0]['repost_of']['id'], 'every other surface is unchanged');
    }

    // ── a deleted root ────────────────────────────────────

    public function testDeletingTheRootSweepsItOutOfTheCachedHotPage(): void
    {
        $service = $this->service();
        $service->getHotFeed(null, 20, 0);

        $service->forgetDeletedPost(self::ROOT);

        $cached = array_values(array_filter($GLOBALS['__bcc_spf']['cache'], 'is_array'));
        $items  = $cached[0]['items'];
        self::assertSame(['feed_21', 'feed_30'], array_column($items, 'id'), 'the plain repost goes with it');
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable'], 'the quote stays, neutral');
        self::assertStringNotContainsString('feed_10', (string) json_encode($items));
    }

    public function testDeletingAnUnrelatedPostLeavesTheCachedPageAlone(): void
    {
        $service = $this->service();
        $service->getHotFeed(null, 20, 0);
        $before = json_encode($GLOBALS['__bcc_spf']['cache']);

        $service->forgetDeletedPost(999);

        self::assertSame($before, json_encode($GLOBALS['__bcc_spf']['cache']));
    }

    // ── the wiring ────────────────────────────────────────

    public function testNoSurfaceCallsThePipelineDirectly(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Services/Feed/FeedRankingService.php');

        // One call inside the wrapper, one inside the root loader's closure.
        self::assertSame(2, substr_count($src, '$this->hydrationPipeline->hydrate('));
        self::assertGreaterThanOrEqual(8, substr_count($src, '$this->hydrateFeedItems('));
    }

    // ── helpers ───────────────────────────────────────────

    /** @var object{viewerIds: list<int>} */
    private $source;

    /** @param array<int, true> $mine */
    private function service(array $mine = []): FeedRankingService
    {
        $this->source = new class ($mine) implements RepostEngagementSource {
            /** @var list<int> */
            public array $viewerIds = [];

            /** @param array<int, true> $mine */
            public function __construct(private readonly array $mine)
            {
            }

            public function linksFor(array $actIds): ?array
            {
                $links = [];
                foreach ($actIds as $id) {
                    if ($id === 20) {
                        $links[20] = ['root' => 10, 'plain' => true];
                    }
                    if ($id === 21) {
                        $links[21] = ['root' => 10, 'plain' => false];
                    }
                }

                return $links;
            }

            public function repostCountsFor(array $rootActIds): ?array
            {
                return array_fill_keys($rootActIds, 4);
            }

            public function quoteCountsFor(array $rootActIds): ?array
            {
                return array_fill_keys($rootActIds, 2);
            }

            public function viewerRepostedFor(array $rootActIds, int $viewerId): ?array
            {
                $this->viewerIds[] = $viewerId;

                return $this->mine;
            }

            public function repostableFor(array $actIds, int $viewerId): ?array
            {
                return array_fill_keys($actIds, false);
            }
        };

        return new FeedRankingService(
            new ActivityFeedService(),
            new ReputationRepository(),
            new HiddenActivityRepository(),
            new GroupContextResolver(),
            new FeedHydrationPipeline(),
            null,
            $this->source
        );
    }

    /** @return array<string, mixed> */
    private static function post(int $actId, int $author = self::POSTER): array
    {
        return ['body' => ['text' => 'hello']] + \bcc_spf_item($actId, 'status', 100 + $actId, $author);
    }

    /** @return array<string, mixed> */
    private static function repost(int $actId, string $text): array
    {
        return ['body' => ['text' => $text]] + \bcc_spf_item($actId, 'status', 100 + $actId, self::POSTER);
    }
}
