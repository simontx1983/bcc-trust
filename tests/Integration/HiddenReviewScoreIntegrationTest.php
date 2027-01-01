<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\Vote\ReviewVisibilityScoreSync;
use BCC\Trust\Core\Services\VoteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * User decision: a moderation-hidden review stops counting toward the
 * reviewed page's trust score and vote tallies while hidden, and counts
 * again once restored.
 *
 * Pins both halves against real MySQL:
 *  - COUNTING — getVoteAggregatesForPage (score, vote_count, unique voters),
 *    getVoteCountsByType, getPageStats and countActiveForPage exclude a
 *    review whose feed activity is hidden (F-55's hiddenReviewExclusion());
 *  - TRIGGERING — HiddenActivityRepository fires
 *    `bcc_trust_activity_visibility_changed` on every REAL hide / unhide
 *    (never on an idempotent re-hide), and ReviewVisibilityScoreSync
 *    recalculates the review's page on it; non-review activities are
 *    ignored;
 *  - THE LABEL — pagesWithCautionReview(), behind "well regarded", names a
 *    page only for a Caution review that counts: a hidden, removed or
 *    successfully disputed one doesn't.
 *
 * Fixtures mirror HiddenReviewListsIntegrationTest (F-55): a review is a
 * votes row + its feed activity + the activity's backing wp_post meta. The
 * reviewed page is a member self-page so owner resolution needs no fixture.
 *
 * ── Why separate processes
 * moderation-integration-stubs.php declares a recording do_action() and the
 * hidden-activities table; isolation keeps both out of sibling suites.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ReviewVisibilityScoreSync::class)]
#[CoversClass(VoteRepository::class)]
final class HiddenReviewScoreIntegrationTest extends TestCase
{
    private const OWNER     = 986100;
    private const VOTER_A   = 986001;
    private const VOTER_B   = 986002;
    private const ACT_BASE  = 2600000500;
    private const POST_BASE = 2600000600;

    /** The two existence probes behind hiddenReviewExclusion(), and nothing else. */
    private const PROBE_FAULT = "/^SHOW TABLES LIKE '[^']*(peepso_activities|bcc_hidden_activities)'$/";

    private int $page;
    private bool $activitiesWasOurs = false;

    /** @var array<int, int> vote id => act id */
    private array $actByVote = [];

    /** @var list<int> */
    private array $voteIds = [];

    private VoteRepository $votes;
    private HiddenActivityRepository $hidden;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/moderation-integration-stubs.php';
        $GLOBALS['__bcc_test_actions']      = [];
        $GLOBALS['__bcc_test_object_cache'] = [];

        global $wpdb;
        // Creates the table, or widens a copy another suite built, to the full column set.
        if (PeepSoActivitiesTable::ensure()) {
            $this->activitiesWasOurs = true;
        }

        $this->page   = MemberSelfPageService::ID_BASE + self::OWNER;
        $this->votes  = new VoteRepository();
        $this->hidden = new HiddenActivityRepository();

        $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores', ['page_id' => $this->page]);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', [
            'page_id'       => $this->page,
            'category_id'   => 0,
            'page_owner_id' => self::OWNER,
        ]), $wpdb->last_error);

        $this->review(self::VOTER_A, 0);
        $this->review(self::VOTER_B, 1);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->voteIds as $voteId) {
            $wpdb->delete($wpdb->prefix . 'bcc_trust_votes', ['id' => $voteId]);
        }
        for ($i = 0; $i < 4; $i++) {
            $wpdb->delete($wpdb->prefix . 'bcc_hidden_activities', ['act_id' => self::ACT_BASE + $i]);
            $post = self::POST_BASE + $i;
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $post));
            $wpdb->delete($wpdb->posts, ['ID' => $post]);
            if (!$this->activitiesWasOurs) {
                $wpdb->delete($wpdb->prefix . 'peepso_activities', ['act_id' => self::ACT_BASE + $i]);
            }
        }
        $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores', ['page_id' => $this->page]);
        if ($this->activitiesWasOurs) {
            $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}peepso_activities`");
        }
    }

    private function voteService(): VoteService
    {
        $ref = new \ReflectionClass(VoteService::class);
        $svc = $ref->newInstanceWithoutConstructor();
        foreach ([
            'voteRepo'        => $this->votes,
            'scoreRepo'       => new ScoreRepository(),
            'attestationRepo' => new AttestationRepository(),
        ] as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue($svc, $value);
        }
        return $svc;
    }

    private function sync(): ReviewVisibilityScoreSync
    {
        return new ReviewVisibilityScoreSync($this->votes, $this->voteService(), new \BCC\Trust\Core\Repositories\EdgeRepository($this->votes));
    }

    /** @return array{vote_count: int, positive: float} */
    private function score(): array
    {
        $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
            'SELECT vote_count, positive_score FROM `' . $GLOBALS['wpdb']->prefix . 'bcc_trust_page_scores`
              WHERE page_id = %d AND category_id = 0',
            $this->page
        ));
        self::assertIsObject($row);
        return ['vote_count' => (int) $row->vote_count, 'positive' => (float) $row->positive_score];
    }

    /** @return list<string> */
    private function firedHooks(): array
    {
        return array_map(static fn (array $a): string => (string) $a[0], $GLOBALS['__bcc_test_actions'] ?? []);
    }

    public function testAHiddenReviewStopsCountingAndCountsAgainWhenRestored(): void
    {
        $this->voteService()->recalculateScore($this->page);
        $full = $this->score();
        self::assertSame(2, $full['vote_count'], 'precondition: both reviews count');

        $hiddenVote = $this->voteIds[1];
        $act        = $this->actByVote[$hiddenVote];

        self::assertTrue($this->hidden->add($act, 0, 'autohide_threshold'));
        self::assertTrue($this->sync()->onVisibilityChanged($act), 'a review activity triggers a recalc');

        $hiddenScore = $this->score();
        self::assertSame(1, $hiddenScore['vote_count'], 'the hidden review no longer counts');
        self::assertLessThan($full['positive'], $hiddenScore['positive'], 'its weight left the score');
        self::assertGreaterThan(0.0, $hiddenScore['positive'], 'control: the visible review still counts');

        // The tallies agree with the score.
        self::assertSame(1, $this->votes->getVoteCountsByType($this->page)['upvotes']);
        self::assertSame(1, $this->votes->countActiveForPage($this->page));
        self::assertSame(1, (int) $this->votes->getPageStats($this->page)->total_votes);

        self::assertTrue($this->hidden->remove($act));
        self::assertTrue($this->sync()->onVisibilityChanged($act));

        $restored = $this->score();
        self::assertSame(2, $restored['vote_count'], 'restored: it counts again');
        self::assertEqualsWithDelta($full['positive'], $restored['positive'], 0.01);
        self::assertSame(2, $this->votes->getVoteCountsByType($this->page)['upvotes']);
    }

    public function testTheVisibilityHookFiresOnlyOnRealChanges(): void
    {
        $act = $this->actByVote[$this->voteIds[0]];

        $this->hidden->add($act, 0, 'admin_action');
        $this->hidden->add($act, 0, 'admin_action');   // idempotent re-hide
        $this->hidden->remove($act);
        $this->hidden->remove($act);                   // nothing left to remove

        self::assertSame(
            ['bcc_trust_activity_visibility_changed', 'bcc_trust_activity_visibility_changed'],
            array_values(array_filter($this->firedHooks(), static fn (string $h): bool => $h === 'bcc_trust_activity_visibility_changed')),
            'one signal per real hide and per real unhide'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableProbes(): iterable
    {
        yield 'the probe errors'               => ['failQueriesMatching'];
        yield 'the probe bails before flush()' => ['failSilentlyMatching'];
    }

    /**
     * An unreadable table probe keeps the hidden-review exclusion, and the
     * real tables prove it: the saved score, the tallies and the
     * hide-trigger lookup all agree with the healthy-database answer. The
     * silent mode is wpdb's pre-flush() bail (no last_error, the previous
     * query's rows still in last_result). Rationale: M7 (private tracker).
     */
    #[DataProvider('unreadableProbes')]
    public function testAnUnreadableTableProbeStillKeepsTheHiddenReviewOutOfTheScore(string $fault): void
    {
        global $wpdb;
        $act = $this->actByVote[$this->voteIds[1]];
        self::assertTrue($this->hidden->add($act, 0, 'autohide_threshold'));

        TableRegistry::flushExistenceCache();
        $wpdb->{$fault} = self::PROBE_FAULT;
        try {
            $this->voteService()->recalculateScore($this->page);
            $active  = $this->votes->countActiveForPage($this->page);
            $upvotes = $this->votes->getVoteCountsByType($this->page)['upvotes'];
            $review  = $this->votes->findReviewVoteByActivity($act);
            $fired   = $wpdb->injectedFailures + $wpdb->silentFailures;
        } finally {
            $wpdb->clearFaultInjection();
        }

        self::assertGreaterThan(0, $fired, 'the fault must actually have fired');
        self::assertSame(1, $this->score()['vote_count'], 'the SAVED score leaves the hidden review out');
        self::assertSame(1, $active);
        self::assertSame(1, $upvotes);
        self::assertSame(
            ['page_id' => $this->page, 'voter_id' => self::VOTER_B],
            $review,
            'an unknown probe is not "not a review": the hide still finds its page'
        );
    }

    /**
     * The lookup picks the page a hide recalculates, so it must be this
     * query's own answer: a read that did not run (an error, or the
     * pre-flush bail with an earlier query's rows left behind) throws
     * RepositoryReadFailure rather than naming some other page or none.
     */
    #[DataProvider('unreadableProbes')]
    public function testAnUnreadableReviewLookupThrowsRatherThanNamingAPage(string $fault): void
    {
        global $wpdb;
        $act = $this->actByVote[$this->voteIds[1]];
        // An earlier query's row, left in last_result for the silent mode.
        $wpdb->get_results('SELECT 1 AS page_id, 2 AS voter_user_id');

        $thrown = null;
        $wpdb->{$fault} = '/v\.id = CAST\(pm_sc\.meta_value AS UNSIGNED\)/';
        try {
            $this->votes->findReviewVoteByActivity($act);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            $thrown = $e;
        } finally {
            $fired = $wpdb->injectedFailures + $wpdb->silentFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertGreaterThan(0, $fired, 'the fault must actually have fired');
        self::assertInstanceOf(\BCC\Trust\Onchain\Repositories\RepositoryReadFailure::class, $thrown);
        self::assertSame(
            ['page_id' => $this->page, 'voter_id' => self::VOTER_B],
            $this->votes->findReviewVoteByActivity($act),
            'control: healthy again, the right page'
        );
    }

    public function testOnlyACautionReviewThatCountsNamesItsPage(): void
    {
        global $wpdb;
        $votes = $wpdb->prefix . 'bcc_trust_votes';
        $other = $this->page + 1;
        [$trust, $caution] = $this->voteIds;
        $ask = fn (): ?array => $this->votes->pagesWithCautionReview([$this->page, $other, $this->page, 0]);

        self::assertSame([], $ask(), 'two Trust reviews');

        $wpdb->update($votes, ['vote_type' => -1], ['id' => $caution]);
        self::assertSame([$this->page => true], $ask(), 'one Caution review is enough, and only its own page is named');

        $act = $this->actByVote[$caution];
        self::assertTrue($this->hidden->add($act, 0, 'admin_action'));
        self::assertSame([], $ask(), 'hidden by a moderator');
        self::assertSame(0, $this->votes->countDisputableForPage($this->page), 'the owner\'s list of disputable downvotes follows the same rule');
        self::assertTrue($this->hidden->remove($act));
        self::assertSame([$this->page => true], $ask(), 'restored');

        foreach ([0 => 'removed by its writer', 2 => 'successfully disputed'] as $status => $why) {
            $wpdb->update($votes, ['status' => $status], ['id' => $caution]);
            self::assertSame([], $ask(), $why);
        }
        $wpdb->update($votes, ['status' => 1], ['id' => $caution]);

        // Two on one page and one on another: each page once.
        $wpdb->update($votes, ['vote_type' => -1], ['id' => $trust]);
        self::assertSame([$this->page => true], $ask());
        $wpdb->update($votes, ['page_id' => $other], ['id' => $trust]);
        self::assertEqualsCanonicalizing([$this->page, $other], array_keys((array) $ask()));

        self::assertSame([], $this->votes->pagesWithCautionReview([]), 'nothing asked');
    }

    #[DataProvider('unreadableProbes')]
    public function testCautionReviewsThatCannotBeReadAreUnknownNotNone(string $fault): void
    {
        global $wpdb;
        // An earlier query's row, left in last_result for the silent mode.
        $wpdb->get_results('SELECT 1 AS page_id');

        $wpdb->{$fault} = '/SELECT DISTINCT v\.page_id.*vote_type = -1/s';
        try {
            $answer = $this->votes->pagesWithCautionReview([$this->page]);
        } finally {
            $fired = $wpdb->injectedFailures + $wpdb->silentFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertGreaterThan(0, $fired, 'the fault must actually have fired');
        self::assertNull($answer);
        self::assertSame([], $this->votes->pagesWithCautionReview([$this->page]), 'control: healthy again');
    }

    public function testANonReviewActivityIsIgnored(): void
    {
        global $wpdb;
        $post = self::POST_BASE + 3;
        $act  = self::ACT_BASE + 3;
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $post, 'post_type' => 'peepso-post', 'post_status' => 'publish']));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module', 'meta_value' => 'watch_batch']));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_sidecar_id', 'meta_value' => (string) $this->voteIds[0]]));
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', ['act_id' => $act, 'act_module_id' => '200', 'act_external_id' => $post]));

        self::assertNull($this->votes->findReviewVoteByActivity($act));
        self::assertFalse($this->sync()->onVisibilityChanged($act), 'not a review: no recalc');
    }

    private function review(int $voter, int $i): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_votes', [
            'voter_user_id' => $voter,
            'page_id'       => $this->page,
            'vote_type'     => 1,
            'weight'        => 2.0,
            'vested_weight' => 2.0,
            'explanation'   => "review {$i}",
            'status'        => 1,
            'created_at'    => gmdate('Y-m-d H:i:s', time() - 60 * $i),
        ]), $wpdb->last_error);
        $voteId          = (int) $wpdb->insert_id;
        $this->voteIds[] = $voteId;

        $post = self::POST_BASE + $i;
        $act  = self::ACT_BASE + $i;
        foreach ([[$wpdb->posts, 'ID', $post], [$wpdb->prefix . 'peepso_activities', 'act_id', $act]] as [$t, $c, $id]) {
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE {$c} = %d", $id)) > 0) {
                self::markTestSkipped("{$t}.{$c}={$id} already exists; refusing to overwrite a real row");
            }
        }
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $post, 'post_type' => 'peepso-post', 'post_status' => 'publish']));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_module', 'meta_value' => 'review']));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $post, 'meta_key' => '_bcc_activity_sidecar_id', 'meta_value' => (string) $voteId]));
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', [
            'act_id' => $act, 'act_module_id' => '202', 'act_external_id' => $post, 'act_owner_id' => $voter,
        ]));
        $this->actByVote[$voteId] = $act;
    }
}
