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
 * A validator's own stake is 0 only when its chain says so. A chain says it
 * with a 404 and "delegation with delegator A not found for validator B",
 * about exactly the two addresses that were asked. Every other failure is
 * "not read" (null), and the stored amount stays.
 *
 * The real fetcher, retry loop and breaker; only the wire is scripted.
 */
#[CoversClass(CosmosFetcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosNoOwnStakeTest extends TestCase
{
    private const CHAIN     = 93;
    private const VALIDATOR = 'crocncl1qvhu7slzcdf3rer07y3au2xwxkwugr77xsylxv';
    private const OTHER_VALIDATOR = 'crocncl1anothervalidator';
    private const ACCOUNT   = 'cro1qvhu7slzcdf3rer07y3au2xwxkwugr779a8kys';
    private const OTHER     = 'cro1anotheraccount';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enumeration-real-transport-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    private static function sentence(string $account = self::ACCOUNT, string $validator = self::VALIDATOR): string
    {
        return "delegation with delegator {$account} not found for validator {$validator}";
    }

    /** @return array{code: int, body: string} */
    private static function says(int $code, string $message): array
    {
        return ['code' => $code, 'body' => (string) json_encode(['code' => 5, 'message' => $message, 'details' => []])];
    }

    /** @return array{code: int, body: string} */
    private static function amount(mixed $amount): array
    {
        return ['code' => 200, 'body' => (string) json_encode(['delegation_response' => ['balance' => ['amount' => $amount]]])];
    }

    /**
     * One read of a validator whose total stake moved, so its own stake is asked.
     *
     * @param array{code: int, body: string}|\WP_Error $answer
     */
    private static function ownStakeAfter(array|\WP_Error $answer, ?string $stored, float $storedTotal = 900.0): mixed
    {
        $validator = [
            'operator_address' => self::VALIDATOR,
            'tokens'           => '1000000000',
            'status'           => 'BOND_STATUS_BONDED',
            'jailed'           => false,
            'description'      => ['moniker' => 'own stake'],
            'commission'       => ['commission_rates' => ['rate' => '0.05']],
        ];
        \BccWire::$routes = [
            ['/delegations/' . self::ACCOUNT, $answer],
            ['/cosmos/staking/v1beta1/validators?', [
                'code' => 200,
                'body' => (string) json_encode(['validators' => [$validator], 'pagination' => ['next_key' => null]]),
            ]],
        ];
        \BccWire::$always = ['code' => 200, 'body' => '{}'];

        $now     = gmdate('Y-m-d H:i:s');
        $fetcher = new CosmosFetcher((object) [
            'id' => self::CHAIN, 'slug' => 'testchain', 'chain_type' => 'cosmos',
            'rest_url' => 'https://lcd.test', 'rpc_url' => '', 'is_active' => 1, 'decimals' => 6,
        ]);

        return $fetcher->enrich_validator(self::VALIDATOR, (object) [
            'fetched_at' => $now, 'total_stake' => $storedTotal, 'self_stake' => $stored,
            'uptime_at' => $now, 'uptime_30d' => '99', 'delegator_count' => '12', 'delegator_count_at' => $now,
        ])['self_stake'];
    }

    private static function ownStakeRequests(): int
    {
        return count(array_filter(\BccWire::$urls, static fn (string $u): bool => str_contains($u, '/delegations/')));
    }

    /** @return list<string> */
    private static function ownStakeErrors(): array
    {
        return array_values(array_filter(
            \BccBreakerStore::$log,
            static fn (string $l): bool => str_starts_with($l, 'error: ') && str_contains($l, '/delegations/')
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function noStake(): iterable
    {
        yield 'as most chains say it' => [self::sentence()];
        yield 'as older software says it' => ['rpc error: code = NotFound desc = ' . self::sentence() . ': key not found'];
    }

    #[DataProvider('noStake')]
    public function testTheChainSaysThereIsNoOwnStake(string $message): void
    {
        self::assertSame(0.0, self::ownStakeAfter(self::says(404, $message), '5.0'), 'the old amount must not stay');
        self::assertSame(1, self::ownStakeRequests(), 'an answer is not asked again');
        self::assertSame([], self::ownStakeErrors(), 'an answer is no error');
        self::assertSame(0, \BccBreakerStore::counter(self::CHAIN) ?? 0);
    }

    /** @return iterable<string, array{array{code: int, body: string}|null}> null = no connection */
    public static function notRead(): iterable
    {
        yield 'about another account' => [self::says(404, self::sentence(self::OTHER))];
        yield 'about another validator' => [self::says(404, self::sentence(validator: self::OTHER_VALIDATOR))];
        yield 'an unknown route' => [self::says(404, 'Not Found')];
        yield 'a page instead of an answer' => [['code' => 404, 'body' => '<html>404</html>']];
        yield 'the sentence with another code' => [self::says(500, self::sentence())];
        yield 'the sentence with a 200' => [self::says(200, self::sentence())];
        yield 'an unknown validator' => [self::says(404, 'validator ' . self::VALIDATOR . ' not found')];
        yield 'too many requests' => [['code' => 429, 'body' => 'Too many requests']];
        yield 'refused' => [['code' => 403, 'body' => 'no']];
        yield 'a gateway' => [['code' => 502, 'body' => 'error code: 502']];
        yield 'an empty answer' => [['code' => 200, 'body' => '{}']];
        yield 'an empty amount' => [self::amount('')];
        yield 'an amount that is no number' => [self::amount('n/a')];
        yield 'a negative amount' => [self::amount('-1')];
        yield 'an amount with a decimal point' => [self::amount('1.5')];
        yield 'an amount of false' => [self::amount(false)];
        yield 'a number without quotes' => [self::amount(7000000)];
        yield 'a list instead of an amount' => [self::amount(['7000000'])];
        yield 'no connection' => [null];
    }

    /** @param array{code: int, body: string}|null $answer */
    #[DataProvider('notRead')]
    public function testAnythingElseIsNotReadAndNeverZero(?array $answer): void
    {
        $answer ??= new \WP_Error('http_request_failed', 'timed out');

        self::assertNull(self::ownStakeAfter($answer, '5.0'));
        self::assertNull(self::ownStakeAfter($answer, null));
        self::assertGreaterThanOrEqual(1, self::ownStakeRequests(), 'it was asked');
    }

    public function testARealFailureIsStillLogged(): void
    {
        self::ownStakeAfter(self::says(404, 'Not Found'), '5.0');

        self::assertCount(1, self::ownStakeErrors());
    }

    public function testAnAmountIsStillAnAmount(): void
    {
        self::assertSame(7.0, self::ownStakeAfter(self::amount('7000000'), '5.0'));
        self::assertSame(0.0, self::ownStakeAfter(self::amount('0'), '5.0'));
    }

    /** With an unchanged total, a stored amount is kept, but a stored 0 is asked again. */
    public function testAStoredZeroIsAskedAgainSoAComeBackIsSeen(): void
    {
        self::assertSame(5.0, self::ownStakeAfter(self::amount('7000000'), '5.0', 1000.0));
        self::assertSame(0, self::ownStakeRequests());

        self::assertSame(7.0, self::ownStakeAfter(self::amount('7000000'), '0.00000000', 1000.0));
        self::assertSame(1, self::ownStakeRequests());
    }
}
