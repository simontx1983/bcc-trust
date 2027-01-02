<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\MemberErasure;
use BCC\Trust\Core\Services\MemberErasureJob;
use BCC\Trust\Core\Services\MemberErasureSteps;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Tests\Support\CronHealState;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Deleting an account removes what it should, also when something fails or
 * the time runs out: the row first, the account, the rest, and the job for
 * what is left.
 *
 * Real code: MemberErasure, MemberErasureSteps, MemberErasureJob and
 * UserLifecycleService's hooks, over member-erasure-stubs.php.
 * MemberErasureIntegrationTest runs the statements on a real database.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberErasureTest extends TestCase
{
    private const ALICE = 10;
    private const BOB   = 20;
    private const STAFF = 1;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/member-erasure-stubs.php';
        \ErasureWorld::reset();
        \ErasureWorld::$users       = [self::ALICE => true, self::BOB => true, self::STAFF => true];
        \ErasureWorld::$currentUser = self::ALICE;
        CronHealState::$active      = true;
        CronHealState::$now         = &\ErasureWorld::$now;
        (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->register();
    }

    // ── one deletion ────────────────────────────────────────────────────

    public function testTheRowAndTheHandlesComeFirstAndTheAccountGoesBeforeTheRest(): void
    {
        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        $events = \ErasureWorld::$events;
        self::assertSame(['row:10', 'handles:10', 'postViews:10', 'votes:10'], array_slice($events, 0, 4));
        self::assertSame(
            ['claim:10', 'operator:10', 'wordpress:10', 'nftHoldings:10', 'nftSelection:10', 'claim:10', 'wallet:10', 'claim:10', 'signal:10'],
            array_slice($events, 4, 9),
            'the claims end while the account exists, then the operator profile; the wallets go right after the account, the holdings before the links they are found through, and the claims before and after those'
        );
        self::assertSame([
            'memberInfo:10', 'selfPage:10', 'fingerprints.user_id:10', 'fraudAnalysis.user_id:10',
            'disputes:10', 'disputeCache:5', 'reviewsAbout:10', 'disputesOnReviews:10', // before the edges, which are written from active reviews
            'edges.source_user_id:10', 'edges.target_user_id:10', 'questLog.user_id:10', 'patterns.user_id:10',
            'suspensions.user_id:10', 'pageFlags.user_id:10', 'scoreEvents.actor_user_id:10', 'digestSends.user_id:10',
            'userVerifications.user_id:10', 'push:10', 'attestations:10', 'reports:10',
            'divergence:10', 'scoreVelocity.page_id:10', 'scoreEvents.page_id:10', 'pageFlags.page_id:10', 'dirtyQueue.page_id:10',
            'attestorReliabilityCache.user_id:10',
            'rankState.user_id:10', 'rankPending.user_id:10', 'rankEvents.subject_user_id:10', 'tierDays.user_id:10', 'loginDays.user_id:10',
            'pageWatches:10', 'watchMeta:10', 'watchBatches.user_id:10', 'stokes.user_id:10', 'helpfulMarks.user_id:10',
            'photoAlts.owner_id:10', 'collectionSignal.user_id:10', 'validatorStepUps.user_id:10', 'validatorStepUps.target_user_id:10', 'on_profile:10',
        ], array_slice($events, 13));

        self::assertArrayNotHasKey(self::ALICE, \ErasureWorld::$users);
        self::assertSame([], \ErasureWorld::$locks, 'no lock is left behind');
        self::assertSame([], self::errors());
    }

    /** The later rounds count from this row, so it stays; the job no longer looks at it. */
    public function testAFinishedRowStaysAndIsNotLookedAtAgain(): void
    {
        MemberErasure::deleteAccount(self::ALICE);

        self::assertSame([
            'open_steps'   => [],
            'tries'        => 0,
            'next_run_at'  => null,
            'user_id'      => self::ALICE,
            'requested_at' => self::at(0),
            'started_by'   => 'member',
            'was_staff'    => false,
        ], \ErasureWorld::$rows[self::ALICE]);

        \ErasureWorld::$now    += 90 * 86400;
        \ErasureWorld::$events  = [];
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$events);
        self::assertSame([], \ErasureWorld::$metrics);
    }

    /** wp-admin calls WordPress directly: same row, same steps, signals and disputes included. */
    public function testADeletionInWpAdminRunsTheSameList(): void
    {
        MemberErasure::deleteAccount(self::ALICE);
        $ours = str_replace(':10', ':20', implode("\n", \ErasureWorld::$events));

        \ErasureWorld::$events      = [];
        \ErasureWorld::$currentUser = self::STAFF;
        \ErasureWorld::$admins      = [self::BOB => true];
        self::assertTrue(\wp_delete_user(self::BOB));

        self::assertSame($ours, implode("\n", \ErasureWorld::$events));
        self::assertContains('signal:20', \ErasureWorld::$events);
        self::assertContains('disputes:20', \ErasureWorld::$events);
        self::assertSame('staff', \ErasureWorld::$rows[self::BOB]['started_by']);
        self::assertTrue(\ErasureWorld::$rows[self::BOB]['was_staff']);
        self::assertSame(
            [[self::ALICE, 'member', self::ALICE], [self::BOB, 'staff', self::STAFF]],
            array_values(array_unique(ClaimService::$purges, SORT_REGULAR)),
            'every try names the one who started it'
        );
        self::assertSame([true, false, false], array_slice(ClaimService::$accountExists, 0, 3), 'every claim row goes, once the account is gone');
        self::assertSame([], \ErasureWorld::$locks);
    }

    // ── a deletion that stops ───────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function stops(): iterable
    {
        yield 'the row was not written'  => ['row'];
        yield 'the handles were not'     => ['handles'];
        yield 'the lookup failed'        => ['lookup'];
        yield 'another deletion runs'    => ['lock'];
    }

    private static function make(string $stop): void
    {
        match ($stop) {
            'row'     => \ErasureWorld::$rowFails = true,
            'handles' => \ErasureWorld::$handlesFail = true,
            'lookup'  => \ErasureWorld::$lookupFails = true,
            'lock'    => \ErasureWorld::$foreign['bcc_member_erasure_10'] = true,
        };
    }

    #[DataProvider('stops')]
    public function testAStopLeavesTheAccountAndItsDataAsTheyWere(string $stop): void
    {
        self::make($stop);

        self::assertFalse(MemberErasure::deleteAccount(self::ALICE));

        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$users);
        self::assertSame([], array_diff(\ErasureWorld::$events, ['row:10', 'handles:10']), 'nothing was touched');
        self::assertSame([], \ErasureWorld::$locks);
        if ($stop !== 'handles') {
            self::assertSame([], \ErasureWorld::$handles, 'without a row nobody would take the handles off again');
        }
    }

    #[DataProvider('stops')]
    public function testWpAdminStopsBeforeAnybodyElseHearsOfIt(string $stop): void
    {
        self::make($stop);
        $heard = false;
        \add_action('delete_user', static function () use (&$heard): void {
            $heard = true;
        });

        try {
            \wp_delete_user(self::ALICE);
            self::fail('the request has to end');
        } catch (\ErasureDied $e) {
            self::assertStringContainsString('This account was not deleted, and nothing about it was changed.', $e->getMessage());
        }

        self::assertFalse($heard);
        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$users);
        self::assertSame([], \ErasureWorld::$locks);
    }

    /** An account that never came into use would block its handle and email. */
    #[DataProvider('stops')]
    public function testAnUnusedSignUpGoesInAnyCase(string $stop): void
    {
        self::make($stop);
        \ErasureWorld::$currentUser = 0;

        self::assertTrue(MemberErasure::discardSignup(self::ALICE));

        self::assertArrayNotHasKey(self::ALICE, \ErasureWorld::$users);
        if ($stop !== 'lookup') {
            self::assertContains('wallet:10', \ErasureWorld::$events);
            self::assertContains('reports:10', \ErasureWorld::$events, 'the steps run without a row, too');
        }
        self::assertSame([], \ErasureWorld::$locks);
    }

    public function testNobodyIsNeverDeleted(): void
    {
        self::assertFalse(MemberErasure::deleteAccount(0));
        self::assertFalse(MemberErasure::discardSignup(-1));
        self::assertSame([], \ErasureWorld::$events);
    }

    /** WordPress answers "deleted" without looking. */
    public function testAnAccountThatIsStillThereKeepsItsDataAndTheMemberIsTold(): void
    {
        \ErasureWorld::$accountStays = true;

        self::assertFalse(MemberErasure::deleteAccount(self::ALICE));

        self::assertNotContains('memberInfo:10', \ErasureWorld::$events);
        self::assertNotSame([], self::errors());
        self::assertSame([], \ErasureWorld::$locks);
    }

    /** The check itself fails: nothing more goes until the job has looked again. */
    public function testAnAccountThatCannotBeCheckedKeepsItsDataUntilTheJobHasLooked(): void
    {
        add_action('delete_user', static function (): void {
            \ErasureWorld::$lookupFails = true;
        }, 99);

        self::assertFalse(MemberErasure::deleteAccount(self::ALICE), 'nobody is told "deleted" as long as it is only probable');

        self::assertNotContains('memberInfo:10', \ErasureWorld::$events);
        self::assertArrayHasKey('member_info', \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([['user_id' => self::ALICE, 'known' => false]], self::errors());

        \ErasureWorld::$lookupFails = false;
        \ErasureWorld::$now        += 300;
        MemberErasureJob::run();

        self::assertContains('memberInfo:10', \ErasureWorld::$events);
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    /** Five minutes later the job finds the living account and takes back what was done. */
    public function testTheJobUndoesADeletionThatDidNotGoThrough(): void
    {
        \ErasureWorld::$handlesFail = true;
        MemberErasure::deleteAccount(self::ALICE);
        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$rows);

        \ErasureWorld::$now += 299;
        MemberErasureJob::run();
        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$rows, 'a request may still be at it');

        \ErasureWorld::$now++;
        \ErasureWorld::$forgetFails = true;
        MemberErasureJob::run();
        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$rows, 'the handles are still on the list, so the row stays');

        \ErasureWorld::$now         += 300;
        \ErasureWorld::$forgetFails  = false;
        \ErasureWorld::$events       = [];
        MemberErasureJob::run();

        self::assertSame([], \ErasureWorld::$rows);
        self::assertSame([], \ErasureWorld::$handles);
        self::assertSame([], \ErasureWorld::$events, 'nothing of the living member is touched');
    }

    /** The second try takes the old row over, with a new date, and really deletes. */
    public function testASecondTryGoesOnAndReallyDeletes(): void
    {
        \ErasureWorld::$handlesFail = true;
        MemberErasure::deleteAccount(self::ALICE);
        \ErasureWorld::$handlesFail = false;
        \ErasureWorld::$now        += 60;

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertArrayNotHasKey(self::ALICE, \ErasureWorld::$users);
        self::assertSame(self::at(0), \ErasureWorld::$rows[self::ALICE]['requested_at']);
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    // ── a step that fails ───────────────────────────────────────────────

    /** @return iterable<string, array{string, string, string}> step, what fails, how */
    public static function failures(): iterable
    {
        yield 'votes'                 => ['votes', 'votes', 'throw'];
        yield 'operator profile'      => ['operator', 'operator', 'false'];
        yield 'member info'           => ['member_info', 'memberInfo', 'false'];
        yield 'self page'             => ['self_page', 'selfPage', 'throw'];
        yield 'push'                  => ['push', 'push', 'false'];
        yield 'attestations'          => ['attestations', 'attestations', 'false'];
        yield 'disputes'              => ['disputes', 'disputes', 'false'];
        yield 'reviews about them'    => ['reviews_about_them', 'reviewsAbout', 'false'];
        yield 'disputes on those'     => ['reviews_about_them', 'disputesOnReviews', 'false'];
        yield 'reports'               => ['reports', 'reports', 'false'];
        yield 'edges, first column'   => ['edges', 'edges.source_user_id', 'false'];
        yield 'edges, second column'  => ['edges', 'edges.target_user_id', 'false'];
        foreach (['fingerprints' => 'fingerprints', 'fraud_analysis' => 'fraudAnalysis', 'quest_log' => 'questLog', 'patterns' => 'patterns', 'suspensions' => 'suspensions', 'page_flags' => 'pageFlags', 'digest_sends' => 'digestSends', 'verifications' => 'userVerifications'] as $step => $table) {
            yield $step => [$step, $table . '.user_id', 'false'];
        }
        yield 'score events'          => ['score_events', 'scoreEvents.actor_user_id', 'false'];
        yield 'divergence row'        => ['own_score_rows', 'divergence', 'false'];
        yield 'page watches'          => ['page_watches', 'pageWatches', 'false'];
        yield 'watch details'         => ['watch_batches', 'watchMeta', 'false'];
        foreach ([
            'own_score_rows'   => ['scoreVelocity.page_id', 'scoreEvents.page_id', 'pageFlags.page_id', 'dirtyQueue.page_id'],
            'reliability'      => ['attestorReliabilityCache.user_id'],
            'rank'             => ['rankState.user_id', 'rankPending.user_id', 'rankEvents.subject_user_id', 'tierDays.user_id', 'loginDays.user_id'],
            'watch_batches'    => ['watchBatches.user_id'],
            'reactions'        => ['stokes.user_id', 'helpfulMarks.user_id'],
            'photo_texts'      => ['photoAlts.owner_id'],
            'collection_votes' => ['collectionSignal.user_id'],
            'staff_checks'     => ['validatorStepUps.user_id', 'validatorStepUps.target_user_id'],
        ] as $step => $places) {
            foreach ($places as $place) {
                yield "{$step}: {$place}" => [$step, $place, 'false'];
            }
        }
    }

    #[DataProvider('failures')]
    public function testOneFailedStepStaysOpenAndTheOthersFinish(string $step, string $what, string $how): void
    {
        \ErasureWorld::$fails[$what] = $how;

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE), 'the account is gone; the member is not held up');

        $row = \ErasureWorld::$rows[self::ALICE];
        self::assertSame([$step => 'failed'], $row['open_steps']);
        self::assertSame(1, $row['tries']);
        self::assertSame(self::at(300), $row['next_run_at']);
        self::assertContains([10, $step], array_map(static fn (array $c): array => [$c['user_id'], $c['step'] ?? ''], self::errors()));

        \ErasureWorld::$fails  = [];
        \ErasureWorld::$now   += 300;
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertNull(\ErasureWorld::$rows[self::ALICE]['next_run_at']);
    }

    /** Today's wallet deletes don't say whether they ran: what is left tells. */
    #[DataProvider('walletTables')]
    public function testWalletRowsThatAreLeftKeepTheStepOpen(string $table): void
    {
        \ErasureWorld::$held["{$table}.user_id.10"] = 3;
        \ErasureWorld::$fails[$table]               = 'false';

        MemberErasure::deleteAccount(self::ALICE);
        self::assertSame(($table === 'claim' ? ['claims' => 'failed'] : []) + ['wallets' => 'failed'], \ErasureWorld::$rows[self::ALICE]['open_steps']);

        \ErasureWorld::$fails       = [];
        \ErasureWorld::$now        += 300;
        \ErasureWorld::$currentUser = 0;
        ClaimService::$purges        = [];
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([[self::ALICE, 'member', self::ALICE]], array_values(array_unique(ClaimService::$purges, SORT_REGULAR)), 'the log still names the member as the one who ended it');
    }

    /** @return iterable<string, array{string}> */
    public static function walletTables(): iterable
    {
        foreach (['nftSelection', 'claim', 'wallet', 'signal'] as $table) {
            yield $table => [$table];
        }
    }

    /** A claim being written holds its wallet link, so it is there right after the delete of the links. */
    public function testAClaimWrittenWhileTheWalletLinksGoIsEndedInTheSameRun(): void
    {
        \ErasureWorld::$meanwhile['wallet'] = static function (): void {
            \ErasureWorld::$held['claim.user_id.10'] = 1;
        };

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame(0, \ErasureWorld::$held['claim.user_id.10'] ?? 0);
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([], self::errors());
    }

    /** @return iterable<string, array{string}> */
    public static function stopsBeforeTheAccountIsGone(): iterable
    {
        yield 'the request ends while WordPress is at work' => ['request'];
        yield 'WordPress leaves the account'                => ['wordpress'];
        yield 'nobody can say whether it is gone'           => ['lookup'];
    }

    /** Without a wallet a member who signs in with it could neither come back nor delete again. */
    #[DataProvider('stopsBeforeTheAccountIsGone')]
    public function testAnAccountThatIsNotGoneKeepsItsWallets(string $stop): void
    {
        foreach (['nftSelection', 'claim', 'wallet', 'signal'] as $table) {
            \ErasureWorld::$held["{$table}.user_id.10"] = 2;
        }
        \ErasureWorld::$accountStays = $stop === 'wordpress';
        \add_action('delete_user', static function () use ($stop): void {
            if ($stop === 'request') {
                throw new \ErasureDied('the time limit');
            }
            \ErasureWorld::$lookupFails = $stop === 'lookup';
        }, 99);

        try {
            self::assertFalse(MemberErasure::deleteAccount(self::ALICE), 'so the member is told to try again');
        } catch (\ErasureDied) {
        }

        self::assertSame(
            ['nftSelection.user_id.10' => 2, 'wallet.user_id.10' => 2, 'signal.user_id.10' => 2],
            array_filter(\ErasureWorld::$held),
            'only the claims have ended'
        );
        if ($stop === 'lookup') {
            return; // the account may be gone: the test above has its next round
        }

        // The job touches no wallet either. It takes the deletion back, unless
        // WordPress has already removed the account's details.
        \ErasureWorld::$now += 300;
        MemberErasureJob::run();
        self::assertSame(2, \ErasureWorld::$held['wallet.user_id.10']);
        self::assertSame($stop === 'wordpress' ? 'failed' : null, \ErasureWorld::$rows[self::ALICE]['open_steps']['account'] ?? null);
        self::assertSame($stop === 'wordpress' ? [self::ALICE => true] : [], \ErasureWorld::$handles);

        // And the next try really deletes.
        \ErasureWorld::$accountStays = false;
        \ErasureWorld::$hooks['delete_user'][99] = [];
        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        self::assertSame([], array_filter(\ErasureWorld::$held));
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    /** The check failed and the account is still there: the member keeps what they sign in with, and can try again. */
    public function testAnAccountThatCouldNotBeCheckedAndLivesIsGivenBack(): void
    {
        \ErasureWorld::$held['wallet.user_id.10'] = 2;
        \add_action('delete_user', static function (): void {
            \ErasureWorld::$lookupFails = true;
            throw new \ErasureDied('before WordPress touched anything');
        }, 99);

        try {
            MemberErasure::deleteAccount(self::ALICE);
        } catch (\ErasureDied) {
        }
        \ErasureWorld::$now += 300;
        MemberErasureJob::run();
        self::assertNotSame([], \ErasureWorld::$rows, 'unknown is no answer');

        \ErasureWorld::$lookupFails = false;
        \ErasureWorld::$now        += 3600;
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows, 'no deletion is open any more');
        self::assertSame([], \ErasureWorld::$handles);
        self::assertSame(2, \ErasureWorld::$held['wallet.user_id.10']);
    }

    public function testTheWalletStepRefusesALivingAccount(): void
    {
        self::assertSame(MemberErasureSteps::FAILED, MemberErasureSteps::run('wallets', self::ALICE, 'member', INF));
        self::assertSame([], \ErasureWorld::$events);
    }

    /** The first step after the account runs in the same request, also when the time for it is up. */
    public function testTheWalletsAreFreeWhenTheRequestEnds(): void
    {
        \ErasureWorld::$held['wallet.user_id.10'] = 2;
        \ErasureWorld::$tick                      = 5.0;

        MemberErasure::deleteAccount(self::ALICE);

        self::assertSame([], array_filter(\ErasureWorld::$held));
        self::assertArrayNotHasKey('wallets', \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertArrayHasKey('member_info', \ErasureWorld::$rows[self::ALICE]['open_steps'], 'the rest is the job\'s');
    }

    /** A claim made between the two steps ends with the wallets. */
    public function testALateClaimEndsWithTheWallets(): void
    {
        \add_action('delete_user', static function (): void {
            \ErasureWorld::$held['claim.user_id.10'] = 1;
        }, 99);

        MemberErasure::deleteAccount(self::ALICE);

        self::assertSame([], array_filter(\ErasureWorld::$held));
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    /** The posts it is found through go with the account, so it can't be repeated. */
    public function testFailedPostViewsAreLoggedAndHoldNothingUp(): void
    {
        \ErasureWorld::$fails['postViews'] = 'false';

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertCount(1, self::errors());
    }

    /** @return iterable<string, array{string, string, string}> what fails, the table it needs, and its step */
    public static function missingTables(): iterable
    {
        yield 'a step that is only a table' => ['patterns.user_id', 'patterns', 'patterns'];
        yield 'divergence row'              => ['divergence', 'targetDivergenceState', 'own_score_rows'];
        yield 'page watches'                => ['pageWatches', 'pageFollows', 'page_watches'];
        yield 'watch details'               => ['watchMeta', 'watchMeta', 'watch_batches'];
    }

    #[DataProvider('missingTables')]
    public function testATableThisSiteDoesNotHaveHoldsNothing(string $what, string $table): void
    {
        \ErasureWorld::$fails[$what]                         = 'false';
        \BCC\Trust\Core\Database\TableRegistry::$missing = [$table];

        MemberErasure::deleteAccount(self::ALICE);
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    /** "Is it there?" without an answer is not "it isn't there": the step stays open. */
    #[DataProvider('missingTables')]
    public function testATableThatCannotBeLookedUpIsNotMissing(string $what, string $table, string $step): void
    {
        \ErasureWorld::$fails[$what]                            = 'false';
        \BCC\Trust\Core\Database\TableRegistry::$unreadable = [$table];

        MemberErasure::deleteAccount(self::ALICE);
        self::assertSame([$step => 'failed'], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    public function testItWaitsLongerEachTimeAndNeverGivesUp(): void
    {
        \ErasureWorld::$fails['push'] = 'false';
        MemberErasure::deleteAccount(self::ALICE);

        foreach ([300, 3600, 21600, 86400, 86400, 86400] as $i => $wait) {
            $row = \ErasureWorld::$rows[self::ALICE];
            self::assertSame($i + 1, $row['tries']);
            self::assertSame(self::at($wait), $row['next_run_at']);

            \ErasureWorld::$now += $wait - 1;
            MemberErasureJob::run();
            self::assertSame($i + 1, \ErasureWorld::$rows[self::ALICE]['tries'], 'not before its time');
            \ErasureWorld::$now++;
            MemberErasureJob::run();
        }
    }

    // ── an account that is only half deleted ────────────────────────────

    private static function stopHalfway(): void
    {
        \ErasureWorld::$diesHalfway = true;
        try {
            MemberErasure::deleteAccount(self::ALICE);
            self::fail('the request ends');
        } catch (\ErasureDied) {
        }
        \ErasureWorld::$diesHalfway = false;
        \ErasureWorld::$events      = [];
    }

    /** Its member may not be able to sign in. The job never deletes an account that exists, so the row waits for staff. */
    public function testAHalfDeletedAccountWaitsForStaff(): void
    {
        self::stopHalfway();
        \ErasureWorld::$held['wallet.user_id.10'] = 2;

        $wait = 300;
        foreach (range(1, 40) as $look) {
            \ErasureWorld::$now += $wait;
            MemberErasureJob::run();
            $row = \ErasureWorld::$rows[self::ALICE];
            self::assertSame('failed', $row['open_steps']['account'], "look {$look}");
            self::assertSame(self::at(86400), $row['next_run_at'], 'once a day is enough');
            $wait = 86400;
        }

        self::assertArrayHasKey(self::ALICE, \ErasureWorld::$users);
        self::assertSame([], \ErasureWorld::$events, 'nothing of theirs is touched');
        self::assertSame(2, \ErasureWorld::$held['wallet.user_id.10']);
        self::assertSame([self::ALICE => true], \ErasureWorld::$handles, 'nobody else gets the handle');
        self::assertSame([['user_id' => self::ALICE]], self::errors(), 'logged once, with the number only');
    }

    public function testSystemHealthSaysWhatStaffHaveToDo(): void
    {
        self::stopHalfway();
        self::assertSame([], MemberErasureJob::contributeHealth([])['member_erasure']['needs_staff'], 'the job has not looked yet');

        \ErasureWorld::$now += 300;
        MemberErasureJob::run();

        $block = MemberErasureJob::contributeHealth([])['member_erasure'];
        self::assertSame('stuck', $block['state']);
        self::assertSame(['Account 10 is only half deleted. Delete it once more under Users in wp-admin; the rest follows by itself.'], $block['needs_staff']);
        self::assertSame([], $block['failing_steps']);

        \ErasureWorld::$metrics = [];
        \ErasureWorld::$now    += 60;
        MemberErasureJob::run();
        self::assertSame(['member_erasure.stuck'], \ErasureWorld::$metrics, 'the operator gets a mail');
    }

    /** @return iterable<string, array{string}> */
    public static function waysToDeleteItOnceMore(): iterable
    {
        yield 'staff, in wp-admin'                     => ['wp-admin'];
        yield 'the member, who could still sign in'    => ['member'];
        yield 'past our code, straight in the table'   => ['table'];
    }

    #[DataProvider('waysToDeleteItOnceMore')]
    public function testOnceTheAccountIsGoneTheRestFollows(string $way): void
    {
        self::stopHalfway();
        \ErasureWorld::$held = ['wallet.user_id.10' => 2, 'patterns.user_id.10' => 3];
        \ErasureWorld::$now += 300;
        MemberErasureJob::run();

        if ($way === 'table') {
            unset(\ErasureWorld::$users[self::ALICE]);
            \ErasureWorld::$now += 86400;
            MemberErasureJob::run();
        } elseif ($way === 'member') {
            self::assertTrue(MemberErasure::deleteAccount(self::ALICE));
        } else {
            \ErasureWorld::$currentUser = self::STAFF;
            self::assertTrue(\wp_delete_user(self::ALICE));
        }

        self::assertSame([], array_filter(\ErasureWorld::$held));
        self::assertSame([[], null], [\ErasureWorld::$rows[self::ALICE]['open_steps'], \ErasureWorld::$rows[self::ALICE]['next_run_at']]);
        $block = MemberErasureJob::contributeHealth([])['member_erasure'];
        self::assertSame(['ok', [], 0], [$block['state'], $block['needs_staff'], $block['open']]);
    }

    /** The second try stops too: the account is still half deleted, and that is still known. */
    public function testASecondStopIsStillKnown(): void
    {
        self::stopHalfway();
        self::stopHalfway();

        \ErasureWorld::$now += 300;
        MemberErasureJob::run();

        self::assertSame('failed', \ErasureWorld::$rows[self::ALICE]['open_steps']['account'] ?? null);
    }

    /** An account that had no handle or role to begin with proves nothing by having none. */
    public function testAnAccountThatWasNeverCompleteIsNotHalfDeleted(): void
    {
        \ErasureWorld::$incomplete   = [self::ALICE => true];
        \ErasureWorld::$accountStays = true;
        MemberErasure::deleteAccount(self::ALICE);

        \ErasureWorld::$now += 300;
        MemberErasureJob::run();

        self::assertSame([], \ErasureWorld::$rows);
    }

    /** A failed read is no proof either: nothing starts, and the job decides nothing. */
    public function testAnAccountThatCannotBeLookedAtChangesNothing(): void
    {
        \ErasureWorld::$detailsFail = true;
        self::assertFalse(MemberErasure::deleteAccount(self::ALICE));
        self::assertSame([], \ErasureWorld::$events);

        \ErasureWorld::$detailsFail = false;
        self::stopHalfway();
        $before = \ErasureWorld::$rows[self::ALICE]['open_steps'];
        \ErasureWorld::$detailsFail = true;
        \ErasureWorld::$now        += 300;
        MemberErasureJob::run();
        self::assertSame($before, \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([], \ErasureWorld::$events);
    }

    // ── the time limits ─────────────────────────────────────────────────

    public function testTheRequestStopsAfterThreeSecondsAndTheJobDoesTheRest(): void
    {
        \ErasureWorld::$tick = 1.0;

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        $row = \ErasureWorld::$rows[self::ALICE];
        self::assertArrayNotHasKey('member_info', $row['open_steps']);
        self::assertArrayHasKey('reports', $row['open_steps']);
        self::assertSame(['open'], array_values(array_unique($row['open_steps'])));
        self::assertSame([0, self::at(60)], [$row['tries'], $row['next_run_at']], 'not a failure');

        // The next account in the same request (a selection in wp-admin)
        // has no time left, only its first step.
        \ErasureWorld::$currentUser = self::STAFF;
        \wp_delete_user(self::BOB);
        self::assertCount(count(MemberErasureSteps::all()) - count(MemberErasureSteps::WHILE_IT_EXISTS) - 1, \ErasureWorld::$rows[self::BOB]['open_steps']);

        \ErasureWorld::$tick = 0.0;
        \ErasureWorld::$now += 60;
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([], \ErasureWorld::$rows[self::BOB]['open_steps']);
    }

    /** Never one long delete: 1,000 rows at a time, and a stop between two batches. */
    public function testALargeTableGoesInBatches(): void
    {
        \ErasureWorld::$held['edges.source_user_id.10'] = 25_000;

        MemberErasure::deleteAccount(self::ALICE);
        self::assertCount(26, array_keys(\ErasureWorld::$events, 'edges.source_user_id:10', true));
        self::assertSame(0, \ErasureWorld::$held['edges.source_user_id.10']);
    }

    public function testManyWatchDetailsGoInBatchesAndStopWhenTheTimeIsUp(): void
    {
        self::due(self::ALICE, ['watch_batches' => 'open']);
        \ErasureWorld::$held['watchMeta.pb-10-'] = 100_000;
        \ErasureWorld::$tick                     = 1.0;

        MemberErasureJob::run();
        self::assertSame(['watch_batches' => 'more'], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertGreaterThan(0, \ErasureWorld::$held['watchMeta.pb-10-']);
        self::assertLessThan(100_000, \ErasureWorld::$held['watchMeta.pb-10-']);

        \ErasureWorld::$tick = 0.0;
        \ErasureWorld::$now += 60;
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame(0, \ErasureWorld::$held['watchMeta.pb-10-']);
    }

    public function testABatchThatRunsOutOfTimeGoesOnNextMinute(): void
    {
        self::due(self::ALICE, ['edges' => 'open']);
        \ErasureWorld::$held['edges.target_user_id.10'] = 100_000;
        \ErasureWorld::$tick                            = 1.0;

        MemberErasureJob::run();

        $row = \ErasureWorld::$rows[self::ALICE];
        self::assertSame(['edges' => 'more'], $row['open_steps']);
        self::assertSame([0, self::at(60)], [$row['tries'], $row['next_run_at']]);
        self::assertGreaterThan(0, \ErasureWorld::$held['edges.target_user_id.10']);
        self::assertLessThan(100_000, \ErasureWorld::$held['edges.target_user_id.10']);
    }

    /** Posts by others on their profile: 50 at a time, until the time is up. */
    public function testPostsOnTheirProfileGoInBatches(): void
    {
        self::due(self::ALICE, ['on_profile' => 'open']);
        \ErasureWorld::$held['on_profile.10'] = 120;
        MemberErasureJob::run();
        self::assertSame(['on_profile:10', 'on_profile:10', 'on_profile:10'], \ErasureWorld::$events);
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);

        self::due(self::ALICE, ['on_profile' => 'open']);
        \ErasureWorld::$held['on_profile.10'] = 100_000;
        \ErasureWorld::$tick                  = 1.0;
        MemberErasureJob::run();
        self::assertSame(['on_profile' => 'more'], \ErasureWorld::$rows[self::ALICE]['open_steps']);
        self::assertSame([0, self::at(60)], [\ErasureWorld::$rows[self::ALICE]['tries'], \ErasureWorld::$rows[self::ALICE]['next_run_at']], 'not a failure');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['failed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['refused'])]
    public function testPostsOnTheirProfileAreTriedAgain(string $answer): void
    {
        self::due(self::ALICE, ['on_profile' => 'open']);
        \ErasureWorld::$fails['on_profile'] = $answer;
        MemberErasureJob::run();
        self::assertSame(['on_profile:10'], \ErasureWorld::$events);
        self::assertSame(['on_profile' => 'failed'], \ErasureWorld::$rows[self::ALICE]['open_steps']);

        \ErasureWorld::$fails = [];
        \ErasureWorld::$now += 300;
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[self::ALICE]['open_steps']);
    }

    public function testTheJobStopsAfterTenSeconds(): void
    {
        foreach (range(101, 115) as $id) {
            self::due($id, ['push' => 'open']);
        }
        \ErasureWorld::$tick = 1.0;

        MemberErasureJob::run();

        $done = array_filter(\ErasureWorld::$rows, static fn (array $row): bool => $row['next_run_at'] === null);
        self::assertGreaterThan(5, count($done));
        self::assertLessThan(12, count($done));
        self::assertSame([], \ErasureWorld::$locks);
    }

    // ── the job ─────────────────────────────────────────────────────────

    public function testAMinuteWithNothingToDoIsOneQueryAndNoWrite(): void
    {
        MemberErasureJob::run();

        self::assertSame(['soonest'], \ErasureWorld::$queries);
        self::assertSame([], \ErasureWorld::$metrics);
        self::assertSame([], \ErasureWorld::$log);

        // The same while rows wait for their time.
        self::due(110, ['push' => 'failed'], 1);
        \ErasureWorld::$rows[110]['next_run_at'] = self::at(1);
        \ErasureWorld::$queries                    = [];
        MemberErasureJob::run();
        self::assertSame(['soonest'], \ErasureWorld::$queries);
    }

    public function testAMemberWhoseStepsKeepFailingDoesNotKeepTheNextWaiting(): void
    {
        self::due(self::ALICE + 100, ['patterns' => 'failed', 'push' => 'open'], 9);
        self::due(self::BOB + 100, ['push' => 'open']);
        \ErasureWorld::$fails['patterns.user_id'] = 'false';

        MemberErasureJob::run();

        self::assertSame(
            ['push:110', 'patterns.user_id:110', 'push:120'],
            \ErasureWorld::$events,
            'a step that failed last time comes last'
        );
        self::assertSame(['patterns' => 'failed'], \ErasureWorld::$rows[110]['open_steps']);
        self::assertNull(\ErasureWorld::$rows[120]['next_run_at']);
    }

    /** A run that dies halfway: the row already waits, so the same member doesn't come first again. */
    public function testTheRowWaitsBeforeTheWorkStarts(): void
    {
        self::due(110, ['push' => 'open']);
        \ErasureWorld::$lookupFails = true;

        MemberErasureJob::run();

        $row = \ErasureWorld::$rows[110];
        self::assertSame([1, self::at(300)], [$row['tries'], $row['next_run_at']]);
        self::assertSame([], \ErasureWorld::$events, 'unknown is not "gone"');
        self::assertSame([], \ErasureWorld::$locks);
    }

    public function testNothingRunsWhenTheRowCannotBeWritten(): void
    {
        self::due(110, ['push' => 'open']);
        \ErasureWorld::$rowFails = true;

        MemberErasureJob::run();

        self::assertSame([], \ErasureWorld::$events);
        self::assertNotSame([], self::errors());
    }

    public function testTwoRunsNeverWorkOnTheSameMember(): void
    {
        self::due(110, ['push' => 'open']);

        \ErasureWorld::$foreign = ['bcc_trust_member_erasure' => true];
        MemberErasureJob::run();
        \ErasureWorld::$foreign = ['bcc_member_erasure_110' => true];
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$events);

        // Finished by somebody else since the job made its list.
        \ErasureWorld::$foreign = [];
        \ErasureWorld::$rows[110]['next_run_at'] = null;
        self::assertFalse(MemberErasure::resume(110, INF));
        unset(\ErasureWorld::$rows[110]);
        self::assertFalse(MemberErasure::resume(110, INF));
        self::assertSame([], \ErasureWorld::$events);
        self::assertSame([], \ErasureWorld::$locks);
    }

    public function testAStepAnOlderVersionWroteIsDropped(): void
    {
        self::due(110, ['no_longer_there' => 'open']);
        MemberErasureJob::run();
        self::assertSame([], \ErasureWorld::$rows[110]['open_steps']);
    }

    // ── what an administrator sees ──────────────────────────────────────

    public function testAStuckMemberIsCountedOncePerRunAndShownWithoutTheirNumber(): void
    {
        self::due(110, ['push' => 'failed'], 5);
        self::due(120, ['patterns' => 'failed'], 5);
        \ErasureWorld::$fails = ['push' => 'false', 'patterns.user_id' => 'false'];

        MemberErasureJob::run();
        self::assertSame(['member_erasure.stuck'], \ErasureWorld::$metrics);
        MemberErasureJob::run();
        self::assertCount(2, \ErasureWorld::$metrics, 'also while it waits for its next try');

        $block = MemberErasureJob::contributeHealth(['other' => 1]);
        self::assertSame(1, $block['other']);
        self::assertEquals(
            ['state' => 'stuck', 'needs_staff' => [], 'failing_steps' => ['push', 'patterns'], 'open' => 2, 'failing' => 2, 'overdue' => 0],
            $block['member_erasure']
        );
        self::assertStringNotContainsString('110', (string) json_encode($block));
    }

    public function testAFewFailedTriesAreNotStuckButADayIs(): void
    {
        self::due(110, ['push' => 'failed'], 4);
        self::assertSame('ok', MemberErasureJob::contributeHealth([])['member_erasure']['state']);

        \ErasureWorld::$rows[110]['requested_at'] = self::at(-86401);
        self::assertSame('stuck', MemberErasureJob::contributeHealth([])['member_erasure']['state']);
        MemberErasureJob::run();
        self::assertSame(['member_erasure.stuck'], \ErasureWorld::$metrics);
    }

    public function testAListThatCannotBeReadIsUnknownAndNeverFine(): void
    {
        \ErasureWorld::$listFails = true;

        MemberErasureJob::run();
        self::assertSame(['member_erasure.stuck'], \ErasureWorld::$metrics);
        self::assertSame(['state' => 'unknown'], MemberErasureJob::contributeHealth([])['member_erasure']);
    }

    // ── wiring ──────────────────────────────────────────────────────────

    /** Our code deletes accounts through MemberErasure, and no other hook removes a member's data. */
    public function testThereIsOneWayInAndOneList(): void
    {
        $root    = dirname(__DIR__, 2);
        $deletes = [];
        $hooks   = [];
        $files   = ['bcc-trust.php'];
        foreach (['app', 'includes'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                }
            }
        }
        sort($files); // a folder is listed in another order on another system
        self::assertGreaterThan(100, count($files));
        foreach ($files as $file) {
            $code = GateOrder::code($file);
            if (preg_match('/\bwp_delete_user\(/', $code) === 1) {
                $deletes[] = $file;
            }
            if (str_contains($code, "'delete_user'")) {
                $hooks[] = $file;
            }
        }
        self::assertSame(['app/Domain/Core/Services/MemberErasure.php'], $deletes);
        // The endpoint only listens for whose account went, for its audit line.
        // The gate only refuses, before anything is removed.
        self::assertSame(['app/Domain/Core/REST/MyAccountEndpoint.php', 'app/Domain/Core/Security/ContentHandoverGate.php', 'app/Domain/Core/Services/UserLifecycleService.php'], $hooks);
    }

    public function testTheJobTheHealthBlockAndTheCommandAreRegistered(): void
    {
        $plugin = GateOrder::code('bcc-trust.php');
        self::assertStringContainsString('add_action(\BCC\Trust\Core\Services\MemberErasureJob::CRON_HOOK, [\BCC\Trust\Core\Services\MemberErasureJob::class, \'run\'])', $plugin);
        self::assertStringContainsString('[\BCC\Trust\Core\Services\MemberErasureJob::class, \'contributeHealth\']', $plugin);
        self::assertStringContainsString('\BCC\Trust\Core\CLI\ErasureCommand::class', $plugin);
        self::assertSame(1, preg_match("/'" . MemberErasureJob::CRON_HOOK . "'\s*=> 'bcc_one_minute'/", GateOrder::code('app/Domain/Core/Services/CronService.php')));
    }

    /** What the check command counts: no step's table is left out. */
    public function testTheCheckLooksEverywhereAStepDeletes(): void
    {
        $places = array_map(static fn (array $place): string => $place[0] . '.' . $place[1], MemberErasureSteps::places(self::ALICE));

        MemberErasure::deleteAccount(self::ALICE);
        $emptied = [];
        foreach (\ErasureWorld::$events as $event) {
            if (preg_match('/^(\w+\.\w+):10$/', $event, $m) === 1) {
                $emptied[] = $m[1];
            }
        }
        self::assertSame([], array_diff($emptied, $places));
        self::assertSame([], array_diff(
            ['userInfo.user_id', 'pushSubscriptions.user_id', 'trustAttestations.attestor_user_id', 'userReports.reporter_id',
                'userReports.reported_id', 'operatorProfiles.user_id', 'operatorProfileOverrides.user_id', 'nftSelection.user_id', 'claim.user_id', 'wallet.user_id', 'signal.user_id', 'disputes.page_id'],
            $places
        ));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @param array<string, string> $steps a row of an account that is gone, due now */
    private static function due(int $userId, array $steps, int $tries = 0): void
    {
        unset(\ErasureWorld::$users[$userId]);
        \ErasureWorld::$rows[$userId] = [
            'user_id' => $userId, 'requested_at' => self::at(-60), 'started_by' => 'member', 'was_staff' => false,
            'open_steps' => $steps, 'tries' => $tries, 'next_run_at' => self::at(0),
        ];
    }

    private static function at(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', \ErasureWorld::$now + $seconds);
    }

    /** @return list<array<string, mixed>> */
    private static function errors(): array
    {
        return array_values(array_map(
            static fn (array $line): array => $line[2],
            array_filter(\ErasureWorld::$log, static fn (array $line): bool => $line[0] === 'error')
        ));
    }
}
