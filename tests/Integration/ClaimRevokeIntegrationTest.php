<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\Feed\PageClaimBodyHydrator;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-14 (PR A) + F-89, against real MySQL / MariaDB.
 *
 * ClaimRepository::revoke() flips a verified claim to `revoked` — never a
 * DELETE, so a re-claim restores it — together with the claim's page MIRROR
 * rows, but only for pages bound to that claim's entity and only when no other
 * verified claim of the user still binds the page. Its reads are fail-closed:
 * a failed binding read rolls the whole revoke back.
 *
 * The page mirror follows the claims: when the claim it carries ends and the
 * member still owns the page through another one, the row is rewritten to
 * that claim instead of ending with the first wallet.
 *
 * F-89: findManyByIds() returns verified claims only, and the feed drops a
 * `page_claim` item whose claim is no longer verified.
 *
 * The suite uses users 914001/914002, pages 9140xx and deletes only its rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ClaimRepository::class)]
#[CoversClass(FeedHydrationPipeline::class)]
final class ClaimRevokeIntegrationTest extends TestCase
{
    private const USER  = 914001;
    private const OTHER = 914002;

    private const PAGE_V  = 914010;
    private const PAGE_PH = 914011;
    private const PAGE_C1 = 914012;
    private const PAGE_C2 = 914013;

    private int $chain = 0;

    /** @var list<int> */
    private array $validatorIds = [];
    /** @var list<int> */
    private array $collectionIds = [];
    /** @var list<int> */
    private array $walletIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $this->chain = (int) $wpdb->get_var("SELECT id FROM `{$wpdb->prefix}bcc_chains` ORDER BY id ASC LIMIT 1");
        self::assertGreaterThan(0, $this->chain, 'the bootstrap must seed a chain');
        $this->cleanUp();
        if (!function_exists('_prime_post_caches')) {
            eval('function _prime_post_caches(array $ids, bool $updateTermCache = true, bool $updateMetaCache = true): void {}');
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $claims = ClaimRepository::table();
        $wpdb->query($wpdb->prepare("DELETE FROM `{$claims}` WHERE user_id IN (%d, %d)", self::USER, self::OTHER));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->postmeta}` WHERE post_id BETWEEN %d AND %d",
            self::PAGE_V,
            self::PAGE_C2 + 50
        ));
        foreach ($this->validatorIds as $id) {
            $wpdb->delete($wpdb->prefix . 'bcc_onchain_validators', ['id' => $id]);
        }
        foreach ($this->collectionIds as $id) {
            $wpdb->delete($wpdb->prefix . 'bcc_onchain_collections', ['id' => $id]);
        }
        foreach ($this->walletIds as $id) {
            $wpdb->delete($wpdb->prefix . 'bcc_wallet_links', ['id' => $id]);
        }
        $this->validatorIds = $this->collectionIds = $this->walletIds = [];
    }

    // ── fixtures ──────────────────────────────────────────────────────

    private function linkWallet(int $pageId): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => self::USER,
            'post_id'        => $pageId,
            'wallet_address' => 'f14link' . uniqid(),
            'chain_id'       => $this->chain,
            'wallet_type'    => 'validator',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]), $wpdb->last_error);
        return $this->walletIds[] = (int) $wpdb->insert_id;
    }

    private function validator(?int $walletLinkId): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id'   => $walletLinkId,
            'operator_address' => 'f14valoper' . uniqid(),
            'chain_id'         => $this->chain,
            'moniker'          => 'F-14 fixture',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]), $wpdb->last_error);
        return $this->validatorIds[] = (int) $wpdb->insert_id;
    }

    private function collection(?int $walletLinkId): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_collections', [
            'wallet_link_id'   => $walletLinkId,
            'contract_address' => '0xf14' . uniqid(),
            'chain_id'         => $this->chain,
            'collection_name'  => 'F-14 fixture',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]), $wpdb->last_error);
        return $this->collectionIds[] = (int) $wpdb->insert_id;
    }

    private function claim(int $userId, string $type, int $entityId, string $role, string $wallet = '0xclaimwallet', ?int $chain = null): int
    {
        $r = ClaimRepository::upsert($userId, $type, $entityId, $wallet, $chain ?? $this->chain, $role);
        self::assertIsArray($r);
        return $r['id'];
    }

    private function claimStatus(int $claimId): ?string
    {
        global $wpdb;
        $v = $wpdb->get_var($wpdb->prepare('SELECT status FROM `' . ClaimRepository::table() . '` WHERE id = %d', $claimId));
        return $v === null ? null : (string) $v;
    }

    // ── revoke ────────────────────────────────────────────────────────

    public function testAValidatorClaimAndItsPageMirrorAreRevokedTogether(): void
    {
        $v      = $this->validator($this->linkWallet(self::PAGE_V));
        $claim  = $this->claim(self::USER, 'validator', $v, 'operator');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator');

        $r = ClaimRepository::revoke($claim);

        self::assertTrue($r['revoked']);
        self::assertSame(self::USER, $r['user_id']);
        self::assertSame([self::PAGE_V], $r['mirror_page_ids']);
        self::assertSame('revoked', $this->claimStatus($claim), 'kept, not deleted');
        self::assertSame('revoked', $this->claimStatus($mirror));

        self::assertFalse(ClaimRepository::revoke($claim)['revoked'], 'idempotent: a second revoke is a no-op');
    }

    public function testAPlaceholderBoundPageMirrorIsRevoked(): void
    {
        $v = $this->validator(null);
        self::assertTrue(update_post_meta(self::PAGE_PH, '_bcc_onchain_validator_id', (string) $v));
        $claim  = $this->claim(self::USER, 'validator', $v, 'operator');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_PH, 'operator');

        self::assertSame([self::PAGE_PH], ClaimRepository::revoke($claim)['mirror_page_ids']);
        self::assertSame('revoked', $this->claimStatus($mirror));
    }

    public function testOnlyTheRevokedCollectionsOwnPageMirrorFlips(): void
    {
        // ONE wallet created two collections on two pages: the two mirrors
        // share user, wallet, chain and role with BOTH claims.
        $c1 = $this->collection($this->linkWallet(self::PAGE_C1));
        $c2 = $this->collection($this->linkWallet(self::PAGE_C2));
        $claim1  = $this->claim(self::USER, 'collection', $c1, 'creator');
        $claim2  = $this->claim(self::USER, 'collection', $c2, 'creator');
        $mirror1 = $this->claim(self::USER, 'page', self::PAGE_C1, 'creator');
        $mirror2 = $this->claim(self::USER, 'page', self::PAGE_C2, 'creator');

        ClaimRepository::revoke($claim1);

        self::assertSame('revoked', $this->claimStatus($claim1));
        self::assertSame('revoked', $this->claimStatus($mirror1));
        self::assertSame('verified', $this->claimStatus($claim2), 'the other claim is untouched');
        self::assertSame('verified', $this->claimStatus($mirror2), 'the other page keeps its mirror');
    }

    public function testAPageStillHeldThroughAnotherClaimKeepsItsMirror(): void
    {
        // Two collections linked to the SAME page; revoking one leaves the
        // user holding the page through the other.
        $link = $this->linkWallet(self::PAGE_C1);
        $c1 = $this->collection($link);
        $c2 = $this->collection($link);
        $claim1 = $this->claim(self::USER, 'collection', $c1, 'creator');
        $this->claim(self::USER, 'collection', $c2, 'creator');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_C1, 'creator');

        $r = ClaimRepository::revoke($claim1);

        self::assertTrue($r['revoked']);
        self::assertSame([], $r['mirror_page_ids']);
        self::assertSame('verified', $this->claimStatus($mirror));
    }

    public function testAnotherUsersMirrorIsNeverTouched(): void
    {
        $v = $this->validator($this->linkWallet(self::PAGE_V));
        $claim = $this->claim(self::USER, 'validator', $v, 'operator');
        $theirs = $this->claim(self::OTHER, 'page', self::PAGE_V, 'operator');

        ClaimRepository::revoke($claim);

        self::assertSame('verified', $this->claimStatus($theirs));
    }

    public function testAFailedBindingReadRevokesNothing(): void
    {
        $v      = $this->validator($this->linkWallet(self::PAGE_V));
        $claim  = $this->claim(self::USER, 'validator', $v, 'operator');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator');

        $GLOBALS['wpdb']->failQueriesMatching = '/UNION/';
        try {
            ClaimRepository::revoke($claim);
            self::fail('a failed binding read must throw, not read as "no page"');
        } catch (RepositoryReadFailure) {
        } finally {
            $GLOBALS['wpdb']->clearFaultInjection();
        }

        self::assertSame('verified', $this->claimStatus($claim), 'rolled back');
        self::assertSame('verified', $this->claimStatus($mirror));
    }

    public function testRevokingRemovesTheClaimBonusAndAReClaimRestoresIt(): void
    {
        $v = $this->validator($this->linkWallet(self::PAGE_V));
        $claim = $this->claim(self::USER, 'validator', $v, 'operator');
        $before = ClaimRepository::computePageClaimBonus(self::USER);
        self::assertGreaterThan(0.0, $before);

        ClaimRepository::revoke($claim);
        self::assertSame(0.0, ClaimRepository::computePageClaimBonus(self::USER), 'a revoked claim earns no bonus');

        $this->claim(self::USER, 'validator', $v, 'operator');
        self::assertSame('verified', $this->claimStatus($claim), 're-claim restores the same row');
        self::assertSame($before, ClaimRepository::computePageClaimBonus(self::USER));
    }

    public function testAPageMirrorOrUnknownClaimIsNotRevokable(): void
    {
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator');

        self::assertFalse(ClaimRepository::revoke($mirror)['revoked'], 'a mirror is revoked through its claim');
        self::assertFalse(ClaimRepository::revoke(999999999)['revoked']);
        self::assertSame('verified', $this->claimStatus($mirror));
    }

    // ── the page mirror follows the claim that is left ────────────────

    /** Two validators on two chains, both on PAGE_V. @return array{0: int, 1: int} */
    private function twoValidatorsOnOnePage(): array
    {
        $link = $this->linkWallet(self::PAGE_V);

        return [$this->validator($link), $this->validator($link)];
    }

    /** Make a claim one that was not proven by a linked wallet. */
    private function provenBy(int $claimId, string $method, string $wallet, int $chain, ?int $approver): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(ClaimRepository::table(), [
            'wallet_address'      => $wallet,
            'chain_id'            => $chain,
            'verification_method' => $method,
            'verified_by'         => $approver,
        ], ['id' => $claimId]), $wpdb->last_error);
    }

    private function provenOn(int $claimId, string $date): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(ClaimRepository::table(), ['verified_at' => $date], ['id' => $claimId]), $wpdb->last_error);
    }

    private function provenAt(int $claimId): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SELECT verified_at FROM `' . ClaimRepository::table() . '` WHERE id = %d', $claimId));
    }

    /** @return array{status: string, wallet: string, chain: int, role: string, method: string, by: ?int}|null */
    private function row(int $claimId): ?array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, wallet_address, chain_id, claim_role, verification_method, verified_by FROM `' . ClaimRepository::table() . '` WHERE id = %d',
            $claimId
        ));
        self::assertIsArray($rows, $wpdb->last_error);
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];

        return [
            'status' => (string) $r->status,
            'wallet' => (string) $r->wallet_address,
            'chain'  => (int) $r->chain_id,
            'role'   => (string) $r->claim_role,
            'method' => (string) $r->verification_method,
            'by'     => $r->verified_by === null ? null : (int) $r->verified_by,
        ];
    }

    /** @return array{status: string, wallet: string, chain: int, role: string, method: string, by: ?int} */
    private static function verifiedRow(string $wallet, int $chain, string $role = 'operator', string $method = 'wallet', ?int $by = null): array
    {
        return ['status' => 'verified', 'wallet' => $wallet, 'chain' => $chain, 'role' => $role, 'method' => $method, 'by' => $by];
    }

    /**
     * What a wallet removal does to the claims: end each one the wallet
     * proved, then delete the wallet's rows.
     *
     * @return list<int> the pages the member lost
     */
    private function removeWallet(string $wallet, int $chain): array
    {
        $lost = [];
        foreach (ClaimRepository::verifiedEntityClaimIdsForUser(self::USER, $wallet, $chain) as $id) {
            $r = ClaimRepository::revoke($id);
            self::assertTrue($r['revoked']);
            $lost = array_merge($lost, $r['mirror_page_ids']);
        }
        ClaimRepository::deleteByUserAndWallet(self::USER, $wallet, $chain);

        return $lost;
    }

    public function testRemovingTheNewerWalletLeavesThePageWithTheOlderClaim(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $chain2 = $this->chain + 1;
        $older  = $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $this->provenOn($older, '2026-01-02 03:04:05');
        $this->claim(self::USER, 'validator', $v2, 'operator', 'walletB', $chain2);
        $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletB', $chain2);

        self::assertSame([], $this->removeWallet('walletB', $chain2), 'the page is not lost');

        self::assertSame(self::verifiedRow('walletA', $this->chain), $this->row($mirror), 'the mirror carries the claim that is left');
        self::assertSame('2026-01-02 03:04:05', $this->provenAt($mirror), 'and the date it was proven');
        self::assertSame('verified', $this->claimStatus($older));

        self::assertSame([self::PAGE_V], $this->removeWallet('walletA', $this->chain), 'the last claim takes the page with it');
        self::assertNull($this->row($mirror));
    }

    public function testAClaimHeldThroughThePagesPlaceholderKeepsTheMirror(): void
    {
        $byLink        = $this->validator($this->linkWallet(self::PAGE_PH));
        $byPlaceholder = $this->validator(null);
        self::assertTrue(update_post_meta(self::PAGE_PH, '_bcc_onchain_validator_id', (string) $byPlaceholder));
        $this->claim(self::USER, 'validator', $byPlaceholder, 'operator', 'walletA');
        $ending = $this->claim(self::USER, 'validator', $byLink, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_PH, 'operator', 'walletB');

        self::assertSame([], ClaimRepository::revoke($ending)['mirror_page_ids']);
        self::assertSame(self::verifiedRow('walletA', $this->chain), $this->row($mirror));
    }

    public function testRemovingTheOlderWalletLeavesTheMirrorAsItIs(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $chain2 = $this->chain + 1;
        $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $this->claim(self::USER, 'validator', $v2, 'operator', 'walletB', $chain2);
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletB', $chain2);

        self::assertSame([], $this->removeWallet('walletA', $this->chain));
        self::assertSame(self::verifiedRow('walletB', $chain2), $this->row($mirror));

        self::assertSame([self::PAGE_V], $this->removeWallet('walletB', $chain2));
        self::assertNull($this->row($mirror));
    }

    public function testTheMirrorEndsWithTheLastClaimWhenNoWalletIsRemoved(): void
    {
        // The re-verify sweep and staff end claims without deleting a row.
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $older  = $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $newer  = $this->claim(self::USER, 'validator', $v2, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletB');

        self::assertSame([], ClaimRepository::revoke($newer)['mirror_page_ids']);
        self::assertSame('verified', $this->claimStatus($mirror));

        self::assertSame([self::PAGE_V], ClaimRepository::revoke($older)['mirror_page_ids']);
        self::assertSame('revoked', $this->claimStatus($mirror), 'no claim is left');
    }

    public function testAStaffApprovedClaimThatIsLeftGivesTheMirrorItsOwnForm(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $staff = $this->claim(self::USER, 'validator', $v1, 'operator');
        $this->provenBy($staff, 'staff', '', 0, self::OTHER);
        $this->claim(self::USER, 'validator', $v2, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletB');

        self::assertSame([], $this->removeWallet('walletB', $this->chain));

        self::assertSame(self::verifiedRow('', 0, 'operator', 'staff', self::OTHER), $this->row($mirror));
    }

    public function testEndingAStaffApprovedClaimGivesTheMirrorToTheWalletClaim(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $staff  = $this->claim(self::USER, 'validator', $v2, 'operator');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator');
        $this->provenBy($staff, 'staff', '', 0, self::OTHER);
        $this->provenBy($mirror, 'staff', '', 0, self::OTHER);

        self::assertSame([], ClaimRepository::revoke($staff)['mirror_page_ids']);

        self::assertSame(self::verifiedRow('walletA', $this->chain), $this->row($mirror), 'no approver is left behind');
    }

    public function testAProvenClaimOnTheSameWalletKeepsThePageWhenTheWalletGoes(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $proven = $this->claim(self::USER, 'validator', $v2, 'operator', 'walletA');
        $this->provenBy($proven, 'siws', 'walletA', $this->chain, null);
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');

        self::assertSame([], $this->removeWallet('walletA', $this->chain));

        self::assertSame(self::verifiedRow('walletA', $this->chain, 'operator', 'siws'), $this->row($mirror));
    }

    public function testTwoClaimsOnOneWalletBothEndWithIt(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $this->claim(self::USER, 'validator', $v2, 'operator', 'walletA');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');

        self::assertSame([self::PAGE_V], $this->removeWallet('walletA', $this->chain), 'lost once, with the second claim');
        self::assertNull($this->row($mirror));
    }

    public function testAClaimOnAnotherWalletComesBeforeAnOlderOneOnTheSameWallet(): void
    {
        $link = $this->linkWallet(self::PAGE_V);
        $this->claim(self::USER, 'validator', $this->validator($link), 'operator', 'walletA');
        $this->claim(self::USER, 'validator', $this->validator($link), 'operator', 'walletB');
        $this->claim(self::USER, 'validator', $this->validator($link), 'operator', 'walletC');
        $ending = $this->claim(self::USER, 'validator', $this->validator($link), 'operator', 'walletA');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');

        ClaimRepository::revoke($ending);

        self::assertSame(self::verifiedRow('walletB', $this->chain), $this->row($mirror), 'the oldest one on another wallet');
    }

    public function testACollectionPageFollowsTheClaimThatIsLeft(): void
    {
        $link = $this->linkWallet(self::PAGE_C1);
        $c1   = $this->collection($link);
        $c2   = $this->collection($link);
        $this->claim(self::USER, 'collection', $c1, 'creator', 'walletA');
        $this->claim(self::USER, 'collection', $c2, 'creator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_C1, 'creator', 'walletB');

        self::assertSame([], $this->removeWallet('walletB', $this->chain));
        self::assertSame(self::verifiedRow('walletA', $this->chain, 'creator'), $this->row($mirror));

        self::assertSame([self::PAGE_C1], $this->removeWallet('walletA', $this->chain));
        self::assertNull($this->row($mirror));
    }

    public function testAHolderClaimNeverKeepsAnOwnersPage(): void
    {
        $link = $this->linkWallet(self::PAGE_C1);
        $c1   = $this->collection($link);
        $c2   = $this->collection($link);
        $creator = $this->claim(self::USER, 'collection', $c1, 'creator', 'walletA');
        $holder  = $this->claim(self::USER, 'collection', $c2, 'holder', 'walletB');
        $mirror  = $this->claim(self::USER, 'page', self::PAGE_C1, 'creator', 'walletA');

        self::assertSame([self::PAGE_C1], ClaimRepository::revoke($creator)['mirror_page_ids'], 'the page is free again');
        self::assertSame('revoked', $this->claimStatus($mirror));
        self::assertSame('verified', $this->claimStatus($holder), 'the holder claim itself stays');
    }

    public function testEndingAHolderClaimLeavesThePageRowWithWhatIsLeft(): void
    {
        $link = $this->linkWallet(self::PAGE_C1);
        $holderOld = $this->claim(self::USER, 'collection', $this->collection($link), 'holder', 'walletA');
        $this->claim(self::USER, 'collection', $this->collection($link), 'creator', 'walletB');
        $holderNew = $this->claim(self::USER, 'collection', $this->collection($link), 'holder', 'walletC');
        $mirror    = $this->claim(self::USER, 'page', self::PAGE_C1, 'holder', 'walletC');

        self::assertSame([], ClaimRepository::revoke($holderNew)['mirror_page_ids']);
        self::assertSame(self::verifiedRow('walletB', $this->chain, 'creator'), $this->row($mirror), 'an owner claim comes before an older holder one');

        // And with holder claims only, the row stays a holder's row.
        $this->claim(self::USER, 'page', self::PAGE_C1, 'holder', 'walletA');
        ClaimRepository::revoke($this->claim(self::USER, 'collection', $this->collectionIds[1], 'holder', 'walletB'));
        $again = $this->claim(self::USER, 'collection', $this->collectionIds[2], 'holder', 'walletC');
        ClaimRepository::revoke($holderOld);
        self::assertSame(self::verifiedRow('walletC', $this->chain, 'holder'), $this->row($mirror));
        self::assertSame([self::PAGE_C1], ClaimRepository::revoke($again)['mirror_page_ids']);
    }

    public function testAnotherMembersClaimNeverKeepsTheMirror(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $mine   = $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $theirs = $this->claim(self::OTHER, 'validator', $v2, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');

        self::assertSame([self::PAGE_V], ClaimRepository::revoke($mine)['mirror_page_ids']);
        self::assertSame('revoked', $this->claimStatus($mirror));
        self::assertSame('verified', $this->claimStatus($theirs));
    }

    public function testAClaimOnAnotherPageNeverKeepsTheMirror(): void
    {
        $ending = $this->claim(self::USER, 'validator', $this->validator($this->linkWallet(self::PAGE_V)), 'operator', 'walletA');
        $elsewhere = $this->validator(null);
        self::assertTrue(update_post_meta(self::PAGE_PH, '_bcc_onchain_validator_id', (string) $elsewhere));
        $this->claim(self::USER, 'validator', $elsewhere, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletA');

        self::assertSame([self::PAGE_V], ClaimRepository::revoke($ending)['mirror_page_ids']);
        self::assertSame('revoked', $this->claimStatus($mirror));
    }

    public function testAFailedRewriteOrReadChangesNothing(): void
    {
        [$v1, $v2] = $this->twoValidatorsOnOnePage();
        $this->claim(self::USER, 'validator', $v1, 'operator', 'walletA');
        $newer  = $this->claim(self::USER, 'validator', $v2, 'operator', 'walletB');
        $mirror = $this->claim(self::USER, 'page', self::PAGE_V, 'operator', 'walletB');

        foreach (['the rewrite' => '/^\s*UPDATE.*wallet_address/is', 'the look for the claim that is left' => '/verified_by.*FOR UPDATE/is'] as $what => $pattern) {
            $threw = false;
            $GLOBALS['wpdb']->failQueriesMatching = $pattern;
            try {
                ClaimRepository::revoke($newer);
            } catch (\RuntimeException) {
                $threw = true;
            } finally {
                $GLOBALS['wpdb']->clearFaultInjection();
            }

            self::assertTrue($threw, "a failure of {$what} must throw");
            self::assertSame('verified', $this->claimStatus($newer), "{$what}: rolled back");
            self::assertSame(self::verifiedRow('walletB', $this->chain), $this->row($mirror), "{$what}: rolled back");
        }
    }

    // ── F-14 PR B1 ────────────────────────────────────────────────────

    public function testRevokeReturnsEveryBoundPage(): void
    {
        // Wallet leg AND placeholder leg: both pages' read models resync.
        $v = $this->validator($this->linkWallet(self::PAGE_V));
        self::assertTrue(update_post_meta(self::PAGE_PH, '_bcc_onchain_validator_id', (string) $v));
        $claim = $this->claim(self::USER, 'validator', $v, 'operator');

        $r = ClaimRepository::revoke($claim);

        $bound = $r['bound_page_ids'];
        sort($bound);
        self::assertSame([self::PAGE_V, self::PAGE_PH], $bound);
        self::assertSame([], $r['mirror_page_ids'], 'no mirror rows existed');
    }

    public function testRevokeRefusesToRunInsideATransactionManagerTransaction(): void
    {
        // Its own START TRANSACTION would implicitly COMMIT the outer one.
        $v     = $this->validator($this->linkWallet(self::PAGE_V));
        $claim = $this->claim(self::USER, 'validator', $v, 'operator');

        try {
            \BCC\Trust\Core\Security\TransactionManager::run(static function () use ($claim): void {
                ClaimRepository::revoke($claim);
            });
            self::fail('revoke() inside TransactionManager::run must be refused');
        } catch (\LogicException $e) {
            self::assertStringContainsString('must not run inside an open one', $e->getMessage());
        }

        self::assertSame('verified', $this->claimStatus($claim), 'refused before any write');
        self::assertFalse(\BCC\Trust\Core\Security\TransactionManager::isInRunTransaction());
    }

    public function testRevokeRefusesToRunInsideAnyOpenTransaction(): void
    {
        // Not only a TransactionManager one: the connection is asked (F-599),
        // and before the claim id is looked at.
        global $wpdb;
        $v     = $this->validator($this->linkWallet(self::PAGE_V));
        $claim = $this->claim(self::USER, 'validator', $v, 'operator');

        foreach ([$claim, 0] as $id) {
            self::assertNotFalse($wpdb->query('START TRANSACTION'));
            try {
                ClaimRepository::revoke($id);
                self::fail("revoke({$id}) inside an open transaction must be refused");
            } catch (\LogicException $e) {
                self::assertStringContainsString('ClaimRepository::revoke', $e->getMessage());
            }
            self::assertSame(\BCC\Core\DB\TransactionState::INSIDE, \BCC\Core\DB\TransactionState::current(), 'the open transaction is left open');
            $wpdb->query('ROLLBACK');
        }

        self::assertSame('verified', $this->claimStatus($claim), 'refused before any write');
    }

    // ── F-89 ──────────────────────────────────────────────────────────

    public function testFindManyByIdsReturnsVerifiedClaimsOnly(): void
    {
        $v1 = $this->validator($this->linkWallet(self::PAGE_V));
        $v2 = $this->validator(null);
        $kept    = $this->claim(self::USER, 'validator', $v1, 'operator');
        $revoked = $this->claim(self::USER, 'validator', $v2, 'operator');
        ClaimRepository::revoke($revoked);

        self::assertSame([$kept], array_keys(ClaimRepository::findManyByIds([$kept, $revoked])));
    }

    public function testTheFeedDropsAPageClaimWhoseClaimWasRevoked(): void
    {
        $v1 = $this->validator($this->linkWallet(self::PAGE_V));
        $v2 = $this->validator(null);
        $kept    = $this->claim(self::USER, 'validator', $v1, 'operator');
        $revoked = $this->claim(self::USER, 'validator', $v2, 'operator');
        ClaimRepository::revoke($revoked);

        // The activity wp_posts point at the claims through sidecar meta.
        update_post_meta(self::PAGE_C2 + 1, '_bcc_activity_sidecar_id', (string) $kept);
        update_post_meta(self::PAGE_C2 + 2, '_bcc_activity_sidecar_id', (string) $revoked);

        $out = $this->hydrateBodies([
            ['post_kind' => 'page_claim', 'external_id' => self::PAGE_C2 + 1, 'body' => []],
            ['post_kind' => 'page_claim', 'external_id' => self::PAGE_C2 + 2, 'body' => []],
            ['post_kind' => 'page_claim', 'external_id' => self::PAGE_C2 + 3, 'body' => []],
        ]);

        $ext = array_map(static fn (array $i): int => (int) $i['external_id'], $out);
        self::assertSame([self::PAGE_C2 + 1, self::PAGE_C2 + 3], $ext, 'the revoked claim\'s item is dropped');
        self::assertSame($kept, $out[0]['body']['claim_id'], 'control: a verified claim is hydrated');
        self::assertSame([], $out[1]['body'], 'an item with no sidecar link is left as before');
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrateBodies(array $items): array
    {
        $ref      = new \ReflectionClass(FeedHydrationPipeline::class);
        $pipeline = $ref->newInstanceWithoutConstructor();
        $blank    = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $deps     = [
            'gifRepo'                => $blank(\BCC\Trust\Core\Repositories\GifRepository::class),
            'mentionOverlay'         => $blank(\BCC\Trust\Core\Services\Mentions\MentionOverlayService::class),
            'watchBatchBodyHydrator' => $blank(\BCC\Trust\Core\Services\Feed\WatchBatchBodyHydrator::class),
            'pageClaimBodyHydrator'  => new PageClaimBodyHydrator(),
            'photoBodyHydrator'      => $blank(\BCC\Trust\Core\Services\Feed\PhotoBodyHydrator::class),
            'gifBodyHydrator'        => $blank(\BCC\Trust\Core\Services\Feed\GifBodyHydrator::class),
            'reviewBodyHydrator'     => $blank(\BCC\Trust\Core\Services\Feed\ReviewBodyHydrator::class),
        ];
        foreach ($deps as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue($pipeline, $value);
        }
        $m = $ref->getMethod('hydrateBodies');
        $m->setAccessible(true);
        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke($pipeline, $items);
        return $out;
    }
}
