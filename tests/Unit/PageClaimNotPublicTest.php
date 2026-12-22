<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Support\PageClaimVisibility;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A `page_claim` post is the claimant's, and nobody else's.
 *
 * The post is written when `bcc_page_claimed` fires, so its own timestamp
 * **is** the moment the page was claimed — and the 2026-11-24 rule keeps
 * claim dates off public surfaces. An earlier revision took the claim's
 * `verified_at` out of the post's `body`; this covers the rest, because a
 * post whose existence is dated still discloses the date.
 *
 * ⭐⭐ THE TEST THAT MATTERS MOST IS
 * `testCanViewAndThePermalinkNeverDisagree`. `canView()` decides whether a
 * member is owed a mention bell for a post; `getActivityById()` decides
 * whether the permalink renders. If a drop lived only in hydration — the
 * obvious place, and where F-89 and F-88 put theirs — `canView()` would
 * answer **yes** for a post the permalink then refuses, and the bell would
 * point at a 404. That is why the rule is applied in `visibleActivity()`,
 * the gate the two share, and why this file asserts the two answers
 * together for every viewer rather than separately.
 *
 * ⚠ What is deliberately NOT changed: the CLAIMED / UNCLAIMED fact stays
 * public on the card, as does the claim CTA on an unclaimed page. The fact
 * is public, the date is not — the same shape as the 2026-12-02 ruling that
 * a self-send shows "Wallet Verified" publicly without showing when.
 *
 * SUBPROCESS-ONLY: the stubs declare real bcc-core and bcc-trust class names.
 */
#[CoversClass(PageClaimVisibility::class)]
#[CoversClass(FeedRankingService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageClaimNotPublicTest extends TestCase
{
    private const CLAIMANT = 42;
    private const OTHER    = 8;
    private const ANON     = 0;
    private const ACT      = 99;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/feed-f02-wiring-stubs.php';
        require_once __DIR__ . '/../Stubs/permalink-room-membership-stubs.php';
        require_once dirname(__DIR__) . '/Support/SuspensionWpdb.php';
        \BCC\Trust\Tests\Support\SuspensionWpdb::install();
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
        $GLOBALS['__bcc_f02feed'] = [
            'is_admin'   => false,
            'friend_ids' => [],
            'calls'      => [],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_f02feed']);
        parent::tearDown();
    }

    // ── 1. the predicate ────────────────────────────────────────────────

    public function testAClaimPostIsHiddenFromAnonymous(): void
    {
        self::assertTrue(PageClaimVisibility::hiddenFrom(self::claim(), self::ANON));
    }

    public function testAClaimPostIsHiddenFromAnotherMember(): void
    {
        self::assertTrue(PageClaimVisibility::hiddenFrom(self::claim(), self::OTHER));
    }

    /** ⚠ The exception the owner asked for: the claimant keeps their own. */
    public function testAClaimPostIsVisibleToItsOwnClaimant(): void
    {
        self::assertFalse(PageClaimVisibility::hiddenFrom(self::claim(), self::CLAIMANT));
    }

    /**
     * ⚠ Anti-vacuity, and the one that would catch a predicate that hid
     * everything: no other kind is touched, for any viewer.
     *
     * @return iterable<string, array{string}>
     */
    public static function otherKindProvider(): iterable
    {
        foreach (['status', 'photo', 'review', 'blog_excerpt', 'announcement', 'watch_batch', 'dispute_signed'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('otherKindProvider')]
    public function testNoOtherKindIsHidden(string $kind): void
    {
        $item = ['post_kind' => $kind, 'author' => ['kind' => 'user', 'id' => self::CLAIMANT]];

        foreach ([self::ANON, self::OTHER, self::CLAIMANT] as $viewerId) {
            self::assertFalse(
                PageClaimVisibility::hiddenFrom($item, $viewerId),
                $kind . ' must be unaffected for viewer ' . $viewerId
            );
        }
    }

    /**
     * ⚠ An item whose author cannot be read is WITHHELD, not shown. It is
     * not demonstrably the viewer's own, and on a dated post the safe
     * default is to withhold — the opposite default from the feed's other
     * author readers, where being wrong costs a badge rather than a date.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableAuthorProvider(): iterable
    {
        yield 'no author key'     => [null];
        yield 'author not array'  => ['42'];
        yield 'no id'             => [['kind' => 'user']];
        yield 'id null'           => [['kind' => 'user', 'id' => null]];
        yield 'id non-numeric'    => [['kind' => 'user', 'id' => 'me']];
        yield 'id array'          => [['kind' => 'user', 'id' => [42]]];
        yield 'id zero'           => [['kind' => 'user', 'id' => 0]];
    }

    #[DataProvider('unreadableAuthorProvider')]
    public function testAnUnreadableAuthorIsWithheld(mixed $author): void
    {
        $item = ['post_kind' => 'page_claim'];
        if ($author !== null) {
            $item['author'] = $author;
        }

        self::assertTrue(PageClaimVisibility::hiddenFrom($item, self::CLAIMANT));
    }

    /**
     * ⚠ But a numeric-string author id that genuinely IS the viewer is
     * accepted. Getting this wrong would hide the claimant's own post from
     * them, which is the one thing the rule is not meant to do.
     */
    public function testANumericStringAuthorIdStillMatchesTheClaimant(): void
    {
        $item = ['post_kind' => 'page_claim', 'author' => ['kind' => 'user', 'id' => '42']];

        self::assertFalse(PageClaimVisibility::hiddenFrom($item, self::CLAIMANT));
        self::assertTrue(PageClaimVisibility::hiddenFrom($item, self::OTHER));
    }

    // ── 2. ⭐⭐ the two permalink entry points agree ─────────────────────

    /**
     * @return iterable<string, array{int, bool}> viewer, may-see
     */
    public static function permalinkViewerProvider(): iterable
    {
        yield 'anonymous'     => [self::ANON, false];
        yield 'other member'  => [self::OTHER, false];
        yield 'the claimant'  => [self::CLAIMANT, true];
    }

    /**
     * ⭐⭐ `canView()` and `getActivityById()` must give the SAME answer, for
     * every viewer. A mention bell is owed only to a member the permalink
     * would show the post to, so a disagreement here is a bell pointing at
     * a 404.
     */
    #[DataProvider('permalinkViewerProvider')]
    public function testCanViewAndThePermalinkNeverDisagree(int $viewerId, bool $maySee): void
    {
        $GLOBALS['__bcc_f02feed']['row_enforced'] = self::claim();

        $service = $this->service();

        $rendered = $service->getActivityById(self::ACT, $viewerId) !== null;
        $belled   = $service->canView(self::ACT, $viewerId);

        self::assertSame($maySee, $rendered, 'the permalink disagreed with the rule');
        self::assertSame(
            $rendered,
            $belled,
            'canView() and getActivityById() disagree — a mention bell would point at a 404'
        );
    }

    /**
     * ⚠ Anti-vacuity for the test above: an ordinary post is still rendered
     * and still bells, for the same three viewers. Otherwise a gate that
     * refused everything would pass it.
     */
    #[DataProvider('permalinkViewerProvider')]
    public function testAnOrdinaryPostIsStillVisibleToEveryone(int $viewerId, bool $unusedMaySee): void
    {
        unset($unusedMaySee);
        $GLOBALS['__bcc_f02feed']['row_enforced'] = self::statusPost();

        $service = $this->service();

        self::assertNotNull(
            $service->getActivityById(self::ACT, $viewerId),
            'a status post must still render for viewer ' . $viewerId
        );
        self::assertTrue($service->canView(self::ACT, $viewerId));
    }

    /**
     * ⚠ The refusal is the SAME as a missing id, so it cannot be used to
     * learn that the post exists (the posture every gate in
     * visibleActivity() takes, F-438).
     */
    public function testAWithheldClaimAnswersExactlyAsAMissingPostDoes(): void
    {
        $GLOBALS['__bcc_f02feed']['row_enforced'] = self::claim();
        $withheld = $this->service()->getActivityById(self::ACT, self::OTHER);

        $GLOBALS['__bcc_f02feed']['row_enforced'] = null;
        $missing = $this->service()->getActivityById(self::ACT, self::OTHER);

        self::assertNull($withheld);
        self::assertSame($missing, $withheld);
    }

    // ── 3. the list surfaces live in PageClaimHydrationDropTest ─────

    // ⚠ NOT HERE, AND THE REASON IS A TRAP WORTH NAMING. This file loads
    // `feed-f02-wiring-stubs.php`, which declares a stub
    // `FeedHydrationPipeline` under the REAL class name (it has to — the
    // permalink tests above need the service's collaborator doubled). So
    // inside this file `FeedHydrationPipeline::class` resolves to the stub,
    // whose hydrate() passes every item through. A "real pipeline" test
    // written here would assert the stub and pass whatever the production
    // code did.
    //
    // The list drop is therefore proved in PageClaimHydrationDropTest,
    // which loads only the hydration stubs and so gets the real class.

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function claim(): array
    {
        return [
            'id'          => 'feed_' . self::ACT,
            'external_id' => \BCC_F02FEED_DEFAULT_POST,
            'post_kind'   => 'page_claim',
            'author'      => ['kind' => 'user', 'id' => self::CLAIMANT],
        ];
    }

    /** @return array<string, mixed> */
    private static function statusPost(): array
    {
        $row = self::claim();
        $row['post_kind'] = 'status';

        return $row;
    }

    private function service(): FeedRankingService
    {
        require_once dirname(__DIR__) . '/Support/NoRepostsSource.php';

        return new FeedRankingService(
            new \BCC\Core\Feed\ActivityFeedService(),
            new \BCC\Trust\Core\Repositories\ReputationRepository(),
            new \BCC\Trust\Core\Repositories\HiddenActivityRepository(),
            new \BCC\Trust\Core\Services\GroupContextResolver(),
            new \BCC\Trust\Core\Services\Feed\FeedHydrationPipeline(),
            new \BCC\Trust\Core\Services\FeedItemReportVisibility(),
            new \BCC\Trust\Tests\Support\NoRepostsSource()
        );
    }
}
