<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Support\PageClaimVisibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

require_once __DIR__ . '/../Stubs/feed-hydration-stubs.php';

/**
 * The LIST half of the claim-date rule, against the REAL
 * {@see FeedHydrationPipeline}.
 *
 * ⚠⚠ WHY THIS IS ITS OWN FILE. `PageClaimNotPublicTest` covers the
 * permalink, and to do that it loads `feed-f02-wiring-stubs.php`, which
 * declares a stub `FeedHydrationPipeline` **under the real class name**. In
 * that file `FeedHydrationPipeline::class` therefore resolves to the stub,
 * whose `hydrate()` passes every item through — so a "real pipeline" test
 * written there would assert the stub and pass no matter what the
 * production code did. I know because I wrote it there first and it
 * reported the item surviving.
 *
 * This file loads only the hydration stubs, so the class under test is the
 * real one.
 */
#[CoversClass(FeedHydrationPipeline::class)]
#[CoversClass(PageClaimVisibility::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageClaimHydrationDropTest extends TestCase
{
    private const CLAIMANT = 42;
    private const OTHER    = 8;
    private const ANON     = 0;

    /**
     * ⭐ The real `hydrate()`, with a page the viewer may not see.
     *
     * ⚠ It needs none of the pipeline's ten collaborators, and that is a
     * property of where the withhold sits rather than a trick: it runs
     * FIRST, so when every item is withheld each later stage receives an
     * empty list and returns it untouched.
     *
     * ⭐ Verified by removing the `withholdClaimPosts()` call from
     * `hydrate()`: both real-pipeline tests then ERROR with "Call to
     * undefined function …\\_prime_post_caches()" from inside
     * `hydrateBodies()`, because the item survives into the body stage.
     * So these two pass only while the withhold is there and runs first —
     * they are not asserting a pass-through.
     */
    public function testTheRealPipelineDropsAClaimPostForAnonymous(): void
    {
        self::assertSame([], $this->pipeline()->hydrate([self::claim()], self::ANON));
    }

    public function testTheRealPipelineDropsAClaimPostForAnotherMember(): void
    {
        self::assertSame([], $this->pipeline()->hydrate([self::claim()], self::OTHER));
    }

    /**
     * The filter itself: mixed kinds, re-indexed as a list. A gap in the
     * keys would serialise as a JSON object instead of an array.
     */
    public function testEverythingElseIsKeptAndTheResultIsReindexed(): void
    {
        $out = $this->withhold(self::mixedItems(), self::OTHER);

        self::assertSame(['a', 'c'], array_column($out, 'id'));
        self::assertSame([0, 1], array_keys($out));
    }

    /**
     * ⚠ Anti-vacuity: for the claimant nothing is dropped at all. Without
     * this, a filter that removed everything would pass the two tests above.
     */
    public function testNothingIsDroppedForTheClaimant(): void
    {
        $out = $this->withhold(self::mixedItems(), self::CLAIMANT);

        self::assertSame(['a', 'b', 'c'], array_column($out, 'id'));
    }

    public function testAnEmptyPageStaysEmpty(): void
    {
        self::assertSame([], $this->withhold([], self::ANON));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function withhold(array $items, int $viewerId): array
    {
        $m = new ReflectionMethod(FeedHydrationPipeline::class, 'withholdClaimPosts');
        $m->setAccessible(true);

        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke(null, $items, $viewerId);

        return $out;
    }

    private function pipeline(): FeedHydrationPipeline
    {
        /** @var FeedHydrationPipeline $p */
        $p = (new ReflectionClass(FeedHydrationPipeline::class))->newInstanceWithoutConstructor();

        return $p;
    }

    /** @return array<string, mixed> */
    private static function claim(): array
    {
        return [
            'id'          => 'b',
            'post_kind'   => 'page_claim',
            'external_id' => 777,
            'author'      => ['kind' => 'user', 'id' => self::CLAIMANT],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function mixedItems(): array
    {
        return [
            ['id' => 'a', 'post_kind' => 'status', 'author' => ['kind' => 'user', 'id' => self::CLAIMANT]],
            self::claim(),
            ['id' => 'c', 'post_kind' => 'review', 'author' => ['kind' => 'user', 'id' => self::CLAIMANT]],
        ];
    }
}
