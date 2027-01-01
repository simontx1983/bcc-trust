<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\HoldingsService;
use BCC\Trust\Onchain\Services\NftGroupGateService;
use BCC\Trust\Onchain\Services\NftGroupRevokeService;
use BCC\Trust\Onchain\ValueObjects\EligibilityVerdict;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use BCC\Trust\Onchain\ValueObjects\GateIdentity;
use BCC\Trust\Onchain\ValueObjects\JoinResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PR 7.14 — a member is removed only on complete, trustworthy NOT_OWNED.
 *
 * ── THE TRUTH TABLE UNDER TEST ──────────────────────────────────────────
 *
 *   evidence                                   verdict      join   member
 *   some wallet proves ≥ min                   ELIGIBLE     allow  keep
 *   every wallet: complete read, below min     INELIGIBLE   deny   REVOKE
 *   anything else                              UNKNOWN      503    keep
 *
 * "Anything else" is the whole point of this suite: every case below is a
 * way the pre-PR code manufactured a confident zero out of evidence it never
 * finished collecting — a failed repository read, an inactive or missing
 * chain, a driver that cannot count, a capped or cached list, an index with
 * no history — and every one of them reached `PeepSoGroupWriter::leave()`.
 *
 * ── HOW TO READ A FAILURE ───────────────────────────────────────────────
 * The doubles record every provider call, every removal and every
 * transient write. Where a test asserts "nobody was removed" it also asserts
 * the verdict that caused it, so a green run cannot come from the sweep
 * simply not reaching the member.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NftRevocationFailSafeTest extends TestCase
{
    private const USER     = 501;
    private const OWNER    = 900;
    private const GROUP    = 7001;

    private const COSMOS_CHAIN    = 8;
    private const COSMOS_WALLET   = 'cosmos1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq';
    private const COSMOS_CONTRACT = 'cosmos12gsv9tmjhhg86wg9fnd9cnju28jx3fxva9cn8dh9meketkfxxajqmg3exz';

    private const EVM_CHAIN    = 1;
    private const EVM_WALLET   = '0x1111111111111111111111111111111111111111';
    private const EVM_CONTRACT = '0x2222222222222222222222222222222222222222';

    private const SOL_CHAIN      = 20;
    private const SOL_WALLET     = 'Egez6QLbs5fSLi6H2cgw22uDva7EWhnk4BSqGk7HcRxq';
    private const SOL_COLLECTION = 'FursjsPvEDmMgMr2jbR9foRAxQ2JsSSeByE6k1PPsdaQ';

    private const LINK = 4242;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/revocation-fail-safe-stubs.php';
        \BccRevokeWorld::reset();
        \BCC\Core\Log\Logger::reset();
        \BCC\Core\DB\AdvisoryLock::reset();

        \BccRevokeWorld::seedChain(self::COSMOS_CHAIN, 'cosmos', 'cosmos');
        \BccRevokeWorld::seedChain(self::EVM_CHAIN, 'ethereum', 'evm');
        \BccRevokeWorld::seedChain(self::SOL_CHAIN, 'solana', 'solana');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function verdict(string $slug, string $contract, int $min = 1): EligibilityVerdict
    {
        return HoldingsService::eligibilityVerdict(self::USER, $slug, $contract, $min);
    }

    private function linkCosmos(int $link = self::LINK, string $address = self::COSMOS_WALLET): void
    {
        \BccRevokeWorld::linkWallet(self::USER, $link, self::COSMOS_CHAIN, $address);
    }

    private function answer(string $wallet, string $contract, string $kind, int $n = 0): void
    {
        \BccRevokeWorld::$answers[$wallet . '|' . $contract] = [$kind, $n];
    }

    private function assertUnknownBecause(string $reason, EligibilityVerdict $v): void
    {
        self::assertTrue($v->isUnknown(), 'expected UNKNOWN, got ' . $v->outcome);
        self::assertSame($reason, $v->reason);
    }

    /** @param array<string, mixed> $extra */
    private function cachedList(string $contract, array $extra): void
    {
        \BccRevokeWorld::$transients['bcc_holdings_w_' . self::LINK] = array_merge([
            'items'     => [['contract_address' => $contract, 'token_id' => '1']],
            'truncated' => false,
            'complete'  => true,
        ], $extra);
    }

    private function gate(string $slug, int $chainId, string $contract, int $min = 1, ?int $groupId = null): int
    {
        $gid = $groupId ?? self::GROUP;
        \BccRevokeWorld::$gateConfigs[$gid] = new GatedGroupConfig($gid, $chainId, $contract, $min, 55);
        $family = (string) \BccRevokeWorld::$chains[$chainId]->chain_type;
        \BccRevokeWorld::$identities[$gid] = GateIdentity::resolved($contract, $slug, $family, 55);

        return $gid;
    }

    /** @return object */
    private function member(int $userId, string $role = 'member')
    {
        return (object) ['user_id' => $userId, 'role' => $role];
    }

    private function fetchWalletHoldings(int $link, string $address, object $chain): ?array
    {
        $m = new \ReflectionMethod(HoldingsService::class, 'fetchWalletHoldings');
        $m->setAccessible(true);

        /** @var array<string, mixed>|null $r */
        $r = $m->invoke(null, $link, $address, $chain, false);

        return $r;
    }

    // ════════════════════════════════════════════════════════════════════
    // 1. Repository and configuration failures → UNKNOWN, never INELIGIBLE
    // ════════════════════════════════════════════════════════════════════

    public function testAWalletReadFailureIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();
        \BccRevokeWorld::$failWalletRead = true;

        $this->assertUnknownBecause('repository_read_failed', $this->verdict('cosmos', self::COSMOS_CONTRACT));
        self::assertSame(0, \BccRevokeWorld::providerCalls());
    }

    public function testAChainReadFailureIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();
        \BccRevokeWorld::$failChainRead = true;

        $this->assertUnknownBecause('chain_unavailable', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testAMissingChainIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();

        $this->assertUnknownBecause('chain_unavailable', $this->verdict('no-such-chain', self::COSMOS_CONTRACT));
    }

    public function testAnInactiveChainIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();
        \BccRevokeWorld::$chains[self::COSMOS_CHAIN]->is_active = 0;

        $this->assertUnknownBecause('chain_unavailable', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testAMissingDriverIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();
        \BccRevokeWorld::$drivers['cosmos'] = false;

        $this->assertUnknownBecause('holdings_driver_unsupported', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testADriverThatCannotCountHoldingsIsUnknownNotIneligible(): void
    {
        $this->linkCosmos();
        \BccRevokeWorld::$features['cosmos'] = ['validator'];

        $this->assertUnknownBecause('holdings_driver_unsupported', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testATokenStandardReadFailureIsUnknown(): void
    {
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::EVM_CHAIN, self::EVM_WALLET);
        \BccRevokeWorld::$failTokenStandardRead = true;
        $this->answer(self::EVM_WALLET, self::EVM_CONTRACT, 'exact', 0);

        $this->assertUnknownBecause('repository_read_failed', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testAProviderExceptionIsUnknown(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'throw');

        $this->assertUnknownBecause('provider_unavailable', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testAProviderThatCouldNotAnswerIsUnknown(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'unknown');

        $this->assertUnknownBecause('provider_unavailable', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testASuccessfullyReadEmptyWalletListIsStillIneligible(): void
    {
        // Control: the member genuinely has no wallet on this chain. That is
        // a complete answer, not a failure — the gate cannot be satisfied.
        $v = $this->verdict('cosmos', self::COSMOS_CONTRACT);

        self::assertTrue($v->isIneligible());
        self::assertSame('', $v->reason);
    }

    public function testACompleteProviderZeroIsStillIneligible(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        $v = $this->verdict('cosmos', self::COSMOS_CONTRACT);

        self::assertTrue($v->isIneligible());
        self::assertSame(0, $v->bestKnownBalance);
    }

    public function testACompleteProviderPositiveIsEligible(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 2);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT, 2)->isEligible());
    }

    /** This chain has no account in another chain's form: the member's other wallets decide. */
    public function testAWalletInAnotherChainsFormIsLeftOut(): void
    {
        $foreign = 'osmo1zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz';
        $this->linkCosmos(self::LINK, $foreign);
        $this->answer($foreign, self::COSMOS_CONTRACT, 'unknown');
        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isIneligible(), 'no wallet this chain knows');

        $this->linkCosmos(self::LINK + 1, self::COSMOS_WALLET);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isIneligible(), 'the other wallet decides');

        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
    }

    public function testNoWalletIsLeftOutWhileTheChainsPrefixIsNotKnown(): void
    {
        \BccRevokeWorld::$chains[self::COSMOS_CHAIN]->bech32_prefix = '';
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'unknown');

        $this->assertUnknownBecause('provider_unavailable', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testOneUnknownWalletBlocksIneligibleButOnePositiveWins(): void
    {
        $this->linkCosmos(self::LINK, self::COSMOS_WALLET);
        $other = 'cosmos1zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz';
        $this->linkCosmos(self::LINK + 1, $other);

        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        $this->answer($other, self::COSMOS_CONTRACT, 'unknown');
        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isUnknown(), 'a zero plus an unknown is not a complete zero');

        \BccRevokeWorld::reset();
        $this->setUp();
        $this->linkCosmos(self::LINK, self::COSMOS_WALLET);
        $this->linkCosmos(self::LINK + 1, $other);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'unknown');
        $this->answer($other, self::COSMOS_CONTRACT, 'exact', 1);
        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible(), 'proof in one wallet settles it');
    }

    // ════════════════════════════════════════════════════════════════════
    // 2. Incomplete evidence never proves a shortfall
    // ════════════════════════════════════════════════════════════════════

    public function testACappedCountBelowTheThresholdIsUnknown(): void
    {
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::SOL_CHAIN, self::SOL_WALLET);
        $this->answer(self::SOL_WALLET, self::SOL_COLLECTION, 'atLeast', 0);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('solana', self::SOL_COLLECTION));
    }

    public function testACappedCountAboveTheThresholdStillProvesOwnership(): void
    {
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::SOL_CHAIN, self::SOL_WALLET);
        $this->answer(self::SOL_WALLET, self::SOL_COLLECTION, 'atLeast', 3);

        self::assertTrue($this->verdict('solana', self::SOL_COLLECTION, 2)->isEligible());
    }

    public function testACappedCountBetweenOneAndTheThresholdIsUnknown(): void
    {
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::SOL_CHAIN, self::SOL_WALLET);
        $this->answer(self::SOL_WALLET, self::SOL_COLLECTION, 'atLeast', 1);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('solana', self::SOL_COLLECTION, 2));
    }

    public function testAnIntegerFromADriverThatNeverVouchedForCompletenessCannotProveZero(): void
    {
        \BccRevokeWorld::$legacyFetcher = true;
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('cosmos', self::COSMOS_CONTRACT));
    }

    public function testAPositiveIntegerFromSuchADriverStillProvesOwnership(): void
    {
        \BccRevokeWorld::$legacyFetcher = true;
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 2);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
    }

    // ── EVM ERC-721: the picker's empty "complete" list ──────────────────

    public function testADriverWithoutAHoldingsListNeverCachesACompleteEmptyWalk(): void
    {
        $walk = $this->fetchWalletHoldings(self::LINK, self::EVM_WALLET, \BccRevokeWorld::$chains[self::EVM_CHAIN]);

        self::assertIsArray($walk);
        self::assertSame([], $walk['items']);
        self::assertFalse($walk['complete'], 'a driver that cannot enumerate has not read an empty wallet');
        self::assertNotContains('bcc_holdings_w_' . self::LINK, \BccRevokeWorld::$transientWrites, 'nothing may be cached');
    }

    public function testAnEmptyCachedListNeverStopsTheDirectBalanceOfCheck(): void
    {
        // Exactly what the pre-PR picker wrote for every EVM wallet.
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::EVM_CHAIN, self::EVM_WALLET);
        \BccRevokeWorld::$transients['bcc_holdings_w_' . self::LINK] = ['items' => [], 'truncated' => false, 'complete' => true];
        $this->answer(self::EVM_WALLET, self::EVM_CONTRACT, 'exact', 1);

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isEligible());
        self::assertContains('count_holdings_evidence:' . self::EVM_WALLET . '|' . self::EVM_CONTRACT, \BccRevokeWorld::$fetcherCalls);
    }

    public function testADecisiveDirectZeroStillRevokesAfterAnEmptyCache(): void
    {
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::EVM_CHAIN, self::EVM_WALLET);
        \BccRevokeWorld::$transients['bcc_holdings_w_' . self::LINK] = ['items' => [], 'truncated' => false, 'complete' => true];
        $this->answer(self::EVM_WALLET, self::EVM_CONTRACT, 'exact', 0);

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isIneligible());
    }

    public function testACompleteCachedListOutsideItsCoverageCannotDenyACosmosHolder(): void
    {
        // A Cosmos walk only covers the top verified collections. The target
        // is not in it; the chain says the wallet holds one.
        $this->linkCosmos();
        \BccRevokeWorld::$transients['bcc_holdings_w_' . self::LINK] = [
            'items'             => [['contract_address' => 'cosmos1somethingelse', 'token_id' => '9']],
            'truncated'         => false,
            'complete'          => true,
            'observed_at'       => time(),
            'served_from_cache' => false,
        ];
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
    }

    // ── Safeguard 1: cached positive evidence has a bounded lifetime ─────

    public function testAFreshCachedPositiveNeedsNoProviderCall(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
        self::assertSame(0, \BccRevokeWorld::providerCalls(), 'a recent, first-hand positive is enough');
    }

    public function testACachedPositiveOlderThanADayIsReVerified(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 86401, 'served_from_cache' => false]);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isIneligible(), 'the NFT was sold; a day-old positive must not keep it');
        self::assertSame(1, \BccRevokeWorld::providerCalls());
    }

    public function testACachedPositiveWithNoObservationTimeIsReVerified(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, []); // a pre-PR payload
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isIneligible());
        self::assertSame(1, \BccRevokeWorld::providerCalls());
    }

    public function testACachedPositiveBuiltFromCachedPagesIsReVerified(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 60, 'served_from_cache' => true]);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isIneligible(), 'its pages could already have been a day old');
        self::assertSame(1, \BccRevokeWorld::providerCalls());
    }

    // ── F-278: a cached positive older than a recorded loss (revoke only) ─

    private function revokeVerdict(string $slug, string $contract): EligibilityVerdict
    {
        return HoldingsService::eligibilityVerdict(
            self::USER,
            $slug,
            $contract,
            1,
            HoldingsService::verificationBudget(HoldingsService::SURFACE_REVOKE),
            false,
            true
        );
    }

    public function testOnTheRevokeSurfaceACachedPositiveOlderThanALossIsReVerified(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);
        \BccRevokeWorld::$losses[self::LINK] = time() - 60; // sold after the walk
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertTrue($this->revokeVerdict('cosmos', self::COSMOS_CONTRACT)->isIneligible(), 'the cached positive predates the sale');
        self::assertSame(1, \BccRevokeWorld::providerCalls());
    }

    public function testOnTheRevokeSurfaceACachedPositiveObservedAfterTheLossIsStillTrusted(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);
        \BccRevokeWorld::$losses[self::LINK] = time() - 7200; // an older sale, bought back since

        self::assertTrue($this->revokeVerdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
        self::assertSame(0, \BccRevokeWorld::providerCalls());
    }

    public function testAFailedLossReadSendsTheRevokeCheckToTheProviderNeverToANegative(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);
        \BccRevokeWorld::$failLossRead = true;
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);

        self::assertTrue($this->revokeVerdict('cosmos', self::COSMOS_CONTRACT)->isEligible(), 'a failed read is never a negative');
        self::assertSame(1, \BccRevokeWorld::providerCalls(), 'the cached positive was not trusted');
    }

    public function testOtherSurfacesNeverReadTheLossTime(): void
    {
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);
        \BccRevokeWorld::$losses[self::LINK] = time() - 60;

        self::assertTrue($this->verdict('cosmos', self::COSMOS_CONTRACT)->isEligible());
        self::assertSame([], \BccRevokeWorld::$lossReads);
        self::assertSame(0, \BccRevokeWorld::providerCalls());
    }

    public function testTheSweepRemovesASellerWhoseCachedPositivePredatesTheLoss(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->cachedList(self::COSMOS_CONTRACT, ['observed_at' => time() - 3600, 'served_from_cache' => false]);
        \BccRevokeWorld::$losses[self::LINK] = time() - 60;
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame(1, $stats['revoked']);
        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
    }

    // ── F-278: the group walk is a keyset, with no 500-group ceiling ─────

    public function testTheSweepReachesHolderGroupsPastTheFirst500(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        for ($gid = 1; $gid <= 600; $gid++) {
            $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT, 1, $gid);
        }
        \BccRevokeWorld::$members[600] = [$this->member(self::USER)];

        $first = (new NftGroupRevokeService())->sweep();
        self::assertSame(0, $first['revoked'], 'one tick visits at most SWEEP_GROUP_BUDGET groups');
        self::assertSame(['group_id' => NftGroupRevokeService::SWEEP_GROUP_BUDGET + 1, 'offset' => 0], \BccRevokeWorld::$options['bcc_gated_group_revoke_cursor']);

        $second = (new NftGroupRevokeService())->sweep();
        self::assertSame(1, $second['revoked'], 'the 600th holder group is reached');
        self::assertSame(['600:' . self::USER], \BccRevokeWorld::$leaves);
    }

    public function testARemovedCursorGroupResumesAtTheNextGroupNotTheFirst(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        foreach ([1, 2, 4] as $gid) {
            $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT, 1, $gid);
            \BccRevokeWorld::$members[$gid] = [$this->member(self::USER)];
        }
        // The saved cursor points into group 3, which no longer exists.
        \BccRevokeWorld::$options['bcc_gated_group_revoke_cursor'] = ['group_id' => 3, 'offset' => 2];

        (new NftGroupRevokeService())->sweep();

        self::assertSame(['4:' . self::USER, '1:' . self::USER, '2:' . self::USER], \BccRevokeWorld::$leaves, 'resumes at group 4 from its top, then wraps');
        self::assertSame(['group_id' => 4, 'offset' => 0], \BccRevokeWorld::$options['bcc_gated_group_revoke_cursor'], 'a full rotation hands the next tick back to where it started');
    }

    // ── EVM ERC-1155: the transfer index has no history ──────────────────

    private function erc1155(int $link = self::LINK): void
    {
        \BccRevokeWorld::linkWallet(self::USER, $link, self::EVM_CHAIN, self::EVM_WALLET);
        \BccRevokeWorld::$tokenStandards[self::EVM_CHAIN . '|' . self::EVM_CONTRACT] = 'ERC-1155';
    }

    private function checkpoint(string $state, int $ageSeconds): void
    {
        \BccRevokeWorld::$checkpoints[self::EVM_CHAIN] = (object) [
            'state'       => $state,
            'last_run_at' => gmdate('Y-m-d H:i:s', time() - $ageSeconds),
        ];
    }

    public function testAnAbsentIndexRowIsNotProofOfNonOwnership(): void
    {
        // The wallet held the token before it was linked; the index began at
        // chain head and has no backfill. Absence proves nothing.
        $this->erc1155();
        $this->checkpoint('healthy', 60);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testARelinkedWalletDoesNotInheritAConfidentZero(): void
    {
        // Unlink deleted the old link's rows; relink minted a new id.
        $this->erc1155(self::LINK + 1);
        \BccRevokeWorld::$index = [self::LINK => 3];
        $this->checkpoint('healthy', 60);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testAnIndexReadFailureIsUnknown(): void
    {
        $this->erc1155();
        $this->checkpoint('healthy', 60);
        \BccRevokeWorld::$failIndexRead = true;

        $this->assertUnknownBecause('repository_read_failed', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testFreshPositiveIndexEvidenceProvesOwnership(): void
    {
        $this->erc1155();
        \BccRevokeWorld::$index = [self::LINK => 2];
        $this->checkpoint('healthy', 60);

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isEligible());
    }

    public function testPositiveIndexEvidenceFromAStaleIndexerIsUnknown(): void
    {
        $this->erc1155();
        \BccRevokeWorld::$index = [self::LINK => 2];
        $this->checkpoint('healthy', 2 * 86400);

        $this->assertUnknownBecause('evidence_stale', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testPositiveIndexEvidenceFromADisabledIndexerIsUnknown(): void
    {
        $this->erc1155();
        \BccRevokeWorld::$index = [self::LINK => 2];
        $this->checkpoint('disabled', 60);

        $this->assertUnknownBecause('evidence_stale', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    // ── F-278: ERC-1155, the index's zero is checked with the provider ───

    /** A wallet whose index row for the contract is a balance-0 tombstone. */
    private function erc1155ZeroInIndex(): void
    {
        $this->erc1155();
        $this->checkpoint('healthy', 60);
        \BccRevokeWorld::$erc1155Capable = true;
    }

    private function erc1155Answer(string $kind, int $n = 0): void
    {
        \BccRevokeWorld::$erc1155Answers[self::EVM_WALLET . '|' . self::EVM_CONTRACT] = [$kind, $n];
    }

    public function testAnErc1155SellerTheProviderShowsHoldingNoneIsIneligible(): void
    {
        // (a) sold their only token.
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('exact', 0);

        $verdict = $this->verdict('ethereum', self::EVM_CONTRACT);
        self::assertTrue($verdict->isIneligible());
        self::assertTrue($verdict->mayLag, 'read from the provider\'s own index, so the sweep waits for a second zero');
        self::assertContains('count_erc1155_holdings:' . self::EVM_WALLET . '|' . self::EVM_CONTRACT, \BccRevokeWorld::$fetcherCalls);
    }

    public function testAPreLinkHolderWhoSentSomeAwayIsKept(): void
    {
        // (b) held 3 of token #5 before linking, sent 1: the index clamps to 0,
        // the provider still sees token #5.
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('atLeast', 1);

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isEligible());
    }

    public function testAHolderOfAnotherTokenIdFromBeforeLinkingIsKept(): void
    {
        // (c) holds #5 from before linking, sent #7 away.
        $this->erc1155ZeroInIndex();
        \BccRevokeWorld::$index = []; // nothing visible: #7's row is a tombstone
        $this->erc1155Answer('atLeast', 1);

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isEligible());
    }

    public function testAProviderLowerBoundBelowAHigherMinimumIsUnknownNotIneligible(): void
    {
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('atLeast', 1);

        $this->assertUnknownBecause('evidence_incomplete', $this->verdict('ethereum', self::EVM_CONTRACT, 2));
    }

    public function testNoProviderAnswerIsUnknownNeverAZero(): void
    {
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('null');

        $this->assertUnknownBecause('provider_unavailable', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testAThrowingProviderIsUnknown(): void
    {
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('throw');

        $this->assertUnknownBecause('provider_unavailable', $this->verdict('ethereum', self::EVM_CONTRACT));
    }

    public function testTheProviderReadIsChargedToTheBudgetBeforeAsking(): void
    {
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer('exact', 0);

        $verdict = HoldingsService::eligibilityVerdict(
            self::USER,
            'ethereum',
            self::EVM_CONTRACT,
            1,
            new \BCC\Trust\Onchain\Support\ProviderRequestBudget(0, 10)
        );

        $this->assertUnknownBecause('verification_budget_exhausted', $verdict);
        self::assertSame(0, \BccRevokeWorld::providerCalls() + count(array_filter(
            \BccRevokeWorld::$fetcherCalls,
            static fn (string $c): bool => str_starts_with($c, 'count_erc1155_holdings')
        )), 'nothing is asked without budget');
    }

    public function testAPositiveIndexNeverAsksTheProvider(): void
    {
        $this->erc1155ZeroInIndex();
        \BccRevokeWorld::$index = [self::LINK => 2];

        self::assertTrue($this->verdict('ethereum', self::EVM_CONTRACT)->isEligible());
        self::assertSame([], array_values(array_filter(
            \BccRevokeWorld::$fetcherCalls,
            static fn (string $c): bool => str_starts_with($c, 'count_erc1155_holdings')
        )));
    }

    public function testTheSweepRemovesAnErc1155SellerAndKeepsPreLinkHolders(): void
    {
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT);
        \BccRevokeWorld::$tokenStandards[self::EVM_CHAIN . '|' . self::EVM_CONTRACT] = 'ERC-1155';
        $this->checkpoint('healthy', 60);
        \BccRevokeWorld::$erc1155Capable = true;

        $seller = '0x' . str_repeat('a', 40);
        $keeper = '0x' . str_repeat('b', 40);
        \BccRevokeWorld::linkWallet(self::USER, self::LINK, self::EVM_CHAIN, $seller);
        \BccRevokeWorld::linkWallet(self::USER + 1, self::LINK + 1, self::EVM_CHAIN, $keeper);
        \BccRevokeWorld::$erc1155Answers[$seller . '|' . self::EVM_CONTRACT] = ['exact', 0];
        \BccRevokeWorld::$erc1155Answers[$keeper . '|' . self::EVM_CONTRACT] = ['atLeast', 1];
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::USER), $this->member(self::USER + 1)];

        $first = $this->clocked()->sweep();
        self::assertSame([], \BccRevokeWorld::$leaves, 'one provider zero removes nobody');
        self::assertSame(1, $first['awaiting_second_zero']);

        $this->now += NftGroupRevokeService::SECOND_ZERO_AFTER;
        $stats = $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves, 'only the seller is removed');
        self::assertSame(1, $stats['revoked']);
    }

    // ── F-278 review INFO 1: a provider zero needs a second one ──────────

    private const PAIR = self::GROUP . ':' . self::USER;

    private int $now = 1_800_000_000;

    private function clocked(): NftGroupRevokeService
    {
        return new NftGroupRevokeService(null, fn (): int => $this->now);
    }

    /** An ERC-1155 holder group; the member's index row is a tombstone and the provider answers. */
    private function erc1155Member(string $kind, int $n = 0, int $min = 1): void
    {
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT, $min);
        $this->erc1155ZeroInIndex();
        $this->erc1155Answer($kind, $n);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];
    }

    /** @return array<string, mixed> */
    private function firstZeros(): array
    {
        $raw = \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] ?? [];

        return is_array($raw) ? $raw : [];
    }

    /** @return list<array{0: int, 1: string, 2: array<int, mixed>}> */
    private function recheckBookings(): array
    {
        return array_values(array_filter(
            $GLOBALS['__bcc_sched'] ?? [],
            static fn (array $e): bool => $e[1] === NftGroupRevokeService::RECHECK_HOOK
        ));
    }

    public function testNoZeroFromAnySourceButTheErc1155ProviderIsMarkedAsLagging(): void
    {
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::linkWallet(self::USER, self::LINK + 1, self::EVM_CHAIN, self::EVM_WALLET);
        $this->answer(self::EVM_WALLET, self::EVM_CONTRACT, 'exact', 0);
        \BccRevokeWorld::linkWallet(self::USER, self::LINK + 2, self::SOL_CHAIN, self::SOL_WALLET);
        $this->answer(self::SOL_WALLET, self::SOL_COLLECTION, 'exact', 0);

        foreach ([
            'cosmos' => $this->verdict('cosmos', self::COSMOS_CONTRACT),
            'evm balanceOf' => $this->verdict('ethereum', self::EVM_CONTRACT),
            'solana' => $this->verdict('solana', self::SOL_COLLECTION),
        ] as $source => $verdict) {
            self::assertTrue($verdict->isIneligible(), $source);
            self::assertFalse($verdict->mayLag, $source . ': removal on the first zero is unchanged');
        }

        \BccRevokeWorld::$wallets = [];
        $noWallet = $this->verdict('cosmos', self::COSMOS_CONTRACT);
        self::assertTrue($noWallet->isIneligible());
        self::assertFalse($noWallet->mayLag, 'no linked wallet is our own record, not a lagging read');
    }

    public function testAFirstProviderZeroKeepsTheMemberAndBooksTheSecondLook(): void
    {
        $this->erc1155Member('exact', 0);

        $stats = $this->clocked()->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves);
        self::assertSame(0, $stats['revoked']);
        self::assertSame(1, $stats['awaiting_second_zero']);
        self::assertSame(0, $stats['skipped_unknown'], 'a decided zero, not an unknown');
        self::assertSame([self::PAIR => $this->now], $this->firstZeros());
        self::assertSame(
            [[$this->now + NftGroupRevokeService::SECOND_ZERO_AFTER, NftGroupRevokeService::RECHECK_HOOK, [self::USER, self::GROUP]]],
            $this->recheckBookings(),
            'the second look does not wait for the member\'s turn in the sweep'
        );
    }

    public function testASecondProviderZeroSixHoursLaterRemovesTheMember(): void
    {
        $this->erc1155Member('exact', 0);
        $this->clocked()->sweep();

        $this->now += NftGroupRevokeService::SECOND_ZERO_AFTER;
        $stats = $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
        self::assertSame(1, $stats['revoked']);
        self::assertSame(0, $stats['awaiting_second_zero']);
        self::assertSame([], $this->firstZeros(), 'a confirmed removal forgets the first zero');
    }

    public function testASecondZeroTooSoonKeepsTheMemberAndDoesNotMoveTheFirst(): void
    {
        $this->erc1155Member('exact', 0);
        $first = $this->now;
        $this->clocked()->sweep();

        $this->now = $first + NftGroupRevokeService::SECOND_ZERO_AFTER - 1;
        $stats = $this->clocked()->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves, 'one second short of the window');
        self::assertSame(1, $stats['awaiting_second_zero']);
        self::assertSame([self::PAIR => $first], $this->firstZeros(), 'the first zero keeps its time');
        self::assertCount(1, $this->recheckBookings(), 'the pending second look is not booked twice');

        $this->now = $first + NftGroupRevokeService::SECOND_ZERO_AFTER;
        $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves, 'measured from the FIRST zero');
    }

    public function testAHoldingBetweenTheZerosStartsOver(): void
    {
        $this->erc1155Member('exact', 0);
        $this->clocked()->sweep();

        $this->now += 3600;
        $this->erc1155Answer('atLeast', 1);
        $this->clocked()->sweep();
        self::assertSame([], $this->firstZeros(), 'proof of a holding ends the run of zeros');

        $this->now += NftGroupRevokeService::SECOND_ZERO_AFTER;
        $this->erc1155Answer('exact', 0);
        $stats = $this->clocked()->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves, 'a zero after a holding is a FIRST zero again');
        self::assertSame(1, $stats['awaiting_second_zero']);
        self::assertSame([self::PAIR => $this->now], $this->firstZeros());
    }

    public function testANonZeroBelowAHigherMinimumAlsoStartsOver(): void
    {
        $this->erc1155Member('exact', 0, 2);
        $this->clocked()->sweep();

        $this->now += 3600;
        $this->erc1155Answer('atLeast', 1);
        $stats = $this->clocked()->sweep();

        self::assertSame(1, $stats['skipped_unknown'], 'one token under a two-token gate decides nothing');
        self::assertSame([], $this->firstZeros(), 'but it is not a zero, so the zeros were not consecutive');
    }

    public function testAnUnknownBetweenTheZerosNeitherConfirmsNorClears(): void
    {
        $this->erc1155Member('exact', 0);
        $first = $this->now;
        $this->clocked()->sweep();

        $this->now += 3600;
        $this->erc1155Answer('null');
        $this->clocked()->sweep();
        self::assertSame([self::PAIR => $first], $this->firstZeros(), 'no answer is no holding seen');

        $this->now = $first + NftGroupRevokeService::SECOND_ZERO_AFTER;
        $this->erc1155Answer('exact', 0);
        $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
    }

    public function testAFirstZeroOlderThanTheMaximumAgeStartsOver(): void
    {
        $this->erc1155Member('exact', 0);
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = [
            self::PAIR => $this->now - NftGroupRevokeService::FIRST_ZERO_MAX_AGE - 1,
        ];

        $stats = $this->clocked()->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves, 'a forgotten first zero does not confirm anything');
        self::assertSame(1, $stats['awaiting_second_zero']);
        self::assertSame([self::PAIR => $this->now], $this->firstZeros());
    }

    public function testAFirstZeroAtTheMaximumAgeStillConfirms(): void
    {
        $this->erc1155Member('exact', 0);
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = [
            self::PAIR => $this->now - NftGroupRevokeService::FIRST_ZERO_MAX_AGE,
        ];

        $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
    }

    public function testFirstZerosAreKeptPerMemberAndGroup(): void
    {
        $this->erc1155Member('exact', 0);
        $other = '0x' . str_repeat('c', 40);
        \BccRevokeWorld::linkWallet(self::USER + 1, self::LINK + 1, self::EVM_CHAIN, $other);
        \BccRevokeWorld::$erc1155Answers[$other . '|' . self::EVM_CONTRACT] = ['exact', 0];
        \BccRevokeWorld::$members[self::GROUP][] = $this->member(self::USER + 1);
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = [
            self::GROUP . ':' . (self::USER + 1) => $this->now - NftGroupRevokeService::SECOND_ZERO_AFTER,
            (self::GROUP + 1) . ':' . self::USER => $this->now - NftGroupRevokeService::SECOND_ZERO_AFTER,
        ];

        $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . (self::USER + 1)], \BccRevokeWorld::$leaves, 'another group\'s first zero confirms nothing here');
        self::assertSame([
            self::PAIR => $this->now,
            (self::GROUP + 1) . ':' . self::USER => $this->now - NftGroupRevokeService::SECOND_ZERO_AFTER,
        ], $this->firstZeros());
    }

    public function testAnyOtherRemovalForgetsAFirstZero(): void
    {
        $this->erc1155Member('exact', 0);
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = [self::PAIR => $this->now - 60];
        \BccRevokeWorld::$wallets = []; // every wallet unlinked: our own record

        $stats = $this->clocked()->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves, 'no wallet still removes at once');
        self::assertSame(1, $stats['revoked']);
        self::assertSame([], $this->firstZeros());
    }

    public function testTheRecheckWaitsForASecondZeroToo(): void
    {
        $this->erc1155Member('exact', 0);
        $service = $this->clocked();

        self::assertSame('awaiting_second_zero', $service->recheckMember(self::USER, self::GROUP));
        self::assertSame([], \BccRevokeWorld::$leaves);
        self::assertCount(1, $this->recheckBookings());

        $this->now += NftGroupRevokeService::SECOND_ZERO_AFTER;

        self::assertSame('revoked', $service->recheckMember(self::USER, self::GROUP));
        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
        self::assertSame([], $this->firstZeros());
    }

    public function testTheRecheckClearsAFirstZeroOnAHolding(): void
    {
        $this->erc1155Member('atLeast', 1);
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = [self::PAIR => $this->now - 60];

        self::assertSame('kept', $this->clocked()->recheckMember(self::USER, self::GROUP));
        self::assertSame([], $this->firstZeros());
    }

    public function testAPendingHoldingLostRecheckStandsInForTheBooking(): void
    {
        // A +60 s re-check from the indexer is already queued for this pair:
        // it will see the zero and book the second look itself.
        $this->erc1155Member('exact', 0);
        $GLOBALS['__bcc_sched'] = [[$this->now + 60, NftGroupRevokeService::RECHECK_HOOK, [self::USER, self::GROUP]]];

        $this->clocked()->sweep();

        self::assertCount(1, $this->recheckBookings(), 'one pending re-check per (member, group)');
    }

    public function testFirstZerosAreBoundedNewestFirst(): void
    {
        $this->erc1155Member('exact', 0);
        $stored = [];
        for ($i = 1; $i <= 1000; $i++) {
            $stored['9:' . $i] = $this->now - 3600 - $i;
        }
        \BccRevokeWorld::$options['bcc_gated_group_first_zeros'] = $stored;

        $this->clocked()->sweep();

        $kept = $this->firstZeros();
        self::assertCount(1000, $kept);
        self::assertSame($this->now, $kept[self::PAIR] ?? null, 'the newest first zero is kept');
        self::assertArrayNotHasKey('9:1000', $kept, 'the oldest is dropped');
    }

    public function testABookingMadeAgainIsStillTimedFromTheFirstZero(): void
    {
        $this->erc1155Member('exact', 0);
        $first = $this->now;
        $this->clocked()->sweep();
        $GLOBALS['__bcc_sched'] = []; // the booked look ran and could not get the lock

        $this->now += 3600;
        $this->clocked()->sweep();

        self::assertSame(
            [[$first + NftGroupRevokeService::SECOND_ZERO_AFTER, NftGroupRevokeService::RECHECK_HOOK, [self::USER, self::GROUP]]],
            $this->recheckBookings()
        );
    }

    public function testMembersKeptOnAFirstZeroAreNeitherSkippedNorRevisited(): void
    {
        // 150 members across two pages of 100, every one a first provider
        // zero. A kept member is still listed, so the offset must pass them.
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 1000;
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT);
        \BccRevokeWorld::$tokenStandards[self::EVM_CHAIN . '|' . self::EVM_CONTRACT] = 'ERC-1155';
        $this->checkpoint('healthy', 60);
        \BccRevokeWorld::$erc1155Capable = true;
        $rows = [$this->member(self::OWNER, 'member_owner')];
        for ($i = 0; $i < 150; $i++) {
            $wallet = '0x' . str_pad(dechex(4096 + $i), 40, '0', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER + $i, self::LINK + $i, self::EVM_CHAIN, $wallet);
            \BccRevokeWorld::$erc1155Answers[$wallet . '|' . self::EVM_CONTRACT] = ['exact', 0];
            $rows[] = $this->member(self::USER + $i);
        }
        \BccRevokeWorld::$members[self::GROUP] = $rows;

        $stats = $this->clocked()->sweep();

        self::assertSame(150, $stats['checked']);
        self::assertSame(150, $stats['awaiting_second_zero']);
        self::assertSame([], \BccRevokeWorld::$leaves);
        $asked = array_values(array_filter(
            \BccRevokeWorld::$fetcherCalls,
            static fn (string $c): bool => str_starts_with($c, 'count_erc1155_holdings:')
        ));
        self::assertCount(150, array_unique($asked), 'every member asked');
        self::assertCount(150, $asked, 'nobody asked twice');
    }

    // ════════════════════════════════════════════════════════════════════
    // 3. Join
    // ════════════════════════════════════════════════════════════════════

    public function testJoinDuringAWalletReadFailureIsTemporarilyUnavailable(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::$failWalletRead = true;

        $result = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertSame([], \BccRevokeWorld::$joins);
    }

    public function testJoinOnAnInactiveChainIsTemporarilyUnavailable(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::$chains[self::COSMOS_CHAIN]->is_active = 0;

        self::assertSame(
            JoinResult::CODE_VERIFY_UNAVAILABLE,
            (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code
        );
    }

    public function testJoinWithACompleteZeroIsDenied(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins);
    }

    public function testJoinWithProofSucceeds(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);

        self::assertSame(JoinResult::CODE_OK, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$joins);
    }

    /**
     * The proof may have been that wallet's. Asked again, the member gets the
     * answer the wallets they still have give.
     */
    #[DataProvider('walletsChangeDuringTheQuestion')]
    public function testAWalletRemovedWhileTheProviderWasAskedMakesNoMember(string $what, bool $joins): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::linkWallet(self::USER, 77, self::EVM_CHAIN, self::EVM_WALLET);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        \BccRevokeWorld::$userMeta[self::USER][NftGroupGateService::USER_META_AUTO_JOIN] = '1';
        \BccRevokeWorld::$onProviderRead = static function () use ($what): void {
            $mine = \BccRevokeWorld::$wallets[self::USER];
            match ($what) {
                'removed'                => \BccRevokeWorld::$wallets[self::USER] = [$mine[1]],
                'removed, another chain' => \BccRevokeWorld::$wallets[self::USER] = [$mine[0]],
                'removed, added again'   => \BccRevokeWorld::$wallets[self::USER] = [(object) (['id' => 9001] + (array) $mine[0]), $mine[1]],
                'can not be read'        => \BccRevokeWorld::$failWalletRead = true,
                'one more'               => \BccRevokeWorld::linkWallet(self::USER, 9002, self::COSMOS_CHAIN, 'cosmos1another'),
                default                  => null,
            };
        };

        $wallets = \BccRevokeWorld::$wallets;
        $result  = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);
        self::assertSame($joins ? JoinResult::CODE_OK : JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code);
        self::assertSame($joins ? [self::GROUP . ':' . self::USER] : [], \BccRevokeWorld::$joins);

        // Joining by itself: the same look.
        \BccRevokeWorld::$wallets = $wallets;
        \BccRevokeWorld::$members = \BccRevokeWorld::$joins = [];
        \BccRevokeWorld::$failWalletRead = false;
        self::assertSame($joins ? 1 : 0, (new NftGroupGateService())->reconcileForUser(self::USER)['joined']);
        self::assertSame($joins ? [self::GROUP . ':' . self::USER] : [], \BccRevokeWorld::$joins);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function walletsChangeDuringTheQuestion(): iterable
    {
        foreach (['removed' => false, 'removed, added again' => false, 'can not be read' => false, 'removed, another chain' => true, 'one more' => true, 'nothing' => true] as $what => $joins) {
            yield $what => [$what, $joins];
        }
    }

    /**
     * A community that is not published answers exactly like a group that is
     * no holder community, before the member's own state is read and before
     * any provider is asked. Published again, the same holder joins.
     */
    public function testJoiningACommunityThatIsNotPublishedAnswersLikeAMissingOne(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        $svc = new NftGroupGateService();
        \BccRevokeWorld::$notPublished = [self::GROUP => true];

        self::assertEquals(JoinResult::notAHolderGroup(), $svc->joinIfEligible(self::USER, self::GROUP), 'a holder');
        \BccRevokeWorld::$members[self::GROUP] = [(object) ['user_id' => self::USER, 'role' => 'member']];
        self::assertEquals(JoinResult::notAHolderGroup(), $svc->joinIfEligible(self::USER, self::GROUP), 'a member');
        \BccRevokeWorld::$members[self::GROUP] = [(object) ['user_id' => self::USER, 'role' => 'banned']];
        self::assertEquals(JoinResult::notAHolderGroup(), $svc->joinIfEligible(self::USER, self::GROUP), 'banned');
        self::assertSame([], \BccRevokeWorld::$joins);
        self::assertSame(0, \BccRevokeWorld::providerCalls());

        \BccRevokeWorld::$members      = [];
        \BccRevokeWorld::$notPublished = [];
        self::assertSame(JoinResult::CODE_OK, $svc->joinIfEligible(self::USER, self::GROUP)->code, 'published again');
    }

    /** Whether it is published cannot be read: "try again", and nobody is let in. */
    public function testJoiningWhenTheStatusCannotBeReadIsTemporarilyUnavailable(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        \BccRevokeWorld::$notPublished = null;

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins);
        self::assertSame(0, \BccRevokeWorld::providerCalls());
    }

    // ── F-158: an explicit Join overrides a VOLUNTARY opt-out only ───────

    public function testAVoluntaryOptOutNoLongerBlocksAnExplicitJoinAndIsCleared(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        $svc = new NftGroupGateService();
        $svc->recordOptOut(self::USER, self::GROUP); // the user left
        self::assertTrue($svc->isOptOutActive(self::USER, self::GROUP), 'control: the opt-out is live');

        $result = $svc->joinIfEligible(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_OK, $result->code);
        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$joins);
        self::assertFalse((new NftGroupGateService())->isOptOutActive(self::USER, self::GROUP), 'success clears the opt-out');
    }

    public function testAVoluntaryOptOutStillRequiresEligibilityAndIsKeptOnRefusal(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        $svc = new NftGroupGateService();
        $svc->recordOptOut(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, $svc->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins);
        self::assertTrue((new NftGroupGateService())->isOptOutActive(self::USER, self::GROUP), 'a refused join keeps the opt-out');
    }

    /** ⚠ Confirmed by the user: a moderator's removal still blocks rejoining. */
    public function testAModEvictedHolderIsStillRefusedOnExplicitJoin(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 5);
        $svc = new NftGroupGateService();
        $svc->recordPermanentOptOut(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_OPT_OUT_ACTIVE, $svc->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins, 'an evicted holder is never written back in');
        self::assertTrue($svc->isPermanentOptOut(self::USER, self::GROUP));
    }

    /**
     * H7: the join door reads the opt-out map through the TRUSTED read. A
     * map it cannot read is the transient 503, never "not evicted".
     */
    public function testAJoinWhileTheOptOutMapCannotBeReadIs503AndWritesNothing(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 5);
        $svc = new NftGroupGateService();
        $svc->recordPermanentOptOut(self::USER, self::GROUP);
        \BCC\Core\Repositories\UserMetaRepository::$unreadable[self::USER] = true;

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $svc->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins, 'an evicted holder is never written back in');
    }

    /** H7: an auto-join pass that cannot read the map adds nobody. */
    public function testAnAutoJoinPassThatCannotReadTheOptOutMapOffersNothing(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        \BCC\Core\Repositories\UserMetaRepository::$unreadable[self::USER] = true;

        self::assertSame([], (new NftGroupGateService())->findEligibleGroups(self::USER));
    }

    public function testAVoluntaryOptOutStillSuppressesAutoAdd(): void
    {
        // Auto-add (reconcile → findEligibleGroups) must keep honouring
        // EVERY opt-out; only the explicit Join changed.
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        $svc = new NftGroupGateService();
        $svc->recordOptOut(self::USER, self::GROUP);

        $eligible = $svc->findEligibleGroups(self::USER);

        self::assertSame([], array_values(array_filter(
            $eligible,
            static fn ($cfg): bool => (int) $cfg->groupId === self::GROUP
        )), 'an opted-out group is never offered for auto-add');
    }

    /** Control for the test above: without the opt-out the group IS offered. */
    public function testWithoutAnOptOutTheGroupIsOfferedForAutoAdd(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);

        $eligible = (new NftGroupGateService())->findEligibleGroups(self::USER);

        self::assertCount(1, array_filter(
            $eligible,
            static fn ($cfg): bool => (int) $cfg->groupId === self::GROUP
        ), 'control: an eligible, non-opted-out group is offered');
    }

    // ════════════════════════════════════════════════════════════════════
    // 4. Revoke sweep
    // ════════════════════════════════════════════════════════════════════

    private function seedMembersWithCompleteZeros(int $count, int $firstUserId = 10_000): void
    {
        $rows = [$this->member(self::OWNER, 'member_owner')];
        for ($i = 0; $i < $count; $i++) {
            $uid = $firstUserId + $i;
            $address = 'cosmos1' . str_pad((string) $uid, 38, 'q', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet($uid, 50_000 + $i, self::COSMOS_CHAIN, $address);
            $this->answer($address, self::COSMOS_CONTRACT, 'exact', 0);
            $rows[] = $this->member($uid);
        }
        \BccRevokeWorld::$members[self::GROUP] = $rows;
    }

    public function testTheSweepNeverRemovesAMemberOnAWalletReadFailure(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];
        \BccRevokeWorld::$failWalletRead = true;

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves, 'a failed read must never remove anyone');
        self::assertSame(0, $stats['revoked']);
        self::assertSame(1, $stats['skipped_unknown']);
    }

    public function testTheSweepNeverRemovesAMemberOfAnInactiveChainsGroup(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::USER)];
        \BccRevokeWorld::$chains[self::COSMOS_CHAIN]->is_active = 0;

        (new NftGroupRevokeService())->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves);
    }

    public function testTheSweepStillRemovesACompleteZero(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$leaves);
        self::assertSame(1, $stats['revoked']);
    }

    // ── F-69: one sweep at a time ────────────────────────────────────

    /** A gate with one member whose holdings are a proven zero (would be revoked). */
    private function revocableMember(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];
    }

    public function testAnOverlappingSweepDoesNothingWhileAnotherHoldsTheLock(): void
    {
        $this->revocableMember();
        \BCC\Core\DB\AdvisoryLock::$heldElsewhere = [NftGroupRevokeService::SWEEP_LOCK];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertTrue($stats['skipped_overlap']);
        self::assertSame(0, $stats['checked']);
        self::assertSame([], \BccRevokeWorld::$leaves, 'the overlapping tick revokes nobody, so it writes no audit row');
        self::assertSame(
            ['acquire:' . NftGroupRevokeService::SWEEP_LOCK],
            \BCC\Core\DB\AdvisoryLock::$calls,
            'a lock it never got is never released'
        );
    }

    public function testASweepRunsUnderTheLockAndReleasesIt(): void
    {
        $this->revocableMember();

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertFalse($stats['skipped_overlap']);
        self::assertSame(1, $stats['revoked']);
        self::assertSame(
            ['acquire:' . NftGroupRevokeService::SWEEP_LOCK, 'release:' . NftGroupRevokeService::SWEEP_LOCK],
            \BCC\Core\DB\AdvisoryLock::$calls
        );
    }

    /**
     * F-278: a holding-lost re-check holds SWEEP_LOCK briefly. The sweep
     * waits it out instead of skipping its whole tick; the re-check never
     * waits (it retries instead), so it cannot stall behind a long tick.
     */
    public function testTheSweepWaitsOutAShortHolderAndTheRecheckNeverWaits(): void
    {
        $this->revocableMember();
        $service = new NftGroupRevokeService();

        $service->sweep();
        $service->recheckMember(self::USER, self::GROUP);

        self::assertSame(
            [NftGroupRevokeService::SWEEP_LOCK_WAIT, 0],
            \BCC\Core\DB\AdvisoryLock::$waits
        );
        self::assertGreaterThan(20, NftGroupRevokeService::SWEEP_LOCK_WAIT, 'longer than the SURFACE_REVOKE runtime cap a re-check can hold the lock for');
    }

    public function testTheLockIsReleasedWhenTheSweepThrows(): void
    {
        $this->revocableMember();
        \BccRevokeWorld::$throwOnGroupList = true;

        try {
            (new NftGroupRevokeService())->sweep();
            self::fail('the scripted failure must propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('scripted group-list failure', $e->getMessage());
        }
        self::assertSame(
            ['acquire:' . NftGroupRevokeService::SWEEP_LOCK, 'release:' . NftGroupRevokeService::SWEEP_LOCK],
            \BCC\Core\DB\AdvisoryLock::$calls,
            'a throw must not leave the lock held for the rest of the request'
        );
    }

    public function testTheSweepKeepsAProvenHolder(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 1);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves, 'a holder is never removed');
        self::assertSame(1, $stats['checked']);
        self::assertSame(0, $stats['revoked']);
        self::assertSame(0, $stats['skipped_unknown']);
    }

    public function testAMemberTooExpensiveForAWholeTickCannotStallTheRotation(): void
    {
        // One read costs more than a whole tick. Stopping the tick on that
        // member and resuming on it next time would repeat forever and no
        // one after them would ever be checked.
        \BccRevokeWorld::$maxRequestsPerRead = 301;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->seedMembersWithCompleteZeros(2);

        $first  = (new NftGroupRevokeService())->sweep();
        $second = (new NftGroupRevokeService())->sweep();

        self::assertSame(['verification_budget_exhausted' => 1], $first['skipped_reasons']);
        self::assertTrue($first['stopped_on_budget'], 'the second member did not fit after the first was tried');
        self::assertSame(['verification_budget_exhausted' => 1], $second['skipped_reasons'], 'the next tick moved on to the second member');
        self::assertSame(0, \BccRevokeWorld::providerCalls(), 'no read that could not fit was attempted');
        self::assertSame([], \BccRevokeWorld::$leaves);
    }

    public function testTheSweepNeverRemovesAnOwnerEvenOnACompleteZero(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        \BccRevokeWorld::linkWallet(self::OWNER, 777, self::COSMOS_CHAIN, self::COSMOS_WALLET);
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner')];

        (new NftGroupRevokeService())->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves);
        self::assertSame(0, \BccRevokeWorld::providerCalls(), 'owners are not even evaluated');
    }

    public function testTheSweepSkipsAGroupWhoseIdentityIsUnresolved(): void
    {
        \BccRevokeWorld::$gateConfigs[self::GROUP] = new GatedGroupConfig(self::GROUP, self::COSMOS_CHAIN, 'SYMBOL', 1, 55);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::USER)];
        $this->linkCosmos();

        (new NftGroupRevokeService())->sweep();

        self::assertSame([], \BccRevokeWorld::$leaves);
        self::assertSame(0, \BccRevokeWorld::providerCalls());
    }

    // ── No verified wallet on the chain is proof by itself ──────────────

    /**
     * A gate whose collection cannot be resolved, linked to collection 55.
     *
     * @param list<int> $members
     */
    private function unresolvedGate(array $members, int $chainId = self::COSMOS_CHAIN): void
    {
        \BccRevokeWorld::$gateConfigs[self::GROUP] = new GatedGroupConfig(self::GROUP, $chainId, 'SYMBOL', 1, 55);
        \BccRevokeWorld::$members[self::GROUP]     = array_merge(
            [$this->member(self::OWNER, 'member_owner')],
            array_map(fn (int $user): object => $this->member($user), $members)
        );
    }

    /** @return list<int> */
    private function stillIn(): array
    {
        return array_map(static fn (object $m): int => (int) $m->user_id, \BccRevokeWorld::$members[self::GROUP]);
    }

    public function testAMemberWithoutAWalletGoesWhileTheCollectionCannotBeResolved(): void
    {
        $this->unresolvedGate([601, self::USER, 602]);
        $this->linkCosmos();
        // A wallet on another chain is not a wallet on this one.
        \BccRevokeWorld::linkWallet(602, 1, self::EVM_CHAIN, self::EVM_WALLET);

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame([self::OWNER, self::USER], $this->stillIn(), 'who has a wallet stays: nobody could ask what it holds');
        self::assertSame(2, $stats['revoked']);
        self::assertSame(2, $stats['checked']);
        self::assertSame(1, $stats['groups_touched']);
        self::assertSame(0, \BccRevokeWorld::providerCalls());
        self::assertSame(['holder_group_revoked', 'holder_group_revoked'], array_column(\BccRevokeWorld::$audit, 'action'));
    }

    public function testAMemberWithoutAWalletGoesWhileTheChainIsSwitchedOff(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(601), $this->member(self::USER)];
        \BccRevokeWorld::$chains[self::COSMOS_CHAIN]->is_active = 0;

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame([self::USER], $this->stillIn());
        self::assertSame(1, $stats['revoked']);
        self::assertSame(1, $stats['skipped_unknown']);
    }

    /**
     * ⚠ Any doubt about WHICH chain the gate stands on would find no wallet
     * for anyone and empty the community.
     */
    public function testNobodyGoesWhenTheChainItselfIsInDoubt(): void
    {
        $doubts = [
            'the collection is on another chain' => static fn () => \BccRevokeWorld::$collectionChains = [55 => self::EVM_CHAIN],
            'the collection could not be read'   => static fn () => \BccRevokeWorld::$failCollectionRead = true,
            'the chain could not be read'        => static fn () => \BccRevokeWorld::$failChainRead = true,
            'the wallets could not be read'      => static fn () => \BccRevokeWorld::$failWalletRead = true,
        ];
        foreach ($doubts as $why => $arrange) {
            \BccRevokeWorld::$collectionChains = [];
            \BccRevokeWorld::$failCollectionRead = \BccRevokeWorld::$failChainRead = \BccRevokeWorld::$failWalletRead = false;
            $this->unresolvedGate([601, 602]);
            $arrange();

            self::assertSame(0, (new NftGroupRevokeService())->sweep()['revoked'], $why);
            self::assertSame('unresolved', (new NftGroupRevokeService())->recheckMember(601, self::GROUP), $why);
            self::assertSame([self::OWNER, 601, 602], $this->stillIn(), $why);
        }

        \BccRevokeWorld::$failWalletRead = false;
        foreach (['a chain nobody knows' => 999, 'no chain id' => 0] as $why => $chainId) {
            $this->unresolvedGate([601, 602], $chainId);
            self::assertSame(0, (new NftGroupRevokeService())->sweep()['revoked'], $why);
            self::assertSame([self::OWNER, 601, 602], $this->stillIn(), $why);
        }

        // Control: the same community, the collection on the gate's own chain.
        \BccRevokeWorld::$collectionChains = [55 => self::COSMOS_CHAIN];
        $this->unresolvedGate([601, 602]);
        self::assertSame(2, (new NftGroupRevokeService())->sweep()['revoked']);
    }

    public function testAWalletLinkedWhileThePageIsWorkedOnKeepsItsMember(): void
    {
        $this->unresolvedGate([601, 602]);
        $reads = 0;
        \BccRevokeWorld::$onWalletPageRead = static function (array $userIds) use (&$reads): void {
            if (++$reads === 2) { // the page was read; now 601 is looked at once more
                \BccRevokeWorld::linkWallet(601, 1, self::COSMOS_CHAIN, self::COSMOS_WALLET);
            }
        };

        (new NftGroupRevokeService())->sweep();

        self::assertSame([self::OWNER, 601], $this->stillIn());
    }

    /**
     * No provider budget is needed to see that there is no wallet, so those
     * members don't wait behind the ones who cost a lot. And taking them out
     * further down the list must not move the place the round goes on from.
     */
    public function testMembersWithoutAWalletBehindTheBudgetGoAndThePlaceStaysRight(): void
    {
        \BccRevokeWorld::$maxRequestsPerRead = 100; // three checks per round
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->seedMembersWithCompleteZeros(6);
        foreach (\BccRevokeWorld::$members[self::GROUP] as $row) {
            $this->answer('cosmos1' . str_pad((string) $row->user_id, 38, 'q', STR_PAD_LEFT), self::COSMOS_CONTRACT, 'exact', 1);
        }
        [$owner, $a, $b, $c, $d, $e, $f] = \BccRevokeWorld::$members[self::GROUP];
        $x = $this->member(601);
        $y = $this->member(602, 'member_moderator');
        $z = $this->member(603);
        \BccRevokeWorld::$members[self::GROUP] = [$owner, $x, $a, $b, $y, $c, $d, $e, $z, $f];

        $first = (new NftGroupRevokeService())->sweep();
        self::assertSame(3, $first['revoked'], 'all three without a wallet, wherever they stand');
        self::assertTrue($first['stopped_on_budget']);
        self::assertSame([$owner, $a, $b, $c, $d, $e, $f], \BccRevokeWorld::$members[self::GROUP]);

        (new NftGroupRevokeService())->sweep();
        $asked = array_values(array_filter(\BccRevokeWorld::$fetcherCalls, static fn (string $call): bool => str_starts_with($call, 'count_holdings_evidence:')));
        self::assertCount(6, $asked);
        self::assertCount(6, array_unique($asked), 'nobody asked about twice, nobody left out');
    }

    public function testAnUnresolvedCommunityIsWalkedInPortionsAndLosesNobodyWithAWallet(): void
    {
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 25;
        $members = range(1001, 1250);
        foreach ($members as $user) {
            if ($user % 6 !== 0) {
                \BccRevokeWorld::linkWallet($user, $user, self::COSMOS_CHAIN, 'cosmos1' . $user);
            }
        }
        $this->unresolvedGate($members);

        $service = new NftGroupRevokeService();
        for ($i = 0; $i < 6; $i++) {
            $stats = $service->sweep();
            self::assertLessThanOrEqual(25, $stats['checked']);
            self::assertSame($i < 2, $stats['stopped_early'], "round {$i}: a page costs one, a removal one");
        }

        self::assertSame(array_merge([self::OWNER], array_values(array_filter($members, static fn (int $u): bool => $u % 6 !== 0))), $this->stillIn());
        self::assertCount(42, array_unique(\BccRevokeWorld::$leaves));
    }

    public function testTheOneMemberCheckKnowsTheRuleToo(): void
    {
        $this->unresolvedGate([601, self::USER]);
        $this->linkCosmos();

        self::assertSame('revoked', (new NftGroupRevokeService())->recheckMember(601, self::GROUP));
        self::assertSame('unresolved', (new NftGroupRevokeService())->recheckMember(self::USER, self::GROUP));
        self::assertSame('owner', (new NftGroupRevokeService())->recheckMember(self::OWNER, self::GROUP));
        self::assertSame([self::OWNER, self::USER], $this->stillIn());
    }

    public function testOneSweepProcessesEveryMemberExactlyOnceAcrossPages(): void
    {
        // 250 non-owners, all complete zeros, three pages of 100. Pre-PR, each
        // removal shifted the list under the OFFSET and half were never seen.
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 1000;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->seedMembersWithCompleteZeros(250);

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame(250, $stats['checked']);
        self::assertSame(250, $stats['revoked']);
        self::assertCount(250, \BccRevokeWorld::$leaves);
        self::assertCount(250, array_unique(\BccRevokeWorld::$leaves), 'nobody removed twice');
        self::assertEquals([$this->member(self::OWNER, 'member_owner')], \BccRevokeWorld::$members[self::GROUP], 'only the owner remains');
    }

    public function testKeptMembersBetweenRemovalsAreNeitherSkippedNorRevisited(): void
    {
        // Alternate: remove, keep (unknown), remove, keep… across pages.
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 1000;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->seedMembersWithCompleteZeros(230);
        foreach (\BccRevokeWorld::$members[self::GROUP] as $i => $row) {
            if ($i > 0 && $i % 2 === 0) {
                $address = 'cosmos1' . str_pad((string) $row->user_id, 38, 'q', STR_PAD_LEFT);
                $this->answer($address, self::COSMOS_CONTRACT, 'unknown');
            }
        }

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame(230, $stats['checked'], 'every non-owner evaluated exactly once');
        self::assertSame(115, $stats['revoked']);
        self::assertSame(115, $stats['skipped_unknown']);
        $evaluated = array_filter(\BccRevokeWorld::$fetcherCalls, static fn(string $c): bool => str_starts_with($c, 'count_holdings_evidence:'));
        self::assertCount(230, array_unique($evaluated));
        self::assertCount(230, $evaluated, 'nobody evaluated twice');
    }

    // ── Safeguard 2: every surface has a hard provider budget ────────────

    public function testTheSweepStopsAtItsBudgetAndResumesOnTheNextUnevaluatedMember(): void
    {
        // 300 units per tick, 100 per read → three evaluations per tick.
        \BccRevokeWorld::$maxRequestsPerRead = 100;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->seedMembersWithCompleteZeros(5);

        $first = (new NftGroupRevokeService())->sweep();
        self::assertSame(3, \BccRevokeWorld::providerCalls(), 'the budget bounds provider reads per tick');
        self::assertSame(3, $first['revoked']);

        \BccRevokeWorld::$fetcherCalls = [];
        $second = (new NftGroupRevokeService())->sweep();
        self::assertSame(2, $second['revoked'], 'the next tick picks up exactly where the budget stopped');
        self::assertCount(5, array_unique(\BccRevokeWorld::$leaves));
    }

    public function testJoinStopsAtItsBudgetAndFailsClosed(): void
    {
        // 30 units, 10 per read → at most three wallets are asked.
        \BccRevokeWorld::$maxRequestsPerRead = 10;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        for ($i = 0; $i < 6; $i++) {
            $address = 'cosmos1' . str_pad((string) $i, 38, 'w', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER, self::LINK + $i, self::COSMOS_CHAIN, $address);
            $this->answer($address, self::COSMOS_CONTRACT, 'exact', 0);
        }

        $result = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

        self::assertLessThanOrEqual(3, \BccRevokeWorld::providerCalls());
        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code, 'an unfinished check is not a denial');
        self::assertSame([], \BccRevokeWorld::$joins);
    }

    public function testEligibleGroupDiscoveryIsBudgeted(): void
    {
        // Reconcile budget: 60 units, 10 per read → at most six reads.
        \BccRevokeWorld::$maxRequestsPerRead = 10;
        $this->linkCosmos();
        for ($g = 0; $g < 20; $g++) {
            $contract = 'cosmos1' . str_pad((string) $g, 58, 'k', STR_PAD_LEFT);
            $this->gate('cosmos', self::COSMOS_CHAIN, $contract, 1, 8000 + $g);
            $this->answer(self::COSMOS_WALLET, $contract, 'exact', 0);
        }

        $eligible = (new NftGroupGateService())->findEligibleGroups(self::USER);

        self::assertSame([], $eligible);
        self::assertLessThanOrEqual(6, \BccRevokeWorld::providerCalls());
    }

    public function testOwnsAnyManyHonoursACallerSuppliedBudget(): void
    {
        \BccRevokeWorld::$maxRequestsPerRead = 4;
        $this->linkCosmos();
        $pairs = [];
        for ($g = 0; $g < 10; $g++) {
            $contract = 'cosmos1' . str_pad((string) $g, 58, 'm', STR_PAD_LEFT);
            $pairs[] = ['cosmos', $contract];
            $this->answer(self::COSMOS_WALLET, $contract, 'exact', 0);
        }

        $balances = HoldingsService::ownsAnyMany(self::USER, $pairs, new \BCC\Trust\Onchain\Support\ProviderRequestBudget(8, 30));

        self::assertLessThanOrEqual(2, \BccRevokeWorld::providerCalls());
        $unknown = array_filter($balances, static fn(?int $b): bool => $b === null);
        self::assertGreaterThanOrEqual(8, count($unknown), 'pairs the budget could not reach are unknown, not zero');
    }

    // ════════════════════════════════════════════════════════════════════
    // 5. Join fair continuation — no holder starves behind the budget
    // ════════════════════════════════════════════════════════════════════
    //
    // There is no per-chain wallet cap, and the join budget reads a bounded
    // number of wallets (30 at one unit, 7 at Cosmos's four, 3 at Solana's
    // ten). Each budget-exhausted attempt stores where it stopped; the next
    // attempt by the same user on the same gate starts there.

    private function linkEvmWallets(int $count): array
    {
        $addresses = [];
        for ($i = 0; $i < $count; $i++) {
            $address = '0x' . str_pad(dechex($i + 1), 40, '0', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER, self::LINK + $i, self::EVM_CHAIN, $address);
            $this->answer($address, self::EVM_CONTRACT, 'exact', 0);
            $addresses[] = $address;
        }

        return $addresses;
    }

    /** @return list<string> wallet addresses asked about, in order */
    private function askedWallets(): array
    {
        $out = [];
        foreach (\BccRevokeWorld::$fetcherCalls as $call) {
            if (str_starts_with($call, 'count_holdings_evidence:')) {
                $out[] = explode('|', substr($call, strlen('count_holdings_evidence:')))[0];
            }
        }

        return $out;
    }

    public function testAQualifyingWalletPastTheJoinBudgetIsReachedByARetry(): void
    {
        // 40 wallets at one unit each; only wallet 31 holds the token.
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT);
        $wallets = $this->linkEvmWallets(40);
        $this->answer($wallets[30], self::EVM_CONTRACT, 'exact', 1);

        $first = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $first->code, 'the budget ran out: 503, never 403');
        self::assertSame(array_slice($wallets, 0, 30), $this->askedWallets());
        self::assertSame([], \BccRevokeWorld::$joins);

        \BccRevokeWorld::$fetcherCalls = [];
        $second = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

        self::assertSame(JoinResult::CODE_OK, $second->code);
        self::assertSame([$wallets[30]], $this->askedWallets(), 'the retry started with wallet 31');
        self::assertSame([self::GROUP . ':' . self::USER], \BccRevokeWorld::$joins);
        self::assertSame(
            [],
            \BccRevokeWorld::$userMeta[self::USER]['_bcc_ownership_wallet_rotation'] ?? [],
            'a decided check clears its continuation'
        );
    }

    public function testRepeatedJoinAttemptsReadEveryWalletAndNeverDeny(): void
    {
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT);
        $wallets = $this->linkEvmWallets(70);

        $asked = [];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            \BccRevokeWorld::$fetcherCalls = [];
            $result = (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

            self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, $result->code, "attempt {$attempt}: not every wallet was read in one request, so no denial");
            self::assertCount(30, $this->askedWallets(), "attempt {$attempt} is still bounded by the budget");
            $asked = array_merge($asked, $this->askedWallets());
        }

        self::assertSame($wallets, array_slice($asked, 0, 70), 'three attempts read wallets 1–70 in order, none twice');
        self::assertSame(array_slice($wallets, 0, 20), array_slice($asked, 70), 'then the rotation wrapped to the first wallet');
        self::assertSame([], \BccRevokeWorld::$joins);
    }

    public function testJoinContinuationAtCosmosCostReachesALateWallet(): void
    {
        // Four units per read: seven wallets per attempt. Wallet 9 holds it.
        \BccRevokeWorld::$maxRequestsPerRead = 4;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $wallets = [];
        for ($i = 0; $i < 10; $i++) {
            $address = 'cosmos1' . str_pad((string) $i, 38, 'j', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER, self::LINK + $i, self::COSMOS_CHAIN, $address);
            $this->answer($address, self::COSMOS_CONTRACT, 'exact', $i === 8 ? 1 : 0);
            $wallets[] = $address;
        }

        self::assertSame(JoinResult::CODE_VERIFY_UNAVAILABLE, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame(array_slice($wallets, 0, 7), $this->askedWallets());

        \BccRevokeWorld::$fetcherCalls = [];
        self::assertSame(JoinResult::CODE_OK, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([$wallets[7], $wallets[8]], $this->askedWallets());
    }

    public function testAnExpiredContinuationStartsFromTheFirstWalletAgain(): void
    {
        $this->gate('ethereum', self::EVM_CHAIN, self::EVM_CONTRACT);
        $wallets = $this->linkEvmWallets(40);
        $key = self::EVM_CHAIN . ':' . sha1(self::EVM_CONTRACT);
        \BccRevokeWorld::$userMeta[self::USER]['_bcc_ownership_wallet_rotation'] = [
            $key => ['offset' => 25, 'at' => time() - 8 * 86400],
        ];

        (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP);

        self::assertSame($wallets[0], $this->askedWallets()[0]);
    }

    /**
     * A member with five wallets at 100 units each: the 300-unit tick runs out
     * after the third wallet. A resumable check would store position 3 here.
     * (The first version of this test gave each member ONE wallet, where a
     * resumable check never makes progress and so never writes — mutation
     * control #29 survived it.)
     */
    public function testTheSweepNeverWritesJoinContinuation(): void
    {
        \BccRevokeWorld::$maxRequestsPerRead = 100;
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        for ($i = 0; $i < 5; $i++) {
            $address = 'cosmos1' . str_pad((string) $i, 38, 'v', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER, self::LINK + $i, self::COSMOS_CHAIN, $address);
            $this->answer($address, self::COSMOS_CONTRACT, 'exact', 0);
        }
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame(3, \BccRevokeWorld::providerCalls(), 'the budget ran out part-way through the member\'s wallets');
        self::assertSame(['verification_budget_exhausted' => 1], $stats['skipped_reasons']);
        self::assertSame([], \BccRevokeWorld::$userMetaWrites, 'a cron sweep must not write a member\'s user meta');
    }

    /** A stored join continuation must not change where the sweep starts reading. */
    public function testTheSweepIgnoresAStoredJoinContinuation(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $wallets = [];
        for ($i = 0; $i < 3; $i++) {
            $address = 'cosmos1' . str_pad((string) $i, 38, 'u', STR_PAD_LEFT);
            \BccRevokeWorld::linkWallet(self::USER, self::LINK + $i, self::COSMOS_CHAIN, $address);
            $this->answer($address, self::COSMOS_CONTRACT, 'exact', 0);
            $wallets[] = $address;
        }
        \BccRevokeWorld::$userMeta[self::USER]['_bcc_ownership_wallet_rotation'] = [
            self::COSMOS_CHAIN . ':' . sha1(self::COSMOS_CONTRACT) => ['offset' => 2, 'at' => time() - 60],
        ];
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame($wallets, $this->askedWallets(), 'the sweep reads from the first wallet, whatever a join stored');
        self::assertSame(1, $stats['revoked']);
        self::assertSame([], \BccRevokeWorld::$userMetaWrites);
    }

    // ════════════════════════════════════════════════════════════════════
    // 6. The sweep reaches every member across ticks
    // ════════════════════════════════════════════════════════════════════

    public function testSuccessiveTicksReachEveryMemberBeforeRevisitingAny(): void
    {
        // 2 groups × 120 members at 4 units = 960 units against 300 per tick,
        // so 75 checks per tick. Every fifth member is a complete zero
        // (removed), the rest are proven holders (kept).
        \BccRevokeWorld::$maxRequestsPerRead = 4;
        $expected = [];
        foreach ([8101, 8102] as $g => $gid) {
            $contract = 'cosmos1' . str_pad((string) $gid, 58, 't', STR_PAD_LEFT);
            $this->gate('cosmos', self::COSMOS_CHAIN, $contract, 1, $gid);
            $rows = [$this->member(self::OWNER, 'member_owner')];
            for ($i = 0; $i < 120; $i++) {
                $uid     = 20_000 + $g * 1000 + $i;
                $address = 'cosmos1' . str_pad((string) $uid, 38, 'x', STR_PAD_LEFT);
                \BccRevokeWorld::linkWallet($uid, 60_000 + $g * 1000 + $i, self::COSMOS_CHAIN, $address);
                $this->answer($address, $contract, 'exact', $i % 5 === 0 ? 0 : 1);
                $rows[]     = $this->member($uid);
                $expected[] = $address . '|' . $contract;
            }
            \BccRevokeWorld::$members[$gid] = $rows;
        }

        $sequence = [];
        for ($tick = 1; $tick <= 5; $tick++) {
            \BccRevokeWorld::$fetcherCalls = [];
            (new NftGroupRevokeService())->sweep();
            $calls = array_values(array_filter(
                \BccRevokeWorld::$fetcherCalls,
                static fn(string $c): bool => str_starts_with($c, 'count_holdings_evidence:')
            ));
            self::assertLessThanOrEqual(75, count($calls), "tick {$tick} stayed inside its budget");
            foreach ($calls as $call) {
                $sequence[] = substr($call, strlen('count_holdings_evidence:'));
            }
        }

        $firstRepeat = count($sequence);
        $seen = [];
        foreach ($sequence as $i => $pair) {
            if (isset($seen[$pair])) {
                $firstRepeat = $i;
                break;
            }
            $seen[$pair] = true;
        }

        self::assertSame($expected, array_slice($sequence, 0, $firstRepeat), 'every member of both groups, in order, before anyone was checked twice');
        self::assertCount(48, \BccRevokeWorld::$leaves, 'exactly the 48 complete zeros were removed');
        self::assertSame(
            192,
            count(\BccRevokeWorld::$members[8101]) + count(\BccRevokeWorld::$members[8102]) - 2,
            'the 192 proven holders are all still members'
        );
    }

    // ════════════════════════════════════════════════════════════════════
    // 7. The stance panel's stored rows never decide membership
    // ════════════════════════════════════════════════════════════════════
    //
    // `NftHoldingsRepository::findVisibleForWallet` rows have no freshness
    // bound (an indexer that stops leaves them in place). They back the stance
    // panel and the stance write gate only.

    private function storeStaleRow(): void
    {
        \BccRevokeWorld::$storedRows[self::LINK] = [
            (object) ['contract_address' => self::COSMOS_CONTRACT, 'token_id' => '1', 'collection_name' => 'Sold long ago', 'image_url' => null],
        ];
    }

    public function testAStoredHoldingsRowNeverSatisfiesAJoin(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->storeStaleRow();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertSame(JoinResult::CODE_NOT_ELIGIBLE, (new NftGroupGateService())->joinIfEligible(self::USER, self::GROUP)->code);
        self::assertSame([], \BccRevokeWorld::$joins);
        self::assertSame([], \BccRevokeWorld::$storedReads, 'the join never looked at stored rows');
    }

    public function testAStoredHoldingsRowNeverKeepsAMember(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->storeStaleRow();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);
        \BccRevokeWorld::$members[self::GROUP] = [$this->member(self::OWNER, 'member_owner'), $this->member(self::USER)];

        $stats = (new NftGroupRevokeService())->sweep();

        self::assertSame(1, $stats['revoked'], 'the stale stored row did not preserve the membership');
        self::assertSame([], \BccRevokeWorld::$storedReads);
    }

    public function testAStoredHoldingsRowNeverMakesAGroupEligibleForAutoJoin(): void
    {
        $this->gate('cosmos', self::COSMOS_CHAIN, self::COSMOS_CONTRACT);
        $this->linkCosmos();
        $this->storeStaleRow();
        $this->answer(self::COSMOS_WALLET, self::COSMOS_CONTRACT, 'exact', 0);

        self::assertSame([], (new NftGroupGateService())->findEligibleGroups(self::USER));
        self::assertSame([], \BccRevokeWorld::$storedReads);
    }
}
