<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedRankingService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../Stubs/hot-feed-cache-stubs.php';

/**
 * The authored landing-peek page is a FIRST-CLASS cache entry, not a filter
 * applied to someone else's.
 *
 * Two failures are possible once `/feed/hot` answers two different payloads
 * at the same page size, and both are invisible in ordinary use:
 *
 *   1. ⚠⚠ ONE KEY FOR TWO PAYLOADS. If the variant were not in the key, the
 *      first build would win and be served to the other caller — the
 *      signed-in hot feed would lose its automatic items, or the landing
 *      page would show them, depending only on which request happened to
 *      miss the cache first. Non-deterministic, and never reproducible in a
 *      test that builds only one of them.
 *   2. ⚠⚠ A SWEEP THAT MISSES A VARIANT. `forgetDeletedPost()` and
 *      `forgetHotFeed()` exist so a deleted post, a deleted account, a
 *      changed handle or a hidden real name cannot sit on a shared public
 *      page for HOT_CACHE_TTL. Both used to walk `limit` 1..MAX and build
 *      one key each. A second variant doubles the key space, and the half
 *      they did not walk is the LANDING PAGE — the single most-read
 *      anonymous surface, and the one where a lingering deleted post or an
 *      old display name does the most damage.
 *
 * Related: HotFeedCacheIsolationTest (the per-viewer filter must not reach
 * the shared cache), HotFeedDeletedPostTest and
 * HotFeedIdentityInvalidationTest (what each sweep is for).
 *
 * ⭐ Everything here runs against the REAL key builder and the REAL sweeps,
 * through an instance with no constructor: both sweeps touch only
 * `wp_cache_*`, and the key builder is static. Nothing needs the service's
 * five injected collaborators, so there are no partial doubles to drift.
 */
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HotFeedAuthoredVariantTest extends TestCase
{
    private const LIMIT = 3;

    protected function setUp(): void
    {
        parent::setUp();
        \BccHotFeedCacheStore::reset();
    }

    // ── 1. the key space ────────────────────────────────────────────────

    public function testTheAuthoredVariantHasADifferentKeyFromTheDefault(): void
    {
        self::assertNotSame(
            self::key(self::LIMIT, false),
            self::key(self::LIMIT, true),
            'one key for two payloads: whichever built first would be served to both callers'
        );
    }

    /**
     * ⚠ And the variant must be the ONLY difference — a key that also
     * silently changed size or generation would pass the test above while
     * colliding with some other entry.
     */
    public function testTheVariantSuffixIsTheOnlyDifference(): void
    {
        $default  = self::key(self::LIMIT, false);
        $authored = self::key(self::LIMIT, true);

        self::assertStringContainsString('authored', $authored);
        self::assertStringNotContainsString('authored', $default);
        self::assertSame($default, str_replace(':authored', '', $authored));
    }

    public function testEachPageSizeKeepsItsOwnAuthoredEntry(): void
    {
        self::assertNotSame(self::key(3, true), self::key(20, true));
    }

    /**
     * The key is stable when nothing changes — a key that embedded a clock
     * would make every request a cache miss, and the sweep tests below would
     * all pass while proving nothing.
     */
    public function testTheKeyIsStableWhenNothingChanges(): void
    {
        self::assertSame(self::key(self::LIMIT, true), self::key(self::LIMIT, true));
        self::assertSame(self::key(self::LIMIT, false), self::key(self::LIMIT, false));
    }

    /**
     * ⚠ Flagging an account must drop these cached pages too — the flagged
     * account's posts are already IN them, and the warm cron would keep
     * writing them back.
     *
     * That is wired as one more row on the identity-sweep hook list, so it
     * is pinned by HotFeedIdentityInvalidationTest's `identityEvents()`
     * provider alongside the five events it already covers, rather than
     * re-tested here with a second set of hook doubles. What this file owns
     * is that the sweep reaches the AUTHORED variant, which the two tests
     * above prove.
     */

    // ── 2. the sweeps reach both variants ───────────────────────────────

    public function testForgetHotFeedClearsTheAuthoredPageToo(): void
    {
        $this->seedBothVariants();

        self::service()->forgetHotFeed();

        self::assertCacheMissing(self::key(self::LIMIT, false), 'default page');
        self::assertCacheMissing(self::key(self::LIMIT, true), 'authored page');
    }

    /**
     * ⚠ Over the WHOLE cacheable size range, not only the one size this test
     * seeds — a sweep that walked the variants but stopped short on size
     * would leave entries behind just the same.
     */
    public function testForgetHotFeedClearsEverySizeInBothVariants(): void
    {
        $max = (int) (new ReflectionClass(FeedRankingService::class))
            ->getConstant('HOT_CACHE_MAX_LIMIT');
        self::assertGreaterThan(1, $max);

        foreach ([1, 2, $max - 1, $max] as $limit) {
            foreach ([false, true] as $authoredOnly) {
                self::seed(self::key($limit, $authoredOnly), [self::item(1)]);
            }
        }

        self::service()->forgetHotFeed();

        foreach ([1, 2, $max - 1, $max] as $limit) {
            foreach ([false, true] as $authoredOnly) {
                self::assertCacheMissing(
                    self::key($limit, $authoredOnly),
                    'limit ' . $limit . ($authoredOnly ? ' authored' : ' default')
                );
            }
        }
    }

    public function testForgetDeletedPostRemovesThePostFromTheAuthoredPageToo(): void
    {
        $this->seedBothVariants();

        self::service()->forgetDeletedPost(99);

        foreach ([false, true] as $authoredOnly) {
            $label   = $authoredOnly ? 'authored page' : 'default page';
            $payload = self::cached(self::key(self::LIMIT, $authoredOnly));

            self::assertIsArray($payload, $label . ' should still be cached');
            self::assertSame(
                ['feed_1'],
                array_column($payload['items'], 'id'),
                $label . ' must no longer hold the deleted post'
            );
        }
    }

    /**
     * ⚠ Anti-vacuity: the sweep must not simply empty every page it finds.
     * A post that was NOT deleted stays, and a page that does not hold the
     * deleted post is left exactly as it was.
     */
    public function testAPageWithoutTheDeletedPostIsUntouched(): void
    {
        $key = self::key(self::LIMIT, true);
        self::seed($key, [self::item(1), self::item(2)]);
        \BccHotFeedCacheStore::$writes = [];

        self::service()->forgetDeletedPost(99);

        $payload = self::cached($key);
        self::assertIsArray($payload);
        self::assertSame(['feed_1', 'feed_2'], array_column($payload['items'], 'id'));
        self::assertSame(
            [],
            \BccHotFeedCacheStore::$writes,
            'a page that does not hold the deleted post must not be rewritten'
        );
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function seedBothVariants(): void
    {
        foreach ([false, true] as $authoredOnly) {
            self::seed(self::key(self::LIMIT, $authoredOnly), [self::item(1), self::item(99)]);
        }
        \BccHotFeedCacheStore::$writes = [];
    }

    /** @param list<array<string, mixed>> $items */
    private static function seed(string $key, array $items): void
    {
        wp_cache_set($key, [
            'items'      => $items,
            'pagination' => ['next_cursor' => null, 'has_more' => false],
        ], self::group());
    }

    /** @return array{items: list<array<string, mixed>>, pagination: array<string, mixed>}|null */
    private static function cached(string $key): ?array
    {
        $id = \BccHotFeedCacheStore::id($key, self::group());
        if (!array_key_exists($id, \BccHotFeedCacheStore::$store)) {
            return null;
        }

        /** @var array{items: list<array<string, mixed>>, pagination: array<string, mixed>} $payload */
        $payload = \BccHotFeedCacheStore::$store[$id];

        return $payload;
    }

    private static function assertCacheMissing(string $key, string $label): void
    {
        self::assertNull(self::cached($key), $label . ' should have been cleared');
    }

    private static function key(int $limit, bool $authoredOnly): string
    {
        $m = (new ReflectionClass(FeedRankingService::class))->getMethod('hotFeedCacheKey');
        $m->setAccessible(true);

        /** @var string $key */
        $key = $m->invoke(null, $limit, $authoredOnly);

        return $key;
    }

    private static function group(): string
    {
        /** @var string $group */
        $group = (new ReflectionClass(FeedRankingService::class))->getConstant('HOT_CACHE_GROUP');

        return $group;
    }

    /**
     * Both sweeps touch only `wp_cache_*`, so a constructorless instance
     * exercises the real methods. See the class docblock.
     */
    private static function service(): FeedRankingService
    {
        return (new ReflectionClass(FeedRankingService::class))->newInstanceWithoutConstructor();
    }

    /** @return array<string, mixed> */
    private static function item(int $n): array
    {
        return ['id' => 'feed_' . $n, 'author' => ['kind' => 'user', 'id' => $n]];
    }
}
