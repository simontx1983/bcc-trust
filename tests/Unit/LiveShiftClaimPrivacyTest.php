<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Services\MemberProfileComposer;
use BCC\Trust\Core\Support\PageClaimVisibility;
use BCC\Trust\Core\Support\WatchPostVisibility;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__ . '/../Stubs/live-shift-stubs.php';

/**
 * The profile payload's `live_shift` applies the claim-date rule too.
 *
 * ⚠⚠ WHY THIS SURFACE WAS MISSED THE FIRST TIME, which is the lesson worth
 * keeping: `buildLiveShift()` reads
 * `PeepSoActivityRepository::getActivities()` **directly**, not through the
 * feed hydration pipeline. A survey of the pipeline's call sites — which is
 * how the rest of the rule's surfaces were enumerated — cannot see it. Two
 * other direct readers exist (`BlogService`, which filters to the blog
 * module, and `FeedColdStartService`, which returns a verb and no time);
 * both were checked.
 *
 * `live_shift` entries carry per-event detail, which for a `page_claim` row
 * is more than {@see PageClaimVisibility} allows a reader other than the
 * claimant. That the frontend does not currently render the field is not a
 * defence: it is in the API response.
 *
 * ⭐ The predicate is REUSED, not re-expressed. The module id it matches is
 * a local wire constant rather than a read of bcc-core's map — see that
 * constant for why — and `testTheModuleIdsAreTheOnesCoreAssigns()` below
 * asserts the two still agree, so the duplication cannot drift.
 */
#[CoversClass(MemberProfileComposer::class)]
#[CoversClass(PageClaimVisibility::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LiveShiftClaimPrivacyTest extends TestCase
{
    private const MEMBER = 42;
    private const OTHER  = 8;
    private const ANON   = 0;

    /** bcc-core's module ids. Read from the canonical map, never retyped. */
    private const MOD_STATUS = '1';
    private const MOD_CLAIM  = '201';

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        $GLOBALS['__bcc_live_shift'] = ['rows' => [], 'calls' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_live_shift']);
        parent::tearDown();
    }

    /**
     * ⚠ The module numbers this test uses are the ones bcc-core's map
     * assigns, asserted rather than assumed — if `201` stopped meaning
     * `page_claim` there, every case below would be testing nothing.
     */
    public function testTheModuleIdsAreTheOnesCoreAssigns(): void
    {
        self::assertSame(
            'page_claim',
            \BCC\Core\Feed\FeedItemNormalizer::MODULE_TO_KIND[self::MOD_CLAIM] ?? null
        );
        self::assertSame(
            'status',
            \BCC\Core\Feed\FeedItemNormalizer::MODULE_TO_KIND[self::MOD_STATUS] ?? null
        );

        // ⭐⭐ AND THE WIRE CONSTANT AGREES WITH THE MAP. PageClaimVisibility
        // carries the module id as a local constant rather than reading
        // bcc-core's map, because hiddenFromRow() is called from paths a
        // dozen unit suites exercise with cut-down FeedItemNormalizer
        // doubles that have no MODULE_TO_KIND (reading it there broke 14
        // tests at once). This assertion is what makes that duplication
        // safe: it fails the moment bcc-core maps 201 to anything else.
        self::assertSame(
            PageClaimVisibility::MODULE_ID,
            self::MOD_CLAIM,
            'the wire constant must be the module this test exercises'
        );
        self::assertSame(
            PageClaimVisibility::KIND,
            \BCC\Core\Feed\FeedItemNormalizer::MODULE_TO_KIND[PageClaimVisibility::MODULE_ID] ?? null,
            'PageClaimVisibility::MODULE_ID must still be the module bcc-core maps to its KIND'
        );
    }

    /** @return iterable<string, array{int}> */
    public static function otherViewerProvider(): iterable
    {
        yield 'anonymous'    => [self::ANON];
        yield 'other member' => [self::OTHER];
    }

    /** ⚠⚠ The headline: no claim row reaches another reader's copy. */
    #[DataProvider('otherViewerProvider')]
    public function testAClaimRowIsWithheldFromEveryoneElse(int $viewerId): void
    {
        $this->rows([
            [1001, self::MOD_STATUS],
            [1002, self::MOD_CLAIM],
            [1003, self::MOD_STATUS],
        ]);

        $out = $this->liveShift(self::MEMBER, $viewerId);

        self::assertSame(['act_1001', 'act_1003'], array_column($out, 'id'));
    }

    /** The exception the rule keeps: the claimant's own profile. */
    public function testTheMemberStillSeesTheirOwnClaimRow(): void
    {
        $this->rows([
            [1001, self::MOD_STATUS],
            [1002, self::MOD_CLAIM],
        ]);

        $out = $this->liveShift(self::MEMBER, self::MEMBER);

        self::assertSame(['act_1001', 'act_1002'], array_column($out, 'id'));
    }

    /**
     * ⚠ Anti-vacuity, and what would catch a guard that emptied the field:
     * with no claim row, every entry survives for every viewer.
     */
    #[DataProvider('otherViewerProvider')]
    public function testOrdinaryRowsAreUntouched(int $viewerId): void
    {
        $this->rows([[1001, self::MOD_STATUS], [1002, '4']]);

        $out = $this->liveShift(self::MEMBER, $viewerId);

        self::assertCount(2, $out);
        self::assertSame(['act_1001', 'act_1002'], array_column($out, 'id'));
    }

    /**
     * ⚠ The whole entry goes, not just its label. Relabelling would not
     * satisfy the rule, because the per-event detail an entry carries is
     * itself what the rule withholds — so the assertion that matters is
     * that NO entry survives for the claim.
     *
     * (`MODULE_TO_LIVE_VERB` is keyed by module NAME while `act_module_id`
     * is numeric, so every entry already reads "Activity" in production.
     * That map is deliberately left alone: making it resolve would start
     * emitting a claim verb, which is the opposite of this rule.)
     */
    public function testNoRelativeTimeSurvivesForAWithheldClaim(): void
    {
        $this->rows([[1002, self::MOD_CLAIM]]);

        $out = $this->liveShift(self::MEMBER, self::OTHER);

        self::assertSame([], $out);
    }

    /** A page with only claim rows comes back empty, not unfiltered. */
    public function testAProfileOfOnlyClaimRowsIsEmptyForOthers(): void
    {
        $this->rows([[1002, self::MOD_CLAIM], [1004, self::MOD_CLAIM]]);

        self::assertSame([], $this->liveShift(self::MEMBER, self::OTHER));
    }

    /**
     * ⚠ A claim row whose author cannot be read is WITHHELD, even on the
     * member's own profile. It is not demonstrably theirs, and on a dated
     * post the safe default is to withhold — the same direction the
     * predicate takes for a malformed author block. The cost is a missing
     * entry on your own profile; the alternative is publishing a date.
     */
    public function testAClaimRowWithNoAuthorIsWithheldEvenFromTheMember(): void
    {
        $GLOBALS['__bcc_live_shift']['rows'] = [
            (object) [
                'act_id'        => '1002',
                'act_module_id' => self::MOD_CLAIM,
                'act_time'      => gmdate('Y-m-d H:i:s', time() - 60),
            ],
        ];

        self::assertSame([], $this->liveShift(self::MEMBER, self::MEMBER));
    }

    /** An automatic watch post leaves with its author's watchlist, and comes back with it. */
    #[DataProvider('otherViewerProvider')]
    public function testAWatchPostFollowsTheWatchlistSwitch(int $viewerId): void
    {
        $this->rows([[1001, self::MOD_STATUS], [1002, WatchPostVisibility::MODULE_ID]]);
        self::assertSame(['act_1001', 'act_1002'], array_column($this->liveShift(self::MEMBER, $viewerId), 'id'), 'shown');

        UserMetaRepository::$rows[self::MEMBER]['bcc_privacy_watching_hidden'] = ['1'];
        self::assertSame(['act_1001'], array_column($this->liveShift(self::MEMBER, $viewerId), 'id'), 'hidden');
        self::assertSame(
            ['act_1001', 'act_1002'],
            array_column($this->liveShift(self::MEMBER, self::MEMBER), 'id'),
            'the member'
        );
    }

    public function testAnEmptyReadStaysEmpty(): void
    {
        self::assertSame([], $this->liveShift(self::MEMBER, self::OTHER));
    }

    public function testNoMemberMeansNoRead(): void
    {
        $this->rows([[1001, self::MOD_STATUS]]);

        self::assertSame([], $this->liveShift(0, self::OTHER));
        self::assertSame([], $GLOBALS['__bcc_live_shift']['calls'], 'no read should have happened');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @param list<array{int, string}> $rows act id + act_module_id
     *
     * ⚠ `act_user_id` is set on every row because bcc-core's `COLUMNS`
     * selects it (`p.post_author AS act_user_id`), so a production row always
     * carries it. A fixture without it would make the claimant's own row look
     * like someone else's and withhold it — which is exactly what this
     * fixture did on the first run, and the reason the column was checked in
     * bcc-core rather than assumed.
     */
    private function rows(array $rows, int $authorId = self::MEMBER): void
    {
        $out = [];
        foreach ($rows as [$actId, $module]) {
            $out[] = (object) [
                'act_id'        => (string) $actId,
                'act_module_id' => $module,
                'act_user_id'   => (string) $authorId,
                'act_time'      => gmdate('Y-m-d H:i:s', time() - 120),
            ];
        }
        $GLOBALS['__bcc_live_shift']['rows'] = $out;
    }

    /** @return list<array<string, mixed>> */
    private function liveShift(int $userId, int $viewerId): array
    {
        $m = new ReflectionMethod(MemberProfileComposer::class, 'buildLiveShift');
        $m->setAccessible(true);

        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke(null, $userId, $viewerId);

        return $out;
    }
}
