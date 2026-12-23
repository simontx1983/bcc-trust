<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {
    // Only what WalletLinkWriteService::linkWallet() asks for.
    if (!class_exists(ChainRepository::class, false)) {
        final class ChainRepository
        {
            public static function getBySlug(string $slug): ?object
            {
                return $GLOBALS['__bcc_wcf']['chains'][$slug] ?? null;
            }
        }
    }
    if (!class_exists(WalletRepository::class, false)) {
        final class WalletRepository
        {
            /**
             * @param array<string, mixed> $data
             * @return array{id: int, inserted: bool}
             */
            public static function insertOrFind(array $data): array
            {
                $GLOBALS['__bcc_wcf']['written'][] = $data['wallet_address'];
                return ['id' => 77, 'inserted' => false];
            }

            public static function verify(int $id): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Core\Contracts {
    if (!interface_exists(WalletLinkWriteInterface::class, false)) {
        interface WalletLinkWriteInterface
        {
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function error(string $message, array $context = []): void
            {
                $GLOBALS['__bcc_wcf']['errors'][] = $context;
            }
        }
    }
}

namespace BCC\Trust\Core\Tests\Unit {

    use BCC\Trust\Core\Support\WalletAddressValidator;
    use BCC\Trust\Onchain\Services\WalletLinkWriteService;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * A wallet is linked only in the form of its own chain:
     * WalletAddressValidator::chainForm(), and the one place that writes a
     * link, which holds the rule whatever its caller checked. The routes and
     * the community checks are pinned in WalletSignInVerifyBeforeConsumeTest,
     * AccountWalletConfirmTest, DelegationEligibilityTest and
     * NftRevocationFailSafeTest.
     */
    #[CoversClass(WalletAddressValidator::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class WalletAddressChainFormTest extends TestCase
    {
        private const TAIL = 'qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq';

        /** @return array<string, array{string, string, string|null, string, string}> slug, type, stored prefix, address, form */
        public static function forms(): array
        {
            $own     = 'own';
            $foreign = 'foreign';
            $unknown = 'unknown';
            return [
                'cosmos hub'                  => ['cosmos', 'cosmos', 'cosmos', 'cosmos1' . self::TAIL, $own],
                'injective'                   => ['injective', 'cosmos', 'inj', 'inj1' . self::TAIL, $own],
                'thorchain'                   => ['thorchain', 'thorchain', 'thor', 'thor1' . self::TAIL, $own],
                'a chain with nothing pinned' => ['kujira', 'cosmos', 'kujira', 'kujira1' . self::TAIL, $own],
                'another chain'               => ['cosmos', 'cosmos', 'cosmos', 'osmo1' . self::TAIL, $foreign],
                'another chain on thorchain'  => ['thorchain', 'thorchain', 'thor', 'cosmos1' . self::TAIL, $foreign],
                'an operator address'         => ['cosmos', 'cosmos', 'cosmos', 'cosmosvaloper1' . self::TAIL, $foreign],
                'upper case'                  => ['thorchain', 'thorchain', 'thor', 'THOR1' . strtoupper(self::TAIL), $foreign],
                'no prefix stored'            => ['kujira', 'cosmos', null, 'kujira1' . self::TAIL, $unknown],
                'empty prefix stored'         => ['kujira', 'cosmos', '', 'kujira1' . self::TAIL, $unknown],
                'malformed prefix stored'     => ['kujira', 'cosmos', "kujira\n", 'kujira1' . self::TAIL, $unknown],
                'stored differs from pinned'  => ['cosmos', 'cosmos', 'osmo', 'osmo1' . self::TAIL, $unknown],
                'evm has no such prefix'      => ['ethereum', 'evm', null, '0x' . str_repeat('a', 40), $own],
                'solana has no such prefix'   => ['solana', 'solana', null, str_repeat('A', 44), $own],
                'polkadot has no such prefix' => ['polkadot', 'polkadot', null, str_repeat('1', 47), $own],
            ];
        }

        #[DataProvider('forms')]
        public function testTheFormOfAnAddress(string $slug, string $type, ?string $prefix, string $address, string $form): void
        {
            self::assertSame($form, WalletAddressValidator::chainForm($address, self::chain($slug, $type, $prefix)));
        }

        #[DataProvider('forms')]
        public function testALinkIsWrittenOnlyInTheChainsOwnForm(string $slug, string $type, ?string $prefix, string $address, string $form): void
        {
            $GLOBALS['__bcc_wcf'] = ['chains' => [$slug => self::chain($slug, $type, $prefix)], 'written' => [], 'errors' => []];

            $id = (new WalletLinkWriteService())->linkWallet(5, $slug, $address);

            if ($form === 'own') {
                self::assertSame(77, $id);
                self::assertSame([$address], $GLOBALS['__bcc_wcf']['written']);
                return;
            }
            self::assertSame(0, $id);
            self::assertSame([], $GLOBALS['__bcc_wcf']['written']);
            self::assertCount(1, $GLOBALS['__bcc_wcf']['errors']);
            self::assertStringNotContainsString($address, (string) json_encode($GLOBALS['__bcc_wcf']['errors']), 'the address is not logged');
        }

        private static function chain(string $slug, string $type, ?string $prefix): object
        {
            return (object) ['id' => 9, 'slug' => $slug, 'chain_type' => $type, 'bech32_prefix' => $prefix];
        }
    }
}
