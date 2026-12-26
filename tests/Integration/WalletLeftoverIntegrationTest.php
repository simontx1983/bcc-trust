<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\DelegationRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletLeftoverRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\WalletRemovalCleanup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What the daily look calls a leftover, on a real server. Where it goes on
 * and what it does with one: tests/Unit/WalletLeftoverCheckTest.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(WalletLeftoverRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletLeftoverIntegrationTest extends TestCase
{
    private const FIRST  = 972501;
    private const SECOND = 972502;
    private const LINKED = 9725001; // link ids: one that exists, two that don't
    private const GONE   = 9725002;
    private const GONE_2 = 9725003;
    private const WALLET = '0x9725019725019725019725019725019725019725';
    private const CHAIN  = 'leftover-test';

    private MysqliWpdb $db;
    private int $chain;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-delegations.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-quest-log.php';
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->db = $GLOBALS['wpdb'];
        bcc_onchain_create_delegations_table();
        bcc_trust_create_quest_log_table();
        if ($this->db->get_var($this->db->prepare('SHOW TABLES LIKE %s', SignalRepository::table())) !== SignalRepository::table()) {
            SignalRepository::install_own_table();
        }

        $this->purge();
        $this->chain = $this->insert(ChainRepository::table(), ['slug' => self::CHAIN, 'name' => self::CHAIN, 'chain_type' => 'evm', 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        $this->db->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        $members = self::FIRST . ', ' . self::SECOND;
        foreach ([SignalRepository::table(), WalletRepository::table(), ClaimRepository::table(), TableRegistry::questLog(), NftSelectionRepository::table()] as $table) {
            $this->db->query("DELETE FROM `{$table}` WHERE user_id IN ({$members})");
        }
        foreach ([NftHoldingsRepository::table(), DelegationRepository::table(), CollectionRepository::table(), ValidatorRepository::table()] as $table) {
            $this->db->query("DELETE FROM `{$table}` WHERE wallet_link_id BETWEEN " . self::LINKED . ' AND ' . self::GONE_2);
        }
        $this->db->query('DELETE FROM `' . CollectionRepository::table() . "` WHERE contract_address LIKE 'leftover-test%'");
        $this->db->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE 'leftover-test%'");
        $this->db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = '" . self::CHAIN . "'");
        $this->db->query('DELETE FROM `' . TableRegistry::scores() . '` WHERE page_id BETWEEN 9725100 AND 9725199');
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): int
    {
        self::assertNotFalse($this->db->insert($table, $row), "fixture {$table}: {$this->db->last_error}");

        return $this->db->insert_id;
    }

    /** @param array<string, mixed> $change */
    private function link(int $member, array $change = []): void
    {
        $this->insert(WalletRepository::table(), $change + [
            'user_id' => $member, 'post_id' => 0, 'wallet_address' => self::WALLET, 'chain_id' => $this->chain,
            'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00',
        ]);
    }

    /**
     * The answer without rows of other suites.
     *
     * @param list<array{id: int, user_id: int, left: bool}> $rows
     * @param list<int> $ids
     * @return array<int, bool> id => is it a leftover
     */
    private static function only(array $rows, array $ids): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (in_array($row['id'], $ids, true)) {
                $out[$row['id']] = $row['left'];
            }
        }

        return $out;
    }

    public function testALinkIdIsLeftOverInWhicheverTableItIs(): void
    {
        $this->link(self::FIRST, ['id' => self::LINKED]);
        $now  = '2026-12-01 00:00:00';
        $rows = [
            NftHoldingsRepository::table()  => ['contract_address' => '0xc', 'token_id' => '1', 'last_seen_block' => 1, 'confirmed_at' => $now],
            NftSelectionRepository::table() => ['user_id' => self::FIRST, 'contract_address' => '0xc', 'token_id' => '1'],
            DelegationRepository::table()   => ['validator_address' => 'val', 'fetched_at' => $now, 'expires_at' => $now],
            CollectionRepository::table()   => ['contract_address' => 'leftover-test', 'expires_at' => $now],
            ValidatorRepository::table()    => ['operator_address' => 'leftover-test', 'expires_at' => $now],
        ];
        $ids = [self::LINKED, self::GONE, self::GONE_2];

        foreach ($rows as $table => $row) {
            foreach ([self::GONE_2, self::LINKED] as $link) {
                $extra = isset($row['contract_address']) ? ['contract_address' => $row['contract_address'] . $link] : ['wallet_link_id' => $link];
                $extra = isset($row['operator_address']) ? ['operator_address' => $row['operator_address'] . $link] : $extra;
                $this->insert($table, $extra + $row + ['wallet_link_id' => $link, 'chain_id' => $this->chain]);
            }
            self::assertSame(
                [self::LINKED => false, self::GONE_2 => true],
                self::only(WalletLeftoverRepository::linkIdsAfterOrThrow(self::LINKED - 1, 50), $ids),
                $table
            );
            self::assertSame(
                [['id' => self::LINKED, 'user_id' => 0, 'left' => false]],
                WalletLeftoverRepository::linkIdsAfterOrThrow(self::LINKED - 1, 1),
                $table . ': the lowest id first, so none is passed over'
            );

            // The repair takes the dead one and leaves the other.
            WalletRemovalCleanup::removeDeadLinkData(self::GONE_2);
            WalletRemovalCleanup::removeDeadLinkData(self::LINKED);
            self::assertSame(
                [self::LINKED => false],
                self::only(WalletLeftoverRepository::linkIdsAfterOrThrow(self::LINKED - 1, 50), $ids),
                $table
            );
            $this->db->query("DELETE FROM `{$table}` WHERE wallet_link_id = " . self::LINKED);
        }
    }

    /** The same id in two tables is one leftover, and the portion goes by id across all five. */
    public function testThePortionGoesByLinkIdAcrossTheTables(): void
    {
        $now = '2026-12-01 00:00:00';
        $this->insert(NftHoldingsRepository::table(), ['wallet_link_id' => self::GONE_2, 'chain_id' => $this->chain, 'contract_address' => '0xc', 'token_id' => '1', 'last_seen_block' => 1, 'confirmed_at' => $now]);
        foreach ([self::GONE, self::GONE_2] as $link) {
            $this->insert(DelegationRepository::table(), ['wallet_link_id' => $link, 'chain_id' => $this->chain, 'validator_address' => 'val', 'fetched_at' => $now, 'expires_at' => $now]);
        }

        self::assertSame([self::GONE], array_column(WalletLeftoverRepository::linkIdsAfterOrThrow(self::LINKED, 1), 'id'));
        self::assertSame([self::GONE_2], array_column(WalletLeftoverRepository::linkIdsAfterOrThrow(self::GONE, 1), 'id'));
        self::assertSame([self::GONE, self::GONE_2], array_slice(array_column(WalletLeftoverRepository::linkIdsAfterOrThrow(self::LINKED, 50), 'id'), 0, 2));
    }

    public function testPointsAndClaimsAreLeftOverWithoutThisMembersVerifiedWallet(): void
    {
        $points = $this->insert(SignalRepository::table(), ['user_id' => self::FIRST, 'wallet_address' => self::WALLET, 'chain' => self::CHAIN, 'score_contribution' => 5.0]);
        $claim  = ['user_id' => self::FIRST, 'entity_type' => 'collection', 'claim_role' => 'holder', 'status' => 'verified', 'wallet_address' => self::WALLET, 'chain_id' => $this->chain];
        $claims = $this->insert(ClaimRepository::table(), ['entity_id' => 9725001] + $claim);
        $staff  = $this->insert(ClaimRepository::table(), ['entity_id' => 9725002, 'wallet_address' => '', 'chain_id' => 0] + $claim);
        $ended  = $this->insert(ClaimRepository::table(), ['entity_id' => 9725003, 'status' => 'revoked'] + $claim);

        $see = function () use ($points, $claims, $staff, $ended): array {
            return [
                self::only(WalletLeftoverRepository::pointsAfterOrThrow($points - 1, 50), [$points]),
                self::only(WalletLeftoverRepository::claimsAfterOrThrow($claims - 1, 50), [$claims, $staff, $ended]),
            ];
        };
        $left = [[$points => true], [$claims => true]];
        $fine = [[$points => false], [$claims => false]];

        self::assertSame($left, $see(), 'no wallet; and neither a staff claim nor an ended one is looked at');

        $this->link(self::SECOND);
        self::assertSame($left, $see(), 'the wallet is somebody else\'s now');

        $links = WalletRepository::table();
        $this->db->query("DELETE FROM `{$links}` WHERE user_id = " . self::SECOND);
        $this->link(self::FIRST, ['verified_at' => null]);
        self::assertSame($left, $see(), 'linked but not verified');

        $this->db->query("UPDATE `{$links}` SET verified_at = '2026-11-01 00:00:00' WHERE user_id = " . self::FIRST);
        self::assertSame($fine, $see());

        $this->db->query('UPDATE `' . ChainRepository::table() . "` SET is_active = 0 WHERE id = {$this->chain}");
        self::assertSame($fine, $see(), 'a chain that is switched off is still that chain');
    }

    public function testTheQuestIsLeftOverWithoutAnyVerifiedWallet(): void
    {
        $quest = $this->insert(TableRegistry::questLog(), ['user_id' => self::FIRST, 'quest_slug' => 'connect_wallet', 'completed_at' => '2026-11-01 00:00:00']);
        $other = $this->insert(TableRegistry::questLog(), ['user_id' => self::FIRST, 'quest_slug' => 'first_vouch', 'completed_at' => '2026-11-01 00:00:00']);
        $see   = static fn (): array => self::only(WalletLeftoverRepository::questsAfterOrThrow($quest - 1, 50), [$quest, $other]);

        $this->link(self::SECOND);
        self::assertSame([$quest => true], $see());

        $this->link(self::FIRST, ['wallet_address' => 'another-one']);
        self::assertSame([$quest => false], $see());
    }

    public function testPagesWithABonusOncePerPage(): void
    {
        foreach ([[9725101, 0, 5.0], [9725101, 3, 5.0], [9725102, 0, 0.0], [9725103, 0, 1.25]] as [$page, $category, $bonus]) {
            $this->insert(TableRegistry::scores(), ['page_id' => $page, 'category_id' => $category, 'page_owner_id' => self::FIRST, 'total_score' => 50.0, 'onchain_bonus' => $bonus]);
        }

        self::assertSame([9725101 => 5.0], WalletLeftoverRepository::bonusPagesAfterOrThrow(9725100, 1));
        self::assertSame([9725103 => 1.25], WalletLeftoverRepository::bonusPagesAfterOrThrow(9725101, 1));
    }

    public function testAFailedReadIsNeverNothingLeft(): void
    {
        $this->link(self::FIRST);
        self::assertTrue(WalletLeftoverRepository::anyLinkOrThrow());

        foreach ([
            static fn () => WalletLeftoverRepository::anyLinkOrThrow(),
            static fn () => WalletLeftoverRepository::linkIdsAfterOrThrow(0, 1),
            static fn () => WalletLeftoverRepository::pointsAfterOrThrow(0, 1),
            static fn () => WalletLeftoverRepository::claimsAfterOrThrow(0, 1),
            static fn () => WalletLeftoverRepository::questsAfterOrThrow(0, 1),
            static fn () => WalletLeftoverRepository::bonusPagesAfterOrThrow(0, 1),
        ] as $n => $read) {
            $this->db->failQueriesMatching = '/^\s*SELECT/';
            try {
                $read();
                self::fail("read {$n} must throw");
            } catch (RepositoryReadFailure) {
            }
            $this->db->clearFaultInjection();
        }
    }
}
