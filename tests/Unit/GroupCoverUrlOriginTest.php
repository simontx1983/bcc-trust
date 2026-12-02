<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Repositories\GroupCoverUrlRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A community group's cover is emitted on an origin WordPress serves, read
 * once per call rather than once per card.
 *
 * ## Why this test exists at all
 *
 * ⚠⚠ `group_cover_photo` holds a FULL URL built at UPLOAD TIME, from the
 * same construction as `page_cover_photo`: peepso-groups writes
 * `$group->get_image_url() . $hash . '-cover.jpg'`, and `get_image_url()`
 * resolves through `PeepSo::get_peepso_uri()` to `content_url() . '/' …`.
 * So a row written before the headless cutover carries a host that may not
 * serve `/wp-content` at all.
 *
 * ⇒ Pages had this bug. Page discovery's `cover_url` had it (shipped in
 * #884, fixed in #897). Communities would have been the THIRD instance, so
 * the reader routes every value through the rule that already owns it,
 * `PageCoverUrl::onContentOrigin()`, and this suite pins that it does —
 * including that the rule's dot-segment refusal comes along.
 *
 * ## The other half: one read, not N
 *
 * ⭐ Core's `PostMetaRepository` has NO memo, deliberately: every call
 * reads the table. So a per-card read really would be one query per card
 * in a bounded discovery loop, and `testNGroupsCostOneRead` is what keeps
 * it that way.
 *
 * ⚠⚠ ONE CALL IS ONLY ONE QUERY WHILE THE ID LIST FITS IN A CHUNK:
 * core reads `CHUNK_POSTS` ids per query. So the producers call this with
 * the ids they are about to emit — the PAGE, at most `MAX_PAGE_SIZE` —
 * and not the candidate pool, which is up to `CANDIDATE_LIMIT` ids and
 * would chunk into several queries for rows that are then sliced away.
 */
#[Group('unit')]
#[CoversClass(GroupCoverUrlRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupCoverUrlOriginTest extends TestCase
{
    /** What the fixture's `content_url()` answers. */
    private const CONTENT = 'https://cms.example.test/wp-content';

    private const PATH = '/wp-content/peepso/groups/900/9f2a1c-cover.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/page-cover-origin-stubs.php';

        $GLOBALS['__bcc_pco'] = ['content_url' => self::CONTENT, 'meta' => []];
        PostMetaRepository::reset();
    }

    protected function tearDown(): void
    {
        PostMetaRepository::reset();
        unset($GLOBALS['__bcc_pco']);
        parent::tearDown();
    }

    /**
     * Give a group its stored `group_cover_photo` value.
     *
     * ⚠ Through the repository double's `$answers`, not the meta stub, so
     * the fixture says exactly what the table holds — including the
     * several-rows case.
     *
     * @param list<string> $values
     */
    private static function stored(int $groupId, array $values): void
    {
        PostMetaRepository::$answers[$groupId] = [
            GroupCoverUrlRepository::META_KEY => $values,
        ];
    }

    // -- the rebase, which is the whole reason for the class -------------

    /** The current content origin comes back unchanged. */
    public function testACoverAlreadyOnTheContentOriginIsLeftAlone(): void
    {
        self::stored(900, ['https://cms.example.test' . self::PATH]);

        self::assertSame(
            self::CONTENT . '/peepso/groups/900/9f2a1c-cover.jpg',
            GroupCoverUrlRepository::forGroups([900])[900]
        );
    }

    /**
     * ⭐ THE CASE THIS CLASS EXISTS FOR: a row written on the OLD host,
     * before the headless cutover, is rebased onto the content origin.
     *
     * Emitted raw, this is a broken image — the public front door is a
     * Next.js app and serves no `/wp-content`. This is the third surface
     * to carry the rule, and the assertion that stops it becoming a fourth
     * bug.
     */
    public function testAnOldHostCoverIsRebasedOntoTheContentOrigin(): void
    {
        self::stored(900, ['https://old-site.example' . self::PATH]);

        $out = GroupCoverUrlRepository::forGroups([900])[900];

        self::assertSame(self::CONTENT . '/peepso/groups/900/9f2a1c-cover.jpg', $out);
        self::assertStringStartsWith(self::CONTENT, (string) $out, 'the emitted origin must always be ours');
        self::assertStringNotContainsString('old-site.example', (string) $out);
    }

    /**
     * ⭐ And the refusals come along with the rule. A stored path carrying
     * a `..` segment is refused outright rather than re-emitted on our
     * origin — the hygiene fix made in #897, inherited here for free
     * because this delegates instead of copying.
     */
    public function testAStoredDotSegmentIsRefused(): void
    {
        self::stored(900, ['https://cms.example.test/wp-content/../wp-config.php']);

        self::assertNull(GroupCoverUrlRepository::forGroups([900])[900]);
    }

    /** An encoded dot segment too, for the same reason. */
    public function testAStoredEncodedDotSegmentIsRefused(): void
    {
        self::stored(900, ['https://cms.example.test/wp-content/%2e%2e/wp-config.php']);

        self::assertNull(GroupCoverUrlRepository::forGroups([900])[900]);
    }

    /** A path outside the content directory is refused. */
    public function testACoverOutsideTheContentPathIsRefused(): void
    {
        self::stored(900, ['https://elsewhere.example/images/cover.jpg']);

        self::assertNull(GroupCoverUrlRepository::forGroups([900])[900]);
    }

    // -- no cover vs could not tell --------------------------------------

    /** ⭐ ANTI-VACUITY CONTROL: no row, no cover — and the key is present. */
    public function testAGroupWithNoCoverIsNull(): void
    {
        $covers = GroupCoverUrlRepository::forGroups([900]);

        self::assertArrayHasKey(900, $covers);
        self::assertNull($covers[900]);
    }

    /** An empty or blank stored value is no cover. */
    public function testAnEmptyStoredValueIsNull(): void
    {
        self::stored(900, ['']);
        self::assertNull(GroupCoverUrlRepository::forGroups([900])[900]);

        PostMetaRepository::reset();
        self::stored(900, ['   ']);
        self::assertNull(GroupCoverUrlRepository::forGroups([900])[900]);
    }

    /**
     * ⭐ AN UNTRUSTED READ YIELDS NULL FOR EVERY GROUP — never a guess,
     * and never a partial answer where some groups got covers and others
     * silently did not.
     *
     * ⚠ The fail direction here is the OPPOSITE of the members-tag
     * purge's, on purpose: guessing a URL would put a wrong image on a
     * card, while guessing "unchanged" there would serve a stale card for
     * a whole TTL. Each unknown resolves towards the harmless outcome.
     */
    public function testAnUntrustedReadIsNullForEveryGroup(): void
    {
        self::stored(900, ['https://cms.example.test' . self::PATH]);
        self::stored(901, ['https://cms.example.test' . self::PATH]);
        PostMetaRepository::$failAll = true;

        $covers = GroupCoverUrlRepository::forGroups([900, 901]);

        self::assertSame([900 => null, 901 => null], $covers);
    }

    /**
     * ⚠ CONTROL for the test above: with the SAME two groups and the read
     * working, both DO get covers. Otherwise a reader that always answered
     * null would pass it.
     */
    public function testTheSameTwoGroupsGetCoversWhenTheReadWorks(): void
    {
        self::stored(900, ['https://cms.example.test' . self::PATH]);
        self::stored(901, ['https://cms.example.test' . self::PATH]);

        $covers = GroupCoverUrlRepository::forGroups([900, 901]);

        self::assertNotNull($covers[900]);
        self::assertNotNull($covers[901]);
    }

    // -- batching --------------------------------------------------------

    /**
     * ⭐ N GROUPS COST EXACTLY ONE READ.
     *
     * ⚠ FOUR groups, not one: a fixture of one group passes against a
     * per-card read, which is the trap this shape of test exists to avoid.
     * Core's repository has no memo, so a per-card read would be four
     * queries here and the count would show it.
     */
    public function testNGroupsCostOneRead(): void
    {
        $ids = [900, 901, 902, 903];
        foreach ($ids as $id) {
            self::stored($id, ['https://cms.example.test' . self::PATH]);
        }

        $covers = GroupCoverUrlRepository::forGroups($ids);

        self::assertCount(4, $covers);
        self::assertCount(1, PostMetaRepository::$calls, 'one read for the whole id list, not one per group');
        self::assertSame($ids, PostMetaRepository::$calls[0]['ids']);
        self::assertSame([GroupCoverUrlRepository::META_KEY], PostMetaRepository::$calls[0]['keys']);
    }

    /** Repeated and non-positive ids are collapsed before the read. */
    public function testIdsAreDeduplicatedAndFiltered(): void
    {
        GroupCoverUrlRepository::forGroups([900, 900, 0, -5, 901]);

        self::assertCount(1, PostMetaRepository::$calls);
        self::assertSame([900, 901], PostMetaRepository::$calls[0]['ids']);
    }

    /** ⚠ No ids, no read at all — not a read of everything. */
    public function testNoIdsCostsNoRead(): void
    {
        self::assertSame([], GroupCoverUrlRepository::forGroups([]));
        self::assertSame([], PostMetaRepository::$calls);
    }

    /**
     * Several rows for one key: the FIRST (lowest `meta_id`) wins, so a
     * corrupt duplicate cannot change which image a card shows from one
     * request to the next.
     */
    public function testTheFirstStoredRowWins(): void
    {
        self::stored(900, [
            'https://cms.example.test/wp-content/peepso/groups/900/first-cover.jpg',
            'https://cms.example.test/wp-content/peepso/groups/900/second-cover.jpg',
        ]);

        self::assertSame(
            self::CONTENT . '/peepso/groups/900/first-cover.jpg',
            GroupCoverUrlRepository::forGroups([900])[900]
        );
    }
}
