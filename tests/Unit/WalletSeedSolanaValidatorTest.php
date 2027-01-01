<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\WalletSeedService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Linking a wallet seeds a validator row on Cosmos chains. On Solana it never
 * does: only the index run writes those rows, because the vote account, not
 * the address, says which validator it is.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletSeedSolanaValidatorTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>}> chain type => what was asked and written */
    public static function chains(): array
    {
        return [
            'cosmos' => ['cosmos', ['fetch_validator', 'upsert']],
            'solana' => ['solana', []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('chains')]
    public function testOnlyTheIndexRunWritesASolanaValidator(string $type, array $expected): void
    {
        if (!defined('HOUR_IN_SECONDS')) {
            define('HOUR_IN_SECONDS', 3600);
        }
        $GLOBALS['__seed'] = ['type' => $type, 'calls' => []];
        eval('namespace BCC\Core\DB; final class AdvisoryLock { public static function acquire(string $k, int $t = 0): bool { return true; } public static function release(string $k): void {} }');
        eval('namespace BCC\Trust\Onchain\Repositories;
            final class ChainRepository { public static function getBySlug(string $s): ?object { return (object) ["id" => 7, "chain_type" => $GLOBALS["__seed"]["type"]]; } }
            final class WalletRepository { public static function getForUser(int $u): array { return [(object) ["id" => 70, "wallet_address" => "ADDRESS", "post_id" => 0]]; } }
            final class ValidatorRepository {
                public static function existsForWalletLink(int $id): bool { return false; }
                public static function upsert(array $d, int $id, int $ttl): void { $GLOBALS["__seed"]["calls"][] = "upsert"; }
            }');
        eval('namespace BCC\Trust\Onchain\Factories; final class FetcherFactory {
            public static function has_driver(string $t): bool { return true; }
            public static function make_for_chain(object $c): object { return new class {
                public function supports_feature(string $f): bool { return $f === "validator"; }
                public function fetch_validator(string $a): array { $GLOBALS["__seed"]["calls"][] = "fetch_validator"; return ["operator_address" => $a]; }
            }; }
        }');

        (new \ReflectionMethod(WalletSeedService::class, 'seedEntities'))->invoke(null, 5, 'example', 'address');

        self::assertSame($expected, $GLOBALS['__seed']['calls']);
    }
}
