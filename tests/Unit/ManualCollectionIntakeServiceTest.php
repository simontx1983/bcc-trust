<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\ManualCollectionIntakeService;
use BCC\Trust\Onchain\Support\Base58;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The one manual Add Collection path.
 *
 * ── WHAT THESE TESTS ARE REALLY PROTECTING ──────────────────────────────
 * Three things a manual intake form gets wrong easily:
 *
 *   1. It creates something. This one must create a collection ROW and
 *      nothing else — no community, no capability, no verification.
 *   2. It over-claims. EVM and Solana adds are accepted as ENTERED, and the
 *      audit has to say so, because "valid address" is not "NFT collection".
 *   3. It reports a provider outage as a negative result. A CW-721 probe
 *      that gets no answer means "could not confirm", never "not a CW-721".
 */
#[CoversClass(ManualCollectionIntakeService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ManualCollectionIntakeServiceTest extends TestCase
{
    private const OPERATOR = 7;

    /** Canonical EVM: lowercase 0x + 20 bytes. */
    private const EVM_ADDRESS = '0x1234567890abcdef1234567890abcdef12345678';

    /** A real Solana mint. Mixed case, and it MUST survive byte-exact. */
    private const SOLANA_MINT = '4fKR1UC2UA5R5m3ZGJwisZD4tkqQ2ZEPgGeZn51bB8uy';

    private ManualCollectionIntakeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/verify-collections-stubs.php';

        \BccAdminTestState::reset();
        \BCC\Core\Log\Logger::reset();
        \BCC\Trust\Core\Security\AuditLogger::reset();
        \BCC\Trust\Core\Security\TransactionManager::reset();
        \BCC\Trust\Onchain\Repositories\CollectionRepository::reset();
        \BCC\Trust\Onchain\Repositories\GatedGroupRepository::reset();
        \BCC\Trust\Onchain\Repositories\ChainRepository::reset();
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::reset();

        $this->service = new ManualCollectionIntakeService();
    }

    /**
     * Seed a chain with BOTH capability flags on, so a test that is not
     * about capability does not have to think about it.
     */
    private function seedChain(int $id, string $slug, string $family, bool $product = true, bool $manual = true): void
    {
        \BCC\Trust\Onchain\Repositories\ChainRepository::seed($id, $slug, $family);
        $chain = \BCC\Trust\Onchain\Repositories\ChainRepository::$chains[$id];
        $chain->bcc_supports_nft_collections        = $product ? 1 : 0;
        $chain->manual_collection_discovery_enabled = $manual ? 1 : 0;
    }

    // ── Chain locking ───────────────────────────────────────────────────

    public function testAFamilyOutsideTheAllowlistIsRefused(): void
    {
        $this->seedChain(9, 'thorchain', 'thorchain');

        $result = $this->service->add('thorchain', 9, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_BAD_FAMILY, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /**
     * The nonce is bound to the chain and the family comes from the tab. If
     * the two disagree, one of them is forged — so neither is trusted over
     * the other and the request is refused outright.
     */
    public function testASubmittedChainThatDoesNotBelongToTheFamilyIsRefused(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');

        $result = $this->service->add('solana', 4, self::SOLANA_MINT, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_FAMILY_MISMATCH, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    public function testAnUnknownChainIsRefused(): void
    {
        $result = $this->service->add('evm', 999, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_CHAIN_NOT_FOUND, $result['reason']);
    }

    public function testAnInactiveChainIsRefused(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Onchain\Repositories\ChainRepository::$chains[4]->is_active = 0;

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_CHAIN_INACTIVE, $result['reason']);
    }

    // ── Capability gates ────────────────────────────────────────────────

    public function testProductSupportIsRequired(): void
    {
        $this->seedChain(4, 'ethereum', 'evm', product: false, manual: true);

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_NO_PRODUCT, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    public function testManualDiscoveryPermissionIsRequired(): void
    {
        $this->seedChain(4, 'ethereum', 'evm', product: true, manual: false);

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_NO_MANUAL, $result['reason']);
    }

    /**
     * Product support is reported FIRST when both are off. Telling an
     * operator "permission disabled" for a chain the product does not
     * support at all would send them to enable the wrong switch.
     */
    public function testProductSupportIsReportedBeforeThePermission(): void
    {
        $this->seedChain(4, 'ethereum', 'evm', product: false, manual: false);

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertSame(ManualCollectionIntakeService::REFUSED_NO_PRODUCT, $result['reason']);
    }

    /**
     * An ABSENT capability column reads as `null`, not `false`. It must fail
     * CLOSED — an unreadable capability store is not permission.
     */
    public function testAnUnreadableCapabilityColumnFailsClosed(): void
    {
        \BCC\Trust\Onchain\Repositories\ChainRepository::seed(4, 'ethereum', 'evm');
        // Neither flag is set at all — the shape a chain row has before the
        // capability migration has run.

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_NO_PRODUCT, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    // ── Identity ────────────────────────────────────────────────────────

    public function testAnEmptyIdentifierIsRefused(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');

        $result = $this->service->add('evm', 4, '   ', self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_BAD_IDENTIFIER, $result['reason']);
    }

    /** @return list<array{0: string, 1: string}> */
    public static function malformedIdentifiers(): array
    {
        return [
            'evm too short'      => ['evm', '0x1234'],
            'evm no prefix'      => ['evm', '1234567890abcdef1234567890abcdef12345678'],
            'evm not hex'        => ['evm', '0xZZZZ567890abcdef1234567890abcdef12345678'],
            'solana non-base58'  => ['solana', '0OIl0OIl0OIl0OIl0OIl0OIl0OIl0OIl0OIl0OIl0OIl'],
            'solana wrong bytes' => ['solana', 'aaaa'],
            'cosmos bad csum'    => ['cosmos', 'cosmos1abcdefghijklmnopqrstuvwxyz0123456789'],
            'cosmos not bech32'  => ['cosmos', 'not-an-address'],
        ];
    }

    #[DataProvider('malformedIdentifiers')]
    public function testAMalformedIdentifierIsRefusedForItsFamily(string $family, string $identifier): void
    {
        $this->seedChain(4, $family === 'evm' ? 'ethereum' : $family, $family);

        $result = $this->service->add($family, 4, $identifier, self::OPERATOR);

        self::assertFalse($result['ok'], $identifier . ' should not be accepted');
        self::assertSame(ManualCollectionIntakeService::REFUSED_BAD_IDENTIFIER, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /**
     * Solana base58 is CASE-SENSITIVE. Folding it produces a different key,
     * which is the whole defect PR 5a and 5b existed to remove — so the
     * value that reaches the writer must be byte-identical to what was typed.
     */
    public function testASolanaMintIsStoredByteExactWithItsCasePreserved(): void
    {
        $this->seedChain(20, 'solana', 'solana');

        $result = $this->service->add('solana', 20, self::SOLANA_MINT, self::OPERATOR);

        self::assertTrue($result['ok']);

        $written = \BCC\Trust\Onchain\Repositories\CollectionRepository::$added[0][0];
        self::assertSame(
            0,
            strcmp(self::SOLANA_MINT, (string) $written['contract_address']),
            'the mint must reach the writer byte-for-byte'
        );
        self::assertNotSame(
            strtolower(self::SOLANA_MINT),
            (string) $written['contract_address'],
            'a lower-cased mint is a DIFFERENT key, not the same one'
        );
    }

    /** The fixture is a real 32-byte key, so the test above proves something. */
    public function testTheSolanaFixtureIsGenuinelyAThirtyTwoByteKey(): void
    {
        self::assertSame(32, Base58::decodedLength(self::SOLANA_MINT));
    }

    public function testAnEvmAddressIsCanonicalisedToLowercase(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');

        $result = $this->service->add('evm', 4, strtoupper(substr(self::EVM_ADDRESS, 2)) === ''
            ? self::EVM_ADDRESS
            : '0x' . strtoupper(substr(self::EVM_ADDRESS, 2)), self::OPERATOR);

        self::assertTrue($result['ok']);
        self::assertSame(
            self::EVM_ADDRESS,
            (string) \BCC\Trust\Onchain\Repositories\CollectionRepository::$added[0][0]['contract_address']
        );
    }

    // ── Duplicates ──────────────────────────────────────────────────────

    public function testADuplicateCanonicalIdentityIsRefusedAndNamesTheExistingRow(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$rows[77] = (object) [
            'id'               => 77,
            'chain_id'         => 4,
            'contract_address' => self::EVM_ADDRESS,
        ];

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_DUPLICATE, $result['reason']);
        self::assertSame(77, $result['duplicate_of']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /**
     * F-115: a Solana mint differing only in CASE from a stored one is a
     * different collection, but `uq_chain_contract` is case-insensitive, so
     * the add would have overwritten the stored row. Refused, and it names
     * that row; nothing is written.
     */
    public function testACaseOnlyVariantOfAStoredMintIsRefusedAsAKeyCollision(): void
    {
        $this->seedChain(6, 'solana', 'solana');
        $stored  = self::SOLANA_MINT;
        $variant = self::caseVariantThatIsAValidMint($stored);
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$rows[88] = (object) [
            'id'                   => 88,
            'chain_id'             => 6,
            'contract_address'     => $stored,
            'canonical_identifier' => $stored,
        ];

        $result = $this->service->add('solana', 6, $variant, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_KEY_COLLISION, $result['reason']);
        self::assertSame(88, $result['collides_with']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /** A legacy alias row (no canonical identity) holding the key is a different collection too. */
    public function testALegacyAliasRowHoldingTheKeyIsAKeyCollision(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$findByChainContractReturnsNull = true; // the exact lookup misses it
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$rows[91] = (object) [
            'id'                   => 91,
            'chain_id'             => 4,
            'contract_address'     => strtoupper(self::EVM_ADDRESS),
            'canonical_identifier' => null,
        ];

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertSame(ManualCollectionIntakeService::REFUSED_KEY_COLLISION, $result['reason'] ?? null);
        self::assertSame(91, $result['collides_with'] ?? null);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    public function testAnUnreadableCollisionCheckWritesNothing(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$keyCollisionReadFails = true;

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_WRITE_FAILED, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /**
     * Flip the case of letters in a base58 mint until the result still
     * decodes to 32 bytes (base58 has no 0/O/I/l, so a flipped letter may be
     * outside the alphabet or change the length).
     */
    private static function caseVariantThatIsAValidMint(string $mint): string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        for ($i = 0, $n = strlen($mint); $i < $n; $i++) {
            $c = $mint[$i];
            $flip = ctype_upper($c) ? strtolower($c) : strtoupper($c);
            if ($flip === $c || strpos($alphabet, $flip) === false) {
                continue;
            }
            $candidate = substr($mint, 0, $i) . $flip . substr($mint, $i + 1);
            $decoded = Base58::decode($candidate);
            if (is_string($decoded) && strlen($decoded) === 32) {
                return $candidate;
            }
        }
        self::fail('no valid case-variant mint found for the fixture');
    }

    // ── Cosmos validation, and its honesty ──────────────────────────────

    /** A real bech32 address with a valid checksum, from production data. */
    private const COSMOS_CONTRACT =
        'dungeon1spyp9jnlqvw8u3hgaasxkjspvvx9kuks0x00t96ummekyf63keasa3dpuh';

    public function testACosmosAddIsValidatedAgainstTheContractAndRecordsThat(): void
    {
        $this->seedChain(17, 'dungeon', 'cosmos');
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$contractInfo = ['name' => 'Dungeon Heroes'];

        $result = $this->service->add('cosmos', 17, self::COSMOS_CONTRACT, self::OPERATOR);

        self::assertTrue($result['ok']);
        // PR E: one audit token for every family's targeted validation. The
        // old `cw721_contract_info` named a Cosmos-only probe and could not
        // describe the EVM and Solana validators that now exist.
        self::assertSame(ManualCollectionIntakeService::VALIDATION_TARGETED, $result['validation']);

        $written = \BCC\Trust\Onchain\Repositories\CollectionRepository::$added[0][0];
        self::assertSame('CW-721', $written['token_standard']);
        self::assertSame('Dungeon Heroes', $written['collection_name'], 'the name is taken from the contract');

        // PR E metadata state: the read succeeded for some fields, so the row
        // records how far it got and when — not a bare NULL that a later
        // reader would have to guess about.
        self::assertContains($written['metadata_state'], ['complete', 'partial']);
        self::assertNotEmpty($written['metadata_checked_at']);
    }

    /**
     * ⚠ The property this whole programme keeps repeating: a provider that
     * does not answer is NOT evidence against the contract.
     *
     * ── UPDATED IN PR E, AND STRENGTHENED ───────────────────────────────
     * This used to assert `REFUSED_NOT_CW721` with hedging copy ("could not
     * be confirmed … not proof either way"), because the old Cosmos path
     * collapsed a transport failure and a shape mismatch into one null and
     * could not tell them apart. PR E can, so the hedge is no longer the best
     * available answer: an unanswerable probe now gets its own refusal,
     * `REFUSED_UNAVAILABLE`, whose copy says plainly that nothing was learned.
     *
     * The test's intent is unchanged and the assertion is now sharper: the
     * refusal must NOT be the one that means "not an NFT".
     */
    /**
     * A 501 REFUSAL PERSISTS NOTHING.
     *
     * "This chain has no wasm module" is per-request evidence, and it must
     * stay that way: it may not become a collection row, and it may not
     * become capability or checkpoint state. The validation path writes no
     * such state at all — `CosmosContractProbe` and `ContractValidator`
     * reference neither the checkpoint repository nor the capability model
     * nor $wpdb — and this pins the outcome at the seam that would notice.
     *
     * It must also NOT be the refusal that means "not an NFT": nobody
     * examined the contract.
     */
    public function testACosmos501RefusesAsUnavailableAndWritesNothing(): void
    {
        $this->seedChain(17, 'dungeon', 'cosmos');
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$chainHasNoWasm = true;

        $result = $this->service->add('cosmos', 17, self::COSMOS_CONTRACT, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_UNAVAILABLE, $result['reason']);
        self::assertNotSame(
            ManualCollectionIntakeService::REFUSED_NOT_CW721,
            $result['reason'],
            'a chain with no wasm module was never asked about this contract'
        );

        self::assertSame(
            [],
            \BCC\Trust\Onchain\Repositories\CollectionRepository::$added,
            'a 501 must not create a collection row'
        );
        self::assertNotContains(
            'admin_nftd_collection_added',
            \BCC\Trust\Core\Security\AuditLogger::actions(),
            'and must not claim one was added'
        );
    }

    public function testAnUnanswerableCosmosProbeRefusesWithoutClaimingTheContractIsInvalid(): void
    {
        $this->seedChain(17, 'dungeon', 'cosmos');
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$contractInfo = null;

        $result = $this->service->add('cosmos', 17, self::COSMOS_CONTRACT, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_UNAVAILABLE, $result['reason']);
        self::assertNotSame(
            ManualCollectionIntakeService::REFUSED_NOT_CW721,
            $result['reason'],
            'an unanswered probe must never be reported as a negative verdict'
        );
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);

        $message = ManualCollectionIntakeService::refusalMessage($result['reason']);
        self::assertStringContainsString('could not reach the chain', $message);
        self::assertStringContainsString('not a judgement about the collection', $message);
    }

    public function testAnAddressWithoutAContractHasItsOwnRefusalAndWritesNothing(): void
    {
        $this->seedChain(17, 'dungeon', 'cosmos');
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$noContract = true;

        $result = $this->service->add('cosmos', 17, self::COSMOS_CONTRACT, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_NO_CONTRACT, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    /** @return array<string, array{0: string}> how the contract refuses: by an error, or by a plain no */
    public static function undeclared(): array
    {
        return ['it refuses the question' => ['reverted'], 'it says no' => ['none']];
    }

    #[DataProvider('undeclared')]
    public function testAContractThatDoesNotSayItIsAnNftIsNeverCalledNotAnNft(string $kind): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        $no = '0x' . str_repeat('0', 64);
        \BCC\Trust\Onchain\Fetchers\EvmFetcher::$ethCallKind = $kind;
        \BCC\Trust\Onchain\Fetchers\EvmFetcher::$interfaceAnswers = ['0x80ac58cd' => $no, '0xd9b67a26' => $no];

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_NOT_DECLARED, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    public function testAFetcherThatThrowsIsTreatedAsUnconfirmedNotAsInvalid(): void
    {
        $this->seedChain(17, 'dungeon', 'cosmos');
        \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$throws = new \RuntimeException('LCD 503');

        $result = $this->service->add('cosmos', 17, self::COSMOS_CONTRACT, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_UNAVAILABLE, $result['reason']);
        self::assertNotSame(ManualCollectionIntakeService::REFUSED_NOT_CW721, $result['reason']);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$added);
    }

    // ── EVM and Solana are now VALIDATED, not accepted as entered ───────
    //
    // ⚠ PREMISE CHANGED BY PR E. These two tests previously asserted that an
    // EVM or Solana add was recorded as `VALIDATION_NONE` — "accepted as
    // entered" — and that no provider was contacted, because no validation
    // driver existed. PR E builds those drivers — ERC-165 `supportsInterface`
    // on EVM, and on Solana a verified DAS collection group via
    // `getAssetsByGroup` plus a `searchAssets` compressed-existence check — so
    // both premises are now wrong. The old assertions are kept in spirit as
    // their negations: the audit must NOT say `none`, and a provider MUST be
    // asked.

    /** @return list<array{0: string, 1: int, 2: string, 3: string}> */
    public static function unvalidatedFamilies(): array
    {
        return [
            'evm'    => ['evm', 4, 'ethereum', self::EVM_ADDRESS],
            'solana' => ['solana', 20, 'solana', self::SOLANA_MINT],
        ];
    }

    #[DataProvider('unvalidatedFamilies')]
    public function testEvmAndSolanaAddsAreTargetedValidatedAndSaySo(
        string $family,
        int $chainId,
        string $slug,
        string $identifier
    ): void {
        $this->seedChain($chainId, $slug, $family);

        $result = $this->service->add($family, $chainId, $identifier, self::OPERATOR);

        self::assertTrue($result['ok']);
        self::assertSame(
            ManualCollectionIntakeService::VALIDATION_TARGETED,
            $result['validation'],
            'PR E proves the standard on EVM and Solana; the audit must record that it did'
        );
        self::assertNotSame(
            ManualCollectionIntakeService::VALIDATION_NONE,
            $result['validation'],
            '"accepted as entered" is no longer true for these families'
        );

        $audit = \BCC\Trust\Core\Security\AuditLogger::$rows[0];
        self::assertSame(ManualCollectionIntakeService::AUDIT_ADDED, $audit['action']);
        self::assertSame(ManualCollectionIntakeService::VALIDATION_TARGETED, $audit['meta']['validation']);
    }

    #[DataProvider('unvalidatedFamilies')]
    public function testAProviderIsContactedExactlyOnceForTheSubmittedAddress(
        string $family,
        int $chainId,
        string $slug,
        string $identifier
    ): void {
        $this->seedChain($chainId, $slug, $family);

        $this->service->add($family, $chainId, $identifier, self::OPERATOR);

        $calls = $family === 'evm'
            ? \BCC\Trust\Onchain\Fetchers\EvmFetcher::$calls
            : \BCC\Trust\Onchain\Fetchers\SolanaFetcher::$calls;

        self::assertGreaterThan(0, $calls, 'the submitted address must actually be validated');

        // ⚠ ONE submission, a handful of calls about THAT address — never a
        // walk over a chain. The ceilings are the validator's per-family
        // budgets:
        //
        //   EVM     3 — two interface calls + one Alchemy metadata read
        //   Solana  3 — `getAssetsByGroup` (verified group + the total),
        //               `searchAssets` (does ANY compressed member exist —
        //               DECISION 8, approved in review round 4), then
        //               `getAsset` for the collection's own name and image
        //               (`showCollectionMetadata` has no documented response
        //               shape, so that call is unavoidable)
        //
        // ⚠⚠ THE CEILING IS THE POINT, NOT THE COUNT. Three bounded calls about
        // one submitted address is acceptable; anything that grows with the
        // collection's size is not, and no ceiling here is large enough to hide
        // a pagination loop.
        self::assertLessThanOrEqual(3, $calls);

        // And no OTHER family's provider is touched.
        self::assertSame(
            [],
            \BCC\Trust\Onchain\Fetchers\CosmosFetcher::$probes,
            'validating one EVM/Solana address must not reach the Cosmos path'
        );
    }

    // ── What an add does and does not create ────────────────────────────

    public function testAnAddCreatesAnUnverifiedManualRowWithNoCommunityAndNoIntent(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertTrue($result['ok']);

        // `addManual()` forces is_verified = 0 and source = 'manual' in its
        // own INSERT — neither is passed in, so no caller can talk it into
        // landing a pre-verified row.
        $written = \BCC\Trust\Onchain\Repositories\CollectionRepository::$added[0][0];
        self::assertArrayNotHasKey('is_verified', $written);
        self::assertArrayNotHasKey('source', $written);
        self::assertArrayNotHasKey('provisioning_state', $written);

        // No community, and no recorded intent to create one.
        self::assertSame([], \BCC\Trust\Onchain\Repositories\GatedGroupRepository::$groups);
        self::assertSame([], \BCC\Trust\Onchain\Repositories\CollectionRepository::$stateWrites);
    }

    public function testAnAddEnablesNoCapability(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        $before = clone \BCC\Trust\Onchain\Repositories\ChainRepository::$chains[4];

        $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertEquals(
            $before,
            \BCC\Trust\Onchain\Repositories\ChainRepository::$chains[4],
            'adding a collection must not change any chain capability'
        );
    }

    // ── Cache invalidation ──────────────────────────────────────────────

    /**
     * Adding a row changes the per-chain census, so the cached counts must
     * go. This is the ONE write in PR 6 that legitimately busts that key.
     */
    public function testASuccessfulAddDropsThePerChainCountsCache(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BccObjectCacheSpy::reset();

        $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        $keys = array_map(
            static fn (array $d): string => (string) $d['key'],
            \BccObjectCacheSpy::$deleted
        );
        self::assertContains('collection_counts_by_chain', $keys);
    }

    /**
     * A REFUSED add changed nothing, so it must not churn the cache either.
     * A bust on every rejected form submission would quietly turn a
     * one-hour cache into no cache at all.
     */
    public function testARefusedAddDropsNothing(): void
    {
        $this->seedChain(4, 'ethereum', 'evm', product: false);
        \BccObjectCacheSpy::reset();

        $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertSame([], \BccObjectCacheSpy::$deleted);
    }

    // ── Atomicity ───────────────────────────────────────────────────────

    /**
     * An unattributable manual add is exactly what the checked-audit
     * contract exists to prevent, so a failed audit must take the row with
     * it rather than leaving an orphan nobody can trace.
     */
    public function testAFailedCheckedAuditRollsTheInsertBack(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Core\Security\AuditLogger::$failChecked = true;

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_WRITE_FAILED, $result['reason']);
        self::assertSame(1, \BCC\Trust\Core\Security\TransactionManager::$rollbacks);
        self::assertSame(
            [],
            array_filter(
                \BCC\Trust\Core\Security\AuditLogger::$rows,
                static fn (array $r): bool => $r['action'] === ManualCollectionIntakeService::AUDIT_ADDED
            ),
            'no add may be recorded as having succeeded'
        );
    }

    public function testAFailedInsertIsReportedAndAuditedAsARefusal(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        \BCC\Trust\Onchain\Repositories\CollectionRepository::$addManualResult = 0;

        $result = $this->service->add('evm', 4, self::EVM_ADDRESS, self::OPERATOR);

        self::assertFalse($result['ok']);
        self::assertSame(ManualCollectionIntakeService::REFUSED_WRITE_FAILED, $result['reason']);
    }

    // ── Audit hygiene ───────────────────────────────────────────────────

    /**
     * A refusal must NOT echo the operator's raw input into a durable row —
     * that would be a write primitive for anyone who can reach the form.
     */
    public function testARefusalAuditNeverCarriesTheSubmittedIdentifier(): void
    {
        $this->seedChain(4, 'ethereum', 'evm');
        $hostile = '0x<script>alert(1)</script>';

        $this->service->add('evm', 4, $hostile, self::OPERATOR);

        $audit = \BCC\Trust\Core\Security\AuditLogger::$rows[0];
        self::assertSame(ManualCollectionIntakeService::AUDIT_REFUSED, $audit['action']);

        $encoded = json_encode($audit['meta']);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('script', $encoded);
        self::assertStringNotContainsString('alert', $encoded);
    }

    public function testEveryRefusalReasonHasOperatorCopyThatIsNotTheRawToken(): void
    {
        foreach ([
            ManualCollectionIntakeService::REFUSED_BAD_FAMILY,
            ManualCollectionIntakeService::REFUSED_CHAIN_NOT_FOUND,
            ManualCollectionIntakeService::REFUSED_CHAIN_INACTIVE,
            ManualCollectionIntakeService::REFUSED_FAMILY_MISMATCH,
            ManualCollectionIntakeService::REFUSED_NO_PRODUCT,
            ManualCollectionIntakeService::REFUSED_NO_MANUAL,
            ManualCollectionIntakeService::REFUSED_BAD_IDENTIFIER,
            ManualCollectionIntakeService::REFUSED_DUPLICATE,
            ManualCollectionIntakeService::REFUSED_NOT_CW721,
            ManualCollectionIntakeService::REFUSED_WRITE_FAILED,
            ManualCollectionIntakeService::REFUSED_UNSUPPORTED_STANDARD,
            ManualCollectionIntakeService::REFUSED_UNAVAILABLE,
            ManualCollectionIntakeService::REFUSED_NO_CONTRACT,
            ManualCollectionIntakeService::REFUSED_NOT_DECLARED,
        ] as $reason) {
            $message = ManualCollectionIntakeService::refusalMessage($reason);
            self::assertNotSame('', $message, $reason);
            self::assertStringNotContainsString('_', $message, $reason . ' renders its raw token');
        }
    }
}
