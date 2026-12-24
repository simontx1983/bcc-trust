<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Feed\ActivityFeedService;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\Feed\RepostEngagementSource;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Support\WatchPostVisibility;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An automatic "Started watching N cards" post follows its author's "Hide my
 * watchlist" switch, on every feed and on the post's own page. Through the
 * REAL FeedRankingService, ProfileAccess and PrivacySettings, on
 * {@see SecretPageFeedProjectionTest}'s harness; the settings are answered by
 * tests/Stubs/user-meta-repository-double.php, with its memo on, so a read
 * here is a read there.
 */
#[CoversClass(WatchPostVisibility::class)]
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WatchPostsFollowTheSwitchTest extends TestCase
{
    private const READER = 5;
    private const ADMIN  = 6;
    private const POSTER = 42;
    /** Hides their watchlist. */
    private const HIDES  = 70;
    /** Does not. */
    private const SHOWS  = 71;

    /** 1 and 4 are ordinary posts; 2 and 3 are watch posts, 2 by the member who hides. */
    private const ALL = ['feed_1', 'feed_2', 'feed_3', 'feed_4'];

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-feed-stubs.php';
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        \bcc_spl_load_core();
        if (!\function_exists('get_user_meta')) {
            eval('function get_user_meta($id, $key = "", $single = false) { return $GLOBALS["__bcc_wps"][(int) $id][$key] ?? ""; }');
        }

        $GLOBALS['__bcc_wps'] = [self::HIDES => ['bcc_privacy_watching_hidden' => '1']];
        $GLOBALS['__bcc_spl'] = ['secret' => [], 'statuses' => [], 'posts' => []];
        $GLOBALS['__bcc_spf'] = [
            'pages'     => ['' => \bcc_spf_page([
                self::post(1),
                self::watchPost(2, self::HIDES),
                self::watchPost(3, self::SHOWS),
                self::post(4, self::HIDES),
            ], 'c2')],
            'by_id'     => [],
            'blocked'   => [],
            'parents'   => [],
            'reads'     => [],
            'cache'     => [],
            'admins'    => [self::ADMIN],
            'my_groups' => [77],
        ];
        UserMetaRepository::$memoize = true;

        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $wpdb            = new \BccSecretPageListWpdb();
        $wpdb->other     = \Closure::fromCallable('bcc_spf_parents_sql');
        $GLOBALS['wpdb'] = $wpdb;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_spl'], $GLOBALS['__bcc_spf'], $GLOBALS['__bcc_wps']);
        $GLOBALS['wpdb'] = $this->priorWpdb;
    }

    public function testTheKindAndTheModuleAreTheOnesCoreAssigns(): void
    {
        self::assertSame(
            WatchPostVisibility::KIND,
            \BCC\Core\Feed\FeedItemNormalizer::MODULE_TO_KIND[WatchPostVisibility::MODULE_ID] ?? null
        );
    }

    // ── every feed ────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function surfaces(): iterable
    {
        foreach (['home', 'following', 'my groups', 'tag', 'cold start', 'group', 'page', 'wall', 'hot'] as $surface) {
            yield $surface => [$surface];
        }
    }

    #[DataProvider('surfaces')]
    public function testOthersGetEveryPostButTheHiddenWatchPost(string $surface): void
    {
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn($surface, self::READER));
    }

    #[DataProvider('surfaces')]
    public function testTheMemberAndAnAdminStillSeeIt(string $surface): void
    {
        self::assertSame(self::ALL, $this->idsOn($surface, self::HIDES), 'the member');
        self::assertSame(self::ALL, $this->idsOn($surface, self::ADMIN), 'an admin');
    }

    public function testASignedOutReaderDoesNotGetItEither(): void
    {
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn('hot', 0));
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn('tag', 0));
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn('page', 0));
    }

    /** Both directions, and on /feed/hot from the page that is already stored. */
    #[DataProvider('surfaces')]
    public function testTheNextRequestFollowsAChangeOfTheSwitch(string $surface): void
    {
        $this->setSwitch(self::HIDES, '0');
        self::assertSame(self::ALL, $this->idsOn($surface, self::READER));
        $stored = json_encode($GLOBALS['__bcc_spf']['cache']);

        $this->setSwitch(self::HIDES, '1');
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn($surface, self::READER));

        $this->setSwitch(self::HIDES, '0');
        self::assertSame(self::ALL, $this->idsOn($surface, self::READER));
        self::assertSame($stored, json_encode($GLOBALS['__bcc_spf']['cache']), 'no reader rewrites the shared page');
    }

    /** The shared /feed/hot page is stored WITH the post; the switch is applied to what it hands out. */
    public function testTheHotFeedAppliesTheSwitchToItsStoredPage(): void
    {
        $this->setSwitch(self::HIDES, '0');
        self::assertSame(self::ALL, $this->idsOn('hot', 0));
        self::assertStringContainsString('"feed_2"', (string) json_encode($GLOBALS['__bcc_spf']['cache']), 'the stored page holds it');
        $reads = $GLOBALS['__bcc_spf']['reads'];

        $this->setSwitch(self::HIDES, '1');
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn('hot', 0), 'signed out');
        self::assertSame(['feed_1', 'feed_3', 'feed_4'], $this->idsOn('hot', self::READER), 'signed in');
        self::assertSame($reads, $GLOBALS['__bcc_spf']['reads'], 'both were answered from the stored page');
    }

    #[DataProvider('surfaces')]
    public function testAFailedReadHidesTheWatchPostsAndNothingElse(string $surface): void
    {
        UserMetaRepository::$unreadableKeys['bcc_privacy_watching_hidden'] = true;

        self::assertSame(['feed_1', 'feed_4'], $this->idsOn($surface, self::READER));
        self::assertSame(self::ALL, $this->idsOn($surface, self::ADMIN), 'an admin needs no switch');
    }

    public function testAPageOfOnlyHiddenPostsIsReadPast(): void
    {
        $GLOBALS['__bcc_spf']['pages'] = [
            ''   => \bcc_spf_page([self::watchPost(2, self::HIDES)], 'c2'),
            'c2' => \bcc_spf_page([self::post(9)], 'c3'),
        ];

        self::assertSame(['feed_9'], $this->idsOn('home', self::READER));
    }

    public function testAWatchPostWithoutAReadableAuthorIsWithheld(): void
    {
        $post           = self::watchPost(8, self::SHOWS);
        $post['author'] = ['kind' => 'user'];
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([self::post(1), $post])];

        self::assertSame(['feed_1'], $this->idsOn('home', self::READER));
        self::assertSame(['feed_1'], $this->idsOn('hot', 0));
    }

    /** The object cache may hand an id back as a string. */
    public function testAnAuthorIdThatCameBackAsAStringIsTheSameMember(): void
    {
        $post = self::watchPost(2, self::HIDES);
        $post['author']['id'] = (string) self::HIDES;
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([$post, self::post(1)])];

        self::assertSame(['feed_1'], $this->idsOn('home', self::READER));
        self::assertSame(['feed_2', 'feed_1'], $this->idsOn('home', self::HIDES));
    }

    // ── what it costs ─────────────────────────────────────

    public function testOneReadForThePageHoweverManyAuthors(): void
    {
        $posts = [];
        foreach (range(100, 119) as $author) {
            $posts[] = self::watchPost($author, $author);
        }
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page($posts)];

        self::assertCount(20, $this->idsOn('home', self::READER));
        self::assertCount(1, UserMetaRepository::$reads);
    }

    public function testAFailedReadIsNotRepeatedPerAuthor(): void
    {
        UserMetaRepository::$unreadableKeys['bcc_privacy_watching_hidden'] = true;
        $posts = [self::post(1)];
        foreach (range(100, 119) as $author) {
            $posts[] = self::watchPost($author, $author);
        }
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page($posts)];

        self::assertSame(['feed_1'], $this->idsOn('home', self::READER));
        self::assertCount(2, UserMetaRepository::$reads);
    }

    public function testAPageWithoutWatchPostsAsksNothing(): void
    {
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([self::post(1), self::post(4, self::HIDES)])];

        self::assertSame(['feed_1', 'feed_4'], $this->idsOn('home', self::READER));
        self::assertSame([], UserMetaRepository::$reads);
    }

    // ── the single post ───────────────────────────────────

    public function testItsOwnPageIsTheMissingPostsAnswerExceptForTheMemberAndAdmins(): void
    {
        $GLOBALS['__bcc_spf']['by_id'] = [2 => self::watchPost(2, self::HIDES), 3 => self::watchPost(3, self::SHOWS)];
        $service = $this->service();

        foreach ([self::READER, 0] as $viewer) {
            self::assertSame($service->getActivityById(999, $viewer), $service->getActivityById(2, $viewer));
            self::assertFalse($service->canView(2, $viewer));
            self::assertSame('feed_3', $service->getActivityById(3, $viewer)['id'] ?? null, 'a member who does not hide');
        }
        foreach ([self::HIDES, self::ADMIN] as $viewer) {
            self::assertSame('feed_2', $service->getActivityById(2, $viewer)['id'] ?? null);
            self::assertTrue($service->canView(2, $viewer));
        }
    }

    public function testCanViewUsesTheAskedAboutMembersExemption(): void
    {
        $GLOBALS['__bcc_spf']['by_id'][2] = self::watchPost(2, self::HIDES);
        $GLOBALS['__bcc_spf']['current']  = self::ADMIN;
        $GLOBALS['__bcc_spf']['is_admin'] = true;

        self::assertFalse($this->service()->canView(2, self::READER), 'the request being an admin lends nothing');
        self::assertTrue($this->service()->canView(2, self::ADMIN));
    }

    // ── a repost of one ───────────────────────────────────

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

        self::assertSame(['feed_21', 'feed_23'], array_column($items, 'id'));
        self::assertNull($items[0]['repost_of']);
        self::assertTrue($items[0]['repost_of_unavailable']);
        self::assertSame('my words', $items[0]['body']['text']);
        self::assertSame('feed_11', $items[1]['repost_of']['id'], 'a repost of a shown watch post is untouched');
    }

    #[DataProvider('repostSurfaces')]
    public function testARepostFollowsTheNextChangeToo(string $surface): void
    {
        $this->setSwitch(self::HIDES, '0');
        $this->pageOfReposts();
        self::assertSame('feed_10', $this->payload($surface, self::READER)['items'][0]['repost_of']['id'] ?? null);

        $this->setSwitch(self::HIDES, '1');
        self::assertSame(['feed_21', 'feed_23'], $this->idsOn($surface, self::READER));
    }

    // ── a raw row ─────────────────────────────────────────

    public function testARawRowGetsTheSameAnswer(): void
    {
        $row = static fn (string $module, int $author): object => (object) ['act_module_id' => $module, 'act_user_id' => (string) $author];

        self::assertTrue(WatchPostVisibility::hiddenFromRow($row('200', self::HIDES), self::READER));
        self::assertTrue(WatchPostVisibility::hiddenFromRow($row('200', self::HIDES), 0));
        self::assertFalse(WatchPostVisibility::hiddenFromRow($row('200', self::HIDES), self::HIDES));
        self::assertFalse(WatchPostVisibility::hiddenFromRow($row('200', self::HIDES), self::ADMIN));
        self::assertFalse(WatchPostVisibility::hiddenFromRow($row('200', self::SHOWS), self::READER));
        self::assertFalse(WatchPostVisibility::hiddenFromRow($row('1', self::HIDES), self::READER), 'any other kind of post');
    }

    // ── helpers ───────────────────────────────────────────

    /** The stored switch, as the next request reads it. */
    private function setSwitch(int $userId, string $value): void
    {
        $GLOBALS['__bcc_wps'][$userId]['bcc_privacy_watching_hidden'] = $value;
        UserMetaRepository::forget($userId);
    }

    /** 20 = plain repost of 10, 21 = quote of 10 (a hidden watch post), 23 = repost of 11 (a shown one). */
    private function pageOfReposts(): void
    {
        $GLOBALS['__bcc_spf']['pages'] = ['' => \bcc_spf_page([
            self::post(20),
            self::post(21, self::POSTER, 'my words'),
            self::post(23),
        ])];
        $GLOBALS['__bcc_spf']['by_id'] = [10 => self::watchPost(10, self::HIDES), 11 => self::watchPost(11, self::SHOWS)];
    }

    /** @return list<string> */
    private function idsOn(string $surface, int $viewerId): array
    {
        return array_column($this->payload($surface, $viewerId)['items'], 'id');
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
            'cold start' => $service->getHotFeedForViewer($viewerId, 4),
            'group'      => $service->getGroupFeed($viewerId, 77),
            'page'       => $service->getActivityForPage(900, $viewerId),
            'wall'       => $service->getActivityForAuthor(self::HIDES, $viewerId),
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
    private static function post(int $actId, int $author = self::POSTER, string $text = '', string $kind = 'status'): array
    {
        return [
            'body'        => ['text' => $text],
            'permissions' => ['can_repost' => ['allowed' => true], 'can_quote' => ['allowed' => true]],
        ] + \bcc_spf_item($actId, $kind, 100 + $actId, $author);
    }

    /** @return array<string, mixed> */
    private static function watchPost(int $actId, int $author): array
    {
        return self::post($actId, $author, '', WatchPostVisibility::KIND);
    }
}
