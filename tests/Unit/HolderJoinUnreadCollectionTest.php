<?php

declare(strict_types=1);

namespace BCC\Core\DB {
    if (!class_exists(DB::class, false)) {
        final class DB
        {
            public static function table(string $name): string
            {
                return 'wp_bcc_' . $name;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Onchain\Repositories\CollectionRepository;
    use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
    use BCC\Trust\Onchain\REST\HolderGroupsEndpoint;
    use BCC\Trust\Onchain\Services\GateIdentityResolver;
    use BCC\Trust\Onchain\Services\NftGroupGateService;
    use BCC\Trust\Onchain\Services\NftGroupRevokeService;
    use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
    use BCC\Trust\Onchain\ValueObjects\GateIdentity;
    use BCC\Trust\Onchain\ValueObjects\JoinResult;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * wpdb as the collection read meets it. query() answers the way
     * WordPress does: false for a read that did not run, and in the early
     * return without an error text, with the previous query's rows still in
     * last_result.
     */
    final class UnreadCollectionWpdb
    {
        public string $last_error = '';
        /** @var list<object> */
        public array $last_result = [];
        /** @var list<object> */
        public array $stored = [];
        /** '', 'error' or 'early_return' */
        public string $fault = '';
        /** @var list<string> */
        public array $queries = [];

        /** @param mixed ...$args */
        public function prepare(string $sql, ...$args): string
        {
            return vsprintf($sql, $args);
        }

        /** @return int|false */
        public function query(string $sql)
        {
            $this->queries[] = $sql;
            if ($this->fault === 'early_return') {
                return false;
            }
            $this->last_result = [];
            if ($this->fault === 'error') {
                $this->last_error = 'injected fault';

                return false;
            }
            $this->last_error  = '';
            $this->last_result = $this->stored;

            return count($this->stored);
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            $this->query($sql);

            return $this->last_result;
        }
    }

    /**
     * Joining an NFT holder community reads its collection first. A failed
     * read used to look like a missing collection, so the member heard "not
     * fully set up yet" although trying again helps (F-506's neighbour, the
     * failed reads before it, already say so). Nobody gets in either way.
     *
     * Real NftGroupGateService, GateIdentityResolver, CollectionRepository
     * and HolderGroupsEndpoint mapping; only wpdb and the world around them
     * are scripted.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class HolderJoinUnreadCollectionTest extends TestCase
    {
        private const USER       = 501;
        private const GROUP      = 7001;
        private const CHAIN      = 1;
        private const COLLECTION = 55;
        private const WALLET     = '0x1111111111111111111111111111111111111111';
        private const CONTRACT   = '0x2222222222222222222222222222222222222222';

        private UnreadCollectionWpdb $db;

        protected function setUp(): void
        {
            parent::setUp();
            // The real ones, before the stubs offer their stand-ins.
            self::assertTrue(class_exists(CollectionRepository::class));
            self::assertTrue(class_exists(GateIdentityResolver::class));
            self::assertTrue(class_exists(\BCC\Trust\Core\Support\ApiResponse::class));
            $this->db        = new UnreadCollectionWpdb();
            $GLOBALS['wpdb'] = $this->db;
            require_once __DIR__ . '/../Stubs/revocation-fail-safe-stubs.php';
            \BccRevokeWorld::reset();

            \BccRevokeWorld::seedChain(self::CHAIN, 'ethereum', 'evm');
            \BccRevokeWorld::linkWallet(self::USER, 4242, self::CHAIN, self::WALLET);
            \BccRevokeWorld::$answers[self::WALLET . '|' . self::CONTRACT] = ['exact', 1];
            \BccRevokeWorld::$gateConfigs[self::GROUP] = self::config();
            $this->db->stored = [self::row(self::CONTRACT)];
        }

        private static function config(): GatedGroupConfig
        {
            return new GatedGroupConfig(self::GROUP, self::CHAIN, self::CONTRACT, 1, self::COLLECTION);
        }

        private static function row(?string $canonical): object
        {
            return (object) [
                'id'                   => (string) self::COLLECTION,
                'chain_id'             => (string) self::CHAIN,
                'canonical_identifier' => $canonical,
                'chain_slug'           => 'ethereum',
                'chain_type'           => 'evm',
            ];
        }

        /** @return array{0: int, 1: array<string, mixed>} */
        private static function wire(JoinResult $result): array
        {
            $endpoint = (new \ReflectionClass(HolderGroupsEndpoint::class))->newInstanceWithoutConstructor();
            $response = (new \ReflectionMethod(HolderGroupsEndpoint::class, 'translateFailure'))
                ->invoke($endpoint, $result, self::GROUP);
            self::assertInstanceOf(\WP_REST_Response::class, $response);
            $body = $response->get_data();
            self::assertIsArray($body);

            return [$response->get_status(), $body['error']];
        }

        private static function join(): JoinResult
        {
            return (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);
        }

        private function assertNobodyGotIn(): void
        {
            self::assertSame([], \BccRevokeWorld::$joins);
            self::assertSame(0, \BccRevokeWorld::providerCalls(), 'no provider was asked');
        }

        /** The control: with its collection read, the same member gets in. */
        public function testAHolderOfACompleteCollectionGetsIn(): void
        {
            $result = self::join();

            self::assertSame(JoinResult::CODE_OK, $result->code);
            self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$joins);
        }

        /** @return array<string, array{string}> */
        public static function failedReads(): array
        {
            return ['the database reports an error' => ['error'], 'the query never ran' => ['early_return']];
        }

        #[DataProvider('failedReads')]
        public function testAFailedReadLetsNobodyInAndSaysTryAgain(string $fault): void
        {
            // What an early return leaves behind: the right row, from before.
            $this->db->last_result = [self::row(self::CONTRACT)];
            $this->db->fault       = $fault;

            $result = self::join();

            self::assertFalse($result->success);
            $this->assertNobodyGotIn();
            [$status, $error] = self::wire($result);
            self::assertSame(503, $status);
            self::assertSame('bcc_upstream_unavailable', $error['code']);
            self::assertSame(
                'We could not verify your NFT ownership right now. Please try again in a moment.',
                $error['message']
            );
        }

        /** @return array<string, array{list<?string>}> canonical identifiers of the rows that match */
        public static function brokenSetUps(): array
        {
            return [
                'the collection is missing'         => [[]],
                'it has no identifier'              => [[null]],
                'its identifier is not an address'  => [['some-name']],
            ];
        }

        /** @param list<?string> $canonicals */
        #[DataProvider('brokenSetUps')]
        public function testABrokenSetUpLetsNobodyInAndPromisesNothing(array $canonicals): void
        {
            $this->db->stored = array_map(self::row(...), $canonicals);

            $result = self::join();

            self::assertFalse($result->success);
            $this->assertNobodyGotIn();
            [$status, $error] = self::wire($result);
            self::assertSame(503, $status);
            self::assertSame('bcc_gate_not_configured', $error['code']);
            self::assertSame(['reason' => 'collection_identity_unresolved'], $error['data']);
            self::assertSame(
                'This community is not fully set up yet, so we could not check your access.',
                $error['message']
            );
        }

        /** Every other caller only asks isResolved(), so it must stay false. */
        #[DataProvider('failedReads')]
        public function testAnUnreadGateIsNeverResolved(string $fault): void
        {
            $this->db->fault = $fault;
            $identity        = GateIdentityResolver::resolve(self::config());

            self::assertTrue($identity->isUnreadable());
            self::assertFalse($identity->isResolved());
            self::assertFalse(GateIdentity::unresolved()->isUnreadable());
            $this->expectException(\LogicException::class);
            $identity->canonical();
        }

        /** findManyByIds() keeps its answer: a failed read is an empty map. */
        public function testTheListReadKeepsItsAnswer(): void
        {
            self::assertSame([self::COLLECTION], array_keys(CollectionRepository::findManyByIds([self::COLLECTION])));
            $this->db->fault = 'error';
            self::assertSame([], CollectionRepository::findManyByIds([self::COLLECTION]));
        }

        /** A sweep that cannot read the collection removes nobody. */
        #[DataProvider('failedReads')]
        public function testTheSweepRemovesNobodyOnAFailedRead(string $fault): void
        {
            \BccRevokeWorld::$members[self::GROUP] = [(object) ['user_id' => self::USER, 'role' => 'member']];
            \BccRevokeWorld::$answers[self::WALLET . '|' . self::CONTRACT] = ['exact', 0];
            $this->db->fault = $fault;

            (new NftGroupRevokeService())->sweep();

            self::assertNotSame([], $this->db->queries, 'the sweep reached the gate');
            self::assertSame([], \BccRevokeWorld::$leaves);
            self::assertSame(0, \BccRevokeWorld::providerCalls());
        }
    }
}
