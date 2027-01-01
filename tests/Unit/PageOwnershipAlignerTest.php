<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\PageOwnershipAligner as A;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The page ownership aligner against security's rules: the desired owner is
 * read fresh and fail-closed; promotion and release go through the existing
 * writers; an author the claims do not name is never overwritten; the
 * departing author is re-checked before a release; one run per page; a page
 * not yet aligned stays queued for the sweep.
 */
#[CoversClass(A::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageOwnershipAlignerTest extends TestCase
{
    private const PAGE = 501;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/page-ownership-aligner-stubs.php';
        \AlignWorld::reset();
        A::schedule(self::PAGE); // queued, as after a committed change
    }

    public function testAnUnownedPageIsPromotedToTheClaimedOwner(): void
    {
        \AlignWorld::$desired = ['state' => 'RESOLVED', 'user_id' => 5];

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['claimed:501:5', 'bonus:501:5'], \AlignWorld::$calls, 'the page takes its new owner\'s bonus');
        self::assertSame(5, \AlignWorld::$author[self::PAGE]);
        self::assertSame([self::PAGE], \AlignWorld::$ownerRows);
        self::assertSame('owner_aligned', \AlignWorld::$logRows[0]['action']);
        self::assertSame([], A::pending(), 'no longer queued');
    }

    /** A page made after the claim: its owner row first. While that can't be written, the page stays queued as it is. */
    public function testAPageWhoseOwnerRowCannotBeWrittenStaysQueued(): void
    {
        \AlignWorld::$desired         = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$ownerRowWritten = false;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);
        self::assertSame([self::PAGE], A::pending());
    }

    /** A page nobody owns, or one the claims do not decide, gets no owner row. */
    public function testOnlyAnOwnedPageIsAskedForItsOwnerRow(): void
    {
        A::align(self::PAGE);
        \AlignWorld::$desired = ['state' => 'AMBIGUOUS', 'user_id' => null];
        A::align(self::PAGE);
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        A::align(self::PAGE);

        self::assertSame([], \AlignWorld::$ownerRows);
    }

    public function testAnAlignedPageIsANoOpButTheOwnerRowIsEnsured(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 5;

        self::assertSame('noop', A::align(self::PAGE));
        self::assertSame(['claimed:501:5'], \AlignWorld::$calls);
        self::assertSame([], \AlignWorld::$logRows);
        self::assertSame([], A::pending());
    }

    /** The stored page row names the owner, so it is refreshed once the page has the right one. */
    public function testAPageIsRefreshedAfterItsOwnerIsSettled(): void
    {
        \AlignWorld::$desired = ['state' => 'RESOLVED', 'user_id' => 5];
        A::align(self::PAGE); // promoted
        A::align(self::PAGE); // already theirs
        \AlignWorld::$desired    = ['state' => 'RESOLVED', 'user_id' => 6];
        \AlignWorld::$hadRevoked = true;
        A::align(self::PAGE); // swapped
        \AlignWorld::$desired = ['state' => 'UNCLAIMED', 'user_id' => null];
        A::align(self::PAGE); // freed

        self::assertSame(['501:5', '501:5', '501:6', '501:0'], \AlignWorld::$refreshed);
    }

    public function testAPageThatCouldNotBeSettledIsNotRefreshed(): void
    {
        \AlignWorld::$desired            = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;

        self::assertSame('misaligned', A::align(self::PAGE));
        \AlignWorld::$desired = null;
        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$refreshed);
    }

    /** The release itself could not move them: this run does, and clears the bonus after that too. */
    public function testAFreedPagesScoreRowsGoWithIt(): void
    {
        self::freedWithRowsBehind();

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['release:501:5', 'bonus_clear:501', 'score:501:0', 'bonus_clear:501'], \AlignWorld::$calls);
        self::assertSame([], A::pending());
        self::assertSame([], \AlignWorld::$errors);
    }

    /** @return iterable<string, array{string, list<string>}> what fails, and what that run records */
    public static function scoreStatements(): iterable
    {
        yield 'the rows can not be read' => ['read', ['owner_aligned']]; // nobody knows yet whether a later run has anything to say
        yield 'the rows can not be moved' => ['move', []];
        yield 'the PeepSo owner can not be read' => ['owner', []];
    }

    /**
     * Freed, but its score rows are not settled: not done, not forgotten, not refreshed.
     *
     * @param list<string> $recorded
     */
    #[DataProvider('scoreStatements')]
    public function testAPageIsNotDoneBeforeItsScoreRowsMoved(string $fails, array $recorded): void
    {
        self::freedWithRowsBehind();
        \AlignWorld::$scoreFails    = $fails;
        \AlignWorld::$scoreFailures = 1;
        \AlignWorld::$otherOwner    = $fails === 'owner' ? null : 0;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([self::PAGE], A::pending());
        self::assertSame(5, \AlignWorld::$scoreOwner[self::PAGE]);
        self::assertSame([], \AlignWorld::$refreshed);
        self::assertSame($recorded, array_column(\AlignWorld::$logRows, 'action'));
        self::assertSame(['validator_relationships/page_owner_unknown'], \AlignWorld::$metrics, 'counted');
        self::assertCount(1, \AlignWorld::$errors, 'and logged');

        // The next run finds the author already right, and only the rows behind.
        \AlignWorld::$calls      = [];
        \AlignWorld::$logRows    = [];
        \AlignWorld::$otherOwner = 0;
        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['score:501:0', 'bonus_clear:501'], \AlignWorld::$calls);
        self::assertSame([], A::pending());
        self::assertSame(['501:0'], \AlignWorld::$refreshed);
        self::assertSame(['owner_aligned'], array_column(\AlignWorld::$logRows, 'action'));
    }

    /** Somebody claimed it before the retry: the rows go to them, and their bonus stays. */
    public function testRowsThatAreBehindGoToTheNewOwner(): void
    {
        \AlignWorld::$desired                = ['state' => 'RESOLVED', 'user_id' => 6];
        \AlignWorld::$author[self::PAGE]     = 6;
        \AlignWorld::$scoreOwner[self::PAGE] = 5;

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['claimed:501:6', 'score:501:6', 'bonus:501:6'], \AlignWorld::$calls, 'no bonus cleared, and theirs after the rows moved');
        self::assertSame([6], \AlignWorld::$scoreAtRefresh, 'the page is refreshed after its rows have moved');
    }

    /** The next run finds everything right, so this one records the hand-over and gives the page its owner's bonus. */
    public function testAHandOverWhoseScoreRowsCannotBeReadIsRecordedOnce(): void
    {
        \AlignWorld::$desired                = ['state' => 'RESOLVED', 'user_id' => 6];
        \AlignWorld::$author[self::PAGE]     = 5;
        \AlignWorld::$hadRevoked             = true;
        \AlignWorld::$scoreOwner[self::PAGE] = 6;
        \AlignWorld::$scoreFails             = 'read';
        \AlignWorld::$scoreFailures          = 1;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([self::PAGE], A::pending());
        self::assertSame([], \AlignWorld::$refreshed);

        self::assertSame('noop', A::align(self::PAGE));
        self::assertSame([], A::pending());
        self::assertSame(['501:6'], \AlignWorld::$refreshed);
        self::assertSame(['swap:501:5:6', 'bonus:501:6', 'claimed:501:6'], \AlignWorld::$calls);
        self::assertSame([['author' => 6]], array_column(\AlignWorld::$logRows, 'payload'));
    }

    /** A page that was right all along has nothing to record, whatever could not be read. */
    public function testAnUnreadablePageThatWasNotHandedOverRecordsNothing(): void
    {
        \AlignWorld::$desired            = ['state' => 'RESOLVED', 'user_id' => 6];
        \AlignWorld::$author[self::PAGE] = 6;
        \AlignWorld::$scoreFails         = 'read';
        \AlignWorld::$scoreFailures      = 1;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$logRows);
        self::assertSame(['claimed:501:6'], \AlignWorld::$calls);
    }

    /** Author and PeepSo owner are two people: nobody has decided, so the rows stay and the page is reported. */
    public function testRowsStayWhereTwoOwnersAreNamed(): void
    {
        \AlignWorld::$scoreOwner[self::PAGE] = 5;
        \AlignWorld::$otherOwner             = 5;

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame(5, \AlignWorld::$scoreOwner[self::PAGE]);
        self::assertSame([], \AlignWorld::$calls, 'nor is the bonus cleared');
        self::assertSame([self::PAGE], A::pending());
        self::assertSame(['validator_relationships/page_owner_misaligned'], \AlignWorld::$metrics);
    }

    /** @return iterable<string, array{array{state: string, user_id: int|null}|null, int}> */
    public static function undecided(): iterable
    {
        yield 'several people hold a claim'      => [['state' => 'AMBIGUOUS', 'user_id' => null], 9];
        yield 'the claims can not be read'       => [null, 9];
        yield 'the claims name another person'   => [['state' => 'RESOLVED', 'user_id' => 5], 9];
        yield 'an author the claims never named' => [['state' => 'UNCLAIMED', 'user_id' => null], 9];
        yield 'contested, without an author'     => [['state' => 'AMBIGUOUS', 'user_id' => null], 0];
    }

    /** @param array{state: string, user_id: int|null}|null $desired */
    #[DataProvider('undecided')]
    public function testRowsStayWhileThePageIsUndecided(?array $desired, int $author): void
    {
        \AlignWorld::$desired                = $desired;
        \AlignWorld::$author[self::PAGE]     = $author;
        \AlignWorld::$scoreOwner[self::PAGE] = 7;

        self::assertContains(A::align(self::PAGE), ['misaligned', 'unknown']);
        self::assertSame(7, \AlignWorld::$scoreOwner[self::PAGE]);
        self::assertSame([], \AlignWorld::$calls);
        self::assertSame([self::PAGE], A::pending());
    }

    /** The list was busy when the page was queued: a page whose rows are behind is put on it now. */
    public function testAPageWithRowsBehindIsPutBackOnTheList(): void
    {
        \AlignWorld::$options[A::PENDING]    = [];
        \AlignWorld::$optionCache            = [];
        \AlignWorld::$scoreOwner[self::PAGE] = 5;
        \AlignWorld::$scoreFails             = 'move';
        \AlignWorld::$scoreFailures          = 1;

        A::align(self::PAGE);

        self::assertSame([self::PAGE], A::pending());
    }

    /** Rows that can never be moved: one try for each page and sweep, never more. */
    public function testRowsThatNeverMoveAreTriedOncePerSweep(): void
    {
        A::schedule(777);
        \AlignWorld::$scoreOwner    = [self::PAGE => 5, 777 => 5];
        \AlignWorld::$scoreFails    = 'move';
        \AlignWorld::$scoreFailures = 1000;

        A::sweep();
        A::sweep();

        self::assertSame(996, \AlignWorld::$scoreFailures);
        self::assertSame([self::PAGE, 777], A::pending());
        self::assertCount(4, \AlignWorld::$errors);
    }

    private static function freedWithRowsBehind(): void
    {
        \AlignWorld::$author[self::PAGE]     = 5;
        \AlignWorld::$scoreOwner[self::PAGE] = 5;
        \AlignWorld::$hadRevoked             = true; // their own claim on the page ended
    }

    public function testAnAuthorTheClaimsDoNotNameIsNeverOverwritten(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9; // a manual reassignment, or a swap this step does not make

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls, 'nothing touched');
        self::assertSame(9, \AlignWorld::$author[self::PAGE]);
        self::assertContains('validator_relationships/page_owner_misaligned', \AlignWorld::$metrics);
        self::assertSame([self::PAGE], A::pending(), 'still queued and listed for the health view');
    }

    /** A wallet proof superseded the staff-approved author: the page moves to the new owner. */
    public function testADepartedOwnerIsSwappedToTheNewOwner(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$hadRevoked        = true;

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['swap:501:9:5', 'bonus:501:5'], \AlignWorld::$calls);
        self::assertSame(5, \AlignWorld::$author[self::PAGE]);
        self::assertSame('owner_aligned', \AlignWorld::$logRows[0]['action']);
        self::assertSame([], A::pending());
    }

    public function testAnAuthorWhoseAccountIsGoneIsSwapped(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$deletedUsers      = [9];

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['swap:501:9:5', 'bonus:501:5'], \AlignWorld::$calls);
    }

    public function testAnAuthorWhoStillHoldsThePageIsNeverSwapped(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$hadRevoked        = true;
        \AlignWorld::$holds             = true;

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);
        self::assertSame(9, \AlignWorld::$author[self::PAGE]);
    }

    /** A failed existence read is not "the account is gone". */
    public function testAnUnreadableAccountNeverSwaps(): void
    {
        \AlignWorld::$desired            = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE]  = 9;
        \AlignWorld::$existenceReadFails = true;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);
    }

    /** The pending list is updated only under its own lock (never a lost update). */
    public function testThePendingListIsNotRewrittenWithoutItsLock(): void
    {
        \AlignWorld::$busyLocks = ['bcc_validator_pages_to_align'];

        A::schedule(777);

        self::assertSame([self::PAGE], A::pending(), 'nothing written while another writer holds the list');
        self::assertContains([A::HOOK, [777]], \AlignWorld::$scheduled, 'the page\'s own single event still runs');
    }

    /**
     * Another process added a page after this request cached the list: the
     * read-modify-write re-reads the database, so that page is kept.
     */
    public function testThePendingListIsReReadPastTheRequestCache(): void
    {
        \AlignWorld::$optionCache[A::PENDING] = [self::PAGE];            // what this request read earlier
        \AlignWorld::$options[A::PENDING]     = [self::PAGE, 777];       // what another process wrote since

        A::schedule(888);

        self::assertSame([self::PAGE, 777, 888], \AlignWorld::$options[A::PENDING], 'the other process\'s page is not dropped');
    }

    /** C1b-2: departed owners' pages are queued, a bounded batch per sweep, the cursor walking and wrapping. */
    public function testTheDiscoveryPassQueuesDepartedOwnersPagesInBoundedBatches(): void
    {
        \AlignWorld::$departedPages = range(1001, 1000 + A::DISCOVERY_BATCH + 3);

        A::discover();
        self::assertSame(array_merge([self::PAGE], range(1001, 1000 + A::DISCOVERY_BATCH)), A::pending(), 'one batch queued');
        self::assertSame(1000 + A::DISCOVERY_BATCH, \AlignWorld::$options[A::DISCOVERY_CURSOR], 'the cursor moves on');

        A::discover();
        self::assertContains(1000 + A::DISCOVERY_BATCH + 3, A::pending(), 'the rest on the next pass');
        self::assertSame(0, \AlignWorld::$options[A::DISCOVERY_CURSOR], 'a short batch wraps the cursor');
        self::assertSame([[0, A::DISCOVERY_BATCH], [1000 + A::DISCOVERY_BATCH, A::DISCOVERY_BATCH]], \AlignWorld::$discoveryReads);
    }

    public function testTheSweepRunsTheDiscoveryPassFirst(): void
    {
        \AlignWorld::$departedPages = [2001];

        A::sweep();

        self::assertSame([[0, A::DISCOVERY_BATCH]], \AlignWorld::$discoveryReads);
        self::assertNotContains(2001, A::pending(), 'queued and then aligned in the same sweep');
    }

    public function testAnUnreadableDepartureNeverSwaps(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$hadRevoked        = null;

        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);
        self::assertContains('validator_relationships/page_owner_unknown', \AlignWorld::$metrics);
    }

    public function testASkippedSwapIsReportedAndStaysQueued(): void
    {
        \AlignWorld::$desired           = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$hadRevoked        = true;
        \AlignWorld::$swapSkips         = true;

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame(['swap:501:9:5'], \AlignWorld::$calls);
        self::assertSame(9, \AlignWorld::$author[self::PAGE]);
        self::assertSame([self::PAGE], A::pending());
    }

    public function testAPageWithNoOwnerLeftIsReleased(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$hadRevoked         = true; // their own claim on the page ended

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['release:501:5', 'bonus_clear:501'], \AlignWorld::$calls);
        self::assertSame(0, \AlignWorld::$author[self::PAGE]);
    }

    /**
     * Rows of former authors are looked for after every look at a page,
     * whatever came of it, and for all pages with every sweep.
     */
    public function testRowsOfFormerAuthorsAreClearedWhateverTheOutcome(): void
    {
        \AlignWorld::$author[self::PAGE] = 9; // given to somebody by hand
        \AlignWorld::$hadRevoked         = false;
        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame([self::PAGE], \AlignWorld::$rowsSettled);

        \AlignWorld::$hadRevoked = null; // can't be read
        self::assertSame('unknown', A::align(self::PAGE));
        \AlignWorld::$hadRevoked = true;
        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame([self::PAGE, self::PAGE, self::PAGE], \AlignWorld::$rowsSettled);

        A::sweep();
        self::assertSame([self::PAGE, self::PAGE, self::PAGE, 0], \AlignWorld::$rowsSettled, 'and once for every page');
    }

    public function testTheDepartingAuthorIsReCheckedBeforeARelease(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$holds               = true; // still holds the page through another claim

        self::assertSame('noop', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);

        \AlignWorld::$holds = null; // the re-check cannot be read
        A::schedule(self::PAGE);
        self::assertSame('unknown', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls, 'unknown never demotes');
        self::assertSame([self::PAGE], A::pending());
    }

    /** A page nobody owns has no team. While it can't be ended, the page stays queued as it is. */
    public function testThePagesTeamEndsWithItsLastOwner(): void
    {
        \AlignWorld::$teamEnded = false;
        self::assertSame('unknown', A::align(self::PAGE), 'no author');
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$hadRevoked         = true;
        self::assertSame('unknown', A::align(self::PAGE), 'the former owner is still the author');
        self::assertSame([], \AlignWorld::$calls, 'not released before its team has ended');
        self::assertSame([self::PAGE], A::pending());

        \AlignWorld::$teamEnded = true;
        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame([self::PAGE, self::PAGE, self::PAGE], \AlignWorld::$teamEnds);
    }

    /** A page somebody owns, one the claims do not decide, and one its author still holds: its team is left alone. */
    public function testOnlyAPageWithoutAnOwnerLosesItsTeam(): void
    {
        \AlignWorld::$desired = ['state' => 'RESOLVED', 'user_id' => 5];
        A::align(self::PAGE);
        \AlignWorld::$desired = ['state' => 'AMBIGUOUS', 'user_id' => null];
        A::align(self::PAGE);
        \AlignWorld::$desired = null; // can't be read
        A::align(self::PAGE);
        \AlignWorld::$desired            = ['state' => 'UNCLAIMED', 'user_id' => null];
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$holds              = true;
        A::align(self::PAGE);

        self::assertSame([], \AlignWorld::$teamEnds);
    }

    /** F-611: no owner left, but the author is a living user the claims never named: left alone and reported. */
    public function testALivingAuthorTheClaimsNeverNamedIsNotReleased(): void
    {
        \AlignWorld::$author[self::PAGE] = 9; // a manual reassignment, or a legacy author
        \AlignWorld::$hadRevoked         = false;

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls, 'nothing released, no bonus cleared');
        self::assertSame(9, \AlignWorld::$author[self::PAGE]);
        self::assertContains('validator_relationships/page_owner_misaligned', \AlignWorld::$metrics);
        self::assertSame([self::PAGE], A::pending(), 'still queued and listed for the health view');
    }

    public function testAnUnclaimedPageWhoseAuthorsAccountIsGoneIsReleased(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$deletedUsers       = [5];

        self::assertSame('aligned', A::align(self::PAGE));
        self::assertSame(['release:501:5', 'bonus_clear:501'], \AlignWorld::$calls);
    }

    public function testAnUnreadableDepartureNeverReleases(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        foreach (['existence', 'revoked_row'] as $failing) {
            \AlignWorld::$existenceReadFails = $failing === 'existence';
            \AlignWorld::$hadRevoked         = $failing === 'revoked_row' ? null : false;
            A::schedule(self::PAGE);

            self::assertSame('unknown', A::align(self::PAGE), $failing);
        }
        self::assertSame([], \AlignWorld::$calls, 'unknown never releases');
        self::assertSame(5, \AlignWorld::$author[self::PAGE]);
    }

    public function testAnUnreadableOrAmbiguousPageDoesNothing(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        foreach ([null, ['state' => 'AMBIGUOUS', 'user_id' => null]] as $desired) {
            \AlignWorld::$desired = $desired;
            self::assertSame('unknown', A::align(self::PAGE));
        }
        self::assertSame([], \AlignWorld::$calls);
        self::assertSame(5, \AlignWorld::$author[self::PAGE]);
        self::assertContains('validator_relationships/page_owner_unknown', \AlignWorld::$metrics);
    }

    public function testASkippedReleaseStaysQueued(): void
    {
        \AlignWorld::$author[self::PAGE] = 5;
        \AlignWorld::$hadRevoked         = true;
        \AlignWorld::$releaseSkips       = true; // e.g. banned on the page (F-360)

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame(['release:501:5'], \AlignWorld::$calls, 'no bonus clear for a page still owned');
        self::assertSame([self::PAGE], A::pending());
    }

    public function testOneRunPerPage(): void
    {
        \AlignWorld::$lockFree = false;
        \AlignWorld::$desired  = ['state' => 'RESOLVED', 'user_id' => 5];

        self::assertSame('locked', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$calls);
        self::assertSame([self::PAGE], A::pending());
    }

    public function testSchedulingQueuesOnceAndTheQueueIsBounded(): void
    {
        self::assertSame([[A::HOOK, [self::PAGE]]], \AlignWorld::$scheduled);
        A::schedule(self::PAGE);
        self::assertCount(1, \AlignWorld::$scheduled, 'one pending event per page');

        for ($p = 1000; $p < 1000 + A::MAX_PENDING + 5; $p++) {
            A::schedule($p);
        }
        self::assertCount(A::MAX_PENDING, A::pending());
        self::assertContains('validator_relationships/align_backlog_full', \AlignWorld::$metrics);
    }

    public function testTheSweepAlignsABoundedBatch(): void
    {
        \AlignWorld::$options[A::PENDING] = []; // only the pages below
        \AlignWorld::$hadRevoked          = true; // each author's own claim ended, so each page is released
        for ($p = 2000; $p < 2000 + A::SWEEP_BATCH + 10; $p++) {
            A::schedule($p);
            \AlignWorld::$author[$p] = 7;
        }
        \AlignWorld::$calls = [];

        A::sweep();

        self::assertCount(A::SWEEP_BATCH, array_filter(\AlignWorld::$calls, static fn (string $c): bool => str_starts_with($c, 'release:')));
    }

    /**
     * A full batch of pages stuck for good (here: a living author the claims
     * never named) must not hold the front of the list: each goes to the
     * back, so the next sweep reaches the page behind them.
     */
    public function testStuckPagesGoToTheBackSoThePagesBehindThemAreReached(): void
    {
        \AlignWorld::$options[A::PENDING] = [];
        $stuck = range(3000, 3000 + A::SWEEP_BATCH); // one more than a batch
        foreach ($stuck as $p) {
            A::schedule($p);
            \AlignWorld::$author[$p] = 7; // living, never named: misaligned every time
        }
        A::schedule(4000);
        \AlignWorld::$author[4000] = 9;
        \AlignWorld::$deletedUsers = [9]; // departed: released, so aligned

        A::sweep();
        $tried = array_slice($stuck, 0, A::SWEEP_BATCH);
        self::assertSame(array_merge([3000 + A::SWEEP_BATCH, 4000], $tried), A::pending(), 'the stuck batch moved behind the untried pages, in order');
        self::assertNotContains('release:4000:9', \AlignWorld::$calls);

        A::sweep();
        self::assertContains('release:4000:9', \AlignWorld::$calls, 'reached on the next sweep');
        self::assertNotContains(4000, A::pending(), 'aligned, so forgotten');
        self::assertCount(count($stuck), A::pending(), 'every stuck page is still listed for the health view');
    }

    /** Only pages still listed move, and a page another process forgot is never put back. */
    public function testMovingToTheBackNeverReAddsAForgottenPage(): void
    {
        \AlignWorld::$options[A::PENDING] = [11, 12, 13];
        $move = new \ReflectionMethod(A::class, 'moveToBack');

        $move->invoke(null, [12, 99]);

        self::assertSame([11, 13, 12], A::pending());
    }

    public function testMovingToTheBackWritesNothingWithoutTheLock(): void
    {
        \AlignWorld::$options[A::PENDING] = [11, 12, 13];
        \AlignWorld::$busyLocks           = ['bcc_validator_pages_to_align'];
        $move = new \ReflectionMethod(A::class, 'moveToBack');

        $move->invoke(null, [11]);

        self::assertSame([11, 12, 13], \AlignWorld::$options[A::PENDING], 'the stored list is untouched');
    }

    /** @return array<string, array{string, array{state: string, user_id: int|null}|null, int}> the page's own answer, what the claims say, its author */
    public static function pages(): array
    {
        $five = ['state' => 'RESOLVED', 'user_id' => 5];

        return [
            'handed over'                  => ['aligned', $five, 0],
            'right already'                => ['noop', $five, 5],
            'an author the claims do not name' => ['misaligned', $five, 9],
            'claims that cannot be read'   => ['unknown', null, 5],
        ];
    }

    /**
     * The claims alone decide whose the group is, so it is asked whatever the
     * page's own step answers, and inside the page's lock.
     *
     * @param array{state: string, user_id: int|null}|null $desired
     */
    #[DataProvider('pages')]
    public function testThePagesDelegatorGroupIsAskedInTheSameRun(string $answer, ?array $desired, int $author): void
    {
        \AlignWorld::$desired            = $desired;
        \AlignWorld::$author[self::PAGE] = $author;

        self::assertSame($answer, A::align(self::PAGE));
        self::assertSame([[self::PAGE, ['bcc_page_owner_align:' . self::PAGE]]], \AlignWorld::$groupCalls);
        self::assertSame([], \AlignWorld::$held, 'and the lock is free again');
    }

    /** A run that is refused the page's lock leaves the group alone too. */
    public function testTheGroupIsNotAskedWithoutThePagesLock(): void
    {
        \AlignWorld::$busyLocks = ['bcc_page_owner_align:' . self::PAGE];

        self::assertSame('locked', A::align(self::PAGE));
        self::assertSame([], \AlignWorld::$groupCalls);
    }

    /** The page is done, its group isn't: only the queue waits, and the page is not reported as wrong. */
    public function testAGroupThatIsNotRightKeepsThePageQueued(): void
    {
        \AlignWorld::$desired = ['state' => 'RESOLVED', 'user_id' => 5];
        foreach (['misaligned', 'unknown'] as $i => $group) {
            \AlignWorld::$group = $group;

            self::assertSame($group, A::align(self::PAGE));
            self::assertSame([self::PAGE], A::pending());
            self::assertCount(1, \AlignWorld::$logRows, 'the hand-over is written once, by the run that made it');
            self::assertCount($i + 1, \AlignWorld::$refreshed, 'the stored page row is refreshed');
        }
        self::assertSame([], \AlignWorld::$metrics, 'the group counts its own');

        \AlignWorld::$group = 'aligned';
        self::assertSame('noop', A::align(self::PAGE));
        self::assertSame([], A::pending());
    }

    /** What the page's own step says is not covered up by a group that is right. */
    public function testAPageThatIsNotRightStaysQueuedBesideARightGroup(): void
    {
        \AlignWorld::$desired            = ['state' => 'RESOLVED', 'user_id' => 5];
        \AlignWorld::$author[self::PAGE] = 9;
        \AlignWorld::$group              = 'aligned';

        self::assertSame('misaligned', A::align(self::PAGE));
        self::assertSame([self::PAGE], A::pending());
        self::assertSame(['validator_relationships/page_owner_misaligned'], \AlignWorld::$metrics);
    }

    /** The groups are walked with a cursor of their own; the pages' cursor doesn't move for them. */
    public function testTheDiscoveryPassQueuesPagesWhoseGroupHasTheWrongOwner(): void
    {
        \AlignWorld::$departedPages = [1001];
        \AlignWorld::$groupPages    = [70001, 70002];

        A::discover();

        self::assertSame([self::PAGE, 1001, 70001, 70002], A::pending());
        self::assertSame(0, \AlignWorld::$options[A::DISCOVERY_CURSOR]);

        \AlignWorld::$departedPages = range(1001, 1000 + A::DISCOVERY_BATCH);
        A::discover();
        self::assertSame(1000 + A::DISCOVERY_BATCH, \AlignWorld::$options[A::DISCOVERY_CURSOR]);
    }
}
