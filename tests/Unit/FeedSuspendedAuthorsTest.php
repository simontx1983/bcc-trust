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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * While a member is suspended their posts leave every feed and the
 * single-post page; the member and site admins still see them. Through the
 * REAL FeedRankingService and the REAL UserInfoRepository statement, on
 * {@see SecretPageFeedProjectionTest}'s harness.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedSuspendedAuthorsTest extends TestCase
{
    private const READER    = 5;
    private const ADMIN     = 6;
    private const SUSPENDED = 70;
    private const POSTER    = 42;

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-feed-stubs.php';
        \bcc_spl_load_core();

        $GLOBALS['__bcc_spl'] = ['secret' => [], 'statuses' => [], 'posts' => []];
        $GLOBALS['__bcc_spf'] = [
            'pages'            => ['' => \bcc_spf_page([self::post(1), self::post(2, self::SUSPENDED), self::post(3)], 'c2')],
            'by_id'            => [],
            'blocked'          => [],
            'parents'          => [],
            'reads'            => [],
            'cache'            => [],
            'admins'           => [self::ADMIN],
            'my_groups'        => [77],
            'suspended'        => [self::SUSPENDED],
            'suspension_reads' => [],
        ];

        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $wpdb            = new \BccSecretPageListWpdb();
        $wpdb->other     = \Closure::fromCallable('bcc_spf_parents_sql');
        $GLOBALS['wpdb'] = $wpdb;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_spl'], $GLOBALS['__bcc_spf']);
        $GLOBALS['wpdb'] = $this->priorWpdb;
    }

    /** @return iterable<string, array{string, bool}> the surface, and whether an emptied page is read past */
    public static function surfaces(): iterable
    {
        yield 'home'       => ['home', true];
        yield 'following'  => ['following', true];
        yield 'my groups'  => ['my groups', true];
        yield 'tag'        => ['tag', true];
        yield 'cold start' => ['cold start', true];
        yield 'group'      => ['group', true];
        yield 'page'       => ['page', true];
        yield 'wall'       => ['wall', true];
        yield 'hot'        => ['hot', false];
    }

    #[DataProvider('surfaces')]
    public function testEverySurfaceLeavesThePostOutWithOneRead(string $surface): void
    {
        $payload = $this->payload($surface, self::READER);

        self::assertSame(['feed_1', 'feed_3'], self::ids($payload));
        self::assertSame(['next_cursor' => 'c2', 'has_more' => true], $payload['pagination'], 'the next page is still offered');
        self::assertSame([[self::POSTER, self::SUSPENDED]], $GLOBALS['__bcc_spf']['suspension_reads'], 'one read for the page');
    }

    #[DataProvider('surfaces')]
    public function testTheMemberAndAnAdminStillSeeIt(string $surface): void
    {
        self::assertSame(['feed_1', 'feed_2', 'feed_3'], self::ids($this->payload($surface, self::SUSPENDED)), 'the member');
        self::assertSame(['feed_1', 'feed_2', 'feed_3'], self::ids($this->payload($surface, self::ADMIN)), 'an admin');
    }

    #[DataProvider('surfaces')]
    public function testItComesBackWhenTheSuspensionEnds(string $surface): void
    {
        $this->payload($surface, self::READER);
        $GLOBALS['__bcc_spf']['suspended'] = [];

        self::assertSame(['feed_1', 'feed_2', 'feed_3'], self::ids($this->payload($surface, self::READER)));
    }

    #[DataProvider('surfaces')]
    public function testAnUnreadableSuspensionShowsThePost(string $surface): void
    {
        $GLOBALS['__bcc_spf']['fail_suspended'] = true;

        self::assertSame(['feed_1', 'feed_2', 'feed_3'], self::ids($this->payload($surface, self::READER)));
        self::assertSame(['[UserInfoRepository] suspended-ids read failed'], $GLOBALS['__bcc_spf']['errors'] ?? []);
    }

    #[DataProvider('surfaces')]
    public function testAPageItEmptiesNeverEndsTheFeed(string $surface, bool $readsPast): void
    {
        $GLOBALS['__bcc_spf']['pages'] = [
            ''   => \bcc_spf_page([self::post(2, self::SUSPENDED)], 'c2'),
            'c2' => \bcc_spf_page([self::post(4), self::post(5, self::SUSPENDED)], 'c3'),
        ];

        $payload = $this->payload($surface, self::READER);

        // The hot page is returned short, with its cursor, as for every filter.
        self::assertSame($readsPast ? ['feed_4'] : [], self::ids($payload));
        self::assertSame(['next_cursor' => $readsPast ? 'c3' : 'c2', 'has_more' => true], $payload['pagination']);
    }

    public function testASignedOutReaderDoesNotSeeItEither(): void
    {
        self::assertSame(['feed_1', 'feed_3'], self::ids($this->service()->getHotFeed()));
        self::assertSame(['feed_1', 'feed_3'], self::ids($this->service()->getTagFeed(0, 'validators')));
    }

    public function testAReadersOwnPageAsksNothing(): void
    {
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([self::post(9, self::READER)])];

        $this->service()->getFeed(self::READER, 'for_you');

        self::assertSame([], $GLOBALS['__bcc_spf']['suspension_reads']);
    }

    // ── the single post ───────────────────────────────────

    public function testTheSinglePostIsTheMissingPostsAnswerExceptForTheMemberAndAdmins(): void
    {
        $GLOBALS['__bcc_spf']['by_id'][2] = self::post(2, self::SUSPENDED);
        $service = $this->service();

        self::assertNull($service->getActivityById(2, self::READER));
        self::assertNull($service->getActivityById(2, 0));
        self::assertSame('feed_2', $service->getActivityById(2, self::SUSPENDED)['id'] ?? null);
        self::assertSame('feed_2', $service->getActivityById(2, self::ADMIN)['id'] ?? null);
    }

    public function testCanViewUsesTheAskedAboutMembersExemption(): void
    {
        $GLOBALS['__bcc_spf']['by_id'][2] = self::post(2, self::SUSPENDED);
        $GLOBALS['__bcc_spf']['current']  = self::ADMIN;
        $GLOBALS['__bcc_spf']['is_admin'] = true;

        self::assertFalse($this->service()->canView(2, self::READER), 'the request being an admin lends nothing');
        self::assertTrue($this->service()->canView(2, self::ADMIN));
    }

    // ── reposts of a suspended member's post ──────────────

    /** @return iterable<string, array{string}> */
    public static function repostSurfaces(): iterable
    {
        yield 'home' => ['home'];
        yield 'hot'  => ['hot'];
    }

    #[DataProvider('repostSurfaces')]
    public function testAPlainRepostGoesAndAQuoteStaysWithoutTheOriginal(string $surface): void
    {
        $this->pageOfReposts();

        $items = $this->payload($surface, self::READER)['items'];

        self::assertSame(['feed_21', 'feed_23', 'feed_30'], array_column($items, 'id'));
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable']);
        self::assertSame('my words', $items[0]['body']['text']);
        self::assertFalse($items[0]['permissions']['can_repost']['allowed']);
        self::assertFalse($items[0]['permissions']['can_quote']['allowed']);
        self::assertSame('feed_11', $items[1]['repost_of']['id'], 'a repost of anyone else is untouched');
        self::assertLessThanOrEqual(2, count($GLOBALS['__bcc_spf']['suspension_reads']), 'authors, then originals: never one per original');
    }

    #[DataProvider('repostSurfaces')]
    public function testTheMemberAndAnAdminKeepTheReposts(string $surface): void
    {
        foreach ([self::SUSPENDED, self::ADMIN] as $viewer) {
            $this->pageOfReposts();
            self::assertSame('feed_10', $this->payload($surface, $viewer)['items'][0]['repost_of']['id'] ?? null);
        }
    }

    public function testThePermalinkOfAPlainRepostGoesWithItsOriginal(): void
    {
        $this->pageOfReposts();
        $GLOBALS['__bcc_spf']['by_id'][20] = self::post(20);

        self::assertNull($this->service()->getActivityById(20, self::READER));
        self::assertSame('feed_10', $this->service()->getActivityById(20, self::ADMIN)['repost_of']['id'] ?? null);
    }

    // ── the shared hot page ───────────────────────────────

    public function testTheSharedHotPageIsStoredWithoutTheRuleAndNeverRewritten(): void
    {
        $this->pageOfReposts();
        $GLOBALS['__bcc_spf']['pages']['']['items'][] = self::post(2, self::SUSPENDED);
        $service = $this->service();

        $service->getHotFeed(null, 20, self::READER);
        $stored = json_encode($GLOBALS['__bcc_spf']['cache']);
        $page   = array_values(array_filter($GLOBALS['__bcc_spf']['cache'], 'is_array'))[0];

        self::assertSame(['feed_20', 'feed_21', 'feed_23', 'feed_30', 'feed_2'], array_column($page['items'], 'id'));
        self::assertSame('feed_10', $page['items'][0]['repost_of']['id']);

        $service->getHotFeed(null, 20, self::ADMIN);
        self::assertSame(['feed_21', 'feed_23', 'feed_30'], self::ids($service->getHotFeed()));
        self::assertSame($stored, json_encode($GLOBALS['__bcc_spf']['cache']), 'no reader rewrites it');
    }

    // ── helpers ───────────────────────────────────────────

    /** 20 = plain repost of 10, 21 = quote of 10 (both by the suspended member), 23 = repost of 11, 30 = a post. */
    private function pageOfReposts(): void
    {
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([
            self::post(20),
            self::post(21, self::POSTER, 'my words'),
            self::post(23),
            self::post(30),
        ])];
        $GLOBALS['__bcc_spf']['by_id'] = [10 => self::post(10, self::SUSPENDED), 11 => self::post(11, 43)];
    }

    /** @return array<string, mixed> */
    private function payload(string $surface, int $viewerId): array
    {
        $service = $this->service();

        return match ($surface) {
            'home'       => $service->getFeed($viewerId, 'for_you'),
            'following'  => $service->getFeed($viewerId, 'following'),
            'my groups'  => $service->getFeed($viewerId, 'groups'),
            'tag'        => $service->getTagFeed($viewerId, 'validators'),
            'cold start' => $service->getHotFeedForViewer($viewerId, 3),
            'group'      => $service->getGroupFeed($viewerId, 77),
            'page'       => $service->getActivityForPage(900, $viewerId),
            'wall'       => $service->getActivityForAuthor(self::SUSPENDED, $viewerId),
            'hot'        => $service->getHotFeed(null, 20, $viewerId),
            default      => self::fail('unknown surface ' . $surface),
        };
    }

    private function service(): FeedRankingService
    {
        return new FeedRankingService(
            new ActivityFeedService(),
            new ReputationRepository(),
            new HiddenActivityRepository(),
            new GroupContextResolver(),
            new FeedHydrationPipeline(),
            null,
            new class () implements RepostEngagementSource {
                public function linksFor(array $actIds): ?array
                {
                    return array_intersect_key([
                        20 => ['root' => 10, 'plain' => true],
                        21 => ['root' => 10, 'plain' => false],
                        23 => ['root' => 11, 'plain' => true],
                    ], array_flip($actIds));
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
                    return [];
                }

                public function repostableFor(array $actIds, int $viewerId): ?array
                {
                    return array_fill_keys($actIds, true);
                }
            }
        );
    }

    /** @return array<string, mixed> */
    private static function post(int $actId, int $author = self::POSTER, string $text = ''): array
    {
        return [
            'body'        => ['text' => $text],
            'permissions' => ['can_repost' => ['allowed' => true], 'can_quote' => ['allowed' => true]],
        ] + \bcc_spf_item($actId, 'status', 100 + $actId, $author);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private static function ids(array $payload): array
    {
        return array_column($payload['items'], 'id');
    }
}
