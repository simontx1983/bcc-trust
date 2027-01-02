<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\MemberErasureRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\GoneHandles;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Services\MemberErasure;
use BCC\Trust\Core\Services\MemberErasureJob;
use BCC\Trust\Core\Services\MemberErasureSteps;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\ScoreMutationLogger;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Core\Services\WatchBatchAggregator;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Tests\Support\MemberErasureTables;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The deletion of an account on a real database: every table a step empties
 * holds a row of two members, one of them is deleted, and all tables are
 * compared before and after. MemberErasureTest covers the order, the limits
 * and what happens when something fails.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberErasureIntegrationTest extends TestCase
{
    private const ALICE = 986701;
    private const BOB   = 986702;
    /** The other side of a row about two members. No account. */
    private const OTHER = 986799;

    private const WATCHED_PAGE = 100000000;

    private static int $counter = 5000;

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-erasure-integration-stubs.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        $GLOBALS['__erasure_hooks']    = [];
        $GLOBALS['__bcc_current_user'] = self::ALICE;
        self::installMissingTables();

        foreach ([self::ALICE => 'alice', self::BOB => 'bob'] as $id => $handle) {
            self::insert($wpdb->users, ['ID' => $id, 'user_login' => 'u_' . $handle]);
            self::insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => HandleService::META_HANDLE, 'meta_value' => $handle]);
        }

        // The page they voted on has a score already; recalculating it would add the row.
        self::insert(TableRegistry::scores(), [
            'page_id' => MemberSelfPageService::selfPageId(self::OTHER), 'category_id' => 0, 'page_owner_id' => self::OTHER, 'reputation_tier' => 'neutral',
        ]);

        // The hooks as they are registered, so that one that is missing shows.
        (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->register();
    }

    // ── one deletion, all tables ────────────────────────────────────────

    /** @return iterable<string, array{bool}> */
    public static function ways(): iterable
    {
        yield 'through our own code'            => [true];
        yield 'WordPress directly, as wp-admin' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testADeletionRemovesTheMembersRowsAndNobodyElses(bool $ourCode): void
    {
        foreach ([self::ALICE, self::BOB] as $id) {
            $this->fillEverything($id);
        }
        $before = self::rowsPerTable();
        $bob    = self::rowsOf(self::BOB);
        foreach (self::places(self::ALICE) as [$table, $column, $number]) {
            self::assertGreaterThan(0, self::rowCount($table, $column, $number), "{$table}.{$column} was not filled");
        }

        self::assertTrue($ourCode ? MemberErasure::deleteAccount(self::ALICE) : \wp_delete_user(self::ALICE));

        foreach (self::places(self::ALICE) as [$table, $column, $number]) {
            self::assertSame(0, self::rowCount($table, $column, $number), "{$table}.{$column}");
        }
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
        self::assertSame($bob, self::rowsOf(self::BOB), "another member's rows are unchanged");

        // Which tables lost rows, and how many.
        $lost = [];
        foreach (self::rowsPerTable() as $table => $rows) {
            if ($rows < $before[$table]) {
                $lost[$table] = $before[$table] - $rows;
            }
        }
        ksort($lost);
        $expected = [
            $GLOBALS['wpdb']->users             => 1,
            $GLOBALS['wpdb']->usermeta          => 1,
            NftHoldingsRepository::table()      => 1,
            TableRegistry::scores()         => 1, // their self-page
        ];
        foreach (self::places(self::ALICE) as [$table]) {
            $expected[$table] = ($expected[$table] ?? 0) + 1;
        }
        $expected[TableRegistry::watchMeta()] = 2; // the details of a watch they made and of one they got
        $expected[TableRegistry::trustAttestations()]++; // cast against their profile
        $expected[TableRegistry::targetDivergenceState()] = 1; // their profile's
        unset($expected[TableRegistry::dirtyQueue()]); // their own page's row goes, and the page they watched gets one
        ksort($expected);
        self::assertSame($expected, $lost);
        self::assertNotNull($GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            'SELECT page_id FROM ' . TableRegistry::dirtyQueue() . ' WHERE page_id = %d',
            self::WATCHED_PAGE + self::ALICE
        )), 'the page they watched is counted again');
    }

    /**
     * Every place a deletion empties: the steps', and feedback, with a hook of
     * its own.
     *
     * @return list<array{0: string, 1: string, 2: int}> table, column and the number in it
     */
    private static function places(int $userId): array
    {
        return array_merge(MemberErasureSteps::places($userId), [[TableRegistry::feedback(), 'user_id', $userId]]);
    }

    /** A page can have the same number as a member; its row is not theirs. */
    public function testRowsAboutSomethingWithTheSameNumberStay(): void
    {
        self::insert(TableRegistry::targetDivergenceState(), ['target_kind' => 'entity_page', 'target_id' => self::ALICE]);
        self::insert(TableRegistry::scoreEvents(), ['page_id' => self::ALICE]);
        self::insert(TableRegistry::rankEvents(), ['subject_user_id' => self::BOB, 'relationship_user_id' => self::ALICE]);
        self::insert(TableRegistry::watchMeta(), ['follow_id' => 77, 'batch_id' => 'pb-' . self::ALICE . '0-12345678']);

        MemberErasure::deleteAccount(self::ALICE);

        self::assertSame(1, self::rowCount(TableRegistry::targetDivergenceState(), 'target_id', self::ALICE));
        self::assertSame(1, self::rowCount(TableRegistry::scoreEvents(), 'page_id', self::ALICE));
        self::assertSame(1, self::rowCount(TableRegistry::rankEvents(), 'relationship_user_id', self::ALICE), "it counts for the other member's rank");
        self::assertSame(1, self::rowCount(TableRegistry::watchMeta(), 'follow_id', 77), 'the member with one digit more');
    }

    /**
     * The details of watches get one try with the account. When it fails, the
     * step removes those whose batch names the member. What stays says when a
     * watch that is gone began and at which tier, and names nobody.
     */
    public function testWatchDetailsThatStayNameNobody(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $meta  = TableRegistry::watchMeta();
        $made  = WatchBatchAggregator::batchPrefix(self::ALICE) . '1234abcd';
        $their = WatchBatchAggregator::batchPrefix(self::OTHER) . '1234abcd';
        self::insert($meta, ['follow_id' => 78, 'batch_id' => $made]);
        $got   = (int) $wpdb->get_var($wpdb->prepare("SELECT uf_id FROM {$wpdb->prefix}peepso_user_followers WHERE uf_passive_user_id = %d", self::ALICE));
        $wpdb->update($meta, ['batch_id' => $their], ['follow_id' => $got]);
        $wpdb->failQueriesMatching = '/^DELETE FROM `?' . $meta . '`?\s+WHERE follow_id IN/';

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        $left = $wpdb->get_results("SELECT * FROM {$meta} ORDER BY follow_id");
        self::assertCount(2, $left);
        foreach ($left as $row) {
            self::assertSame(['follow_id', 'tier_at_watch', 'batch_id', 'visibility', 'watched_at'], array_keys((array) $row), 'a new column: does it say something about the member?');
            self::assertContains($row->batch_id, [null, $their], "no batch, or the living member's");
        }
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
    }

    public function testBatchedWatchDetailsThatRefuseAreDoneByTheJob(): void
    {
        global $wpdb;
        $meta = TableRegistry::watchMeta();
        self::insert($meta, ['follow_id' => 78, 'batch_id' => WatchBatchAggregator::batchPrefix(self::ALICE) . '1234abcd']);
        $wpdb->failQueriesMatching = '/^DELETE FROM `?' . $meta . '`?\s+WHERE batch_id/';
        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        $wpdb->clearFaultInjection();
        self::assertSame(['watch_batches' => 'failed'], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();

        self::assertSame(0, self::rowCount($meta, 'follow_id', 78));
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
    }

    /** Main logged a failure and left it; the step tries again, and the page is counted then. */
    public function testPageWatchesThatRefuseAreDoneByTheJobAndThePageIsCounted(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $wpdb->failQueriesMatching = '/^\s*DELETE FROM `?' . TableRegistry::pageFollows() . '/';
        $toCount = static fn (): int => self::rowCount(TableRegistry::dirtyQueue(), 'page_id', self::WATCHED_PAGE + self::ALICE);

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        $wpdb->clearFaultInjection();
        self::assertSame(['page_watches' => 'failed'], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
        self::assertSame(0, $toCount());

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();

        self::assertSame(0, self::rowCount(TableRegistry::pageFollows(), 'user_id', self::ALICE));
        self::assertSame(1, $toCount());
    }

    /** Stokes and marks only had an index that starts with the post. */
    public function testTheMembersRowsAreFoundThroughAnIndex(): void
    {
        global $wpdb;
        foreach ([TableRegistry::stokes(), TableRegistry::helpfulMarks()] as $table) {
            for ($i = 1; $i <= 300; $i++) {
                self::insert($table, ['act_id' => 500000 + $i, 'user_id' => $i <= 2 ? self::ALICE : 970000 + $i]);
            }
            $wpdb->query("ANALYZE TABLE `{$table}`");
            $plan = $wpdb->get_row($wpdb->prepare("EXPLAIN DELETE FROM `{$table}` WHERE `user_id` = %d LIMIT %d", self::ALICE, 1000));
            self::assertSame('idx_user_id', $plan->key ?? null, (string) json_encode($plan));
        }
        $meta = TableRegistry::watchMeta();
        for ($i = 1; $i <= 300; $i++) {
            self::insert($meta, ['follow_id' => $i, 'batch_id' => WatchBatchAggregator::batchPrefix($i <= 2 ? self::ALICE : 970000 + $i) . $i]);
        }
        $wpdb->query("ANALYZE TABLE `{$meta}`");
        $plan = $wpdb->get_row($wpdb->prepare("EXPLAIN DELETE FROM {$meta} WHERE batch_id LIKE %s LIMIT %d", WatchBatchAggregator::batchPrefix(self::ALICE) . '%', 1000));
        self::assertSame('idx_batch_id', $plan->key ?? null, (string) json_encode($plan));
    }

    public function testTheirVotesStopCountingAndTheirOpenDisputesAreClosed(): void
    {
        $this->fillEverything(self::ALICE);
        $this->fillEverything(self::BOB);

        \wp_delete_user(self::ALICE);

        global $wpdb;
        $votes = TableRegistry::votes();
        self::assertSame('0', $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$votes}` WHERE voter_user_id = %d AND status = 1", self::ALICE)));
        self::assertSame('1', $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$votes}` WHERE voter_user_id = %d AND status = 1", self::BOB)));

        $disputes = DisputeRepository::disputes_table();
        $statuses = static fn (int $id): array => $wpdb->get_col($wpdb->prepare("SELECT status FROM `{$disputes}` WHERE reporter_id = %d OR voter_id = %d", $id, $id));
        self::assertSame(['dismissed', 'dismissed'], $statuses(self::ALICE));
        self::assertSame(['reviewing', 'reviewing'], $statuses(self::BOB));
    }

    /** @return iterable<string, array{int, string, int}> whose review, a read that fails, score rows afterwards */
    public static function reviewedMembers(): iterable
    {
        yield 'their account is gone'             => [self::ALICE, '', 0];
        yield 'whether it is gone cannot be read' => [self::ALICE, 'SELECT ID, user_login FROM', 1];
        yield 'a member with an account'          => [self::BOB, '', 1];
    }

    /**
     * What others wrote about them goes as the reviews of a deleted page do,
     * also what staff or a dispute had removed.
     */
    public function testReviewsAboutThemAndTheDisputesOnThoseGo(): void
    {
        global $wpdb;
        $votes    = TableRegistry::votes();
        $disputes = DisputeRepository::disputes_table();
        $reviews  = [];
        foreach ([self::ALICE, self::BOB] as $about) {
            foreach ([VoteRepository::STATUS_ACTIVE, VoteRepository::STATUS_DISPUTE_REMOVED, VoteRepository::STATUS_MODERATION_REMOVED] as $i => $status) {
                self::insert($votes, ['voter_user_id' => self::OTHER - $i, 'page_id' => MemberSelfPageService::selfPageId($about), 'vote_type' => -1, 'explanation' => 'Never answers.', 'status' => $status]);
                $reviews[$about][] = (int) $wpdb->insert_id;
                self::insert($disputes, ['page_id' => MemberSelfPageService::selfPageId($about), 'vote_id' => (int) $wpdb->insert_id, 'reporter_id' => $about, 'voter_id' => self::OTHER - $i, 'status' => $i === 0 ? 'reviewing' : 'accepted']);
            }
        }
        // On a page, what a dispute removed stands.
        foreach ([VoteRepository::STATUS_ACTIVE, VoteRepository::STATUS_DISPUTE_REMOVED, VoteRepository::STATUS_MODERATION_REMOVED] as $i => $status) {
            self::insert($votes, ['voter_user_id' => self::OTHER - $i, 'page_id' => self::BOB, 'vote_type' => 1, 'status' => $status]);
        }
        self::assertTrue(PageReadModelRepository::softDeleteVotesForPage(self::BOB));
        self::assertSame(['0', '2', '0'], $wpdb->get_col($wpdb->prepare("SELECT status FROM `{$votes}` WHERE page_id = %d ORDER BY id", self::BOB)));
        $wpdb->delete($votes, ['page_id' => self::BOB]);

        // A page with the member's own number is not theirs.
        self::insert($votes, ['voter_user_id' => self::OTHER, 'page_id' => self::ALICE, 'vote_type' => 1, 'status' => 1]);
        $statuses = static fn (int $about): array => array_map('intval', $wpdb->get_col("SELECT status FROM `{$votes}` WHERE id IN (" . implode(',', $reviews[$about]) . ') ORDER BY id'));
        $bob      = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$votes}` WHERE page_id = %d ORDER BY id", MemberSelfPageService::selfPageId(self::BOB)));

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(array_fill(0, 3, VoteRepository::STATUS_REMOVED), $statuses(self::ALICE));
        self::assertSame([], (new VoteRepository())->findManyActiveByIds($reviews[self::ALICE]), 'no card in the feed any more');
        self::assertSame(0, self::rowCount($disputes, 'page_id', MemberSelfPageService::selfPageId(self::ALICE)));
        self::assertEquals($bob, $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$votes}` WHERE page_id = %d ORDER BY id", MemberSelfPageService::selfPageId(self::BOB))));
        self::assertSame(3, self::rowCount($disputes, 'page_id', MemberSelfPageService::selfPageId(self::BOB)));
        self::assertSame('1', $wpdb->get_var($wpdb->prepare("SELECT status FROM `{$votes}` WHERE page_id = %d", self::ALICE)));

        $restored = Plugin::instance()->voteRemovalService()->restoreModeratedVotesCastBy([self::OTHER - 2], 'admin_restore_votes', 0);
        self::assertSame([$reviews[self::BOB][2]], $restored['vote_ids'], 'only the one about the member who is still here');

        $wpdb->query($wpdb->prepare("UPDATE `{$votes}` SET updated_at = DATE_SUB(NOW(), INTERVAL %d DAY)", BCC_TRUST_CLEANUP_VOTES + 2));
        (new VoteRepository())->cleanupOldDeleted();
        self::assertSame([], $statuses(self::ALICE), 'the rows and their text are gone');
        self::assertSame([1, 2, 1], $statuses(self::BOB));
    }

    /** @return iterable<string, array{string, string, list<int>}> table, statement, active reviews and disputes that are left */
    public static function endsThatRefuse(): iterable
    {
        yield 'the reviews'           => [TableRegistry::votes(), 'UPDATE `?%s`? SET status = 0 WHERE page_id', [1, 1]];
        yield 'the disputes on those' => [DisputeRepository::disputes_table(), 'DELETE FROM `?%s`? WHERE `page_id`', [0, 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('endsThatRefuse')]
    public function testReviewsAboutThemThatRefuseAreDoneByTheJob(string $table, string $statement, array $left): void
    {
        global $wpdb;
        $page = MemberSelfPageService::selfPageId(self::ALICE);
        self::insert(TableRegistry::votes(), ['voter_user_id' => self::OTHER, 'page_id' => $page, 'vote_type' => 1, 'status' => 1]);
        self::insert(DisputeRepository::disputes_table(), ['page_id' => $page]);
        $now = static fn (): array => [
            (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . TableRegistry::votes() . ' WHERE page_id = %d AND status = 1', $page)),
            self::rowCount(DisputeRepository::disputes_table(), 'page_id', $page),
        ];
        $wpdb->failQueriesMatching = '/^\s*' . sprintf($statement, $table) . '/';

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(['reviews_about_them' => 'failed'], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
        self::assertSame($left, $now());

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();
        self::assertSame([0, 0], $now());
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
    }

    /**
     * A review that was being written while the account went can be removed
     * and restored later. That brings neither the score row nor its history
     * back.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reviewedMembers')]
    public function testALaterChangeOfAReviewWritesNoScoreForADeletedAccount(int $about, string $unreadable, int $rows): void
    {
        global $wpdb;
        $page     = MemberSelfPageService::selfPageId($about);
        $reviewer = self::OTHER;
        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        self::insert(TableRegistry::votes(), ['voter_user_id' => $reviewer, 'page_id' => $page, 'vote_type' => 1, 'status' => 1]);
        self::assertSame(0, self::rowCount(TableRegistry::scores(), 'page_id', $page));
        ScoreMutationLogger::register();
        $wpdb->failQueriesMatching = $unreadable === '' ? null : "/{$unreadable}/";

        $service = Plugin::instance()->voteRemovalService();
        $removed = $service->removeVotesCastBy([$reviewer], 'admin_clear_votes', 0);
        self::assertSame([1, 1, 0], [$removed['removed'], $removed['recalculated'], $removed['queued']]);
        self::assertSame($rows, self::rowCount(TableRegistry::scores(), 'page_id', $page));
        $restored = $service->restoreModeratedVotesCastBy([$reviewer], 'admin_restore_votes', 0);
        self::assertSame([1, 1, 0], [$restored['removed'], $restored['recalculated'], $restored['queued']]);
        Plugin::instance()->memberSelfPageService()->ensureSelfPage($about);

        self::assertSame($unreadable !== '', $wpdb->injectedFailures > 0);
        $wpdb->clearFaultInjection();
        self::assertSame($rows, self::rowCount(TableRegistry::scores(), 'page_id', $page));
        self::assertSame($rows > 0, self::rowCount(TableRegistry::scoreEvents(), 'page_id', $page) > 0);
    }

    /** Each delete made to fail once: the others finish, and the job finishes this one. */
    public function testATableThatRefusesIsDoneByTheJob(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $patterns                   = TableRegistry::patterns();
        $wpdb->failQueriesMatching = '/^DELETE FROM `' . $patterns . '`/';

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        $row = (new MemberErasureRepository())->find(self::ALICE);
        self::assertSame(['patterns' => 'failed'], $row['open_steps'] ?? null);
        self::assertSame(1, self::rowCount($patterns, 'user_id', self::ALICE));

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();

        self::assertSame(0, self::rowCount($patterns, 'user_id', self::ALICE));
        self::assertNull((new MemberErasureRepository())->find(self::ALICE)['next_run_at'] ?? null);
    }

    /** The links refuse once: no sign-in lands in the missing account for good, and no address stays behind. */
    public function testWalletLinksThatRefuseAreRemovedByTheJobAndTheWalletIsFree(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $links = WalletRepository::table();
        $link  = $wpdb->get_row($wpdb->prepare("SELECT chain_id, wallet_address FROM {$links} WHERE user_id = %d", self::ALICE));
        self::assertIsObject($link);
        [$chain, $address]         = [(int) $link->chain_id, (string) $link->wallet_address];
        $wpdb->failQueriesMatching = '/^DELETE FROM `' . $links . '`/';

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame('failed', (new MemberErasureRepository())->find(self::ALICE)['open_steps']['wallets'] ?? null);
        self::assertTrue(WalletRepository::existsForOtherUser(0, $chain, $address), 'until then a sign-up is refused');

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();

        self::assertSame(0, WalletRepository::findUserIdByAddress($chain, $address));
        self::assertFalse(WalletRepository::existsForOtherUser(0, $chain, $address), 'the wallet can sign up again');
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
    }

    /** WordPress can't remove the account: the wallet stays, and the next try finishes everything. */
    public function testAnAccountThatStaysKeepsItsWalletAndTheNextTryDeletesIt(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $wpdb->failQueriesMatching = '/^DELETE FROM `' . $wpdb->users . '`/';

        self::assertFalse(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(1, self::rowCount(WalletRepository::table(), 'user_id', self::ALICE));

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        foreach (self::places(self::ALICE) as [$table, $column, $number]) {
            self::assertSame(0, self::rowCount($table, $column, $number), "{$table}.{$column}");
        }
        self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
    }

    /** WordPress stops between the details and the account; staff delete it once more. */
    public function testAHalfDeletedAccountKeepsItsWalletsAndWaitsForStaff(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        self::insert($wpdb->usermeta, ['user_id' => self::ALICE, 'meta_key' => $wpdb->prefix . 'capabilities', 'meta_value' => 'a:0:{}']);
        // A handle that is not the one in the login: only the details know it.
        self::assertSame(1, $wpdb->update($wpdb->usermeta, ['meta_value' => 'alice_now'], ['user_id' => self::ALICE, 'meta_key' => HandleService::META_HANDLE]));
        $repository = new MemberErasureRepository();
        self::assertTrue($repository->isComplete(self::ALICE, HandleService::META_HANDLE));
        self::assertFalse($repository->isComplete(self::BOB, HandleService::META_HANDLE), 'no role');
        $wpdb->failQueriesMatching = '/^DELETE FROM `' . $wpdb->users . '`/';

        self::assertFalse(MemberErasure::deleteAccount(self::ALICE));

        $wpdb->clearFaultInjection();
        self::assertFalse($repository->isComplete(self::ALICE, HandleService::META_HANDLE));
        self::assertSame(1, self::rowCount(WalletRepository::table(), 'user_id', self::ALICE));

        $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();
        self::assertSame('failed', $repository->find(self::ALICE)['open_steps']['account'] ?? null);
        self::assertTrue($repository->accountExists(self::ALICE));
        self::assertSame(1, self::rowCount(WalletRepository::table(), 'user_id', self::ALICE));
        self::assertSame([true, false], [GoneHandles::isTaken('alice_now'), GoneHandles::isTaken('nobody_yet')], 'the handle stays reserved');
        $health = MemberErasureJob::contributeHealth([])['member_erasure'];
        self::assertSame('stuck', $health['state']);
        self::assertCount(1, $health['needs_staff']);
        self::assertStringContainsString((string) self::ALICE, $health['needs_staff'][0]);

        self::assertTrue(\wp_delete_user(self::ALICE));
        foreach (self::places(self::ALICE) as [$table, $column, $number]) {
            self::assertSame(0, self::rowCount($table, $column, $number), "{$table}.{$column}");
        }
        self::assertSame([], $repository->find(self::ALICE)['open_steps'] ?? null);
    }

    /** An update that fails used to be committed with the others; now nothing is, and it runs again. */
    public function testDisputesAndReportsAreClosedAllOrNotAtAll(): void
    {
        global $wpdb;
        $this->fillEverything(self::ALICE);
        $disputes = DisputeRepository::disputes_table();
        $reports  = UserReportRepository::user_reports_table();
        $open     = static fn (): string => (string) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$disputes}` WHERE (reporter_id = %d OR voter_id = %d) AND status = 'reviewing'", self::ALICE, self::ALICE));

        $wpdb->failQueriesMatching = '/^\s*UPDATE ' . $reports . '/';
        self::assertFalse(DisputeRepository::cleanupForDeletedUser(self::ALICE)['committed']);
        self::assertSame('2', $open());

        $wpdb->failQueriesMatching = '/SET review_deleted_at = NULL/';
        self::assertFalse(DisputeRepository::cleanupForDeletedUser(self::ALICE)['committed']);
        self::assertSame('2', $open());

        $wpdb->failQueriesMatching = '/^DELETE FROM `' . $reports . '` WHERE `reported_id`/';
        self::assertFalse(DisputeRepository::deleteForUser(self::ALICE));
        $wpdb->clearFaultInjection();
        self::assertSame(1, self::rowCount($reports, 'reporter_id', self::ALICE), 'the first delete was taken back');

        self::assertTrue(DisputeRepository::cleanupForDeletedUser(self::ALICE)['committed']);
        self::assertTrue(DisputeRepository::deleteForUser(self::ALICE));
        self::assertSame('0', $open());
    }

    /** What others wrote on their profile goes; on other profiles and under posts nothing does. */
    public function testPostsOnTheirProfileGoAlsoWhenARunStoppedInBetween(): void
    {
        global $wpdb;
        require_once __DIR__ . '/PeepSoActivitiesTable.php';
        $created    = PeepSoActivitiesTable::ensure();
        $activities = PeepSoActivitiesTable::name();
        $clean      = static function () use ($activities): void {
            global $wpdb;
            $wpdb->query("DELETE FROM {$activities} WHERE act_id BETWEEN 986000 AND 986999");
            $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN 986000 AND 986999");
        };
        $post = static function (int $id, int $owner, int $module, string $type = 'peepso-post') use ($activities): void {
            self::insert($GLOBALS['wpdb']->posts, ['ID' => $id, 'post_type' => $type, 'post_status' => 'publish']);
            self::insert($activities, [
                'act_id' => $id, 'act_owner_id' => $owner, 'act_module_id' => $module, 'act_external_id' => $id, 'act_ip' => '192.0.2.1', 'act_description' => 'text',
            ]);
        };
        $left = static fn (string $table, string $column): array => array_map('intval', $GLOBALS['wpdb']->get_col("SELECT {$column} FROM {$table} WHERE {$column} BETWEEN 986000 AND 986999 ORDER BY {$column}"));

        try {
            $clean();
            foreach (range(986001, 986060) as $id) {
                $post($id, self::ALICE, 209);
            }
            $post(986101, self::BOB, 209);
            $post(986102, self::ALICE, 1, 'peepso-comment');

            // The posts go, their activity rows can't: the next run finds those by the profile's owner.
            $wpdb->failQueriesMatching = '/^DELETE FROM ' . $activities . '/';
            self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
            self::assertSame(1, $wpdb->injectedFailures);
            $wpdb->clearFaultInjection();
            self::assertSame(['on_profile' => 'failed'], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
            self::assertSame([...range(986051, 986060), 986101, 986102], $left($wpdb->posts, 'ID'));
            self::assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$activities} WHERE act_id BETWEEN 986001 AND 986050 AND (act_ip <> '' OR act_description IS NOT NULL)"));

            $wpdb->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
            MemberErasureJob::run();
            self::assertSame([], (new MemberErasureRepository())->find(self::ALICE)['open_steps'] ?? null);
            self::assertSame([986101, 986102], $left($wpdb->posts, 'ID'));
            self::assertSame([986101, 986102], $left($activities, 'act_id'));
        } finally {
            $wpdb->clearFaultInjection();
            $clean();
            if ($created) {
                $wpdb->query("DROP TABLE {$activities}");
            }
        }
    }

    // ── the to-do table ─────────────────────────────────────────────────

    public function testARowIsWrittenTakenOverStoredAndRemoved(): void
    {
        $repository = new MemberErasureRepository();
        self::assertNull($repository->find(self::ALICE));

        self::assertTrue($repository->open(self::ALICE, '2026-12-24 08:00:00', 'member', false, ['votes' => 'open'], '2026-12-24 08:05:00'));
        self::assertTrue($repository->save(self::ALICE, ['votes' => 'failed'], 3, '2026-12-24 14:00:00'));
        self::assertSame([
            'user_id' => self::ALICE, 'requested_at' => '2026-12-24 08:00:00', 'started_by' => 'member', 'was_staff' => false,
            'open_steps' => ['votes' => 'failed'], 'tries' => 3, 'next_run_at' => '2026-12-24 14:00:00',
        ], $repository->find(self::ALICE));

        self::assertTrue($repository->open(self::ALICE, '2026-12-25 08:00:00', 'staff', true, ['push' => 'open'], '2026-12-25 08:05:00'));
        self::assertSame([
            'user_id' => self::ALICE, 'requested_at' => '2026-12-25 08:00:00', 'started_by' => 'staff', 'was_staff' => true,
            'open_steps' => ['push' => 'open'], 'tries' => 0, 'next_run_at' => '2026-12-25 08:05:00',
        ], $repository->find(self::ALICE));

        self::assertTrue($repository->save(self::ALICE, [], 0, null));
        self::assertNull($repository->find(self::ALICE)['next_run_at'] ?? null);
        self::assertSame([], $repository->soonest(20), 'a finished row is not in the list');
        self::assertTrue($repository->remove(self::ALICE));
        self::assertNull($repository->find(self::ALICE));
    }

    /** One index range, also when the table is mostly finished rows. */
    public function testTheJobsQueryIsServedByItsIndex(): void
    {
        global $wpdb;
        $repository = new MemberErasureRepository();
        for ($i = 1; $i <= 300; $i++) {
            $repository->open(970000 + $i, '2026-12-01 00:00:00', 'member', false, ['push' => 'open'], sprintf('2026-12-24 08:%02d:00', $i % 60));
            if ($i > 3) {
                $repository->save(970000 + $i, [], 0, null);
            }
        }
        $wpdb->query('ANALYZE TABLE ' . TableRegistry::memberErasures());

        self::assertSame([970001, 970002, 970003], array_column($repository->soonest(20), 'user_id'));
        $plan = $wpdb->get_row(
            'EXPLAIN SELECT user_id, requested_at, started_by, was_staff, open_steps, tries, next_run_at
               FROM ' . TableRegistry::memberErasures() . '
              WHERE next_run_at IS NOT NULL
              ORDER BY next_run_at ASC
              LIMIT 20'
        );
        self::assertSame('idx_next_run', $plan->key ?? null, (string) json_encode($plan));
        self::assertSame('range', $plan->type ?? null);
        self::assertStringNotContainsString('filesort', (string) ($plan->Extra ?? ''));
        self::assertSame(['open' => 3, 'failing' => 0, 'overdue' => 3], $repository->counters(5, '2026-12-02 00:00:00'));
    }

    public function testAMissingTableIsCreatedAndAFailedReadIsNeverAnAnswer(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE ' . TableRegistry::memberErasures());
        self::assertTrue((new MemberErasureRepository())->open(self::ALICE, '2026-12-24 08:00:00', 'member', false, [], '2026-12-24 08:05:00'));

        foreach ([
            'soonest'       => static fn (MemberErasureRepository $r): array => $r->soonest(20),
            'find'          => static fn (MemberErasureRepository $r): ?array => $r->find(self::ALICE),
            'accountExists' => static fn (MemberErasureRepository $r): bool => $r->accountExists(self::ALICE),
            'countRows'     => static fn (MemberErasureRepository $r): int => $r->countRows(TableRegistry::patterns(), 'user_id', self::ALICE),
        ] as $name => $read) {
            $wpdb->failQueriesMatching = '/^\s*SELECT/';
            try {
                $read(new MemberErasureRepository());
                self::fail($name . ' answered');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            } finally {
                $wpdb->clearFaultInjection();
            }
        }
        self::assertTrue((new MemberErasureRepository())->accountExists(self::ALICE));
        self::assertFalse((new MemberErasureRepository())->accountExists(self::OTHER));
    }

    public function testADeleteGoesInBatches(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::insert(TableRegistry::patterns(), ['user_id' => self::ALICE]);
        }
        self::insert(TableRegistry::patterns(), ['user_id' => self::BOB]);
        $repository = new MemberErasureRepository();

        self::assertSame([2, 2, 1, 0], array_map(
            static fn (): ?int => $repository->deleteBatch(TableRegistry::patterns(), 'user_id', self::ALICE, 2),
            range(1, 4)
        ));
        self::assertSame(1, self::rowCount(TableRegistry::patterns(), 'user_id', self::BOB));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** One row of the member in every place a step empties, and what the special steps look for. */
    private function fillEverything(int $userId): void
    {
        foreach (self::places($userId) as [$table, $column, $number]) {
            $row = [$column => $number];
            foreach ([['source_user_id', 'target_user_id'], ['reporter_id', 'reported_id']] as $pair) {
                if (in_array($column, $pair, true) && $table !== TableRegistry::validatorStepUps()) {
                    $row[$pair[0] === $column ? $pair[1] : $pair[0]] = self::OTHER;
                }
            }
            if ($table === TableRegistry::pageFollows()) {
                $row['page_id'] = self::WATCHED_PAGE + $userId;
            }
            self::insert($table, $row);
        }

        global $wpdb;
        foreach ([[$userId, self::OTHER], [self::OTHER, $userId]] as [$by, $whom]) {
            self::insert($wpdb->prefix . 'peepso_user_followers', ['uf_active_user_id' => $by, 'uf_passive_user_id' => $whom]);
            self::insert(TableRegistry::watchMeta(), ['follow_id' => (int) $wpdb->insert_id]);
        }
        self::insert(NftHoldingsRepository::table(), [
            'wallet_link_id' => (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . WalletRepository::table() . ' WHERE user_id = %d', $userId)),
        ]);
        self::insert(TableRegistry::trustAttestations(), ['attestor_user_id' => self::OTHER, 'target_kind' => 'user_profile', 'target_id' => $userId]);
        self::insert(TableRegistry::targetDivergenceState(), ['target_kind' => 'user_profile', 'target_id' => $userId]);
        self::insert(TableRegistry::scores(), [
            'page_id' => MemberSelfPageService::selfPageId($userId), 'category_id' => 0, 'page_owner_id' => $userId, 'reputation_tier' => 'neutral',
        ]);
        self::insert(TableRegistry::votes(), [
            'voter_user_id' => $userId, 'page_id' => MemberSelfPageService::selfPageId(self::OTHER), 'vote_type' => 1, 'status' => 1,
        ]);
        foreach (['reporter_id' => 'voter_id', 'voter_id' => 'reporter_id'] as $mine => $theirs) {
            self::insert(DisputeRepository::disputes_table(), [$mine => $userId, $theirs => self::OTHER, 'status' => 'reviewing']);
        }
    }

    /**
     * Insert a row; every column that needs a value and has none gets one
     * that fits its type.
     *
     * @param array<string, int|string> $values
     */
    private static function insert(string $table, array $values): void
    {
        global $wpdb;
        $columns = $wpdb->get_results($wpdb->prepare(
            "SELECT COLUMN_NAME AS name, DATA_TYPE AS type, COLUMN_TYPE AS full_type, CHARACTER_MAXIMUM_LENGTH AS size
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
                AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL
                AND EXTRA NOT LIKE '%%auto_increment%%' AND EXTRA NOT LIKE '%%GENERATED%%'",
            $table
        ));
        foreach ((array) $columns as $column) {
            if (array_key_exists($column->name, $values)) {
                continue;
            }
            $n                       = ++self::$counter;
            $values[$column->name] = match (true) {
                $column->type === 'enum'                                          => explode("'", (string) $column->full_type)[1],
                str_contains((string) $column->type, 'int')                     => $column->type === 'tinyint' ? 1 : $n,
                in_array($column->type, ['decimal', 'float', 'double'], true)   => 1,
                in_array($column->type, ['datetime', 'timestamp'], true)        => gmdate('Y-m-d H:i:s'),
                $column->type === 'date'                                          => gmdate('Y-m-d'),
                default                                                           => substr('t' . $n, 0, (int) ($column->size ?: 20)),
            };
        }
        self::assertNotFalse($wpdb->insert($table, $values), $table . ': ' . $wpdb->last_error);
    }

    private static function rowCount(string $table, string $column, int $number): int
    {
        return (new MemberErasureRepository())->countRows($table, $column, $number);
    }

    /** @return array<string, int> every table of the database */
    private static function rowsPerTable(): array
    {
        global $wpdb;
        $rows = [];
        foreach ($wpdb->get_col("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'") as $table) {
            $rows[(string) $table] = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        }

        return $rows;
    }

    /** @return array<string, mixed> a member's rows, whole, in every place a step empties */
    private static function rowsOf(int $userId): array
    {
        global $wpdb;
        $rows = [];
        foreach (self::places($userId) as [$table, $column, $number]) {
            $rows["{$table}.{$column}"] = json_encode($wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` WHERE `{$column}` = %d", $number)));
        }

        return $rows;
    }

    private static function installMissingTables(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Support/MemberErasureTables.php';
        MemberErasureTables::ensure();
        foreach (array_unique(array_merge(
            array_column(self::places(self::ALICE), 0),
            [TableRegistry::targetDivergenceState(), $wpdb->prefix . 'peepso_user_followers', TableRegistry::watchMeta(), TableRegistry::dirtyQueue(), TableRegistry::memberErasures(), TableRegistry::goneHandles(), NftHoldingsRepository::table(), TableRegistry::scores(), TableRegistry::votes(), DisputeRepository::disputes_table()]
        )) as $table) {
            $wpdb->query("DELETE FROM `{$table}`");
        }
        foreach ([$wpdb->users => 'ID', $wpdb->usermeta => 'user_id'] as $table => $column) {
            $wpdb->query("DELETE FROM `{$table}` WHERE {$column} BETWEEN 986700 AND 986799");
        }
    }
}
