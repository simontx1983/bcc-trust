<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\DTO\VoteEligibilityCacheEntry;
use BCC\Trust\Core\Exceptions\VoteEligibilityException;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\Vote\VoteEligibilityChecker;
use BCC\Trust\Core\Services\Vote\VoteWriter;
use BCC\Trust\Core\Services\VotingPoints;
use BCC\Trust\Core\ValueObjects\VoteWeight;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * After staff accepted a dispute about their downvote a member can't downvote
 * that page again, whether the dispute removed the downvote or the member had
 * already taken it back. An upvote always stays possible, and it counts only
 * for itself: the removed downvote never comes back.
 *
 * Both checks are run: the early one with the other voter gates, and the one
 * that decides, inside the transaction that writes the vote.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(VoteEligibilityChecker::class)]
#[CoversClass(VoteWriter::class)]
#[CoversClass(VoteRepository::class)]
#[CoversClass(DisputeRepository::class)]
final class DownvoteAfterDisputeIntegrationTest extends TestCase
{
    private const VOTER    = 7301;
    private const OWNER    = 7302;
    private const OTHER    = 7303; // another member, and another member's page
    private const SENTENCE = "You can't downvote this page again. BCC staff decided your earlier downvote was unfair.";

    private int $page;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach (['BCC\\Trust\\Core\\Security', 'BCC\\Trust\\Core\\Services'] as $ns) {
            if (!function_exists($ns . '\\get_current_user_id')) {
                eval('namespace ' . $ns . '; function get_current_user_id(): int { return ' . self::VOTER . '; }');
            }
        }
        $GLOBALS['bcc_itest_current_user']  = self::VOTER;
        $GLOBALS['__bcc_test_object_cache'] = [];
        $_SERVER['REMOTE_ADDR']             = '203.0.113.7';

        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $GLOBALS['wpdb']->get_var('SELECT DATABASE()'));
        }
        DisputeRepository::install();
        self::assertSame('', $wpdb->last_error);
        $wpdb->query("DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_transient\\_bcc\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bcc\\_rl\\_%'");
        foreach ([TableRegistry::votes(), TableRegistry::scores(), TableRegistry::userInfo(), TableRegistry::scoreVelocity(), DisputeRepository::disputes_table(), DisputeDecisionRepository::decisions_table()] as $table) {
            self::assertNotFalse($wpdb->query("TRUNCATE TABLE `{$table}`"), $wpdb->last_error);
        }

        $this->page = MemberSelfPageService::ID_BASE + self::OWNER;
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), [
            'page_id' => $this->page, 'category_id' => 0, 'page_owner_id' => self::OWNER,
            'positive_score' => 2.0, 'vote_count' => 1, 'unique_voters' => 1, // another member's upvote
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::scores() . '` SET total_score = ' . TrustScoreService::formulaSql() . ' WHERE page_id = %d',
            $this->page
        )), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
            'user_id' => self::VOTER, 'user_login' => 'voter', 'user_email' => 'voter@example.test', 'display_name' => 'Voter',
        ]), $wpdb->last_error);
        // Enough points for a downvote, so that only the dispute can refuse it.
        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), [
            'page_id' => MemberSelfPageService::selfPageId(self::VOTER), 'category_id' => 0, 'page_owner_id' => self::VOTER,
            'attestation_bonus' => 3.0, 'total_score' => 53.0,
        ]), $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        unset($GLOBALS['bcc_itest_current_user'], $_SERVER['REMOTE_ADDR']);
    }

    // ── a downvote is refused ────────────────────────────────────────────

    /**
     * What is left of the disputed downvote, and so every way to a new one.
     *
     * @return array<string, array{string}>
     */
    public static function leftovers(): array
    {
        return [
            'the member took it back'         => ['taken back'],
            'its row was deleted since'       => ['no row'],
            'the dispute removed it'          => ['removed'],
            'the member turned it to upvote'  => ['upvote'],
        ];
    }

    #[DataProvider('leftovers')]
    public function testAfterAnAcceptedDisputeADownvoteIsRefused(string $leftover): void
    {
        $this->leaveBehind($leftover);
        $this->dispute('accepted');
        $before = [$this->votes(), $this->score()];

        $this->assertRefused(fn () => $this->gates($this->page, -1));
        $this->assertRefused(fn () => $this->cast($this->page, -1));

        self::assertSame($before, [$this->votes(), $this->score()], 'nothing was written');
    }

    /** The mark on the vote row still refuses when its dispute is not found. */
    public function testARemovedDownvoteStaysRefusedWithoutItsDispute(): void
    {
        $this->leaveBehind('removed');

        $this->assertRefused(fn () => $this->cast($this->page, -1));
    }

    /**
     * Accepted by members alone, before staff confirmed results: nothing is
     * blocked for good. The new downvote counts, and its owner can dispute it.
     */
    #[DataProvider('leftovers')]
    public function testWhatStaffNeverDecidedLeavesTheDownvoteAndTheNextDisputePossible(string $leftover): void
    {
        $this->leaveBehind($leftover);
        $this->dispute('accepted', byStaff: false);

        $this->gates($this->page, -1);
        $this->cast($this->page, -1);

        self::assertSame([[-1, 1]], $this->votes());
        self::assertEqualsWithDelta(0.5, $this->score()['negative'], 0.0001);
        $vote = (int) $GLOBALS['wpdb']->get_var('SELECT id FROM `' . TableRegistry::votes() . '`');
        self::assertSame(1, $vote, 'the row the dispute was about');
        self::assertSame([], DisputeRepository::getDisputedVoteIds([$vote]));
        self::assertNull(DisputeRepository::openingRefusal($this->page, self::OWNER), 'the owner can dispute it');

        // Once staff found one unfair, that stays the answer.
        $this->dispute('accepted');
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->assertRefused(fn () => $this->gates($this->page, -1));
        $this->assertRefused(fn () => $this->cast($this->page, -1));
        self::assertSame([$vote => true], DisputeRepository::getDisputedVoteIds([$vote]));
    }

    public function testARefusalDoesNotUseUpADownvoteOfTheDay(): void
    {
        $this->dispute('accepted');
        for ($i = 0; $i < 5; $i++) {
            $this->assertRefused(fn () => $this->gates($this->page, -1));
        }

        for ($i = 1; $i <= VoteEligibilityChecker::DOWNVOTE_DAILY_CAP; $i++) {
            $this->gates(990000 + $i, -1);
        }
        $this->expectException(VoteEligibilityException::class);
        $this->expectExceptionMessage('Daily downvote limit reached.');
        $this->gates(990099, -1);
    }

    /** @return array<string, array{string, int, int}> status, voter, page owner of the dispute */
    public static function notThisOne(): array
    {
        return [
            'rejected'                => ['rejected', self::VOTER, self::OWNER],
            'no decision'             => ['timeout_no_quorum', self::VOTER, self::OWNER],
            'dismissed'               => ['dismissed', self::VOTER, self::OWNER],
            'another member'          => ['accepted', self::OTHER, self::OWNER],
            'the same, another page'  => ['accepted', self::VOTER, self::OTHER],
        ];
    }

    #[DataProvider('notThisOne')]
    public function testEveryOtherDisputeLeavesTheDownvotePossible(string $status, int $voter, int $owner): void
    {
        $this->leaveBehind('taken back');
        $this->dispute($status, $voter, MemberSelfPageService::ID_BASE + $owner);

        $this->gates($this->page, -1);
        $this->cast($this->page, -1);

        self::assertSame([[-1, 1]], $this->votes());
    }

    // ── an upvote stays possible ─────────────────────────────────────────

    #[DataProvider('leftovers')]
    public function testAnUpvoteStaysPossibleAndCannotBeTurnedIntoADownvote(string $leftover): void
    {
        $this->leaveBehind($leftover);
        $this->dispute('accepted');

        if ($leftover !== 'upvote') {
            $this->gates($this->page, 1);
            $this->cast($this->page, 1);
        }

        self::assertSame([[1, 1]], $this->votes(), 'one active upvote');
        $score = $this->score();
        self::assertEqualsWithDelta(2.5, $score['positive'], 0.0001, 'the upvote counts for itself');
        self::assertEqualsWithDelta(0.0, $score['negative'], 0.0001, 'the old downvote does not come back');
        self::assertSame(2, $score['unique_voters']);

        $this->assertRefused(fn () => $this->gates($this->page, -1));
        $this->assertRefused(fn () => $this->cast($this->page, -1));
        self::assertSame([[1, 1]], $this->votes());
        self::assertSame($score, $this->score());
    }

    /** The text of the removed downvote must not show up under the new upvote. */
    public function testTheUpvoteDoesNotBringTheOldTextBack(): void
    {
        $this->leaveBehind('removed');
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('UPDATE `' . TableRegistry::votes() . "` SET explanation = 'old text', reason = 'spam'");
        $this->dispute('accepted');

        $this->cast($this->page, 1);

        $row = $wpdb->get_row('SELECT explanation, reason FROM `' . TableRegistry::votes() . '`');
        self::assertNull($row->explanation);
        self::assertNull($row->reason);
    }

    /** Nothing about the members' own removal changes for a moderator's. */
    public function testAModeratorsRemovalStillBlocksBoth(): void
    {
        $this->cast($this->page, -1);
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::votes() . '` SET status = ' . VoteRepository::STATUS_MODERATION_REMOVED);

        foreach ([1, -1] as $type) {
            try {
                $this->cast($this->page, $type);
                self::fail('a moderator removed this vote');
            } catch (VoteEligibilityException $refusal) {
                self::assertStringContainsString('removed by moderation', $refusal->getMessage());
            }
        }
    }

    // ── when the check can't run, and two things at once ─────────────────

    public function testAFailedReadNeverLetsAReviewThrough(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/^SELECT d\.status, x\.id AS decision_id/';

        foreach ([
            fn () => $this->gates($this->page, -1), fn () => $this->cast($this->page, -1),
            fn () => $this->gates($this->page, 1), fn () => $this->cast($this->page, 1),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('a check that did not run must not let the review through');
            } catch (RepositoryReadFailure) {
                self::assertSame([], $this->votes());
            }
        }
    }

    public function testADecisionBetweenTheEarlyCheckAndTheWriteStillRefuses(): void
    {
        $id = $this->dispute('rejected');
        $this->decision($id);
        $this->gates($this->page, -1);
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'accepted' WHERE id = {$id}");

        $this->assertRefused(fn () => $this->cast($this->page, -1));
        self::assertSame([], $this->votes());
    }

    /** @return array<string, array{string}> production runs the first, a plain MySQL server the second */
    public static function isolationLevels(): array
    {
        return ['read committed' => ['READ COMMITTED'], 'repeatable read' => ['REPEATABLE READ']];
    }

    /** The other order: once a vote has asked, the decision waits until the vote is written. */
    #[DataProvider('isolationLevels')]
    public function testADecisionWaitsForADownvoteThatIsBeingWritten(string $level): void
    {
        $id   = $this->dispute('awaiting_staff');
        $peer = $this->peerConnection();
        $peer->query('SET SESSION innodb_lock_wait_timeout = 1');
        $GLOBALS['wpdb']->query("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        $accept = 'UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'accepted' WHERE id = {$id}";

        TransactionManager::run(function () use ($peer, $accept): bool {
            DisputeRepository::aboutReviewOf(self::VOTER, $this->page, true);
            self::assertFalse($peer->query($accept), 'the decision must wait for the vote');
            self::assertSame(1205, $peer->errno, $peer->error);
            return true;
        });

        self::assertTrue($peer->query($accept), 'and goes on after it');
    }

    /** The decision's transaction is still open: the downvote waits for it, it doesn't read past it. */
    #[DataProvider('isolationLevels')]
    public function testADownvoteWaitsForADecisionThatIsBeingStored(string $level): void
    {
        $GLOBALS['wpdb']->query("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        $id   = $this->dispute('awaiting_staff');
        $this->decision($id);
        $peer = $this->peerConnection();
        self::assertTrue($peer->query('START TRANSACTION'));
        self::assertTrue($peer->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'accepted' WHERE id = {$id}"));
        $GLOBALS['wpdb']->query('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->cast($this->page, -1);
            self::fail('the downvote must wait for the open decision');
        } catch (\Throwable $e) {
            self::assertStringContainsString('Lock wait timeout', $e->getMessage());
        } finally {
            $peer->query('COMMIT');
        }

        self::assertSame([], $this->votes());
        $this->assertRefused(fn () => $this->cast($this->page, -1));
    }

    public function testTheLockingCheckNeedsATransaction(): void
    {
        $this->expectException(\LogicException::class);
        DisputeRepository::aboutReviewOf(self::VOTER, $this->page, true);
    }

    /** A read that may have been cut off is not a "no". */
    public function testMoreDisputesThanOneReadReturnsRefuses(): void
    {
        $limit = DisputeRepository::VOTER_PAGE_LIMIT;
        for ($i = 1; $i < $limit; $i++) {
            $this->dispute('rejected');
        }
        self::assertFalse(DisputeRepository::aboutReviewOf(self::VOTER, $this->page, false)['accepted']);

        $this->dispute('rejected');
        $this->expectException(RepositoryReadFailure::class);
        DisputeRepository::aboutReviewOf(self::VOTER, $this->page, false);
    }

    // ── the clean-up of old removed votes ────────────────────────────────

    /** @return array<string, array{string, int, bool}> status of the dispute, its vote, is the row kept */
    public static function cleanUps(): array
    {
        return [
            'being voted on'            => ['reviewing', 1, true],
            'waiting for staff'         => ['awaiting_staff', 1, true],
            'accepted'                  => ['accepted', 1, false],
            'rejected'                  => ['rejected', 1, false],
            'open, about another vote'  => ['awaiting_staff', 2, false],
        ];
    }

    #[DataProvider('cleanUps')]
    public function testTheCleanUpKeepsADownvoteWithAnOpenDispute(string $status, int $voteId, bool $kept): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $votes = TableRegistry::votes();
        $this->leaveBehind('taken back');
        self::assertSame(1, (int) $wpdb->get_var("SELECT id FROM `{$votes}`"), 'precondition');
        $wpdb->query("UPDATE `{$votes}` SET updated_at = '2020-01-01 00:00:00'");
        $id = $this->dispute($status);
        $wpdb->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET vote_id = {$voteId} WHERE id = {$id}");

        self::assertSame($kept ? 0 : 1, (new VoteRepository())->cleanupOldDeleted());
        self::assertSame('', $wpdb->last_error);
        self::assertSame($kept ? [[-1, 0]] : [], $this->votes());

        if ($kept) {
            $wpdb->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'rejected' WHERE id = {$id}");
            $this->cast($this->page, -1);
            self::assertSame([[-1, 1]], $this->votes());
            self::assertSame(1, (int) $wpdb->get_var("SELECT id FROM `{$votes}`"), 'the disputed row is used again');
        }
    }

    /** The disputes of one page, not the whole table. */
    public function testTheCheckReadsOnlyTheDisputesOfThePage(): void
    {
        for ($i = 1; $i <= 300; $i++) {
            $this->dispute('accepted', self::VOTER + $i, 900000 + $i);
        }
        $this->dispute('accepted');
        $wpdb  = $GLOBALS['wpdb'];
        $table = DisputeRepository::disputes_table();
        $decisions = DisputeDecisionRepository::decisions_table();
        $wpdb->query("ANALYZE TABLE `{$table}`, `{$decisions}`");

        self::assertTrue(DisputeRepository::aboutReviewOf(self::VOTER, $this->page, false)['accepted']);
        // The same conditions as in aboutReviewOf().
        $plan = $wpdb->get_results("EXPLAIN SELECT d.status, x.id FROM {$table} d LEFT JOIN {$decisions} x ON x.dispute_id = d.id
            WHERE d.page_id = {$this->page} AND d.voter_id = " . self::VOTER . ' LIMIT 500');
        self::assertCount(2, $plan, $wpdb->last_error);

        self::assertStringContainsString('idx_page', (string) $plan[0]->key);
        self::assertSame('uq_dispute', (string) $plan[1]->key);
        foreach ($plan as $step) {
            self::assertLessThan(10, (int) $step->rows);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function leaveBehind(string $what): void
    {
        if ($what === 'no row') {
            return;
        }
        $this->cast($this->page, -1);
        if ($what === 'upvote') {
            $this->cast($this->page, 1);
            return;
        }

        // Taken off the score the way both removals do it.
        TransactionManager::run(function () use ($what): bool {
            $votes = new VoteRepository();
            (new ScoreRepository())->reverseVoteDelta($this->page, 0, 0.5, false, true);
            if ($what === 'removed') {
                $votes->deleteOneByDispute((int) $GLOBALS['wpdb']->get_var('SELECT id FROM `' . TableRegistry::votes() . '`'));
            } else {
                $votes->delete(self::VOTER, $this->page);
            }
            return true;
        });
        self::assertSame([[-1, $what === 'removed' ? 2 : 0]], $this->votes(), 'precondition');
        self::assertEqualsWithDelta(0.0, $this->score()['negative'], 0.0001, 'precondition');
    }

    private function dispute(string $status, int $voter = self::VOTER, ?int $page = null, bool $byStaff = true): int
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(DisputeRepository::disputes_table(), [
            'vote_id' => 1, 'page_id' => $page ?? $this->page, 'reporter_id' => self::OWNER,
            'voter_id' => $voter, 'reason' => 'fixture', 'status' => $status, 'created_at' => '2026-01-01 00:00:00',
        ]), $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        if ($status === 'accepted' && $byStaff) {
            $this->decision($id);
        }
        return $id;
    }

    /** Stored before it is carried out: the dispute's status changes later. */
    private function decision(int $disputeId): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(DisputeDecisionRepository::decisions_table(), [
            'dispute_id' => $disputeId, 'decided_by' => 9, 'decided_at' => '2026-01-20 00:00:00', 'decision' => 'accepted', 'vote_outcome' => 'passed',
        ]), $wpdb->last_error);
    }

    /** Cached "eligible" is the state a repeated attempt runs in. */
    private function gates(int $pageId, int $voteType): void
    {
        wp_cache_set('eligibility_' . self::VOTER . '_' . $voteType, new VoteEligibilityCacheEntry(is_eligible: true, reason: null), 'bcc_trust', 120);
        $checker = new class (new VoteRepository(), new ReputationRepository(), new UserInfoRepository(), new VotingPoints(new ScoreRepository())) extends VoteEligibilityChecker {
            protected function enforceRateLimit(): void {}
        };
        (new \ReflectionMethod(VoteEligibilityChecker::class, 'assertVoterGates'))->invoke($checker, self::VOTER, $pageId, $voteType);
    }

    private function cast(int $pageId, int $voteType): void
    {
        (new VoteWriter(new VoteRepository(), new ScoreRepository(), new UserInfoRepository()))->write(
            self::VOTER,
            $pageId,
            0,
            self::OWNER,
            $voteType,
            new VoteWeight(0.5, 1.0, [], 0.5, 0.5, 'neutral'),
            (new VoteRepository())->get(self::VOTER, $pageId) === null,
            null
        );
    }

    private function assertRefused(callable $attempt): void
    {
        try {
            $attempt();
        } catch (VoteEligibilityException $refusal) {
            self::assertSame(self::SENTENCE, $refusal->getMessage());
            return;
        }
        self::fail('the downvote must be refused');
    }

    /** @return list<array{int, int}> type and status of every vote row */
    private function votes(): array
    {
        return array_map(
            static fn (object $row): array => [(int) $row->vote_type, (int) $row->status],
            $GLOBALS['wpdb']->get_results('SELECT vote_type, status FROM `' . TableRegistry::votes() . '` ORDER BY id')
        );
    }

    /** @return array{positive: float, negative: float, unique_voters: int} */
    private function score(): array
    {
        $row = $GLOBALS['wpdb']->get_row('SELECT positive_score, negative_score, unique_voters FROM `' . TableRegistry::scores() . "` WHERE page_id = {$this->page} AND category_id = 0");
        self::assertNotNull($row);
        return ['positive' => (float) $row->positive_score, 'negative' => (float) $row->negative_score, 'unique_voters' => (int) $row->unique_voters];
    }

    private function peerConnection(): \mysqli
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
