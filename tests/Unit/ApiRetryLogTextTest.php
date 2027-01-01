<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The real retry code: its log lines, and the errors it hands back, name the
 * service and the reason, not the request.
 *
 * The errors matter as much as the log: the provider classes log their text
 * again. What those classes DECIDE by is the error's code and the HTTP status,
 * so both are pinned here as unchanged.
 */
#[CoversClass(ApiRetry::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ApiRetryLogTextTest extends TestCase
{
    private const CHAIN   = 8;
    private const ADDRESS = 'cosmos1qqqsyqcyq5rqwzqfpg9scrgwpugpzysnzs23v9';
    private const LABEL   = 'Cosmos LCD /cosmos/staking/v1beta1/delegations/' . self::ADDRESS;
    private const SAFE    = 'Cosmos LCD /cosmos/staking/v1beta1/delegations/[redacted]';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/apiretry-real-stubs.php';
        OnchainCircuitBreaker::reset();
        \BccSleepSpy::reset();
        \BCC\Core\Log\Logger::reset();
    }

    private static function allLogged(): string
    {
        return implode("\n", \BCC\Core\Log\Logger::$lines);
    }

    /** @return array<string, array{int}> */
    public static function statuses(): array
    {
        return ['404' => [404], '429' => [429], '503' => [503]];
    }

    #[DataProvider('statuses')]
    public function testARefusedRequestIsLoggedWithoutItsAddress(int $status): void
    {
        $answer = \BccHttp::response($status, 'body ' . self::ADDRESS);

        $result = ApiRetry::request(static fn() => $answer, [
            'label' => self::LABEL, 'chain_id' => self::CHAIN, 'max_retries' => 0,
        ]);

        self::assertSame($answer, $result, 'the answer itself is the caller\'s, untouched');
        self::assertStringContainsString("({$status}) " . self::SAFE, self::allLogged());
        self::assertStringNotContainsString(self::ADDRESS, self::allLogged());
    }

    public function testAFailedConnectionKeepsItsReasonAndItsCode(): void
    {
        $attempts = 0;
        $result   = ApiRetry::request(static function () use (&$attempts) {
            $attempts++;

            return new \WP_Error(
                'http_request_failed',
                'cURL error 28: Operation timed out for https://rpc.example.com/v2/short-key?owner=' . self::ADDRESS
            );
        }, ['label' => self::LABEL, 'chain_id' => self::CHAIN]);

        $reason = 'cURL error 28: Operation timed out for https://rpc.example.com/[redacted]';

        self::assertSame(4, $attempts, 'still retried');
        self::assertSame([self::CHAIN], OnchainCircuitBreaker::$failureChains, 'still one charge');
        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('http_request_failed', $result->get_error_code());
        self::assertSame($reason, $result->get_error_message());
        self::assertStringContainsString('NETWORK ERROR ' . self::SAFE . ' — attempt 4/4: ' . $reason, self::allLogged());
        self::assertStringNotContainsString(self::ADDRESS, self::allLogged());
        self::assertStringNotContainsString('short-key', self::allLogged());
    }

    public function testASpentDeadlineKeepsItsCode(): void
    {
        $options = ['label' => self::LABEL, 'chain_id' => self::CHAIN, 'deadline_at' => 1];
        $results = [
            ApiRetry::request(static fn() => self::fail('no request may start'), $options),
            ApiRetry::getBatchSameHost(['https://rpc.example.com/a'], [], $options)[0],
        ];

        foreach ($results as $result) {
            self::assertInstanceOf(\WP_Error::class, $result);
            // PolkadotFetcher decides by this code.
            self::assertSame('deadline_exceeded', $result->get_error_code());
            self::assertStringEndsWith('for ' . self::SAFE, $result->get_error_message());
        }
        self::assertStringNotContainsString(self::ADDRESS, self::allLogged());
    }

    public function testAnOpenBreakerIsLoggedWithoutTheAddress(): void
    {
        OnchainCircuitBreaker::$open = true;

        $result = ApiRetry::request(static fn() => self::fail('blocked'), ['label' => self::LABEL, 'chain_id' => self::CHAIN]);

        self::assertSame('circuit_breaker_open', $result->get_error_code());
        self::assertStringContainsString('BLOCKED by circuit breaker: ' . self::SAFE, self::allLogged());
        self::assertStringNotContainsString(self::ADDRESS, self::allLogged());
    }

    /** Label and error are clean by then; this is for a line somebody adds later. */
    public function testWhateverIsLoggedGoesThroughTheCleaner(): void
    {
        (new \ReflectionMethod(ApiRetry::class, 'log'))->invoke(null, 'asked for ' . self::ADDRESS);

        self::assertSame('[ApiRetry] asked for [redacted]', self::allLogged());
    }
}
