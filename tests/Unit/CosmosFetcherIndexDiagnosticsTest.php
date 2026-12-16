<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Core\Crypto\Bech32;
use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Support\ApiRetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Refresh diagnostics describe the complete index, never optional enrichment. */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosFetcherIndexDiagnosticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/cosmwasm-discovery-stubs.php';
        ApiRetry::reset();
        \BCC\Core\Log\Logger::reset();
        \BccTestObjectCache::reset();
        \BccTestOptionStore::reset();
    }

    private function fetcher(string $rest = 'https://cosmos-api.polkachu.com'): CosmosFetcher
    {
        return new CosmosFetcher((object) [
            'id' => 8,
            'slug' => 'cosmos',
            'chain_type' => 'cosmos',
            'rest_url' => $rest,
            'decimals' => 6,
        ]);
    }

    /** @return array<string, mixed> */
    private static function validator(): array
    {
        return [
            'operator_address' => Bech32::encode('cosmosvaloper', str_repeat("\x01", 20)),
            'tokens' => '1000000',
            'status' => 'BOND_STATUS_BONDED',
            'description' => ['moniker' => 'Test validator'],
        ];
    }

    /** @param array<string, mixed> $data */
    private function queueJson(array $data): void
    {
        ApiRetry::$queue[] = ['code' => 200, 'body' => (string) json_encode($data)];
    }

    /** @return array<string, array{int, string}> */
    public static function failedResponses(): array
    {
        return [
            'forbidden' => [403, '{"message":"private upstream text"}'],
            'rate limited' => [429, '{"message":"private upstream text"}'],
            'gateway failure' => [502, 'private upstream text'],
            'invalid JSON' => [200, '{private upstream text'],
            'scalar JSON' => [200, '"private upstream text"'],
            'missing validators' => [200, '{"pagination":{"next_key":null}}'],
            'non-list validators' => [200, '{"validators":{"x":{"operator_address":"test"}}}'],
            'malformed validator' => [200, '{"validators":[{"tokens":"1"}]}'],
            'malformed next key' => [200, '{"validators":[],"pagination":{"next_key":7}}'],
            'malformed pagination' => [200, '{"validators":[],"pagination":"private upstream text"}'],
        ];
    }

    #[DataProvider('failedResponses')]
    public function testFailedOrUnreadableIndexHasABoundedDiagnostic(int $code, string $body): void
    {
        ApiRetry::$queue[] = ['code' => $code, 'body' => $body];
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        $error = $fetcher->last_fetch_error();
        self::assertNotNull($error);
        self::assertNotSame('', $error);
        self::assertLessThanOrEqual(160, strlen($error));
        self::assertStringNotContainsString('private upstream text', $error);
        self::assertStringNotContainsString('https://', $error);
        if ($code !== 200) {
            self::assertStringContainsString('HTTP ' . $code, $error);
        }
    }

    public function testTransportFailureDoesNotExposeTheUpstreamMessage(): void
    {
        ApiRetry::$queue[] = new \WP_Error('unavailable', 'private upstream text https://example.invalid/?token=secret');
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNotNull($fetcher->last_fetch_error());
        self::assertStringNotContainsString('private', $fetcher->last_fetch_error());
        self::assertStringNotContainsString('secret', $fetcher->last_fetch_error());
    }

    public function testEndpointRefusalReportsFailureWithoutMakingARequest(): void
    {
        $fetcher = $this->fetcher('');

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNotNull($fetcher->last_fetch_error());
        self::assertSame([], ApiRetry::$calls);
    }

    public function testLaterPageFailureDiscardsRowsAndRetainsItsDiagnosticInTheCache(): void
    {
        $this->queueJson(['validators' => [self::validator()], 'pagination' => ['next_key' => 'next']]);
        ApiRetry::$queue[] = ['code' => 403, 'body' => '{}'];
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        $error = $fetcher->last_fetch_error();
        self::assertNotNull($error);
        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertSame($error, $fetcher->last_fetch_error());
        $other = $this->fetcher();
        self::assertNull($other->last_fetch_error());
        self::assertSame([], $other->fetch_all_validators());
        self::assertSame($error, $other->last_fetch_error());
        self::assertCount(2, ApiRetry::$calls, 'Cached failure must not cause another walk.');
    }

    public function testValidatorCeilingIsAnIncompleteIndexWithADiagnostic(): void
    {
        $this->queueJson(['validators' => array_fill(0, 2001, self::validator()), 'pagination' => ['next_key' => null]]);
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNotNull($fetcher->last_fetch_error());
        self::assertCount(1, ApiRetry::$calls);
    }

    public function testRequestCeilingIsAnIncompleteIndexWithADiagnostic(): void
    {
        for ($page = 0; $page < 41; $page++) {
            $this->queueJson(['validators' => [self::validator()], 'pagination' => ['next_key' => 'next']]);
        }
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNotNull($fetcher->last_fetch_error());
        self::assertCount(40, ApiRetry::$calls);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function completeEmptyPages(): array
    {
        return [
            'omitted pagination' => [['validators' => []]],
            'null pagination' => [['validators' => [], 'pagination' => null]],
            'omitted next key' => [['validators' => [], 'pagination' => []]],
            'null next key' => [['validators' => [], 'pagination' => ['next_key' => null]]],
            'empty next key' => [['validators' => [], 'pagination' => ['next_key' => '']]],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('completeEmptyPages')]
    public function testGenuineEmptyCompleteIndexIsSuccessfulAndCached(array $payload): void
    {
        $this->queueJson($payload);
        $fetcher = $this->fetcher();

        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNull($fetcher->last_fetch_error());
        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNull($fetcher->last_fetch_error());
        self::assertCount(1, ApiRetry::$calls);
    }

    public function testANewRequestSuccessClearsThePreviousIndexDiagnostic(): void
    {
        ApiRetry::$queue[] = ['code' => 429, 'body' => '{}'];
        $fetcher = $this->fetcher();
        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertNotNull($fetcher->last_fetch_error());

        // Model the next PHP request without changing the no-retry cache policy.
        $cache = new \ReflectionProperty(CosmosFetcher::class, 'validatorListCache');
        $cache->setValue(null, []);
        $this->queueJson(['validators' => [self::validator()], 'pagination' => ['next_key' => null]]);

        self::assertCount(1, $fetcher->fetch_all_validators());
        self::assertNull($fetcher->last_fetch_error());
        self::assertCount(2, ApiRetry::$calls);
    }

    public function testOptionalSuccessDoesNotClearAnIncompleteIndexDiagnostic(): void
    {
        ApiRetry::$queue[] = ['code' => 403, 'body' => '{}'];
        $fetcher = $this->fetcher();
        self::assertSame([], $fetcher->fetch_all_validators());
        $error = $fetcher->last_fetch_error();
        self::assertNotNull($error);
        $validator = self::validator();
        $this->queueJson(['validator' => $validator]);
        $this->queueJson(['pagination' => ['total' => '1']]);
        $this->queueJson(['delegation_response' => ['balance' => ['amount' => '1']]]);

        self::assertNotSame([], $fetcher->fetch_validator($validator['operator_address']));
        self::assertSame($error, $fetcher->last_fetch_error());
        self::assertSame([], $fetcher->fetch_all_validators());
        self::assertSame($error, $fetcher->last_fetch_error());
        self::assertCount(4, ApiRetry::$calls);
    }

    /** @return array<string, array{string}> */
    public static function optionalOperations(): array
    {
        return ['individual fetch' => ['fetch_validator'], 'enrichment' => ['enrich_validator']];
    }

    #[DataProvider('optionalOperations')]
    public function testOptionalFailuresDoNotTaintACompleteIndex(string $method): void
    {
        $validator = self::validator();
        $this->queueJson(['validators' => [$validator], 'pagination' => ['next_key' => null]]);
        $fetcher = $this->fetcher();
        self::assertCount(1, $fetcher->fetch_all_validators());
        ApiRetry::$responder = static fn (string $url): array => ['code' => 403, 'body' => '{}'];

        self::assertNotSame([], $fetcher->{$method}($validator['operator_address']));
        self::assertNull($fetcher->last_fetch_error());
        self::assertCount(1, $fetcher->fetch_all_validators());
        self::assertNull($fetcher->last_fetch_error());
        self::assertCount(3, ApiRetry::$calls, 'List plus optional delegator count and self delegation only.');
    }
}
