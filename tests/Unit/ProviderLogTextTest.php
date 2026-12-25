<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Fetchers\ThorchainFetcher;
use BCC\Trust\Onchain\Services\CosmwasmClassifier;
use BCC\Trust\Onchain\Support\ApiRetry;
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
        require_once __DIR__ . '/../Stubs/enumeration-real-transport-stubs.php';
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
