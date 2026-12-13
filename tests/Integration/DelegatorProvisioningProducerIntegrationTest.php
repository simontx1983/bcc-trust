<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Groups;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The opt-in producers' generated SQL, on both disposable CI engines. */
#[Group('integration')]
#[Group('mariadb')]
final class DelegatorProvisioningProducerIntegrationTest extends TestCase
{
    private const PAGE = 1310101;
    private const GROUP = 1310102;
    private int $validator = 0;
    private int $chain = 0;

    protected function setUp(): void
    {
        $this->purge();
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), [
            'slug' => 'community-producer-fixture', 'name' => 'Community producer fixture', 'chain_type' => 'cosmos',
        ]));
        $this->chain = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(Validators::table(), [
            'chain_id' => $this->chain, 'operator_address' => 'community-producer-operator',
            'moniker' => null, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]));
        $this->validator = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testActualStrictSnapshotMatchesLegacyJoinAndNullableMoniker(): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(Validators::table(), ['status' => 'inactive', 'expires_at' => '2000-01-01 00:00:00'], ['id' => $this->validator]));
        self::assertSame(1, $wpdb->update(ChainRepository::table(), ['is_active' => 0], ['id' => $this->chain]));
        $stored = $wpdb->get_row($wpdb->prepare('SELECT status, expires_at, wallet_link_id FROM ' . Validators::table() . ' WHERE id = %d', $this->validator));
        self::assertNotNull($stored);
        self::assertSame('inactive', $stored->status);
        self::assertSame('2000-01-01 00:00:00', $stored->expires_at);
        self::assertNull($stored->wallet_link_id);
        self::assertSame(0, (int) $wpdb->get_var($wpdb->prepare('SELECT is_active FROM ' . ChainRepository::table() . ' WHERE id = %d', $this->chain)));
        $legacy = Validators::getByIdWithChain($this->validator);
        self::assertNotNull($legacy);
        self::assertSame('inactive', $legacy->status);
        self::assertNull($legacy->wallet_link_id);
        $wpdb->resetQueryCount();
        self::assertSame([
            'id' => (int) $legacy->id, 'chain_id' => (int) $legacy->chain_id,
            'chain_type' => $legacy->chain_type, 'operator_address' => $legacy->operator_address,
            'moniker' => null,
        ], Validators::provisioningByIdStrict($this->validator));
        self::assertSame(1, $wpdb->queryCount);
        self::assertNotFalse($wpdb->delete(ChainRepository::table(), ['id' => $this->chain]));
        self::assertNull(Validators::getByIdWithChain($this->validator));
        self::assertNull(Validators::provisioningByIdStrict($this->validator), 'The same inner chain join must require an actual chain.');
    }

    public function testActualSnapshotFaultCannotBecomeConfirmedAbsence(): void
    {
        global $wpdb;
        self::assertNull(Validators::provisioningByIdStrict($this->validator + 1));
        $wpdb->failSilentlyMatching = '/SELECT v.id, v.chain_id, c.chain_type/';
        try { Validators::provisioningByIdStrict($this->validator); self::fail('Unknown selected configuration must refuse.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    public function testActualTitleScopeAndUnknownReadStayDistinct(): void
    {
        global $wpdb;
        self::assertNull(Validators::publishedPageTitleStrict(self::PAGE));
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => self::PAGE, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_title' => 'Exact page title',
        ]));
        $wpdb->resetQueryCount();
        self::assertSame('Exact page title', Validators::publishedPageTitleStrict(self::PAGE));
        self::assertSame(1, $wpdb->queryCount);
        foreach ([['post_status' => 'draft'], ['post_status' => 'publish', 'post_type' => 'post']] as $change) {
            self::assertNotFalse($wpdb->update($wpdb->posts, $change, ['ID' => self::PAGE]));
            self::assertNull(Validators::publishedPageTitleStrict(self::PAGE));
        }
        $wpdb->failSilentlyMatching = '/SELECT ID, post_type, post_status, post_title/';
        try { Validators::publishedPageTitleStrict(self::PAGE); self::fail('Unknown title must not become a fallback.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    public function testActualGateRowsKeepAllValuesAndNeverInventRequiredMinimum(): void
    {
        global $wpdb;
        self::assertSame([], Groups::readGateValuesStrict(self::GROUP));
        $expected = [Groups::META_KIND => 'delegators', Groups::META_CHAIN_ID => (string) $this->chain,
            Groups::META_VALIDATOR_ID => (string) $this->validator, Groups::META_OPERATOR => 'community-producer-operator'];
        foreach ($expected as $key => $value) { $this->meta($key, $value); }
        $actual = Groups::readGateValuesStrict(self::GROUP);
        self::assertArrayNotHasKey(Groups::META_MIN_STAKE, $actual);
        foreach ($expected as $key => $value) { self::assertSame([$value], $actual[$key]); }
        $this->meta(Groups::META_MIN_STAKE, '1');
        $this->meta(Groups::META_MIN_STAKE, '1');
        $wpdb->resetQueryCount();
        self::assertSame(['1', '1'], Groups::readGateValuesStrict(self::GROUP)[Groups::META_MIN_STAKE]);
        self::assertSame(1, $wpdb->queryCount);
        $this->meta(Groups::META_MIN_STAKE, '2');
        self::assertSame(['1', '1', '2'], Groups::readGateValuesStrict(self::GROUP)[Groups::META_MIN_STAKE], 'The consumer must see a conflict, not a first-value projection.');
    }

    public function testActualGateOverflowCaseVariantAndSilentFaultRefuseWholeRead(): void
    {
        global $wpdb;
        // The existing shared limit is five requested keys ×5 rows/pair.
        for ($i = 0; $i < 25; $i++) { $this->meta(Groups::META_KIND, 'delegators'); }
        try { Groups::readGateValuesStrict(self::GROUP); self::fail('A full bounded result is not a complete gate proof.'); }
        catch (RepositoryReadFailure) { self::assertTrue(true); }
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::GROUP]);
        $this->meta(strtoupper(Groups::META_KIND), 'delegators');
        try { Groups::readGateValuesStrict(self::GROUP); self::fail('A collation match is not an exact saved key.'); }
        catch (RepositoryReadFailure) { self::assertTrue(true); }
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::GROUP]);
        $this->meta(Groups::META_KIND, 'delegators');
        $wpdb->failSilentlyMatching = '/SELECT post_id, meta_key, meta_value/';
        try { Groups::readGateValuesStrict(self::GROUP); self::fail('A silent read fault must not become absent values.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    public function testMetadataWriterUpdatesEveryMatchingValueAndPreservesRowIdentityAndScope(): void
    {
        global $wpdb;
        $this->meta(Groups::META_MIN_STAKE, '1.50');
        $this->meta(Groups::META_MIN_STAKE, '1.500000');
        $this->meta(Groups::META_KIND, 'delegators');
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::GROUP + 1,
            'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => '9']));
        $ids = $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
            self::GROUP, Groups::META_MIN_STAKE));
        self::assertCount(2, $ids);

        self::assertTrue(Groups::writeMinStake(self::GROUP, '2'));
        self::assertSame(['2', '2'], Groups::readMinStakeValuesStrict(self::GROUP));
        self::assertSame($ids, $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
            self::GROUP, Groups::META_MIN_STAKE)));
        self::assertSame(['delegators'], Groups::readGateValuesStrict(self::GROUP)[Groups::META_KIND]);
        self::assertSame(['9'], Groups::readMinStakeValuesStrict(self::GROUP + 1));
    }

    private function meta(string $key, string $value): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::GROUP, 'meta_key' => $key, 'meta_value' => $value]));
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([self::PAGE, self::GROUP, self::GROUP + 1] as $id) {
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id]);
            $wpdb->delete($wpdb->posts, ['ID' => $id]);
        }
        if ($this->validator > 0) { $wpdb->delete(Validators::table(), ['id' => $this->validator]); }
        $wpdb->delete(ChainRepository::table(), ['slug' => 'community-producer-fixture']);
    }
}
