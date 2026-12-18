<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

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
        $GLOBALS['__bcc_sp']        = ['followers' => [], 'co_validator' => []];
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

    // ── the reason shown (W-M2) ─────────────────────────────────────────
    //
    // A shared validator ranks a member but is never the reason shown:
    // "Backs the same validator" told the viewer that this member delegates
    // to one of the viewer's own validators (a member↔holding join).

    public function testASharedValidatorIsNeverTheReasonEvenWhenItWeighsMost(): void
    {
        $reason = self::topReason([
            'co_validator' => ['contribution' => 7.5, 'label' => ''],
            'co_hall'      => ['contribution' => 2.0, 'label' => 'In the Cosmos Hall with you'],
        ]);

        self::assertSame(['code' => 'co_hall', 'label' => 'In the Cosmos Hall with you'], $reason);
    }

    // ── … and only adds weight (getSuggestions, end to end) ─────────────
    //
    // Scored rows always come before the cold-start top-up, so a scored row
    // must always have a reason to show: a member who shares nothing but a
    // validator with the viewer is not scored for it.

    public function testAMemberWhoSharesOnlyAValidatorIsNotSuggestedForIt(): void
    {
        $GLOBALS['__bcc_sp']['followers']    = [601];
        $GLOBALS['__bcc_sp']['co_validator'] = [602 => ['shared_count' => 3]];
        self::visible([601, 602]);

        $rows = $this->suggestions();

        self::assertSame([601], array_column($rows, 'id'), 'only the member with a reason that is shown');
        self::assertSame(['code' => 'follows_you', 'label' => 'Watches you'], $rows[0]['suggestion_reason']);
    }

    public function testASharedValidatorStillRanksAMemberSuggestedForAShownReason(): void
    {
        // Equal shown signals, so only the validator's weight puts the
        // higher id first.
        $GLOBALS['__bcc_sp']['followers']    = [611, 612];
        $GLOBALS['__bcc_sp']['co_validator'] = [612 => ['shared_count' => 1]];
        self::visible([611, 612]);

        $rows = $this->suggestions();

        self::assertSame([612, 611], array_column($rows, 'id'));
        foreach ($rows as $row) {
            self::assertSame(['code' => 'follows_you', 'label' => 'Watches you'], $row['suggestion_reason'], "member {$row['id']}");
        }
    }

    public function testAMemberWhoSharesOnlyAValidatorComesOnlyFromTheColdStartTopUpLikeAnyone(): void
    {
        // Its validator weight (2 × 2.5) would outrank the follower (3.0)
        // if it were scored: then it would come first, with no reason.
        $GLOBALS['__bcc_sp']['followers']    = [621];
        $GLOBALS['__bcc_sp']['co_validator'] = [622 => ['shared_count' => 2]];
        UserSyncRepository::$recent          = [623, 622, 624];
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

    public function testTheOtherReasonsAreChosenAsBefore(): void
    {
        // Highest contribution wins; an equal one goes by the fixed priority.
        self::assertSame('follows_you', self::topReason([
            'co_hall'     => ['contribution' => 2.0, 'label' => 'h'],
            'follows_you' => ['contribution' => 3.0, 'label' => 'Watches you'],
        ])['code'] ?? null);
        self::assertSame('co_hall', self::topReason([
            'co_nft_community' => ['contribution' => 2.0, 'label' => 'n'],
            'co_hall'          => ['contribution' => 2.0, 'label' => 'h'],
            'co_validator'     => ['contribution' => 2.0, 'label' => ''],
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
