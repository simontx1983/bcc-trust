<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletLeftoverRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's ended owner row on a page outlives their wallet for exactly as
 * long as they are still the page's author, without the wallet's address: it
 * is what lets the repair job free the page. It counts for nothing else.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ClaimRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageFreedWithItsClaimIntegrationTest extends TestCase
{
    private const MEMBER = 975001;
    private const NEXT   = 975002;
    private const PAGE   = 975101;
    private const PAGE_2 = 975102;
    private const WALLET = 'cosmos1pagefreed';
    private const SLUG   = 'pagefreed-test';

    private MysqliWpdb $db;
    private int $chain;
    /** @var array<int, int> page => validator */
    private array $validators = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->db = $GLOBALS['wpdb'];
        if ($this->db->get_var($this->db->prepare('SHOW TABLES LIKE %s', SignalRepository::table())) !== SignalRepository::table()) {
            SignalRepository::install_own_table();
        }
        $this->cleanUp();
        foreach ([self::MEMBER, self::NEXT] as $id) {
            $this->insert($this->db->users, ['ID' => $id, 'user_login' => 'pagefreed' . $id]);
        }
        $this->insert(ChainRepository::table(), ['slug' => self::SLUG, 'name' => self::SLUG, 'chain_type' => 'cosmos', 'is_active' => 1]);
        $this->chain = $this->db->insert_id;
        foreach ([self::PAGE, self::PAGE_2] as $page) {
            $this->insert($this->db->posts, ['ID' => $page, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => self::MEMBER]);
            $this->insert($this->db->prefix . 'bcc_onchain_validators', [
                'wallet_link_id' => null, 'operator_address' => 'pagefreed-' . $page, 'chain_id' => $this->chain,
                'moniker' => 'Pagefreed', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            ]);
            $this->validators[$page] = $this->db->insert_id;
            $this->insert($this->db->postmeta, ['post_id' => $page, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validators[$page]]);
            $this->claim('validator', $this->validators[$page]);
            $this->claim('page', $page);
        }
    }

    protected function tearDown(): void
    {
        $this->db->clearFaultInjection();
        $this->db->query('ROLLBACK');
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $members = self::MEMBER . ', ' . self::NEXT;
        $pages   = self::PAGE . ', ' . self::PAGE_2;
        foreach ([ClaimRepository::table(), WalletRepository::table()] as $table) {
            $this->db->query("DELETE FROM `{$table}` WHERE user_id IN ({$members})");
        }
        $this->db->query("DELETE FROM `{$this->db->users}` WHERE ID IN ({$members})");
        $this->db->query("DELETE FROM `{$this->db->posts}` WHERE ID IN ({$pages})");
        $this->db->query("DELETE FROM `{$this->db->postmeta}` WHERE post_id IN ({$pages})");
        $this->db->query("DELETE FROM `{$this->db->prefix}bcc_onchain_validators` WHERE moniker = 'Pagefreed'");
        $this->db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = '" . self::SLUG . "'");
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($this->db->insert($table, $row), "fixture {$table}: {$this->db->last_error}");
    }

    private function claim(string $type, int $entity, string $status = 'revoked', string $method = 'wallet', ?string $wallet = null, ?int $chain = null): void
    {
        $this->insert(ClaimRepository::table(), [
            'user_id' => self::MEMBER, 'entity_type' => $type, 'entity_id' => $entity,
            'wallet_address' => $wallet ?? self::WALLET, 'chain_id' => $chain ?? $this->chain, 'claim_role' => 'operator',
            'status' => $status, 'verification_method' => $method, 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function author(int $page, int $user): void
    {
        self::assertSame(1, $this->db->query("UPDATE `{$this->db->posts}` SET post_author = {$user} WHERE ID = {$page}"));
    }

    private function removeWallet(): int
    {
        return ClaimRepository::purgeDisconnectedWallet(self::MEMBER, self::WALLET, $this->chain, self::SLUG);
    }

    /** @return list<string> the member's rows as "type:entity:status:address:chain" */
    private function rows(): array
    {
        return $this->db->get_col('SELECT CONCAT_WS(\':\', entity_type, entity_id, status, wallet_address, chain_id) FROM `' . ClaimRepository::table()
            . '` WHERE user_id = ' . self::MEMBER . ' ORDER BY entity_type, entity_id');
    }

    private static function kept(int $page): string
    {
        return "page:{$page}:revoked::0";
    }

    /** @return list<int> */
    private static function toFree(): array
    {
        return array_values(array_intersect(ClaimRepository::pagesOwnedByDepartedAuthors(self::PAGE - 1, 20), [self::PAGE, self::PAGE_2]));
    }

    // ── what stays, and until when ──────────────────────────────────────

    public function testThePageCanStillBeFreedAfterTheWalletIsGone(): void
    {
        $this->author(self::PAGE_2, 0); // this one was freed with the claim

        self::assertSame(3, $this->removeWallet());

        self::assertSame([self::kept(self::PAGE)], $this->rows(), 'only the page still in their name, without the wallet');
        self::assertTrue(ClaimRepository::userHadRevokedOwnerRowOnPage(self::MEMBER, self::PAGE));
        self::assertSame([self::PAGE], self::toFree());
    }

    /** Two such rows for one member: the address is not what makes a row unique. */
    public function testTwoPagesOfOneMemberBothStay(): void
    {
        self::assertSame(2, $this->removeWallet());

        self::assertSame([self::kept(self::PAGE), self::kept(self::PAGE_2)], $this->rows());
        self::assertSame([self::PAGE, self::PAGE_2], self::toFree());
    }

    public function testAPageGivenToSomebodyElseKeepsNoRow(): void
    {
        $this->author(self::PAGE, self::NEXT);
        $this->author(self::PAGE_2, 0);

        self::assertSame(4, $this->removeWallet());
        self::assertSame([], $this->rows());
        self::assertSame([], self::toFree());
    }

    /** Only an ENDED row stays: one that still says "verified" goes with the wallet that proved it. */
    public function testAVerifiedPageRowIsNotKept(): void
    {
        $this->db->query('UPDATE `' . ClaimRepository::table() . "` SET status = 'verified' WHERE user_id = " . self::MEMBER . " AND entity_type = 'page' AND entity_id = " . self::PAGE);

        self::assertSame(3, $this->removeWallet());

        self::assertSame([self::kept(self::PAGE_2)], $this->rows());
    }

    /** Only this wallet's rows are touched, with and without a known chain. */
    public function testRowsOfAnotherChainOrMethodStayAsTheyAre(): void
    {
        $table = ClaimRepository::table();
        $this->db->query("UPDATE `{$table}` SET chain_id = 4242 WHERE user_id = " . self::MEMBER . ' AND entity_type = \'page\' AND entity_id = ' . self::PAGE);
        $this->db->query("UPDATE `{$table}` SET verification_method = 'siws' WHERE user_id = " . self::MEMBER . ' AND entity_type = \'page\' AND entity_id = ' . self::PAGE_2);

        self::assertSame(2, $this->removeWallet());
        self::assertSame(['page:' . self::PAGE . ':revoked:' . self::WALLET . ':4242', 'page:' . self::PAGE_2 . ':revoked:' . self::WALLET . ':' . $this->chain], $this->rows());

        self::assertSame(0, ClaimRepository::deleteByUserAndWallet(self::MEMBER, self::WALLET), 'an unknown chain: the wallet on every chain');
        self::assertSame(self::kept(self::PAGE), $this->rows()[0]);
    }

    public function testAFailedStepChangesNothing(): void
    {
        $before = $this->rows();
        foreach (['/^\s*UPDATE ' . ClaimRepository::table() . '/', '/^\s*DELETE FROM ' . ClaimRepository::table() . '/', '/^COMMIT/'] as $fails) {
            $this->db->failQueriesMatching = $fails;
            try {
                $this->removeWallet();
                self::fail($fails . ': must not count as done');
            } catch (\RuntimeException) {
            }
            self::assertSame(1, $this->db->injectedFailures, $fails);
            $this->db->clearFaultInjection();
            self::assertSame($before, $this->rows(), $fails);
        }
        self::assertSame(2, $this->removeWallet(), 'control: it works afterwards');
    }

    // ── the end of the kept row ─────────────────────────────────────────

    public function testTheRowGoesOnceThePageIsNoLongerTheirs(): void
    {
        $this->removeWallet();

        ClaimRepository::deleteRowsOfFormerAuthors(self::PAGE);
        ClaimRepository::deleteRowsOfFormerAuthors();
        self::assertCount(2, $this->rows(), 'still the author: it stays');

        $this->author(self::PAGE, 0);
        $this->author(self::PAGE_2, self::NEXT);
        foreach (['/^\s*SELECT id FROM ' . ClaimRepository::table() . '/', '/^\s*DELETE FROM ' . ClaimRepository::table() . '/'] as $fails) {
            $this->db->failQueriesMatching = $fails;
            ClaimRepository::deleteRowsOfFormerAuthors();
            self::assertSame(1, $this->db->injectedFailures, $fails);
            $this->db->clearFaultInjection();
            self::assertCount(2, $this->rows(), 'a failure throws nothing and deletes nothing');
        }

        ClaimRepository::deleteRowsOfFormerAuthors(self::PAGE);
        self::assertSame([self::kept(self::PAGE_2)], $this->rows(), 'only the page asked for');
        ClaimRepository::deleteRowsOfFormerAuthors();
        self::assertSame([], $this->rows());
    }

    /**
     * Staff give the page to somebody else and later back to the first
     * member. Then it is theirs, given on purpose, and nothing frees it.
     */
    public function testAPageGivenAwayAndBackByHandIsTheirs(): void
    {
        foreach ([self::PAGE, null] as $asked) { // the page's own look, and the sweep's
            $this->removeWallet();
            self::assertSame([self::PAGE, self::PAGE_2], self::toFree(), 'control: until then it is freed');

            $this->author(self::PAGE, self::NEXT);
            ClaimRepository::deleteRowsOfFormerAuthors($asked);
            $this->author(self::PAGE, self::MEMBER);

            self::assertFalse(ClaimRepository::userHadRevokedOwnerRowOnPage(self::MEMBER, self::PAGE));
            self::assertSame([self::PAGE_2], self::toFree());
            $this->tearDown();
            $this->setUp();
        }
    }

    /** Between the look and the delete the page came back to them, or they claimed it again: the delete looks once more itself. */
    public function testAChangeJustBeforeTheDeleteIsSeen(): void
    {
        $claims  = ClaimRepository::table();
        $changes = [
            'the page is theirs again' => "UPDATE `{$this->db->posts}` SET post_author = " . self::MEMBER . ' WHERE ID = ' . self::PAGE,
            'the row holds a claim'    => "UPDATE `{$claims}` SET status = 'verified' WHERE entity_type = 'page' AND entity_id = " . self::PAGE . ' AND user_id = ' . self::MEMBER,
        ];
        foreach ($changes as $what => $change) {
            $this->removeWallet();
            $this->author(self::PAGE, self::NEXT);

            $db = new class ($this->db, $change) {
                public int $changed = 0;
                public function __construct(private MysqliWpdb $inner, private string $change) {}
                public function __get(string $name): mixed { return $this->inner->$name; }
                public function __set(string $name, mixed $value): void { $this->inner->$name = $value; }
                public function __isset(string $name): bool { return isset($this->inner->$name); }
                public function __call(string $name, array $args): mixed
                {
                    if ($name === 'query' && str_starts_with(ltrim($args[0]), 'DELETE FROM')) {
                        $this->changed += (int) $this->inner->query($this->change);
                    }

                    return $this->inner->$name(...$args);
                }
            };
            $GLOBALS['wpdb'] = $db;
            try {
                ClaimRepository::deleteRowsOfFormerAuthors(self::PAGE);
            } finally {
                $GLOBALS['wpdb'] = $this->db;
            }

            self::assertSame(1, $db->changed, "control, {$what}: the row was found, and the change came before the delete");
            self::assertCount(2, $this->rows(), $what);
            $this->tearDown();
            $this->setUp();
        }
    }

    public function testTheRowOfADeletedPageGoes(): void
    {
        $this->removeWallet();
        $this->db->query("DELETE FROM `{$this->db->posts}` WHERE ID = " . self::PAGE);

        ClaimRepository::deleteRowsOfFormerAuthors();

        self::assertSame([self::kept(self::PAGE_2)], $this->rows());
    }

    /** A staff link stores no address either, and an ended claim of a linked wallet is the member's history: neither is a kept row. */
    public function testOnlyKeptRowsGo(): void
    {
        $this->db->query('UPDATE `' . ClaimRepository::table() . "` SET verification_method = 'staff', wallet_address = '', chain_id = 0 WHERE user_id = " . self::MEMBER . ' AND entity_type = \'page\' AND entity_id = ' . self::PAGE);
        $before = $this->rows();
        foreach ([self::PAGE, self::PAGE_2] as $page) {
            $this->author($page, 0);
            ClaimRepository::deleteRowsOfFormerAuthors($page);
        }
        ClaimRepository::deleteRowsOfFormerAuthors();

        self::assertSame($before, $this->rows());
    }

    /** It names a person and a page: it goes with the account, freed or not. */
    public function testItGoesWithTheAccount(): void
    {
        $this->removeWallet();
        self::assertCount(2, $this->rows());

        ClaimRepository::deleteForUser(self::MEMBER);
        $this->db->query("DELETE FROM `{$this->db->users}` WHERE ID = " . self::MEMBER);

        self::assertSame([], $this->rows());
        self::assertSame([self::PAGE, self::PAGE_2], self::toFree(), 'the pages of an account that is gone are freed all the same');
    }

    /** The same member proves the page again before the job ran: it is theirs. */
    public function testAPageClaimedAgainIsNotTakenAway(): void
    {
        $this->removeWallet();
        // A claim is only written while its wallet is linked, so it is linked again first.
        $this->insert(WalletRepository::table(), [
            'user_id' => self::MEMBER, 'post_id' => 0, 'wallet_address' => self::WALLET, 'chain_id' => $this->chain,
            'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);

        foreach ([['validator', $this->validators[self::PAGE]], ['page', self::PAGE]] as [$type, $entity]) {
            self::assertTrue(ClaimRepository::createExclusiveClaim(self::MEMBER, $type, $entity, self::WALLET, $this->chain, 'operator')['success']);
        }

        self::assertTrue(ClaimRepository::userHoldsPageThroughAnyClaim(self::MEMBER, self::PAGE));
        self::assertFalse(ClaimRepository::userHadRevokedOwnerRowOnPage(self::MEMBER, self::PAGE));
        self::assertSame([self::PAGE_2], self::toFree());
        ClaimRepository::deleteRowsOfFormerAuthors(self::PAGE);
        self::assertContains('page:' . self::PAGE . ':verified:' . self::WALLET . ':' . $this->chain, $this->rows(), 'the kept row became the new one');
    }

    // ── it counts for nothing else ──────────────────────────────────────

    public function testNoReaderTakesItForAClaim(): void
    {
        $this->removeWallet();
        $pages = [self::PAGE, self::PAGE_2];
        $owner = PageClaimRolePolicy::OWNER_ROLES;

        self::assertSame([], ClaimRepository::getForEntity('page', self::PAGE, $owner));
        self::assertSame([], ClaimRepository::getForEntityBatch('page', $pages, $owner));
        self::assertNull(ClaimRepository::getPrimaryClaim('page', self::PAGE, 'operator'));
        self::assertSame([], ClaimRepository::getPrimaryClaimsByPageIds($pages));
        self::assertFalse(ClaimRepository::userHasVerifiedClaimOnPage(self::MEMBER, self::PAGE));
        self::assertFalse(ClaimRepository::userHoldsPageThroughAnyClaim(self::MEMBER, self::PAGE));
        self::assertFalse(ClaimRepository::anyPrimaryClaimBoundToPage(self::PAGE));
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE)['state']);
        self::assertSame([], ClaimRepository::activeTeamRolesOnPages(self::MEMBER, $pages));
        self::assertSame([], ClaimRepository::liveTeamMembershipsForPageStrict(self::PAGE, time()));
        self::assertSame([], ClaimRepository::listVerifiedValidatorPagesForUser(self::MEMBER));
        self::assertSame(0.0, ClaimRepository::computePageClaimBonus(self::MEMBER));
        self::assertSame([], ClaimRepository::verifiedEntityClaimIdsForUser(self::MEMBER));

        // These two answer with the row whatever its status; their callers ask for 'verified'.
        self::assertSame('revoked', ClaimRepository::getUserClaim(self::MEMBER, 'page', self::PAGE, $owner)?->status);
        self::assertSame(['revoked', 'revoked'], array_column(ClaimRepository::getUserClaimsForEntities(self::MEMBER, 'page', $pages, $owner), 'status'));
    }

    /** The weekly check, the daily look, and a look-up without an address. */
    public function testAnEmptyAddressMatchesItNowhere(): void
    {
        $this->removeWallet();
        $first = (int) $this->db->get_var('SELECT MIN(id) FROM `' . ClaimRepository::table() . '` WHERE user_id = ' . self::MEMBER) - 1;
        $mine  = static fn (array $rows): array => array_values(array_filter($rows, static fn (object $row): bool => (int) $row->user_id === self::MEMBER));

        self::assertSame([], $mine(ClaimRepository::listVerifiedEntityClaimsAfter($first, 50)));
        self::assertSame([], $mine(WalletLeftoverRepository::claimsAfterOrThrow($first, 50)));
        foreach ([
            static fn () => ClaimRepository::verifiedEntityClaimIdsForUser(self::MEMBER, ''),
            static fn () => ClaimRepository::deleteByUserAndWallet(self::MEMBER, '', 0),
        ] as $blank) {
            try {
                $blank();
                self::fail('an empty address must be refused');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([self::kept(self::PAGE), self::kept(self::PAGE_2)], $this->rows());
    }
}
