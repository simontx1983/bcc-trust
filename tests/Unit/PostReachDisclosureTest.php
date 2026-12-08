<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\PostReachDisclosure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The disclosure floor for a post's public view count.
 *
 * The class is pure, so this suite is the whole rule by value — no feed, no
 * database, no WordPress. The stage that uses it is covered by
 * {@see FeedViewCountHydrationTest}.
 */
#[CoversClass(PostReachDisclosure::class)]
final class PostReachDisclosureTest extends TestCase
{
    /**
     * ⛔ THE OWNER'S NUMBER IS PINNED. "Only from 10+ views", 2026-12-03. A
     * change here is a product decision, and it has to move in contract §3
     * at the same time — so it should break a test rather than slide.
     */
    public function testTheFloorIsTen(): void
    {
        self::assertSame(10, PostReachDisclosure::MIN_PUBLIC_VIEWS);
    }

    /** @param int|null $views */
    #[DataProvider('cases')]
    public function testTheRuleByValue(string $label, ?int $views, ?int $expected): void
    {
        self::assertSame($expected, PostReachDisclosure::publicCount($views), $label);
    }

    /** @return list<array{0:string,1:?int,2:?int}> */
    public static function cases(): array
    {
        return [
            // The boundary, from both sides and exactly on it.
            ['one short of the floor', 9, null],
            ['exactly the floor',      10, 10],
            ['one past the floor',     11, 11],
            ['well past the floor',    4321, 4321],

            // ⚠ null IN, null OUT: an unreadable figure and a quiet post
            // leave the same trace, which is the whole design. A caller
            // cannot tell them apart, and neither can a reader.
            ['the read did not run', null, null],

            // ⚠ A zero is withheld like any other sub-floor number, NOT
            // published as "0 views".
            ['nobody has read it', 0, null],

            // ⚠ A negative value cannot be true, so it is withheld rather
            // than published or clamped up to 0. No writer in this codebase
            // can produce one; a hand-edited row could.
            ['a value that cannot be true', -5, null],
        ];
    }

    /**
     * ⭐ ANTI-VACUITY for the provider above: the method is not simply
     * "always null". One call that returns a number, asserted on its own, so
     * a broken implementation cannot pass the table by withholding
     * everything.
     */
    public function testItDoesPublishSomething(): void
    {
        self::assertSame(250, PostReachDisclosure::publicCount(250));
    }

    // ── The author's per-source floor (F-324, 2026-12-08) ────────────────

    /**
     * ⛔ THE OWNER'S NUMBER IS PINNED: each source figure reads "<5" until
     * it reaches 5. A change is a product decision and moves in the
     * contract's analytics section at the same time.
     */
    public function testTheOwnerSourceFloorIsFive(): void
    {
        self::assertSame(5, PostReachDisclosure::MIN_OWNER_SOURCE_FIGURE);
    }

    /**
     * Each figure is floored on its own: one row can show its views and
     * say "<5" for its profile visits.
     *
     * @param array{views: int, daily_unique_viewers: int, profile_visits: int} $figures
     * @param array{views: int|null, daily_unique_viewers: int|null, profile_visits: int|null, below_floor: list<string>} $expected
     */
    #[DataProvider('sourceRows')]
    public function testEachSourceFigureIsFlooredOnItsOwn(string $label, array $figures, array $expected): void
    {
        self::assertSame(['feed' => $expected], PostReachDisclosure::ownerBySource(['feed' => $figures]), $label);
    }

    /** @return list<array{0:string,1:array{views:int,daily_unique_viewers:int,profile_visits:int},2:array{views:int|null,daily_unique_viewers:int|null,profile_visits:int|null,below_floor:list<string>}}> */
    public static function sourceRows(): array
    {
        $all = ['views', 'daily_unique_viewers', 'profile_visits'];

        return [
            // The boundary, from both sides and exactly on it.
            ['one short of the floor', ['views' => 4, 'daily_unique_viewers' => 4, 'profile_visits' => 4],
                ['views' => null, 'daily_unique_viewers' => null, 'profile_visits' => null, 'below_floor' => $all]],
            ['exactly the floor', ['views' => 5, 'daily_unique_viewers' => 5, 'profile_visits' => 5],
                ['views' => 5, 'daily_unique_viewers' => 5, 'profile_visits' => 5, 'below_floor' => []]],
            ['well past the floor', ['views' => 312, 'daily_unique_viewers' => 184, 'profile_visits' => 9],
                ['views' => 312, 'daily_unique_viewers' => 184, 'profile_visits' => 9, 'below_floor' => []]],

            // ⭐ Each number on its own (Phillip, 2026-12-08), and
            // `below_floor` names exactly the floored ones, in field order.
            ['views shown, the rest floored', ['views' => 12, 'daily_unique_viewers' => 3, 'profile_visits' => 1],
                ['views' => 12, 'daily_unique_viewers' => null, 'profile_visits' => null, 'below_floor' => ['daily_unique_viewers', 'profile_visits']]],
            ['only the middle figure floored', ['views' => 40, 'daily_unique_viewers' => 4, 'profile_visits' => 6],
                ['views' => 40, 'daily_unique_viewers' => null, 'profile_visits' => 6, 'below_floor' => ['daily_unique_viewers']]],

            // ⚠ A zero reads "<5" like any small figure, never "0".
            ['nothing at all', ['views' => 0, 'daily_unique_viewers' => 0, 'profile_visits' => 0],
                ['views' => null, 'daily_unique_viewers' => null, 'profile_visits' => null, 'below_floor' => $all]],
            // ⚠ A value that cannot be true is floored, never shown.
            ['a value that cannot be true', ['views' => -3, 'daily_unique_viewers' => 9, 'profile_visits' => 9],
                ['views' => null, 'daily_unique_viewers' => 9, 'profile_visits' => 9, 'below_floor' => ['views']]],
        ];
    }

    /**
     * Shown rows by views, most first, ties by name; then floored rows by
     * name. The input order is scrambled so nothing passes by keeping it.
     */
    public function testRowsComeInDisplayOrder(): void
    {
        $row = static fn (int $views): array => ['views' => $views, 'daily_unique_viewers' => 9, 'profile_visits' => 9];

        $out = PostReachDisclosure::ownerBySource([
            'tag'     => $row(4),
            'hot'     => $row(12),
            'direct'  => $row(1),
            'feed'    => $row(40),
            'profile' => $row(0),
            'group'   => $row(12),
        ]);

        self::assertSame(['feed', 'group', 'hot', 'direct', 'profile', 'tag'], array_keys($out));
    }

    /**
     * ⭐ The order never ranks two hidden figures. Swap the real views of
     * two floored rows and the order must not move, or the author could
     * read which "<5" is the larger.
     */
    public function testTheOrderOfFlooredRowsIgnoresTheirHiddenViews(): void
    {
        $row = static fn (int $views): array => ['views' => $views, 'daily_unique_viewers' => 0, 'profile_visits' => 0];

        $one = PostReachDisclosure::ownerBySource(['tag' => $row(4), 'direct' => $row(1)]);
        $two = PostReachDisclosure::ownerBySource(['tag' => $row(1), 'direct' => $row(4)]);

        self::assertSame(['direct', 'tag'], array_keys($one));
        self::assertSame($one, $two, 'swapping the hidden values changes nothing the author sees');
    }

    public function testNoSourcesIsNoRows(): void
    {
        self::assertSame([], PostReachDisclosure::ownerBySource([]));
    }
}
