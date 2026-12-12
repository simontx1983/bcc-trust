<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\PagePowerReadRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PageTeamSettings;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Real bounded authority-fact SQL, exercised only in disposable CI databases. */
#[Group('integration')]
#[Group('mariadb')]
final class PagePowerReadIntegrationTest extends TestCase
{
    private const PAGE = 1302101;
    private const OWNER = 1302201;
    private const MEMBER = 1302202;
    private int $validator = 0;
    private int $chain = 0;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-power-integration-stubs.php';
        global $wpdb;
        $column = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->posts} LIKE 'post_author'");
        if ($column === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_author BIGINT UNSIGNED NOT NULL DEFAULT 0"));
        }
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (usr_id BIGINT UNSIGNED NOT NULL, usr_role VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (usr_id))"));
        $column = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}peepso_users LIKE 'usr_role'");
        if ($column === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->prefix}peepso_users ADD COLUMN usr_role VARCHAR(32) NOT NULL DEFAULT 'member'"));
        }
        $this->purge();
        foreach ([self::PAGE, self::PAGE + 1, self::PAGE + 2] as $page) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $page, 'post_type' => 'peepso-page', 'post_status' => $page === self::PAGE + 1 ? 'draft' : 'publish', 'post_author' => self::OWNER]));
        }
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), ['slug' => 'power-batch-fixture', 'name' => 'Power batch fixture', 'chain_type' => 'cosmos']));
        $chain = (int) $wpdb->insert_id;
        $this->chain = $chain;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', ['wallet_link_id' => null, 'operator_address' => 'power-batch-validator', 'chain_id' => $chain, 'moniker' => 'Power batch fixture', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]));
        $this->validator = (int) $wpdb->insert_id;
        foreach ([self::PAGE, self::PAGE + 1] as $page) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $page, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]));
        }
        $this->claim(self::OWNER, 'validator', $this->validator, 'operator', 'verified');
        $this->claim(self::MEMBER, 'page', self::PAGE, 'representative', 'active');
        $this->claim(self::MEMBER, 'page', self::PAGE + 1, 'administrator', 'invited');
        foreach ([self::OWNER => 'member', self::MEMBER => 'ban'] as $id => $role) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'power-fixture-' . $id, 'user_email' => '', 'display_name' => 'Power fixture']));
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $id, 'usr_role' => $role]));
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testPublishedBindingAndRoleFactsComeFromBoundedRealQueries(): void
    {
        global $wpdb;
        $wpdb->resetQueryCount();
        $pages = PagePowerReadRepository::validatorPageAuthors([self::PAGE, self::PAGE + 1, self::PAGE + 2]);
        ksort($pages);
        self::assertSame([self::PAGE => self::OWNER, self::PAGE + 1 => self::OWNER], $pages, 'a draft binding remains validator scope');
        self::assertSame(1, $wpdb->queryCount);
        $wpdb->resetQueryCount();
        self::assertSame([self::OWNER => 'member', self::MEMBER => 'ban'], PagePowerReadRepository::accountRoles([self::OWNER, self::MEMBER, self::MEMBER + 1]));
        self::assertSame(1, $wpdb->queryCount);
        $owners = ClaimRepository::resolveVerifiedOperatorForPagesStrict([self::PAGE, self::PAGE + 2]);
        self::assertSame(ClaimRepository::resolveVerifiedOperatorForPageStrict(self::PAGE), $owners[self::PAGE]);
        self::assertSame(['state' => ClaimRepository::OPERATOR_UNCLAIMED, 'user_id' => null], $owners[self::PAGE + 2]);
        $wpdb->resetQueryCount();
        $members = ClaimRepository::activeTeamMembershipsForPairsStrict([
            ['page_id' => self::PAGE, 'user_id' => self::MEMBER],
            ['page_id' => self::PAGE + 1, 'user_id' => self::MEMBER],
            ['page_id' => self::PAGE, 'user_id' => self::OWNER],
        ]);
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame([self::PAGE . ':' . self::MEMBER], array_keys($members));
        self::assertSame(ClaimRepository::activeTeamMembershipStrict(self::MEMBER, self::PAGE), $members[self::PAGE . ':' . self::MEMBER]);
    }

    public function testSettingsBatchMatchesTheCanonicalSinglePageFold(): void
    {
        global $wpdb;
        foreach ([true, false] as $granted) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => PageTeamSettings::META_KEY, 'meta_value' => json_encode(['roles' => ['representative' => ['reply_reviews' => $granted]]], JSON_THROW_ON_ERROR)]));
        }
        $wpdb->resetQueryCount();
        $batch = PageTeamSettings::readMany([self::PAGE, self::PAGE + 2]);
        self::assertSame(1, $wpdb->queryCount);
        self::assertNotNull($batch);
        self::assertSame([], $batch[self::PAGE + 2]);
        self::assertSame(PageTeamSettings::read(self::PAGE), $batch[self::PAGE]);
        self::assertFalse($batch[self::PAGE]['representative']['reply_reviews']);
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => PageTeamSettings::META_KEY, 'meta_value' => '{invalid']));
        self::assertNull(PageTeamSettings::readMany([self::PAGE])[self::PAGE]);
    }

    public function testStrictIdentityBrandingSqlMatchesLegacyAndPreservesUnknownFailures(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update(ValidatorRepository::table(), ['logo_url' => 'https://example.test/validator.png'], ['id' => $this->validator]));
        $ids = [self::PAGE, self::PAGE + 1, self::PAGE + 2];
        $legacyRows = ValidatorRepository::findCardRowsByPageIds($ids);
        $legacyLogos = ValidatorRepository::findLogosByPageIds($ids);
        $wpdb->resetQueryCount();
        self::assertEquals($legacyRows, ValidatorRepository::findCardRowsByPageIdsStrict($ids));
        self::assertSame(2, $wpdb->queryCount, 'wallet and meta legs stay one bounded pair');
        $wpdb->resetQueryCount();
        self::assertSame($legacyLogos, ValidatorRepository::findLogosByPageIdsStrict($ids));
        self::assertSame(2, $wpdb->queryCount);
        self::assertSame([], ValidatorRepository::findCardRowsByPageIdsStrict([self::PAGE + 2]));
        $wpdb->failSilentlyMatching = '/SELECT w.post_id AS page_id/';
        self::assertNull(ValidatorRepository::findCardRowsByPageIdsStrict($ids));
        self::assertSame(1, $wpdb->silentFailures);
    }

    public function testBoundDraftMissingAndNonPageTargetsStayScopedWithoutAnyPowerContext(): void
    {
        global $wpdb;
        $ids = [self::PAGE + 1, self::PAGE + 3, self::PAGE + 4];
        foreach ([self::PAGE + 3, self::PAGE + 4] as $id) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]));
        }
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => self::PAGE + 4, 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => self::OWNER]));
        $facts = PagePowerReadRepository::validatorPageFacts($ids);
        self::assertSame('draft', $facts[self::PAGE + 1]['post_status']);
        self::assertFalse($facts[self::PAGE + 3]['post_exists']);
        self::assertSame(0, $facts[self::PAGE + 3]['author_id']);
        self::assertSame('post', $facts[self::PAGE + 4]['post_type']);
        foreach ($ids as $id) {
            self::assertFalse($facts[$id]['published']);
            self::assertTrue(PagePowerAccess::isValidatorPage($id));
            self::assertNull(PagePowerAccess::read($id, self::OWNER));
        }
        $wpdb->resetQueryCount();
        $projection = PagePowerAccess::readForPairs(array_map(static fn (int $id): array => ['page_id' => $id, 'user_id' => self::OWNER], $ids));
        self::assertSame(1, $wpdb->queryCount, 'scope and publication are one batch, with no per-row reads');
        self::assertCount(3, $projection['pages']);
        self::assertSame([], $projection['published_pages']);
        self::assertSame(array_fill_keys(array_map(static fn (int $id): string => $id . ':' . self::OWNER, $ids), null), $projection['contexts']);
    }

    public function testTheNewScopeAndOwnerBatchAlsoResolveTheWalletBindingLeg(): void
    {
        global $wpdb;
        $walletPage = self::PAGE + 2;
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
            'user_id' => self::OWNER, 'post_id' => $walletPage, 'wallet_address' => 'power-batch-wallet',
            'chain_id' => $this->chain, 'wallet_type' => 'validator',
        ]));
        $wallet = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => $wallet, 'operator_address' => 'power-batch-wallet-validator',
            'chain_id' => $this->chain, 'moniker' => 'Power batch fixture',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]));
        $validator = (int) $wpdb->insert_id;
        $this->claim(self::OWNER, 'validator', $validator, 'operator', 'verified');

        $wpdb->resetQueryCount();
        $pages = PagePowerReadRepository::validatorPageAuthors([self::PAGE, $walletPage]);
        ksort($pages);
        self::assertSame([self::PAGE => self::OWNER, $walletPage => self::OWNER], $pages);
        self::assertSame(1, $wpdb->queryCount, 'both recognized binding legs are one scope query');
        $owners = ClaimRepository::resolveVerifiedOperatorForPagesStrict([self::PAGE, $walletPage]);
        self::assertSame(['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::OWNER], $owners[$walletPage]);
        self::assertSame($owners[self::PAGE], $owners[$walletPage]);
    }

    public function testTheNewBatchDoesNotGrantAnAmbiguousMetaBoundOwner(): void
    {
        $this->claim(self::MEMBER, 'validator', $this->validator, 'operator', 'verified');
        self::assertSame([self::PAGE => self::OWNER], PagePowerReadRepository::validatorPageAuthors([self::PAGE]));
        self::assertSame(
            ['state' => ClaimRepository::OPERATOR_AMBIGUOUS, 'user_id' => null],
            ClaimRepository::resolveVerifiedOperatorForPagesStrict([self::PAGE])[self::PAGE]
        );
        try {
            PagePowerAccess::readForPairs([['page_id' => self::PAGE, 'user_id' => self::OWNER]]);
            self::fail('Unresolved ownership cannot produce a delegated authority context.');
        } catch (RelationshipRefusal $refusal) {
            self::assertSame('ownership_unresolved', $refusal->reason);
            self::assertSame(409, $refusal->status);
        }
    }

    public function testProducerReadFailuresAndBoundsNeverBecomeEmptyAuthorityFacts(): void
    {
        global $wpdb;
        $wpdb->failSilentlyMatching = '/SELECT u.ID, pu.usr_role/';
        try {
            PagePowerReadRepository::accountRoles([self::OWNER]);
            self::fail('An untrusted account read must be unavailable.');
        } catch (RepositoryReadFailure) {
            self::assertSame(1, $wpdb->silentFailures);
        }
        $wpdb->clearFaultInjection();
        $wpdb->failQueriesMatching = "/status = 'active'/";
        try {
            ClaimRepository::activeTeamMembershipsForPairsStrict([['page_id' => self::PAGE, 'user_id' => self::MEMBER]]);
            self::fail('An untrusted membership read must be unavailable.');
        } catch (RepositoryReadFailure) {
            self::assertSame(1, $wpdb->injectedFailures);
        }
        $wpdb->clearFaultInjection();
        $wpdb->resetQueryCount();
        try {
            ClaimRepository::resolveVerifiedOperatorForPagesStrict(range(1, 101));
            self::fail('A page batch must not truncate.');
        } catch (RepositoryReadFailure) {
            self::assertSame(0, $wpdb->queryCount);
        }
    }

    public function testCommunityBindingStrictReadPreservesTheLegacyWalletAndMetaSets(): void
    {
        global $wpdb;
        self::assertEquals(ValidatorRepository::findAllByPageId(self::PAGE), ValidatorRepository::findAllByPageIdStrict(self::PAGE));
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
            'user_id' => self::OWNER, 'post_id' => self::PAGE + 2, 'wallet_address' => 'power-batch-bound-wallet-0',
            'chain_id' => $this->chain, 'wallet_type' => 'validator',
        ]));
        $wallet = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
            'wallet_link_id' => $wallet, 'operator_address' => 'power-batch-bound-validator-0', 'chain_id' => $this->chain,
            'moniker' => 'Power batch fixture', 'expires_at' => '2000-01-01 00:00:00',
        ]));
        $id = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE + 2, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]));
        $legacy = ValidatorRepository::findAllByPageId(self::PAGE + 2);
        self::assertSame([$id], array_column($legacy, 'validator_id'), 'The wallet leg wins and existing expiry semantics are not changed.');
        self::assertEquals($legacy, ValidatorRepository::findAllByPageIdStrict(self::PAGE + 2));
    }

    public function testCommunityBindingOverflowAndAmbiguousRawFallbackNeverSelectAWinner(): void
    {
        global $wpdb;
        for ($i = 0; $i < 33; ++$i) {
            self::assertNotFalse($wpdb->insert(WalletRepository::table(), ['user_id' => self::OWNER, 'post_id' => self::PAGE + 2, 'wallet_address' => 'power-batch-bound-wallet-' . $i, 'chain_id' => $this->chain, 'wallet_type' => 'validator']));
            $wallet = (int) $wpdb->insert_id;
            self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
                'wallet_link_id' => $wallet, 'operator_address' => 'power-batch-bound-validator-' . $i,
                'chain_id' => $this->chain, 'moniker' => 'Power batch fixture',
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            ]), (string) $wpdb->last_error);
        }
        self::assertCount(32, ValidatorRepository::findAllByPageId(self::PAGE + 2), 'Legacy read retains its existing ceiling.');
        try { ValidatorRepository::findAllByPageIdStrict(self::PAGE + 2); self::fail('A strict mutation cannot truncate overflow.'); }
        catch (RepositoryReadFailure) { self::assertTrue(true); }
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]));
        try { ValidatorRepository::findAllByPageIdStrict(self::PAGE); self::fail('Multiple raw fallback rows are unavailable.'); }
        catch (RepositoryReadFailure) { self::assertTrue(true); }
    }

    public function testCommunityBindingReadFaultCannotFallBackToKnownMetadata(): void
    {
        global $wpdb;
        $wpdb->failSilentlyMatching = '/WHERE w.post_id =/';
        try { ValidatorRepository::findAllByPageIdStrict(self::PAGE); self::fail('A failed wallet read cannot select the metadata fallback.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    private function claim(int $user, string $type, int $entity, string $role, string $status): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ClaimRepository::table(), ['user_id' => $user, 'entity_type' => $type, 'entity_id' => $entity, 'wallet_address' => '', 'chain_id' => 0, 'claim_role' => $role, 'status' => $status, 'verification_method' => 'staff', 'reconfirmed' => 1, 'verified_at' => gmdate('Y-m-d H:i:s')]));
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . ClaimRepository::table() . ' WHERE user_id IN (%d,%d)', self::OWNER, self::MEMBER));
        foreach (range(self::PAGE, self::PAGE + 4) as $id) {
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id]);
            $wpdb->delete($wpdb->posts, ['ID' => $id]);
        }
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->users} WHERE ID IN (%d,%d)", self::OWNER, self::MEMBER));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id IN (%d,%d)", self::OWNER, self::MEMBER));
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_onchain_validators WHERE moniker = 'Power batch fixture'");
        $wpdb->delete(WalletRepository::table(), ['wallet_address' => 'power-batch-wallet']);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . WalletRepository::table() . " WHERE post_id = %d AND wallet_address LIKE 'power-batch-bound-wallet-%%'", self::PAGE + 2));
        $wpdb->query('DELETE FROM ' . ChainRepository::table() . " WHERE slug = 'power-batch-fixture'");
        $wpdb->delete(TableRegistry::activity(), ['action' => 'validator_operator_ambiguous', 'target_type' => 'page', 'target_id' => self::PAGE]);
    }
}
