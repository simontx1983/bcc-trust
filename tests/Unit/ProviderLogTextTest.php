<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Fetchers\EvmFetcher;
use BCC\Trust\Onchain\Fetchers\PolkadotFetcher;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use BCC\Trust\Onchain\Fetchers\ThorchainFetcher;
use BCC\Trust\Onchain\Services\CosmwasmClassifier;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Workers\NftEthIndexerWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Provider classes over the real retry code, with only the wire scripted:
 * whatever a request ends in, no log line holds the account it was about, and
 * the class still decides what it decided before.
 */
#[CoversClass(ApiRetry::class)]
#[CoversClass(CosmosFetcher::class)]
#[CoversClass(EvmFetcher::class)]
#[CoversClass(NftEthIndexerWorker::class)]
#[CoversClass(PolkadotFetcher::class)]
#[CoversClass(SolanaFetcher::class)]
#[CoversClass(ThorchainFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProviderLogTextTest extends TestCase
{
    private const CHAIN  = 8;
    private const WALLET = 'cosmos1qqqsyqcyq5rqwzqfpg9scrgwpugpzysnzs23v9';
    private const NODE   = 'thor1qqqsyqcyq5rqwzqfpg9scrgwpugpzysnexampl';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/near-fetcher-wire-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    private static function chain(string $type): object
    {
        return (object) [
            'id' => self::CHAIN, 'slug' => 'made-up', 'name' => 'Made up', 'chain_type' => $type,
            'rest_url' => 'https://rest.example.com', 'rpc_url' => 'https://rpc.example.com', 'decimals' => 6,
        ];
    }

    private static function assertLogged(string $expected, string $never): void
    {
        $log = implode("\n", \BccBreakerStore::$log);
        self::assertStringContainsString($expected, $log);
        self::assertStringNotContainsString($never, $log);
    }

    /**
     * What the wire answers (0 = a timeout), the requests that takes, and what
     * the class makes of it.
     *
     * @return array<string, array{int, int, string, string}>
     */
    public static function endings(): array
    {
        return [
            'timeout' => [0, 4, CosmwasmClassifier::KIND_TRANSPORT, 'cURL error 28: timed out for https://rest.example.com/[redacted]'],
            '404'     => [404, 1, CosmwasmClassifier::KIND_NOT_FOUND, 'no'],
            '429'     => [429, 1, CosmwasmClassifier::KIND_HTTP_4XX, 'no'],
            '503'     => [503, 4, CosmwasmClassifier::KIND_NODE_ERROR, 'no'],
        ];
    }

    #[DataProvider('endings')]
    public function testACosmosAccountLookup(int $status, int $requests, string $kind, string $text): void
    {
        \BccWire::$always = $status === 0
            ? new \WP_Error('http_request_failed', 'cURL error 28: timed out for https://rest.example.com/x/' . self::WALLET)
            : ['code' => $status, 'body' => '{"message":"no"}'];

        $result = (new \ReflectionMethod(CosmosFetcher::class, 'lcdGetResult'))->invoke(
            new CosmosFetcher(self::chain('cosmos')),
            '/cosmos/staking/v1beta1/delegations/' . self::WALLET
        );

        // Decided as before.
        self::assertStringContainsString(self::WALLET, \BccWire::$urls[0], 'the request itself still names the account');
        self::assertCount($requests, \BccWire::$urls);
        self::assertSame([$status, $kind], [$result['http_code'], $result['error_kind']]);

        // Written down without the account.
        self::assertSame($text, $result['message_excerpt']);
        self::assertLogged('for /cosmos/staking/v1beta1/delegations/[redacted]', self::WALLET);
    }

    public function testACosmosContractQuestion(): void
    {
        \BccWire::$always = new \WP_Error('http_request_failed', 'cURL error 7: refused');
        $question = rawurlencode(base64_encode((string) json_encode(['tokens' => ['owner' => self::WALLET]])));

        (new \ReflectionMethod(CosmosFetcher::class, 'lcdGetResult'))
            ->invoke(new CosmosFetcher(self::chain('cosmos')), '/cosmwasm/wasm/v1/contract/made-up/smart/' . $question);

        self::assertLogged('/contract/made-up/smart/[redacted]', substr($question, 0, 12));
    }

    public function testARefusedEndpointNamesNoAccount(): void
    {
        $chain           = self::chain('cosmos');
        $chain->rest_url = '';

        $result = (new \ReflectionMethod(CosmosFetcher::class, 'lcdGetResult'))
            ->invoke(new CosmosFetcher($chain), '/cosmos/staking/v1beta1/delegations/' . self::WALLET);

        self::assertSame([], \BccWire::$urls, 'refused before any request');
        self::assertSame(CosmwasmClassifier::KIND_TRANSPORT, $result['error_kind']);
        self::assertLogged('refusing /cosmos/staking/v1beta1/delegations/[redacted]', self::WALLET);
    }

    /**
     * An answer that says no, in the provider's own words, repeating what it
     * was asked about.
     */
    private const REFUSAL = 'Made-up refusal for 0x00112233445566778899aabbccddeeff00112233';
    private const REFUSED = '0x00112233445566778899aabbccddeeff00112233';

    /** @param array<string, mixed> $answer */
    private static function answers(array $answer): void
    {
        \BccWire::$always = ['code' => 200, 'body' => (string) json_encode($answer)];
    }

    public function testASolanaRefusal(): void
    {
        self::answers(['error' => ['code' => -32601, 'message' => self::REFUSAL]]);
        $fetcher = new SolanaFetcher(self::chain('solana'));

        self::assertNull((new \ReflectionMethod(SolanaFetcher::class, 'rpcResult'))->invoke($fetcher, 'getAssetsByOwner', []));
        self::assertLogged('returned error -32601: Made-up refusal for [redacted] (endpoint=', self::REFUSED);
        // The same words are kept for the settings page.
        $kept = (string) json_encode(\BccBreakerStore::$options);
        self::assertStringContainsString('Made-up refusal for [redacted]', $kept);
        self::assertStringNotContainsString(self::REFUSED, $kept);
    }

    public function testAPolkadotRefusal(): void
    {
        $parsed = (new \ReflectionMethod(PolkadotFetcher::class, 'parseSubscanBody'))
            ->invoke(null, (string) json_encode(['code' => 7, 'message' => self::REFUSAL]), '/api/scan/x');

        self::assertNull($parsed);
        self::assertLogged('API error for /api/scan/x: Made-up refusal for [redacted]', self::REFUSED);
    }

    public function testAnEvmTransferRefusal(): void
    {
        self::answers(['error' => ['message' => self::REFUSAL]]);
        $chain          = self::chain('evm');
        $chain->rpc_url = 'https://eth.example/v2/testkey';

        self::assertNull((new EvmFetcher($chain))->fetch_transfers_since(100, 200));
        self::assertLogged('RPC error: Made-up refusal for [redacted]', self::REFUSED);
    }

    /** @return array<string, array{string, string}> */
    public static function nftRefusals(): array
    {
        return [
            'error text'   => ['{"error":"' . self::REFUSAL . '"}', 'API error: Made-up refusal for [redacted]'],
            'error object' => ['{"error":{"url":"https:\/\/eth.example\/v2\/short"}}', 'API error: {"url":"https://eth.example/[redacted]'],
            'plain text'   => ["MATIC_MAINNET is not enabled\n for this app.", 'non-JSON HTTP 200: MATIC_MAINNET is not enabled for this app.'],
            // The cut at 200 characters must not leave half an address.
            'cut address'  => [str_repeat('no ', 60) . self::REFUSED, 'non-JSON HTTP 200: ' . str_repeat('no ', 60) . '[redacted]'],
        ];
    }

    #[DataProvider('nftRefusals')]
    public function testAnEvmNftRefusal(string $body, string $kept): void
    {
        \BccWire::$always = ['code' => 200, 'body' => $body];

        $page = (new \ReflectionMethod(EvmFetcher::class, 'alchemyNftGet'))
            ->invoke(new EvmFetcher(self::chain('evm')), 'https://eth.example/nft', []);

        self::assertNull($page);
        self::assertStringStartsWith($kept, \BccBreakerStore::$options['bcc_v1_fetch_last_errors'][self::CHAIN]['error']);
    }

    public function testTheHeadPollErrorIsCleanedBeforeItIsCut(): void
    {
        $clean = (new \ReflectionMethod(NftEthIndexerWorker::class, 'cleanErrorBody'));

        self::assertSame('MATIC_MAINNET is not enabled for this app.', $clean->invoke(null, " MATIC_MAINNET is not\n enabled for this app. "));
        self::assertSame(str_repeat('no ', 60) . '[redacted]', $clean->invoke(null, str_repeat('no ', 60) . self::REFUSED));
    }

    /** @return array<string, array{array{code: int, body: string}|null, string}> */
    public static function nodeEndings(): array
    {
        return [
            'no connection' => [null, 'transport error for /thorchain/node/[redacted]: cURL error 7: refused'],
            'refused'       => [['code' => 404, 'body' => ''], 'HTTP 404 for /thorchain/node/[redacted]'],
            'unreadable'    => [['code' => 200, 'body' => 'x'], 'malformed response body for /thorchain/node/[redacted] (not a JSON array)'],
        ];
    }

    /** @param array{code: int, body: string}|null $answer */
    #[DataProvider('nodeEndings')]
    public function testAThorchainNodeLookup(?array $answer, string $error): void
    {
        \BccWire::$always = $answer ?? new \WP_Error('http_request_failed', 'cURL error 7: refused');
        $fetcher = new ThorchainFetcher(self::chain('thorchain'));

        self::assertSame([], $fetcher->fetch_validator(self::NODE));
        self::assertSame($error, $fetcher->last_fetch_error());
        self::assertStringNotContainsString(self::NODE, implode("\n", \BccBreakerStore::$log));
    }

    public function testABatchHandsBackCleanErrorsAndUntouchedAnswers(): void
    {
        $answer = ['code' => 200, 'body' => '{"owner":"' . self::WALLET . '"}'];
        \BccWire::$queue = [
            $answer,
            new \WP_Error('http_request_failed', 'no answer from https://rest.example.com/' . self::WALLET),
        ];

        $results = ApiRetry::getBatchSameHost(['https://rest.example.com/a', 'https://rest.example.com/b'], [], ['chain_id' => self::CHAIN]);

        self::assertSame($answer, $results[0]);
        self::assertInstanceOf(\WP_Error::class, $results[1]);
        self::assertSame('http_request_failed', $results[1]->get_error_code());
        self::assertSame('no answer from https://rest.example.com/[redacted]', $results[1]->get_error_message());
    }
}
