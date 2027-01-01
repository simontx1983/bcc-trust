<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\DTO\VoteEligibilityCacheEntry;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\Vote\VoteEligibilityChecker;
use BCC\Trust\Core\Services\Vote\VoteWriter;
use BCC\Trust\Core\Services\VoteService;
use BCC\Trust\Core\Services\VotingPoints;
use BCC\Trust\Core\ValueObjects\VoteWeight;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Services\DisputeVoteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A disputed review is locked. Its writer can still delete it: that ends the
 * dispute, and they wait 30 days before a new review of the same page.
 *
 * Every rule is asked of the early check and of the write itself.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(VoteService::class)]
#[CoversClass(VoteEligibilityChecker::class)]
#[CoversClass(VoteWriter::class)]
#[CoversClass(DisputeRepository::class)]
#[CoversClass(DisputeVoteService::class)]
final class DisputedReviewIntegrationTest extends TestCase
{
    private const WRITER = 7401;
    private const OWNER  = 7402;
    private const OTHER  = 7403;
    private const PAGE   = 740200;

    private int $page;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["bcc_actions"][] = $hook; }');
        }
        if (!function_exists('get_post')) {
            eval('function get_post($post = null) { return null; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []) { return 1; }');
        }
        foreach (['BCC\\Trust\\Core\\Security', 'BCC\\Trust\\Core\\Services'] as $ns) {
            if (!function_exists($ns . '\\get_current_user_id')) {
                eval('namespace ' . $ns . '; function get_current_user_id(): int { return ' . self::WRITER . '; }');
            }
        }
        foreach (['DB_NAME' => (string) $wpdb->get_var('SELECT DATABASE()'), 'BCC_DISPUTES_MAX_PER_PAGE' => 3, 'BCC_DISPUTES_REPORTER_MAX_ACTIVE' => 5] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        $GLOBALS['bcc_actions']             = [];
        $GLOBALS['bcc_itest_current_user']  = self::WRITER;
        $GLOBALS['__bcc_test_object_cache'] = [];

        DisputeRepository::install();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-polls.php';
        \bcc_trust_create_polls_table();
        self::assertSame('', $wpdb->last_error);
        foreach ([TableRegistry::votes(), TableRegistry::scores(), TableRegistry::userInfo(), TableRegistry::scoreVelocity(), TableRegistry::polls(),
            DisputeRepository::disputes_table(), DisputeDecisionRepository::decisions_table()] as $table) {
            self::assertNotFalse($wpdb->query("TRUNCATE TABLE `{$table}`"), $wpdb->last_error);
        }
        $this->insert(TableRegistry::userInfo(), ['user_id' => self::WRITER, 'user_login' => 'writer', 'user_email' => 'writer@example.test', 'display_name' => 'Writer']);
        $this->target(MemberSelfPageService::ID_BASE + self::OWNER);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        unset($GLOBALS['bcc_itest_current_user']);
    }

    // ── locked while it is disputed ──────────────────────────────────────

    /** @return array<string, array{string, int, int}> status, the review's grade, the new grade */
    public static function changes(): array
    {
        $all = [];
        foreach (['reviewing', 'awaiting_staff'] as $status) {
            foreach (['up' => 1, 'down' => -1] as $new => $type) {
                $all["{$status}, to {$new}"] = [$status, -1, $type];
            }
        }
        return $all + ['an old upvote' => ['reviewing', 1, -1]];
    }

    #[DataProvider('changes')]
    public function testADisputedReviewCannotBeChanged(string $status, int $old, int $new): void
    {
        $this->cast($old);
        $this->dispute($status);
        $before = $this->everything();

        $this->assertRefused('review_disputed', $new);
        self::assertSame($before, $this->everything(), 'nothing was written');
    }

    /** The review was deleted before this rule existed, and its dispute still runs. */
    public function testAReviewDeletedEarlierCannotBeWrittenAgainWhileItsDisputeIsOpen(): void
    {
        $this->cast(-1);
        $this->dispute('reviewing');
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::votes() . '` SET status = 0');

        $this->assertRefused('review_disputed', -1);
        $this->assertRefused('review_disputed', 1);
    }

    public function testAnotherPageAndAnotherMemberAreNotAffected(): void
    {
        $this->dispute('reviewing', ['voter_id' => self::OTHER]);
        $this->dispute('reviewing', ['page_id' => 999999, 'vote_id' => 2]);

        $this->cast(-1);
        self::assertSame([[-1, 1]], $this->votes());
    }

    // ── deleting it ──────────────────────────────────────────────────────

    /** @return array<string, array{int}> */
    public static function targets(): array
    {
        return ['a member' => [MemberSelfPageService::ID_BASE + self::OWNER], 'a page' => [self::PAGE]];
    }

    #[DataProvider('targets')]
    public function testDeletingItEndsTheDisputeAndStartsTheWait(int $page): void
    {
        $this->target($page);
        $this->cast(-1);
        $id = $this->dispute('reviewing');
        $this->poll($id, 'open');

        $this->deleteReview();

        self::assertSame([[-1, 0]], $this->votes());
        $row = $this->row($id);
        self::assertSame('dismissed', $row->status);
        self::assertNotNull($row->resolved_at);
        self::assertSame($row->resolved_at, $row->review_deleted_at);
        self::assertSame(['closed', 'inconclusive'], $this->pollState($id));
        self::assertNotContains('bcc_trust_poll_closed', $GLOBALS['bcc_actions'], 'nothing goes to staff');

        // Every grade waits, for 30 days from the deletion.
        $until = gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($row->review_deleted_at . ' UTC +30 days'));
        foreach ([1, -1] as $type) {
            self::assertSame($until, $this->assertRefused('review_wait', $type)->nextActionAt);
        }
        $this->ago($id, '30 DAY - INTERVAL 5 SECOND');
        $this->assertRefused('review_wait', 1);

        $this->ago($id, '30 DAY');
        $this->gates(-1);
        $this->cast(-1);
        self::assertSame([[-1, 1]], $this->votes());
    }

    public function testTheWriterHasToKnowFirst(): void
    {
        $this->cast(-1);
        $id = $this->dispute('awaiting_staff');
        $this->poll($id, 'closed');
        $before = $this->everything();

        try {
            $this->service()->removePageVote($this->page);
            self::fail('the deletion must ask first');
        } catch (VoteEligibilityException $question) {
            self::assertSame(VoteEligibilityException::DELETION_ENDS_DISPUTE, $question->getCode());
            self::assertSame('review_disputed', $question->reason());
        }
        self::assertSame($before, $this->everything());

        $this->deleteReview();
        self::assertSame('dismissed', $this->row($id)->status);
    }

    /** @return array<string, array{bool, string|null}> end_dispute as sent, an earlier dispute */
    public static function deletionsWithoutAnOpenDispute(): array
    {
        return [
            'an ended one'                        => [false, 'rejected'],
            'an ended one, end_dispute sent'      => [true, 'rejected'],
            'never disputed'                      => [false, null],
            'never disputed, end_dispute sent'    => [true, null],
        ];
    }

    #[DataProvider('deletionsWithoutAnOpenDispute')]
    public function testAReviewWithoutAnOpenDisputeIsDeletedAsBefore(bool $endDispute, ?string $earlier): void
    {
        $this->cast(-1);
        $id = $this->dispute($earlier ?? 'reviewing', $earlier === null ? ['voter_id' => self::OTHER] : []);
        $earlier ??= 'reviewing'; // another member's, which must stay open

        $this->service()->removePageVote($this->page, $endDispute);

        self::assertSame([[-1, 0]], $this->votes());
        self::assertSame([$earlier, null], [$this->row($id)->status, $this->row($id)->review_deleted_at]);
        $this->cast(-1);
        self::assertSame([[-1, 1]], $this->votes(), 'and nobody waits');
    }

    /** @return array<string, array{string}> */
    public static function brokenSteps(): array
    {
        return [
            'reading the disputes' => ['/^SELECT id, status FROM .*bcc_disputes/s'],
            'ending the dispute'   => ['/^UPDATE .*bcc_disputes/s'],
            'closing the vote'     => ['/^UPDATE .*bcc_trust_polls/s'],
        ];
    }

    #[DataProvider('brokenSteps')]
    public function testAStepThatFailsLeavesTheReviewAndTheDispute(string $pattern): void
    {
        $this->cast(-1);
        $this->poll($this->dispute('reviewing'), 'open');
        $before = $this->everything();
        $GLOBALS['wpdb']->failQueriesMatching = $pattern;

        try {
            $this->deleteReview();
            self::fail('the deletion went on');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(VoteEligibilityException::class, $e);
        }

        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame($before, $this->everything());
    }

    // ── staff have decided, and it is not carried out yet ────────────────

    public function testAStoredDecisionStandsAndTheWriterStillWaits(): void
    {
        $this->cast(-1);
        $id = $this->dispute('awaiting_staff');
        $this->decision($id);

        $this->deleteReview();

        $row = $this->row($id);
        self::assertSame(['awaiting_staff', null], [$row->status, $row->resolved_at], 'still to be carried out');
        self::assertNotNull($row->review_deleted_at);
        $this->assertRefused('review_wait', 1);

        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'accepted'");
        $this->assertRefused('review_wait', 1);
        $this->assertRefused('downvote_after_dispute', -1);
    }

    /** The decision is being stored: the deletion waits for it, and then leaves it alone. */
    #[DataProvider('isolationLevels')]
    public function testADeletionWaitsForADecisionThatIsBeingStored(string $level): void
    {
        $GLOBALS['wpdb']->query("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        $GLOBALS['wpdb']->query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->cast(-1);
        $id   = $this->dispute('awaiting_staff');
        $peer = $this->peer();
        self::assertTrue($peer->query('START TRANSACTION'));
        self::assertNotFalse($peer->query('SELECT id FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$id} FOR UPDATE"));
        self::assertTrue($peer->query($this->decisionSql($id)), $peer->error);

        try {
            $this->deleteReview();
            self::fail('the deletion must wait for the open decision');
        } catch (\Throwable $e) {
            self::assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        self::assertSame([[-1, 1]], $this->votes());
        self::assertTrue($peer->query('COMMIT'));

        $this->deleteReview();
        self::assertSame('awaiting_staff', $this->row($id)->status);
    }

    /** The other order: the deletion runs, so the decision waits and then finds the dispute ended. */
    #[DataProvider('isolationLevels')]
    public function testADecisionWaitsForADeletionThatIsRunning(string $level): void
    {
        $GLOBALS['wpdb']->query("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        $this->cast(-1);
        $id   = $this->dispute('awaiting_staff');
        $peer = $this->peer();
        $peer->query('SET SESSION innodb_lock_wait_timeout = 1');
        $lock = 'SELECT status FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$id} FOR UPDATE";

        TransactionManager::run(function () use ($peer, $lock): bool {
            self::assertCount(1, DisputeRepository::lockOpenAboutReviewOf(self::WRITER, $this->page));
            self::assertFalse($peer->query($lock), 'the decision must wait for the deletion');
            self::assertSame(1205, $peer->errno, $peer->error);
            return true;
        });

        $this->deleteReview();
        $after = $peer->query($lock);
        self::assertInstanceOf(\mysqli_result::class, $after);
        self::assertSame('dismissed', $after->fetch_row()[0], 'which staff are told is already closed');
    }

    /** @return array<string, array{string}> production runs the first, a plain MySQL server the second */
    public static function isolationLevels(): array
    {
        return ['read committed' => ['READ COMMITTED'], 'repeatable read' => ['REPEATABLE READ']];
    }

    /**
     * A dispute opened after the first look, while the vote rows were not
     * locked yet, ends too. As production runs it, like the test below.
     */
    public function testADisputeOpenedInTheLastMomentIsNotMissed(): void
    {
        $this->cast(-1);
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $svc  = $this->service(new class ($this->peer(), $this->disputeSql()) extends VoteRepository {
            public function __construct(private readonly \mysqli $peer, private readonly string $sql)
            {
                parent::__construct();
            }

            public function lockAllForUpdate(int $voterId, int $pageId): array
            {
                TestCase::assertTrue($this->peer->query($this->sql), $this->peer->error);
                return parent::lockAllForUpdate($voterId, $pageId);
            }
        });

        try {
            $svc->removePageVote($this->page);
            self::fail('the writer has to know first');
        } catch (VoteEligibilityException $question) {
            self::assertSame(VoteEligibilityException::DELETION_ENDS_DISPUTE, $question->getCode());
        }
        self::assertSame([[-1, 1]], $this->votes());
        self::assertSame('reviewing', $wpdb->get_var('SELECT status FROM `' . DisputeRepository::disputes_table() . '`'));
    }

    /** @return array<string, array{int}> */
    public static function grades(): array
    {
        return ['the same grade' => [-1], 'the other grade' => [1]];
    }

    /**
     * The same moment for a write: the dispute comes after the first look,
     * before the vote row is locked. As production runs it: with REPEATABLE
     * READ the first look already makes the new dispute wait.
     */
    #[DataProvider('grades')]
    public function testAWriteDoesNotMissADisputeOpenedInTheLastMoment(int $type): void
    {
        $this->write(-1, 'the disputed text');
        $before = $this->votesTable();
        $GLOBALS['wpdb']->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $votes = new class ($this->peer(), $this->disputeSql()) extends VoteRepository {
            public function __construct(private readonly \mysqli $peer, private readonly string $sql)
            {
                parent::__construct();
            }

            public function upsertRaw(array $data, bool $membersOnly = false): array
            {
                TestCase::assertTrue($this->peer->query($this->sql), $this->peer->error);
                return parent::upsertRaw($data, $membersOnly);
            }
        };

        try {
            $this->write($type, 'another text', $votes);
            self::fail('the review is disputed');
        } catch (VoteEligibilityException $refusal) {
            self::assertSame('review_disputed', $refusal->reason());
        }
        self::assertSame($before, $this->votesTable(), 'neither the grade nor the text');
    }

    /** The other order: once the row is locked, the dispute waits, and is about the finished review. */
    public function testADisputeOpenedDuringAWriteIsAboutTheFinishedReview(): void
    {
        $this->write(-1, 'first text');
        $peer = $this->peer();
        $peer->query('SET SESSION innodb_lock_wait_timeout = 1');
        $lock  = 'SELECT explanation FROM `' . TableRegistry::votes() . '` WHERE id = ' . $this->voteId() . ' AND status = 1 FOR UPDATE';
        $votes = new class ($peer, $lock) extends VoteRepository {
            public function __construct(private readonly \mysqli $peer, private readonly string $lock)
            {
                parent::__construct();
            }

            public function setExplanation(int $voteId, string $explanation): int
            {
                // createDispute() locks the vote row like this before it stores the dispute.
                TestCase::assertFalse($this->peer->query($this->lock), 'it has to wait before the text is stored');
                $rows = parent::setExplanation($voteId, $explanation);
                TestCase::assertFalse($this->peer->query($this->lock), 'and until the write is over');
                return $rows;
            }
        };

        $this->write(-1, 'second text', $votes);

        $seen = $peer->query($lock);
        self::assertInstanceOf(\mysqli_result::class, $seen);
        self::assertSame('second text', $seen->fetch_row()[0]);
    }

    public function testATextThatCouldNotBeStoredLeavesNoHalfReview(): void
    {
        $this->write(-1, 'first text');
        $before                               = $this->everything();
        $GLOBALS['wpdb']->failQueriesMatching = '/SET `explanation`=/';

        try {
            $this->write(1, 'second text');
            self::fail('a text that was not stored must not pass for one that was');
        } catch (RepositoryException) {
            $GLOBALS['wpdb']->clearFaultInjection();
            self::assertSame($before, $this->everything());
        }
    }

    // ── the owner ────────────────────────────────────────────────────────

    public function testItDoesNotUseUpOneOfTheOwnersThree(): void
    {
        $this->cast(-1);
        foreach ([2, 3] as $vote) {
            $this->dispute('rejected', ['vote_id' => $vote, 'voter_id' => self::OTHER, 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        $id = $this->dispute('reviewing', ['created_at' => gmdate('Y-m-d H:i:s')]);
        $this->deleteReview();
        $this->ago($id, '31 DAY');
        $this->cast(-1);

        self::assertNull(DisputeRepository::openingRefusal($this->page, self::OWNER));
        self::assertSame([], DisputeRepository::getDisputedVoteIds([$this->voteId()]), 'the new downvote can be disputed');

        $this->dispute('rejected', ['vote_id' => 4, 'voter_id' => self::OTHER, 'created_at' => gmdate('Y-m-d H:i:s')]);
        self::assertSame('dispute_limit_reached', DisputeRepository::openingRefusal($this->page, self::OWNER)['reason_code'] ?? null, 'control');
    }

    public function testTheOwnersListSaysWhyItEnded(): void
    {
        $this->cast(-1);
        $this->dispute('reviewing');
        self::assertFalse(DisputeRepository::getByReporterPaginated(self::OWNER, 10, 0)[0]->review_deleted);

        $this->deleteReview();

        self::assertTrue(DisputeRepository::getByReporterPaginated(self::OWNER, 10, 0)[0]->review_deleted, 'and not the list from before');
    }

    // ── deleted accounts, and the table itself ───────────────────────────

    public function testTheTimeGoesWithTheWritersAccountAndNotWithTheOwners(): void
    {
        $this->cast(-1);
        $id = $this->dispute('reviewing');
        $this->deleteReview();

        self::assertTrue(DisputeRepository::cleanupForDeletedUser(self::OWNER)['committed']);
        self::assertNotNull($this->row($id)->review_deleted_at);
        $this->assertRefused('review_wait', 1);

        self::assertTrue(DisputeRepository::cleanupForDeletedUser(self::WRITER)['committed']);
        self::assertSame(['dismissed', null], [$this->row($id)->status, $this->row($id)->review_deleted_at]);
    }

    /** On a site with open disputes, twice. */
    public function testTheColumnIsAddedOnceAndChangesNoDispute(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $table = DisputeRepository::disputes_table();
        self::assertNotFalse($wpdb->query("ALTER TABLE `{$table}` DROP COLUMN review_deleted_at"), $wpdb->last_error);
        $this->dispute('reviewing');
        $this->dispute('awaiting_staff', ['vote_id' => 2]);
        $before = $wpdb->get_results("SELECT * FROM `{$table}`");
        $add    = new \ReflectionMethod(DisputeRepository::class, 'addDateColumn');

        $add->invoke(null, 'review_deleted_at');
        $add->invoke(null, 'review_deleted_at');

        self::assertSame('', $wpdb->last_error);
        $after = $wpdb->get_results("SELECT * FROM `{$table}`");
        foreach ($after as $row) {
            self::assertNull($row->review_deleted_at);
            unset($row->review_deleted_at);
        }
        self::assertEquals($before, $after);
    }

    // ── what is shown ────────────────────────────────────────────────────

    public function testAFeedAsksOnceForAllCards(): void
    {
        $this->dispute('reviewing');
        $this->dispute('awaiting_staff', ['page_id' => 11, 'vote_id' => 2]);
        $this->dispute('rejected', ['page_id' => 12, 'vote_id' => 3]);
        $this->dispute('reviewing', ['page_id' => 13, 'vote_id' => 4, 'voter_id' => self::OTHER]);

        $found = DisputeRepository::pagesWithOpenDisputeAbout(self::WRITER, [$this->page, 11, 12, 13, 14]);
        sort($found);
        self::assertSame([11, $this->page], $found);

        $feed = $this->feed([
            $this->reviewItem(self::WRITER, 11),
            $this->reviewItem(self::WRITER, 12),
            $this->reviewItem(self::OTHER, 13),
            ['post_kind' => 'status', 'author' => ['id' => self::WRITER], 'body' => ['text' => 'x']],
        ], self::WRITER);
        self::assertSame([true, false, 'absent', 'absent'], array_map(static fn (array $item) => $item['viewer_review_disputed'] ?? 'absent', $feed));

        // Its writer only: not the page's owner, not a visitor.
        foreach ([self::OWNER, 0] as $reader) {
            self::assertSame([$this->reviewItem(self::WRITER, 11)], $this->feed([$this->reviewItem(self::WRITER, 11)], $reader));
        }
    }

    public function testAFeedThatCouldNotAskSaysNothing(): void
    {
        $GLOBALS['wpdb']->query('DROP TABLE `' . DisputeRepository::disputes_table() . '`');
        $items = [$this->reviewItem(self::WRITER, 11)];
        self::assertSame($items, $this->feed($items, self::WRITER));
    }

    public function testTheCardStateIsTheRuleOfTheWrite(): void
    {
        $checker = new VoteEligibilityChecker(new VoteRepository(), new ReputationRepository(), new UserInfoRepository(), new VotingPoints(new ScoreRepository()));
        self::assertSame(['disputed' => false, 'refusal' => null], $checker->ownReviewState(self::WRITER, $this->page));

        $this->cast(-1);
        $id    = $this->dispute('reviewing');
        $state = $checker->ownReviewState(self::WRITER, $this->page);
        self::assertSame([true, 'review_disputed'], [$state['disputed'] ?? null, ($state['refusal'] ?? null)?->reason()]);
        self::assertFalse(DisputeRepository::endedByDeletion($id));

        $this->deleteReview();
        $state = $checker->ownReviewState(self::WRITER, $this->page);
        self::assertSame([false, 'review_wait'], [$state['disputed'] ?? null, ($state['refusal'] ?? null)?->reason()]);
        self::assertTrue(DisputeRepository::endedByDeletion($id));

        $GLOBALS['wpdb']->query('DROP TABLE `' . DisputeRepository::disputes_table() . '`');
        self::assertNull($checker->ownReviewState(self::WRITER, $this->page));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function feed(array $items, int $viewerId): array
    {
        return (new \ReflectionMethod(\BCC\Trust\Core\Services\Feed\FeedHydrationPipeline::class, 'hydrateOwnReviewDisputes'))->invoke(null, $items, $viewerId);
    }

    /** @return array<string, mixed> */
    private function reviewItem(int $authorId, int $pageId): array
    {
        return ['post_kind' => 'review', 'author' => ['id' => $authorId], 'body' => ['page_id' => $pageId]];
    }

    private function target(int $page): void
    {
        $wpdb       = $GLOBALS['wpdb'];
        $this->page = $page;
        $wpdb->query('DELETE FROM `' . TableRegistry::scores() . '`');
        $this->insert(TableRegistry::scores(), [
            'page_id' => $page, 'category_id' => 0, 'page_owner_id' => self::OWNER, 'positive_score' => 2.0, 'vote_count' => 1, 'unique_voters' => 1,
        ]);
        $wpdb->query($wpdb->prepare('UPDATE `' . TableRegistry::scores() . '` SET total_score = ' . TrustScoreService::formulaSql() . ' WHERE page_id = %d', $page));
    }

    private function deleteReview(): void
    {
        $this->service()->removePageVote($this->page, true);
    }

    private function service(?VoteRepository $votes = null): VoteService
    {
        $class = new \ReflectionClass(VoteService::class);
        $svc   = $class->newInstanceWithoutConstructor();
        foreach (['voteRepo' => $votes ?? new VoteRepository(), 'scoreRepo' => new ScoreRepository(), 'attestationRepo' => new AttestationRepository()] as $name => $value) {
            $class->getProperty($name)->setValue($svc, $value);
        }
        return $svc;
    }

    private function assertRefused(string $reason, int $voteType): VoteEligibilityException
    {
        $refusals = [];
        foreach ([fn () => $this->gates($voteType), fn () => $this->cast($voteType)] as $attempt) {
            try {
                $attempt();
                self::fail('the review must be refused');
            } catch (VoteEligibilityException $refusal) {
                self::assertSame($reason, $refusal->reason());
                $refusals[] = $refusal;
            }
        }
        return $refusals[1];
    }

    private function gates(int $voteType): void
    {
        wp_cache_set('eligibility_' . self::WRITER . '_' . $voteType, new VoteEligibilityCacheEntry(is_eligible: true, reason: null), 'bcc_trust', 120);
        $checker = new class (new VoteRepository(), new ReputationRepository(), new UserInfoRepository(), new VotingPoints(new ScoreRepository())) extends VoteEligibilityChecker {
            protected function enforceRateLimit(): void {}
        };
        try {
            (new \ReflectionMethod(VoteEligibilityChecker::class, 'assertVoterGates'))->invoke($checker, self::WRITER, $this->page, $voteType);
        } catch (VoteEligibilityException $refusal) {
            if ($refusal->reason() !== 'points_required') { // another rule, not under test
                throw $refusal;
            }
        }
    }

    private function cast(int $voteType): void
    {
        $this->write($voteType, null);
    }

    private function write(int $voteType, ?string $text, ?VoteRepository $votes = null): void
    {
        (new VoteWriter($votes ?? new VoteRepository(), new ScoreRepository(), new UserInfoRepository()))->write(
            self::WRITER,
            $this->page,
            0,
            self::OWNER,
            $voteType,
            new VoteWeight(0.5, 1.0, [], 0.5, 0.5, 'neutral'),
            (new VoteRepository())->get(self::WRITER, $this->page) === null,
            null,
            explanation: $text
        );
    }

    private function votesTable(): string
    {
        return (string) json_encode($GLOBALS['wpdb']->get_results('SELECT id, vote_type, status, explanation FROM `' . TableRegistry::votes() . '`'));
    }

    /** @param array<string, int|string> $row */
    private function dispute(string $status, array $row = []): int
    {
        $this->insert(DisputeRepository::disputes_table(), $row + [
            'vote_id' => 1, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::WRITER,
            'reason' => 'fixture', 'status' => $status, 'created_at' => '2026-01-01 00:00:00',
        ]);
        return (int) $GLOBALS['wpdb']->insert_id;
    }

    private function disputeSql(): string
    {
        return 'INSERT INTO `' . DisputeRepository::disputes_table() . "` (vote_id, page_id, reporter_id, voter_id, status)
            VALUES (1, {$this->page}, " . self::OWNER . ', ' . self::WRITER . ", 'reviewing')";
    }

    private function decision(int $disputeId): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->query($this->decisionSql($disputeId)), $GLOBALS['wpdb']->last_error);
    }

    private function decisionSql(int $disputeId): string
    {
        return 'INSERT INTO `' . DisputeDecisionRepository::decisions_table() . "` (dispute_id, decided_by, decided_at, decision, vote_outcome)
            VALUES ({$disputeId}, 9, '2026-01-20 00:00:00', 'accepted', 'passed')";
    }

    private function poll(int $disputeId, string $status): void
    {
        $this->insert(TableRegistry::polls(), [
            'poll_type' => 'dispute', 'subject_type' => 'dispute', 'subject_id' => $disputeId, 'status' => $status, 'outcome' => $status === 'open' ? null : 'passed',
            'opened_at' => '2026-01-01 00:00:00', 'binding_earliest_at' => '2026-01-08 00:00:00', 'expires_at' => '2027-12-31 00:00:00',
        ]);
    }

    /** @return array{string, string|null} */
    private function pollState(int $disputeId): array
    {
        $row = $GLOBALS['wpdb']->get_row('SELECT status, outcome FROM `' . TableRegistry::polls() . "` WHERE subject_id = {$disputeId}");
        return [$row->status, $row->outcome];
    }

    private function ago(int $disputeId, string $interval): void
    {
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET review_deleted_at = UTC_TIMESTAMP() - INTERVAL " . str_replace(' - ', ' + ', $interval) . " WHERE id = {$disputeId}");
        self::assertSame('', $GLOBALS['wpdb']->last_error);
    }

    private function row(int $disputeId): object
    {
        $row = $GLOBALS['wpdb']->get_row('SELECT status, resolved_at, review_deleted_at FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$disputeId}");
        self::assertNotNull($row);
        return $row;
    }

    private function voteId(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT id FROM `' . TableRegistry::votes() . '`');
    }

    /** @return list<array{int, int}> type and status of every vote row */
    private function votes(): array
    {
        return array_map(
            static fn (object $row): array => [(int) $row->vote_type, (int) $row->status],
            $GLOBALS['wpdb']->get_results('SELECT vote_type, status FROM `' . TableRegistry::votes() . '` ORDER BY id')
        );
    }

    private function everything(): string
    {
        return (string) json_encode(array_map(
            static fn (string $table): array => $GLOBALS['wpdb']->get_results("SELECT * FROM `{$table}`"),
            [TableRegistry::votes(), TableRegistry::scores(), TableRegistry::polls(), DisputeRepository::disputes_table()]
        ));
    }

    /** @param array<string, int|float|string|null> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->insert($table, $row), $GLOBALS['wpdb']->last_error);
    }

    private function peer(): \mysqli
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $peer = @new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertSame(0, $peer->connect_errno, 'the second connection');
        return $peer;
    }
}
