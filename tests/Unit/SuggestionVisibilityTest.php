<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\SuspensionRepository;
use BCC\Trust\Core\Repositories\UserSyncRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Services\SuggestionService;
use BCC\Trust\Core\Services\UserViewService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * §F-02 on member suggestions (GET /suggestions/users). Suggestions are
 * DISCOVERY, so they apply the directory's rule, the REAL
 * ProfileAccess::filterVisible (the profile ladder, banned accounts, blocks,
 * hide_from_search) over a PeepSoUserSearch double that admits only the
 * `visible` fixture. Before, a private or search-hidden member was
 * suggested by handle, name and avatar.
 *
 * Covered on all three places a member reaches the response: the ranked
 * pool, the cold-start top-up, and the mutual_follows reason's sample
 * avatars.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SuggestionVisibilityTest extends TestCase
{
    private const VIEWER = 5101;

    protected function setUp(): void
    {
        // Doubles first: they must exist before the real classes autoload.
        require_once dirname(__DIR__) . '/Stubs/suggestion-visibility-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/filter-visible-stubs.php';

        $GLOBALS['__bcc_fv']        = ['visible' => [], 'admin' => false, 'constructed' => []];
        $GLOBALS['__bcc_fv_viewer'] = self::VIEWER;
        $GLOBALS['__bcc_sv']        = ['users' => [], 'avatar_calls' => []];
        $GLOBALS['__bcc_sp']        = ['followers' => [], 'shared_validators' => []];
        UserSyncRepository::$recent = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_sp']);
        parent::tearDown();
    }

    // ── the ranked pool ─────────────────────────────────────────────────

    public function testAHiddenCandidateNeverTakesASlotAndTheNextVisibleOneMovesUp(): void
    {
        self::visible([22, 23, 24]); // 21, the best score, is hidden

        $ranked = self::rank(self::pool([21 => 9.0, 22 => 8.0, 23 => 7.0, 24 => 6.0]), 2);

        self::assertSame([22, 23], array_column($ranked, 'id'));
        self::assertSame(8.0, $ranked[0]['score']);
        self::assertArrayHasKey('follows_you', $ranked[0]['signals'], 'the row keeps its signals for the reason');
    }

    public function testTheOrderIsStillScoreThenId(): void
    {
        self::visible([30, 31, 32]);

        $ranked = self::rank(self::pool([31 => 5.0, 30 => 5.0, 32 => 9.0]), 3);

        self::assertSame([32, 30, 31], array_column($ranked, 'id'));
    }

    /**
     * filterVisible REFUSES a set over FILTER_VISIBLE_MAX (answers []), and
     * the pool can be larger, so it is asked in rank-ordered chunks.
     */
    public function testAPoolLargerThanOneVisibilityCallIsAskedInChunks(): void
    {
        $scores = [];
        for ($id = 1; $id <= 600; $id++) {
            $scores[$id] = (float) (1000 - $id); // rank order is 1, 2, … 600
        }
        self::visible(range(551, 600));

        $ranked = self::rank(self::pool($scores), 3);

        self::assertSame([551, 552, 553], array_column($ranked, 'id'));
        $asked = array_map(static fn (array $c): int => count($c['args']['include']), $GLOBALS['__bcc_fv']['constructed']);
        self::assertSame([500, 100], $asked, 'two calls, neither over the bound');
    }

    public function testTheWalkStopsOnceEnoughAreVisible(): void
    {
        $scores = [];
        for ($id = 1; $id <= 600; $id++) {
            $scores[$id] = (float) (1000 - $id);
        }
        self::visible(range(1, 600));

        self::assertSame([1, 2, 3], array_column(self::rank(self::pool($scores), 3), 'id'));
        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed'], 'one query when the first chunk is enough');
    }

    public function testAMemberWhoChangesTheirVisibilityCountsSoAtTheNextRead(): void
    {
        self::visible([21, 22]);
        $ids = static fn (): array => array_column(self::rank(self::pool([21 => 9.0, 22 => 8.0]), 2), 'id');

        self::assertSame([21, 22], $ids());

        unset($GLOBALS['__bcc_fv']['visible'][21]);
        self::assertSame([22], $ids());

        $GLOBALS['__bcc_fv']['visible'][21] = true;
        self::assertSame([21, 22], $ids());
    }

    // ── the cold-start top-up ───────────────────────────────────────────

    public function testTheColdStartTopUpNeverOffersAHiddenMember(): void
    {
        UserSyncRepository::$recent = [41, 42, 43, 44];
        self::visible([42, 43, 44]);

        $two = $this->topUp([], 2);
        self::assertCount(2, $two);
        self::assertNotContains(41, $two);

        $all = $this->topUp([], 4);
        sort($all);
        self::assertSame([42, 43, 44], $all, 'a hidden member never fills a slot');
    }

    public function testTheColdStartTopUpStillAppliesTheExclusions(): void
    {
        UserSyncRepository::$recent = [41, 42, 43];
        self::visible([41, 42, 43]);

        $out = $this->topUp([42 => true], 3);
        sort($out);

        self::assertSame([41, 43], $out);
    }

    // ── the reason's sample avatars ─────────────────────────────────────

    public function testAHiddenSampleMemberIsNeverShownInTheReason(): void
    {
        $GLOBALS['__bcc_sv']['users'] = [51 => true, 52 => true];
        self::visible([51]);

        $avatars = self::sampleAvatars([51, 52]);

        self::assertSame([51], array_keys($avatars));
        self::assertSame('h51', $avatars[51]['handle']);
        self::assertSame([[51]], $GLOBALS['__bcc_sv']['avatar_calls'], "the hidden member's avatar is never resolved");
    }

    public function testNoVisibleSampleMeansNoAvatarLookup(): void
    {
        $GLOBALS['__bcc_sv']['users'] = [51 => true];

        self::assertSame([], self::sampleAvatars([51]));
        self::assertSame([], $GLOBALS['__bcc_sv']['avatar_calls']);
    }

    // ── a shared validator is never used (W-M2, owner 2026-12-18) ─────────
    //
    // Not as a source, a weight, a tie-break or a reason: a suggestion must
    // not tell the viewer what another member holds. These run the REAL
    // getSuggestions(); the `shared_validators` fixture is what a delegation
    // read would answer, so each test fails if suggestions read it again.

    public function testAMemberWhoSharesOnlyAValidatorIsNotSuggestedForIt(): void
    {
        $GLOBALS['__bcc_sp']['followers']         = [601];
        $GLOBALS['__bcc_sp']['shared_validators'] = [602 => ['shared_count' => 3]];
        self::visible([601, 602]);

        $rows = $this->suggestions();

        self::assertSame([601], array_column($rows, 'id'));
        self::assertSame(['code' => 'follows_you', 'label' => 'Watches you'], $rows[0]['suggestion_reason']);
    }

    public function testASharedValidatorChangesNeitherTheOrderNorWhoIsListed(): void
    {
        // Two members identical but for a shared validator, which the
        // HIGHER id has: any weight or tie-break would put it first.
        $GLOBALS['__bcc_sp']['followers']         = [611, 612];
        $GLOBALS['__bcc_sp']['shared_validators'] = [612 => ['shared_count' => 4]];
        self::visible([611, 612]);

        $rows = $this->suggestions();

        self::assertSame([611, 612], array_column($rows, 'id'), 'the same rank: equal scores go by id');
        foreach ($rows as $row) {
            self::assertSame(['code' => 'follows_you', 'label' => 'Watches you'], $row['suggestion_reason'], "member {$row['id']}");
        }
        self::assertSame([611], array_column($this->suggestions(1), 'id'), 'and the same place in a shorter list');
    }

    public function testAMemberWhoSharesOnlyAValidatorComesOnlyFromTheColdStartTopUpLikeAnyone(): void
    {
        // Scored on its validator (any weight), it would come first or
        // second, before the cold-start rows.
        $GLOBALS['__bcc_sp']['followers']         = [621];
        $GLOBALS['__bcc_sp']['shared_validators'] = [622 => ['shared_count' => 2]];
        UserSyncRepository::$recent               = [623, 622, 624];
        self::visible([621, 622, 623, 624]);

        $rows = $this->suggestions();

        self::assertSame(621, $rows[0]['id'] ?? null, 'the scored row comes first');
        self::assertSame('follows_you', $rows[0]['suggestion_reason']['code'] ?? null);
        $tail = array_slice($rows, 1);
        self::assertEqualsCanonicalizing([622, 623, 624], array_column($tail, 'id'), 'then the cold-start rows');
        foreach ($tail as $row) {
            self::assertNull($row['suggestion_reason'], "member {$row['id']}: no reason, like every cold-start row");
        }
    }

    public function testNoReasonIsEverASharedValidator(): void
    {
        $GLOBALS['__bcc_sp']['followers']         = [631];
        $GLOBALS['__bcc_sp']['shared_validators'] = [631 => ['shared_count' => 9], 632 => ['shared_count' => 9]];
        UserSyncRepository::$recent               = [632];
        self::visible([631, 632]);

        $rows = $this->suggestions();

        self::assertSame([631, 632], array_column($rows, 'id'));
        foreach ($rows as $row) {
            $reason = $row['suggestion_reason'];
            self::assertNotSame('co_validator', $reason['code'] ?? null, "member {$row['id']}");
            self::assertStringNotContainsStringIgnoringCase('validator', (string) ($reason['label'] ?? ''), "member {$row['id']}");
            self::assertStringNotContainsStringIgnoringCase('backs', (string) ($reason['label'] ?? ''), "member {$row['id']}");
        }
    }

    // ── followees who hide their watchlist ──────────────────────────────

    /** 701 and 702 show their watchlist, 703 hides it. 703 alone watches 712. */
    private function watchlists(): void
    {
        $GLOBALS['__bcc_sp']['watches'] = [701 => [711], 702 => [711], 703 => [711, 712]];
        $GLOBALS['__bcc_sv']['users']   = [701 => 'h701', 702 => 'h702', 703 => 'h703'];
        self::hideWatchlist(703);
        self::visible([701, 702, 703, 711, 712]);
    }

    private static function hideWatchlist(int ...$ids): void
    {
        foreach ($ids as $id) {
            UserMetaRepository::$rows[$id]['bcc_privacy_watching_hidden'] = ['1'];
        }
    }

    public function testAFolloweeWhoHidesTheirWatchlistIsNotCountedNorShownAndSuggestsNobody(): void
    {
        $this->watchlists();

        $rows = $this->suggestions();

        self::assertSame([711], array_column($rows, 'id'), '712 is known through 703 alone');
        $reason = $rows[0]['suggestion_reason'];
        self::assertSame('Watched by 2 you watch', $reason['label']);
        self::assertSame(['h701', 'h702'], array_column($reason['avatars'], 'handle'));
        self::assertSame([[701, 702]], $GLOBALS['__bcc_sp']['through'], 'left out of the read itself');
    }

    /** Watched by 701, who shows it: 703 (whom the viewer watches) and 713 (whom they don't), both hiding theirs. */
    public function testSomebodyWhoHidesTheirWatchlistIsNotSuggestedThroughSomebodyElse(): void
    {
        $this->watchlists();
        $GLOBALS['__bcc_sp']['watches'][701] = [703, 713, 711];
        self::hideWatchlist(713);
        self::visible([701, 702, 703, 711, 712, 713]);

        self::assertSame([711], array_column($this->suggestions(), 'id'));

        unset(UserMetaRepository::$rows[713]);
        self::assertEqualsCanonicalizing([711, 713], array_column($this->suggestions(), 'id'), 'control: 713 shows it again');
    }

    public function testTheyCountAgainOnceTheyShowIt(): void
    {
        $this->watchlists();
        UserMetaRepository::$rows = [];

        $rows = $this->suggestions();

        self::assertSame([711, 712], array_column($rows, 'id'));
        self::assertSame('Watched by 3 you watch', $rows[0]['suggestion_reason']['label']);
    }

    public function testWhenEveryFolloweeHidesItNothingIsAsked(): void
    {
        $this->watchlists();
        self::hideWatchlist(701, 702);

        self::assertSame([], $this->suggestions());
        self::assertSame([], $GLOBALS['__bcc_sp']['through'] ?? []);
    }

    /** One switch that cannot be read is enough. The other sources go on. */
    public function testUnreadableSwitchesLeaveTheWholeSourceOutAndNothingElse(): void
    {
        $this->watchlists();
        $GLOBALS['__bcc_sp']['followers'] = [721];
        self::visible([701, 702, 703, 711, 712, 721]);
        UserMetaRepository::$unreadable = [702 => true];

        $rows = $this->suggestions();

        self::assertSame([721], array_column($rows, 'id'));
        self::assertSame('follows_you', $rows[0]['suggestion_reason']['code']);
        self::assertSame([], $GLOBALS['__bcc_sp']['through'] ?? []);
    }

    /** Its method has no list to take: no "Watched by" at all, and no fatal. */
    public function testAnOlderCoreGivesNoSecondDegreeSuggestions(): void
    {
        eval('namespace BCC\Core\Repositories; final class PeepSoFollowerRepository {
            public static function getFollowing(int $userId, int $limit = 200): array { return [701]; }
            public static function getFollowers(int $userId, int $limit = 200): array { return [721]; }
            public static function getSecondDegreeCandidatesWithSamples(int $viewerId, int $limit = 200, int $followCap = 200): array {
                return [711 => ["count" => 1, "sample_ids" => [701]]];
            }
        }');
        self::visible([701, 711, 721]);

        self::assertSame([721], array_column($this->suggestions(), 'id'));
    }

    /** bcc-core takes at most 500 ids. Somebody who watches more still gets suggestions. */
    public function testAViewerWhoWatchesMoreMembersThanTheListHoldsStillGetsThem(): void
    {
        $GLOBALS['__bcc_sp']['watches'] = array_fill_keys(range(1001, 1600), [2001]);
        self::hideWatchlist(1001);
        self::visible(range(1001, 2001));

        $rows = $this->suggestions();

        self::assertSame([2001], array_column($rows, 'id'));
        self::assertSame('Watched by 199 you watch', $rows[0]['suggestion_reason']['label'], 'the newest 200, less the one who hides');
    }

    /** One read for the followees and one for the candidates, however many there are. */
    public function testTheSwitchesAreReadInTwoBatches(): void
    {
        $GLOBALS['__bcc_sp']['watches'] = array_fill_keys(range(1001, 1060), range(2001, 2040));
        self::visible(range(1001, 2040));
        UserMetaRepository::$memoize = true;

        self::assertCount(10, $this->suggestions());
        $switchReads = array_filter(
            UserMetaRepository::$reads,
            static fn (array $read): bool => in_array('bcc_privacy_watching_hidden', $read['keys'], true)
        );
        self::assertSame([60, 40], array_values(array_map(static fn (array $read): int => count($read['users']), $switchReads)));
    }

    /** The top-up too: one read for the recently active members, and one who hides their watchlist is still left out. */
    public function testTheTopUpReadsTheSwitchesInOneBatch(): void
    {
        UserSyncRepository::$recent = range(3001, 3040);
        self::visible(range(3001, 3040));
        self::hideWatchlist(3001);
        UserMetaRepository::$memoize = true;

        $ids = $this->topUp([], 40);

        self::assertEqualsCanonicalizing(range(3002, 3040), $ids);
        $switchReads = array_filter(
            UserMetaRepository::$reads,
            static fn (array $read): bool => in_array('bcc_privacy_watching_hidden', $read['keys'], true)
        );
        self::assertSame([40], array_values(array_map(static fn (array $read): int => count($read['users']), $switchReads)));
    }

    public function testTheReasonIsTheHighestContributingSignal(): void
    {
        // Highest contribution wins; an equal one goes by the fixed priority.
        self::assertSame('follows_you', self::topReason([
            'co_hall'     => ['contribution' => 2.0, 'label' => 'h'],
            'follows_you' => ['contribution' => 3.0, 'label' => 'Watches you'],
        ])['code'] ?? null);
        self::assertSame('co_hall', self::topReason([
            'co_nft_community' => ['contribution' => 2.0, 'label' => 'n'],
            'co_hall'          => ['contribution' => 2.0, 'label' => 'h'],
        ])['code'] ?? null);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * The REAL getSuggestions() over the $GLOBALS['__bcc_sp'] sources
     * (suggestion-pool-stubs.php): nobody cautioned, suspended or blocked.
     *
     * @return list<array<string, mixed>>
     */
    private function suggestions(int $limit = 10): array
    {
        require_once dirname(__DIR__) . '/Stubs/suggestion-pool-stubs.php';

        $reputation = new class extends ReputationRepository {
            public function __construct()
            {
            }

            /** @return list<int> */
            public function getCautionAndRiskyUserIdsForExclusion(): array
            {
                return [];
            }
        };
        $suspensions = new class extends SuspensionRepository {
            public function __construct()
            {
            }

            /** @return list<int> */
            public function getActiveSuspendedUserIds(int $limit = 1000): array
            {
                unset($limit);

                return [];
            }
        };

        $service = new SuggestionService(new UserViewService(), $reputation, $suspensions, new WatchingRepository());

        return $service->getSuggestions(self::VIEWER, $limit);
    }

    /**
     * @param array<string, array{contribution: float, label: string, sample_ids?: list<int>}> $signals
     * @return array{code: string, label: string, sample_user_ids?: list<int>}|null
     */
    private static function topReason(array $signals): ?array
    {
        /** @var array{code: string, label: string, sample_user_ids?: list<int>}|null $out */
        $out = (new \ReflectionMethod(SuggestionService::class, 'topReason'))->invoke(null, $signals);

        return $out;
    }

    /** @param list<int> $ids */
    private static function visible(array $ids): void
    {
        $GLOBALS['__bcc_fv']['visible'] = array_fill_keys($ids, true);
    }

    /**
     * @param array<int, float> $scores
     * @return array<int, array{score: float, signals: array<string, array{contribution: float, label: string}>}>
     */
    private static function pool(array $scores): array
    {
        $pool = [];
        foreach ($scores as $id => $score) {
            $pool[$id] = ['score' => $score, 'signals' => ['follows_you' => ['contribution' => $score, 'label' => 'Watches you']]];
        }

        return $pool;
    }

    /**
     * @param array<int, array<string, mixed>> $pool
     * @return list<array{id: int, score: float, signals: array<string, mixed>}>
     */
    private static function rank(array $pool, int $limit): array
    {
        /** @var list<array{id: int, score: float, signals: array<string, mixed>}> $out */
        $out = (new \ReflectionMethod(SuggestionService::class, 'rankVisible'))->invoke(null, $pool, $limit);

        return $out;
    }

    /**
     * @param array<int, true> $exclude
     * @return list<int>
     */
    private function topUp(array $exclude, int $need): array
    {
        $service = (new \ReflectionClass(SuggestionService::class))->newInstanceWithoutConstructor();

        /** @var list<int> $out */
        $out = (new \ReflectionMethod(SuggestionService::class, 'coldStartTopUp'))->invoke($service, self::VIEWER, $exclude, [], $need);

        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{handle: string, avatar_url: string}>
     */
    private static function sampleAvatars(array $ids): array
    {
        /** @var array<int, array{handle: string, avatar_url: string}> $out */
        $out = (new \ReflectionMethod(SuggestionService::class, 'sampleAvatars'))->invoke(null, $ids);

        return $out;
    }
}
