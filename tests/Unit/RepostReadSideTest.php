<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\RepostEngagementSource;
use BCC\Trust\Core\Services\Feed\RepostReadSide;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-346 read side — the rules of {@see RepostReadSide}, over a fake source
 * and fake root loader, so each rule is pinned without a database:
 *
 *   - a PLAIN repost of a root the viewer cannot read is DROPPED;
 *   - a QUOTE of such a root is KEPT, neutral: `repost_of` null,
 *     `repost_of_unavailable` true, and NOTHING of the root (no author, no
 *     id, no count);
 *   - an unverifiable root (a failed gate read) is the same neutral answer;
 *     on the shared hot build (viewer 0) the failure is rethrown instead;
 *   - a repost's counts are its ROOT's counts;
 *   - an unreadable repost lookup adds nothing rather than guessing;
 *   - no repost on the page means no root read.
 */
#[CoversClass(RepostReadSide::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RepostReadSideTest extends TestCase
{
    private const VIEWER = 7;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', __DIR__);
        }
        require_once dirname(__DIR__) . '/Stubs/activity-read-failed-stub.php';
    }

    /** @return array<string, mixed> */
    private static function post(int $actId, string $text = 'hello', string $kind = 'status', int $authorId = 3): array
    {
        return [
            'id'        => 'feed_' . $actId,
            'post_kind' => $kind,
            'author'    => ['id' => $authorId, 'handle' => 'author' . $authorId],
            'body'      => ['text' => $text],
        ];
    }

    /**
     * @param array<int, array{root: int, plain: bool}>|null $links
     * @param array<int, int>|null $reposts
     * @param array<int, int>|null $quotes
     * @param array<int, true> $mine
     * @param array<int, bool>|null $allowed act id => may repost; an id not listed is refused; null = the read failed
     */
    private static function source(?array $links, ?array $reposts = [], ?array $quotes = [], array $mine = [], ?array $allowed = []): RepostEngagementSource
    {
        return new class ($links, $reposts, $quotes, $mine, $allowed) implements RepostEngagementSource {
            /** @var list<string> */
            public array $calls = [];

            /** @param array<int, array{root: int, plain: bool}>|null $links @param array<int,int>|null $reposts @param array<int,int>|null $quotes @param array<int,true> $mine */
            public function __construct(
                private readonly ?array $links,
                private readonly ?array $reposts,
                private readonly ?array $quotes,
                private readonly array $mine,
                private readonly ?array $allowed = []
            ) {
            }

            public function linksFor(array $actIds): ?array
            {
                $this->calls[] = 'links';

                return $this->links;
            }

            public function repostCountsFor(array $rootActIds): ?array
            {
                $this->calls[] = 'reposts:' . implode(',', $rootActIds);

                return $this->reposts === null ? null : array_replace(array_fill_keys($rootActIds, 0), $this->reposts);
            }

            public function quoteCountsFor(array $rootActIds): ?array
            {
                $this->calls[] = 'quotes:' . implode(',', $rootActIds);

                return $this->quotes === null ? null : array_replace(array_fill_keys($rootActIds, 0), $this->quotes);
            }

            public function viewerRepostedFor(array $rootActIds, int $viewerId): ?array
            {
                $this->calls[] = 'mine:' . implode(',', $rootActIds);

                return $this->mine;
            }

            public function repostableFor(array $actIds, int $viewerId): ?array
            {
                $this->calls[] = 'can:' . implode(',', $actIds);

                return $this->allowed === null ? null : array_replace(array_fill_keys($actIds, false), $this->allowed);
            }
        };
    }

    /**
     * @param array<int, array<string, mixed>|null|\Throwable> $roots root act id => item, null (unreadable) or a throwable
     * @param list<int> $loaded filled with every root id the loader was asked for
     */
    private static function side(RepostEngagementSource $source, array $roots, array &$loaded = []): RepostReadSide
    {
        return new RepostReadSide(
            static function (int $rootId, int $viewerId) use ($roots, &$loaded): ?array {
                $loaded[] = $rootId;
                $answer   = $roots[$rootId] ?? null;
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            },
            static fn(array $items, int $viewerId): array => $items,
            $source
        );
    }

    public function testAPageWithNoRepostReadsNoRoot(): void
    {
        $loaded = [];
        $out = self::side(self::source([], [10 => 2], [10 => 1]), [], $loaded)
            ->apply([self::post(10)], self::VIEWER);

        $this->assertSame([], $loaded);
        $this->assertCount(1, $out);
        $this->assertNull($out[0]['repost_of']);
        $this->assertFalse($out[0]['repost_of_unavailable']);
        $this->assertSame(2, $out[0]['repost_count']);
        $this->assertSame(1, $out[0]['quote_count']);
        $this->assertFalse($out[0]['viewer_has_reposted']);
    }

    public function testAnOrdinaryPostReportsWhetherTheViewerRepostedIt(): void
    {
        $out = self::side(self::source([], [10 => 1], [10 => 0], [10 => true]), [])
            ->apply([self::post(10)], self::VIEWER);

        $this->assertTrue($out[0]['viewer_has_reposted']);
    }

    public function testAReadableRootIsNestedAndTheItemCarriesTheRootsCounts(): void
    {
        $root = self::post(10, 'the original');
        $src  = self::source([20 => ['root' => 10, 'plain' => true]], [10 => 4], [10 => 2], [10 => true]);
        $out  = self::side($src, [10 => $root])->apply([self::post(20, '')], self::VIEWER);

        $this->assertCount(1, $out);
        $this->assertSame('feed_10', $out[0]['repost_of']['id']);
        $this->assertSame('the original', $out[0]['repost_of']['body']['text']);
        $this->assertFalse($out[0]['repost_of_unavailable']);
        // The counts are the ROOT's, on the item and on the nested root.
        $this->assertSame(4, $out[0]['repost_count']);
        $this->assertSame(2, $out[0]['quote_count']);
        $this->assertTrue($out[0]['viewer_has_reposted']);
        $this->assertSame(4, $out[0]['repost_of']['repost_count']);
        $this->assertNull($out[0]['repost_of']['repost_of']);
    }

    public function testAPlainRepostOfAnUnreadableRootIsDroppedWhole(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => true]]);
        $out = self::side($src, [10 => null])->apply([self::post(30), self::post(20, ''), self::post(31)], self::VIEWER);

        $this->assertSame(['feed_30', 'feed_31'], array_column($out, 'id'));
    }

    public function testAQuoteOfAnUnreadableRootKeepsTheQuoteAndNothingOfTheRoot(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => false]], [10 => 9], [10 => 9], [10 => true]);
        $out = self::side($src, [10 => null])->apply([self::post(20, 'my words')], self::VIEWER);

        $this->assertCount(1, $out);
        $this->assertSame('my words', $out[0]['body']['text']);
        $this->assertNull($out[0]['repost_of']);
        $this->assertTrue($out[0]['repost_of_unavailable']);
        // None of the root's numbers, and no way to find it.
        $this->assertNull($out[0]['repost_count']);
        $this->assertNull($out[0]['quote_count']);
        $this->assertFalse($out[0]['viewer_has_reposted']);
        $this->assertStringNotContainsString('feed_10', (string) json_encode($out[0]));
    }

    public function testTheCountsOfAnUnreadableRootAreNeverAsked(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => false]]);
        self::side($src, [10 => null])->apply([self::post(20, 'my words')], self::VIEWER);

        // No ids to count: not even the counting statements run.
        $this->assertSame(['links'], $src->calls);
    }

    public function testAFailedGateReadForASignedInViewerIsTheNeutralAnswer(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => false], 21 => ['root' => 11, 'plain' => true]]);
        $out = self::side($src, [
            10 => new \BCC\Core\Contracts\ActivityReadFailedException('gate read'),
            11 => new \BCC\Core\Contracts\ActivityReadFailedException('gate read'),
        ])->apply([self::post(20, 'q'), self::post(21, '')], self::VIEWER);

        $this->assertSame(['feed_20'], array_column($out, 'id'));
        $this->assertTrue($out[0]['repost_of_unavailable']);
    }

    public function testAFailedGateReadOnTheSharedHotBuildIsRethrownNotCached(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => true]]);

        $this->expectException(\BCC\Core\Contracts\ActivityReadFailedException::class);
        self::side($src, [10 => new \BCC\Core\Contracts\ActivityReadFailedException('gate read')])
            ->apply([self::post(20, '')], 0);
    }

    public function testAnAnonymousViewerNeverAsksForItsOwnReposts(): void
    {
        $src = self::source([], [10 => 0], [10 => 0]);
        $out = self::side($src, [])->apply([self::post(10)], 0);

        $this->assertFalse($out[0]['viewer_has_reposted']);
        $this->assertNotContains('mine:10', $src->calls);
    }

    public function testAnUnreadableLookupOnTheSharedHotBuildIsRethrownNotCached(): void
    {
        $this->expectException(\BCC\Core\Contracts\ActivityReadFailedException::class);
        self::side(self::source(null), [])->apply([self::post(20, '')], 0);
    }

    public function testAnUnreadableLookupAddsNothing(): void
    {
        $items = [self::post(20, '')];
        $out   = self::side(self::source(null), [])->apply($items, self::VIEWER);

        $this->assertSame($items, $out);
    }

    public function testACountThatCouldNotBeReadIsNullNotZero(): void
    {
        $out = self::side(self::source([], null, null), [])->apply([self::post(10)], self::VIEWER);

        $this->assertNull($out[0]['repost_count']);
        $this->assertNull($out[0]['quote_count']);
    }

    public function testAnAnnouncementAndANonAuthoredKindAreLeftAlone(): void
    {
        $items = [self::post(10, 'x', 'announcement'), self::post(11, '', 'watch_batch')];
        $src   = self::source([]);
        $out   = self::side($src, [])->apply($items, self::VIEWER);

        $this->assertSame($items, $out);
        $this->assertSame([], $src->calls);
    }

    public function testTwoRepostsOfOneRootReadItOnce(): void
    {
        $loaded = [];
        $src    = self::source([20 => ['root' => 10, 'plain' => true], 21 => ['root' => 10, 'plain' => false]]);
        $out    = self::side($src, [10 => self::post(10)], $loaded)->apply([self::post(20, ''), self::post(21, 'q')], self::VIEWER);

        $this->assertSame([10], $loaded);
        $this->assertCount(2, $out);
    }

    // ── permissions.can_repost / can_quote (the read-side affordance) ──

    /** @return array{allowed: bool, unlock_hint: string|null} */
    private static function entry(bool $allowed, ?string $hint = null): array
    {
        return ['allowed' => $allowed, 'unlock_hint' => $hint];
    }

    /** @param array<string, mixed> $item */
    private static function withReport(array $item): array
    {
        $item['permissions'] = ['can_report' => self::entry(true)];

        return $item;
    }

    public function testASignedInViewerGetsTheAnswerForAnOrdinaryPost(): void
    {
        $src = self::source([], [10 => 0, 11 => 0], [10 => 0, 11 => 0], [], [10 => true, 11 => false]);
        $out = self::side($src, [])->apply([self::post(10), self::post(11)], self::VIEWER);

        $this->assertSame(self::entry(true), $out[0]['permissions']['can_repost']);
        $this->assertSame(self::entry(true), $out[0]['permissions']['can_quote']);
        $this->assertSame(self::entry(false), $out[1]['permissions']['can_repost']);
        $this->assertSame(self::entry(false), $out[1]['permissions']['can_quote']);
        $this->assertContains('can:10,11', $src->calls, 'one batched read for the page');
    }

    public function testTheEntriesAreTheTwoKeyShapeWithNoReasonCode(): void
    {
        $out = self::side(self::source([], [], [], [], [10 => true]), [])->apply([self::post(10)], self::VIEWER);

        foreach (['can_repost', 'can_quote'] as $key) {
            $this->assertSame(['allowed', 'unlock_hint'], array_keys($out[0]['permissions'][$key]));
        }
    }

    public function testTheOtherPermissionsOfTheItemAreKept(): void
    {
        $out = self::side(self::source([], [], [], [], [10 => true]), [])
            ->apply([self::withReport(self::post(10))], self::VIEWER);

        $this->assertSame(self::entry(true), $out[0]['permissions']['can_report']);
        $this->assertSame(self::entry(true), $out[0]['permissions']['can_repost']);
    }

    public function testAnAnonymousViewerIsToldToSignInAndNothingIsRead(): void
    {
        $src = self::source([], [], [], [], [10 => true]);
        $out = self::side($src, [])->apply([self::post(10)], 0);

        $this->assertSame(self::entry(false, 'Sign in to repost.'), $out[0]['permissions']['can_repost']);
        $this->assertSame(self::entry(false, 'Sign in to quote.'), $out[0]['permissions']['can_quote']);
        $this->assertSame([], array_filter($src->calls, static fn(string $c): bool => str_starts_with($c, 'can:')));
    }

    public function testAReadFailureIsRefusedNeverAllowed(): void
    {
        $out = self::side(self::source([], [], [], [], null), [])->apply([self::post(10)], self::VIEWER);

        $this->assertSame(self::entry(false), $out[0]['permissions']['can_repost']);
        $this->assertSame(self::entry(false), $out[0]['permissions']['can_quote']);
    }

    public function testARepostActsOnItsRootAndTheNestedRootCarriesTheSameAnswer(): void
    {
        // The card is act 20 (a repost of 10). Its buttons act on the ROOT,
        // so the answer asked for, and shown on both, is the root's.
        $src = self::source([20 => ['root' => 10, 'plain' => true]], [10 => 4], [10 => 2], [], [10 => true, 20 => false]);
        $out = self::side($src, [10 => self::withReport(self::post(10))])->apply([self::post(20, '')], self::VIEWER);

        $this->assertSame(self::entry(true), $out[0]['permissions']['can_repost']);
        $this->assertSame(self::entry(true), $out[0]['repost_of']['permissions']['can_repost']);
        $this->assertSame(self::entry(true), $out[0]['repost_of']['permissions']['can_quote']);
        $this->assertSame(self::entry(true), $out[0]['repost_of']['permissions']['can_report'], 'the root keeps its own permissions');
        $this->assertContains('can:10', $src->calls, 'the root is asked for, not the repost');
    }

    public function testAQuoteOfAnUnreadableRootOffersNeitherButton(): void
    {
        $src = self::source([20 => ['root' => 10, 'plain' => false]], [], [], [], [10 => true, 20 => true]);
        $out = self::side($src, [10 => null])->apply([self::post(20, 'my words')], self::VIEWER);

        $this->assertSame(self::entry(false), $out[0]['permissions']['can_repost']);
        $this->assertSame(self::entry(false), $out[0]['permissions']['can_quote']);
        $this->assertSame([], array_filter($src->calls, static fn(string $c): bool => str_starts_with($c, 'can:')), 'nothing asked for an unreadable root');
    }

    public function testAnAnnouncementAndANonAuthoredKindGetNeitherKey(): void
    {
        $out = self::side(self::source([]), [])->apply([self::post(10, 'x', 'announcement'), self::post(11, '', 'watch_batch')], self::VIEWER);

        $this->assertArrayNotHasKey('permissions', $out[0]);
        $this->assertArrayNotHasKey('permissions', $out[1]);
    }
}
