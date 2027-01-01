<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Services\ContractValidator;
use BCC\Trust\Onchain\Services\CosmwasmClassifier;
use BCC\Trust\Onchain\Services\Validation\CosmosContractProbe;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\Support\ProviderRequestBudget;
use BCC\Trust\Onchain\ValueObjects\ContractValidationVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "No such contract" about exactly the address that was asked is an answer:
 * one request, no charge to the chain's breaker, and never a verdict about
 * NFTs. Anything else a node says with a 5xx keeps its retries and its charge.
 *
 * The real fetcher, retry loop and breaker. Only the wire is scripted, with
 * the message as public nodes send it (HTTP 500, measured 2026-12-25).
 */
#[CoversClass(CosmosFetcher::class)]
#[CoversClass(CosmwasmClassifier::class)]
#[CoversClass(CosmosContractProbe::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CosmosNoContractAtAddressTest extends TestCase
{
    private const CHAIN    = 97;
    private const CONTRACT = 'cosmos1nocontractatthisaddresstestvalue';
    private const OTHER    = 'cosmos1anotheraddresstestvalue';
    private const WALLET   = 'cosmos1wallettestvalue';
    private const SENTENCE = 'codespace wasm code 22: no such contract: address ';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/enumeration-real-transport-stubs.php';
        \BccWire::reset();
        \BccBreakerStore::reset();
    }

    /** @return array{code: int, body: string} */
    private static function says(string $message, int $code = 500): array
    {
        return ['code' => $code, 'body' => (string) json_encode(['code' => 2, 'message' => $message, 'details' => []])];
    }

    private static function fetcher(): CosmosFetcher
    {
        return new CosmosFetcher((object) [
            'id' => self::CHAIN, 'slug' => 'testchain', 'chain_type' => 'cosmos',
            'rest_url' => 'https://lcd.test', 'rpc_url' => '', 'is_active' => 1, 'decimals' => 6,
        ]);
    }

    private static function validate(string $contract = self::CONTRACT): ContractValidationVerdict
    {
        return (new CosmosContractProbe(self::fetcher()))->validate(
            $contract,
            new ProviderRequestBudget(ContractValidator::BUDGET_COSMOS, ContractValidator::RUNTIME_SECONDS)
        );
    }

    /** @return mixed */
    private static function tokensOf(CosmosFetcher $fetcher)
    {
        return (new \ReflectionMethod(CosmosFetcher::class, 'cw721AllTokensForOwner'))
            ->invoke($fetcher, self::CONTRACT, self::WALLET, false);
    }

    private static function charges(): int
    {
        return \BccBreakerStore::counter(self::CHAIN) ?? 0;
    }

    /** @return array<string, array{0: string}> */
    public static function noContractSentences(): array
    {
        return [
            'most chains'  => [self::SENTENCE . self::CONTRACT],
            'Dungeon node' => ['address ' . self::CONTRACT . ': no such contract: unknown request'],
        ];
    }

    #[DataProvider('noContractSentences')]
    public function testTheCheckAsksOnceAndSaysThatNothingIsThere(string $message): void
    {
        \BccWire::$always = self::says($message);

        $verdict = self::validate();

        self::assertSame(ContractValidationVerdict::UNAVAILABLE, $verdict->state(), 'never "not an NFT collection"');
        self::assertSame([ContractValidationVerdict::EV_NO_CODE_AT_ADDRESS], $verdict->evidence());
        self::assertFalse($verdict->mayPersist());
        self::assertCount(1, \BccWire::$urls);
        self::assertSame([], \BccWire::$sleeps);
        self::assertSame(0, self::charges());
    }

    public function testTenWrongAddressesInARowLeaveTheChainOpen(): void
    {
        for ($i = 0; $i < 2 * OnchainCircuitBreaker::FAILURE_THRESHOLD; $i++) {
            \BccWire::$always = self::says(self::SENTENCE . self::CONTRACT . $i);
            self::assertTrue(self::validate(self::CONTRACT . $i)->hasEvidence(ContractValidationVerdict::EV_NO_CODE_AT_ADDRESS));
        }

        self::assertCount(2 * OnchainCircuitBreaker::FAILURE_THRESHOLD, \BccWire::$urls);
        self::assertSame(0, self::charges());
        self::assertSame(OnchainCircuitBreaker::PHASE_CLOSED, OnchainCircuitBreaker::phase(self::CHAIN));
    }

    /** @return array<string, array{0: string}> */
    public static function otherMessages(): array
    {
        return [
            'about another address'     => [self::SENTENCE . self::OTHER],
            'about a longer address'    => [self::SENTENCE . self::CONTRACT . 'x'],
            'without an address'        => ['codespace wasm code 22: no such contract'],
            'inside a longer error'     => ['rpc error: code = Unknown desc = ' . self::SENTENCE . self::CONTRACT],
            'with something after it'   => [self::SENTENCE . self::CONTRACT . ': query wasm contract failed'],
            'worded in another way'     => ['no such contract: address ' . self::CONTRACT],
            'second one, other address' => ['address ' . self::OTHER . ': no such contract: unknown request'],
            'second one, cut short'     => ['address ' . self::CONTRACT . ': no such contract'],
            'second one, inside'        => ['rpc error: address ' . self::CONTRACT . ': no such contract: unknown request'],
            'written in capitals'       => [strtoupper(self::SENTENCE) . self::CONTRACT],
            'nothing at all'            => [''],
        ];
    }

    /** If the nodes' wording ever changes, this is what is left: the ordinary treatment. */
    #[DataProvider('otherMessages')]
    public function testAnyOtherMessageIsRepeatedAndCharged(string $message): void
    {
        \BccWire::$always = self::says($message);

        $verdict = self::validate();

        self::assertSame([ContractValidationVerdict::EV_PROVIDER_ERROR], $verdict->evidence());
        self::assertCount(12, \BccWire::$urls, 'three questions, four attempts each');
        self::assertSame(3, self::charges());
    }

    /** Nodes behind one address can disagree. One of them knowing the contract is enough. */
    public function testMixedAnswersAreNotReadAsNothingThere(): void
    {
        \BccWire::$queue  = [['code' => 200, 'body' => '{"data":{"count":5}}']];
        \BccWire::$always = self::says(self::SENTENCE . self::CONTRACT);

        $verdict = self::validate();

        self::assertCount(3, \BccWire::$urls);
        self::assertSame(ContractValidationVerdict::UNAVAILABLE, $verdict->state());
        self::assertFalse($verdict->hasEvidence(ContractValidationVerdict::EV_NO_CODE_AT_ADDRESS));
        self::assertSame(0, self::charges());
    }

    /**
     * A member's holder check reads the same as after any failure: unknown,
     * never "owns none". That is what keeps a membership.
     */
    public function testAHolderCheckStaysUnknownAndIsNotCharged(): void
    {
        \BccWire::$always = self::says('some other failure');
        self::assertNull(self::tokensOf(self::fetcher()));
        self::assertSame(1, self::charges());

        \BccWire::reset();
        \BccBreakerStore::reset();
        \BccWire::$always = self::says(self::SENTENCE . self::CONTRACT);
        self::assertNull(self::tokensOf(self::fetcher()));
        self::assertCount(1, \BccWire::$urls);
        self::assertSame(0, self::charges());
        self::assertNull(self::tokensOf(self::fetcher()), 'and no empty answer was kept');
        self::assertCount(2, \BccWire::$urls);
    }

    /** Only the collection check reads "unknown question" as an answer; a holder check repeats it and is charged. */
    public function testAnUnknownQuestionInAHolderCheckIsRepeatedAndCharged(): void
    {
        \BccWire::$always = self::says('Error parsing into type cw20_base::msg::QueryMsg: unknown variant `tokens`, expected one of `balance`');

        self::assertNull(self::tokensOf(self::fetcher()));
        self::assertCount(4, \BccWire::$urls);
        self::assertSame(1, self::charges());
    }

    public function testEveryOtherReaderGetsNothingAndChargesNothing(): void
    {
        \BccWire::$always = self::says(self::SENTENCE . self::CONTRACT);
        $fetcher = self::fetcher();

        self::assertNull($fetcher->fetchTokenMetadata(self::CONTRACT, '1')['name']);
        self::assertNull($fetcher->cw721OwnerOf(self::CONTRACT, '1'));
        self::assertNull($fetcher->fetchContractInfo(self::CONTRACT));
        self::assertNull($fetcher->testCw721ContractInfo(self::CONTRACT));

        self::assertSame([], \BccWire::$sleeps);
        self::assertSame(0, self::charges());
    }

    public function testAQuestionThatIsNotAboutAContractKeepsItsCharge(): void
    {
        \BccWire::$always = self::says(self::SENTENCE . self::CONTRACT);
        (new \ReflectionMethod(CosmosFetcher::class, 'lcdGetResult'))->invoke(self::fetcher(), '/cosmwasm/wasm/v1/code');

        self::assertCount(4, \BccWire::$urls);
        self::assertSame(1, self::charges());
    }

    public function testTheClassifierNeverCallsAMissingContractNotAnNft(): void
    {
        $missing = static fn (string $probe): array => [
            'probe' => $probe, 'ok' => false, 'kind' => CosmwasmClassifier::KIND_NO_CONTRACT, 'excerpt' => '',
        ];
        $refused = ['kind' => CosmwasmClassifier::KIND_QUERY_UNSUPPORTED] + $missing(CosmwasmClassifier::PROBE_NUM_TOKENS);

        foreach ([
            [$missing(CosmwasmClassifier::PROBE_NUM_TOKENS)],
            [$refused, $missing(CosmwasmClassifier::PROBE_CONTRACT_INFO), $missing(CosmwasmClassifier::PROBE_COLLECTION_INFO)],
        ] as $outcomes) {
            $verdict = CosmwasmClassifier::classify($outcomes);
            self::assertSame(CosmwasmClassifier::INCONCLUSIVE, $verdict['classification']);
            self::assertSame('contract_not_found', $verdict['reason']);
        }
        self::assertFalse(CosmwasmClassifier::isNoContractAt(self::SENTENCE, ''));
        self::assertFalse(CosmwasmClassifier::isNoContractAt('address : no such contract: unknown request', ''));
    }
}
