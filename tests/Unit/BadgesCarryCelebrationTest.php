<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\CelebrationsEndpoint;
use BCC\Trust\Core\REST\MeBadgesEndpoint;
use BCC\Trust\Core\Support\CelebrationStash;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /me/badges carries the viewer's pending celebration, so the website
 * needs no second poll for it.
 *
 * A celebration is shown once:
 *  - never lost: reading does not clear it, so an answer that does not arrive
 *    is made up for by the next poll, and consuming the one that was shown
 *    leaves a newer one pending;
 *  - never handed out again after it was consumed: it is read fresh on every
 *    request, also when the counts come from the cache, and an answer that
 *    holds one is not kept by the browser;
 *  - recognisable: every read of one celebration, in any tab, gives the same
 *    `id`, so a client can tell that it has shown it.
 *
 * Runs the real endpoints, CelebrationStash and BadgesService; the harness is
 * tests/Stubs/badges-celebration-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BadgesCarryCelebrationTest extends TestCase
{
    private const VIEWER = 7;
    private const OTHER  = 8;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/badges-celebration-stubs.php';
        $GLOBALS['__bcc_bd_cache']  = [];
        $GLOBALS['__bcc_bd']        = ['open' => 0, 'mode' => 'ok'];
        $GLOBALS['__bcc_bc_meta']   = [];
        $GLOBALS['__bcc_bc_cached'] = [];
        $GLOBALS['__bcc_bc']        = ['viewer' => self::VIEWER, 'meta_throws' => false, 'before_delete' => null];
        $GLOBALS['wpdb']            = new \BadgesDisputesWpdb();
    }

    public function testNothingPendingIsNullAndTheAnswerMayBeKeptTenSeconds(): void
    {
        $res = self::badges();

        self::assertArrayHasKey('celebration', $res->get_data()['data']);
        self::assertNull($res->get_data()['data']['celebration']);
        self::assertSame('private, max-age=10', $res->headers['Cache-Control']);
        self::assertSame('Authorization, Cookie', $res->headers['Vary']);
    }

    public function testBadgesAndTheCelebrationsRouteGiveTheSameCelebration(): void
    {
        self::stash('Your standing is now Trusted.');

        $fromBadges = self::badges()->get_data()['data']['celebration'];

        self::assertSame(['id', 'kind', 'label', 'icon'], array_keys($fromBadges));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $fromBadges['id']);
        self::assertSame('tier_upgrade', $fromBadges['kind']);
        self::assertSame('Your standing is now Trusted.', $fromBadges['label']);
        self::assertSame('tier-upgrade', $fromBadges['icon']);
        self::assertSame(['celebration' => $fromBadges], self::pending());
    }

    public function testACelebrationIsOnlyTheViewersOwn(): void
    {
        self::stash('Yours.', self::OTHER);

        self::assertNull(self::badges()->get_data()['data']['celebration']);
    }

    // ── Not lost ────────────────────────────────────────────────────────

    public function testReadingDoesNotClearItSoALostAnswerIsMadeUpFor(): void
    {
        self::stash('First post on the floor.');

        $lost = self::badges()->get_data()['data']['celebration'];

        self::assertSame($lost, self::badges()->get_data()['data']['celebration']);
    }

    public function testACelebrationThatLandsWhileTheCountsAreCachedIsInTheNextAnswer(): void
    {
        self::badges(); // fills the 30-second payload cache
        self::stash('First post on the floor.');

        self::assertSame('First post on the floor.', self::badges()->get_data()['data']['celebration']['label']);
        self::assertSame(1, self::wpdb()->disputeReads, 'the counts did come from the cache');
    }

    public function testConsumingTheShownOneLeavesANewerOnePending(): void
    {
        self::stash('First post on the floor.');
        $shown = self::badges()->get_data()['data']['celebration']['id'];
        self::stash('Your standing is now Trusted.'); // lands during the animation

        self::consume($shown);

        $next = self::badges()->get_data()['data']['celebration'];
        self::assertSame('Your standing is now Trusted.', $next['label']);
        self::assertNotSame($shown, $next['id']);
    }

    public function testOneThatLandsBetweenTheCheckAndTheDeleteStaysPending(): void
    {
        self::stash('First post on the floor.');
        $shown = self::badges()->get_data()['data']['celebration']['id'];
        $GLOBALS['__bcc_bc']['before_delete'] = static fn () => self::stash('Your standing is now Trusted.');

        self::consume($shown);

        self::assertSame('Your standing is now Trusted.', self::badges()->get_data()['data']['celebration']['label']);
    }

    public function testAnOutOfDateCachedCopyDoesNotBringTheShownOneBack(): void
    {
        self::stash('First post on the floor.');
        $copy  = $GLOBALS['__bcc_bc_meta'][self::VIEWER];
        $shown = self::badges()->get_data()['data']['celebration']['id'];
        self::stash('Your standing is now Trusted.');
        $GLOBALS['__bcc_bc_cached'][self::VIEWER] = $copy; // still holds the first one

        self::consume($shown);

        self::assertSame('Your standing is now Trusted.', self::badges()->get_data()['data']['celebration']['label']);
    }

    public function testBadgesThatCannotAnswerLeaveTheCelebrationPending(): void
    {
        self::stash('First post on the floor.');
        $GLOBALS['__bcc_bd']['blocks'] = 'unknown';
        self::assertSame(503, self::badges()->get_status());

        $GLOBALS['__bcc_bd']['blocks'] = 'ok';
        self::assertSame('First post on the floor.', self::badges()->get_data()['data']['celebration']['label']);
    }

    // ── Not shown twice ─────────────────────────────────────────────────

    public function testTwoTabsReadTheSameIdAndNeitherGetsItAfterOneConsumedIt(): void
    {
        self::stash('First post on the floor.');
        $tabA = self::badges()->get_data()['data']['celebration'];
        $tabB = self::badges()->get_data()['data']['celebration'];
        self::assertSame($tabA['id'], $tabB['id'], 'the other tab can tell it is the same one');

        self::consume($tabA['id']);

        self::assertNull(self::badges()->get_data()['data']['celebration']);
        self::assertNull(self::pending()['celebration'], 'nor does a tab that still asks the old route');
        self::assertSame(1, self::wpdb()->disputeReads, 'although the counts came from the cache');
        self::assertSame(200, self::consume($tabB['id'])->get_status(), 'the second tab consumes nothing, quietly');
    }

    public function testAnAnswerHoldingOneIsNeverKeptByTheBrowser(): void
    {
        self::stash('First post on the floor.');
        $res = self::badges();

        self::assertSame('private, no-store', $res->headers['Cache-Control']);
        self::assertSame('Authorization, Cookie', $res->headers['Vary']);
    }

    public function testTheSameWordsLaterAreAnotherCelebration(): void
    {
        $GLOBALS['__bcc_bc_meta'][self::VIEWER]['bcc_pending_celebration'] = self::stored(1000);
        $first = self::pending()['celebration']['id'];
        $GLOBALS['__bcc_bc_meta'][self::VIEWER]['bcc_pending_celebration'] = self::stored(2000);

        self::assertNotSame($first, self::pending()['celebration']['id']);
    }

    // ── Clients of today ────────────────────────────────────────────────

    public function testConsumeWithoutAnIdClearsWhateverIsPending(): void
    {
        foreach ([null, ''] as $noId) {
            self::stash('First post on the floor.');
            self::assertSame(['ok' => true], self::consume($noId)->get_data()['data']);
            self::assertNull(self::pending()['celebration']);
        }
    }

    public function testAnIdOfTextWithSlashesAndQuotesIsConsumedToo(): void
    {
        $GLOBALS['__bcc_bc_meta'][self::VIEWER]['bcc_pending_celebration']
            = '{"kind":"rank_up","label":"A \"new\" rank\/step.","icon":"rank-up","fired_at":1}';
        $shown = self::pending()['celebration'];
        self::assertSame('A "new" rank/step.', $shown['label']);

        self::consume($shown['id']);

        self::assertNull(self::pending()['celebration']);
    }

    // ── A failed read ───────────────────────────────────────────────────

    public function testAnUnreadableCelebrationStillAnswersTheCounts(): void
    {
        self::stash('First post on the floor.');
        $GLOBALS['__bcc_bc']['meta_throws'] = true;

        $res = self::badges();

        self::assertSame(200, $res->get_status());
        self::assertNull($res->get_data()['data']['celebration']);
        self::assertSame(2, $res->get_data()['data']['messages_unread']);
        self::assertSame(4, $res->get_data()['data']['notifications_unread']);

        $GLOBALS['__bcc_bc']['meta_throws'] = false;
        self::assertNotNull(self::badges()->get_data()['data']['celebration'], 'and it is still there for the next poll');
    }

    public function testASignedOutCallerGetsNeither(): void
    {
        $GLOBALS['__bcc_bc']['viewer'] = 0;

        $res = self::badges();

        self::assertSame(401, $res->get_status());
        self::assertArrayNotHasKey('data', $res->get_data());
    }

    // ── Builders ────────────────────────────────────────────────────────

    private static function stash(string $label, int $userId = self::VIEWER): void
    {
        CelebrationStash::pushHeavy($userId, 'tier_upgrade', $label, 'tier-upgrade');
    }

    private static function stored(int $firedAt): string
    {
        return (string) json_encode(['kind' => 'rank_up', 'label' => 'Same.', 'icon' => 'rank-up', 'fired_at' => $firedAt]);
    }

    private static function badges(): \WP_REST_Response
    {
        return (new MeBadgesEndpoint())->get(new \WP_REST_Request());
    }

    /** @return array{celebration: array<string, string>|null} */
    private static function pending(): array
    {
        return (new CelebrationsEndpoint())->pending(new \WP_REST_Request())->get_data()['data'];
    }

    private static function consume(?string $id): \WP_REST_Response
    {
        return (new CelebrationsEndpoint())->consume(new \WP_REST_Request($id === null ? [] : ['id' => $id]));
    }

    private static function wpdb(): \BadgesDisputesWpdb
    {
        /** @var \BadgesDisputesWpdb $db */
        $db = $GLOBALS['wpdb'];

        return $db;
    }
}
