<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\VerifyCollectionsPage;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\NftSpamContractRepository;
use BCC\Trust\Onchain\Services\GatedGroupProvisioningService;
use BCC\Trust\Onchain\ValueObjects\ProvisioningState;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';

/** Real admin handlers and lifecycle services; only storage and PeepSo are doubled. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VerifyCollectionsApprovalFlowTest extends TestCase
{
    private const CID = 42;
    private const ADDRESS = '0x1234567890abcdef1234567890abcdef12345678';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/provisioning-intent-stubs.php';
        require_once __DIR__ . '/../Stubs/peepso-group-fakes.php';
        \BccAdminTestState::reset();
        \BccTransientStore::reset();
        \BccObjectCacheSpy::reset();
        \BccPeepSoSpy::reset();
        \BCC\Core\DB\AdvisoryLock::reset();
        \BCC\Core\Log\Logger::reset();
        \BCC\Core\Observability\DegradationMetrics::reset();
        \BCC\Trust\Core\Security\AuditLogger::reset();
        \BCC\Trust\Core\Security\TransactionManager::reset();
        CollectionRepository::reset();
        NftSpamContractRepository::reset();
        \BCC\Trust\Onchain\Repositories\GatedGroupRepository::reset();
        \BCC\Trust\Onchain\Repositories\ChainRepository::reset();
        \BCC\Trust\Onchain\Repositories\ChainRepository::seed(4, 'ethereum', 'evm');
        CollectionRepository::$rows[self::CID] = (object) [
            'id' => self::CID, 'chain_id' => 4,
            'contract_address' => self::ADDRESS, 'canonical_identifier' => self::ADDRESS,
            'collection_name' => 'Fixture Collection', 'is_verified' => 0,
            'chain_type' => 'evm', 'chain_slug' => 'ethereum',
        ];
        CollectionRepository::$provisioning[self::CID] = [
            'state' => ProvisioningState::NONE, 'at' => null, 'by' => null, 'code' => null,
        ];
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    /** @return list<array{type: string, message: string}> */
    private function submit(bool $hide = false): array
    {
        $_POST = ['collection_id' => (string) self::CID, 'return_chain' => 'ethereum', 'return_tab' => 'hidden_by_operator'];
        \BccAdminTestState::$validNonceAction = ($hide
            ? VerifyCollectionsPage::ACTION_HIDE : VerifyCollectionsPage::ACTION_REQUEST_COMMUNITY) . '_' . self::CID;
        try {
            $hide ? VerifyCollectionsPage::handleHidePost() : VerifyCollectionsPage::handleRequestCommunityPost();
        } catch (\BccAdminRedirect $redirect) {
            self::assertStringContainsString('page=bcc-verify-collections', $redirect->url);
            return \BccTransientStore::$data['bcc_vc_notices_' . \BccAdminTestState::$userId] ?? [];
        }
        self::fail('The action must return to Verify Collections.');
    }

    private function requested(): void
    {
        CollectionRepository::$rows[self::CID]->is_verified = 1;
        CollectionRepository::$provisioning[self::CID] = [
            'state' => ProvisioningState::REQUESTED, 'at' => '2026-09-01 00:00:00',
            'by' => \BccAdminTestState::$userId, 'code' => null,
        ];
    }

    public function testApproveCreatesCommunityForAnUnverifiedCandidateImmediately(): void
    {
        $notices = $this->submit();
        self::assertSame('success', $notices[0]['type']);
        self::assertStringContainsString('created', strtolower($notices[0]['message']));
        self::assertSame(ProvisioningState::PROVISIONED, CollectionRepository::$provisioning[self::CID]['state']);
        self::assertSame(1, \BccPeepSoSpy::$created);
    }

    public function testRepeatedApprovalReturnsTheExistingCommunity(): void
    {
        $this->submit();
        $notices = $this->submit();
        self::assertSame(1, \BccPeepSoSpy::$created);
        self::assertStringContainsString('already', strtolower($notices[0]['message']));
    }

    public function testHiddenCandidateCanBeApprovedWithoutChangingItsIdentity(): void
    {
        NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        $notices = $this->submit();
        self::assertSame('success', $notices[0]['type']);
        self::assertSame(NftSpamContractRepository::RULE_ALLOW, NftSpamContractRepository::$rules['4|' . self::ADDRESS]);
        self::assertSame(self::CID, CollectionRepository::$rows[self::CID]->id);
        self::assertSame([], CollectionRepository::$deleted);
        self::assertSame(1, \BccPeepSoSpy::$created);
    }

    public function testHideWithdrawsPendingCreationAndRetainsCollection(): void
    {
        $this->requested();
        $notices = $this->submit(true);
        self::assertSame('success', $notices[0]['type']);
        self::assertSame(ProvisioningState::NONE, CollectionRepository::$provisioning[self::CID]['state']);
        self::assertSame([], CollectionRepository::$deleted);
        self::assertArrayHasKey(self::CID, CollectionRepository::$rows);
        (new GatedGroupProvisioningService())->processRequested();
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testHistoricalHiddenRequestCannotProvision(): void
    {
        $this->requested();
        NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        $result = (new GatedGroupProvisioningService())->provisionOne(self::CID);
        self::assertSame('skipped', $result['status']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testHideCompletedWhileProvisioningWaitsPreventsCreation(): void
    {
        $this->requested();
        \BCC\Core\DB\AdvisoryLock::$onAcquire = static function (): void {
            NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
            CollectionRepository::$provisioning[self::CID]['state'] = ProvisioningState::NONE;
        };
        (new GatedGroupProvisioningService())->provisionOne(self::CID);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testUnhideWriteFailureStopsApprovalBeforeVerification(): void
    {
        NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        NftSpamContractRepository::$addResult = false;
        $notices = $this->submit();
        self::assertSame('error', $notices[0]['type']);
        self::assertSame(0, CollectionRepository::$rows[self::CID]->is_verified);
        self::assertSame(ProvisioningState::NONE, CollectionRepository::$provisioning[self::CID]['state']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testMissingNameNeedsReviewBeforeApprovalChangesAnything(): void
    {
        CollectionRepository::$rows[self::CID]->collection_name = '';
        NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        $notices = $this->submit();
        self::assertSame('error', $notices[0]['type']);
        self::assertStringContainsString('name', strtolower($notices[0]['message']));
        self::assertSame([], NftSpamContractRepository::$added);
        self::assertSame(0, CollectionRepository::$rows[self::CID]->is_verified);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }
}
