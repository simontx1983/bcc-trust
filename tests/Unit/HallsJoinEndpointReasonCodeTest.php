<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\HallsEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * POST /me/halls/:id/membership must pass a refusal's `data.reason_code`
 * from HallsService through to `error.data` (F-505, private tracker): the
 * frontend may not render the message, so the code is what tells the
 * route's 403s apart. HallsJoinGateTest covers what the service returns;
 * this covers the endpoint forwarding it.
 *
 * Runs in its own subprocess, on the suspension suite's stubs (an account
 * that is not suspended and not throttled) plus a Plugin double whose
 * service answers from a fixture.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallsJoinEndpointReasonCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        require_once __DIR__ . '/../Stubs/halls-join-endpoint-stubs.php';
        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'        => 7,
            'suspended'      => false,
            'user_meta'      => [],
            'bypass_args'    => [],
            'throttled'      => false,
            'throttle_calls' => [],
        ];
    }

    /**
     * @param array<string, mixed> $serviceResult
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function join(array $serviceResult): array
    {
        $GLOBALS['__bcc_halls_join_endpoint'] = ['result' => $serviceResult];
        $endpoint = (new ReflectionClass(HallsEndpoint::class))->newInstanceWithoutConstructor();
        $response = $endpoint->join(new \WP_REST_Request());
        $body     = $response->get_data();
        self::assertIsArray($body);

        return [$response->get_status(), $body];
    }

    public function testAServiceReasonCodeReachesErrorData(): void
    {
        [$status, $body] = self::join([
            'error'   => 'bcc_forbidden',
            'message' => 'This Hall does not accept open membership.',
            'data'    => ['reason_code' => 'hall_not_open'],
        ]);

        self::assertSame(403, $status);
        self::assertSame('bcc_forbidden', $body['error']['code'] ?? null);
        self::assertSame(['reason_code' => 'hall_not_open'], $body['error']['data'] ?? null);
    }

    public function testARefusalWithoutDataCarriesNoDataKey(): void
    {
        [$status, $body] = self::join(['error' => 'bcc_not_found', 'message' => 'Hall not found.']);

        self::assertSame(404, $status);
        self::assertIsArray($body['error'] ?? null);
        self::assertArrayNotHasKey('data', $body['error']);
    }
}
