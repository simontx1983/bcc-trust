<?php
/**
 * The landing peek's authored-kinds allowlist
 * ({@see \BCC\Trust\Core\Support\AuthoredPostKinds}).
 *
 * ⭐ THE TEST THAT EARNS ITS KEEP IS `testEveryPublicFeedKindIsClassified`.
 * The allowlist's whole safety property is that a kind nobody has classified
 * stays OFF a public, signed-out surface — but "stays off" is silent by
 * construction, so nothing would ever tell us a new kind had appeared. That
 * test reads bcc-core's own map and fails when it holds a kind this class
 * has not decided about, which turns the silence into a red build and a
 * decision. It is the reason a denylist was rejected.
 *
 * The rest pins that the classification is keyed on `post_kind` alone, and
 * that an unknown or absent kind is NOT authored — the fail-closed default,
 * which is the opposite of the client's `hasEngagementControls()` and is
 * deliberately so.
 *
 * SUBPROCESS-ONLY: reads bcc-core's FeedItemNormalizer by its real name.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Trust\Core\Support\AuthoredPostKinds;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuthoredPostKinds::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AuthoredPostKindsTest extends TestCase
{
    /**
     * The kinds that reach a public feed and are NOT a person's own writing.
     * Kept here, beside the allowlist, so the two together are a statement
     * about every kind rather than about five of them.
     *
     * @var list<string>
     */
    private const NOT_AUTHORED = [
        'watch_batch',
        'page_claim',
        'dispute_signed',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', '/tmp/wp/');
        }
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
    }

    // ── the anti-drift test ─────────────────────────────────────────────

    /**
     * ⭐ Every kind bcc-core admits to a PUBLIC feed is classified here:
     * either a person writes it, or it is on NOT_AUTHORED.
     *
     * ⚠⚠ IF THIS FAILS, DO NOT ADD THE KIND TO THE ALLOWLIST TO GET GREEN.
     * The failure means bcc-core started admitting a kind nobody has decided
     * about. Decide: does a PERSON write it? Then it belongs in
     * AuthoredPostKinds::KINDS. Does the platform generate it? Then it
     * belongs in NOT_AUTHORED here. Either way the decision is the point,
     * and until it is made the kind is correctly absent from the landing
     * page.
     *
     * Reads `publicFeedModuleIds()` rather than the whole map on purpose: the
     * map's string keys are a documented historical record of writes that
     * never fired (the pre-2026-05-15 SMALLINT coercion), and a module not in
     * the public set cannot reach this feed at all.
     */
    public function testEveryPublicFeedKindIsClassified(): void
    {
        $publicKinds = [];
        foreach (FeedItemNormalizer::publicFeedModuleIds() as $moduleId) {
            $kind = FeedItemNormalizer::MODULE_TO_KIND[(string) $moduleId] ?? null;
            self::assertIsString(
                $kind,
                "module {$moduleId} is in publicFeedModuleIds() but has no kind"
            );
            $publicKinds[$kind] = true;
        }

        // Anti-vacuity: if this ever reads an empty map, every assertion
        // below passes while checking nothing.
        self::assertGreaterThanOrEqual(
            6,
            count($publicKinds),
            'the public kind set looks empty or truncated — the rest of this test would be vacuous'
        );

        $classified = array_merge(AuthoredPostKinds::KINDS, self::NOT_AUTHORED);
        $unclassified = array_values(array_diff(array_keys($publicKinds), $classified));

        self::assertSame(
            [],
            $unclassified,
            "bcc-core admits these kinds to a public feed and this class has not classified them: "
            . implode(', ', $unclassified)
            . ". Decide whether a PERSON writes each one (→ AuthoredPostKinds::KINDS) or the platform "
            . "generates it (→ NOT_AUTHORED in this test). Do not just add it to the allowlist."
        );
    }

    /**
     * ⭐⭐ THE HOLE THE TEST ABOVE COULD NOT SEE, now covered.
     *
     * That one enumerates kinds from bcc-core's module map, so it is blind
     * to a kind **bcc-trust itself invents**. `gif` is exactly that: a
     * status post with a Giphy attachment is PROMOTED to `gif` inside
     * `FeedHydrationPipeline` during hydration, and the authored filter runs
     * AFTER hydration — verified: `FeedRankingService` calls
     * `$this->hydrationPipeline->hydrate(...)` and only then
     * `keepAuthoredPage(...)`. So the promoted kind is what the filter sees,
     * and while `gif` was unclassified every such post was dropped from the
     * landing peek and denied a view count.
     *
     * ⚠ This reads the pipeline's SOURCE, which is a weak kind of test on
     * its own — so it carries a positive control: the scan must find `gif`.
     * A regex that matched nothing would otherwise pass while checking
     * nothing, which is how the original gap survived.
     */
    public function testEveryKindTheHydrationPipelinePromotesIsClassified(): void
    {
        $src = file_get_contents(
            dirname(__DIR__, 2) . '/app/Domain/Core/Services/Feed/FeedHydrationPipeline.php'
        );
        self::assertNotFalse($src, 'could not read FeedHydrationPipeline.php');

        // Assignments of a LITERAL kind onto an item — the only way this
        // file can introduce a kind the module map never had.
        self::assertSame(
            1,
            preg_match_all("/\\['post_kind'\\]\\s*=\\s*'([a-z_]+)'/", (string) $src, $m) !== false ? 1 : 0,
            'the scan itself must run'
        );
        $promoted = array_values(array_unique($m[1] ?? []));

        // ⭐ POSITIVE CONTROL: if this scan finds nothing, every assertion
        // below is vacuous — which is precisely how `gif` went unnoticed.
        self::assertContains(
            'gif',
            $promoted,
            'the scan must see the gif promotion, or it is not looking at anything'
        );

        $classified   = array_merge(AuthoredPostKinds::KINDS, self::NOT_AUTHORED);
        $unclassified = array_values(array_diff($promoted, $classified));

        self::assertSame(
            [],
            $unclassified,
            'FeedHydrationPipeline promotes these kinds and this class has not classified them: '
            . implode(', ', $unclassified)
            . '. The authored filter runs AFTER hydration, so a promoted kind reaches it. Decide '
            . 'whether a PERSON writes it (→ AuthoredPostKinds::KINDS) or the platform does '
            . '(→ NOT_AUTHORED in this test).'
        );
    }

    /**
     * A member's GIF post is their own writing, so the landing peek keeps it.
     * ⚠ With the automatic kinds asserted in the same test, because "gif is
     * authored" would also pass on an allowlist that admitted everything.
     */
    public function testAGifPostIsAuthoredWhileTheAutomaticKindsAreNot(): void
    {
        self::assertTrue(AuthoredPostKinds::isAuthored('gif'));

        foreach (self::NOT_AUTHORED as $kind) {
            self::assertFalse(
                AuthoredPostKinds::isAuthored($kind),
                "{$kind} must stay out"
            );
        }
    }

    /** And it survives the filter the landing peek actually calls. */
    public function testKeepAuthoredKeepsAGifPost(): void
    {
        self::assertSame(
            [
                ['id' => 'feed_1', 'post_kind' => 'gif'],
                ['id' => 'feed_3', 'post_kind' => 'status'],
            ],
            AuthoredPostKinds::keepAuthored([
                ['id' => 'feed_1', 'post_kind' => 'gif'],
                ['id' => 'feed_2', 'post_kind' => 'watch_batch'],
                ['id' => 'feed_3', 'post_kind' => 'status'],
            ]),
            'the gif stays, the automatic item goes, and the list is re-indexed'
        );
    }

    /**
     * The two sets are disjoint. Without this, a kind could sit on both
     * lists and the test above would still pass while the allowlist admitted
     * something the test calls automatic.
     */
    public function testNoKindIsBothAuthoredAndAutomatic(): void
    {
        self::assertSame(
            [],
            array_values(array_intersect(AuthoredPostKinds::KINDS, self::NOT_AUTHORED))
        );
    }

    // ── the classification itself ───────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function authoredKindProvider(): iterable
    {
        foreach (AuthoredPostKinds::KINDS as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('authoredKindProvider')]
    public function testAnAuthoredKindIsAuthored(string $kind): void
    {
        self::assertTrue(AuthoredPostKinds::isAuthored($kind));
    }

    /** @return iterable<string, array{string}> */
    public static function automaticKindProvider(): iterable
    {
        foreach (self::NOT_AUTHORED as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('automaticKindProvider')]
    public function testAnAutomaticKindIsNotAuthored(string $kind): void
    {
        self::assertFalse(AuthoredPostKinds::isAuthored($kind));
    }

    /**
     * The fail-closed default: anything unrecognised is NOT authored.
     *
     * ⚠ `'Status'` and `' status'` are in here deliberately. The comparison
     * is strict and exact, so a kind that merely looks like an admitted one
     * is refused — a loose match is how an allowlist quietly becomes a
     * prefix check.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unknownKindProvider(): iterable
    {
        yield 'null'            => [null];
        yield 'empty string'    => [''];
        yield 'integer'         => [1];
        yield 'integer-string'  => ['1'];
        yield 'array'           => [['status']];
        yield 'bool'            => [true];
        yield 'float'           => [1.0];
        yield 'unknown kind'    => ['poll'];
        yield 'future kind'     => ['something_new'];
        yield 'wrong case'      => ['Status'];
        yield 'padded'          => [' status'];
        yield 'private module'  => ['message'];
    }

    #[DataProvider('unknownKindProvider')]
    public function testAnUnknownKindIsNotAuthored(mixed $kind): void
    {
        self::assertFalse(AuthoredPostKinds::isAuthored($kind));
    }

    // ── keepAuthored ────────────────────────────────────────────────────

    public function testKeepAuthoredKeepsOnlyAuthoredItemsAndReindexes(): void
    {
        $items = [
            ['id' => 'feed_1', 'post_kind' => 'status'],
            ['id' => 'feed_2', 'post_kind' => 'watch_batch'],
            ['id' => 'feed_3', 'post_kind' => 'review'],
            ['id' => 'feed_4', 'post_kind' => 'page_claim'],
            ['id' => 'feed_5', 'post_kind' => 'photo'],
        ];

        $kept = AuthoredPostKinds::keepAuthored($items);

        self::assertSame(['feed_1', 'feed_3', 'feed_5'], array_column($kept, 'id'));
        // A list, not a map with holes — the payload is serialised to JSON as
        // an array and gaps would turn it into an object.
        self::assertSame([0, 1, 2], array_keys($kept));
    }

    public function testAnItemWithNoPostKindIsDropped(): void
    {
        $kept = AuthoredPostKinds::keepAuthored([
            ['id' => 'feed_1'],
            ['id' => 'feed_2', 'post_kind' => null],
            ['id' => 'feed_3', 'post_kind' => 'status'],
        ]);

        self::assertSame(['feed_3'], array_column($kept, 'id'));
    }

    /**
     * ⚠ Anti-vacuity, and the one that would catch a filter that just
     * returned everything: a page of only automatic items comes back EMPTY,
     * and a page of only authored items comes back whole.
     */
    public function testAPageOfAutomaticItemsIsEmptyAndAPageOfAuthoredItemsIsWhole(): void
    {
        $automatic = [
            ['id' => 'feed_1', 'post_kind' => 'watch_batch'],
            ['id' => 'feed_2', 'post_kind' => 'dispute_signed'],
        ];
        self::assertSame([], AuthoredPostKinds::keepAuthored($automatic));

        $authored = [
            ['id' => 'feed_1', 'post_kind' => 'status'],
            ['id' => 'feed_2', 'post_kind' => 'blog_excerpt'],
        ];
        self::assertCount(2, AuthoredPostKinds::keepAuthored($authored));
    }

    public function testAnEmptyPageStaysEmpty(): void
    {
        self::assertSame([], AuthoredPostKinds::keepAuthored([]));
    }

    /**
     * The filter reads the kind and NOTHING else. An automatic item carrying
     * reaction counts, and an authored item carrying none, are classified the
     * same way as their bare equivalents — so a future "prefer posts with a
     * reaction" ranking tweak cannot quietly become a visibility rule.
     */
    public function testReactionCountsDoNotChangeTheClassification(): void
    {
        $kept = AuthoredPostKinds::keepAuthored([
            ['id' => 'feed_1', 'post_kind' => 'watch_batch', 'reactions' => ['stoke' => 42], 'helpful_count' => 9],
            ['id' => 'feed_2', 'post_kind' => 'status', 'reactions' => [], 'helpful_count' => 0],
        ]);

        self::assertSame(['feed_2'], array_column($kept, 'id'));
    }
}
