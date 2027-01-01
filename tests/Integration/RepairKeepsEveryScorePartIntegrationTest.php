<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\Admin\RepairRouteRedirected;
use BCC\Trust\Core\Services\Admin\RepairRouteStubState;
use BCC\Trust\Core\Services\Admin\RepairService;
use BCC\Trust\Core\Services\Admin\TrustDebugService;
use BCC\Trust\Core\Services\CronService;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\TrustScoreService;
use BCC\Trust\Core\Services\VoteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The two repair buttons that work on every score, pressed as WordPress
 * presses them, with the real recalculation queue behind them.
 *
 * A score has six stored parts: positive and negative votes, the wallet
 * bonus, contributions, corrections, and vouches and backs. A button keeps
 * them all, and leaves every page in a state the recalculation can load.
 *
 * Member pages (page_id = ID_BASE + member) are the only kind that can hold
 * all six, and their owner needs no wp_posts row.
 *
 * Separate processes: BCC_REPAIR_ENABLED is a constant, and the queue calls
 * do_action(), which the shared bootstrap does not define.
 */
#[Group('integration')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(RepairService::class)]
#[CoversClass(TrustDebugService::class)]
final class RepairKeepsEveryScorePartIntegrationTest extends TestCase
{
    private const FULL    = MemberSelfPageService::ID_BASE + 9601;
    private const BACKED  = MemberSelfPageService::ID_BASE + 9602;
    private const PLAIN   = MemberSelfPageService::ID_BASE + 9603;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/repair-route-stubs.php';
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }
        if (!function_exists('BCC\\Trust\\Core\\Security\\get_current_user_id')) {
            eval('namespace BCC\\Trust\\Core\\Security; function get_current_user_id(): int { return 0; }');
        }
        define('BCC_REPAIR_ENABLED', true);
        $_POST = ['_wpnonce' => 'n'];
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $wpdb = $GLOBALS['wpdb'];
        foreach (['bcc_trust_votes', 'bcc_trust_page_scores'] as $table) {
            $wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}{$table}`");
        }
        $GLOBALS['__bcc_test_object_cache'] = [];

        $vote = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        foreach ([
            'voteRepo'        => new VoteRepository(),
            'scoreRepo'       => new ScoreRepository(),
            'attestationRepo' => new AttestationRepository(),
        ] as $name => $value) {
            (new \ReflectionProperty(VoteService::class, $name))->setValue($vote, $value);
        }
        (new \ReflectionProperty(Plugin::class, 'voteService'))->setValue(Plugin::instance(), $vote);
    }

    /** @return array<string, array{0: string}> */
    public static function buttons(): array
    {
        return [
            'Recalculate Scores'   => ['admin_post_bcc_trust_recalc_scores'],
            'Complete Page Repair' => ['admin_post_bcc_trust_complete_page_repair'],
        ];
    }

    /** @param array<string, float|int|string> $overrides */
    private function seedScore(int $pageId, array $overrides): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = $overrides + [
            'page_id'              => $pageId,
            'category_id'          => 0,
            'page_owner_id'        => MemberSelfPageService::ownerOfSelfPage($pageId),
            'positive_score'       => 0.0,
            'negative_score'       => 0.0,
            'onchain_bonus'        => 0.0,
            'contribution_bonus'   => 0.0,
            'penalty_adjustment'   => 0.0,
            'attestation_bonus'    => 0.0,
            'recalculate_required' => 0,
            'last_calculated_at'   => '2026-01-01 00:00:00',
        ];
        $row += ['total_score' => self::totalOf((object) $row), 'reputation_tier' => 'neutral'];
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', $row), $wpdb->last_error);
    }

    private function seedVote(int $pageId, int $voterId, int $type, float $weight): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_votes', [
            'voter_user_id' => $voterId,
            'page_id'       => $pageId,
            'vote_type'     => $type,
            'weight'        => $weight,
            'vested_weight' => $weight,
            'status'        => 1,
            'created_at'    => current_time('mysql'),
        ]), $wpdb->last_error);
    }

    /** The canonical total of a row's own six parts. */
    private static function totalOf(object $row): float
    {
        return round(TrustScoreService::compute(
            (float) $row->positive_score,
            (float) $row->negative_score,
            (float) $row->onchain_bonus,
            (float) $row->contribution_bonus,
            (float) $row->penalty_adjustment,
            (float) $row->attestation_bonus
        ), 2);
    }

    private function row(int $pageId): object
    {
        $row = (new ScoreRepository())->getRawRow($pageId);
        self::assertIsObject($row);
        return $row;
    }

    /** @return array<string, mixed> the row without its timestamps */
    private function stored(int $pageId): array
    {
        $row = (array) $this->row($pageId);
        unset($row['last_calculated_at']);
        return $row;
    }

    /** @return array<string, mixed> what the button left for the screen */
    private function press(string $hook): array
    {
        RepairService::registerActions();
        try {
            (RepairRouteStubState::$actions[$hook])();
            self::fail('the handler did not reach its redirect');
        } catch (RepairRouteRedirected $e) {
            self::assertStringContainsString('page=bcc-system-repair', $e->getMessage());
        }
        return RepairRouteStubState::$transients['bcc_trust_repair_results'];
    }

    #[DataProvider('buttons')]
    public function testAScoreThatIsRightStaysExactlyAsItIs(string $hook): void
    {
        // All six parts, the vote parts from real votes.
        $this->seedVote(self::FULL, 11, 1, 6.0);
        $this->seedVote(self::FULL, 12, 1, 4.0);
        $this->seedVote(self::FULL, 13, -1, 3.0);
        $this->seedScore(self::FULL, [
            'onchain_bonus'      => 4.0,
            'contribution_bonus' => 2.5,
            'penalty_adjustment' => -3.0,
            'attestation_bonus'  => 14.0,
        ]);
        Plugin::instance()->voteService()->recalculateScore(self::FULL, true);

        $before = $this->stored(self::FULL);
        foreach (['positive_score', 'negative_score', 'onchain_bonus', 'contribution_bonus', 'penalty_adjustment', 'attestation_bonus'] as $part) {
            self::assertNotSame(0.0, (float) $before[$part], "precondition: {$part} counts");
        }
        self::assertSame('trusted', $before['reputation_tier'], 'precondition: a tier the vouches carry');

        $results = $this->press($hook);
        self::assertSame([1, 0], [$results['pages_queued'], $results['pages_still_waiting']]);
        self::assertSame($before, $this->stored(self::FULL));
    }

    /**
     * A total that leaves a part out can't be loaded, so not recalculated
     * either. The button heals it.
     */
    #[DataProvider('buttons')]
    public function testAScoreThatDoesNotAddUpIsRepaired(string $hook): void
    {
        $this->seedScore(self::BACKED, ['attestation_bonus' => 18.0, 'total_score' => 50.0]);
        try {
            Plugin::instance()->voteService()->recalculateScore(self::BACKED);
            self::fail('precondition: the recalculation cannot load this row');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(0, $this->press($hook)['pages_still_waiting']);
        $row = $this->row(self::BACKED);
        self::assertSame(68.0, (float) $row->total_score);
        self::assertSame('trusted', $row->reputation_tier);
        self::assertSame(18.0, (float) $row->attestation_bonus);
        self::assertSame(0, (int) $row->recalculate_required, 'the queue took the page');
        self::assertSame(0, (int) $row->recalc_failures);
    }

    #[DataProvider('buttons')]
    public function testVotesThatChangedAreCountedAnew(string $hook): void
    {
        $this->seedScore(self::PLAIN, ['penalty_adjustment' => -5.0]);
        $this->seedVote(self::PLAIN, 21, 1, 10.0);

        $this->press($hook);

        $row = $this->row(self::PLAIN);
        self::assertSame(1, (int) $row->vote_count);
        self::assertGreaterThan(0.0, (float) $row->positive_score);
        self::assertSame(-5.0, (float) $row->penalty_adjustment);
        self::assertEqualsWithDelta(self::totalOf($row), (float) $row->total_score, 0.01);
    }

    #[DataProvider('buttons')]
    public function testEveryPageIsRecalculated(string $hook): void
    {
        foreach ([self::FULL, self::BACKED, self::PLAIN] as $pageId) {
            $this->seedScore($pageId, ['attestation_bonus' => 18.0, 'total_score' => 50.0]);
        }

        $results = $this->press($hook);
        self::assertSame([3, 0], [$results['pages_queued'], $results['pages_still_waiting']]);
        foreach ([self::FULL, self::BACKED, self::PLAIN] as $pageId) {
            self::assertSame(68.0, (float) $this->row($pageId)->total_score);
        }
    }

    /**
     * Another run holds the queue's lock. The totals are right already, the
     * pages stay queued, and the next run takes them.
     */
    #[DataProvider('buttons')]
    public function testWhenTheQueueIsBusyThePagesWaitForItsNextRun(string $hook): void
    {
        $this->seedScore(self::BACKED, ['attestation_bonus' => 18.0, 'total_score' => 50.0]);
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            '',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 3306)
        );
        $held = $other->query("SELECT GET_LOCK('" . AdvisoryLock::nameOnServer('bcc_recalc_lock') . "', 0)");
        self::assertInstanceOf(\mysqli_result::class, $held);
        self::assertSame('1', (string) $held->fetch_row()[0]);

        try {
            $results = $this->press($hook);
        } finally {
            $other->query("SELECT RELEASE_LOCK('" . AdvisoryLock::nameOnServer('bcc_recalc_lock') . "')");
            $other->close();
        }
        self::assertSame([1, 1], [$results['pages_queued'], $results['pages_still_waiting']]);
        self::assertSame(68.0, (float) $this->row(self::BACKED)->total_score);
        self::assertSame('trusted', $this->row(self::BACKED)->reputation_tier);

        (new CronService(new VoteRepository(), new ScoreRepository()))->processRecalculations();
        self::assertSame(0, (int) $this->row(self::BACKED)->recalculate_required);
        self::assertSame(68.0, (float) $this->row(self::BACKED)->total_score);
    }

    #[DataProvider('buttons')]
    public function testAQueueThatCannotBeWrittenIsNotReportedAsDone(string $hook): void
    {
        $this->seedScore(self::PLAIN, []);
        $GLOBALS['wpdb']->failQueriesMatching = '/SET recalculate_required = 1 WHERE page_id IN/';

        try {
            $this->press($hook);
            self::fail('the failure must stop the button');
        } catch (\BCC\Trust\Core\Exceptions\RepositoryException) {
            self::assertArrayNotHasKey('bcc_trust_repair_results', RepairRouteStubState::$transients);
        } finally {
            $GLOBALS['wpdb']->clearFaultInjection();
        }
    }

    public function testTheDebugScreenChecksAllSixParts(): void
    {
        $this->seedScore(self::FULL, [
            'positive_score'     => 10.0,
            'negative_score'     => 5.0,
            'onchain_bonus'      => 4.0,
            'contribution_bonus' => 2.0,
            'penalty_adjustment' => -9.0,
            'attestation_bonus'  => 14.0,
            'vote_count'         => 3,
            'unique_voters'      => 2,
            'confidence_score'   => 0.42,
            'endorsement_count'  => 5,
        ]);

        $score = TrustDebugService::getScoreData(self::FULL);

        self::assertTrue($score['formula_check']);
        self::assertSame(64.0, $score['total_score']);
        self::assertSame(64.0, $score['formula_expected']);
        self::assertSame([3, 2, 42, 5], [$score['vote_count'], $score['unique_voters'], $score['confidence_percentage'], $score['endorsement_count']]);
    }

    public function testTheDebugScreenShowsAScoreThatDoesNotAddUp(): void
    {
        $this->seedScore(self::BACKED, ['attestation_bonus' => 18.0, 'total_score' => 50.0]);

        $score = TrustDebugService::getScoreData(self::BACKED);

        self::assertFalse($score['formula_check']);
        self::assertSame(50.0, $score['total_score'], 'what is stored');
        self::assertSame(68.0, $score['formula_expected']);
    }

    public function testTheDebugScreenShowsTheStartingScoreForAPageWithoutARow(): void
    {
        $score = TrustDebugService::getScoreData(self::PLAIN);

        self::assertTrue($score['formula_check']);
        self::assertSame((float) BCC_TRUST_NEUTRAL_SCORE, $score['total_score']);
        self::assertSame('neutral', $score['reputation_tier']);
    }
}
