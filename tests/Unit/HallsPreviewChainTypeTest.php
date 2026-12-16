<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Core\Services\HallsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The Hall preview's load path hands the chain's TYPE to the served rule: the
 * same stored row shows a figure or not depending on it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallsPreviewChainTypeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/breaker-real-stubs.php';
        \BccBreakerStore::reset();
        update_option('bcc_onchain_last_success_7', time() - 60, false);

        eval('namespace BCC\Trust\Onchain\Repositories; final class ChainRepository {
            public static function resolveIdAnyState(string $slug): ?int { return 7; }
            public static function getById(int $id): ?object { return $GLOBALS["hall_chain"]; }
        }');
        eval('namespace BCC\Trust\Onchain\Repositories; final class ValidatorRepository {
            public static function getActiveForChain(int $chainId, int $limit = 500, ?string $listedSince = null): array {
                return [(object) ["id" => "1", "moniker" => "Old figure", "status" => "active", "uptime_30d" => "99.90",
                    "uptime_at" => null, "uptime_window_blocks" => null, "uptime_missed_blocks" => null]];
            }
        }');
        eval('namespace BCC\Trust\Onchain\Repositories; final class CollectionRepository {
            public static function listVerifiedByChain(int $chainId, int $limit): array { return []; }
        }');
    }

    /** @return array<string, array{0: ?object, 1: ?string}> */
    public static function chains(): array
    {
        return [
            'a Cosmos chain hides a figure with no measured window' => [(object) ['chain_type' => 'cosmos'], null],
            'another chain shows its stored figure'                 => [(object) ['chain_type' => 'near'], '99.90'],
            'an unknown chain shows none'                           => [null, null],
        ];
    }

    #[DataProvider('chains')]
    public function testThePreviewAppliesTheChainsRule(?object $chain, ?string $expected): void
    {
        $GLOBALS['hall_chain'] = $chain;
        $service = (new \ReflectionClass(HallsService::class))->newInstanceWithoutConstructor();
        $method  = new \ReflectionMethod(HallsService::class, 'loadChainPreview');
        $method->setAccessible(true);

        $preview = $method->invoke($service, 'some-chain');

        self::assertSame($expected, $preview['validators'][0]['uptime_30d']);
    }
}
