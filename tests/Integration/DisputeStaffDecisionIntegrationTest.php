<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Contracts\PageOwnerResolverInterface;
use BCC\Trust\Core\Application\Disputes\DisputeAdjudicator;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AdjudicationClaimRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\UserDisputesService;
use BCC\Trust\Disputes\Repositories\DisputeAdminRepository;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Services\DisputeConflictCheck;
use BCC\Trust\Disputes\Services\DisputeDecisionException;
use BCC\Trust\Disputes\Services\DisputeDecisionService;
use BCC\Trust\Disputes\Services\DisputeResolver;
use BCC\Trust\Disputes\Services\UnfinishedResultRepair;
use BCC\Trust\Rank\Repositories\BallotRepository;
use BCC\Trust\Rank\Repositories\ClusterFindingsRepository;
use BCC\Trust\Rank\Repositories\PollRepository;
use BCC\Trust\Rank\Support\RankScoringConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * Members vote on a dispute, a staff member confirms or changes the result,
 * and a job carries that decision out: the whole path on the real engine.
 *
 * The rules that keep a result final live in the database (one decision per
 * dispute, one open dispute per downvote, the claim inside the transaction),
 * so they are asserted here and not against a double.
 *
 * The disputed page is a member's own page: it has no post, no members and
 * no claims, so the conflict check needs no PeepSo tables.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(DisputeDecisionService::class)]
#[CoversClass(DisputeDecisionRepository::class)]
#[CoversClass(DisputeRepository::class)]
#[CoversClass(DisputeAdjudicator::class)]
#[CoversClass(DisputeResolver::class)]
#[CoversClass(UnfinishedResultRepair::class)]
#[CoversClass(AdjudicationClaimRepository::class)]
final class DisputeStaffDecisionIntegrationTest extends TestCase
{
    private const OWNER  = 7101; // opened the dispute, runs the page
    private const VOTER  = 7102; // wrote the downvote
    private const STAFF  = 7103;
    private const MEMBER = 7110; // 7110, 7111, … cast the ballots

    private int $page;
    private int $voteId;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        foreach (['BCC_DISPUTES_MAX_PER_PAGE' => 3, 'BCC_DISPUTES_REPORTER_MAX_ACTIVE' => 5, 'BCC_DISPUTES_MAX_REOPEN_ATTEMPTS' => 3] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["bcc_actions"][] = [$hook, $args]; }');
        }
        if (!function_exists('wp_next_scheduled')) {
            eval('function wp_next_scheduled(string $hook, array $args = []) { return 1; }');
        }
        foreach (['BCC\\Trust\\Core\\Security', 'BCC\\Trust\\Core\\Services'] as $ns) {
            if (!function_exists($ns . '\\get_current_user_id')) {
                eval('namespace ' . $ns . '; function get_current_user_id(): int { return 0; }');
            }
        }

        DisputeRepository::install();
        PeepSoActivitiesTable::ensure();
        foreach (['polls', 'ballots', 'cluster-findings', 'hidden-activities'] as $schema) {
            require_once dirname(__DIR__, 2) . "/includes/database/schema-{$schema}.php";
        }
        \bcc_trust_create_polls_table();
        \bcc_trust_create_ballots_table();
        \bcc_trust_create_cluster_findings_table();
        \bcc_trust_create_hidden_activities_table();
        self::assertSame('', $wpdb->last_error, 'the real installers must create the tables');

        $GLOBALS['bcc_actions']   = [];
        $GLOBALS['bcc_scheduled'] = [];
        $this->page               = MemberSelfPageService::ID_BASE + self::OWNER;

        self::assertNotFalse($wpdb->insert(TableRegistry::scores(), [
            'page_id' => $this->page, 'category_id' => 0, 'page_owner_id' => self::OWNER,
            'negative_score' => 0.5, 'vote_count' => 1, 'unique_voters' => 1,
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::scores() . '` SET total_score = ' . TrustScoreService::formulaSql() . ' WHERE page_id = %d',
            $this->page
        )), $wpdb->last_error);
        foreach ([self::OWNER, self::VOTER] as $user) {
            self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), [
                'user_id' => $user, 'user_login' => "u{$user}", 'user_email' => "u{$user}@example.test", 'display_name' => "U{$user}",
            ]), $wpdb->last_error);
        }
        $this->voteId = $this->seedDownvote();

        // The real services, where the harness would otherwise resolve
        // bcc-core's null ones.
        (new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache'))->setValue(null, [
            'bcc.resolve.trust_read_service'   => new TrustReadService(new VoteRepository()),
            'bcc.resolve.dispute_adjudication' => new DisputeAdjudicator(new VoteRepository(), new ScoreRepository(), new UserInfoRepository()),
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
    }

    // ── the decision ─────────────────────────────────────────────────────

    public function testADecisionIsStoredOnceAndTheFirstOneStands(): void
    {
        $id = $this->waitingDispute('passed');

        $decisionId = $this->decide($id, 'accepted');

        $row = $this->decisionRow($id);
        self::assertSame($decisionId, (int) $row->id);
        self::assertSame(
            ['accepted', 'passed', 3, 1, self::STAFF, 1],
            [$row->decision, $row->vote_outcome, (int) $row->counted_voters, (int) $row->apply_penalty, (int) $row->decided_by, (int) $row->vote_active]
        );
        self::assertSame([$decisionId], $this->scheduled(DisputeDecisionService::CARRY_OUT_HOOK)[0] ?? null, 'the job gets the id and nothing else');
        self::assertSame('awaiting_staff', $this->dispute($id)->status, 'the decision itself changes nothing else');
        self::assertSame(1, $this->voteStatus(), 'nor the downvote');

        $this->assertRefused(DisputeDecisionException::ALREADY_RESOLVED, fn () => $this->decide($id, 'rejected', 'I see it differently.'));
        self::assertSame('accepted', $this->decisionRow($id)->decision);
    }

    /** The UNIQUE key is the last word when two requests both got past the checks. */
    public function testASecondDecisionRowIsRefusedByTheDatabase(): void
    {
        $id  = $this->waitingDispute('passed');
        $row = [
            'dispute_id' => $id, 'decided_by' => self::STAFF, 'decision' => 'accepted', 'vote_outcome' => 'passed',
            'counted_voters' => 3, 'weight_uphold' => 3.0, 'weight_reject' => 0.0, 'quorum_met' => true,
            'apply_penalty' => true, 'reason' => '', 'vote_active' => true, 'vote_type' => -1, 'vote_text_hash' => '',
        ];

        self::assertGreaterThan(0, TransactionManager::run(static fn (): int => DisputeDecisionRepository::insert($row)));
        self::assertSame(0, TransactionManager::run(static fn (): int => DisputeDecisionRepository::insert(['decision' => 'rejected'] + $row)));
        self::assertSame('accepted', $this->decisionRow($id)->decision);
    }

    public function testNobodyDecidesWhileMembersStillVote(): void
    {
        $id = $this->insertDispute('reviewing');
        $this->poll($id, null);

        $this->assertRefused(DisputeDecisionException::VOTE_STILL_OPEN, fn () => $this->decide($id, 'accepted'));
        self::assertNull(DisputeDecisionRepository::findForDispute($id));
    }

    public function testSomeoneWhoVotedOnTheDisputeCannotDecideItEvenAfterTakingTheBallotBack(): void
    {
        $id     = $this->waitingDispute('passed');
        $pollId = (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM `' . TableRegistry::polls() . '`');
        $this->ballot($pollId, self::STAFF, 'against', 'withdrawn');

        $this->assertRefused(DisputeDecisionException::OWN_CASE, fn () => $this->decide($id, 'accepted'));
    }

    /** @return array<string, array{int}> */
    public static function partiesToTheCase(): array
    {
        return ['opened it' => [self::OWNER], 'wrote the downvote' => [self::VOTER]];
    }

    #[DataProvider('partiesToTheCase')]
    public function testSomeoneTheDisputeIsAboutCannotDecideIt(int $staffId): void
    {
        $id = $this->waitingDispute('passed');

        $this->assertRefused(DisputeDecisionException::OWN_CASE, fn () => $this->decide($id, 'accepted', '', null, $staffId));
    }

    /** Every read the decision depends on: when it does not run, nothing is stored. */
    #[DataProvider('unreadable')]
    public function testACheckThatCouldNotRunRefusesTheDecision(string $pattern): void
    {
        $id = $this->waitingDispute('passed');
        $GLOBALS['wpdb']->failQueriesMatching = $pattern;

        $this->assertRefused(DisputeDecisionException::UNAVAILABLE, fn () => $this->service()->decide(
            $id,
            self::STAFF,
            'accepted',
            '',
            null,
            'any mark'
        ));

        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'precondition: the read was really broken');
        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertNull(DisputeDecisionRepository::findForDispute($id));
        self::assertSame('awaiting_staff', $this->dispute($id)->status);
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'the dispute'     => ['/^SELECT .*bcc_disputes.* FOR UPDATE/s'],
            'the decision'    => ['/^SELECT .*bcc_dispute_decisions/s'],
            'the findings'    => ['/^SELECT .*bcc_trust_cluster_findings/s'],
            'the poll'        => ['/^SELECT .*FROM\s+\S*bcc_trust_polls/s'],
            'the ballots'     => ['/^SELECT .*bcc_trust_ballots/s'],
            'the downvote'    => ['/^SELECT .*bcc_trust_votes/s'],
            'whether the review is hidden' => ['/^SELECT .*bcc_hidden_activities/s'],
        ];
    }

    // ── one open dispute per downvote, also while it waits ───────────────

    public function testADownvoteCannotBeDisputedAgainWhileTheFirstDisputeWaitsForStaff(): void
    {
        $this->waitingDispute('passed');

        $result = DisputeRepository::createDispute([
            'vote_id' => $this->voteId, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER,
            'reason' => 'A second dispute about the same downvote', 'evidence_url' => '', 'status' => 'reviewing',
        ]);
        self::assertNull($result['id']);
        self::assertNotNull($result['db_error']);

        $wpdb = $GLOBALS['wpdb'];
        self::assertFalse($wpdb->insert(DisputeRepository::disputes_table(), [
            'vote_id' => $this->voteId, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER, 'status' => 'reviewing',
        ]));
        self::assertStringContainsString('Duplicate entry', $wpdb->last_error);
    }

    /** The rule from before disputes waited for staff is rebuilt, and a failed rebuild leaves the old one in place. */
    public function testTheOldRuleIsRebuiltAndAFailedRebuildRunsAgain(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $table = DisputeRepository::disputes_table();
        self::assertNotFalse($wpdb->query(
            "ALTER TABLE `{$table}` DROP INDEX uq_active_vote, DROP COLUMN active_vote_lock,
             ADD COLUMN active_vote_lock BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'reviewing', vote_id, NULL)) STORED,
             ADD UNIQUE KEY uq_active_vote (active_vote_lock)"
        ), $wpdb->last_error);
        $waiting = $this->insertDispute('awaiting_staff');
        $this->insertDispute('reviewing'); // The old rule lets this one in.
        $migrate = new \ReflectionMethod(DisputeRepository::class, 'migrateActiveDisputeConstraint');

        $migrate->invoke(null);
        self::assertNotFalse(get_option('bcc_disputes_constraint_missing'), 'the failure is shown to administrators');
        self::assertStringNotContainsString('awaiting_staff', $this->ruleExpression(), 'the old rule is still there');

        $wpdb->query("DELETE FROM `{$table}` WHERE id = {$waiting}");
        $migrate->invoke(null);
        self::assertFalse(get_option('bcc_disputes_constraint_missing'));
        self::assertStringContainsString('awaiting_staff', $this->ruleExpression());
    }

    // ── carrying it out ──────────────────────────────────────────────────

    public function testAcceptedRemovesTheDownvoteAndPenalisesItsWriterOnce(): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');

        self::assertTrue((new DisputeResolver())->carryOut($decisionId));

        self::assertSame(['accepted', 'completed'], $this->state($id));
        self::assertSame(2, $this->voteStatus(), 'the downvote is removed');
        self::assertSame(5, $this->fraudScore(self::VOTER));
        self::assertSame(0, $this->fraudScore(self::OWNER));
        $row = $this->decisionRow($id);
        self::assertSame('removed', $row->downvote_result);
        self::assertNotNull($row->penalty_applied_at);
        self::assertSame([[$id, self::OWNER, 'accepted']], $this->scheduled('bcc_disputes_email_reporter_result'));
        self::assertSame([[$id, self::VOTER, 'accepted', $this->page]], $this->scheduled('bcc_disputes_email_voter_result'));

        // The same job again, and the sweep's retry of the same step.
        self::assertFalse((new DisputeResolver())->carryOut($decisionId));
        self::assertTrue($this->adjudicateAgain($id, 'accepted'));

        self::assertSame(5, $this->fraudScore(self::VOTER), 'one penalty, however often it runs');
        self::assertCount(1, $this->resolvedEvents());
        self::assertCount(1, $this->scheduled('bcc_disputes_email_reporter_result'));
    }

    public function testRejectedKeepsTheDownvoteAndTakesThePointsOnce(): void
    {
        $id         = $this->waitingDispute('failed');
        $decisionId = $this->decide($id, 'rejected');

        self::assertTrue((new DisputeResolver())->carryOut($decisionId));
        self::assertTrue($this->adjudicateAgain($id, 'rejected'));

        self::assertSame(['rejected', 'completed'], $this->state($id));
        self::assertSame(1, $this->voteStatus());
        self::assertSame(-5.0, $this->penaltyAdjustment());
        self::assertSame(5, $this->fraudScore(self::OWNER));
        $row = $this->decisionRow($id);
        self::assertSame('kept', $row->downvote_result);
        self::assertNotNull($row->penalty_applied_at);
    }

    /** Staff who decide differently from the vote: no penalty unless they ask for it. */
    public function testWithoutAPenaltyInTheDecisionNobodyIsPenalised(): void
    {
        $rejected = $this->waitingDispute('passed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($rejected, 'rejected', 'The downvote follows the rules.')));
        $accepted = $this->waitingDispute('failed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($accepted, 'accepted', 'The downvote breaks the rules.')));

        self::assertSame(2, $this->voteStatus());
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertNull($this->decisionRow($rejected)->penalty_applied_at);
        self::assertNull($this->decisionRow($accepted)->penalty_applied_at);
    }

    /** @return array<string, array{string, string, bool}> vote, decision that confirms it, hidden only after the decision */
    public static function hiddenReviews(): array
    {
        return [
            'removed, hidden at the decision' => ['passed', 'accepted', false],
            'removed, hidden after it'        => ['passed', 'accepted', true],
            'kept, hidden at the decision'    => ['failed', 'rejected', false],
            'kept, hidden after it'           => ['failed', 'rejected', true],
        ];
    }

    /** Hidden when it is carried out, whenever that happened: decided as always, and nobody is penalised. */
    #[DataProvider('hiddenReviews')]
    public function testADownvoteOnAHiddenReviewPenalisesNobody(string $voteOutcome, string $decision, bool $afterwards): void
    {
        $id = $this->waitingDispute($voteOutcome);
        if (!$afterwards) {
            $this->hideReview();
        }
        $decisionId = $this->decide($id, $decision, '', $afterwards ? true : null);
        self::assertSame($afterwards ? 1 : 0, (int) $this->decisionRow($id)->apply_penalty, 'precondition');
        if ($afterwards) {
            $this->hideReview();
        }

        self::assertTrue((new DisputeResolver())->carryOut($decisionId));

        $removed = $decision === 'accepted';
        self::assertSame([$decision, 'completed'], $this->state($id));
        self::assertSame($removed ? 2 : 1, $this->voteStatus());
        self::assertSame($removed ? 'removed' : 'kept', $this->decisionRow($id)->downvote_result);
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertNull($this->decisionRow($id)->penalty_applied_at);
    }

    /** Staff hid the review a moment after the dispute was opened: members vote, staff decide, nobody is penalised. */
    #[DataProvider('decisions')]
    public function testAReviewHiddenRightAfterTheDisputeWasOpenedPenalisesNobody(string $voteOutcome, string $decision): void
    {
        $opened = DisputeRepository::createDispute([
            'vote_id' => $this->voteId, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER,
            'reason' => 'Opened while the review was still shown', 'evidence_url' => '', 'status' => 'reviewing',
        ]);
        $id = (int) $opened['id'];
        self::assertGreaterThan(0, $id, (string) $opened['db_error']);
        $this->hideReview();

        $this->poll($id, $voteOutcome);
        self::assertTrue(DisputeRepository::moveToAwaitingStaff($id));
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, $decision, 'Reason.')));

        self::assertSame([$decision, 'completed'], $this->state($id));
        self::assertSame($decision === 'accepted' ? 2 : 1, $this->voteStatus());
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertNull($this->decisionRow($id)->penalty_applied_at);
    }

    /** @return array<string, array{string, string, bool|null}> */
    public static function shownAgain(): array
    {
        return [
            'removed, by the rule'      => ['passed', 'accepted', null],
            'removed, penalty chosen'   => ['passed', 'accepted', true],
            'kept, by the rule'         => ['failed', 'rejected', null],
            'kept, penalty chosen'      => ['failed', 'rejected', true],
        ];
    }

    /** Refused while it is hidden; shown again before staff decide, the usual rules are back. */
    #[DataProvider('shownAgain')]
    public function testAReviewShownAgainBeforeTheDecisionFollowsTheUsualRules(string $voteOutcome, string $decision, ?bool $penalty): void
    {
        $id = $this->waitingDispute($voteOutcome);
        $this->hideReview();
        $this->assertRefused(DisputeDecisionException::REVIEW_HIDDEN, fn () => $this->decide($id, $decision, '', true));
        $GLOBALS['wpdb']->query('DELETE FROM `' . TableRegistry::hiddenActivities() . '`');

        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, $decision, '', $penalty)));

        self::assertSame($decision === 'accepted' ? [0, 5] : [5, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertNotNull($this->decisionRow($id)->penalty_applied_at);
    }

    public function testNoDecisionChangesNothing(): void
    {
        $id = $this->waitingDispute('inconclusive');

        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, 'timeout_no_quorum', 'Too few members voted.')));

        self::assertSame(['timeout_no_quorum', 'completed'], $this->state($id));
        self::assertSame(1, $this->voteStatus());
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertSame('kept', $this->decisionRow($id)->downvote_result);
        self::assertSame([], $this->resolvedEvents());
    }

    /** @return array<string, array{string, string}> */
    public static function decisions(): array
    {
        return ['accepted' => ['passed', 'accepted'], 'rejected' => ['failed', 'rejected'], 'no decision' => ['inconclusive', 'timeout_no_quorum']];
    }

    /** Taken back or turned around between the decision and the job. */
    #[DataProvider('decisions')]
    public function testADownvoteThatIsGoneByThenEndsTheDisputeWithoutAPenalty(string $voteOutcome, string $decision): void
    {
        $id         = $this->waitingDispute($voteOutcome);
        $decisionId = $this->decide($id, $decision, 'Reason.');
        $wpdb       = $GLOBALS['wpdb'];
        $change     = $decision === 'accepted' ? 'vote_type = 1' : 'status = 0';
        $wpdb->query('UPDATE `' . TableRegistry::votes() . "` SET {$change} WHERE id = {$this->voteId}");
        $before = $this->voteStatus();

        self::assertTrue((new DisputeResolver())->carryOut($decisionId));

        self::assertSame([$decision, 'completed'], $this->state($id));
        self::assertSame($before, $this->voteStatus(), 'an upvote is never removed for a disputed downvote');
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)]);
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertSame('gone', $this->decisionRow($id)->downvote_result);
        self::assertNull($this->decisionRow($id)->penalty_applied_at);
        self::assertSame([[$id, self::OWNER, 'downvote_gone']], $this->scheduled('bcc_disputes_email_reporter_result'));
        self::assertSame([], $this->scheduled('bcc_disputes_email_voter_result'), 'the writer gets no mail');
        self::assertSame(
            [['dispute_id' => $id, 'reporter_id' => self::OWNER, 'outcome' => 'downvote_gone']],
            DisputeRepository::getPendingReporterResultEmails('2099-01-01 00:00:00'),
            'the mail sweep says the same'
        );

        // And so do both lists: the owner's own and the profile's.
        $rows = DisputeRepository::getByReporterPaginated(self::OWNER, 10, 0);
        self::assertSame([$id => true], DisputeDecisionRepository::downvoteGoneAmong($rows));
        self::assertSame('CLOSED', $this->profileLabel());

        $wpdb->failQueriesMatching = '/^SELECT dispute_id FROM/';
        self::assertSame([], DisputeDecisionRepository::downvoteGoneAmong($rows), 'not known is not "gone"');
    }

    public function testAnOrdinaryResultIsNotShownAsClosed(): void
    {
        $id = $this->waitingDispute('passed');
        self::assertSame('OPEN', $this->profileLabel());

        $before = $GLOBALS['wpdb']->queryCount;
        self::assertSame([], DisputeDecisionRepository::downvoteGoneAmong(DisputeRepository::getByReporterPaginated(self::OWNER, 20, 0)));
        self::assertSame($before, $GLOBALS['wpdb']->queryCount, 'no read while nothing on the list is finished');

        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, 'accepted')));
        self::assertSame('ACCEPTED', $this->profileLabel());
    }

    /** What the Elite check and the backers' record read: nothing was left to judge. */
    #[DataProvider('decisions')]
    public function testADisputeWhoseDownvoteWasGoneCountsForOrAgainstNobody(string $voteOutcome, string $decision): void
    {
        $id         = $this->waitingDispute($voteOutcome);
        $decisionId = $this->decide($id, $decision, 'Reason.');
        $this->takeDownvoteBack();

        self::assertTrue((new DisputeResolver())->carryOut($decisionId));

        self::assertSame('gone', $this->decisionRow($id)->downvote_result);
        self::assertSame(0, DisputeRepository::countUpheldSince($this->page, '2000-01-01 00:00:00'));
        self::assertSame([], DisputeRepository::listResolvedForPages([$this->page]));
    }

    public function testADisputeAboutADownvoteThatWasThereCountsAsBefore(): void
    {
        $rejected = $this->waitingDispute('failed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($rejected, 'rejected')));
        self::assertSame(1, DisputeRepository::countUpheldSince($this->page, '2000-01-01 00:00:00'));

        $accepted = $this->waitingDispute('passed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($accepted, 'accepted')));
        $this->oldResult('rejected'); // From before staff confirmed results: no decision row.

        self::assertSame(2, DisputeRepository::countUpheldSince($this->page, '2000-01-01 00:00:00'));
        $statuses = array_column(DisputeRepository::listResolvedForPages([$this->page])[$this->page] ?? [], 'status');
        sort($statuses);
        self::assertSame(['accepted', 'rejected', 'rejected'], $statuses);
    }

    /** The member's row is used again, so the finished dispute is about the same vote id. */
    public function testADownvoteGivenAgainAfterItWasGoneCanBeDisputedAgain(): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');
        self::assertSame([$this->voteId => true], DisputeRepository::getDisputedVoteIds([$this->voteId]), 'cached as disputed');
        $this->takeDownvoteBack();
        self::assertTrue((new DisputeResolver())->carryOut($decisionId));
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::votes() . "` SET status = 1 WHERE id = {$this->voteId}");

        self::assertSame([], DisputeRepository::getDisputedVoteIds([$this->voteId]), 'the choice is offered again');
        $again = DisputeRepository::createDispute([
            'vote_id' => $this->voteId, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER,
            'reason' => 'The same downvote, given again', 'evidence_url' => '', 'status' => 'reviewing',
        ]);
        self::assertNotNull($again['id'], (string) $again['db_error']);
        self::assertSame([$this->voteId => true], DisputeRepository::getDisputedVoteIds([$this->voteId]));

        self::assertSame(
            [[$id, true]],
            array_map(static fn (array $other): array => [$other['id'], $other['downvote_gone']], DisputeAdminRepository::listOtherDisputesOnVote($this->voteId, $again['id'])),
            'staff see what happened to the first one'
        );
    }

    public function testARemovedDownvoteStaysDisputed(): void
    {
        $id = $this->waitingDispute('passed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, 'accepted')));

        self::assertSame([$this->voteId => true], DisputeRepository::getDisputedVoteIds([$this->voteId]));
        self::assertFalse(DisputeAdminRepository::listOtherDisputesOnVote($this->voteId, 0)[0]['downvote_gone']);
    }

    // ── never without a decision ─────────────────────────────────────────

    public function testWithoutAStaffDecisionNothingIsCarriedOut(): void
    {
        $id          = $this->insertDispute('accepted', 'pending');
        $adjudicator = \BCC\Core\ServiceLocator::resolveDisputeAdjudication();

        self::assertFalse($adjudicator->acceptVoteDispute($id, $this->voteId, $this->page, self::VOTER, self::STAFF));
        self::assertFalse($adjudicator->rejectVoteDispute($id, $this->voteId, $this->page, self::OWNER, self::STAFF, true));
        self::assertFalse((new DisputeResolver())->carryOut(999999));

        $this->assertNothingHappened();
        self::assertNull($this->claim($id));
    }

    /** A decision alone is not enough: the dispute must have that result by now. */
    public function testTheTrustStepRefusesADisputeThatDoesNotHaveTheResult(): void
    {
        $id = $this->waitingDispute('passed');
        $this->decide($id, 'accepted');

        self::assertFalse($this->adjudicateAgain($id, 'accepted'), 'it still waits');
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'dismissed' WHERE id = {$id}");
        self::assertFalse($this->adjudicateAgain($id, 'accepted'), 'it was dismissed');

        $this->assertNothingHappened();
        self::assertNull($this->claim($id));
    }

    /** "Already carried out" is only true for the same result. */
    public function testAClaimForAnotherResultIsNotReadAsDone(): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');
        TransactionManager::run(static fn (): bool => (new AdjudicationClaimRepository())->claim($id, 'rejected'));

        self::assertFalse((new DisputeResolver())->carryOut($decisionId));

        self::assertSame(['accepted', 'failed'], $this->state($id), 'staff see it as not carried out');
        $this->assertNothingHappened();
    }

    /** A decision only moves its own dispute, and only one that waits. */
    public function testADecisionOnlyMovesItsOwnWaitingDispute(): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');
        $wpdb       = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(DisputeRepository::disputes_table(), [
            'vote_id' => 990001, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER, 'status' => 'awaiting_staff',
        ]), $wpdb->last_error);
        $other = (int) $wpdb->insert_id;

        self::assertTrue(DisputeRepository::beginResolveTransaction($other, $decisionId)['race']);
        self::assertSame('awaiting_staff', $this->dispute($other)->status);

        // Dismissed after the decision, before the job.
        $wpdb->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET status = 'dismissed' WHERE id = {$id}");
        self::assertFalse((new DisputeResolver())->carryOut($decisionId));
        self::assertSame('dismissed', $this->dispute($id)->status);
        $this->assertNothingHappened();
    }

    // ── a step that fails ────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function brokenSteps(): array
    {
        return [
            'the claim'            => ['/^INSERT IGNORE INTO wp_options .*_bcc_adjudicated_dispute_/s'],
            'reading the downvote' => ['/^SELECT .*bcc_trust_votes.* FOR UPDATE/s'],
            'whether the review is hidden' => ['/^SELECT CASE WHEN .*bcc_hidden_activities/s'],
            'storing what happened' => ['/^UPDATE \S*bcc_dispute_decisions SET downvote_result/'],
            'storing the penalty'  => ['/^UPDATE \S*bcc_dispute_decisions SET penalty_applied_at/'],
        ];
    }

    /** All or nothing, and the sweep finishes it later. */
    #[DataProvider('brokenSteps')]
    public function testAFailedStepChangesNothingAndIsRepeated(string $pattern): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');
        $wpdb       = $GLOBALS['wpdb'];

        $wpdb->failQueriesMatching = $pattern;
        self::assertFalse((new DisputeResolver())->carryOut($decisionId));
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'precondition: the step was really broken');
        $wpdb->clearFaultInjection();

        self::assertSame(['accepted', 'failed'], $this->state($id));
        $this->assertNothingHappened();
        self::assertNull($this->claim($id));
        self::assertNull($this->decisionRow($id)->downvote_result);

        $this->resolvedLongAgo($id);
        $orphans = DisputeRepository::getOrphanedDisputes();
        self::assertSame([$id], array_column($orphans, 'id'));
        self::assertSame(self::STAFF, $orphans[0]->decided_by);
        self::assertTrue($orphans[0]->apply_penalty);
        self::assertTrue($this->adjudicateAgain($id, 'accepted'));
        self::assertTrue((new DisputeResolver())->complete($id, $this->page, self::OWNER, self::VOTER, 'accepted'));

        self::assertSame(['accepted', 'completed'], $this->state($id));
        self::assertSame(2, $this->voteStatus());
        self::assertSame(5, $this->fraudScore(self::VOTER));
    }

    public function testADecisionWhoseJobWasLostIsFoundAgain(): void
    {
        $id         = $this->waitingDispute('passed');
        $decisionId = $this->decide($id, 'accepted');

        self::assertSame([], DisputeDecisionRepository::listNotStarted('2000-01-01 00:00:00', 10));
        self::assertSame([$decisionId], DisputeDecisionRepository::listNotStarted('2099-01-01 00:00:00', 10));
        self::assertTrue((new DisputeResolver())->carryOut($decisionId));
        self::assertSame([], DisputeDecisionRepository::listNotStarted('2099-01-01 00:00:00', 10));
    }

    // ── results from before staff confirmed them ─────────────────────────

    public function testAnOldResultThatWasNeverCarriedOutGoesToStaff(): void
    {
        $id = $this->oldResult('accepted');

        UnfinishedResultRepair::run();

        self::assertSame(['awaiting_staff', 'none'], $this->state($id));
        self::assertNull($this->dispute($id)->resolved_at);
        self::assertNotNull($this->dispute($id)->awaiting_staff_at);
        $this->assertNothingHappened();

        // From here it is a normal case.
        $this->poll($id, 'passed');
        self::assertTrue((new DisputeResolver())->carryOut($this->decide($id, 'accepted')));
        self::assertSame(2, $this->voteStatus());
    }

    public function testAnOldResultThatWasCarriedOutIsMarkedFinished(): void
    {
        $id = $this->oldResult('accepted');
        self::assertTrue(TransactionManager::run(static fn (): bool => (new AdjudicationClaimRepository())->claim($id, 'accepted')));

        UnfinishedResultRepair::run();

        self::assertSame(['accepted', 'completed'], $this->state($id));
        $this->assertNothingHappened();
    }

    public function testAnOldResultCarriedOutDifferentlyIsLeftAndCounted(): void
    {
        $id = $this->oldResult('accepted');
        TransactionManager::run(static fn (): bool => (new AdjudicationClaimRepository())->claim($id, 'rejected'));

        UnfinishedResultRepair::run();

        self::assertSame(['accepted', 'failed'], $this->state($id));
        self::assertSame(1, DisputeRepository::countNotCarriedOut(HOUR_IN_SECONDS), 'staff keep seeing it');
    }

    public function testAnOldResultStaysWhenTheSameDownvoteIsInANewerOpenDispute(): void
    {
        $id = $this->oldResult('accepted');
        $this->insertDispute('reviewing');

        UnfinishedResultRepair::run();

        self::assertSame(['accepted', 'failed'], $this->state($id));
        self::assertSame(1, DisputeRepository::countNotCarriedOut(HOUR_IN_SECONDS));
    }

    public function testARecentOldResultIsNotTouched(): void
    {
        $id = $this->oldResult('accepted', gmdate('Y-m-d H:i:s'));

        UnfinishedResultRepair::run();

        self::assertSame(['accepted', 'failed'], $this->state($id));
    }

    // ── what staff are told ──────────────────────────────────────────────

    public function testOnlyUndecidedDisputesCountAsWaiting(): void
    {
        self::assertSame(['count' => 0, 'oldest_at' => null], DisputeRepository::waitingForStaff());

        $id = $this->insertDispute('reviewing');
        $this->poll($id, 'passed');
        self::assertTrue(DisputeRepository::moveToAwaitingStaff($id));
        self::assertFalse(DisputeRepository::moveToAwaitingStaff($id), 'only the first call moves it');

        $waiting = DisputeRepository::waitingForStaff();
        self::assertSame(1, $waiting['count']);
        self::assertSame($this->dispute($id)->awaiting_staff_at, $waiting['oldest_at']);

        $this->decide($id, 'accepted');
        self::assertSame(0, DisputeRepository::waitingForStaff()['count']);
        self::assertSame(0, DisputeRepository::countNotCarriedOut(HOUR_IN_SECONDS), 'the job still has time');
        $this->ageDecision($id);
        self::assertSame(1, DisputeRepository::countNotCarriedOut(HOUR_IN_SECONDS));
    }

    public function testDeletingAPageDeletesItsDecisions(): void
    {
        $id = $this->waitingDispute('passed');
        $this->decide($id, 'accepted');

        DisputeRepository::deleteForPage($this->page);

        self::assertNull(DisputeDecisionRepository::findForDispute($id));
        self::assertSame(0, (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . DisputeRepository::disputes_table() . '`'));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** The first dispute's label in the owner's profile tab. */
    private function profileLabel(): string
    {
        return (new UserDisputesService())->getDisputes(self::OWNER, self::OWNER)['items'][0]['status_label'];
    }

    private function service(): DisputeDecisionService
    {
        $owners = new class implements PageOwnerResolverInterface {
            public function getPageOwner(int $pageId): int
            {
                return MemberSelfPageService::ownerOfSelfPage($pageId);
            }

            public function getPageForOwner(int $userId): int
            {
                return MemberSelfPageService::selfPageId($userId);
            }
        };

        return new DisputeDecisionService(
            new VoteRepository(),
            new PollRepository(),
            new BallotRepository(),
            RankScoringConfig::fromDefaultFile(),
            new DisputeConflictCheck(new BallotRepository(), new ClusterFindingsRepository(), $owners)
        );
    }

    private function decide(int $disputeId, string $decision, string $reason = '', ?bool $penalty = null, int $staffId = self::STAFF): int
    {
        $mark = $this->service()->caseFor($disputeId, $staffId)['downvote_mark'];

        return $this->service()->decide($disputeId, $staffId, $decision, $reason, $penalty, $mark);
    }

    private function assertRefused(string $kind, callable $call): void
    {
        try {
            $call();
        } catch (DisputeDecisionException $refusal) {
            self::assertSame($kind, $refusal->kind);
            return;
        }
        self::fail("expected the refusal '{$kind}'");
    }

    /** The sweep's retry of the trust step. */
    private function adjudicateAgain(int $disputeId, string $outcome): bool
    {
        return (new DisputeResolver())->adjudicate(
            $disputeId,
            $this->voteId,
            $this->page,
            self::VOTER,
            self::OWNER,
            $outcome,
            self::STAFF,
            true
        );
    }

    private function seedDownvote(): int
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::votes(), [
            'voter_user_id' => self::VOTER, 'page_id' => $this->page, 'category_id' => 0, 'vote_type' => -1,
            'weight' => 0.5, 'vested_weight' => 0.5, 'status' => 1, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]), $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function insertDispute(string $status, string $adjudication = 'none', ?string $resolvedAt = null): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = [
            'vote_id' => $this->voteId, 'page_id' => $this->page, 'reporter_id' => self::OWNER, 'voter_id' => self::VOTER,
            'reason' => 'fixture', 'status' => $status, 'adjudication_status' => $adjudication, 'created_at' => '2026-01-01 00:00:00',
        ];
        self::assertNotFalse(
            $wpdb->insert(DisputeRepository::disputes_table(), $resolvedAt === null ? $row : $row + ['resolved_at' => $resolvedAt]),
            $wpdb->last_error
        );
        return (int) $wpdb->insert_id;
    }

    private function oldResult(string $status, string $resolvedAt = '2026-01-02 00:00:00'): int
    {
        return $this->insertDispute($status, 'failed', $resolvedAt);
    }

    private function waitingDispute(string $voteOutcome): int
    {
        $id = $this->insertDispute('awaiting_staff');
        $this->poll($id, $voteOutcome);
        return $id;
    }

    /** @param string|null $outcome null = still open */
    private function poll(int $disputeId, ?string $outcome): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = [
            'poll_type' => 'dispute', 'subject_type' => 'dispute', 'subject_id' => $disputeId,
            'status' => $outcome === null ? 'open' : 'closed',
            'opened_at' => '2026-01-01 00:00:00', 'binding_earliest_at' => '2026-01-08 00:00:00', 'expires_at' => '2026-01-15 00:00:00',
        ];
        self::assertNotFalse(
            $wpdb->insert(TableRegistry::polls(), $outcome === null ? $row : $row + ['outcome' => $outcome, 'closed_at' => '2026-01-08 00:00:00']),
            $wpdb->last_error
        );
        $pollId = (int) $wpdb->insert_id;
        for ($i = 0; $i < 3; $i++) {
            $this->ballot($pollId, self::MEMBER + $i, $outcome === 'failed' ? 'against' : 'for');
        }
        return $pollId;
    }

    private function ballot(int $pollId, int $userId, string $choice, string $status = 'active'): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::ballots(), [
            'poll_id' => $pollId, 'voter_user_id' => $userId, 'choice' => $choice, 'status' => $status,
            'maturity' => 1.0, 'rank_multiplier' => 1.0, 'trust_multiplier' => 1.0, 'trust_score' => 50.0, 'fraud_discount' => 1.0,
            'effective_weight' => 1.0, 'counted_weight' => 1.0, 'counted' => $status === 'active' ? 1 : 0,
            'cast_at' => '2026-01-02 00:00:00', 'last_action_at' => '2026-01-02 00:00:00',
        ]), $wpdb->last_error);
    }

    private function dispute(int $id): object
    {
        $row = $GLOBALS['wpdb']->get_row(
            'SELECT status, adjudication_status, resolved_at, awaiting_staff_at FROM `' . DisputeRepository::disputes_table() . "` WHERE id = {$id}"
        );
        self::assertNotNull($row);
        return $row;
    }

    /** @return array{string, string} */
    private function state(int $id): array
    {
        $row = $this->dispute($id);
        return [(string) $row->status, (string) $row->adjudication_status];
    }

    private function decisionRow(int $disputeId): object
    {
        $row = $GLOBALS['wpdb']->get_row(
            'SELECT id, decided_by, decision, vote_outcome, counted_voters, apply_penalty, vote_active, penalty_applied_at, downvote_result
               FROM `' . DisputeDecisionRepository::decisions_table() . "` WHERE dispute_id = {$disputeId}"
        );
        self::assertNotNull($row);
        return $row;
    }

    private function ruleExpression(): string
    {
        return (string) $GLOBALS['wpdb']->get_var(
            "SELECT GENERATION_EXPRESSION FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . DisputeRepository::disputes_table() . "' AND COLUMN_NAME = 'active_vote_lock'"
        );
    }

    private function resolvedLongAgo(int $id): void
    {
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeRepository::disputes_table() . "` SET resolved_at = '2026-01-02 00:00:00' WHERE id = {$id}");
    }

    private function ageDecision(int $disputeId): void
    {
        $GLOBALS['wpdb']->query('UPDATE `' . DisputeDecisionRepository::decisions_table() . "` SET decided_at = '2026-01-02 00:00:00' WHERE dispute_id = {$disputeId}");
    }

    private function hideReview(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach ([
            [$wpdb->postmeta, ['post_id' => 960001, 'meta_key' => '_bcc_activity_module', 'meta_value' => 'review']],
            [$wpdb->postmeta, ['post_id' => 960001, 'meta_key' => '_bcc_activity_sidecar_id', 'meta_value' => (string) $this->voteId]],
            [PeepSoActivitiesTable::name(), ['act_id' => 960001, 'act_module_id' => '202', 'act_external_id' => 960001, 'act_owner_id' => self::VOTER]],
            [TableRegistry::hiddenActivities(), ['act_id' => 960001, 'reason_code' => 'admin_action']],
        ] as [$table, $row]) {
            self::assertNotFalse($wpdb->insert($table, $row), $wpdb->last_error);
        }
    }

    private function takeDownvoteBack(): void
    {
        $GLOBALS['wpdb']->query('UPDATE `' . TableRegistry::votes() . "` SET status = 0 WHERE id = {$this->voteId}");
    }

    private function voteStatus(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT status FROM `' . TableRegistry::votes() . "` WHERE id = {$this->voteId}");
    }

    private function fraudScore(int $userId): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT fraud_score FROM `' . TableRegistry::userInfo() . "` WHERE user_id = {$userId}");
    }

    private function penaltyAdjustment(): float
    {
        return (float) $GLOBALS['wpdb']->get_var('SELECT penalty_adjustment FROM `' . TableRegistry::scores() . "` WHERE page_id = {$this->page}");
    }

    private function claim(int $disputeId): ?string
    {
        return $GLOBALS['wpdb']->get_var("SELECT option_value FROM wp_options WHERE option_name = '_bcc_adjudicated_dispute_{$disputeId}'");
    }

    private function assertNothingHappened(): void
    {
        self::assertSame(1, $this->voteStatus(), 'the downvote is untouched');
        self::assertSame([0, 0], [$this->fraudScore(self::OWNER), $this->fraudScore(self::VOTER)], 'nobody is penalised');
        self::assertSame(0.0, $this->penaltyAdjustment());
        self::assertSame([], $this->scheduled('bcc_disputes_email_reporter_result'), 'and nobody gets a mail');
    }

    /** @return list<array<int, mixed>> the arguments of every job queued on this hook */
    private function scheduled(string $hook): array
    {
        return array_values(array_map(
            static fn (array $job): array => $job['args'],
            array_filter($GLOBALS['bcc_scheduled'], static fn (array $job): bool => $job['hook'] === $hook)
        ));
    }

    /** @return list<array<int, mixed>> */
    private function resolvedEvents(): array
    {
        return array_values(array_filter(
            $GLOBALS['bcc_actions'],
            static fn (array $action): bool => $action[0] === 'bcc.domain.dispute_resolved'
        ));
    }
}
