<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Groups;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Card control SQL on disposable CI databases, never a local database. */
#[Group('integration')]
#[Group('mariadb')]
final class DelegatorCardFactsIntegrationTest extends TestCase
{
    private const PAGE = 1321101;
    private const GROUP = 1321201;
    private int $chain = 0;

    protected function setUp(): void
    {
        $this->purge();
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), ['slug' => 'card-community-fixture',
            'name' => 'Card community fixture', 'chain_type' => 'cosmos']));
        $this->chain = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testAllRetainedPayloadsBlockCreationAndBinaryKeyAbsenceUsesOneQuery(): void
    {
        global $wpdb;
        $ids = range(self::PAGE, self::PAGE + 49);
        $wpdb->resetQueryCount();
        self::assertSame(array_fill_keys($ids, true), Groups::creationAbsenceForPagesStrict($ids));
        self::assertSame(1, $wpdb->queryCount);
        foreach (['{"state":"reserved"}', '{"state":"draft"}', '{"state":"complete"}', '{malformed', '', null] as $offset => $raw) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE + $offset,
                'meta_key' => Groups::META_CREATION_RESERVATION, 'meta_value' => $raw]));
        }
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE + 6,
            'meta_key' => strtoupper(Groups::META_CREATION_RESERVATION), 'meta_value' => '{malformed']));
        $facts = Groups::creationAbsenceForPagesStrict($ids);
        foreach (range(0, 5) as $offset) { self::assertFalse($facts[self::PAGE + $offset]); }
        self::assertTrue($facts[self::PAGE + 6], 'A differently cased key is not the canonical private reservation.');
        $wpdb->failSilentlyMatching = '/AS reservation_absent/';
        try { Groups::creationAbsenceForPagesStrict($ids); self::fail('Unreadable storage cannot establish absence.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    public function testTrashedOrRemovedCompleteGroupDoesNotReopenOrdinaryCreation(): void
    {
        global $wpdb;
        $validator = $this->validator(self::PAGE, 0);
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => self::GROUP, 'post_type' => 'peepso-group', 'post_status' => 'trash']));
        foreach ([Groups::META_KIND => Groups::KIND_DELEGATORS, Groups::META_VALIDATOR_ID => (string) $validator] as $key => $raw) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::GROUP, 'meta_key' => $key, 'meta_value' => $raw]));
        }
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => Groups::META_CREATION_RESERVATION, 'meta_value' => '{"state":"complete"}']));
        self::assertSame([], Groups::findGroupIdsForValidatorsBatchStrict([$validator]));
        self::assertSame([self::PAGE => false], Groups::creationAbsenceForPagesStrict([self::PAGE]));
        self::assertNotFalse($wpdb->delete($wpdb->posts, ['ID' => self::GROUP]));
        self::assertSame([self::PAGE => false], Groups::creationAbsenceForPagesStrict([self::PAGE]));
    }

    public function testFiftyPageWalletBatchMatchesCanonicalBindingsAndRejectsPerPageOverflow(): void
    {
        global $wpdb;
        $ids = range(self::PAGE, self::PAGE + 49);
        $expected = [];
        foreach ($ids as $page) {
            $expected[$page] = $this->validator($page, 0);
        }
        // A conflicting fallback does not replace a confirmed wallet leg.
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $expected[self::PAGE + 1]]));
        $wpdb->resetQueryCount();
        $rows = Validators::findCommunityRowsByPageIdsStrict($ids);
        self::assertSame(1, $wpdb->queryCount);
        self::assertCount(50, $rows);
        foreach ($ids as $page) { self::assertSame([$expected[$page]], array_column($rows[$page], 'validator_id')); }
        self::assertSame(array_column(Validators::findAllByPageIdStrict(self::PAGE), 'validator_id'), array_column($rows[self::PAGE], 'validator_id'));
        foreach (range(1, 32) as $offset) { $this->validator(self::PAGE, $offset); }
        try { Validators::findCommunityRowsByPageIdsStrict($ids); self::fail('One overflowing page cannot produce a partial grid.'); }
        catch (RepositoryReadFailure) { self::assertTrue(true); }
    }

    private function validator(int $page, int $offset): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), ['user_id' => 1321301, 'post_id' => $page,
            'wallet_address' => "card-community-wallet-{$page}-{$offset}", 'chain_id' => $this->chain, 'wallet_type' => 'validator']));
        $wallet = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(Validators::table(), ['wallet_link_id' => $wallet, 'chain_id' => $this->chain,
            'operator_address' => "card-community-validator-{$page}-{$offset}", 'moniker' => 'Card fixture', 'expires_at' => '2000-01-01 00:00:00']));
        return (int) $wpdb->insert_id;
    }

    private function purge(): void
    {
        global $wpdb;
        $last = self::PAGE + 49;
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN " . self::PAGE . " AND {$last} OR post_id = " . self::GROUP);
        $wpdb->delete($wpdb->posts, ['ID' => self::GROUP]);
        $wpdb->query('DELETE FROM ' . Validators::table() . " WHERE operator_address LIKE 'card-community-validator-%'");
        $wpdb->query('DELETE FROM ' . WalletRepository::table() . " WHERE wallet_address LIKE 'card-community-wallet-%'");
        $wpdb->delete(ChainRepository::table(), ['slug' => 'card-community-fixture']);
    }
}
