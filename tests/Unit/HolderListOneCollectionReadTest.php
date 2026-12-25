<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\REST\HolderGroupsEndpoint;
use BCC\Trust\Onchain\Services\GateIdentityResolver;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET /me/holder-groups reads the linked collections of its whole list once,
 * and resolves every gate's identity from those rows.
 *
 * Runs the real endpoint and the REAL GateIdentityResolver (loaded before the
 * harness, whose double steps aside); the collection read is the harness's
 * and records the ids of every call.
 *
 * What must not change with the fewer reads: a gate whose row is missing,
 * unread or contradictory stays UNKNOWN (never offered, and no provider is
 * asked), and `resolve()`, which joining and removal use, still does its own
 * fresh read.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HolderListOneCollectionReadTest extends TestCase
{
    private const USER             = 501;
    private const CHAIN            = 8;
    private const WALLET           = '0x1111111111111111111111111111111111111111';
    private const LINK             = 4242;
    private const FIRST_GROUP      = 9000;
    private const FIRST_COLLECTION = 100;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(class_exists(GateIdentityResolver::class), 'the real resolver, before the harness');
        require_once __DIR__ . '/../Stubs/revocation-fail-safe-stubs.php';
        self::assertStringEndsWith(
            'GateIdentityResolver.php',
            (string) (new \ReflectionClass(GateIdentityResolver::class))->getFileName()
        );
        \BccRevokeWorld::reset();
        \BCC\Core\Log\Logger::reset();
        \BccRevokeWorld::seedChain(self::CHAIN, 'ethereum', 'evm');
        \BccRevokeWorld::$currentUser = self::USER;
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::CHAIN, self::WALLET);
    }

    /** @return iterable<string, array{0: int, 1: int}> communities, collection reads */
    public static function listSizes(): iterable
    {
        yield '1 community'     => [1, 1];
        yield '10 communities'  => [10, 1];
        yield '36 communities'  => [36, 1];
        yield '200 communities' => [200, 1];
        yield '201 communities' => [201, 2]; // one read returns 200 rows at most
    }

    #[DataProvider('listSizes')]
    public function testTheCollectionsAreReadOnceForTheWholeList(int $communities, int $reads): void
    {
        $this->communities($communities);

        $this->listing();

        self::assertCount($reads, \BccRevokeWorld::$collectionReads);
        $ids = array_merge(...\BccRevokeWorld::$collectionReads);
        self::assertSame(range(self::FIRST_COLLECTION, self::FIRST_COLLECTION + $communities - 1), $ids);
    }

    public function testTwoCommunitiesOfOneCollectionAskForItOnce(): void
    {
        $this->communities(2);
        $second = self::FIRST_GROUP + 1;
        \BccRevokeWorld::$gateConfigs[$second] = new GatedGroupConfig($second, self::CHAIN, 'display only', 1, self::FIRST_COLLECTION);
        $this->holds(0);

        $data = $this->listing();

        self::assertSame([[self::FIRST_COLLECTION]], \BccRevokeWorld::$collectionReads);
        self::assertSame([self::FIRST_GROUP, $second], self::groupIds($data['eligible_to_join']));
    }

    public function testAHolderIsOfferedExactlyTheCommunityTheyQualifyFor(): void
    {
        $this->communities(3);
        $this->holds(1);

        self::assertSame([self::FIRST_GROUP + 1], self::groupIds($this->listing()['eligible_to_join']));
        self::assertSame(3, \BccRevokeWorld::providerCalls());
    }

    public function testTheFirstAndTheLastOfMoreThanTwoHundredAreBothResolved(): void
    {
        $this->communities(201);
        // All but these two are joined, so the provider budget reaches both.
        for ($i = 1; $i < 200; $i++) {
            \BccRevokeWorld::$members[self::FIRST_GROUP + $i][] = (object) ['user_id' => self::USER, 'role' => 'member'];
        }
        $this->holds(0);
        $this->holds(200);

        self::assertSame([self::FIRST_GROUP, self::FIRST_GROUP + 200], self::groupIds($this->listing()['eligible_to_join']));
    }

    public function testAFailedReadIsUnknownForEveryCommunityAndAsksNoProvider(): void
    {
        $this->communities(3);
        $this->holds(1);
        \BccRevokeWorld::$members[self::FIRST_GROUP][] = (object) ['user_id' => self::USER, 'role' => 'member'];
        \BccRevokeWorld::$failCollectionRead = true;

        $data = $this->listing();

        self::assertSame([], $data['eligible_to_join'], 'unknown is not offered');
        self::assertSame([], $data['opted_out'], 'and is not shown as anything else');
        self::assertSame([self::FIRST_GROUP], self::groupIds($data['joined']), 'a membership is a fact of its own');
        self::assertSame(0, \BccRevokeWorld::providerCalls());
        self::assertSame(
            [self::FIRST_GROUP + 1 => 'collection_or_chain_row_missing', self::FIRST_GROUP + 2 => 'collection_or_chain_row_missing'],
            self::refusals()
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>|null, 1: string}> what differs in the row (null = no row) */
    public static function brokenRows(): iterable
    {
        yield 'the row is gone'             => [null, 'collection_or_chain_row_missing'];
        yield 'another chain than the gate' => [['chain_id' => '9'], 'chain_mismatch'];
        yield 'no identifier yet'           => [['canonical_identifier' => null], 'canonical_identifier_null'];
    }

    /** @param array<string, mixed>|null $differs */
    #[DataProvider('brokenRows')]
    public function testOneUnresolvedCommunityIsLeftOutAndTheOthersAreStillAnswered(?array $differs, string $detail): void
    {
        $this->communities(3);
        $this->holds(1);
        $this->holds(2);
        $broken = self::FIRST_COLLECTION + 1;
        if ($differs === null) {
            unset(\BccRevokeWorld::$collections[$broken]);
        } else {
            \BccRevokeWorld::$collections[$broken] = (object) ($differs + (array) \BccRevokeWorld::$collections[$broken]);
        }

        self::assertSame([self::FIRST_GROUP + 2], self::groupIds($this->listing()['eligible_to_join']));
        self::assertSame(2, \BccRevokeWorld::providerCalls(), 'the unresolved one is not asked about');
        self::assertSame([self::FIRST_GROUP + 1 => $detail], self::refusals());
    }

    public function testResolveStillReadsItsOwnRowEveryTime(): void
    {
        $this->communities(1);
        $config = \BccRevokeWorld::$gateConfigs[self::FIRST_GROUP];

        self::assertTrue(GateIdentityResolver::resolve($config)->isResolved());
        unset(\BccRevokeWorld::$collections[self::FIRST_COLLECTION]);
        self::assertFalse(GateIdentityResolver::resolve($config)->isResolved(), 'the second call sees the row is gone');
        self::assertSame([[self::FIRST_COLLECTION], [self::FIRST_COLLECTION]], \BccRevokeWorld::$collectionReads);
    }

    // ── World ───────────────────────────────────────────────────────────

    private static function contract(int $i): string
    {
        return '0x' . str_pad(dechex($i + 1), 40, 'a', STR_PAD_LEFT);
    }

    private function communities(int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $gid = self::FIRST_GROUP + $i;
            $cid = self::FIRST_COLLECTION + $i;
            \BccRevokeWorld::$gateConfigs[$gid] = new GatedGroupConfig($gid, self::CHAIN, 'display only', 1, $cid);
            \BccRevokeWorld::$collections[$cid] = (object) [
                'id'                   => (string) $cid,
                'chain_id'             => (string) self::CHAIN,
                'contract_address'     => 'display only',
                'canonical_identifier' => self::contract($i),
                'collection_name'      => 'Collection ' . $i,
                'image_url'            => null,
                'token_standard'       => null,
                'chain_slug'           => 'ethereum',
                'chain_type'           => 'evm',
            ];
            \BccRevokeWorld::$answers[self::WALLET . '|' . self::contract($i)] = ['exact', 0];
            \BccRevokeWorld::$members[$gid] = [(object) ['user_id' => 1, 'role' => 'member_owner']];
        }
    }

    private function holds(int $i): void
    {
        \BccRevokeWorld::$answers[self::WALLET . '|' . self::contract($i)] = ['exact', 1];
    }

    /** @return array{joined: list<array<string, mixed>>, eligible_to_join: list<array<string, mixed>>, opted_out: list<array<string, mixed>>} */
    private function listing(): array
    {
        $endpoint = (new \ReflectionClass(HolderGroupsEndpoint::class))->newInstanceWithoutConstructor();
        $response = $endpoint->getList(new \WP_REST_Request());
        self::assertSame(200, $response->get_status());

        return $response->get_data()['data'];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<int>
     */
    private static function groupIds(array $items): array
    {
        return array_map(static fn (array $i): int => (int) $i['group_id'], $items);
    }

    /** @return array<int, string> group id => why its identity was refused */
    private static function refusals(): array
    {
        $out = [];
        foreach (\BCC\Core\Log\Logger::$lines as $line) {
            $ctx = $line['context'];
            if (isset($ctx['detail'], $ctx['group_id'])) {
                $out[(int) $ctx['group_id']] = (string) $ctx['detail'];
            }
        }

        return $out;
    }
}
