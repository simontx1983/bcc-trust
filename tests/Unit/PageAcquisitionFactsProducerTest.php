<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\PageAcquisitionService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageAcquisitionFactsProducerTest extends TestCase
{
    private \AcquisitionWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-acquisition-producer-stubs.php';
        $GLOBALS['wpdb'] = $this->db = new \AcquisitionWpdb();
    }

    private static function owner(int $user = 41, int $validator = 71, ?int $wallet = 81): object
    {
        return (object) ['page_id' => '701', 'user_id' => (string) $user, 'claim_id' => (string) (100 + $user),
            'verification_method' => 'wallet', 'validator_id' => (string) $validator,
            'wallet_link_id' => $wallet === null ? null : (string) $wallet];
    }

    public function testWalletClaimPrecedenceAndCompleteOwnerProvenanceArePreserved(): void
    {
        $this->db->answers = [[self::owner()]];
        $facts = ClaimRepository::operatorFactsForPagesStrict([701])[701];
        self::assertSame(['state' => 'resolved', 'user_id' => 41], $facts['owner']);
        self::assertSame(['source' => 'wallet', 'rows' => [['validator_id' => 71, 'wallet_link_id' => 81]]], $facts['owner_bindings']);
        self::assertCount(1, $this->db->queries);
        self::assertStringContainsString("cl.status = 'verified' AND cl.claim_role = 'operator'", $this->db->queries[0]['sql']);
        self::assertStringNotContainsString('LIMIT', $this->db->queries[0]['sql']);
    }

    public function testMetadataFallbackAndKnownUnclaimedHaveDifferentProvenance(): void
    {
        $this->db->answers = [[], [self::owner(41, 71, null)]];
        $facts = ClaimRepository::operatorFactsForPagesStrict([701])[701];
        self::assertSame(['source' => 'meta', 'rows' => [['validator_id' => 71, 'wallet_link_id' => null]]], $facts['owner_bindings']);
        self::assertStringContainsString("pm.meta_key = '_bcc_onchain_validator_id'", $this->db->queries[1]['sql']);
        $this->db->answers = [[], []];
        $absent = ClaimRepository::operatorFactsForPagesStrict([701])[701];
        self::assertSame(['state' => 'unclaimed', 'user_id' => null], $absent['owner']);
        self::assertSame(['source' => 'none', 'rows' => []], $absent['owner_bindings']);
    }

    public function testCompetingOwnerRowsStayAmbiguousRatherThanSelectingOne(): void
    {
        $this->db->answers = [[self::owner(), self::owner(42)]];
        self::assertSame(['state' => 'ambiguous', 'user_id' => null], ClaimRepository::operatorFactsForPagesStrict([701])[701]['owner']);
    }

    public function testUnknownMalformedForeignOrConflictingRowsNeverFallThrough(): void
    {
        $valid = get_object_vars(self::owner());
        foreach ([false, null, [(object) (['page_id' => '702'] + $valid)],
            [(object) (['user_id' => '4.1e1'] + $valid)], [(object) (['validator_id' => null] + $valid)],
            [(object) (['wallet_link_id' => null] + $valid)], [self::owner(), (object) (['user_id' => '42'] + $valid)]] as $bad) {
            $this->db->answers = [$bad];
            try { ClaimRepository::operatorFactsForPagesStrict([701]); self::fail('Unknown authority facts were admitted.'); }
            catch (RepositoryReadFailure) { self::assertSame([], $this->db->answers); }
        }
    }

    public function testAffectedPagesHaveAnOverflowSentinelAndActualEntityBinding(): void
    {
        $this->db->answers = [[(object) ['page_id' => '701', 'entity_id' => '71']]];
        self::assertSame([701], ClaimRepository::boundPagesForAcquisitionStrict('validator', 71));
        self::assertStringContainsString('LIMIT 33', $this->db->queries[0]['sql']);
        $this->db->answers = [[(object) ['page_id' => '701', 'entity_id' => '72']]];
        $this->expectException(RepositoryReadFailure::class);
        ClaimRepository::boundPagesForAcquisitionStrict('validator', 71);
    }

    public function testAffectedPageOverflowDuplicatesAndRawCoercionsAreUnavailable(): void
    {
        $row = (object) ['page_id' => '701', 'entity_id' => '71'];
        $overflow = array_map(static fn (int $id): object => (object) ['page_id' => (string) $id, 'entity_id' => '71'], range(1, 33));
        foreach ([false, null, [$row, $row], $overflow, [(object) ['page_id' => '7.01e2', 'entity_id' => '71']]] as $bad) {
            $this->db->answers = [$bad];
            try { ClaimRepository::boundPagesForAcquisitionStrict('validator', 71); self::fail('Incomplete affected-page set was admitted.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
    }

    public function testResourceBindingUsesItsExistingWalletFirstSelectionAndActualLink(): void
    {
        $this->db->answers = [[(object) ['page_id' => '701', 'validator_id' => '71', 'chain_id' => '5',
            'operator_address' => 'example-validator', 'wallet_link_id' => '81']]];
        self::assertSame([['source' => 'wallet', 'validator_id' => 71, 'chain_id' => 5,
            'operator_address' => 'example-validator', 'wallet_link_id' => 81]], ValidatorRepository::acquisitionBindingsForPageStrict(701));
        self::assertCount(1, $this->db->queries);
        self::assertStringNotContainsString('is_active', $this->db->queries[0]['sql']);
        self::assertStringNotContainsString('expires_at', $this->db->queries[0]['sql']);
    }

    public function testMetadataResourceBindingDoesNotInventAnOwnerOrWallet(): void
    {
        $this->db->answers = [[], [(object) ['page_id' => '701', 'validator_id' => '71', 'chain_id' => '5',
            'operator_address' => 'example-validator', 'wallet_link_id' => null]]];
        self::assertSame('meta', ValidatorRepository::acquisitionBindingsForPageStrict(701)[0]['source']);
    }

    public function testStrictAccountExistenceRequiresItsOwnNamedCanonicalRow(): void
    {
        foreach ([false, null, [(object) ['ID' => '42']], [(object) ['ID' => '4.1e1']],
            [(object) ['ID' => '41'], (object) ['ID' => '41']]] as $bad) {
            $this->db->answers = [$bad];
            try { ClaimRepository::accountExistsStrict(41); self::fail('Unknown account was admitted.'); }
            catch (RepositoryReadFailure) { self::assertTrue(true); }
        }
        $this->db->answers = [[]];
        self::assertFalse(ClaimRepository::accountExistsStrict(41));
        $this->db->answers = [[(object) ['ID' => '41']]];
        self::assertTrue(ClaimRepository::accountExistsStrict(41));
        self::assertStringContainsString('LIMIT 2', end($this->db->queries)['sql']);
    }

    public function testFactCaptureComposesTheTwoCanonicalRelationsWithoutInventingAnActor(): void
    {
        $this->db->answers = [[self::owner()], [(object) ['page_id' => '701', 'validator_id' => '71',
            'chain_id' => '5', 'operator_address' => 'example-validator', 'wallet_link_id' => '81']]];
        $facts = PageAcquisitionService::captureCurrent([701])[701];
        self::assertSame(['state' => 'resolved', 'user_id' => 41], $facts['owner']);
        self::assertSame('wallet', $facts['resource_bindings'][0]['source']);
        self::assertSame(81, $facts['owner_bindings']['rows'][0]['wallet_link_id']);
        self::assertCount(2, $this->db->queries);
        self::assertSame([], $this->db->rows, 'Capturing facts must not initialize storage.');
    }

    public function testConfirmedUnboundPageIsKnownUnclaimedWithoutInventingAResource(): void
    {
        $this->db->answers = [[], [], [], []];
        $facts = PageAcquisitionService::captureCurrent([701])[701];
        self::assertSame(['state' => 'unclaimed', 'user_id' => null], $facts['owner']);
        self::assertSame([], $facts['resource_bindings']);
        self::assertSame(['source' => 'none', 'rows' => []], $facts['owner_bindings']);
        self::assertSame([], $this->db->rows);
    }
}
