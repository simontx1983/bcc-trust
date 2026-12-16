<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\MeValidatorPagesEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /me/validator-pages` (the operator dashboard's data) is never
 * stored by any cache.
 *
 * It sent no Cache-Control at all, so caching was left to defaults for a
 * response listing the caller's own verified claims. It now sends
 * `private, no-store`, like the other /me reads.
 *
 * The real handler runs; the fleet service behind it is a stub (it has its own
 * tests), so only the response headers are under test here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MeValidatorPagesEndpoint::class)]
final class MeValidatorPagesCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        $GLOBALS['__bcc_cst'] = ['user_id' => 7, 'rows' => []];
        // The header is the endpoint's own; the rows come from the fleet
        // service, which has its own tests.
        eval('namespace BCC\\Trust\\Core\\Services; final class ValidatorFleetReadService { public static function forViewer(int $viewerId, int $limit = 100): array { return $GLOBALS["__bcc_cst"]["rows"]; } }');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_cst']);
        parent::tearDown();
    }

    private function get(): \WP_REST_Response
    {
        return (new MeValidatorPagesEndpoint())->handle(new \WP_REST_Request());
    }

    public function testTheListIsNeverStored(): void
    {
        $GLOBALS['__bcc_cst']['rows'] = [['page_id' => 31]];

        $res = $this->get();

        self::assertSame(200, $res->get_status());
        self::assertSame(1, $res->get_data()['data']['total'] ?? null, 'control: the row came through');
        self::assertSame('private, no-store', $res->get_headers()['Cache-Control'] ?? null);
    }

    public function testAnEmptyListIsNeverStoredEither(): void
    {
        $res = $this->get();

        self::assertSame(0, $res->get_data()['data']['total'] ?? null);
        self::assertSame('private, no-store', $res->get_headers()['Cache-Control'] ?? null);
    }
}
