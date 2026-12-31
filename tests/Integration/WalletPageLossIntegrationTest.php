<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Controllers\WalletController;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\WalletPageLossReadService as Loss;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * GET /wallets names the pages a member would no longer own without a wallet.
 * It only says so when it is true: the last tests end the wallet's claims for
 * real and compare.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(Loss::class)]
#[CoversClass(ClaimRepository::class)]
final class WalletPageLossIntegrationTest extends TestCase
{
    private const MEMBER = 974001;
    private const OTHER  = 974002;
    private const MATE   = 974003;
    private const PAGE   = 974101;
    private const PAGE_2 = 974102;
    private const WALLET = 'cosmos1pageloss';
    private const SECOND = 'cosmos1pagelosstwo';

    private MysqliWpdb $db;
    private int $chain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $GLOBALS['wpdb'];
        $this->cleanUp();
        foreach ([self::MEMBER, self::OTHER, self::MATE] as $id) {
            $this->insert($this->db->users, ['ID' => $id, 'user_login' => 'pageloss' . $id]);
        }
        $this->chain = $this->insert(ChainRepository::table(), ['slug' => 'pageloss-test', 'name' => 'Page loss', 'chain_type' => 'cosmos', 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        $this->db->clearFaultInjection();
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $users = implode(', ', [self::MEMBER, self::OTHER, self::MATE]);
        $pages = self::PAGE . ', ' . self::PAGE_2;
        foreach ([
            'DELETE FROM `' . ClaimRepository::table() . "` WHERE user_id IN ({$users})",
            'DELETE FROM `' . Log::table() . '`',
            "DELETE FROM `{$this->db->users}` WHERE ID IN ({$users})",
            "DELETE FROM `{$this->db->posts}` WHERE ID IN ({$pages})",
            "DELETE FROM `{$this->db->postmeta}` WHERE post_id IN ({$pages})",
            "DELETE FROM `{$this->db->prefix}bcc_wallet_links` WHERE user_id IN ({$users})",
            "DELETE FROM `{$this->db->prefix}bcc_onchain_validators` WHERE moniker = 'Pageloss'",
            "DELETE FROM `{$this->db->prefix}bcc_onchain_collections` WHERE collection_name = 'Pageloss'",
            'DELETE FROM `' . ChainRepository::table() . "` WHERE slug = 'pageloss-test'",
        ] as $sql) {
            self::assertNotFalse($this->db->query($sql), $this->db->last_error);
        }
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): int
    {
        self::assertNotFalse($this->db->insert($table, $row), "fixture {$table}: {$this->db->last_error}");

        return (int) $this->db->insert_id;
    }

    /** A published page of the member's, tied to a new validator by the page's own validator id. */
    private function page(int $page = self::PAGE, string $title = 'Fixture &amp; Sons', int $author = self::MEMBER, string $status = 'publish'): int
    {
        $this->insert($this->db->posts, ['ID' => $page, 'post_type' => 'peepso-page', 'post_status' => $status, 'post_author' => $author, 'post_title' => $title]);

        return $this->tie($page);
    }

    private function tie(int $page): int
    {
        $validator = $this->validator(null);
        $this->insert($this->db->postmeta, ['post_id' => $page, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $validator]);

        return $validator;
    }

    private function validator(?int $walletLink): int
    {
        return $this->insert($this->db->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => $walletLink, 'operator_address' => 'pageloss-' . uniqid(), 'chain_id' => $this->chain,
            'moniker' => 'Pageloss', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
    }

    /** @param array<string, mixed> $set */
    private function claim(string $type, int $entity, array $set = []): int
    {
        return $this->insert(ClaimRepository::table(), $set + [
            'user_id' => self::MEMBER, 'entity_type' => $type, 'entity_id' => $entity, 'wallet_address' => self::WALLET,
            'chain_id' => $this->chain, 'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'wallet',
            'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** The usual page: the member's wallet claimed the validator, with the owner row on the page. */
    private function ownedPage(int $page = self::PAGE, string $title = 'Fixture &amp; Sons', string $wallet = self::WALLET): int
    {
        $validator = $this->page($page, $title);
        $this->claim('validator', $validator, ['wallet_address' => $wallet]);
        $this->claim('page', $page, ['wallet_address' => $wallet]);

        return $validator;
    }

    private function mate(string $status = 'active', ?int $expiresIn = null): void
    {
        $this->claim('page', self::PAGE, [
            'user_id' => self::MATE, 'wallet_address' => '', 'chain_id' => 0, 'claim_role' => 'representative', 'status' => $status,
            'verification_method' => 'team', 'invite_expires_at' => $expiresIn === null ? null : gmdate('Y-m-d H:i:s', time() + $expiresIn),
        ]);
    }

    private function wallet(int $id = 1, string $address = self::WALLET, ?int $chain = null): object
    {
        return (object) ['id' => (string) $id, 'wallet_address' => $address, 'chain_id' => (string) ($chain ?? $this->chain)];
    }

    /** @return array<int, list<array{name: string, team_ends: bool}>>|null */
    private function lost(object ...$wallets): ?array
    {
        return Loss::perWallet(self::MEMBER, $wallets === [] ? [$this->wallet()] : array_values($wallets));
    }

    // ── what is named ───────────────────────────────────────────────────

    public function testTheWalletThatHoldsAPageNamesItAsItWasTyped(): void
    {
        $this->ownedPage();

        self::assertSame([1 => [['name' => 'Fixture & Sons', 'team_ends' => false]]], $this->lost($this->wallet(), $this->wallet(2, self::SECOND)));
    }

    /** Active members and open invites end with the owner; an expired invite is no team. */
    #[TestWith(['active', null, true])]
    #[TestWith(['invited', 3600, true])]
    #[TestWith(['invited', -3600, false])]
    #[TestWith(['revoked', null, false])]
    public function testTheTeamIsSaidToEndWhenThereIsOne(string $status, ?int $expiresIn, bool $ends): void
    {
        $this->ownedPage();
        $this->mate($status, $expiresIn);

        self::assertSame($ends, $this->lost()[1][0]['team_ends'] ?? null);
    }

    public function testOneWalletThatHoldsSeveralPagesNamesEachWithItsOwnTeam(): void
    {
        $this->ownedPage();
        $this->ownedPage(self::PAGE_2, 'Second');
        $this->mate();

        self::assertSame([1 => [['name' => 'Fixture & Sons', 'team_ends' => true], ['name' => 'Second', 'team_ends' => false]]], $this->lost());
    }

    public function testAPageTiedByAWalletLinkIsNamedToo(): void
    {
        $this->insert($this->db->posts, ['ID' => self::PAGE, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => self::MEMBER, 'post_title' => 'By link']);
        $link = $this->insert(WalletRepository::table(), ['user_id' => self::MEMBER, 'post_id' => self::PAGE, 'wallet_address' => self::WALLET, 'chain_id' => $this->chain, 'wallet_type' => 'validator']);
        $this->claim('validator', $this->validator($link));

        self::assertSame([1 => [['name' => 'By link', 'team_ends' => false]]], $this->lost());
    }

    // ── what is not ─────────────────────────────────────────────────────

    /** Two validators on one page, each proven by its own wallet: either one alone keeps the page. */
    public function testAPageAnotherWalletAlsoHoldsIsNamedForNeither(): void
    {
        $this->ownedPage();
        $this->claim('validator', $this->tie(self::PAGE), ['wallet_address' => self::SECOND]);

        self::assertSame([], $this->lost($this->wallet(), $this->wallet(2, self::SECOND)));
    }

    /** ...but the same wallet for both takes it away. */
    public function testAPageWithTwoValidatorsOfOneWalletIsNamedOnce(): void
    {
        $this->ownedPage();
        $this->claim('validator', $this->tie(self::PAGE));

        self::assertCount(1, $this->lost()[1] ?? []);
    }

    /** Whatever it stores: only a claim proven by the wallet ends with it. */
    #[TestWith(['staff', '', 0])]
    #[TestWith(['node_key', '', 0])]
    #[TestWith(['node_key', self::WALLET, null])]
    public function testAPageHeldWithoutAWalletIsNotNamed(string $method, string $address, ?int $chain): void
    {
        $this->claim('validator', $this->page(), ['verification_method' => $method, 'wallet_address' => $address, 'chain_id' => $chain ?? $this->chain]);

        self::assertSame([], $this->lost($this->wallet(), $this->wallet(2, '', 0)));
    }

    public function testTheSameAddressOnAnotherChainIsAnotherWallet(): void
    {
        $this->ownedPage();

        self::assertSame([], $this->lost($this->wallet(1, self::WALLET, $this->chain + 1)));
    }

    /** Another member holds the validator, a second validator of the page, or an owner row on the page. */
    #[TestWith(['same validator'])]
    #[TestWith(['second validator'])]
    #[TestWith(['page row'])]
    public function testAContestedPageIsNotNamed(string $how): void
    {
        $validator = $this->ownedPage();
        $rival     = ['user_id' => self::OTHER, 'wallet_address' => 'cosmos1rival'];
        match ($how) {
            'same validator'   => $this->claim('validator', $validator, $rival),
            'second validator' => $this->claim('validator', $this->tie(self::PAGE), $rival),
            'page row'         => $this->claim('page', self::PAGE, $rival),
        };

        self::assertSame([], $this->lost());
    }

    #[TestWith([self::OTHER, 'publish'])]
    #[TestWith([0, 'publish'])]
    #[TestWith([self::MEMBER, 'trash'])]
    public function testAPageTheMemberDoesNotRunIsNotNamed(int $author, string $status): void
    {
        $this->claim('validator', $this->page(author: $author, status: $status));

        self::assertSame([], $this->lost());
    }

    #[TestWith([['status' => 'revoked']])]
    #[TestWith([['status' => 'pending']])]
    #[TestWith([['claim_role' => 'holder']])]
    public function testOnlyAStandingOperatorClaimCounts(array $set): void
    {
        $this->claim('validator', $this->page(), $set);

        self::assertSame([], $this->lost());
    }

    // ── cost and failure ────────────────────────────────────────────────

    /** Nearly everybody: one read. A member with pages: a few, however many pages. */
    public function testTheNumberOfReadsDoesNotGrowWithThePages(): void
    {
        $this->db->resetQueryCount();
        self::assertSame([], $this->lost());
        self::assertSame(1, $this->db->queryCount);

        $counts = [];
        foreach ([self::PAGE, self::PAGE_2] as $page) {
            $this->ownedPage($page, 'Page ' . $page);
            $this->db->resetQueryCount();
            $this->lost();
            $counts[] = $this->db->queryCount;
        }
        self::assertSame($counts[0], $counts[1]);
        self::assertLessThanOrEqual(4, $counts[0]);

        $this->db->resetQueryCount();
        self::assertSame([], Loss::perWallet(self::MEMBER, []));
        self::assertSame(0, $this->db->queryCount);
    }

    #[TestWith(['p\.post_author = cl\.user_id'])]
    #[TestWith(['GROUP BY entity_id, is_team'])]
    #[TestWith(['w\.post_id IN \('])]
    public function testWhatCannotBeReadIsUnknown(string $statement): void
    {
        $this->ownedPage();
        $this->db->failQueriesMatching = '/' . $statement . '/';

        self::assertNull($this->lost());
        self::assertGreaterThan(0, $this->db->injectedFailures);
    }

    // ── it comes true ───────────────────────────────────────────────────

    /** End the wallet's claims as a removal does, and look at the page and its team. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testTheAnswerIsWhatTheRemovalDoes(bool $secondWallet, bool $named): void
    {
        define('BCC_ENCRYPTION_KEY', 'wallet-page-loss-test-key');
        eval('function do_action(string $hook, ...$args): void {} function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }');
        $GLOBALS['bcc_scheduled'] = [];
        $this->ownedPage();
        $this->mate();
        if ($secondWallet) {
            $this->claim('validator', $this->tie(self::PAGE), ['wallet_address' => self::SECOND]);
        }
        self::assertSame($named, isset($this->lost()[1]));

        self::assertSame(1, ClaimService::revokeAllForUser(self::MEMBER, 'wallet_unlinked', self::WALLET, $this->chain, 'member', self::MEMBER));

        self::assertSame($named, !ClaimRepository::userHoldsPageThroughAnyClaim(self::MEMBER, self::PAGE), 'the page');
        self::assertSame($named, ClaimRepository::liveTeamMembershipsForPageStrict(self::PAGE, time()) === [], 'the team');
    }

    // ── the route ───────────────────────────────────────────────────────

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheMembersOwnWalletListCarriesIt(): void
    {
        eval('function get_current_user_id(): int { return ' . self::MEMBER . '; }');
        require_once dirname(__DIR__) . '/Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = ['users' => [], 'meta' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'options' => []];
        $this->ownedPage();
        $ids = [];
        foreach ([self::WALLET, self::SECOND] as $address) {
            $ids[] = $this->insert(WalletRepository::table(), ['user_id' => self::MEMBER, 'post_id' => 0, 'wallet_address' => $address, 'chain_id' => $this->chain, 'wallet_type' => 'user', 'verified_at' => gmdate('Y-m-d H:i:s')]);
        }

        self::assertSame([$ids[0] => [['name' => 'Fixture & Sons', 'team_ends' => false]], $ids[1] => []], $this->listed());

        $this->db->failQueriesMatching = '/p\.post_author = cl\.user_id/';
        self::assertSame([$ids[0] => null, $ids[1] => null], $this->listed(), 'the list itself still answers');
    }

    /** @return array<int, mixed> wallet id => ends_pages */
    private function listed(): array
    {
        $items = WalletController::rest_list_wallets(new \WP_REST_Request())->get_data()['data']['items'];
        foreach ($items as $item) {
            self::assertArrayHasKey('ends_pages', $item);
        }
        $listed = array_column($items, 'ends_pages', 'id');
        ksort($listed);

        return $listed;
    }
}
