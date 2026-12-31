<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Factories {
    /** The holder check with the REAL EVM driver; only its transport is scripted. */
    final class UnknownStandardFetcherFactory
    {
        public static function has_driver(string $chainType): bool
        {
            return $chainType === 'evm';
        }

        public static function make_for_chain(object $chain): object
        {
            return new \BCC\Trust\Onchain\Fetchers\EvmFetcher($chain);
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Onchain\Factories\FetcherFactory;
    use BCC\Trust\Onchain\Factories\UnknownStandardFetcherFactory;
    use BCC\Trust\Onchain\Services\HoldingsService;
    use BCC\Trust\Onchain\Services\NftGroupGateService;
    use BCC\Trust\Onchain\Support\ApiRetry;
    use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
    use BCC\Trust\Onchain\ValueObjects\GateIdentity;
    use BCC\Trust\Onchain\ValueObjects\JoinResult;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * A collection whose standard is not stored keeps its community, because
     * its holder check asks the contract itself, with the ERC-721 question
     * `balanceOf(address)`. An ERC-1155 contract has no such function: it
     * reverts or answers with nothing, and no usable answer lets nobody in.
     *
     * Real HoldingsService, NftGroupGateService and EvmFetcher. The transfer
     * index is seeded WITH holdings, so a check that read it here would show.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class UnknownStandardHolderGateTest extends TestCase
    {
        private const USER     = 501;
        private const GROUP    = 7001;
        private const LINK     = 4242;
        private const CHAIN    = 1;
        private const WALLET   = '0x1111111111111111111111111111111111111111';
        private const CONTRACT = '0x2222222222222222222222222222222222222222';

        protected function setUp(): void
        {
            parent::setUp();
            class_alias(UnknownStandardFetcherFactory::class, FetcherFactory::class);
            require_once __DIR__ . '/../Stubs/revocation-fail-safe-stubs.php';
            require_once __DIR__ . '/../Stubs/nft-indexer-stubs.php';
            \BccRevokeWorld::reset();
            ApiRetry::reset();

            \BccRevokeWorld::seedChain(self::CHAIN, 'ethereum', 'evm');
            \BccRevokeWorld::$chains[self::CHAIN]->rpc_url = 'https://eth.example/v2/testkey';
            \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::CHAIN, self::WALLET);
            \BccRevokeWorld::$gateConfigs[self::GROUP] = new GatedGroupConfig(self::GROUP, self::CHAIN, self::CONTRACT, 1, 55);
            \BccRevokeWorld::$identities[self::GROUP]  = GateIdentity::resolved(self::CONTRACT, 'ethereum', 'evm', 55);
            \BccRevokeWorld::$index       = [self::LINK => 3];
            \BccRevokeWorld::$checkpoints = [self::CHAIN => (object) ['state' => 'healthy', 'last_run_at' => gmdate('Y-m-d H:i:s', time() - 60)]];
        }

        /** @param array<string, mixed> $member */
        private static function answer(array $member): void
        {
            ApiRetry::$queue[] = ['body' => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1] + $member)];
        }

        /** @return array<string, array{0: array<string, mixed>}> */
        public static function answersOfAnErc1155Contract(): array
        {
            return [
                'it reverts'            => [['error' => ['code' => 3, 'message' => 'execution reverted']]],
                'it answers nothing'    => [['result' => '0x']],
                'it answers half a word' => [['result' => '0x01']],
                'it answers zero'       => [['result' => '0x' . str_repeat('0', 64)]],
            ];
        }

        /** @param array<string, mixed> $answer */
        #[DataProvider('answersOfAnErc1155Contract')]
        public function testAnErc1155ContractWithNoStoredStandardLetsNobodyIn(array $answer): void
        {
            self::answer($answer);
            self::assertFalse(HoldingsService::eligibilityVerdict(self::USER, 'ethereum', self::CONTRACT, 1)->isEligible());

            self::answer($answer);
            $result = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

            self::assertNotSame(JoinResult::CODE_OK, $result->code);
            self::assertSame([], \BccRevokeWorld::$joins);
            self::assertCount(2, ApiRetry::$calls, 'the contract was really asked, both times');
            self::assertStringContainsString('70a08231', ApiRetry::$calls[0]['body']);
        }

        /** The control: the same set-up lets a holder of an ERC-721 token in. */
        public function testAContractThatAnswersLetsItsHolderIn(): void
        {
            self::answer(['result' => '0x' . str_pad('1', 64, '0', STR_PAD_LEFT)]);

            self::assertSame(
                JoinResult::CODE_OK,
                (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code
            );
        }
    }
}
