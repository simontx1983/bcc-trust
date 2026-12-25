<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Onchain\Services\ValidatorPageMinter;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService;
use BCC\Trust\Onchain\Support\RelationshipLogAnchor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * A validator can be claimed before it has a page. When the page job then
 * makes the page, the claim counts on it at once, so the page must say so:
 * its owner row (what `is_claimed` reads), the operator and the page's owner
 * name the same member, and all of it ends with the claim.
 *
 * Runs the real job. Separate processes: the WordPress functions it needs are
 * defined here and must not leak.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorPageMadeAfterItsClaimIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const MEMBER = 972001;
    private const OTHER  = 972002;
    private const STAFF  = 972003;
    private const WALLET = 'cosmos1madeafter';

    private int $chainId     = 0;
    private int $validatorId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'page-after-claim-test-key'); // the relationship log signs its rows
        }
        foreach ([
            'get_current_user_id' => 'function get_current_user_id(): int { return 0; }',
            'do_action'         => 'function do_action(string $hook, ...$args): void {}',
            'sanitize_title'    => 'function sanitize_title(string $s): string { return trim((string) preg_replace("/[^a-z0-9]+/", "-", strtolower($s)), "-"); }',
            'wp_next_scheduled' => 'function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }',
            'wp_insert_post'    => 'function wp_insert_post(array $post, bool $wpError = false): int {
                global $wpdb;
                $meta = $post["meta_input"]; unset($post["meta_input"], $post["post_excerpt"]);
                $wpdb->insert($wpdb->posts, $post);
                $id = (int) $wpdb->insert_id;
                foreach ($meta as $key => $value) { $wpdb->insert($wpdb->postmeta, ["post_id" => $id, "meta_key" => $key, "meta_value" => $value]); }
                return $id;
            }',
        ] as $name => $code) {
            if (!function_exists($name)) {
                eval($code);
            }
        }
        $this->ensurePeepSoUsersTable();
        $this->cleanUp();

        global $wpdb;
        $wpdb->insert(ChainRepository::table(), ['slug' => 'vpc-chain', 'name' => 'VPC', 'chain_type' => 'cosmos']);
        $this->chainId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'operator_address' => 'cosmosvaloper1madeafter', 'chain_id' => $this->chainId, 'moniker' => 'VPC Fixture',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validatorId = (int) $wpdb->insert_id;
        foreach ([self::MEMBER, self::OTHER] as $userId) {
            $wpdb->insert($wpdb->users, ['ID' => $userId, 'user_login' => 'vpc' . $userId, 'display_name' => 'VPC Fixture']);
            $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
                'user_id' => $userId, 'post_id' => 0, 'wallet_address' => self::WALLET . $userId, 'chain_id' => $this->chainId,
                'wallet_type' => 'user', 'verified_at' => '2026-06-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->dropPeepSoUsersTable();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE user_id IN (%d, %d)', self::MEMBER, self::OTHER));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->prefix}bcc_wallet_links` WHERE user_id IN (%d, %d)", self::MEMBER, self::OTHER));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->users}` WHERE ID IN (%d, %d)", self::MEMBER, self::OTHER));
        $wpdb->query('DELETE FROM `' . Log::table() . '`');
        $wpdb->query("DELETE pm, p FROM `{$wpdb->posts}` p LEFT JOIN `{$wpdb->postmeta}` pm ON pm.post_id = p.ID WHERE p.post_title = 'VPC Fixture'");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_validators` WHERE moniker = 'VPC Fixture'");
        $wpdb->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = 'vpc-chain'");
        delete_option(RelationshipLogAnchor::OPTION);
        delete_option(PageOwnershipAligner::PENDING);
    }

    private function claim(int $userId, string $method = 'wallet', string $status = 'verified'): int
    {
        global $wpdb;
        $staff = $method === 'staff';
        self::assertNotFalse($wpdb->insert(ClaimRepository::table(), [
            'user_id' => $userId, 'entity_type' => 'validator', 'entity_id' => $this->validatorId,
            'wallet_address' => $staff ? '' : self::WALLET . $userId, 'chain_id' => $staff ? 0 : $this->chainId,
            'claim_role' => 'operator', 'status' => $status, 'verified_at' => '2026-06-02 00:00:00',
            'verification_method' => $method, 'verified_by' => $staff ? self::STAFF : null,
        ]));

        return (int) $wpdb->insert_id;
    }

    /** The page job, for this validator only. */
    private function makePage(): int
    {
        $run = ValidatorPageMinter::mintMissing($this->chainId, false, 5);
        self::assertSame(['minted' => 1, 'errors' => 0], ['minted' => $run['minted'], 'errors' => $run['errors']], implode("\n", $run['error_log']));

        return $run['minted_ids'][0];
    }

    /** @return list<int> who the page itself names as its owner: what `is_claimed` reads */
    private static function namedOnPage(int $pageId): array
    {
        return array_map(static fn (object $r): int => (int) $r->user_id, ClaimRepository::getForEntity('page', $pageId, PageClaimRolePolicy::OWNER_ROLES));
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['wallet' => ['wallet'], 'staff' => ['staff'], 'node key' => ['solana_identity']];
    }

    #[DataProvider('methods')]
    public function testThePageNamesTheMemberWhoseClaimStands(string $method): void
    {
        global $wpdb;
        $claimId = $this->claim(self::MEMBER, $method);
        self::assertSame([$this->validatorId], ValidatorRepository::idsWithOwnerAndWithoutPage($this->chainId));

        $pageId = $this->makePage();

        self::assertSame(['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::MEMBER], ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId));
        self::assertSame([self::MEMBER], self::namedOnPage($pageId), 'the page says it is claimed');
        self::assertSame([$pageId], PageOwnershipAligner::pending(), 'its PeepSo owner follows');
        self::assertSame([], ValidatorRepository::idsWithOwnerAndWithoutPage($this->chainId));

        $columns = 'user_id, wallet_address, chain_id, claim_role, status, verified_at, verification_method, verified_by, added_by_staff, show_publicly';
        self::assertEquals(
            $wpdb->get_row("SELECT {$columns} FROM `" . ClaimRepository::table() . "` WHERE id = {$claimId}"),
            $wpdb->get_row("SELECT {$columns} FROM `" . ClaimRepository::table() . "` WHERE entity_type = 'page' AND entity_id = {$pageId}"),
            'the page row is the claim\'s own'
        );
    }

    /** The page and the rights end together, through the one way every claim ends. */
    #[DataProvider('methods')]
    public function testWhenTheClaimEndsThePageIsUnclaimedAgain(string $method): void
    {
        $claimId = $this->claim(self::MEMBER, $method);
        $pageId  = $this->makePage();
        delete_option(PageOwnershipAligner::PENDING);

        self::assertTrue(ValidatorRelationshipService::endOwnerClaim($claimId, 'sweep', 'system', null));

        self::assertSame([], self::namedOnPage($pageId));
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId)['state']);
        self::assertSame([$pageId], PageOwnershipAligner::pending(), 'and its PeepSo owner is taken off');

        // Asked again later, the ended claim does not come back.
        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));
        self::assertSame([], self::namedOnPage($pageId));
    }

    public function testAPageWithoutAStandingClaimHasNoOwner(): void
    {
        $this->claim(self::MEMBER, 'wallet', 'revoked');
        self::assertSame([], ValidatorRepository::idsWithOwnerAndWithoutPage($this->chainId));

        $pageId = $this->makePage();

        self::assertSame([], self::namedOnPage($pageId));
        self::assertSame([], PageOwnershipAligner::pending());
    }

    /** Two verified owners own the page for nobody, so it names nobody. */
    public function testTwoOwnersNameNobody(): void
    {
        $this->claim(self::MEMBER);
        $this->claim(self::OTHER);
        self::assertSame([], ValidatorRepository::idsWithOwnerAndWithoutPage($this->chainId));

        $pageId = $this->makePage();

        self::assertSame(ClaimRepository::OPERATOR_AMBIGUOUS, ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId)['state']);
        self::assertSame([], self::namedOnPage($pageId));
        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));
        self::assertSame([], self::namedOnPage($pageId));
    }

    /** Someone else is changing an owner right now: the page is made, and the queue finishes it. */
    public function testABusyLockLeavesThePageInTheQueue(): void
    {
        $this->claim(self::MEMBER);
        $other = mysqli_connect(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_trust_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertNotFalse($other);
        self::assertSame('1', (string) mysqli_fetch_row(mysqli_query($other, "SELECT GET_LOCK('bcc_claim:validator:{$this->validatorId}:operator', 0)"))[0]);

        $pageId = $this->makePage();
        self::assertSame([], self::namedOnPage($pageId));
        self::assertSame([$pageId], PageOwnershipAligner::pending());

        mysqli_close($other);
        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));
        self::assertSame([self::MEMBER], self::namedOnPage($pageId));
    }

    /** A member of the page's team who owns the validator becomes its owner, on the record; a second call changes nothing. */
    public function testATeamRowBecomesTheOwnerRowOnce(): void
    {
        global $wpdb;
        $pageId = $this->makePage();
        $this->claim(self::MEMBER);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::MEMBER, 'entity_type' => 'page', 'entity_id' => $pageId, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'administrator', 'status' => 'active', 'verification_method' => 'team',
        ]);

        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));
        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));

        self::assertSame([self::MEMBER], self::namedOnPage($pageId));
        $log = Log::rowsAfter(0, 10);
        self::assertSame(['team_member_removed'], array_map(static fn (object $r): string => (string) $r->action, $log));
        self::assertSame('system', $log[0]->actor_kind);
    }

    /** Another member's owner row on the page is never replaced. */
    public function testAnotherMembersOwnerRowStays(): void
    {
        global $wpdb;
        $pageId = $this->makePage();
        $this->claim(self::MEMBER);
        $wpdb->insert(ClaimRepository::table(), [
            'user_id' => self::OTHER, 'entity_type' => 'page', 'entity_id' => $pageId, 'wallet_address' => 'x', 'chain_id' => 1,
            'claim_role' => 'operator', 'status' => 'verified', 'verification_method' => 'wallet',
        ]);

        self::assertTrue(ValidatorRelationshipService::giveNewPageItsOwner($pageId));
        self::assertSame([self::OTHER], self::namedOnPage($pageId));
    }
}
