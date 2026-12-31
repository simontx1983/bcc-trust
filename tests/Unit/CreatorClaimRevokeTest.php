<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\wallet\BlockchainQueryService;
use BCC\Trust\Onchain\Services\ClaimReverifySweepService;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Onchain\Support\ProviderRequestBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The weekly re-verify ends a creator claim when a different wallet is the
 * collection's creator. The sweep AND ClaimService::revokeClaim() are the real
 * ones; the wallet links, the chain reads and the repository are doubled.
 */
#[CoversClass(ClaimReverifySweepService::class)]
#[CoversClass(ClaimService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CreatorClaimRevokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/claim-revoke-service-stubs.php';
        \ClaimRevokeWorld::reset();
        \ClaimRevokeWorld::$result = [
            'revoked' => true, 'user_id' => 6, 'entity_type' => 'collection',
            'entity_id' => 4, 'claim_role' => 'creator', 'mirror_page_ids' => [77],
            'bound_page_ids' => [77],
        ];
    }

    /** @return array<string, array{string}> */
    public static function creatorChains(): array
    {
        return ['the contract owner' => ['evm'], 'the update authority' => ['solana']];
    }

    #[DataProvider('creatorChains')]
    public function testACreatorClaimEndsWhenAnotherWalletIsTheCreator(string $chainType): void
    {
        $sweep = $this->sweepOver($chainType, stillCreator: false);

        $stats = $sweep->sweep();

        self::assertSame(1, $stats['revoked']);
        self::assertSame([], $stats['skipped_reasons']);
        self::assertSame([41], \ClaimRevokeWorld::$revokeCalls);
        self::assertSame(['no_longer_owner'], $this->auditedReasons());
        self::assertSame([[6, 41, 'Bad Kids', 'no_longer_owner']], $sweep->bells);
    }

    #[DataProvider('creatorChains')]
    public function testACreatorClaimStaysWhileTheWalletIsTheCreator(string $chainType): void
    {
        $sweep = $this->sweepOver($chainType, stillCreator: true);

        $stats = $sweep->sweep();

        self::assertSame(1, $stats['kept']);
        self::assertSame([], \ClaimRevokeWorld::$revokeCalls);
        self::assertSame([], \ClaimRevokeWorld::$audits);
        self::assertSame([], $sweep->bells);
    }

    /** @return list<mixed> */
    private function auditedReasons(): array
    {
        $reasons = [];
        array_walk_recursive(\ClaimRevokeWorld::$audits, static function (mixed $value, int|string $key) use (&$reasons): void {
            if ($key === 'reason') {
                $reasons[] = $value;
            }
        });

        return $reasons;
    }

    private function sweepOver(string $chainType, bool $stillCreator): CreatorClaimSweep
    {
        return new CreatorClaimSweep((object) [
            'id' => '41', 'user_id' => '6', 'entity_type' => 'collection', 'entity_id' => '4',
            'wallet_address' => 'claim-wallet', 'chain_id' => '1', 'claim_role' => 'creator',
            'verification_method' => 'wallet', 'entity_row_id' => '4', 'operator_address' => null,
            'contract_address' => 'collection-contract', 'entity_name' => 'Bad Kids',
            'chain_slug' => 'test-chain', 'chain_type' => $chainType,
        ], $stillCreator);
    }
}

/** The sweep in enforce mode over one claim. revoke() is NOT replaced. */
final class CreatorClaimSweep extends ClaimReverifySweepService
{
    /** @var list<array{int, int, string, string}> */
    public array $bells = [];

    public function __construct(private readonly object $claim, private readonly bool $stillCreator)
    {
    }

    public function enforcing(): bool
    {
        return true;
    }

    protected function acquireLock(): bool
    {
        return true;
    }

    protected function releaseLock(): void
    {
    }

    protected function readCursor(): int
    {
        return 0;
    }

    protected function writeCursor(int $claimId): void
    {
    }

    protected function clearCursor(): void
    {
    }

    protected function newBudget(): ProviderRequestBudget
    {
        return new ProviderRequestBudget(1, 20);
    }

    protected function listClaims(int $afterId, int $limit): array
    {
        return $afterId === 0 ? [$this->claim] : [];
    }

    protected function verifiedWallets(int $userId): array
    {
        return [(object) ['wallet_address' => 'claim-wallet', 'chain_id' => '1']];
    }

    protected function ownerVerdict(string $chainSlug, string $wallet, string $contract): string
    {
        return $this->stillCreator
            ? BlockchainQueryService::OWNER_VERDICT_OWNER
            : BlockchainQueryService::OWNER_VERDICT_NOT_OWNER;
    }

    protected function solanaAuthority(string $chainSlug, string $wallet, string $collectionMint): ?bool
    {
        return $this->stillCreator;
    }

    protected function notify(int $userId, int $claimId, string $entityName, string $reason): void
    {
        $this->bells[] = [$userId, $claimId, $entityName, $reason];
    }
}
