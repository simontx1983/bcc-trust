<?php
/**
 * FloorLedgerService — the A2 landing ledger's read.
 *
 * WHAT THIS SUITE IS FOR. Three properties, each of which would be
 * invisible to an ordinary "does it return rows" test:
 *
 *  1. ⭐ VIEWER-INVARIANCE. The payload enters a cache every reader
 *     shares, so every gate must be asked about the ANONYMOUS viewer.
 *     That lives in the ARGUMENTS, not the return values, so the gate
 *     doubles are spies and the assertions read them
 *     ({@see testGatesAreAskedAboutTheAnonymousViewer}). Substituting the
 *     request's user for that `0` is the regression that would serve one
 *     admin's view of a secret page to the world, and it would pass every
 *     row-counting test ever written.
 *
 *  2. ⭐ UNKNOWN PUBLISHES NOTHING, AND IS NOT CACHED. "Empty" and
 *     "unknown" produce the same list and must not produce the same cache
 *     behaviour — caching an unknown would serve an empty ledger for the
 *     whole TTL after the database recovered. The empty-week control
 *     ({@see testAQuietWeekIsCached}) is what makes the two
 *     distinguishable; without it a service that never cached anything
 *     would pass both failure tests.
 *
 *  3. ⭐ THE VOUCH/REVIEW SPLIT (option 1, 2026-12-02). There is no
 *     Vouches section in F-341, so the actor's Reviews switch governs
 *     their REVIEWS and must not touch their vouches. One actor, one
 *     switch, two events, opposite outcomes — in a single test, because
 *     two separate tests would both pass if the switch were applied to
 *     everything or to nothing.
 *
 * The gates themselves are NOT re-tested here — each has its own suite,
 * and {@see FloorLedgerPublicProfileGateTest} covers the viewer-independent
 * F-02 reader. What is tested here is the COMPOSITION. (⚠ No count: this
 * sentence said "the four gates" and the list has grown twice since.)
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\FloorLedgerService;
use BCC\Trust\Tests\Stubs\FloorLedgerFakes;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FloorLedgerServiceTest extends TestCase
{
    private const NOW = '2026-12-02 12:00:00';

    /** Actors. */
    private const ALICE = 11;
    private const BOB   = 12;
    private const CAROL = 13;

    /** A validator page, and a member self-page for CAROL. */
    private const VALIDATOR_PAGE = 5001;
    private const SELF_PAGE_CAROL = 1_000_000_000 + self::CAROL;

    /** Keys an item may carry — nothing else may ever appear. */
    private const ITEM_KEYS   = ['kind', 'actor', 'target', 'grade'];
    private const ACTOR_KEYS  = ['handle', 'display_name', 'links'];
    private const TARGET_KEYS = ['kind', 'name', 'links'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/floor-ledger-stubs.php';
        FloorLedgerFakes::reset(self::NOW);

        // A baseline where everyone and everything passes, so each test
        // below changes exactly ONE thing and the failure it causes is
        // unambiguous.
        $GLOBALS['__bcc_floor']['public_profile'] = [self::ALICE, self::BOB, self::CAROL];
        $GLOBALS['__bcc_floor']['visible_pages']  = [self::VALIDATOR_PAGE];
        $GLOBALS['__bcc_floor']['members'] = [
            self::ALICE => ['id' => self::ALICE, 'user_login' => 'u_alice', 'display_name' => 'Alice', 'handle' => 'alice'],
            self::BOB   => ['id' => self::BOB,   'user_login' => 'u_bob',   'display_name' => 'Bob',   'handle' => 'bob'],
            self::CAROL => ['id' => self::CAROL, 'user_login' => 'u_carol', 'display_name' => 'Carol', 'handle' => 'carol'],
        ];
        $GLOBALS['__bcc_floor']['posts'] = [
            self::VALIDATOR_PAGE => [
                'post_name'  => 'injective-validator',
                'post_title' => 'Injective Validator',
                'page_type'  => 'validator',
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_floor']);
        parent::tearDown();
    }

    private function service(): FloorLedgerService
    {
        return new FloorLedgerService(
            new VoteRepository(),
            new AttestationRepository(),
            new UserInfoRepository(),
            new ReputationRepository(),
            new UserMiniRepository()
        );
    }

    /** ALICE reviewed the validator; BOB vouched for CAROL, earlier. */
    private function seedOneOfEach(): void
    {
        $GLOBALS['__bcc_floor']['reviews'] = [
            FloorLedgerFakes::review(901, self::ALICE, self::VALIDATOR_PAGE, 1, '2026-12-02 10:00:00'),
        ];
        $GLOBALS['__bcc_floor']['attestations'] = [
            FloorLedgerFakes::attestation(701, self::BOB, 'user_profile', self::CAROL, 'vouch', '2026-12-01 09:00:00'),
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // The happy path, and the shape
    // ──────────────────────────────────────────────────────────────────

    public function testEmitsBothKindsNewestFirstWithServerResolvedNamesAndLinks(): void
    {
        $this->seedOneOfEach();

        $payload = $this->service()->ledger(8);

        self::assertSame('7d', $payload['window']);
        self::assertCount(2, $payload['items']);

        // Newest first — the review is the only time signal in the list.
        self::assertSame('review', $payload['items'][0]['kind']);
        self::assertSame('vouch', $payload['items'][1]['kind']);

        self::assertSame(
            [
                'kind'   => 'review',
                'actor'  => [
                    'handle'       => 'alice',
                    'display_name' => 'Alice',
                    'links'        => ['self' => '/u/alice'],
                ],
                'target' => [
                    'kind'  => 'validator',
                    'name'  => 'Injective Validator',
                    'links' => ['self' => '/v/injective-validator'],
                ],
                'grade'  => 'trust',
            ],
            $payload['items'][0],
            'the review row is fully server-resolved: verb, grade, two names, two links'
        );

        self::assertSame(
            [
                'kind'   => 'vouch',
                'actor'  => [
                    'handle'       => 'bob',
                    'display_name' => 'Bob',
                    'links'        => ['self' => '/u/bob'],
                ],
                'target' => [
                    'kind'  => 'member',
                    'name'  => 'Carol',
                    'links' => ['self' => '/u/carol'],
                ],
            ],
            $payload['items'][1],
            'a member target carries kind + name, and a vouch carries NO grade key'
        );
    }

    /**
     * ⭐ No ids, timestamps or counts — asserted as a CLOSED key set plus a
     * value scan, not as "the fields I remembered to check". A new field
     * added to the builder fails this test until somebody decides it
     * belongs on a public, anonymous surface.
     */
    public function testPayloadCarriesNoIdentifierTimestampOrCount(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['reviews'][] =
            FloorLedgerFakes::review(902, self::BOB, self::SELF_PAGE_CAROL, -1, '2026-12-02 11:00:00');

        $payload = $this->service()->ledger(8);

        self::assertSame(['items', 'window'], array_keys($payload));
        self::assertNotEmpty($payload['items']);

        foreach ($payload['items'] as $i => $item) {
            self::assertSame(
                [],
                array_diff(array_keys($item), self::ITEM_KEYS),
                "item {$i} carries a key outside the published set"
            );
            self::assertSame([], array_diff(array_keys($item['actor']), self::ACTOR_KEYS));
            self::assertSame([], array_diff(array_keys($item['target']), self::TARGET_KEYS));
            self::assertSame(['self'], array_keys($item['actor']['links']));
            self::assertSame(['self'], array_keys($item['target']['links']));

            // And no value is a datetime or a bare number smuggled past
            // the key check.
            array_walk_recursive($item, static function ($value) use ($i): void {
                self::assertIsString($value, "item {$i} carries a non-string value");
                self::assertDoesNotMatchRegularExpression(
                    '/\d{4}-\d{2}-\d{2}/',
                    $value,
                    "item {$i} carries a date-shaped value"
                );
            });
        }
    }

    public function testGradeComesFromTheSharedConverterAndOnlyAppearsOnReviews(): void
    {
        $GLOBALS['__bcc_floor']['reviews'] = [
            FloorLedgerFakes::review(901, self::ALICE, self::VALIDATOR_PAGE, 5, '2026-12-02 10:00:00'),
            FloorLedgerFakes::review(902, self::ALICE, self::SELF_PAGE_CAROL, 0, '2026-12-02 09:00:00'),
            FloorLedgerFakes::review(903, self::BOB, self::SELF_PAGE_CAROL, -3, '2026-12-02 08:00:00'),
        ];
        $GLOBALS['__bcc_floor']['attestations'] = [
            FloorLedgerFakes::attestation(701, self::BOB, 'validator_card', self::VALIDATOR_PAGE, 'stand_behind', '2026-12-02 07:00:00'),
        ];

        $items = $this->service()->ledger(8)['items'];

        self::assertSame(['trust', 'neutral', 'caution'], [
            $items[0]['grade'],
            $items[1]['grade'],
            $items[2]['grade'],
        ], 'any positive is trust, 0 neutral, any negative caution — ReviewBodyHydrator::voteTypeToGrade');

        self::assertSame('stand_behind', $items[3]['kind']);
        self::assertArrayNotHasKey('grade', $items[3]);
    }

    // ──────────────────────────────────────────────────────────────────
    // ⭐ Viewer-invariance
    // ──────────────────────────────────────────────────────────────────

    /**
     * Every gate is asked about viewer 0, and PageAccess is told
     * explicitly NOT to apply an exemption.
     *
     * ⚠ The `false` matters as much as the `0`: PageAccess's default
     * resolves the exemption from the request's user, so an ADMIN warming
     * this cache would publish secret pages to everyone. `null` here is a
     * failure, not a near-miss.
     */
    public function testGatesAreAskedAboutTheAnonymousViewer(): void
    {
        $this->seedOneOfEach();
        $this->service()->ledger(8);

        $pageGate = FloorLedgerFakes::calls('page_gate');
        self::assertNotEmpty($pageGate, 'the page gate was never consulted');
        foreach ($pageGate as $call) {
            self::assertSame(0, $call['viewer'], 'the page gate must be asked about the ANONYMOUS viewer');
            self::assertFalse($call['exempt'], 'the exemption must be passed explicitly as false, never defaulted');
        }

        $sectionGate = FloorLedgerFakes::calls('section_gate');
        self::assertNotEmpty($sectionGate, 'the F-341 gate was never consulted');
        foreach ($sectionGate as $call) {
            self::assertSame(0, $call['viewer'], 'the section gate must be asked about the ANONYMOUS viewer');
            self::assertSame('reviews', $call['section']);
        }
    }

    public function testActorsArePrimedOnceSoTheSectionGateIsNotNPlusOne(): void
    {
        $this->seedOneOfEach();
        $this->service()->ledger(8);

        $primes = FloorLedgerFakes::calls('section_prime');
        self::assertCount(1, $primes, 'the show-flags are primed in ONE batched read');
        self::assertEqualsCanonicalizing([self::ALICE, self::BOB], $primes[0]);
    }

    public function testWindowBoundaryIsSevenDaysOnTheSiteClock(): void
    {
        $this->seedOneOfEach();
        $this->service()->ledger(8);

        // ⚠ The site clock, not gmdate(): both tables write created_at
        // with current_time() (F-87 L3).
        $expected = '2026-11-25 12:00:00';
        self::assertSame($expected, FloorLedgerFakes::calls('reviews_read')[0]['since']);
        self::assertSame($expected, FloorLedgerFakes::calls('atts_read')[0]['since']);
    }

    // ──────────────────────────────────────────────────────────────────
    // The privacy filters
    // ──────────────────────────────────────────────────────────────────

    public function testSuspendedActorIsAbsent(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['suspended'] = [self::ALICE];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], 'only ALICE\'s review should have gone');
    }

    public function testSuspendedMemberTargetIsAbsent(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['suspended'] = [self::CAROL];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('review', $items[0]['kind'], 'the vouch FOR CAROL should have gone');
    }

    public function testNonPublicProfileIsAbsentAsActorAndAsTarget(): void
    {
        $this->seedOneOfEach();
        // ALICE went members-only, CAROL went private: the review loses
        // its actor and the vouch loses its target.
        $GLOBALS['__bcc_floor']['public_profile'] = [self::BOB];

        self::assertSame([], $this->service()->ledger(8)['items']);
    }

    /**
     * ⭐ THE LISTING OPT-OUT, owner decision 2026-12-02: a member who
     * turned on "hide me from member search" is not named here either.
     *
     * Asserted on the ACTOR and the member TARGET in one test, because the
     * gate lives in memberPasses() and a version that read the flag for
     * only one of the two would pass a test that checked only that one.
     */
    public function testAMemberWhoOptedOutOfListingIsAbsentAsActorAndAsTarget(): void
    {
        $this->seedOneOfEach();

        // ALICE wrote the review, CAROL is the vouch's target.
        $GLOBALS['__bcc_floor']['listing_optout'] = [self::ALICE => true, self::CAROL => true];

        self::assertSame(
            [],
            $this->service()->ledger(8)['items'],
            'the review loses its actor and the vouch loses its target'
        );
    }

    /** The actor half on its own, so the failure above is attributable. */
    public function testOnlyTheOptedOutMembersRowGoes(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['listing_optout'] = [self::ALICE => true];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], "only ALICE's review should have gone");
    }

    /**
     * ⚠ An UNREADABLE opt-out drops the row AND stops the payload being
     * cached — one `flag()` call does both, so both halves are pinned
     * here. Caching a row whose setting could not be read would publish a
     * member who may have opted out, for the whole TTL.
     */
    public function testAnUnreadableListingOptOutDropsTheRowAndBlocksTheCache(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['listing_optout'] = [self::ALICE => 'unknown'];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items, 'the row whose setting could not be read is dropped');
        self::assertSame('vouch', $items[0]['kind']);
        self::assertSame(
            [],
            FloorLedgerFakes::calls('cache_set'),
            'and the payload must not be shared, because one member could not be judged'
        );
    }

    /**
     * ⭐ CONTROL for the three tests above, and the reason they mean
     * anything: with nobody opted out, both rows are present AND the
     * payload is cached. A gate that dropped everyone, or a service that
     * never cached, would satisfy all three without this.
     */
    public function testWithNobodyOptedOutBothRowsStandAndThePayloadIsCached(): void
    {
        $this->seedOneOfEach();

        $payload = $this->service()->ledger(8);

        self::assertCount(2, $payload['items']);
        self::assertCount(1, FloorLedgerFakes::calls('cache_set'));
    }

    /**
     * The opt-out is primed ONCE for every member in the batch — actors
     * and member targets together — so the per-member reads are memo hits.
     * ⚠ And it must be the search-opt-out prime: the plain one leaves the
     * legacy key unprimed and every call reads again, silently.
     */
    public function testTheListingOptOutIsPrimedOnceForEveryMember(): void
    {
        $this->seedOneOfEach();
        $this->service()->ledger(8);

        $primes = FloorLedgerFakes::calls('optout_prime');
        self::assertCount(1, $primes, 'one batched prime, not one read per member');
        self::assertEqualsCanonicalizing(
            [self::ALICE, self::BOB, self::CAROL],
            $primes[0],
            'actors and member targets are primed together'
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // ⭐ The staff "not for public surfaces" flag
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⭐ A STAFF-FLAGGED TEST ACCOUNT IS NOT NAMED HERE, owner decision
     * 2026-12-02 (A3). Asserted on the actor and on the member target in
     * ONE test, because the gate lives in memberPasses() and a version
     * that filtered only the actor would pass a test that checked only
     * the actor.
     */
    public function testAStaffExcludedAccountIsAbsentAsActorAndAsTarget(): void
    {
        $this->seedOneOfEach();

        // ALICE wrote the review; CAROL is the vouch's target.
        $GLOBALS['__bcc_floor']['public_excluded'] = [self::ALICE, self::CAROL];

        self::assertSame(
            [],
            $this->service()->ledger(8)['items'],
            'the review loses its actor and the vouch loses its target'
        );
    }

    /** The actor half alone, so the failure above is attributable. */
    public function testOnlyTheStaffExcludedAccountsRowGoes(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['public_excluded'] = [self::ALICE];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], "only ALICE's review should have gone");
    }

    /**
     * ⭐ THE CONTROL, and it is keyed on IDENTITY rather than on the list
     * being non-empty: an account nobody in this build is party to is
     * flagged, and both rows still stand and the payload is still shared.
     * A filter that dropped everything whenever the list was non-empty —
     * or one that never cached — fails here and passes everything above.
     */
    public function testFlaggingAnUnrelatedAccountChangesNothing(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['public_excluded'] = [99];

        $payload = $this->service()->ledger(8);

        self::assertCount(2, $payload['items']);
        self::assertCount(1, FloorLedgerFakes::calls('cache_set'));
    }

    /**
     * ⚠⚠ AN UNREADABLE EXCLUSION LIST PUBLISHES NOTHING AND IS NOT CACHED.
     * `[]` would mean "nobody is flagged" and publish exactly the accounts
     * the flag exists to withhold, so the repository answers `null` and
     * this is where that `null` is pinned to an empty, unshared payload.
     * ⚠ The 200-with-empty-items envelope is contract §4.36's, not the hot
     * feed's 503 — both fail closed, and the difference is deliberate.
     */
    public function testAnUnknownExclusionListPublishesNothingAndIsNotCached(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['public_excluded'] = null;

        $payload = $this->service()->ledger(8);

        self::assertSame([], $payload['items']);
        self::assertSame('7d', $payload['window'], 'the envelope is unchanged — no error shape here');
        self::assertSame(
            [],
            FloorLedgerFakes::calls('cache_set'),
            'an unknown must not be shared with every reader for the whole TTL'
        );
        self::assertNotEmpty(
            FloorLedgerFakes::calls('log_error'),
            'and it is logged, not swallowed'
        );
    }

    /**
     * One read for the whole build, not one per member: the list is
     * site-wide, so a per-member read would be an N+1 over a usermeta
     * table for an answer that cannot change inside one build.
     */
    public function testTheExclusionListIsReadOnceForTheWholeBuild(): void
    {
        $this->seedOneOfEach();
        $this->service()->ledger(8);

        self::assertCount(
            1,
            FloorLedgerFakes::calls('public_exclusion_read'),
            'one batched read, not one per member'
        );
    }

    public function testShadowLimitedMemberIsAbsent(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['shadow_limited'] = [self::BOB];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('review', $items[0]['kind'], 'BOB\'s vouch should have gone');
    }

    public function testHiddenTargetPageIsAbsent(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['visible_pages'] = [];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], 'the review of the now-hidden page should have gone');
    }

    /**
     * ⭐ OPTION 1, 2026-12-02. One actor, one switch, two events.
     *
     * There is no Vouches section in F-341, so BOB's `reviews_hidden`
     * removes the review he wrote and leaves the vouch he cast — which is
     * public by design (§4.22). Asserting both halves in ONE test is
     * deliberate: split in two, a service that applied the switch to
     * everything would pass the first and a service that applied it to
     * nothing would pass the second.
     */
    public function testHidingTheReviewsSectionRemovesTheReviewAndKeepsTheVouch(): void
    {
        $GLOBALS['__bcc_floor']['reviews'] = [
            FloorLedgerFakes::review(901, self::BOB, self::VALIDATOR_PAGE, 1, '2026-12-02 10:00:00'),
        ];
        $GLOBALS['__bcc_floor']['attestations'] = [
            FloorLedgerFakes::attestation(701, self::BOB, 'user_profile', self::CAROL, 'vouch', '2026-12-02 09:00:00'),
        ];
        $GLOBALS['__bcc_floor']['hides_reviews'] = [self::BOB => true];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind']);
        self::assertSame('bob', $items[0]['actor']['handle']);
    }

    /** Anti-vacuity for the test above: with the switch OFF, both appear. */
    public function testWithTheReviewsSectionShownBothEventsAppear(): void
    {
        $GLOBALS['__bcc_floor']['reviews'] = [
            FloorLedgerFakes::review(901, self::BOB, self::VALIDATOR_PAGE, 1, '2026-12-02 10:00:00'),
        ];
        $GLOBALS['__bcc_floor']['attestations'] = [
            FloorLedgerFakes::attestation(701, self::BOB, 'user_profile', self::CAROL, 'vouch', '2026-12-02 09:00:00'),
        ];

        self::assertCount(2, $this->service()->ledger(8)['items']);
    }

    // ──────────────────────────────────────────────────────────────────
    // ⭐ Unknown publishes nothing — and is not cached
    // ──────────────────────────────────────────────────────────────────

    public function testUnknownSuspensionPublishesNothingAndIsNotCached(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['suspended'] = null;

        $payload = $this->service()->ledger(8);

        self::assertSame([], $payload['items']);
        self::assertSame('7d', $payload['window']);
        self::assertSame([], FloorLedgerFakes::calls('cache_set'), 'an UNKNOWN must not be cached for every reader');
    }

    public function testACandidateReadThatDidNotRunPublishesNothingAndIsNotCached(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['reviews_throw'] = true;

        $payload = $this->service()->ledger(8);

        self::assertSame([], $payload['items']);
        self::assertSame([], FloorLedgerFakes::calls('cache_set'));
        self::assertNotEmpty(FloorLedgerFakes::calls('log_error'), 'a read that did not run is logged, not swallowed');
    }

    public function testAnAttestationReadThatDidNotRunAlsoPublishesNothing(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['atts_throw'] = true;

        self::assertSame([], $this->service()->ledger(8)['items']);
        self::assertSame([], FloorLedgerFakes::calls('cache_set'));
    }

    /**
     * ⭐ THE CONTROL that makes the two tests above mean something: an
     * empty list from a week that really was quiet IS cached. Without
     * this, a service that simply never cached anything would pass every
     * "not cached" assertion above.
     */
    public function testAQuietWeekIsCached(): void
    {
        $payload = $this->service()->ledger(8);

        self::assertSame([], $payload['items']);
        self::assertCount(1, FloorLedgerFakes::calls('cache_set'));
        // 60, not FloorLedgerService::CACHE_TTL: a literal, so a change to
        // the constant (which the endpoint's Cache-Control is built from)
        // fails here and has to be made on purpose.
        self::assertSame(60, FloorLedgerFakes::calls('cache_set')[0]['ttl']);
    }

    /**
     * The endpoint's `Cache-Control` is BUILT from this service's TTL, so
     * the object cache and the shared caches go stale together.
     *
     * ⚠ SOURCE TEXT, NOT BEHAVIOUR. This reads FloorLedgerEndpoint.php with
     * its comments stripped; it does not run the endpoint (that needs the
     * plugin's repositories). It catches the regression that matters here,
     * a literal `max-age` coming back beside the constant, and nothing
     * subtler: the header value on the wire is not pinned by any test.
     */
    public function testTheEndpointBuildsItsCacheHeaderFromThisTtl(): void
    {
        $source = (string) file_get_contents(
            __DIR__ . '/../../app/Domain/Core/REST/FloorLedgerEndpoint.php'
        );
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $code = (string) preg_replace('/\s+/', ' ', $code);

        self::assertStringContainsString(
            "header('Cache-Control', sprintf( 'public, max-age=%d, s-maxage=%d', FloorLedgerService::CACHE_TTL, FloorLedgerService::CACHE_TTL ))",
            $code,
            'the header is built from the service TTL, both directives'
        );
        self::assertDoesNotMatchRegularExpression(
            '/(?:max-age|s-maxage)=\d/',
            $code,
            'no literal max-age or s-maxage beside the constant'
        );
        self::assertSame(
            'public, max-age=60, s-maxage=60',
            sprintf('public, max-age=%d, s-maxage=%d', FloorLedgerService::CACHE_TTL, FloorLedgerService::CACHE_TTL),
            'what that builds today'
        );
    }

    /**
     * An UNREADABLE "hide my real name" flag masks the name AND moves
     * PrivacySettings' unread counter, so the payload is true for this
     * request only and must not be written to the shared cache.
     */
    public function testANameMaskedByAnUnREADABLEFlagIsServedButNotCached(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['bump_unread'] = true;

        $payload = $this->service()->ledger(8);

        self::assertNotEmpty($payload['items'], 'the reader still gets the list — degraded, not withheld');
        self::assertSame('@alice', $payload['items'][0]['actor']['display_name']);
        self::assertSame(
            [],
            FloorLedgerFakes::calls('cache_set'),
            'a payload whose names could not be judged must not be served to every reader for the TTL'
        );
    }

    /**
     * ⭐ THE CONTROL for the test above, and the reason the counter is
     * read at all: a member who DELIBERATELY hid their real name is a
     * stable fact about them, so '@handle' is the correct public answer
     * and the page is perfectly cacheable. Only a read that FAILED
     * blocks the write. Without this pair, "never cache a masked name"
     * would look like the same rule and would throw away the cache for
     * every page carrying such a member.
     */
    public function testANameHiddenBYCHOICEIsStillCached(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['real_name_hidden'] = [self::ALICE => true];

        $payload = $this->service()->ledger(8);

        self::assertSame('@alice', $payload['items'][0]['actor']['display_name']);
        self::assertCount(1, FloorLedgerFakes::calls('cache_set'));
    }

    // ──────────────────────────────────────────────────────────────────
    // Dropping what cannot be rendered
    // ──────────────────────────────────────────────────────────────────

    public function testAnUnknownKindOrTargetKindIsDropped(): void
    {
        $GLOBALS['__bcc_floor']['attestations'] = [
            FloorLedgerFakes::attestation(701, self::BOB, 'user_profile', self::CAROL, 'endorse', '2026-12-02 10:00:00'),
            FloorLedgerFakes::attestation(702, self::BOB, 'hall_card', 9001, 'vouch', '2026-12-02 09:00:00'),
        ];

        self::assertSame(
            [],
            $this->service()->ledger(8)['items'],
            'a kind or target_kind this surface does not publish is never guessed at'
        );
    }

    public function testAMemberWithNoHandleIsDropped(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['members'][self::ALICE]['handle'] = null;

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], 'no handle means no profile URL — the row goes, it is not linkless');
    }

    public function testAnUnpublishedTargetPageIsDropped(): void
    {
        $this->seedOneOfEach();
        // Visible per the privacy gate, but not PUBLISHED (F-90), so the
        // post read does not return it and its title must not be read out.
        $GLOBALS['__bcc_floor']['posts'] = [];

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind']);
        self::assertSame('publish', FloorLedgerFakes::calls('get_posts')[0]['post_status']);
        self::assertSame('peepso-page', FloorLedgerFakes::calls('get_posts')[0]['post_type']);
    }

    /**
     * ⭐ A LEGACY page has NO `_bcc_page_type`, and '' means PROJECT — the
     * '' → 'builder' default CardViewService, PageReadModelRepository and
     * PageCardPrefetcher all apply. Reading the raw meta instead dropped
     * every such page: privacy-safe, so no gate test caught it, but it
     * silently lost real events and made this surface disagree with every
     * other page surface about what an untyped page is. Found in review
     * of #942.
     */
    public function testALegacyPageWithNoTypeIsAProjectAndIsKept(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['posts'][self::VALIDATOR_PAGE]['page_type'] = '';

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(2, $items, 'the untyped page must still produce its review row');
        self::assertSame('project', $items[0]['target']['kind']);
        self::assertSame('/p/injective-validator', $items[0]['target']['links']['self']);
    }

    public function testAPageWithNoRecognisedTypeIsDropped(): void
    {
        $this->seedOneOfEach();
        $GLOBALS['__bcc_floor']['posts'][self::VALIDATOR_PAGE]['page_type'] = 'something-new';

        $items = $this->service()->ledger(8)['items'];

        self::assertCount(1, $items);
        self::assertSame('vouch', $items[0]['kind'], 'an unmapped page type has no link prefix, so no row');
    }

    // ──────────────────────────────────────────────────────────────────
    // Bounds and caching
    // ──────────────────────────────────────────────────────────────────

    public function testLimitIsHonouredAndClamped(): void
    {
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $rows[] = FloorLedgerFakes::review(
                900 + $i,
                self::ALICE,
                self::VALIDATOR_PAGE,
                1,
                sprintf('2026-12-02 %02d:00:00', 11 - $i)
            );
        }
        $GLOBALS['__bcc_floor']['reviews'] = $rows;

        self::assertCount(3, $this->service()->ledger(3)['items']);

        // ⚠ THIS IS THE SERVICE'S SECOND LINE OF DEFENCE, NOT THE ROUTE'S
        // ANSWER. The endpoint refuses an out-of-range `limit` with a 400
        // (contract §4.36), which is what a client sees; these two cases
        // say only that a value reaching the service past its schema — a
        // bypassed arg declaration, or an internal caller — cannot widen
        // the page. Said explicitly because the original wording here
        // ("an over-large limit clamps, it does not refuse") read as the
        // endpoint's behaviour and contradicted the contract.
        // {@see FloorLedgerRouteDeclarationTest} owns the refusal.
        self::assertCount(12, $this->service()->ledger(999)['items'], 'the service clamps to MAX_LIMIT rather than trusting its caller');
        self::assertCount(1, $this->service()->ledger(0)['items'], 'and clamps a non-positive value to 1');
    }

    public function testAWarmCacheIsServedWithoutReadingAgain(): void
    {
        $this->seedOneOfEach();

        $first = $this->service()->ledger(8);
        self::assertCount(1, FloorLedgerFakes::calls('reviews_read'));

        $second = $this->service()->ledger(8);
        self::assertSame($first, $second);
        self::assertCount(1, FloorLedgerFakes::calls('reviews_read'), 'the second call was served from the cache');
    }

    public function testEachLimitIsCachedSeparately(): void
    {
        $this->seedOneOfEach();

        $this->service()->ledger(8);
        $this->service()->ledger(2);

        $keys = array_column(FloorLedgerFakes::calls('cache_set'), 'key');
        self::assertCount(2, array_unique($keys), 'a 2-row page must not be served to an 8-row request');
    }

    // ──────────────────────────────────────────────────────────────────
    // The property no double can see
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⚠ A SOURCE assertion, and it is here because the spies above
     * cannot see this one: a build that called `get_current_user_id()`
     * directly, or went through `ProfileAccess::filterVisible()`, would
     * satisfy every argument assertion in this file while still making
     * the cached payload depend on whoever warmed it.
     *
     * It COMPLEMENTS the behavioural tests and replaces none of them.
     */
    public function testTheBuilderNeverConsultsTheRequestUser(): void
    {
        $src = (string) file_get_contents(
            __DIR__ . '/../../app/Domain/Core/Services/FloorLedgerService.php'
        );
        self::assertNotSame('', $src, 'the source could not be read, so this test proves nothing');

        // Strip comments: the class docblock EXPLAINS both of these, and a
        // test that matched prose would fail on its own documentation.
        $code = '';
        foreach (token_get_all($src) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        self::assertStringNotContainsString(
            'get_current_user_id',
            $code,
            'the ledger is built for the anonymous viewer; reading the request user makes the shared cache viewer-dependent'
        );
        self::assertStringNotContainsString(
            'filterVisible',
            $code,
            'filterVisible() resolves the viewer internally — use ProfileAccess::publicProfileAmong()'
        );
    }

}
