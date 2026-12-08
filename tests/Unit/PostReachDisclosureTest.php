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
}
