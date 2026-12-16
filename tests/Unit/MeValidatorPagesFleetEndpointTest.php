<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\MeValidatorPagesEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /me/validator-pages`: the endpoint's own contract (auth, envelope,
 * failure answer). The rows come from the fleet service, which has its own
 * tests, so it is a stub here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MeValidatorPagesEndpoint::class)]
final class MeValidatorPagesFleetEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        $GLOBALS['__bcc_cst'] = ['user_id' => 7, 'rows' => []];
        $GLOBALS['fleet_ep']  = ['items' => [['page_id' => 31], ['page_id' => 32]], 'fail' => false, 'calls' => []];
        eval('namespace BCC\Trust\Core\Services; final class ValidatorFleetReadService { public static function forViewer(int $viewerId, int $limit = 100): array { $GLOBALS["fleet_ep"]["calls"][] = [$viewerId, $limit]; if ($GLOBALS["fleet_ep"]["fail"]) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure("Fleet", "forViewer", "private detail"); } return $GLOBALS["fleet_ep"]["items"]; } }');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_cst'], $GLOBALS['fleet_ep']);
        parent::tearDown();
    }

    private function get(): \WP_REST_Response
    {
        return (new MeValidatorPagesEndpoint())->handle(new \WP_REST_Request());
    }

    public function testAnonymousGetsA401AndNothingIsRead(): void
    {
        $GLOBALS['__bcc_cst']['user_id'] = 0;

        $res = $this->get();

        self::assertSame(401, $res->get_status());
        self::assertSame([], $GLOBALS['fleet_ep']['calls']);
    }

    public function testTheSignedInMemberGetsTheirOwnRowsAndATotal(): void
    {
        $res = $this->get();

        self::assertSame(200, $res->get_status());
        self::assertSame(2, $res->get_data()['data']['total']);
        self::assertSame([['page_id' => 31], ['page_id' => 32]], $res->get_data()['data']['items']);
        self::assertSame([[7, 100]], $GLOBALS['fleet_ep']['calls'], 'scoped to the caller, bounded at 100; no request parameter reaches the read');
        self::assertSame('private, no-store', $res->get_headers()['Cache-Control'] ?? null);
    }

    /** ⭐ A team read that did not run is a 503, never a list that leaves out the pages the member manages. */
    public function testAnUnreadableTeamReadIsA503WithNoInternalDetail(): void
    {
        $GLOBALS['fleet_ep']['fail'] = true;

        $res = $this->get();

        self::assertSame(503, $res->get_status());
        self::assertSame('bcc_unavailable', $res->get_data()['code'] ?? $res->get_data()['error']['code'] ?? null);
        self::assertStringNotContainsString('private detail', (string) json_encode($res->get_data()));
    }
}
