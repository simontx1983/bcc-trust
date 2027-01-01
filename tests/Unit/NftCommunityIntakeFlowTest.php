<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\NftDiscoveryPage;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NftCommunityIntakeFlowTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/nft-community-intake-stubs.php';
        \BccAdminTestState::reset();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['family' => 'evm', 'collection_id' => '41'];
        \BccAdminTestState::$validNonceAction = 'bcc_nftd_create_community_41';
        \NftCommunityIntakeSpy::$row = (object) [
            'id' => 41, 'chain_id' => 3, 'chain_type' => 'evm', 'chain_name' => 'Ethereum',
            'canonical_identifier' => '0x1234567890abcdef1234567890abcdef12345678',
            'contract_address' => '0x1234567890abcdef1234567890abcdef12345678',
            'collection_name' => 'Test collection', 'image_url' => 'https://example.test/collection.png',
            'is_hidden' => 0,
        ];
        $this->rememberPreview();
    }

    private function rememberPreview(): void
    {
        $method = new \ReflectionMethod(NftDiscoveryPage::class, 'remember_collection_preview');
        $method->invoke(null, 41, 'evm');
    }

    private function submit(): array
    {
        try {
            NftDiscoveryPage::handle_create_community();
        } catch (\BccAdminRedirect $redirect) {
            return $redirect->args;
        }
        self::fail('The action must redirect back to NFT Discovery.');
    }

    public function testConfirmationCreatesTheCommunityThroughTheCanonicalSteps(): void
    {
        $args = $this->submit();
        self::assertSame('bcc-onchain-nft-discovery', $args['page']);
        self::assertSame('community_created', $args['bcc_nftadd']);
        self::assertSame([
            ['verify', [41], [], 7], ['request', 41, 7], ['provision', 41],
        ], \NftCommunityIntakeSpy::$calls);
    }

    public function testVerificationFailureCannotRequestOrProvision(): void
    {
        \NftCommunityIntakeSpy::$verificationOk = false;
        self::assertSame('community_failed', $this->submit()['bcc_nftadd']);
        self::assertSame([['verify', [41], [], 7]], \NftCommunityIntakeSpy::$calls);
    }

    public function testRequestFailureCannotProvision(): void
    {
        \NftCommunityIntakeSpy::$requestOk = false;
        self::assertSame('community_failed', $this->submit()['bcc_nftadd']);
        self::assertSame(['verify', 'request'], array_column(\NftCommunityIntakeSpy::$calls, 0));
    }

    public function testAnExistingCommunityIsAnIdempotentSuccess(): void
    {
        \NftCommunityIntakeSpy::$provisionStatus = 'exists';
        self::assertSame('community_exists', $this->submit()['bcc_nftadd']);
    }

    public function testRepeatedConfirmationStopsAtTheExistingCommunity(): void
    {
        self::assertSame('community_created', $this->submit()['bcc_nftadd']);
        \NftCommunityIntakeSpy::$calls = [];
        \NftCommunityIntakeSpy::$requestStatus = 'exists';
        self::assertSame('community_exists', $this->submit()['bcc_nftadd']);
        self::assertSame(['verify', 'request'], array_column(\NftCommunityIntakeSpy::$calls, 0));
    }

    public function testAnUnchangedPreviewIsStillRememberedWhenWordPressReturnsFalse(): void
    {
        \NftCommunityIntakeSpy::$transientUnchanged = true;
        $method = new \ReflectionMethod(NftDiscoveryPage::class, 'remember_collection_preview');
        self::assertTrue($method->invoke(null, 41, 'evm'));
    }

    public function testARefusedLookupClearsThePreviousCollectionPreview(): void
    {
        \NftCommunityIntakeSpy::$addResult = ['ok' => false, 'reason' => 'identifier_invalid'];
        $_POST = ['family' => 'evm', 'chain_id' => '3', 'bcc_nftd_identifier' => 'invalid'];
        \BccAdminTestState::$validNonceAction = 'bcc_nftd_add_collection_3';
        try {
            NftDiscoveryPage::handle_add_collection();
            self::fail('Lookup must return to the same admin page.');
        } catch (\BccAdminRedirect $redirect) {
            self::assertSame('identifier_invalid', $redirect->args['bcc_nftadd']);
            self::assertSame([], \NftCommunityIntakeSpy::$transients);
        }
    }

    public function testAnExactDuplicateResumesReviewWithoutCreatingAnything(): void
    {
        \NftCommunityIntakeSpy::$addResult = ['ok' => false, 'reason' => 'duplicate_canonical_identity', 'duplicate_of' => 41];
        $_POST = ['family' => 'evm', 'chain_id' => '3', 'bcc_nftd_identifier' => 'same contract'];
        \BccAdminTestState::$validNonceAction = 'bcc_nftd_add_collection_3';
        try {
            NftDiscoveryPage::handle_add_collection();
            self::fail('Lookup must redirect to review.');
        } catch (\BccAdminRedirect $redirect) {
            self::assertSame('review', $redirect->args['bcc_nftadd']);
            self::assertNotEmpty(\NftCommunityIntakeSpy::$transients);
            self::assertSame([], \NftCommunityIntakeSpy::$calls);
        }
    }

    public function testCapabilityMethodAndCollectionNonceAreRequiredBeforeCreation(): void
    {
        foreach (['capability', 'method', 'nonce'] as $gate) {
            \BccAdminTestState::$can = $gate !== 'capability';
            $_SERVER['REQUEST_METHOD'] = $gate === 'method' ? 'GET' : 'POST';
            \BccAdminTestState::$validNonceAction = $gate === 'nonce' ? 'bcc_nftd_add_collection_3' : 'bcc_nftd_create_community_41';
            try {
                NftDiscoveryPage::handle_create_community();
                self::fail('The invalid request must stop at its gate.');
            } catch (\BccAdminDie $error) {
                self::assertSame($gate === 'method' ? 405 : 403, $error->status);
            }
            self::assertSame([], \NftCommunityIntakeSpy::$calls);
        }
    }

    public function testFailedProvisioningKeepsThePreviewForRetryOnTheSamePage(): void
    {
        \NftCommunityIntakeSpy::$provisionStatus = 'failed';
        self::assertSame('community_failed', $this->submit()['bcc_nftadd']);
        self::assertNotEmpty(\NftCommunityIntakeSpy::$transients);
    }

    public function testAnotherOperatorCannotConfirmThisPreview(): void
    {
        \BccAdminTestState::$userId = 8;
        self::assertSame('preview_expired', $this->submit()['bcc_nftadd']);
        self::assertSame([], \NftCommunityIntakeSpy::$calls);
    }

    public function testAChangedIdentityMustBeReviewedAgain(): void
    {
        \NftCommunityIntakeSpy::$row->chain_id = 4;
        self::assertSame('preview_expired', $this->submit()['bcc_nftadd']);
        self::assertSame([], \NftCommunityIntakeSpy::$calls);
    }

    public function testUnavailableCollectionReadDoesNotVerifyOrCreate(): void
    {
        \NftCommunityIntakeSpy::$throwRead = true;
        self::assertSame('community_failed', $this->submit()['bcc_nftadd']);
        self::assertSame([], \NftCommunityIntakeSpy::$calls);
    }

    public function testMissingNameCanBeEnteredAtConfirmation(): void
    {
        \NftCommunityIntakeSpy::$row->collection_name = null;
        $this->rememberPreview();
        $_POST['collection_name'] = 'Operator supplied name';
        self::assertSame('community_created', $this->submit()['bcc_nftadd']);
        self::assertSame(['metadata', 41, ['collection_name' => 'Operator supplied name']], \NftCommunityIntakeSpy::$calls[0]);
    }

    public function testBlankNameCannotCreateAnUnnamedCommunity(): void
    {
        \NftCommunityIntakeSpy::$row->collection_name = null;
        $this->rememberPreview();
        self::assertSame('name_required', $this->submit()['bcc_nftadd']);
        self::assertSame([], \NftCommunityIntakeSpy::$calls);
    }

    public function testAWhitespaceNameShowsTheMissingNameField(): void
    {
        \NftCommunityIntakeSpy::$row->collection_name = '   ';
        $this->rememberPreview();
        ob_start();
        (new \ReflectionMethod(NftDiscoveryPage::class, 'render_collection_preview'))->invoke(null, 'evm');
        $html = (string) ob_get_clean();
        self::assertStringContainsString('name="collection_name"', $html);
    }

    public function testThePreviewEscapesMetadataAndLinksTheImageWithoutFetchingIt(): void
    {
        \NftCommunityIntakeSpy::$row->collection_name = '<script>bad</script>';
        $this->rememberPreview();
        ob_start();
        (new \ReflectionMethod(NftDiscoveryPage::class, 'render_collection_preview'))->invoke(null, 'evm');
        $html = (string) ob_get_clean();
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('View collection image', $html);
        self::assertStringContainsString('Confirm and create community', $html);
    }

    public function testThePreviewShowsHowManyPiecesTheCollectionHas(): void
    {
        foreach (['10000' => '10,000', '0' => '0', '' => 'not known'] as $stored => $shown) {
            \NftCommunityIntakeSpy::$row->total_supply = $stored === '' ? null : (string) $stored;
            $this->rememberPreview();
            ob_start();
            (new \ReflectionMethod(NftDiscoveryPage::class, 'render_collection_preview'))->invoke(null, 'evm');
            self::assertStringContainsString('Pieces: ' . $shown . '<br>', (string) ob_get_clean());
        }
    }

    public function testACollectionThatGrewIsStillTheReviewedOne(): void
    {
        \NftCommunityIntakeSpy::$row->total_supply = '11';
        self::assertSame('community_created', $this->submit()['bcc_nftadd']);
    }
}
