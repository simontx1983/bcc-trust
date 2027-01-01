<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Factories\FetcherFactory;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\EnrichmentScheduler;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The hourly enrichment must not move a validator's stake rank.
 *
 * A rank is a position in the whole list sorted by stake, so only the index
 * run can know it. The single-validator read the enrichment uses once mapped
 * each validator as if it were first, so every enriched row read rank 1 until
 * the next index run.
 *
 * The path here is the real one on REAL ROWS: the index result written by
 * bulkUpsert, then EnrichmentScheduler::enrichRow() on each row (real fetcher,
 * real writer), then the card's figures. Only the HTTP wire is scripted.
 *
 * Each case runs in its own process: other suites load bcc-core's real
 * SafeHttpClient, which refuses a host that does not resolve.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(EnrichmentScheduler::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EnrichmentKeepsStakeRankIntegrationTest extends TestCase
{
    private const SLUG_PREFIX = 'rankfix-';

    protected function setUp(): void
    {
        if (!class_exists('\BCC\Core\Http\SafeHttpClient', false)) {
            // A pass-through: the SSRF pinning resolves hosts and has its own
            // suite; here the scripted wire is the only thing faked.
            eval('namespace BCC\Core\Http; final class SafeHttpClient { public static function prepareArgs(string $url, array $args = []) { return $args; } }');
        }
        if (!function_exists('wp_remote_post')) {
            // The same wire the Solana claim suite scripts (its suite reuses this
            // one when this file loads first). Both status shapes: the shared
            // accessor stubs read `code`, the claim suite's read `response.code`.
            eval('function wp_remote_post(string $url, array $args = []) { $GLOBALS["__s2_reads"][] = [$url, (string) ($args["body"] ?? "")]; foreach ($GLOBALS["__s2_wire"] as [$needle, $body]) { if (str_contains($url, $needle)) { return ["code" => 200, "response" => ["code" => 200], "body" => $body, "headers" => []]; } } return new \WP_Error("http_request_failed", "unscripted"); }');
        }
        require_once __DIR__ . '/http-response-accessor-stubs.php';
        if (!function_exists('wp_remote_retrieve_header')) {
            eval('function wp_remote_retrieve_header($r, string $h) { return ""; }');
        }
        $GLOBALS['__s2_wire']  = [];
        $GLOBALS['__s2_reads'] = [];
        $this->purge();
    }

    protected function tearDown(): void
    {
        $GLOBALS['__s2_wire'] = [];
        $this->purge();
    }

    /**
     * Each provider's answer for two active validators, the SMALLER one first
     * in the response, so a rank can only come from sorting the whole list.
     *
     * @return iterable<string, array{string, string, string, string}> chain type, response, larger address, smaller address
     */
    public static function providers(): iterable
    {
        $near = static fn (string $id, string $stake): array => [
            'account_id' => $id, 'stake' => $stake, 'num_produced_blocks' => 9, 'num_expected_blocks' => 10,
        ];
        yield 'NEAR' => [
            'near',
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => ['current_validators' => [
                $near('rankfix-small.poolv1.near', '1000000000000000000000000'),
                $near('rankfix-large.poolv1.near', '9000000000000000000000000'),
            ]]]),
            'rankfix-large.poolv1.near',
            'rankfix-small.poolv1.near',
        ];

        // Real 32-byte keys as vote accounts: a stored one is what a single read goes by.
        $vote = static fn (string $node, int $lamports, string $account): array => [
            'nodePubkey' => $node, 'votePubkey' => $account, 'activatedStake' => $lamports, 'commission' => 5,
        ];
        yield 'Solana' => [
            'solana',
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'current'    => [
                    $vote('rankfix-node-small', 1_000_000_000, 'Vote111111111111111111111111111111111111111'),
                    $vote('rankfix-node-large', 9_000_000_000, 'Stake11111111111111111111111111111111111111'),
                ],
                'delinquent' => [],
            ]]),
            'rankfix-node-large',
            'rankfix-node-small',
        ];
    }

    #[DataProvider('providers')]
    public function testEnrichmentKeepsTheRankTheIndexStored(string $type, string $response, string $large, string $small): void
    {
        global $wpdb;
        $chains = \BCC\Core\DB\DB::table('chains');
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => self::SLUG_PREFIX . $type, 'name' => 'Rank Fix ' . $type, 'chain_type' => $type,
            'rpc_url' => 'https://rankfix-' . $type . '.example.test', 'is_active' => 1,
        ]), 'chain fixture: ' . $wpdb->last_error);
        $chainId = (int) $wpdb->insert_id;
        update_option('bcc_onchain_last_success_' . $chainId, time());

        $GLOBALS['__s2_wire'] = [['', $response]];
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::getById($chainId);
        self::assertNotNull($chain);
        $fetcher = FetcherFactory::make_for_chain($chain);

        ValidatorRepository::bulkUpsert($fetcher->fetch_all_validators(), 3600);
        self::assertSame([$large => 1, $small => 2], $this->ranks($chainId), 'the index ranks the whole list');

        foreach ([$large, $small] as $address) {
            $single = $fetcher->fetch_validator($address);
            self::assertSame($address, $single['operator_address'] ?? null);
            self::assertArrayNotHasKey('voting_power_rank', $single, 'one validator alone has no rank to report');
        }

        $table = ValidatorRepository::table();
        $enrich = new \ReflectionMethod(EnrichmentScheduler::class, 'enrichRow');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` WHERE chain_id = %d", $chainId));
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            $wpdb->update($table, ['fetched_at' => '2026-01-01 00:00:00'], ['id' => (int) $row->id]);
            self::assertTrue($enrich->invoke(null, $row), (string) $row->operator_address);
        }

        self::assertSame([$large => 1, $small => 2], $this->ranks($chainId), 'enrichment moved a rank');

        $card = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT v.*, c.slug AS chain_slug FROM `{$table}` v JOIN `{$chains}` c ON c.id = v.chain_id WHERE v.chain_id = %d", $chainId)) as $row) {
            self::assertNotSame('2026-01-01 00:00:00', $row->fetched_at, 'the control: enrichment did write the row');
            $card[(string) $row->operator_address] = ValidatorSignalsComposer::compose($row)['voting_power_rank'];
        }
        self::assertSame(1, $card[$large]);
        self::assertSame(2, $card[$small], 'two active validators on one chain never both show rank 1');
    }

    /**
     * NEAR's list carries no fee, so the index must leave the one enrichment
     * stored, on a row it rewrites and on one it finds unchanged.
     */
    public function testTheIndexKeepsTheFeeEnrichmentStored(): void
    {
        global $wpdb;
        $chains = \BCC\Core\DB\DB::table('chains');
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => self::SLUG_PREFIX . 'fee', 'name' => 'Rank Fix fee', 'chain_type' => 'near',
            'rpc_url' => 'https://rankfix-fee.example.test', 'is_active' => 1,
        ]), 'chain fixture: ' . $wpdb->last_error);
        $chainId = (int) $wpdb->insert_id;
        update_option('bcc_onchain_last_success_' . $chainId, time());
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::getById($chainId);
        self::assertNotNull($chain);

        $list = static fn (string $stake): array => [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => [
            'current_validators' => [['account_id' => 'rankfix-fee.poolv1.near', 'stake' => $stake, 'num_produced_blocks' => 9, 'num_expected_blocks' => 10]],
        ]])]];
        $table   = ValidatorRepository::table();
        $row     = static fn (): object => $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE chain_id = %d", $chainId));
        $fetcher = FetcherFactory::make_for_chain($chain);

        $GLOBALS['__s2_wire'] = $list('1000000000000000000000000');
        ValidatorRepository::bulkUpsert($fetcher->fetch_all_validators(), 3600);
        self::assertNull($row()->commission_rate, 'the list has no fee: none, not 0');
        self::assertNull($row()->commission_read_at, 'never asked');

        // The list is already held for this run, so the only request left is the fee.
        $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => [
            'result' => array_values((array) unpack('C*', '{"numerator":7,"denominator":100}')),
        ]])]];
        self::assertTrue((new \ReflectionMethod(EnrichmentScheduler::class, 'enrichRow'))->invoke(null, $row()));
        self::assertSame('7.00', $row()->commission_rate);
        self::assertNotNull($row()->commission_read_at);

        // A fee that cannot be read at the next enrichment keeps the stored one.
        $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => ['error' => 'MethodNotFound']])]];
        $wpdb->update($table, ['fetched_at' => '2026-01-01 00:00:00', 'commission_read_at' => '2026-01-01 00:00:00'], ['chain_id' => $chainId]);
        self::assertTrue((new \ReflectionMethod(EnrichmentScheduler::class, 'enrichRow'))->invoke(null, $row()));
        self::assertNotSame('2026-01-01 00:00:00', $row()->fetched_at, 'the row was written');
        self::assertSame('7.00', $row()->commission_rate);
        self::assertNotSame('2026-01-01 00:00:00', $row()->commission_read_at, 'the pool answered, so it goes to the back');

        // No answer (the request failed): the row keeps its place.
        $GLOBALS['__s2_wire'] = [];
        $wpdb->update($table, ['fetched_at' => '2026-01-01 00:00:00', 'commission_read_at' => '2026-01-01 00:00:00'], ['chain_id' => $chainId]);
        self::assertTrue((new \ReflectionMethod(EnrichmentScheduler::class, 'enrichRow'))->invoke(null, $row()));
        self::assertNotSame('2026-01-01 00:00:00', $row()->fetched_at, 'the row was written');
        self::assertSame('2026-01-01 00:00:00', $row()->commission_read_at);

        // A changed stake (the row is rewritten), then the same again (unchanged).
        foreach (['updated' => '2000000000000000000000000', 'unchanged' => '2000000000000000000000000'] as $outcome => $stake) {
            $GLOBALS['__s2_wire'] = $list($stake);
            $stats = ValidatorRepository::bulkUpsert($fetcher->fetch_all_validators(), 3600);
            self::assertSame(1, $stats[$outcome], $outcome);
            self::assertSame('7.00', $row()->commission_rate, "the fee survives an {$outcome} row");
        }
        self::assertSame(0.07, ValidatorSignalsComposer::compose((object) ((array) $row() + ['chain_slug' => 'rankfix-fee']))['commission_rate']);
    }

    /** @return iterable<string, array{int, int, string}> blocks made, blocks due, the figure they store */
    public static function earlierEpochs(): iterable
    {
        yield 'missed every block' => [0, 40, '0.00'];
        yield 'made every block'   => [40, 40, '100.00'];
    }

    /** NEAR: once an epoch gives a validator no block to make, the figure of an earlier one goes. */
    #[DataProvider('earlierEpochs')]
    public function testAnEpochWithNoBlockDueEmptiesTheStoredUptime(int $made, int $due, string $stored): void
    {
        global $wpdb;
        $chains = \BCC\Core\DB\DB::table('chains');
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => self::SLUG_PREFIX . 'idle', 'name' => 'Rank Fix idle', 'chain_type' => 'near',
            'rpc_url' => 'https://rankfix-idle.example.test', 'is_active' => 1,
        ]), 'chain fixture: ' . $wpdb->last_error);
        $chainId = (int) $wpdb->insert_id;
        update_option('bcc_onchain_last_success_' . $chainId, time());
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::getById($chainId);
        self::assertNotNull($chain);
        $fetcher = FetcherFactory::make_for_chain($chain);
        $table   = ValidatorRepository::table();
        $row     = static fn (): object => $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE chain_id = %d", $chainId));

        // An epoch: the index reads the whole list, then the hourly read writes the figure.
        $epoch = static function (int $made, int $due) use ($fetcher, $row): void {
            $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => [
                'current_validators' => [['account_id' => 'rankfix-idle.poolv1.near', 'stake' => '1000000000000000000000000', 'num_produced_blocks' => $made, 'num_expected_blocks' => $due]],
            ]])]];
            ValidatorRepository::bulkUpsert($fetcher->fetch_all_validators(), 3600);
            self::assertTrue((new \ReflectionMethod(EnrichmentScheduler::class, 'enrichRow'))->invoke(null, $row()));
        };

        $epoch($made, $due);
        self::assertSame($stored, $row()->uptime_30d);

        $epoch(0, 0);
        self::assertNull($row()->uptime_30d, 'nothing was due, so there is no figure');
        self::assertSame('active', $row()->status);
    }

    /**
     * With one fee read in a run, a pool that answers but cannot be read takes
     * its turn and then goes to the back, so the next run reaches the other one.
     */
    public function testAPoolWithoutTheFeeMethodDoesNotHoldItsPlaceAtTheFront(): void
    {
        global $wpdb;
        $chains = \BCC\Core\DB\DB::table('chains');
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => self::SLUG_PREFIX . 'turn', 'name' => 'Rank Fix turn', 'chain_type' => 'near',
            'rpc_url' => 'https://rankfix-turn.example.test', 'is_active' => 1,
        ]), 'chain fixture: ' . $wpdb->last_error);
        $chainId = (int) $wpdb->insert_id;
        update_option('bcc_onchain_last_success_' . $chainId, time());
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::getById($chainId);
        self::assertNotNull($chain);

        $pool = static fn (string $id): array => ['account_id' => $id, 'stake' => '1000000000000000000000000', 'num_produced_blocks' => 9, 'num_expected_blocks' => 10];
        $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => [
            'current_validators' => [$pool('rankfix-odd.poolv1.near'), $pool('rankfix-plain.poolv1.near')],
        ]])]];
        ValidatorRepository::bulkUpsert(FetcherFactory::make_for_chain($chain)->fetch_all_validators(), 3600);

        $table = ValidatorRepository::table();
        $reads = new \ReflectionProperty(\BCC\Trust\Onchain\Fetchers\NearFetcher::class, 'feeReads');
        $cap   = (new \ReflectionClassConstant(\BCC\Trust\Onchain\Fetchers\NearFetcher::class, 'FEE_READS_PER_RUN'))->getValue();
        // Both due, the pool without the method for longer.
        $makeDue = static function () use ($wpdb, $table, $chainId): void {
            foreach (['rankfix-odd.poolv1.near' => '2026-01-01 00:00:00', 'rankfix-plain.poolv1.near' => '2026-01-02 00:00:00'] as $address => $due) {
                $wpdb->update($table, ['next_enrichment_at' => $due, 'retry_after' => null], ['chain_id' => $chainId, 'operator_address' => $address]);
            }
        };
        $row = static fn (string $address): object => $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE chain_id = %d AND operator_address = %s", $chainId, $address));

        $makeDue();
        $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => ['error' => 'MethodNotFound']])]];
        $reads->setValue(null, $cap - 1);
        EnrichmentScheduler::run();
        self::assertNotNull($row('rankfix-odd.poolv1.near')->commission_read_at, 'it answered');
        self::assertNull($row('rankfix-plain.poolv1.near')->commission_read_at, 'no read was left for it');

        $makeDue();
        $GLOBALS['__s2_wire'] = [['', (string) json_encode(['jsonrpc' => '2.0', 'id' => 'bcc', 'result' => [
            'result' => array_values((array) unpack('C*', '{"numerator":7,"denominator":100}')),
        ]])]];
        $reads->setValue(null, $cap - 1);
        EnrichmentScheduler::run();
        self::assertSame('7.00', $row('rankfix-plain.poolv1.near')->commission_rate, 'the unread pool went first');
        self::assertNull($row('rankfix-odd.poolv1.near')->commission_rate);
    }

    /** @return array<string, int> operator address => stored rank, by rank */
    private function ranks(int $chainId): array
    {
        global $wpdb;
        $table = ValidatorRepository::table();
        $out   = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT operator_address, voting_power_rank FROM `{$table}` WHERE chain_id = %d ORDER BY voting_power_rank, operator_address", $chainId)) as $row) {
            $out[(string) $row->operator_address] = (int) $row->voting_power_rank;
        }

        return $out;
    }

    private function purge(): void
    {
        global $wpdb;
        $chains = \BCC\Core\DB\DB::table('chains');
        $table  = ValidatorRepository::table();
        foreach ((array) $wpdb->get_col("SELECT id FROM `{$chains}` WHERE slug LIKE '" . self::SLUG_PREFIX . "%'") as $id) {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE chain_id = %d", (int) $id));
            delete_option('bcc_onchain_last_success_' . (int) $id);
        }
        $wpdb->query("DELETE FROM `{$chains}` WHERE slug LIKE '" . self::SLUG_PREFIX . "%'");
    }
}
