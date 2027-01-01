<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Pins the PARALLELIZED CW-721 gallery contract on
 * CosmosFetcher::list_holdings (feat/cosmos-gallery-parallel).
 *
 * The refactor replaced the ~30× sequential first-page `tokens{owner}`
 * walk with ONE concurrent same-host batch (Phase A) followed by the
 * cheap sequential metadata/pagination pass (Phase B). This test locks:
 *
 *   - list_holdings assembles the SAME §H1 item shape it always did,
 *     given stubbed batch first-page + per-token metadata results;
 *   - a first page under the page size is treated as the complete set
 *     (no wasteful walk); the item order matches listVerifiedByChain order;
 *   - Phase A writes each first page back to the shared cw721_tokens
 *     cache so the single-path count_holdings reads the SAME rows
 *     (no second network call, and no divergence between gallery + gate);
 *   - a per-URL batch failure (404 / WP_Error) omits ONLY that
 *     collection — the null-vs-empty fail-open distinction survives.
 *
 * Isolation: resolver-stubs pattern (see CosmosFetcherDiscoveryTest).
 */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosFetcherListHoldingsTest extends TestCase
{
    private const CHAIN_ID = 251;
    private const WALLET   = 'inj16naevyffqm33znyf5aky86z8s09zvpyg8u8vtl';
    private const REST     = 'https://cosmos-api.polkachu.com';

    private const CONTRACT_A = 'inj1aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CONTRACT_B = 'inj1bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const CONTRACT_C = 'inj1ccccccccccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/nft-indexer-stubs.php';
        \BCC\Trust\Onchain\Support\ApiRetry::reset();
        \BCC\Trust\Onchain\Repositories\CollectionRepository::reset();
        \BCC\Core\Log\Logger::reset();
        \BccTestObjectCache::reset();
    }

    private function makeFetcher(): CosmosFetcher
    {
        return new CosmosFetcher((object) [
            'id'         => self::CHAIN_ID,
            'slug'       => 'injective',
            'chain_type' => 'cosmos',
            'rest_url'   => self::REST,
            'decimals'   => 18,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function registerCollection(string $contract, string $name, ?string $image = null): void
    {
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$knownByChain[self::CHAIN_ID][] = (object) [
            'contract_address' => $contract,
            'collection_name'  => $name,
            'image_url'        => $image,
            'is_verified'      => 1,
        ];
    }

    /**
     * Reproduce the production encoding so the batch stub can key off the
     * exact URL list_holdings will request for a first page.
     */
    private function firstPageUrl(string $contract, int $limit = 30): string
    {
        $query   = ['tokens' => ['owner' => self::WALLET, 'limit' => $limit]];
        $encoded = strtr(base64_encode((string) json_encode($query)), '+/', '-_');
        return self::REST . '/cosmwasm/wasm/v1/contract/' . rawurlencode($contract) . '/smart/' . $encoded;
    }

    /** Register a successful first-page batch response for a contract. */
    private function registerFirstPage(string $contract, string ...$tokenIds): void
    {
        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$this->firstPageUrl($contract)] = [
            'code' => 200,
            'body' => (string) json_encode(['data' => ['tokens' => array_values($tokenIds)]]),
        ];
    }

    /** Queue the per-token nft_info metadata response (ApiRetry::get FIFO). */
    private function queueMetadata(string $name, ?string $image, ?string $uri): void
    {
        \BCC\Trust\Onchain\Support\ApiRetry::$queue[] = [
            'body' => (string) json_encode([
                'data' => [
                    'token_uri' => $uri,
                    'extension' => ['name' => $name, 'image' => $image],
                ],
            ]),
        ];
    }

    public function testAssemblesCanonicalItemShapeFromBatchAndMetadata(): void
    {
        $this->registerCollection(self::CONTRACT_A, 'Galactic Syndicate', 'https://cdn.example/gs.png');
        $this->registerFirstPage(self::CONTRACT_A, '7', '42');
        // Metadata is consumed in token order; queue matches ['7','42'].
        $this->queueMetadata('Syndicate #7', 'https://cdn.example/7.png', 'ipfs://7');
        $this->queueMetadata('Syndicate #42', null, 'ipfs://42');

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertFalse($result['truncated']);
        self::assertNull($result['cursor']);
        self::assertCount(2, $result['items']);

        $first = $result['items'][0];
        self::assertSame(self::CONTRACT_A, $first['contract_address']);
        self::assertSame('7', $first['token_id']);
        self::assertSame(self::CHAIN_ID, $first['chain_id']);
        self::assertSame('Galactic Syndicate', $first['collection_name']);
        self::assertSame('Syndicate #7', $first['name']);
        self::assertSame('https://cdn.example/7.png', $first['image_url']);
        self::assertSame('ipfs://7', $first['metadata_uri']);
        self::assertSame('CW-721', $first['token_standard']);

        // Second token has no per-token image → falls back to the
        // collection image (unchanged pre-existing behaviour).
        $second = $result['items'][1];
        self::assertSame('42', $second['token_id']);
        self::assertSame('https://cdn.example/gs.png', $second['image_url']);
        self::assertSame('ipfs://42', $second['metadata_uri']);

        // Exactly ONE batch call covered all first pages (the whole point).
        self::assertCount(1, \BCC\Trust\Onchain\Support\ApiRetry::$batchCalls);
        self::assertSame(self::CHAIN_ID, \BCC\Trust\Onchain\Support\ApiRetry::$batchCalls[0]['chain_id']);
    }

    public function testAContractThatNamesTheListIdsIsShown(): void
    {
        // The answer an Injective contract gives to the same `tokens` question.
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$this->firstPageUrl(self::CONTRACT_A)] = [
            'code' => 200,
            'body' => '{"data":{"ids":["9","25","98"]}}',
        ];
        $this->queueMetadata('A9', null, null);
        $this->queueMetadata('A25', null, null);
        $this->queueMetadata('A98', null, null);

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertSame(['9', '25', '98'], array_column($result['items'], 'token_id'));
        self::assertTrue($result['complete']);
    }

    public function testPreservesKnownOrderAndOmitsEmptyOrFailedContracts(): void
    {
        // A: owns tokens. B: owns none (empty first page → omit).
        // C: batch 404 (not registered) → failed page → omit.
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        $this->registerCollection(self::CONTRACT_B, 'Bravo');
        $this->registerCollection(self::CONTRACT_C, 'Charlie');

        $this->registerFirstPage(self::CONTRACT_A, '1');
        $this->registerFirstPage(self::CONTRACT_B); // empty → owns none
        // C intentionally unregistered → stub returns 404 → null page.

        $this->queueMetadata('Alpha #1', null, null);

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertCount(1, $result['items']);
        self::assertSame(self::CONTRACT_A, $result['items'][0]['contract_address']);
    }

    /**
     * What one contract answered, and whether that is a read that failed.
     *
     * @return array<string, array{int, string, bool}>
     */
    public static function answersWithoutAPage(): array
    {
        $body = static fn(string $message): string => (string) json_encode(['code' => 2, 'message' => $message]);

        return [
            'the contract has no such question' => [500, $body('Error parsing into type x::msg::QueryMsg: unknown variant `tokens`: query wasm contract failed'), false],
            'the same, without the usual ending' => [500, $body('Error parsing into type x::msg::QueryMsg: unknown variant `tokens`'), false],
            'the contract refuses this owner'   => [500, $body('Cannot decode UTF8 bytes into string: query wasm contract failed'), false],
            'the node could not run it'         => [500, $body('Error calling the VM: Cache error: query wasm contract failed'), true],
            'an error without a message'        => [500, '', true],
            'not found, and nothing more'       => [404, '', true],
            'the usual status is 500, or 400'   => [400, $body('Error parsing into type x::msg::QueryMsg: unknown variant `tokens`'), false],
            'the other name for the message'    => [500, '{"error":"Error parsing into type x::msg::QueryMsg: unknown variant `tokens`"}', false],
            'a gateway with the same words'     => [502, $body('unknown variant `tokens`: query wasm contract failed'), true],
            'refused by the gateway'            => [403, $body('missing field `key`'), true],
            'an error page with the same words' => [500, '<html>expected one of; missing field; query wasm contract failed</html>', true],
            'a message that is not text'        => [500, '{"message":["unknown variant"]}', true],
            'too many requests'                 => [429, $body('rate limit exceeded'), true],
            'a page that is not JSON'           => [200, '<html></html>', true],
            'an answer that only talks of one'  => [200, $body('unknown variant `tokens`: query wasm contract failed'), true],
            'an answer without tokens'          => [200, '{"data":{"unexpected":true}}', true],
        ];
    }

    #[DataProvider('answersWithoutAPage')]
    public function testAContractThatRefusesIsLeftOutAndNotAFailedRead(int $code, string $body, bool $readFailed): void
    {
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        $this->registerCollection(self::CONTRACT_B, 'Bravo');
        $this->registerFirstPage(self::CONTRACT_A, '1');
        $this->queueMetadata('Alpha #1', null, null);
        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$this->firstPageUrl(self::CONTRACT_B)]
            = ['code' => $code, 'body' => $body];

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertCount(1, $result['items']);
        self::assertFalse($result['complete'], 'left out is left out, whatever the reason');
        self::assertSame($readFailed, $result['read_failed']);
    }

    public function testARefusalDoesNotHideAnotherContractsFailedRead(): void
    {
        $refusal = (string) json_encode(['code' => 2, 'message' => 'unknown variant `tokens`: query wasm contract failed']);
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        $this->registerCollection(self::CONTRACT_B, 'Bravo');
        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$this->firstPageUrl(self::CONTRACT_A)] = ['code' => 500, 'body' => $refusal];
        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$this->firstPageUrl(self::CONTRACT_B)] = new \WP_Error('timed out');

        self::assertTrue($this->makeFetcher()->list_holdings(self::WALLET)['read_failed']);
    }

    /** One fetcher asked twice: the second answer is about the second read. */
    public function testARefusalIsForgottenOnTheNextRead(): void
    {
        $url     = $this->firstPageUrl(self::CONTRACT_A);
        $fetcher = $this->makeFetcher();
        $this->registerCollection(self::CONTRACT_A, 'Alpha');

        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$url]
            = ['code' => 500, 'body' => '{"code":2,"message":"unknown variant `tokens`: query wasm contract failed"}'];
        self::assertFalse($fetcher->list_holdings(self::WALLET)['read_failed']);

        \BCC\Trust\Onchain\Support\ApiRetry::$batchResponses[$url] = new \WP_Error('timed out');
        self::assertTrue($fetcher->list_holdings(self::WALLET)['read_failed']);
    }

    /** A full first page needs the next one; that one is a read like any other. */
    public function testAWalkThatStopsAtAFailedPageIsAFailedRead(): void
    {
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        $this->registerFirstPage(self::CONTRACT_A, ...array_map('strval', range(1, 30)));
        \BCC\Trust\Onchain\Support\ApiRetry::$queue[] = new \WP_Error('timed out');

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertSame([], $result['items']);
        self::assertTrue($result['read_failed']);
    }

    public function testFirstPageWrittenToSharedCacheForCountPath(): void
    {
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        $this->registerFirstPage(self::CONTRACT_A, '1', '2', '3');
        $this->queueMetadata('A1', null, null);
        $this->queueMetadata('A2', null, null);
        $this->queueMetadata('A3', null, null);

        $fetcher = $this->makeFetcher();
        $fetcher->list_holdings(self::WALLET);

        // The single-path count MUST now be served from the cache the
        // gallery warmed — no NEW batch call, no extra ApiRetry::get.
        $batchCallsBefore = count(\BCC\Trust\Onchain\Support\ApiRetry::$batchCalls);
        $count = $fetcher->count_holdings(self::WALLET, self::CONTRACT_A);

        self::assertSame(3, $count);
        self::assertSame(
            $batchCallsBefore,
            count(\BCC\Trust\Onchain\Support\ApiRetry::$batchCalls),
            'count_holdings must reuse the cached first page, not re-batch'
        );
    }

    public function testCacheHitSkipsTheBatchEntirely(): void
    {
        $this->registerCollection(self::CONTRACT_A, 'Alpha');
        // Pre-warm the shared cache directly (simulates a prior warm load).
        $key = sprintf(
            'cw721_tokens_%d_%s_%s_',
            self::CHAIN_ID,
            strtolower(self::CONTRACT_A),
            strtolower(self::WALLET)
        );
        \BccTestObjectCache::$store['bcc_onchain:' . $key] = ['9'];
        $this->queueMetadata('Cached #9', null, null);

        $result = $this->makeFetcher()->list_holdings(self::WALLET);

        self::assertCount(1, $result['items']);
        self::assertSame('9', $result['items'][0]['token_id']);
        // No misses → no batch call at all.
        self::assertSame([], \BCC\Trust\Onchain\Support\ApiRetry::$batchCalls);
    }

    public function testEmptyKnownSetReturnsEmpty(): void
    {
        $result = $this->makeFetcher()->list_holdings(self::WALLET);
        // `complete: true` — nothing was read, so nothing failed to read. An
        // empty verified-collection set is a REAL empty, and the caller may
        // safely cache it.
        // PR 7.14: `served_from_cache` is additive — nothing was read at all.
        self::assertSame(
            ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => true, 'served_from_cache' => false, 'read_failed' => false],
            $result
        );
        self::assertSame([], \BCC\Trust\Onchain\Support\ApiRetry::$batchCalls);
    }
}
