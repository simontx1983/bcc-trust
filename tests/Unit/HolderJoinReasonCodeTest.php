<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Onchain\REST\HolderGroupsEndpoint;
use BCC\Trust\Onchain\ValueObjects\JoinResult;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * POST /me/holder-groups/:id/join answers two different 403s with the same
 * error code, `bcc_permission_denied`: a moderator removal and "you do not
 * hold enough". The frontend may not render `error.message`, so before
 * F-506 (private tracker) it could not tell them apart. Each now carries
 * `error.data.reason_code`, as the delegator join's do
 * (ValidatorGroupsEndpoint::translateFailure).
 *
 * Drives the endpoint's own failure mapping with real JoinResult values.
 * Runs in its own subprocess; setUp() pulls in
 * tests/Stubs/holder-join-reason-code-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HolderJoinReasonCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/holder-join-reason-code-stubs.php';
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function translate(JoinResult $result): array
    {
        $endpoint = (new \ReflectionClass(HolderGroupsEndpoint::class))->newInstanceWithoutConstructor();
        $response = (new \ReflectionMethod(HolderGroupsEndpoint::class, 'translateFailure'))
            ->invoke($endpoint, $result, 42);
        self::assertInstanceOf(\WP_REST_Response::class, $response);
        $body = $response->get_data();
        self::assertIsArray($body);

        return [$response->get_status(), $body];
    }

    public function testAModeratorRemovalSaysOptOutActive(): void
    {
        [$status, $body] = self::translate(JoinResult::optOutActive(1));

        self::assertSame(403, $status);
        self::assertSame('bcc_permission_denied', $body['error']['code'] ?? null);
        self::assertSame(['reason_code' => 'opt_out_active'], $body['error']['data'] ?? null);
    }

    public function testNotHoldingEnoughSaysNotEligible(): void
    {
        [$status, $body] = self::translate(JoinResult::notEligible(2, 0));

        self::assertSame(403, $status);
        self::assertSame('bcc_permission_denied', $body['error']['code'] ?? null);
        self::assertSame(['reason_code' => 'not_eligible'], $body['error']['data'] ?? null);
        // The hint is unchanged: still the message, now beside the code.
        self::assertSame('Hold at least 2 NFTs from this collection to join.', $body['error']['message'] ?? null);
    }
}
