<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Onchain\REST\HolderGroupsEndpoint;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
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
 * (ValidatorGroupsEndpoint::translateFailure). The not-eligible one also
 * carries the requirement as data, `min_balance` and `collection_name`
 * (F-669, private tracker).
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
        $GLOBALS['__bcc_hj_meta'] = [];
        $GLOBALS['__bcc_hj_rows'] = [];
        $GLOBALS['wpdb']          = new \BccHolderJoinFakeWpdb();
    }

    /** Group 42 gates on collection 9, whose stored name is `$name`. */
    private static function gateOnCollection(?string $name): void
    {
        $GLOBALS['__bcc_hj_meta'] = [
            GatedGroupRepository::META_KIND       => GatedGroupRepository::KIND_HOLDERS,
            GatedGroupRepository::META_CHAIN_ID   => '1',
            GatedGroupRepository::META_CONTRACT   => '0xexample',
            GatedGroupRepository::META_MIN_BAL    => '2',
            GatedGroupRepository::META_COLLECTION => '9',
        ];
        $GLOBALS['__bcc_hj_rows'] = [(object) ['id' => '9', 'collection_name' => $name]];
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
        self::assertSame(
            ['reason_code' => 'not_eligible', 'min_balance' => 2, 'collection_name' => null],
            $body['error']['data'] ?? null
        );
        // The hint is unchanged: still the message, now beside the code.
        self::assertSame('Hold at least 2 NFTs from this collection to join.', $body['error']['message'] ?? null);
    }

    public function testANamedCollectionIsSentAsDataAndNamedInTheMessage(): void
    {
        self::gateOnCollection('Example Apes');

        [, $body] = self::translate(JoinResult::notEligible(2, 1));

        self::assertSame(
            ['reason_code' => 'not_eligible', 'min_balance' => 2, 'collection_name' => 'Example Apes'],
            $body['error']['data'] ?? null
        );
        self::assertSame('Hold at least 2 Example Apes NFTs to join this community.', $body['error']['message'] ?? null);
    }

    /** @return array<string, array{?string}> */
    public static function unnamedCollections(): array
    {
        return ['no stored name' => [null], 'a blank name' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unnamedCollections')]
    public function testAnUnnamedCollectionIsNull(?string $stored): void
    {
        self::gateOnCollection($stored);

        [, $body] = self::translate(JoinResult::notEligible(1, 0));

        self::assertSame(
            ['reason_code' => 'not_eligible', 'min_balance' => 1, 'collection_name' => null],
            $body['error']['data'] ?? null
        );
        self::assertSame('Hold an NFT from this collection to join.', $body['error']['message'] ?? null);
    }

    public function testTheMinimumIsNeverBelowOne(): void
    {
        [, $body] = self::translate(JoinResult::notEligible(0, 0));

        self::assertSame(1, $body['error']['data']['min_balance'] ?? null);
    }
}
