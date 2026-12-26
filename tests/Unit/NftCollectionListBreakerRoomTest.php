<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Fetchers\EvmFetcher;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use BCC\Trust\Onchain\Services\ContractValidator;
use BCC\Trust\Onchain\Services\Validation\CosmosContractProbe;
use BCC\Trust\Onchain\Services\Validation\EvmContractProbe;
use BCC\Trust\Onchain\Services\Validation\SolanaContractProbe;
use BCC\Trust\Onchain\Support\CollectionListRun;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ProviderRequestBudget;
use BCC\Trust\Onchain\ValueObjects\ContractValidationVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A pasted list stops asking a silent chain before the breaker closes it.
 *
 * Counted on the real probes, the real retry loop and the real breaker. Only
 * the wire is scripted.
 */
#[CoversClass(CollectionListRun::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NftCollectionListBreakerRoomTest extends TestCase
{
    private const CHAIN = 96;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/logical-request-charge-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
        defined('BCC_HELIUS_API_KEY') || define('BCC_HELIUS_API_KEY', 'test');
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> family, its request budget, charges per silent line */
    public static function families(): array
    {
        return [
            'cosmos' => ['cosmos', ContractValidator::BUDGET_COSMOS, 3],
            'evm'    => ['evm', ContractValidator::BUDGET_EVM, 1],
            'solana' => ['solana', ContractValidator::BUDGET_SOLANA, 1],
        ];
    }

    #[DataProvider('families')]
    public function testSilentLinesStopBeforeTheBreakerCloses(string $family, int $budget, int $perLine): void
    {
        \BccWire::$always = ['code' => 503, 'body' => ''];

        $verdict = self::ask($family, $budget);
        self::assertSame('unavailable', $verdict->state());
        self::assertSame($perLine, \BccBreakerStore::counter(self::CHAIN), 'charges for one unanswered line');

        for ($line = 1; $line < CollectionListRun::STOP_AFTER[$family]; $line++) {
            self::ask($family, $budget);
        }

        self::assertLessThan(OnchainCircuitBreaker::FAILURE_THRESHOLD, \BccBreakerStore::counter(self::CHAIN));
        self::assertSame(OnchainCircuitBreaker::PHASE_CLOSED, OnchainCircuitBreaker::phase(self::CHAIN));
    }

    /** What the list reads to stop at once: the chain rests, and nobody was asked. */
    #[DataProvider('families')]
    public function testAClosedChainRestsAndIsNotAsked(string $family, int $budget): void
    {
        \BccWire::$always = ['code' => 503, 'body' => ''];
        while (\BccBreakerStore::counter(self::CHAIN) < OnchainCircuitBreaker::FAILURE_THRESHOLD) {
            self::ask($family, $budget);
        }
        \BccWire::$urls = [];

        self::assertSame('unavailable', self::ask($family, $budget)->state());
        self::assertSame([], \BccWire::$urls);
        self::assertTrue(OnchainCircuitBreaker::isResting(self::CHAIN));
    }

    /** Every family a list can hold has its own number, and is counted above. */
    public function testEveryFamilyIsCounted(): void
    {
        self::assertSame(array_keys(self::families()), array_keys(CollectionListRun::STOP_AFTER));
    }

    private static function ask(string $family, int $budget): ContractValidationVerdict
    {
        $chain = (object) [
            'id' => self::CHAIN, 'slug' => 'testchain', 'chain_type' => $family, 'chain_id_hex' => '0x1',
            'rest_url' => 'https://lcd.test', 'rpc_url' => 'https://rpc.test', 'is_active' => 1, 'decimals' => 6,
        ];
        $budget = new ProviderRequestBudget($budget, ContractValidator::RUNTIME_SECONDS);

        return match ($family) {
            'cosmos' => (new CosmosContractProbe(new CosmosFetcher($chain)))->validate('cosmos1silent', $budget),
            'evm'    => (new EvmContractProbe(new EvmFetcher($chain)))->validate('0x' . str_repeat('1', 40), $budget),
            'solana' => (new SolanaContractProbe(new SolanaFetcher($chain)))->validate(str_repeat('1', 32), $budget),
        };
    }
}
