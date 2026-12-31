<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Tests\Integration\PeepSoUsersTableFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * The page-candidate query, against real SQL: `status` must not decide
 * eligibility, and the non-membership guards must still exclude.
 *
 * This is the behavioural half of
 * ValidatorPageExistenceIndependentOfMembershipTest. That suite asserts the
 * scope resolver by value and the absence of a `status` predicate in the
 * source; this one runs the query and proves an `inactive` row is actually
 * returned as a candidate.
 *
 * Which rows the repository offers is tested here; the page job itself, end to
 * end, in ValidatorPageMadeAfterItsClaimIntegrationTest.
 *
 * ⛔ `bcc_chains` is NOT truncated. The bootstrap seeds it, other suites
 * depend on those rows, and the candidate query INNER JOINs it, so the
 * fixtures attach to a chain that is already there.
 */
#[Group('integration')]
#[Group('mariadb')]
final class ValidatorPageCandidateStatusIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private int $chainId = 0;

    protected function setUp(): void
    {
        global $wpdb;

        foreach (['bcc_onchain_validators', 'bcc_wallet_links', 'bcc_onchain_claims'] as $table) {
            $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . $table . '`');
        }

        $this->ensurePeepSoUsersTable();

        // Attach to a seeded chain rather than inventing one: the query
        // INNER JOINs bcc_chains, and that table carries a UNIQUE slug.
        $this->chainId = (int) $wpdb->get_var(
            'SELECT id FROM `' . $wpdb->prefix . 'bcc_chains` ORDER BY id ASC LIMIT 1'
        );
        self::assertGreaterThan(0, $this->chainId, 'the bootstrap must seed at least one chain');

        $wpdb->query(
            "DELETE FROM `{$wpdb->postmeta}` WHERE meta_key = '_bcc_onchain_validator_id'"
        );
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->posts}` WHERE ID BETWEEN %d AND %d", self::PAGE, self::PAGE + 9));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id BETWEEN %d AND %d", self::PAGE, self::PAGE + 9));
    }

    protected function tearDown(): void
    {
        $this->dropPeepSoUsersTable();
    }

    private const PAGE   = 910001;
    private const MEMBER = 7701;

    /** A verified wallet of a member; $page is the page the link names (0 = none, as every link since the mark exists). */
    private function seedWallet(int $userId, string $address, int $page = 0): int
    {
        global $wpdb;

        $ok = $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id' => $userId, 'post_id' => $page, 'wallet_address' => $address, 'chain_id' => $this->chainId,
            'wallet_type' => 'user', 'verified_at' => '2026-06-01 00:00:00',
        ]);
        self::assertNotFalse($ok, 'fixture wallet must insert');

        return (int) $wpdb->insert_id;
    }

    private function seedPage(int $pageId, ?string $kind, string $status = 'publish'): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $pageId, 'post_type' => 'peepso-page', 'post_status' => $status]));
        if ($kind !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $pageId, 'meta_key' => '_bcc_page_type', 'meta_value' => $kind]));
        }
    }

    private function seedClaim(int $userId, int $validatorId, string $wallet, string $status = 'verified', string $method = 'wallet'): void
    {
        global $wpdb;

        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id' => $userId, 'entity_type' => 'validator', 'entity_id' => $validatorId, 'wallet_address' => $wallet,
            'chain_id' => $this->chainId, 'claim_role' => 'operator', 'status' => $status, 'verified_at' => '2026-06-01 00:00:00',
            'created_at' => '2026-06-01 00:00:00', 'verification_method' => $method,
        ]);
        self::assertNotFalse($ok, 'fixture claim must insert');
    }

    /**
     * The list, its count and the count of the unclear ones, in one look.
     *
     * @param list<int> $candidates
     */
    private function assertPageless(array $candidates, int $unclear = 0): void
    {
        self::assertSame($candidates, self::ids(ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, null)));
        self::assertSame(count($candidates), ValidatorRepository::countMissingPlaceholderPage($this->chainId));
        self::assertSame(count($candidates), ValidatorRepository::countMissingPlaceholderPage(null));
        self::assertSame($unclear, ValidatorRepository::countUnclearPlaceholderPage($this->chainId));
        self::assertSame($unclear, ValidatorRepository::countUnclearPlaceholderPage(null));
    }

    /** @return int inserted validator id */
    private function seedValidator(string $address, string $status, ?int $walletLinkId = null): int
    {
        global $wpdb;

        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'operator_address' => $address,
            'chain_id'         => $this->chainId,
            'moniker'          => 'fixture ' . $address,
            'status'           => $status,
            'wallet_link_id'   => $walletLinkId,
            'fetched_at'       => '2026-06-01 00:00:00',
            'expires_at'       => '2026-06-01 04:00:00',
        ]);
        // ⚠ $wpdb->insert returns false silently on a rejected row; assert it.
        self::assertNotFalse($ok, "fixture insert must succeed for {$address}");

        return (int) $wpdb->insert_id;
    }

    private function givePage(int $validatorId, int $postId): void
    {
        global $wpdb;

        $ok = $wpdb->insert($wpdb->postmeta, [
            'post_id'    => $postId,
            'meta_key'   => '_bcc_onchain_validator_id',
            'meta_value' => (string) $validatorId,
        ]);
        self::assertNotFalse($ok, 'fixture page meta must insert');
    }

    /** @param list<object> $rows */
    private static function ids(array $rows): array
    {
        return array_map(static fn (object $r): int => (int) $r->id, $rows);
    }

    /**
     * ⭐ THE POINT OF THE CHANGE. With no allowlist, an `inactive` validator
     * is a candidate exactly like an `active` one. Production 2026-11-04 had
     * 51 such rows that could never get a page.
     */
    public function testAnInactiveValidatorIsAPageCandidate(): void
    {
        $inactive = $this->seedValidator('fixturevaloper1inactive', 'inactive');
        $active   = $this->seedValidator('fixturevaloper1active', 'active');

        $rows = ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, null);
        $ids  = self::ids($rows);

        self::assertContains($inactive, $ids, 'an inactive validator must be offered a page');
        self::assertContains($active, $ids);
        self::assertCount(2, $ids);
    }

    /** On THORChain a row gets its page in the run in which the node list returns it. */
    public function testAThorchainRowWaitsForTheNodeList(): void
    {
        $this->useChainOfType("= 'thorchain'");
        $row = $this->seedValidator('thor1fixture', 'inactive', $this->seedWallet(self::MEMBER, 'thor1fixture'));
        $this->assertPageless([]);

        self::assertTrue(ValidatorRepository::markIndexed($this->chainId, ['thor1fixture'], '2026-06-01 08:00:00'));

        $this->assertPageless([$row]);
    }

    /** Every other network: the page doesn't wait for a list. */
    public function testARowOfAnotherNetworkDoesNotWait(): void
    {
        $this->useChainOfType("<> 'thorchain'");
        $row = $this->seedValidator('fixturevaloper1fixture', 'inactive', $this->seedWallet(self::MEMBER, 'fixture1fixture'));

        $this->assertPageless([$row]);
    }

    private function useChainOfType(string $condition): void
    {
        global $wpdb;

        $this->chainId = (int) $wpdb->get_var("SELECT id FROM `{$wpdb->prefix}bcc_chains` WHERE chain_type {$condition} ORDER BY id LIMIT 1");
        self::assertGreaterThan(0, $this->chainId, 'the bootstrap must seed this network');
    }

    /** The status is still carried to the caller, it just does not filter. */
    public function testTheStatusIsReturnedButDoesNotFilter(): void
    {
        $inactive = $this->seedValidator('fixturevaloper1carried', 'inactive');

        $rows = ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, null);

        self::assertCount(1, $rows);
        self::assertSame($inactive, (int) $rows[0]->id);
        self::assertSame('inactive', $rows[0]->status);
    }

    /**
     * ⛔ The guards that are NOT about membership must keep excluding, or
     * widening the allowlist would also mint for rows that already have a
     * page: a published one, or one in the trash.
     */
    public function testRowsWithAPageAreStillExcluded(): void
    {
        $paged   = $this->seedValidator('fixturevaloper1paged', 'inactive');
        $trashed = $this->seedValidator('fixturevaloper1trashed', 'active');
        $open    = $this->seedValidator('fixturevaloper1open', 'inactive');

        $this->givePage($paged, self::PAGE);
        $this->seedPage(self::PAGE + 1, 'validator', 'trash');
        $this->givePage($trashed, self::PAGE + 1);

        $this->assertPageless([$open]);

        // A broken mark names no validator, and hides none.
        global $wpdb;
        foreach ([null, '', 'x'] as $value) {
            $wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE + 2, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => $value]);
        }
        $this->assertPageless([$open]);
    }

    /** A linked wallet is not a page: every validator gets a page to claim. */
    public function testALinkedWalletAloneIsNotAPage(): void
    {
        $first  = $this->seedValidator('fixturevaloper1first', 'active', $this->seedWallet(self::MEMBER, 'fixture1a'));
        $second = $this->seedValidator('fixturevaloper1second', 'active', $this->seedWallet(self::MEMBER + 1, 'fixture1b'));
        $gone   = $this->seedValidator('fixturevaloper1gone', 'active', 4242); // the wallet was removed

        $this->assertPageless([$first, $second, $gone]);

        $this->givePage($second, self::PAGE);
        $this->assertPageless([$first, $gone]);
    }

    /**
     * Links made before the page mark existed name the page themselves.
     *
     * @return array<string, array{string|null, bool, bool, int}> kind of the named page, does it exist, may the validator get a page, unclear
     */
    public static function namedPages(): array
    {
        return [
            'this validator\'s page'     => ['validator', true, false, 0],
            'a project page'             => ['builder', true, true, 0],
            'a creator page'             => ['nft', true, true, 0],
            'a page that says nothing'   => [null, true, false, 1],
            'a page deleted for good'    => ['validator', false, true, 0],
        ];
    }

    #[DataProvider('namedPages')]
    public function testThePageAWalletNamesMustBeThisValidators(?string $kind, bool $exists, bool $getsPage, int $unclear): void
    {
        if ($exists) {
            $this->seedPage(self::PAGE, $kind);
        }
        $id = $this->seedValidator('fixturevaloper1named', 'active', $this->seedWallet(self::MEMBER, 'fixture1a', self::PAGE));

        $this->assertPageless($getsPage ? [$id] : [], $unclear);
    }

    public function testAnotherValidatorsPageIsNotThisValidatorsPage(): void
    {
        $owner = $this->seedValidator('fixturevaloper1owner', 'active');
        $this->seedPage(self::PAGE, 'validator');
        $this->givePage($owner, self::PAGE);
        $id = $this->seedValidator('fixturevaloper1other', 'active', $this->seedWallet(self::MEMBER, 'fixture1a', self::PAGE));

        $this->assertPageless([$id]);
    }

    public function testTwoValidatorsOnOneWalletWithAnUnmarkedPageAreLeftOutAndCounted(): void
    {
        $this->seedPage(self::PAGE, 'validator');
        $link = $this->seedWallet(self::MEMBER, 'fixture1a', self::PAGE);
        $this->seedValidator('fixturevaloper1one', 'active', $link);
        $this->seedValidator('fixturevaloper1two', 'active', $link);

        $this->assertPageless([], 2);
    }

    // ── who has rights on the new page ─────────────────────────────────

    /** The page the job would make: published, marked for the validator. */
    private function operatorOfNewPage(int $validatorId): array
    {
        $this->givePage($validatorId, self::PAGE);

        return ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE);
    }

    /** A claim that still stands counts on the new page, as on every page of that validator. */
    public function testAStandingClaimCountsOnTheNewPage(): void
    {
        $link = $this->seedWallet(self::MEMBER, 'fixture1a');
        $id   = $this->seedValidator('fixturevaloper1standing', 'active', $link);
        $this->seedClaim(self::MEMBER, $id, 'fixture1a');

        $this->assertPageless([$id]);
        self::assertSame(['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::MEMBER], $this->operatorOfNewPage($id));
    }

    /** An owner linked by staff never had a wallet on the claim: nothing to wait for. */
    public function testAStaffClaimNeedsNoWallet(): void
    {
        $id = $this->seedValidator('fixturevaloper1staff', 'active');
        $this->seedClaim(self::MEMBER, $id, '', 'verified', 'staff');

        $this->assertPageless([$id]);
    }

    /** @return array<string, array{string}> */
    public static function endedClaims(): array
    {
        return ['revoked' => ['revoked'], 'pending' => ['pending']];
    }

    #[DataProvider('endedClaims')]
    public function testAClaimThatDoesNotStandGivesNobodyRights(string $status): void
    {
        $id = $this->seedValidator('fixturevaloper1ended', 'active', $this->seedWallet(self::MEMBER, 'fixture1a'));
        $this->seedClaim(self::MEMBER, $id, 'fixture1a', $status);

        $this->assertPageless([$id]);
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, $this->operatorOfNewPage($id)['state']);
    }

    /** Neither does a linked wallet without a claim. */
    public function testALinkedWalletGivesNobodyRights(): void
    {
        $id = $this->seedValidator('fixturevaloper1linked', 'active', $this->seedWallet(self::MEMBER, 'fixture1a'));

        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, $this->operatorOfNewPage($id)['state']);
    }

    /**
     * A verified claim whose wallet is gone (removed, or its member deleted),
     * or belongs to someone else now: no page until something has ended the
     * claim, so nobody can hold rights on a new page through it.
     */
    public function testAClaimWithoutItsWalletWaitsUntilItHasEnded(): void
    {
        global $wpdb;

        $id = $this->seedValidator('fixturevaloper1waiting', 'active', 4242);
        $this->seedClaim(self::MEMBER, $id, 'fixture1a');
        $this->assertPageless([], 1);

        $this->seedWallet(self::MEMBER + 1, 'fixture1a');
        $this->assertPageless([], 1);

        // Theirs again, but not proven.
        $wpdb->update($wpdb->prefix . 'bcc_wallet_links', ['user_id' => self::MEMBER, 'verified_at' => null], ['wallet_address' => 'fixture1a']);
        $this->assertPageless([], 1);

        $wpdb->update($wpdb->prefix . 'bcc_onchain_claims', ['status' => 'revoked'], ['entity_id' => $id]);
        $this->assertPageless([$id]);
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, $this->operatorOfNewPage($id)['state']);
    }

    /** A member PeepSo has banned gets no rights through a new page either: none is made while the claim stands. */
    public function testNoPageIsMadeOnTheClaimOfABannedMember(): void
    {
        global $wpdb;

        $users = $wpdb->prefix . 'peepso_users';
        $id    = $this->seedValidator('fixturevaloper1banned', 'active', $this->seedWallet(self::MEMBER, 'fixture1a'));
        $this->seedClaim(self::MEMBER, $id, 'fixture1a');
        self::assertNotFalse($wpdb->insert($users, ['usr_id' => self::MEMBER, 'usr_role' => 'ban']));

        try {
            $this->assertPageless([], 1);

            $wpdb->update($users, ['usr_role' => 'member'], ['usr_id' => self::MEMBER]);
            $this->assertPageless([$id]);
        } finally {
            $wpdb->delete($users, ['usr_id' => self::MEMBER]);
        }
    }

    /** Both stopped networks, whatever the row's status; the count agrees. */
    public function testAValidatorOnAStoppedNetworkGetsNoNewPage(): void
    {
        $this->seedValidator('starsvaloper1fixture', 'active');
        $this->seedValidator('kujiravaloper1fixture', 'inactive');
        $running = $this->seedValidator('cosmosvaloper1fixture', 'active');

        self::assertSame([$running], self::ids(ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, null)));
        self::assertSame([$running], self::ids(ValidatorRepository::findMissingPlaceholderPage(null, 50, 0, null)));
        self::assertSame(1, ValidatorRepository::countMissingPlaceholderPage($this->chainId));
        self::assertSame(1, ValidatorRepository::countMissingPlaceholderPage(null));
    }

    /**
     * The old, fetch-scoped behaviour is still available and still exact —
     * the manual CLI path and any future caller can still pass a list.
     */
    public function testAnExplicitAllowlistStillRestrictsToThoseIds(): void
    {
        $a = $this->seedValidator('fixturevaloper1aaa', 'inactive');
        $b = $this->seedValidator('fixturevaloper1bbb', 'active');

        $ids = self::ids(ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, [$a]));

        self::assertSame([$a], $ids);
        self::assertNotContains($b, $ids);
    }

    /** ⛔ Empty means mint none, and must never widen back to everything. */
    public function testAnEmptyAllowlistReturnsNothing(): void
    {
        $this->seedValidator('fixturevaloper1empty', 'inactive');

        self::assertSame(
            [],
            ValidatorRepository::findMissingPlaceholderPage($this->chainId, 50, 0, [])
        );
    }

    /** A row on another chain is never offered under this chain's id. */
    public function testTheQueryStaysScopedToTheChain(): void
    {
        global $wpdb;

        $mine  = $this->seedValidator('fixturevaloper1mine', 'inactive');
        $other = (int) $wpdb->get_var(
            'SELECT id FROM `' . $wpdb->prefix . 'bcc_chains` WHERE id <> ' . $this->chainId . ' ORDER BY id ASC LIMIT 1'
        );

        if ($other <= 0) {
            self::markTestSkipped('the harness seeded only one chain');
        }

        $ids = self::ids(ValidatorRepository::findMissingPlaceholderPage($other, 50, 0, null));

        self::assertNotContains($mine, $ids);
    }
}
