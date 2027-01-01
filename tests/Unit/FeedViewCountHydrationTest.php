<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Support\PostReachDisclosure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * `view_count` on a feed item: present only when it may be shown.
 *
 * ## ⭐ WHAT THIS SUITE IS REALLY GUARDING
 *
 * Four different situations must produce ONE answer — the key absent — and
 * each of them is a separate branch that could regress on its own:
 *
 *   1. the post is below {@see PostReachDisclosure::MIN_PUBLIC_VIEWS};
 *   2. the reach read did not run (the repository answers `null`);
 *   3. the viewer may not see engagement signal on that post (a non-member
 *      of the group it was posted in);
 *   4. the post is not an authored kind.
 *
 * ⚠⚠ `assertArrayNotHasKey`, never `assertSame(0, …)`. An absent key and a
 * zero are DIFFERENT WIRE ANSWERS, and only the first makes a client render
 * nothing — "0 views" on a post someone is reading is visibly false. The
 * sibling comment-count gate deliberately does the opposite (it zeroes), so
 * a reader of both needs this difference pinned rather than described.
 *
 * ## The controls
 *
 * Every withholding case is paired with a case that PUBLISHES, in the same
 * call where the gate allows it, because a stage that emitted nothing at all
 * would satisfy all four otherwise. The boundary itself is exercised from
 * both sides, at nine and at ten.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedViewCountHydrationTest extends TestCase
{
    private const ACT_A = 9001;
    private const ACT_B = 9002;
    private const EXT_A = 7001;
    private const EXT_B = 7002;
    private const VIEWER = 42;
    private const GROUP = 500;

    protected function setUp(): void
    {
        parent::setUp();
        // The group gate's doubles come from the comment-count suite's stub
        // file, because the gate is the same one. Only the reach repository
        // is this suite's own.
        require_once __DIR__ . '/../Stubs/feed-comment-gating-stubs.php';
        require_once __DIR__ . '/../Stubs/feed-view-count-stubs.php';

        $GLOBALS['__bcc_gate_fixture'] = ['status_map' => [], 'counts' => [], 'calls' => []];
        $GLOBALS['__bcc_views']        = ['enabled' => true, 'views' => [], 'calls' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_gate_fixture'], $GLOBALS['__bcc_views']);
        parent::tearDown();
    }

    // ──────────────────────────────────────────────────────────────────
    // The switch
    // ──────────────────────────────────────────────────────────────────

    /**
     * Switched off, and off is what a site without the option is: the items
     * come back exactly as they went in, and no count is asked for.
     *
     * @param array<string, mixed> $switch
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[]])]
    #[\PHPUnit\Framework\Attributes\TestWith([['enabled' => false]])]
    #[\PHPUnit\Framework\Attributes\TestWith([['enabled' => '0']])]
    public function testSwitchedOffNoItemCarriesACountAndNoneIsAskedFor(array $switch): void
    {
        $items = [$this->post(self::ACT_A, self::EXT_A), $this->post(self::ACT_B, self::EXT_B)];
        $GLOBALS['__bcc_views'] = $switch + ['views' => [self::ACT_A => 40, self::ACT_B => 80], 'calls' => []];

        self::assertSame($items, $this->hydrate($items, self::VIEWER));
        self::assertSame([], $GLOBALS['__bcc_views']['calls']);

        $GLOBALS['__bcc_views']['enabled'] = '1';
        self::assertSame(40, $this->hydrate($items, self::VIEWER)[0]['view_count'], 'the control: switched on');
    }

    // ──────────────────────────────────────────────────────────────────
    // The floor
    // ──────────────────────────────────────────────────────────────────

    /** ⭐ At the floor the count is published, and as an int. */
    public function testAPostAtOrAboveTheFloorCarriesItsCount(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 12];

        $out = $this->hydrate([$this->post(self::ACT_A, self::EXT_A)], self::VIEWER);

        self::assertArrayHasKey('view_count', $out[0]);
        self::assertSame(12, $out[0]['view_count']);
    }

    /**
     * ⭐ THE CONTROL, and the boundary from the other side: one short of the
     * floor publishes NOTHING — not a zero, not a null, no key. A stage that
     * always emitted the figure fails here while passing the test above.
     */
    public function testOneViewShortOfTheFloorPublishesNoKey(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => PostReachDisclosure::MIN_PUBLIC_VIEWS - 1];

        $out = $this->hydrate([$this->post(self::ACT_A, self::EXT_A)], self::VIEWER);

        self::assertArrayNotHasKey(
            'view_count',
            $out[0],
            'below the floor the figure is withheld, and a 0 would be a published lie'
        );
    }

    /**
     * ⚠ THE SAME CASE BY LITERAL, because the test above is written against
     * the constant and therefore cannot see the floor MOVE. Dropping
     * `MIN_PUBLIC_VIEWS` to 1 leaves it green (it then asks about 0 views),
     * and a surviving mutant is a missing scenario: nine views must be
     * withheld THROUGH THE STAGE, not only by the pure class.
     */
    public function testNineViewsAreWithheldThroughTheStage(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 9];

        $out = $this->hydrate([$this->post(self::ACT_A, self::EXT_A)], self::VIEWER);

        self::assertArrayNotHasKey('view_count', $out[0]);
    }

    /** Exactly at the floor, by the constant rather than by the literal. */
    public function testTheFloorItselfIsInclusive(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => PostReachDisclosure::MIN_PUBLIC_VIEWS];

        $out = $this->hydrate([$this->post(self::ACT_A, self::EXT_A)], self::VIEWER);

        self::assertSame(PostReachDisclosure::MIN_PUBLIC_VIEWS, $out[0]['view_count']);
    }

    // ──────────────────────────────────────────────────────────────────
    // The read that did not run
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⚠⚠ A FAILED READ PUBLISHES NO COUNTS AT ALL, including on a post with
     * hundreds of views. The repository answers `null` rather than an empty
     * map precisely so this branch can exist; reading `null` as "no views"
     * would put every post on the page at zero, which is the one thing worse
     * than showing nothing.
     */
    public function testAFailedReadPublishesNoCountAnywhere(): void
    {
        $GLOBALS['__bcc_views']['views'] = null;

        $out = $this->hydrate(
            [$this->post(self::ACT_A, self::EXT_A), $this->post(self::ACT_B, self::EXT_B)],
            self::VIEWER
        );

        self::assertArrayNotHasKey('view_count', $out[0]);
        self::assertArrayNotHasKey('view_count', $out[1]);
        self::assertCount(2, $out, 'and no item is dropped over it');
    }

    // ──────────────────────────────────────────────────────────────────
    // The kinds
    // ──────────────────────────────────────────────────────────────────

    /**
     * A system event carries no count even with plenty of views: a
     * `watch_batch` reading "500 views" is a metric about a system event
     * rather than about something a person wrote. The authored allowlist is
     * reused, not restated.
     */
    public function testANonAuthoredKindCarriesNoCount(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 500];

        $item = $this->post(self::ACT_A, self::EXT_A);
        $item['post_kind'] = 'watch_batch';

        $out = $this->hydrate([$item], self::VIEWER);

        self::assertArrayNotHasKey('view_count', $out[0]);
        self::assertSame([], $GLOBALS['__bcc_views']['calls'], 'and it is not even asked about');
    }

    // ──────────────────────────────────────────────────────────────────
    // ⚠ The group leak
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⚠⚠ A NON-MEMBER READS NO VIEW COUNT OFF A GROUP POST, while an
     * ordinary post in the SAME call keeps its own. Both halves in one test
     * on purpose: a stage that withheld everything, or that gated nothing,
     * each pass half of this and fail the other.
     *
     * The gate is `unreadableGroupExternalIds()` — the comment-count gate,
     * reused — so the two cannot come to disagree about who may see
     * engagement signal on a gated post.
     */
    public function testANonMemberSeesNoCountOnAGroupPostButDoesOnAnOrdinaryOne(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 40, self::ACT_B => 80];

        $gated = $this->post(self::ACT_A, self::EXT_A);
        $gated['group'] = ['id' => self::GROUP];
        // No membership row for this viewer in that group.

        $out = $this->hydrate([$gated, $this->post(self::ACT_B, self::EXT_B)], self::VIEWER);

        self::assertArrayNotHasKey('view_count', $out[0], 'the gated post leaks no signal');
        self::assertSame(80, $out[1]['view_count'], 'and the ungated one is unaffected');
    }

    /** The member half, so the gate is not simply "drop every group post". */
    public function testAMemberSeesTheCountOnTheSameGroupPost(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 40];
        // ⚠ The status is a WORD, from CommentService::READ_ALLOWED_STATUSES
        // — the real list, which this stage reads through the shared gate. A
        // first version of this test used PeepSo's numeric code `'2'`, which
        // is not in that list, so the member looked gated and the test
        // failed for the wrong reason.
        $GLOBALS['__bcc_gate_fixture']['status_map'][self::VIEWER . ':' . self::GROUP] = 'member';

        $item = $this->post(self::ACT_A, self::EXT_A);
        $item['group'] = ['id' => self::GROUP];

        $out = $this->hydrate([$item], self::VIEWER);

        self::assertSame(40, $out[0]['view_count']);
    }

    /**
     * ⭐⭐ THE FAIL-CLOSED CASE THE GATE'S FIX EXISTS FOR. A post IS in a
     * group — `peepso_group_id` says so — but its group context did not
     * resolve, so `hydrateGroupContexts()` attached NO `group` block. A gate
     * keyed on that block's presence reads the row as "not in a group" and
     * publishes its count to a non-member. Keyed on the recorded meta, the
     * membership check runs and its unknown answer withholds the figure.
     *
     * ⚠ The item deliberately carries no `group` key at all.
     */
    public function testAGroupPostWithNoResolvedContextIsStillGated(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 40];

        $out = $this->hydrate(
            [$this->post(self::ACT_A, self::EXT_A)],
            self::VIEWER,
            [0 => self::GROUP]
        );

        self::assertArrayNotHasKey('view_count', $out[0], 'an unresolvable group must not leak the count');
    }

    /**
     * ⭐ THE CONTROL for the case above: the same post, for a viewer who IS
     * a member, publishes its count. Without this, a gate that withheld
     * everything once the map was non-empty would pass the test above.
     */
    public function testAMemberStillSeesTheCountWhenTheContextDidNotResolve(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 40];
        $GLOBALS['__bcc_gate_fixture']['status_map'][self::VIEWER . ':' . self::GROUP] = 'member';

        $out = $this->hydrate(
            [$this->post(self::ACT_A, self::EXT_A)],
            self::VIEWER,
            [0 => self::GROUP]
        );

        self::assertSame(40, $out[0]['view_count']);
    }

    // ──────────────────────────────────────────────────────────────────
    // N+1
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⚠ ONE batched read for the page, carrying every eligible act_id — not
     * one read per item. The directory of counts is the whole reason the
     * repository gained a batched method.
     */
    public function testOneBatchedReadForTheWholePage(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_A => 40, self::ACT_B => 80];

        $this->hydrate(
            [$this->post(self::ACT_A, self::EXT_A), $this->post(self::ACT_B, self::EXT_B)],
            self::VIEWER
        );

        self::assertCount(1, $GLOBALS['__bcc_views']['calls'], 'one read, not one per item');
        self::assertEqualsCanonicalizing(
            [self::ACT_A, self::ACT_B],
            $GLOBALS['__bcc_views']['calls'][0]
        );
    }

    /** And NO read at all when nothing on the page is eligible. */
    public function testNoReadWhenNothingIsEligible(): void
    {
        $item = $this->post(self::ACT_A, self::EXT_A);
        $item['post_kind'] = 'page_claim';

        $out = $this->hydrate([$item], self::VIEWER);

        self::assertSame([], $GLOBALS['__bcc_views']['calls']);
        self::assertArrayNotHasKey('view_count', $out[0]);
    }

    /**
     * The items stay a LIST, in order — the stage rebuilds the array rather
     * than writing by index, and a re-keyed feed would break every client
     * that reads `data[0]`.
     */
    public function testTheItemsStayAnOrderedList(): void
    {
        $GLOBALS['__bcc_views']['views'] = [self::ACT_B => 99];

        $out = $this->hydrate(
            [$this->post(self::ACT_A, self::EXT_A), $this->post(self::ACT_B, self::EXT_B)],
            self::VIEWER
        );

        self::assertSame([0, 1], array_keys($out));
        self::assertSame('feed_' . self::ACT_A, $out[0]['id']);
        self::assertArrayNotHasKey('view_count', $out[0], 'no rows for A means nothing to show');
        self::assertSame(99, $out[1]['view_count']);
    }

    // ── helpers ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function post(int $actId, int $externalId): array
    {
        return [
            'id'          => 'feed_' . $actId,
            'external_id' => $externalId,
            'post_kind'   => 'status',
        ];
    }

    /**
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrate(array $items, int $viewerId, array $groupIdsByItemIndex = []): array
    {
        $pipeline = (new ReflectionClass(FeedHydrationPipeline::class))->newInstanceWithoutConstructor();

        // What hydrateGroupContexts() records from `peepso_group_id` before
        // it looks a context up. Empty here means "no group stage ran",
        // which is the fallback path every other case exercises.
        if ($groupIdsByItemIndex !== []) {
            $prop = (new ReflectionClass(FeedHydrationPipeline::class))->getProperty('groupIdsByItemIndex');
            $prop->setValue($pipeline, $groupIdsByItemIndex);
        }

        $m = new ReflectionMethod(FeedHydrationPipeline::class, 'hydrateViewCounts');
        $m->setAccessible(true);

        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke($pipeline, $items, $viewerId);

        return $out;
    }
}
