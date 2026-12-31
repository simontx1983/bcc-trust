<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Controllers\NftSelectionController;
use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Services\HoldingsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "Refresh holdings" on a Cosmos network asks the network.
 *
 * THE RULES
 *   - a refresh reads no page kept from an earlier read; opening the window does;
 *   - a page read in a refresh replaces the kept one, a failed read leaves it;
 *   - one refresh asks for lists for 20 seconds at most, all wallets together.
 *     What is not read by then is a failed read, and a node that was given no
 *     fair time is not blamed for it.
 *
 * Service, driver, retries and breaker are real; only the wire is scripted.
 */
#[CoversClass(CosmosFetcher::class)]
#[CoversClass(HoldingsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosRefreshAsksTheChainTest extends TestCase
{
    private const CHAIN = 8;
    private const REST  = 'https://cosmos-api.polkachu.com';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enumeration-real-transport-stubs.php';
        require_once __DIR__ . '/../Stubs/wire-clock-stubs.php';
        require_once __DIR__ . '/../Stubs/holdings-completeness-stubs.php';

        \BccWire::reset();
        \BccBreakerStore::reset();
        \BccHoldingsWorld::reset();
        ChainRepository::reset();
        ChainRepository::seed(self::CHAIN, 'cosmos', 'cosmos');
        \BccHoldingsWorld::$fetcherFor = static fn(object $chain): object => new CosmosFetcher($chain);

        // Whatever is not a list is a question about one token.
        \BccWire::$always = ['code' => 200, 'body' => '{"data":{"token_uri":"ipfs://x","extension":{"name":"A name"}}}'];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function wallet(int $linkId): string
    {
        $address = 'cosmos1wallet' . $linkId;
        \BccHoldingsWorld::$wallets[] = (object) [
            'id'             => (string) $linkId,
            'chain_id'       => (string) self::CHAIN,
            'wallet_address' => $address,
            'is_primary'     => '0',
            'created_at'     => '2026-01-01 00:00:00',
        ];

        return $address;
    }

    /** @return list<string> the contracts */
    private function collections(int $count): array
    {
        $contracts = [];
        for ($i = 1; $i <= $count; $i++) {
            $contracts[] = sprintf('cosmos1contract%02d', $i);
        }
        \BccHoldingsWorld::$verified = array_map(static fn(string $c): object => (object) [
            'contract_address' => $c,
            'collection_name'  => 'Collection',
            'image_url'        => null,
        ], $contracts);

        return $contracts;
    }

    private function url(string $contract, string $wallet, ?string $after = null): string
    {
        $query = ['tokens' => ['owner' => $wallet, 'limit' => 30]];
        if ($after !== null) {
            $query['tokens']['start_after'] = $after;
        }

        return self::REST . '/cosmwasm/wasm/v1/contract/' . $contract . '/smart/'
            . strtr(base64_encode((string) json_encode($query)), '+/', '-_');
    }

    /** @param list<string>|null $tokenIds null = the node does not answer */
    private function page(string $contract, string $wallet, ?array $tokenIds, ?string $after = null): void
    {
        array_unshift(\BccWire::$routes, [
            $this->url($contract, $wallet, $after),
            $tokenIds === null
                ? new \WP_Error('http_request_failed', 'timed out')
                : ['code' => 200, 'body' => (string) json_encode(['data' => ['tokens' => $tokenIds]])],
        ]);
    }

    private function kept(string $contract, string $wallet, string $after = ''): mixed
    {
        return \BccBreakerStore::$cache['bcc_onchain:cw721_tokens_' . self::CHAIN . '_' . $contract . '_' . $wallet . '_' . $after] ?? null;
    }

    /** @return list<string>|null */
    private function stored(int $linkId): ?array
    {
        $list = \BccBreakerStore::$transients['bcc_holdings_w_' . $linkId] ?? null;

        return is_array($list) ? array_column($list['items'], 'token_id') : null;
    }

    private function forgetStoredList(int $linkId): void
    {
        unset(\BccBreakerStore::$transients['bcc_holdings_w_' . $linkId]);
    }

    private function refresh(): \WP_REST_Response
    {
        return NftSelectionController::rest_refresh(new \WP_REST_Request());
    }

    private function open(): \WP_REST_Response
    {
        return NftSelectionController::rest_picker(new \WP_REST_Request());
    }

    /** @return list<string> */
    private function shown(\WP_REST_Response $r): array
    {
        self::assertSame(200, $r->get_status());

        return array_column(((array) $r->get_data())['data']['items'], 'token_id');
    }

    private function asked(string $url): int
    {
        return count(array_keys(\BccWire::$urls, $url, true));
    }

    private function breakerCharges(): int
    {
        return (int) \BccBreakerStore::counter(self::CHAIN);
    }

    // ── a new read ──────────────────────────────────────────────────────

    public function testAnNftThatCameLaterShowsAfterARefreshAndNotBefore(): void
    {
        $wallet     = $this->wallet(1);
        [$contract] = $this->collections(1);
        $this->page($contract, $wallet, ['1']);
        self::assertSame(['1'], $this->shown($this->open()));

        $this->page($contract, $wallet, ['1', '2']);
        $this->forgetStoredList(1);
        self::assertSame(['1'], $this->shown($this->open()), 'opening reads the kept page');
        self::assertSame(1, $this->asked($this->url($contract, $wallet)));

        self::assertSame(['1', '2'], $this->shown($this->refresh()));
        self::assertSame(['1', '2'], $this->stored(1));
        self::assertSame(['1', '2'], $this->kept($contract, $wallet), 'and the kept page is the new one');
        self::assertFalse(\BccBreakerStore::$transients['bcc_holdings_w_1']['served_from_cache']);
    }

    /** More than one page: each is asked for once, though all of them are kept. */
    public function testEveryPageIsAskedForOnce(): void
    {
        $wallet     = $this->wallet(1);
        [$contract] = $this->collections(1);
        $first      = array_map('strval', range(1, 30));
        $this->page($contract, $wallet, $first);
        $this->page($contract, $wallet, ['31'], '30');
        self::assertCount(31, $this->shown($this->open()));
        $this->page($contract, $wallet, ['31', '32'], '30');
        \BccWire::$urls = [];

        self::assertCount(32, $this->shown($this->refresh()));
        self::assertSame(1, $this->asked($this->url($contract, $wallet)));
        self::assertSame(1, $this->asked($this->url($contract, $wallet, '30')));
        self::assertSame(['31', '32'], $this->kept($contract, $wallet, '30'));
    }

    // ── a read that failed ──────────────────────────────────────────────

    public function testOneCollectionThatFailsFailsTheRefreshAndCostsNothing(): void
    {
        $wallet  = $this->wallet(1);
        [$a, $b] = $this->collections(2);
        $this->page($a, $wallet, ['1']);
        $this->page($b, $wallet, ['5']);
        $this->open();
        $this->page($a, $wallet, ['1', '2']);
        $this->page($b, $wallet, null);

        self::assertSame(503, $this->refresh()->get_status());
        self::assertSame(['1', '5'], $this->stored(1));
        self::assertSame(['5'], $this->kept($b, $wallet));
    }

    public function testALaterPageThatFailsLeavesTheKeptOne(): void
    {
        $wallet     = $this->wallet(1);
        [$contract] = $this->collections(1);
        $this->page($contract, $wallet, array_map('strval', range(1, 30)));
        $this->page($contract, $wallet, ['31'], '30');
        $this->open();
        $this->page($contract, $wallet, null, '30');

        self::assertSame(503, $this->refresh()->get_status());
        self::assertCount(31, (array) $this->stored(1));
        self::assertSame(['31'], $this->kept($contract, $wallet, '30'));
    }

    // ── the end time ────────────────────────────────────────────────────

    public function testANodeThatHangsEndsTheRefreshAfterTwentySeconds(): void
    {
        $this->collections(30);
        foreach ([1, 2, 3] as $linkId) {
            $this->wallet($linkId);
        }
        \BccWire::$answerSeconds = 60;

        self::assertSame(503, $this->refresh()->get_status());
        self::assertSame(18, \BccWire::$elapsed, 'three waves of six seconds, for one wallet');
        self::assertCount(30, \BccWire::$urls, 'the other wallets are not asked');
        self::assertSame(1, $this->breakerCharges(), 'one charge, as for any batch nobody answered');
    }

    /** What was read before the end is refreshed; the rest waits for the next try. */
    public function testASlowNodeIsNotBlamedForOurLimit(): void
    {
        $contracts = $this->collections(30);
        foreach ([1, 2] as $linkId) {
            $wallet = $this->wallet($linkId);
            foreach ($contracts as $contract) {
                $this->page($contract, $wallet, []);
            }
            $this->page($contracts[0], $wallet, ['7']);
        }
        \BccWire::$answerSeconds = 4;

        self::assertSame(503, $this->refresh()->get_status());
        self::assertSame(['7'], $this->stored(1));
        self::assertNull($this->stored(2));
        self::assertLessThanOrEqual(20, \BccWire::$elapsed);
        self::assertSame(0, $this->breakerCharges());
    }

    /** @return array<string, array{int, int}> */
    public static function waves(): array
    {
        return [
            'one wave gets the usual time'   => [12, 10],
            'two waves too'                  => [24, 10],
            'three waves share what is left' => [25, 6],
        ];
    }

    #[DataProvider('waves')]
    public function testTheWavesShareTheTime(int $collections, int $timeout): void
    {
        $this->wallet(1);
        $this->collections($collections);
        $this->refresh();

        self::assertSame($timeout, \BccWire::$timeouts[0]);
    }

    public function testNoFurtherPageIsAskedForAfterTheEnd(): void
    {
        $wallet     = $this->wallet(1);
        [$contract] = $this->collections(1);
        $this->page($contract, $wallet, array_map('strval', range(1, 30)));
        $this->page($contract, $wallet, array_map('strval', range(31, 60)), '30');
        $this->page($contract, $wallet, array_map('strval', range(61, 90)), '60');
        $this->page($contract, $wallet, ['91'], '90');
        \BccWire::$answerSeconds = 6;

        self::assertSame(503, $this->refresh()->get_status());
        self::assertSame(1, $this->asked($this->url($contract, $wallet, '60')));
        self::assertSame(0, $this->asked($this->url($contract, $wallet, '90')));
        self::assertSame(18, \BccWire::$elapsed);
        self::assertSame(0, $this->breakerCharges());
    }

    /** Opening the window has no such end, as before. */
    public function testOpeningIsNotCutShort(): void
    {
        $wallet    = $this->wallet(1);
        $contracts = $this->collections(30);
        foreach ($contracts as $contract) {
            $this->page($contract, $wallet, []);
        }
        \BccWire::$answerSeconds = 9;

        self::assertSame([], $this->shown($this->open()));
        self::assertSame(27, \BccWire::$elapsed);
        self::assertSame([10], \BccWire::$timeouts);
    }
}
