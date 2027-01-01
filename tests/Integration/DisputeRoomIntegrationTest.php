<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Disputes\Controllers\DisputeController;
use BCC\Trust\Disputes\DisputesPlugin;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\DisputeRoomRepository;
use BCC\Trust\Disputes\Services\DisputeRoomService;
use BCC\Trust\Disputes\Services\DisputeSubjects;
use BCC\Trust\Disputes\Services\DisputeVoteException;
use BCC\Trust\Disputes\Services\DisputeVoteService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';
require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * The dispute room, and opening a dispute, on real tables: the real
 * controller, services, repositories and SQL. Doubled are only the session, users and PeepSo's profile level
 * (tests/Stubs/attestor-visibility-stubs.php).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(DisputeController::class)]
#[CoversClass(DisputeRoomRepository::class)]
#[CoversClass(DisputeRoomService::class)]
#[CoversClass(DisputeSubjects::class)]
#[CoversClass(DisputeVoteService::class)]
#[CoversClass(PageAccess::class)]
#[CoversClass(PageDiscoveryRepository::class)]
#[CoversClass(VoteRepository::class)]
final class DisputeRoomIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const VIEWER  = 961001;
    private const FILER   = 961002;
    private const WRITER  = 961003;
    private const OPEN_MEMBER    = 961011;
    private const BLOCKED_MEMBER = 961012;
    private const PRIVATE_MEMBER = 961013;
    private const USERS   = [self::VIEWER, self::FILER, self::WRITER, self::OPEN_MEMBER, self::BLOCKED_MEMBER, self::PRIVATE_MEMBER];

    private const PAGE         = 961101;
    private const SECRET       = 961102;
    private const SECRET_MINE  = 961103; // the viewer is a member of it
    private const DRAFT        = 961104;
    private const OWN          = 961105;
    private const TYPED_TWICE  = 961106;
    private const SECRET_TWICE = 961107; // privacy rows '0' and '2'
    private const HIDDEN_POST  = 961190;
    private const HIDDEN_ACT   = 961191;

    private bool $activitiesWereOurs = false;
    private ?int $now = null;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/attestor-visibility-stubs.php';
        if (!class_exists('PeepSoUserSearch', false)) {
            eval('class PeepSoUserSearch {
                public array $results;
                public function __construct(array $args, $viewer = null, $search = "") {
                    $this->results = array_values(array_filter($args["include"], static fn (int $id): bool => ($GLOBALS["__bcc_pg"]["profile_acc"][$id] ?? 10) < 40));
                }
            }');
        }
        $wpdb = $GLOBALS['wpdb'];
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $GLOBALS['bcc_scheduled'] = [];
        $GLOBALS['__bcc_pg'] = ['viewer' => self::VIEWER, 'users' => [], 'meta' => [], 'profile_acc' => [self::PRIVATE_MEMBER => 40]];
        $GLOBALS['__bcc_test_caps']         = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $wpdb->clearFaultInjection();

        $cache = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $cache->setValue(null, [
            'bcc.resolve.trust_read_service'  => Plugin::instance()->trustReadService(),
            'bcc.resolve.page_owner_resolver' => new PageOwnerResolver(),
        ] + (array) $cache->getValue());

        DisputeRepository::install();
        foreach (['polls', 'ballots', 'hidden-activities'] as $schema) {
            require_once dirname(__DIR__, 2) . "/includes/database/schema-{$schema}.php";
        }
        \bcc_trust_create_polls_table();
        \bcc_trust_create_ballots_table();
        \bcc_trust_create_hidden_activities_table();
        $this->activitiesWereOurs = PeepSoActivitiesTable::ensure();
        $this->ensurePeepSoBlocksTable();
        $columns = $wpdb->get_col("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$wpdb->posts}'");
        if (!in_array('post_author', $columns, true)) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_author BIGINT UNSIGNED NOT NULL DEFAULT 0"), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_page_members` (
                pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pm_user_id BIGINT UNSIGNED NOT NULL,
                pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (pm_id)
            )"
        ), $wpdb->last_error);

        $this->purge();
        foreach ([DisputeRepository::disputes_table(), DisputeDecisionRepository::decisions_table(), TableRegistry::polls(), TableRegistry::ballots()] as $table) {
            self::assertNotFalse($wpdb->query("TRUNCATE TABLE `{$table}`"), $wpdb->last_error);
        }
        foreach (self::USERS as $id) {
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => "u{$id}", 'handle' => "h{$id}", 'name' => "Name {$id}"];
            $GLOBALS['__bcc_pg']['meta'][$id]  = ['bcc_handle' => "h{$id}"];
            $this->insert($wpdb->users, ['ID' => $id, 'user_login' => "u{$id}", 'display_name' => "Name {$id}"]);
            $this->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => 'bcc_handle', 'meta_value' => "h{$id}"]);
        }
        $this->mayVote(self::VIEWER);

        $this->page(self::PAGE, []);
        $this->page(self::SECRET, ['2']);
        $this->page(self::SECRET_MINE, ['2']);
        $this->page(self::DRAFT, [], 'draft');
        $this->page(self::OWN, [], 'publish', self::VIEWER);
        $this->page(self::TYPED_TWICE, [], 'publish', self::FILER, ['validator', 'nft']);
        $this->page(self::SECRET_TWICE, ['0', '2']);
        $this->insert($wpdb->prefix . 'peepso_page_members', ['pm_user_id' => self::VIEWER, 'pm_page_id' => self::SECRET_MINE, 'pm_user_status' => 'member']);
        $this->seedBlock(self::BLOCKED_MEMBER, self::VIEWER);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->removePeepSoBlocksTable();
        if ($this->activitiesWereOurs) {
            $GLOBALS['wpdb']->query("DROP TABLE IF EXISTS `{$GLOBALS['wpdb']->prefix}peepso_activities`");
        }
        unset($GLOBALS['__bcc_pg'], $GLOBALS['__bcc_test_caps']);
    }

    // ── the list ─────────────────────────────────────────────────────────

    public function testTheListIsWhatThisMemberMayVoteOnEndingFirst(): void
    {
        $member = MemberSelfPageService::selfPageId(...);
        $later  = $this->dispute(self::PAGE, 20);
        $sooner = $this->dispute(self::SECRET_MINE, 10);
        $about  = $this->dispute($member(self::OPEN_MEMBER), 15);
        $typed  = $this->dispute(self::TYPED_TWICE, 30);
        $hidden = [
            $this->dispute(self::SECRET, 1), $this->dispute(self::SECRET_TWICE, 1), $this->dispute(self::DRAFT, 1),
            $this->dispute($member(self::BLOCKED_MEMBER), 1), $this->dispute($member(self::PRIVATE_MEMBER), 1),
        ];
        $refused = [
            'their own page'  => $this->dispute(self::OWN, 1),
            'they filed it'   => $this->dispute(self::PAGE, 1, filer: self::VIEWER),
            'their downvote'  => $this->dispute(self::PAGE, 1, writer: self::VIEWER),
            'waiting'         => $this->dispute(self::PAGE, 1, status: 'awaiting_staff'),
            'ended'           => $this->dispute(self::PAGE, 1, poll: ['status' => 'closed', 'outcome' => 'passed', 'closed_at' => '2026-01-01 00:00:00']),
        ];
        // Not refused by the vote service, but nothing to vote on (any more).
        $this->dispute(self::PAGE, -1);
        $this->dispute(self::PAGE, 1, vote: ['status' => 0]);
        $this->dispute(self::PAGE, 1, vote: ['vote_type' => 1]);
        $this->dispute(self::PAGE, 1, poll: ['poll_type' => 'other']);
        $this->hideReview($this->dispute(self::PAGE, 1));

        $room = $this->room();

        self::assertTrue($room['viewer']['can_vote']['allowed'], (string) json_encode($room['viewer']));
        self::assertSame([$sooner, $about, $later, $typed], array_column($room['items'], 'id'));
        self::assertSame([
            ['kind' => 'validator', 'title' => 'Page 961103', 'url' => '/v/page-961103'],
            ['kind' => 'member', 'title' => DisputeSubjects::MEMBER_TITLE, 'url' => '/u/h961011'],
            ['kind' => 'validator', 'title' => 'Page 961101', 'url' => '/v/page-961101'],
            ['kind' => 'validator', 'title' => 'Page 961106', 'url' => '/v/page-961106'],
        ], array_column($room['items'], 'page'));
        self::assertSame(['next_cursor' => null, 'has_more' => false], $room['pagination']);
        self::assertStringNotContainsString((string) self::WRITER, (string) json_encode($room));

        // The vote says the same about each.
        foreach (array_column($room['items'], 'id') as $id) {
            $state = $this->votes()->viewerState($id, self::VIEWER);
            self::assertTrue($state['viewer']['can_vote']['allowed']);
            self::assertSame('Why it is unfair', $state['case']['reason'] ?? null);
        }
        foreach ($hidden as $id) {
            foreach (['viewerState', 'castOrChange', 'withdraw'] as $method) {
                self::assertSame('dispute_not_found', $this->refusal($method, $id)->reason, "{$method} {$id}");
            }
        }
        foreach ($refused as $why => $id) {
            self::assertFalse($this->votes()->viewerState($id, self::VIEWER)['viewer']['can_vote']['allowed'], $why);
        }
        self::assertSame('0', (string) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . TableRegistry::ballots() . '`'));
    }

    public function testAnAdminSeesSecretPagesAndClosedProfiles(): void
    {
        $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        $ids = [$this->dispute(self::SECRET, 1), $this->dispute(MemberSelfPageService::selfPageId(self::PRIVATE_MEMBER), 2)];

        self::assertSame($ids, array_column($this->room()['items'], 'id'));
    }

    public function testTheCursorKeepsItsPlaceWhereEndsAreEqual(): void
    {
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $ids[] = $this->dispute(self::PAGE, $i < 5 ? 3 : 4);
        }

        $seen   = [];
        $cursor = null;
        for ($page = 0; $page < 4; $page++) {
            $room   = $this->room($cursor, 2);
            $seen   = [...$seen, ...array_column($room['items'], 'id')];
            $cursor = $room['pagination']['next_cursor'];
        }
        self::assertSame($ids, $seen);
        self::assertNull($cursor);
    }

    public function testMyOpenVoteIsMarked(): void
    {
        $id = $this->dispute(self::PAGE, 1);
        $this->ballot($id, self::VIEWER, 'against', 'superseded');
        $this->ballot($id, self::VIEWER, 'for');
        $this->ballot($id, self::FILER, 'against'); // somebody else's
        $taken = $this->dispute(self::PAGE, 2);
        $this->ballot($taken, self::VIEWER, 'for', 'withdrawn');

        self::assertSame([$id => 'uphold', $taken => null], array_column($this->room()['items'], 'my_choice', 'id'));
    }

    public function testEndedVotesAreMineNewestFirst(): void
    {
        $closed = fn (string $at): array => ['status' => 'closed', 'outcome' => 'passed', 'closed_at' => $at];
        $old    = $this->dispute(self::PAGE, 1, status: 'accepted', poll: $closed('2026-02-01 00:00:00'));
        $new    = $this->dispute(self::PAGE, 1, status: 'awaiting_staff', poll: $closed('2026-03-01 00:00:00'));
        $gone   = $this->dispute(self::PAGE, 1, status: 'accepted', poll: $closed('2026-02-15 00:00:00'));
        $secret = $this->dispute(self::SECRET, 1, status: 'accepted', poll: $closed('2026-04-01 00:00:00'));
        $others = $this->dispute(self::PAGE, 1, status: 'accepted', poll: $closed('2026-04-01 00:00:00'));
        $taken  = $this->dispute(self::PAGE, 1, status: 'accepted', poll: $closed('2026-04-01 00:00:00'));
        $open   = $this->dispute(self::PAGE, 1);
        foreach ([$old, $new, $gone, $secret, $open] as $id) {
            $this->ballot($id, self::VIEWER, 'for');
        }
        $this->ballot($others, self::FILER, 'for');
        $this->ballot($taken, self::VIEWER, 'for', 'withdrawn');
        foreach ([$old => 'removed', $gone => 'gone'] as $id => $result) {
            $this->insert(DisputeDecisionRepository::decisions_table(), [
                'dispute_id' => $id, 'decided_by' => self::FILER, 'decided_at' => '2026-02-20 00:00:00',
                'decision' => 'accepted', 'vote_outcome' => 'passed', 'downvote_result' => $result,
            ]);
        }

        $ended = $this->room()['ended'];

        self::assertSame([$new, $gone, $old], array_column($ended, 'id'));
        self::assertSame([null, 'upheld', 'upheld'], array_column($ended, 'outcome'));
        self::assertSame([true, false, false], array_column($ended, 'awaiting_staff'));
        self::assertSame([false, true, false], array_column($ended, 'downvote_gone'));
        self::assertSame('2026-03-01T00:00:00Z', $ended[0]['closed_at']);
        self::assertSame([false, false, false], array_column($ended, 'review_deleted'));

        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'dismissed', review_deleted_at = '2026-03-02 00:00:00' WHERE id = {$new}");
        self::assertSame([true, false, false], array_column($this->room()['ended'], 'review_deleted'));
    }

    /** One dispute or twenty, secret pages and members among them: the same number of reads. */
    public function testTheNumberOfReadsDoesNotGrow(): void
    {
        $kinds = [self::PAGE, self::SECRET_MINE, MemberSelfPageService::selfPageId(self::OPEN_MEMBER), MemberSelfPageService::selfPageId(self::BLOCKED_MEMBER), self::SECRET];
        foreach ($kinds as $page) {
            $this->dispute($page, 1);
        }
        $this->room(); // table checks are remembered from here on
        $few = $this->countReads();

        for ($i = 0; $i < 5; $i++) {
            $extra = 961150 + $i;
            $this->page($extra, $i % 2 === 0 ? ['2'] : []);
            $this->insert($GLOBALS['wpdb']->prefix . 'peepso_page_members', ['pm_user_id' => self::VIEWER, 'pm_page_id' => $extra, 'pm_user_status' => 'member']);
            foreach ([...$kinds, $extra] as $page) {
                $this->dispute($page, 2 + $i);
            }
        }

        self::assertSame($few, $this->countReads());
        self::assertCount(20, $this->room()['items']);
    }

    // ── a read that fails ────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function listReads(): array
    {
        return [
            'the open disputes' => ['/AS poll_id, p\.expires_at/'],
            'the ended votes'   => ['/AS dispute_id, d\.page_id/'],
            'the pages'         => ['/AS page_type/'],
            'their privacy'     => ['/AS is_secret/'],
            'my memberships'    => ['/bcc_priv_pair/'],
            'the blocks'        => ['/peepso_blocks/'],
            'my rank'           => ['/FROM \S*bcc_trust_rank_state/'],
            'my points'         => ['/FROM\s+\S*bcc_trust_page_scores/'],
        ];
    }

    #[DataProvider('listReads')]
    public function testAListThatCannotBeReadIsNotAnEmptyOne(string $read): void
    {
        $this->dispute(self::PAGE, 1);
        $this->dispute(self::SECRET_MINE, 1);
        $this->dispute(MemberSelfPageService::selfPageId(self::OPEN_MEMBER), 1);
        $GLOBALS['wpdb']->failQueriesMatching = $read;

        try {
            $this->room();
            self::fail('it must not be answered');
        } catch (RepositoryReadFailure) {
        } catch (DisputeVoteException $e) {
            self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, $e->kind);
        }
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
    }

    /** @return array<string, array{string}> */
    public static function caseReads(): array
    {
        return [
            'the dispute'  => ['/SELECT id, status, vote_id/'],
            'the page'     => ['/AS page_type/'],
            'its privacy'  => ['/AS is_secret/'],
            'the poll'     => ['/FROM \S*bcc_trust_polls/'],
            'my ballot'    => ['/FROM \S*bcc_trust_ballots/'],
            'the reason'   => ['/SELECT reason, evidence_url/'],
            'the downvote' => ['/SELECT v\.explanation, v\.reason/'],
        ];
    }

    #[DataProvider('caseReads')]
    public function testADisputeThatCannotBeReadIsNotAMissingOne(string $read): void
    {
        $id = $this->dispute(self::PAGE, 1);
        $GLOBALS['wpdb']->failQueriesMatching = $read;

        self::assertSame(DisputeVoteException::KIND_UNAVAILABLE, $this->refusal('viewerState', $id)->kind);
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame($id, $this->votes()->viewerState($id, self::VIEWER)['dispute_id'], 'and it is not remembered');
    }

    // ── one dispute ──────────────────────────────────────────────────────

    public function testTheDownvotesTextGoesWithTheDownvote(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $id   = $this->dispute(self::PAGE, 1);
        $text = fn (): mixed => $this->votes()->viewerState($id, self::VIEWER)['case']['downvote'] ?? null;

        self::assertSame(['text' => 'It was down for a week.'], $text());

        $wpdb->query('UPDATE `' . TableRegistry::votes() . "` SET explanation = '  '");
        self::assertSame(['text' => 'downtime'], $text(), 'the short reason, as the review shows it');
        $wpdb->query('UPDATE `' . TableRegistry::votes() . '` SET reason = NULL');
        self::assertSame(['text' => null], $text(), 'a downvote without words is still there');

        $this->hideReview($id);
        self::assertNull($text(), 'hidden by staff');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_hidden_activities`");
        self::assertNotNull($text());

        $wpdb->query('UPDATE `' . TableRegistry::votes() . '` SET status = 0');
        self::assertNull($text(), 'taken back');
        $wpdb->query('UPDATE `' . TableRegistry::votes() . '` SET status = 1, vote_type = 1');
        self::assertNull($text(), 'an upvote now');
    }

    /** A rejected dispute leaves the downvote on the page, so voters still read it. */
    public function testAfterTheEndAVoterReadsTheTextAndTheResult(): void
    {
        $id = $this->dispute(self::PAGE, 1, status: 'rejected', poll: ['status' => 'closed', 'outcome' => 'failed', 'closed_at' => '2026-03-01 00:00:00']);
        $this->ballot($id, self::VIEWER, 'against');

        $state = $this->votes()->viewerState($id, self::VIEWER);

        self::assertSame(['text' => 'It was down for a week.'], $state['case']['downvote'] ?? null);
        self::assertSame('2026-01-01T00:00:00Z', $state['case']['filed_at'] ?? null);
        self::assertSame('rejected', $state['outcome'] ?? null);
        self::assertArrayNotHasKey('tally', $state, 'one voter');
        self::assertSame([0, null], [$state['viewer']['changes_left'], $state['viewer']['next_action_at']]);
    }

    /** Staff read the activity log while the vote is open. */
    #[TestWith(['uphold', 'for'])]
    #[TestWith(['reject', 'against'])]
    public function testTheLogsSayWhoVotedButNotHow(string $choice, string $stored): void
    {
        if (!function_exists('wp_salt')) { // a real vote reads the device
            eval('function wp_salt(string $scheme = "auth"): string { return "test-salt-" . $scheme; }');
        }
        $wpdb = $GLOBALS['wpdb'];
        $id   = $this->dispute(self::PAGE, 1);
        \BCC\Core\Log\Logger::reset();

        self::assertSame($choice, $this->votes()->castOrChange($id, self::VIEWER, $choice)['viewer']['my_choice']);

        self::assertSame($stored, $wpdb->get_var('SELECT choice FROM `' . TableRegistry::ballots() . '` WHERE voter_user_id = ' . self::VIEWER));
        self::assertEquals(
            [(object) ['action' => 'dispute_vote_cast', 'target_type' => 'dispute', 'target_id' => (string) $id, 'meta' => null]],
            $wpdb->get_results('SELECT action, target_type, target_id, meta FROM `' . TableRegistry::activity() . '` WHERE user_id = ' . self::VIEWER)
        );
        self::assertSame(
            [['level' => 'audit', 'message' => 'dispute_vote_cast', 'context' => ['dispute_id' => $id, 'user_id' => self::VIEWER]]],
            \BCC\Core\Log\Logger::$lines
        );
    }

    public function testAVoteOnAPageThatBecameSecretCanBeTakenBack(): void
    {
        $id = $this->dispute(self::PAGE, 1);
        $this->ballot($id, self::VIEWER, 'for');
        $this->insert($GLOBALS['wpdb']->postmeta, ['post_id' => self::PAGE, 'meta_key' => 'peepso_page_privacy', 'meta_value' => '2']);

        self::assertSame([], $this->room()['items']);
        self::assertSame('dispute_not_found', $this->refusal('castOrChange', $id)->reason);
        $state = $this->votes()->viewerState($id, self::VIEWER);
        self::assertSame(['uphold', true, null], [$state['viewer']['my_choice'], $state['viewer']['can_withdraw'], $state['case']]);

        $recorded = 'SELECT COUNT(*) FROM `' . TableRegistry::activity() . "` WHERE action = 'dispute_vote_withdrawn' AND target_type = 'dispute' AND target_id = {$id} AND user_id = " . self::VIEWER;
        $GLOBALS['wpdb']->query(str_replace('SELECT COUNT(*)', 'DELETE', $recorded));
        self::assertNull($this->votes()->withdraw($id, self::VIEWER)['viewer']['my_choice']);
        self::assertSame('1', (string) $GLOBALS['wpdb']->get_var($recorded), 'one audit line');
        self::assertSame('dispute_not_found', $this->refusal('viewerState', $id)->reason);
    }

    // ── the owner: which downvote, and opening the dispute ───────────────

    /** @return array<string, array{int}> */
    public static function ownPages(): array
    {
        return ['a page' => [self::OWN], 'a member' => [MemberSelfPageService::ID_BASE + self::VIEWER]];
    }

    #[DataProvider('ownPages')]
    public function testTheOwnerChoosesFromTheDownvotesThatCount(int $page): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $old  = $this->vote($page, ['created_at' => '2026-01-01 00:00:00']);
        $new  = $this->vote($page, ['created_at' => '2026-01-03 00:00:00', 'reason' => null]);
        $same = $this->vote($page, ['created_at' => '2026-01-03 00:00:00', 'reason' => '']);
        $this->vote($page, ['created_at' => '2026-01-04 00:00:00', 'vote_type' => 1]);
        $this->vote($page, ['created_at' => '2026-01-05 00:00:00', 'status' => 0]);
        $this->vote(self::PAGE, ['created_at' => '2026-01-06 00:00:00']);
        $this->hideVote($this->vote($page, ['created_at' => '2026-01-07 00:00:00', 'reason' => 'hidden words']));

        $all = $this->disputable($page);

        self::assertSame(200, $all->get_status());
        self::assertSame([
            ['id' => $same, 'voter_name' => 'Name 961003', 'vote_type' => 'downvote', 'weight' => 1.0, 'reason' => '', 'date' => '2026-01-03 00:00:00', 'already_disputed' => false],
            ['id' => $new, 'voter_name' => 'Name 961003', 'vote_type' => 'downvote', 'weight' => 1.0, 'reason' => '', 'date' => '2026-01-03 00:00:00', 'already_disputed' => false],
            ['id' => $old, 'voter_name' => 'Name 961003', 'vote_type' => 'downvote', 'weight' => 1.0, 'reason' => 'downtime', 'date' => '2026-01-01 00:00:00', 'already_disputed' => false],
        ], $all->get_data()['data']);
        self::assertSame(['3', '1'], $this->totals($all));

        // More than fit: the headers say so, and the next page has the rest.
        $first = $this->disputable($page, ['per_page' => 2]);
        $next  = $this->disputable($page, ['per_page' => 2, 'page' => 2]);
        self::assertSame([$same, $new], array_column($first->get_data()['data'], 'id'));
        self::assertSame([$old], array_column($next->get_data()['data'], 'id'));
        self::assertSame([['3', '2'], ['3', '2']], [$this->totals($first), $this->totals($next)]);

        // Staff show the review again.
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_hidden_activities`");
        self::assertSame('hidden words', $this->disputable($page)->get_data()['data'][0]['reason']);
    }

    #[DataProvider('ownPages')]
    public function testAPageWhoseOnlyDownvoteIsHiddenHasNothingToDispute(int $page): void
    {
        $this->vote($page, ['vote_type' => 1]);
        $only = $this->vote($page);
        self::assertNull(DisputeRepository::openingRefusal($page, self::VIEWER));

        $this->hideVote($only);

        self::assertSame('no_contestable_downvote', DisputeRepository::openingRefusal($page, self::VIEWER)['reason_code'] ?? null);
        self::assertSame([], $this->disputable($page)->get_data()['data']);
    }

    /** @return array<string, array{string}> */
    public static function disputableReads(): array
    {
        return ['the count' => ['/SELECT COUNT\(\*\) FROM \S*bcc_trust_votes v/'], 'the rows' => ['/SELECT v\.id, v\.voter_user_id/']];
    }

    #[DataProvider('disputableReads')]
    public function testDownvotesThatCannotBeReadAreNotAnEmptyList(string $read): void
    {
        $this->vote(self::OWN);
        $GLOBALS['wpdb']->failQueriesMatching = $read;

        $answer = $this->disputable(self::OWN);

        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame(503, $answer->get_status());
        self::assertSame('trust_service_unavailable', $answer->get_data()['error']['code']);
    }

    #[DataProvider('ownPages')]
    public function testTheOwnerOpensADispute(int $page): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $vote = $this->vote($page);

        $answer = $this->submit($vote);

        self::assertSame(200, $answer->get_status(), (string) json_encode($answer->get_data()));
        $id  = $answer->get_data()['data']['dispute_id'];
        $row = $wpdb->get_row('SELECT vote_id, page_id, reporter_id, voter_id, reason, status FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$id}", ARRAY_A);
        self::assertSame(
            ['vote_id' => (string) $vote, 'page_id' => (string) $page, 'reporter_id' => (string) self::VIEWER, 'voter_id' => (string) self::WRITER, 'reason' => 'Why this downvote is unfair', 'status' => 'reviewing'],
            array_map('strval', (array) $row)
        );
        self::assertSame('open', $wpdb->get_var('SELECT status FROM `' . TableRegistry::polls() . "` WHERE subject_type = 'dispute' AND subject_id = {$id}"));
        self::assertSame(
            [[$id, self::WRITER, $page]],
            array_column(array_filter($GLOBALS['bcc_scheduled'], static fn (array $job): bool => $job['hook'] === 'bcc_disputes_email_voter_opened'), 'args')
        );
        self::assertTrue($this->disputable($page)->get_data()['data'][0]['already_disputed']);
    }

    /** @return array<string, array{int, array<string, int>, int, string}> */
    public static function refusedDisputes(): array
    {
        return [
            'somebody else\'s page'    => [self::PAGE, [], 403, 'not_page_owner'],
            'somebody else\'s profile' => [MemberSelfPageService::ID_BASE + self::OPEN_MEMBER, [], 403, 'not_page_owner'],
            'an upvote'                => [self::OWN, ['vote_type' => 1], 400, 'upvote_not_disputable'],
            'a downvote taken back'    => [self::OWN, ['status' => 0], 404, 'vote_not_found'],
        ];
    }

    /** @param array<string, int> $vote */
    #[DataProvider('refusedDisputes')]
    public function testARefusedDisputeLeavesNothingBehind(int $page, array $vote, int $status, string $code): void
    {
        $this->assertNoDispute($this->vote($page, $vote), $status, $code);
    }

    private function assertNoDispute(int $vote, int $status, string $code): void
    {
        $answer = $this->submit($vote);

        self::assertSame([$status, $code], [$answer->get_status(), $answer->get_data()['error']['code']]);
        self::assertSame('0', (string) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . DisputeRepository::disputes_table() . '`'));
        self::assertSame([], $GLOBALS['bcc_scheduled']);
    }

    #[DataProvider('ownPages')]
    public function testADownvoteThatDoesNotCountCannotBeDisputed(int $page): void
    {
        $vote = $this->vote($page);
        $this->hideVote($vote);

        $this->assertNoDispute($vote, 410, 'vote_no_longer_active');
    }

    /** The writer changes the review after the checks, right before the dispute locks it. */
    #[TestWith([1])]
    #[TestWith([0])]
    public function testADownvoteChangedInTheLastMomentIsNotDisputed(int $type): void
    {
        $vote  = $this->vote(self::OWN);
        $votes = new class ('UPDATE `' . TableRegistry::votes() . "` SET vote_type = {$type} WHERE id = {$vote}") extends VoteRepository {
            public function __construct(private readonly string $change)
            {
                parent::__construct();
            }

            public function lockActiveForDispute(int $voteId, bool $downvote = false): bool
            {
                $writer = new \mysqli(
                    getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
                    getenv('BCC_TEST_DB_USER') ?: 'root',
                    getenv('BCC_TEST_DB_PASS') ?: 'root',
                    getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
                    (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
                );
                TestCase::assertTrue($writer->query($this->change), $writer->error);
                $writer->close();

                return parent::lockActiveForDispute($voteId, $downvote);
            }
        };
        $cache = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $cache->setValue(null, ['bcc.resolve.trust_read_service' => new TrustReadService($votes)] + (array) $cache->getValue());

        $this->assertNoDispute($vote, 410, 'vote_no_longer_active');
        self::assertSame((string) $type, (string) $GLOBALS['wpdb']->get_var('SELECT vote_type FROM `' . TableRegistry::votes() . "` WHERE id = {$vote}"), 'control: it was changed');
    }

    public function testADownvoteThatCannotBeCheckedIsNotDisputed(): void
    {
        $vote = $this->vote(self::OWN);
        $GLOBALS['wpdb']->failQueriesMatching = '/SELECT v\.explanation, v\.reason/';

        $this->assertNoDispute($vote, 503, 'db_transient');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
    }

    // ── what stops a dispute, said before anything is written ────────────

    /** The card's answer and the refusal of the click are the same limits. */
    #[DataProvider('ownPages')]
    public function testThreeDisputesInThirtyDaysAreTheLimit(int $page): void
    {
        $free = $this->vote($page);
        foreach ([1, 12, 29] as $days) {
            $this->filed($this->dispute($page, 1, status: 'rejected'), $days);
        }
        $this->filed($this->dispute($page, 1, status: 'rejected'), 31);
        $this->filed($this->dispute(self::PAGE, 1), 2);

        self::assertSame(
            ['reason_code' => 'dispute_limit_reached', 'next_action_at' => $this->filedAt(29, '+30 days +1 second')],
            DisputeRepository::openingRefusal($page, self::VIEWER)
        );
        self::assertSame('dispute_limit_reached', $this->submit($free)->get_data()['error']['code']);

        // Four of them: two have to leave the window, not one.
        $this->filed($this->dispute($page, 1, status: 'rejected'), 5);
        self::assertSame($this->filedAt(12, '+30 days +1 second'), DisputeRepository::openingRefusal($page, self::VIEWER)['next_action_at'] ?? null);

        // The oldest two are out of the window.
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET created_at = '2026-01-01 00:00:00' WHERE created_at < '" . $this->filedAt(11) . "'");
        self::assertNull(DisputeRepository::openingRefusal($page, self::VIEWER));
        self::assertSame(200, $this->submit($free)->get_status());
    }

    #[DataProvider('ownPages')]
    public function testFiveOpenDisputesOfOneMemberAreTheLimit(int $page): void
    {
        $free  = $this->vote($page);
        $mine  = [];
        for ($i = 0; $i < 5; $i++) {
            $mine[] = $this->dispute(self::PAGE, 1, filer: self::VIEWER, status: $i === 0 ? 'awaiting_staff' : 'reviewing');
        }
        $this->dispute($page, 1, status: 'rejected');

        self::assertSame(['reason_code' => 'reporter_limit_reached', 'next_action_at' => null], DisputeRepository::openingRefusal($page, self::VIEWER));
        self::assertSame('reporter_limit_reached', $this->submit($free)->get_data()['error']['code']);

        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'rejected' WHERE id = {$mine[0]}");
        self::assertNull(DisputeRepository::openingRefusal($page, self::VIEWER));
        self::assertSame(200, $this->submit($free)->get_status());
    }

    #[DataProvider('ownPages')]
    public function testWhenEveryDownvoteHasADisputeThatIsSaidFirst(int $page): void
    {
        self::assertSame('no_contestable_downvote', DisputeRepository::openingRefusal($page, self::VIEWER)['reason_code'] ?? null);

        foreach (['reviewing', 'awaiting_staff', 'accepted'] as $status) {
            $this->filed($last = $this->dispute($page, 1, status: $status), 1);
        }
        // Accepted without staff, as before they confirmed results: that downvote can be disputed.
        self::assertSame([false, true, true], array_column($this->disputable($page)->get_data()['data'], 'already_disputed'));

        $this->insert(DisputeDecisionRepository::decisions_table(), [
            'dispute_id' => $last, 'decided_by' => self::FILER, 'decided_at' => $this->filedAt(0),
            'decision' => 'accepted', 'vote_outcome' => 'passed',
        ]);
        self::assertSame(['reason_code' => 'already_disputed', 'next_action_at' => null], DisputeRepository::openingRefusal($page, self::VIEWER));
        self::assertSame([true, true, true], array_column($this->disputable($page)->get_data()['data'], 'already_disputed'), 'as the list says');

        // Rejected: this downvote can be disputed again.
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'rejected', created_at = '2026-01-01 00:00:00' WHERE status = 'reviewing'");
        self::assertNull(DisputeRepository::openingRefusal($page, self::VIEWER));
        self::assertSame([true, true, false], array_column($this->disputable($page)->get_data()['data'], 'already_disputed'));
    }

    /** Everything at once: one reason goes, the next one shows. */
    public function testTheReasonsHaveAFixedOrder(): void
    {
        $wpdb   = $GLOBALS['wpdb'];
        $table  = DisputeRepository::disputes_table();
        $reason = static fn (): ?string => DisputeRepository::openingRefusal(self::OWN, self::VIEWER)['reason_code'] ?? null;
        for ($i = 0; $i < 5; $i++) {
            $this->filed($this->dispute(self::OWN, 1, filer: self::VIEWER, vote: ['status' => 0]), 1);
        }

        self::assertSame('no_contestable_downvote', $reason());

        $wpdb->query('UPDATE `' . TableRegistry::votes() . '` SET status = 1');
        self::assertSame('already_disputed', $reason());

        $free = $this->vote(self::OWN);
        self::assertSame('reporter_limit_reached', $reason());
        self::assertSame('reporter_limit_reached', $this->submit($free)->get_data()['error']['code'], 'the click says the same');

        $wpdb->query("UPDATE `{$table}` SET status = 'rejected'");
        self::assertSame('dispute_limit_reached', $reason());
        self::assertSame('dispute_limit_reached', $this->submit($free)->get_data()['error']['code']);

        $wpdb->query("UPDATE `{$table}` SET created_at = '2026-01-01 00:00:00'");
        self::assertNull($reason());
    }

    public function testWhatStopsADisputeIsOneReadAndAFailureIsNotAnAnswer(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->vote(self::OWN);
        DisputeRepository::openingRefusal(self::OWN, self::VIEWER); // table checks are remembered from here on
        $wpdb->resetQueryCount();
        DisputeRepository::openingRefusal(self::OWN, self::VIEWER);
        self::assertSame(1, $wpdb->queryCount);

        $wpdb->failQueriesMatching = '/AS open_by_member/';
        $this->expectException(RepositoryReadFailure::class);
        DisputeRepository::openingRefusal(self::OWN, self::VIEWER);
    }

    private function filed(int $disputeId, int $daysAgo): void
    {
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET created_at = '" . $this->filedAt($daysAgo) . "' WHERE id = {$disputeId}");
    }

    private function filedAt(int $daysAgo, string $plus = '+0 days'): string
    {
        $this->now ??= time();

        return gmdate('Y-m-d H:i:s', (int) strtotime($plus, $this->now - $daysAgo * 86400));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param array<string, int> $query */
    private function disputable(int $page, array $query = []): \WP_REST_Response
    {
        $GLOBALS['__bcc_test_object_cache'] = [];

        return (new DisputeController())->list_votes(new \WP_REST_Request(['page_id' => $page] + $query));
    }

    /** @return array{string, string} */
    private function totals(\WP_REST_Response $response): array
    {
        return [$response->get_headers()['X-WP-Total'], $response->get_headers()['X-WP-TotalPages']];
    }

    private function submit(int $voteId): \WP_REST_Response
    {
        $this->forgetThrottle();

        return (new DisputeController())->submit(new \WP_REST_Request(['vote_id' => $voteId, 'reason' => 'Why this downvote is unfair']));
    }

    private function votes(): DisputeVoteService
    {
        return DisputesPlugin::instance()->disputeVoteService();
    }

    /** @return array<string, mixed> */
    private function room(?string $cursor = null, int $limit = 20): array
    {
        return DisputesPlugin::instance()->disputeRoomService()->forMember(self::VIEWER, $cursor, $limit);
    }

    private function countReads(): int
    {
        $GLOBALS['__bcc_test_object_cache'] = [];
        (new \ReflectionProperty(\BCC\Trust\Core\Services\PageOwnerResolver::class, 'ownerCache'))->setValue(null, []);
        $GLOBALS['wpdb']->resetQueryCount();
        $this->room();
        return $GLOBALS['wpdb']->queryCount;
    }

    private function refusal(string $method, int $id): DisputeVoteException
    {
        try {
            $method === 'castOrChange'
                ? $this->votes()->castOrChange($id, self::VIEWER, 'uphold')
                : $this->votes()->$method($id, self::VIEWER);
        } catch (DisputeVoteException $refusal) {
            return $refusal;
        }
        self::fail("{$method} must be refused");
    }

    /** @param array<string, int|string|null> $vote */
    private function vote(int $page, array $vote = []): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert(TableRegistry::votes(), $vote + [
            'voter_user_id' => self::WRITER, 'page_id' => $page, 'vote_type' => -1, 'status' => 1,
            'weight' => 2.0, 'vested_weight' => 1.0, // it counts for the second
            'reason' => 'downtime', 'explanation' => 'It was down for a week.', 'created_at' => '2026-01-01 00:00:00',
            'category_id' => (int) $wpdb->get_var('SELECT COALESCE(MAX(id), 0) + 1 FROM `' . TableRegistry::votes() . '`'),
        ]);

        return (int) $wpdb->insert_id;
    }

    /**
     * @param array<string, int|string>      $vote
     * @param array<string, string>          $poll
     */
    private function dispute(int $page, int $endsInDays, int $filer = self::FILER, int $writer = self::WRITER, string $status = 'reviewing', array $vote = [], array $poll = []): int
    {
        $wpdb   = $GLOBALS['wpdb'];
        $voteId = $this->vote($page, $vote + ['voter_user_id' => $writer]);
        $this->insert(DisputeRepository::disputes_table(), [
            'vote_id' => $voteId, 'page_id' => $page, 'reporter_id' => $filer, 'voter_id' => $writer,
            'reason' => 'Why it is unfair', 'evidence_url' => 'https://example.test/proof', 'status' => $status, 'created_at' => '2026-01-01 00:00:00',
        ]);
        $id = (int) $wpdb->insert_id;
        $this->insert(TableRegistry::polls(), $poll + [
            'poll_type' => 'dispute', 'subject_type' => 'dispute', 'subject_id' => $id, 'status' => 'open',
            'opened_at' => '2026-01-01 00:00:00', 'binding_earliest_at' => '2026-01-08 00:00:00',
            'expires_at' => gmdate('Y-m-d 12:00:00', time() + $endsInDays * 86400),
        ]);

        return $id;
    }

    private function ballot(int $disputeId, int $user, string $choice, string $status = 'active'): void
    {
        $this->insert(TableRegistry::ballots(), [
            'poll_id' => (int) $GLOBALS['wpdb']->get_var('SELECT id FROM `' . TableRegistry::polls() . "` WHERE subject_id = {$disputeId}"),
            'voter_user_id' => $user, 'choice' => $choice, 'status' => $status,
            'maturity' => 1.0, 'rank_multiplier' => 1.0, 'trust_multiplier' => 1.0, 'trust_score' => 50.0, 'fraud_discount' => 1.0,
            'effective_weight' => 1.0, 'counted_weight' => 1.0, 'counted' => $status === 'active' ? 1 : 0,
            'cast_at' => '2026-01-02 00:00:00', 'last_action_at' => '2026-01-02 00:00:00',
        ]);
    }

    /** Staff hide the review the dispute is about. */
    private function hideReview(int $disputeId): void
    {
        $this->hideVote((int) $GLOBALS['wpdb']->get_var('SELECT vote_id FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$disputeId}"));
    }

    private function hideVote(int $vote): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->posts, ['ID' => self::HIDDEN_POST, 'post_type' => 'peepso-post', 'post_status' => 'publish']);
        $this->insert($wpdb->postmeta, ['post_id' => self::HIDDEN_POST, 'meta_key' => '_bcc_activity_module', 'meta_value' => 'review']);
        $this->insert($wpdb->postmeta, ['post_id' => self::HIDDEN_POST, 'meta_key' => '_bcc_activity_sidecar_id', 'meta_value' => (string) $vote]);
        $this->insert($wpdb->prefix . 'peepso_activities', ['act_id' => self::HIDDEN_ACT, 'act_module_id' => '202', 'act_external_id' => self::HIDDEN_POST, 'act_owner_id' => self::WRITER]);
        $this->insert($wpdb->prefix . 'bcc_hidden_activities', ['act_id' => self::HIDDEN_ACT, 'reason_code' => 'admin_action']);
    }

    /**
     * @param list<string> $privacy
     * @param list<string> $types
     */
    private function page(int $id, array $privacy, string $status = 'publish', int $owner = self::FILER, array $types = ['validator']): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->posts, [
            'ID' => $id, 'post_author' => $owner, 'post_title' => "Page {$id}", 'post_name' => "page-{$id}", 'post_type' => 'peepso-page', 'post_status' => $status,
        ]);
        foreach ($types as $type) {
            $this->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => $type]);
        }
        foreach ($privacy as $value) {
            $this->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => 'peepso_page_privacy', 'meta_value' => $value]);
        }
        $this->insert($wpdb->prefix . 'peepso_page_members', ['pm_user_id' => $owner, 'pm_page_id' => $id, 'pm_user_status' => 'member_owner']);
    }

    private function mayVote(int $user): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert(TableRegistry::rankState(), ['user_id' => $user, 'rank_slug' => 'apprentice', 'apprentice_awarded_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert(TableRegistry::scores(), ['page_id' => MemberSelfPageService::selfPageId($user), 'category_id' => 0, 'page_owner_id' => $user, 'attestation_bonus' => 4.0]);
        self::assertNotFalse($wpdb->query('UPDATE `' . TableRegistry::scores() . '` SET total_score = ' . TrustScoreService::formulaSql() . " WHERE page_owner_id = {$user}"), $wpdb->last_error);
    }

    /** @param array<string, float|int|string|null> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->insert($table, $row), $table . ': ' . $GLOBALS['wpdb']->last_error);
    }

    /** One dispute a minute is not what these tests are about. */
    private function forgetThrottle(): void
    {
        $GLOBALS['wpdb']->query("DELETE FROM `{$GLOBALS['wpdb']->options}` WHERE option_name LIKE '\\\\_transient\\\\_%bcc\\\\_rl\\\\_%'");
    }

    private function purge(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $users = implode(',', self::USERS);
        foreach ([
            [$wpdb->posts, 'ID BETWEEN 961100 AND 961199'],
            [$wpdb->postmeta, 'post_id BETWEEN 961100 AND 961199'],
            [$wpdb->prefix . 'peepso_page_members', 'pm_page_id BETWEEN 961100 AND 961199'],
            [$wpdb->prefix . 'peepso_activities', 'act_id = ' . self::HIDDEN_ACT],
            [$wpdb->prefix . 'bcc_hidden_activities', 'act_id = ' . self::HIDDEN_ACT],
            [$wpdb->users, "ID IN ({$users})"],
            [$wpdb->usermeta, "user_id IN ({$users})"],
            [TableRegistry::votes(), "voter_user_id IN ({$users})"],
            [TableRegistry::activity(), "user_id IN ({$users})"],
            [TableRegistry::rankState(), "user_id IN ({$users})"],
            [TableRegistry::scores(), "page_owner_id IN ({$users})"],
        ] as [$table, $where]) {
            $wpdb->query("DELETE FROM `{$table}` WHERE {$where}");
        }
        $this->forgetThrottle();
        self::assertSame('', $wpdb->last_error);
    }
}
