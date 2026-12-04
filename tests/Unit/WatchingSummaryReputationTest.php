<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Repositories\PeepSoReactionRepository;
use BCC\Trust\Core\REST\WatchingEndpoint;
use BCC\Trust\Core\Services\WatchingSummaryService;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WatchingSummaryReputationTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testEveryCurrentTierKeepsItsCanonicalLabelAndUnknownHistoryIsNotTranslated(): void
    {
        $project = new ReflectionMethod(WatchingSummaryService::class, 'projectReputationDistribution');
        $result = $project->invoke(null, [
            'elite' => 2, 'trusted' => 3, 'neutral' => 4, 'caution' => 1, 'risky' => 1,
            'legendary' => 2, 'rare' => 1, 'unknown' => 3, '' => 1, 'future' => 2,
        ]);

        self::assertSame(20, $result['total']);
        self::assertSame(['elite', 'trusted', 'neutral', 'caution', 'risky', null], array_column($result['buckets'], 'tier'));
        foreach (array_slice($result['buckets'], 0, 5) as $bucket) {
            self::assertSame(ReputationTierMap::toReputationTierLabel($bucket['tier']), $bucket['label']);
        }
        self::assertSame(['tier' => null, 'label' => 'Tier not recorded', 'count' => 9, 'percent' => 45], $result['buckets'][5]);
        self::assertSame(10, $result['buckets'][0]['percent']);
        self::assertSame(1, $result['buckets'][4]['count']);
    }

    public function testEmptyDistributionKeepsAllSixZeroBuckets(): void
    {
        $result = (new ReflectionMethod(WatchingSummaryService::class, 'projectReputationDistribution'))->invoke(null, []);
        self::assertSame(0, $result['total']);
        self::assertCount(6, $result['buckets']);
        self::assertSame([0, 0, 0, 0, 0, 0], array_column($result['buckets'], 'count'));
        self::assertSame([0, 0, 0, 0, 0, 0], array_column($result['buckets'], 'percent'));
    }

    public function testSmallPositiveBucketIsPreservedWhenItsPercentageRoundsToZero(): void
    {
        $result = (new ReflectionMethod(WatchingSummaryService::class, 'projectReputationDistribution'))->invoke(null, ['trusted' => 999, 'risky' => 1]);
        self::assertSame(1, $result['buckets'][4]['count']);
        self::assertSame(0, $result['buckets'][4]['percent']);
    }

    public function testRepositoryAggregatesBothViewerScopedSourcesAndCombinesUnknownKeys(): void
    {
        require_once dirname(__DIR__) . '/Stubs/watching-summary-stubs.php';
        $db = new WatchingSummaryWpdb();
        $db->rows = [
            (object) ['tier_at_watch' => 'trusted', 'n' => '4'],
            (object) ['tier_at_watch' => 'unknown', 'n' => '2'],
            (object) ['tier_at_watch' => 'unknown', 'n' => '1'],
        ];
        $GLOBALS['wpdb'] = $db;

        self::assertSame(['trusted' => 4, 'unknown' => 3], (new WatchingRepository())->countSummaryByTierForUser(7));
        self::assertCount(1, $db->queries);
        self::assertStringContainsString('UNION ALL', $db->queries[0]);
        self::assertStringContainsString('uf.uf_active_user_id = 7', $db->queries[0]);
        self::assertStringContainsString('uf_follow = 1', $db->queries[0]);
        self::assertStringContainsString('wp_test_bcc_page_follows', $db->queries[0]);
        self::assertStringContainsString('pf.user_id = 7', $db->queries[0]);
    }

    public function testAnUnreadableAggregateNeverReusesStaleRowsOrReportsEmpty(): void
    {
        require_once dirname(__DIR__) . '/Stubs/watching-summary-stubs.php';
        $db = new WatchingSummaryWpdb();
        $db->fail = true;
        $db->last_result = [(object) ['tier_at_watch' => 'elite', 'n' => '99']];
        $GLOBALS['wpdb'] = $db;

        $this->expectException(RepositoryReadFailure::class);
        (new WatchingRepository())->countSummaryByTierForUser(7);
    }

    public function testTheSummaryRouteAnswersUnavailableWhenTheAggregateCannotBeRead(): void
    {
        require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/watching-summary-stubs.php';
        $GLOBALS['__bcc_cst'] = ['user_id' => 7];
        $db = new WatchingSummaryWpdb();
        $db->fail = true;
        $GLOBALS['wpdb'] = $db;

        $response = (new WatchingEndpoint())->summary(new \WP_REST_Request([]));
        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertArrayNotHasKey('reputation_distribution', $response->get_data());
    }

    public function testComposeAddsTheNewDistributionWithoutChangingTheLegacyFields(): void
    {
        require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/watching-summary-stubs.php';
        $db = new WatchingSummaryWpdb();
        $db->rows = [
            (object) ['tier_at_watch' => 'trusted', 'n' => '1'],
            (object) ['tier_at_watch' => 'rare', 'n' => '2'],
            (object) ['tier_at_watch' => 'unknown', 'n' => '1'],
        ];
        $db->legacyRows = [
            (object) ['tier_at_watch' => 'trusted', 'n' => '1'],
            (object) ['tier_at_watch' => 'rare', 'n' => '2'],
        ];
        $GLOBALS['wpdb'] = $db;
        $service = new WatchingSummaryService(new WatchingRepository(), new VoteRepository(), new PeepSoReactionRepository());

        $result = $service->compose(7);
        self::assertSame(3, $result['total']);
        self::assertSame(['count' => 2, 'percent' => 67], $result['tier_distribution']['rare']);
        self::assertSame(4, $result['reputation_distribution']['total']);
        self::assertSame(1, $result['reputation_distribution']['buckets'][1]['count']);
        self::assertSame(3, $result['reputation_distribution']['buckets'][5]['count']);
        self::assertSame(['reviews' => 0, 'solids_received' => 0, 'disputes_signed' => 0], $result['monthly_activity']);
    }
}
