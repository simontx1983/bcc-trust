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
        $_POST = ['collection_id' => (string) self::CID, 'chain' => 'ethereum', 'vstate' => 'hidden_by_operator', 'paged' => '2'];
        \BccAdminTestState::$validNonceAction = ($hide
            ? VerifyCollectionsPage::ACTION_HIDE : VerifyCollectionsPage::ACTION_REQUEST_COMMUNITY) . '_' . self::CID;
        try {
            $hide ? VerifyCollectionsPage::handleHidePost() : VerifyCollectionsPage::handleRequestCommunityPost();
        } catch (\BccAdminRedirect $redirect) {
            self::assertStringContainsString('page=bcc-verify-collections', $redirect->url);
            self::assertSame('ethereum', $redirect->args['chain']);
            self::assertSame('hidden_by_operator', $redirect->args['vstate']);
            self::assertSame('2', $redirect->args['paged']);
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
        self::assertSame('success', $notices[0]['type'], json_encode($notices, JSON_THROW_ON_ERROR));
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

    public function testUnreadableHideDecisionStopsApprovalWithoutChangingAnything(): void
    {
        NftSpamContractRepository::$readThrows = new \RuntimeException('fixture unavailable');
        $notices = $this->submit();
        self::assertSame('error', $notices[0]['type']);
        self::assertSame([], NftSpamContractRepository::$added);
        self::assertSame(0, CollectionRepository::$rows[self::CID]->is_verified);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testRuleWriteFailureRollsBackPendingWithdrawal(): void
    {
        $this->requested();
        NftSpamContractRepository::$addResult = false;
        $notices = $this->submit(true);
        self::assertSame('error', $notices[0]['type']);
        self::assertSame(ProvisioningState::REQUESTED, CollectionRepository::$provisioning[self::CID]['state']);
        self::assertSame([], CollectionRepository::$deleted);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testWithdrawnIntentAloneStopsALockWaiter(): void
    {
        $this->requested();
        \BCC\Core\DB\AdvisoryLock::$onAcquire = static function (): void {
            CollectionRepository::$provisioning[self::CID]['state'] = ProvisioningState::NONE;
        };
        $result = (new GatedGroupProvisioningService())->provisionOne(self::CID);
        self::assertSame('skipped', $result['status']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testHideDecisionAloneStopsALockWaiter(): void
    {
        $this->requested();
        \BCC\Core\DB\AdvisoryLock::$onAcquire = static function (): void {
            NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        };
        $result = (new GatedGroupProvisioningService())->provisionOne(self::CID);
        self::assertSame('skipped', $result['status']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testBusyApprovalDoesNotClaimCreation(): void
    {
        \BCC\Core\DB\AdvisoryLock::$acquirable = false;
        $notices = $this->submit();
        self::assertSame('warning', $notices[0]['type']);
        self::assertSame(0, \BccPeepSoSpy::$created);
        self::assertSame(0, CollectionRepository::$rows[self::CID]->is_verified);
    }

    public function testHiddenCanonicalIdentityIsReusedByLaterIntake(): void
    {
        $this->submit(true);
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::$chains[4];
        $chain->bcc_supports_nft_collections = 1;
        $chain->manual_collection_discovery_enabled = 1;
        $result = (new \BCC\Trust\Onchain\Services\ManualCollectionIntakeService())
            ->add('evm', 4, self::ADDRESS, \BccAdminTestState::$userId);
        self::assertFalse($result['ok']);
        self::assertSame(self::CID, $result['duplicate_of']);
        self::assertSame([], CollectionRepository::$added);
        self::assertSame(NftSpamContractRepository::RULE_DENY, NftSpamContractRepository::$rules['4|' . self::ADDRESS]);
        self::assertSame([], CollectionRepository::$deleted);
    }

    public function testReviewButtonsOfferApprovalAndHideWithTheirOwnRowForms(): void
    {
        ob_start();
        VerifyCollectionsPage::renderIntentButton(self::CID, ProvisioningState::NONE);
        VerifyCollectionsPage::renderHideButton(self::CID, false);
        VerifyCollectionsPage::renderRowActionButtons(self::CID, false);
        VerifyCollectionsPage::renderRowActionForms([self::CID], 1, 'ethereum', '', 'discovered_unverified');
        $html = (string) ob_get_clean();
        $doc = new \DOMDocument();
        $doc->loadHTML('<html><body>' . $html . '</body></html>');
        $buttons = iterator_to_array($doc->getElementsByTagName('button'));
        self::assertCount(2, $buttons);
        self::assertSame('Approve', trim($buttons[0]->textContent));
        self::assertSame('Hide', trim($buttons[1]->textContent));
        foreach ($buttons as $button) {
            $xpath = new \DOMXPath($doc);
            self::assertSame(1, $xpath->query('//form[@id="' . $button->getAttribute('form') . '"]')->length);
        }
    }

    public function testHiddenProvisionedCommunityCanBeApprovedAgainWithoutDuplication(): void
    {
        $this->submit();
        $this->submit(true);
        $notices = $this->submit();
        self::assertSame('info', $notices[0]['type']);
        self::assertSame(1, \BccPeepSoSpy::$created);
        self::assertSame(NftSpamContractRepository::RULE_ALLOW, NftSpamContractRepository::$rules['4|' . self::ADDRESS]);
        ob_start();
        VerifyCollectionsPage::renderIntentButton(self::CID, ProvisioningState::PROVISIONED, true);
        $html = (string) ob_get_clean();
        self::assertStringContainsString('>Approve</button>', $html);
        self::assertStringContainsString('vc-approve-' . self::CID, $html);
    }

    public function testUnreadablePendingStateDoesNotApplyHideOrWriteAFailureAudit(): void
    {
        $this->requested();
        CollectionRepository::$readRowUnavailable = true;
        $notices = $this->submit(true);
        self::assertSame('error', $notices[0]['type']);
        self::assertStringContainsString('could not be read', $notices[0]['message']);
        self::assertSame([], NftSpamContractRepository::$added);
        self::assertSame([], \BCC\Trust\Core\Security\AuditLogger::$rows);
        self::assertSame(ProvisioningState::REQUESTED, CollectionRepository::$provisioning[self::CID]['state']);
    }

    public function testFailedIdentityApprovalRestoresTheHiddenDecisionAndVerification(): void
    {
        NftSpamContractRepository::$rules['4|' . self::ADDRESS] = NftSpamContractRepository::RULE_DENY;
        CollectionRepository::$rows[self::CID]->canonical_identifier = '';
        $notices = $this->submit();
        self::assertSame('error', $notices[0]['type']);
        self::assertSame(NftSpamContractRepository::RULE_DENY, NftSpamContractRepository::$rules['4|' . self::ADDRESS]);
        self::assertSame(0, CollectionRepository::$rows[self::CID]->is_verified);
        self::assertSame([], \BCC\Trust\Core\Security\AuditLogger::$rows);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    /** @return list<array{type: string, message: string}> */
    private function submitRefusedWith(string $reason): array
    {
        self::assertFalse(class_exists(\BCC\Trust\Onchain\Services\CommunityRequestService::class, false), 'the double must come first');
        require_once __DIR__ . '/../Stubs/refusing-community-request-service.php';
        \BCC\Trust\Onchain\Services\CommunityRequestService::$reason = $reason;

        return $this->submit();
    }

    public function testApprovalRefusedForItsTokenStandardSaysSo(): void
    {
        $intake = \BCC\Trust\Onchain\Services\ManualCollectionIntakeService::class;

        self::assertSame(
            [['type' => 'error', 'message' => $intake::refusalMessage('standard_not_supported_yet')]],
            $this->submitRefusedWith('standard_not_supported_yet')
        );
        self::assertStringContainsString('does not support its standard yet', $intake::refusalMessage('standard_not_supported_yet'));
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testApprovalRefusedForAnyOtherReasonKeepsTheGeneralSentence(): void
    {
        self::assertSame(
            [['type' => 'error', 'message' => 'Approval could not be recorded. Check the collection identity and try again.']],
            $this->submitRefusedWith('a_reason_this_page_does_not_know')
        );
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testCreatorContentionKeepsTheApprovalPendingAndReportsWarning(): void
    {
        \BCC\Core\DB\AdvisoryLock::$onAcquire = static function (): void {
            \BCC\Core\DB\AdvisoryLock::$acquirable = false;
        };
        $notices = $this->submit();
        self::assertSame('warning', $notices[0]['type']);
        self::assertSame(ProvisioningState::REQUESTED, CollectionRepository::$provisioning[self::CID]['state']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testCreatorReadFailureDoesNotReportCreated(): void
    {
        $acquisitions = 0;
        \BCC\Core\DB\AdvisoryLock::$onAcquire = static function () use (&$acquisitions): void {
            if (++$acquisitions === 2) {
                CollectionRepository::$readRowUnavailable = true;
            }
        };
        $notices = $this->submit();
        self::assertSame('error', $notices[0]['type']);
        self::assertStringContainsString('could not be read', $notices[0]['message']);
        self::assertSame(0, \BccPeepSoSpy::$created);
    }

    public function testWithdrawHandlerCancelsOnlyThePendingRequestAndPreservesContext(): void
    {
        $this->requested();
        $_POST = ['collection_id' => (string) self::CID, 'chain' => 'ethereum', 'vstate' => 'needs_attention', 'paged' => '3'];
        \BccAdminTestState::$validNonceAction = VerifyCollectionsPage::ACTION_WITHDRAW_REQUEST . '_' . self::CID;
        try {
            VerifyCollectionsPage::handleWithdrawRequestPost();
        } catch (\BccAdminRedirect $redirect) {
            self::assertSame('withdraw', $redirect->args['bcc_vc_done']);
            self::assertSame('ethereum', $redirect->args['chain']);
            self::assertSame('needs_attention', $redirect->args['vstate']);
            self::assertSame('3', $redirect->args['paged']);
            self::assertSame(ProvisioningState::NONE, CollectionRepository::$provisioning[self::CID]['state']);
            self::assertSame(0, \BccPeepSoSpy::$created);
            return;
        }
        self::fail('The withdrawal must return to the same review list.');
    }
}
