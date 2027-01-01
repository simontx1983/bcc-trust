<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoPagePrivacy;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorAddressRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Tests\Support\WatcherTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The validator list finds a page by the validator's whole public address, on
 * a real server and through both list queries.
 *
 * Two rules matter most: only the validator's own public address finds the
 * page, never a wallet somebody linked, and the answer is the same whether or
 * not the page is claimed. Every address here is made up.
 */
#[Group('integration')]
#[CoversClass(ValidatorAddressRepository::class)]
#[CoversClass(PageDiscoveryRepository::class)]
final class FindValidatorByAddressIntegrationTest extends TestCase
{
    private const MEMBER = 995960;

    private const COSMOS    = 'cosmosvaloper1madeupmadeupmadeupmadeupmadeupmadeupmade';
    private const THOR      = 'thor1madeupmadeupmadeupmadeupmadeupmadeupmade';
    private const POLKADOT  = '1MadeUpStashMadeUpStashMadeUpStashMadeUpStash7';
    private const NEAR_NAME = 'made-up.pool.near';
    private const NEAR_HEX  = '00aa11bb22cc33dd44ee55ff00aa11bb22cc33dd44ee55ff00aa11bb22cc33dd';
    private const IDENTITY  = 'MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11';
    private const IDENTITY2 = 'MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode22';
    private const VOTE      = 'MadeUpVoteMadeUpVoteMadeUpVoteMadeUpVote33';
    private const HIDDEN    = 'MadeUpHideMadeUpHideMadeUpHideMadeUpHide44';
    private const DRAFT     = 'MadeUpDraftMadeUpDraftMadeUpDraftMadeUp55';

    /** The other wallet of the member who runs the Polkadot page. */
    private const OTHER_WALLET = '1MadeUpWALLETMadeUpWALLETMadeUpWALLETMadeUpW77';

    /** @var array<int, array{string, string, string|null, string}> page => [chain, operator address, vote account, state] */
    private const PAGES = [
        995501 => ['cosmos', self::COSMOS, null, 'open'],
        995502 => ['thorchain', self::THOR, null, 'open'],
        995503 => ['polkadot', self::POLKADOT, null, 'open'],
        995504 => ['near', self::NEAR_NAME, null, 'open'],
        995505 => ['near', self::NEAR_HEX, null, 'open'],
        995506 => ['solana', self::IDENTITY, self::VOTE, 'open'],
        995507 => ['solana', self::IDENTITY2, self::VOTE, 'open'],
        995508 => ['solana', self::HIDDEN, null, 'secret'],
        995509 => ['solana', self::DRAFT, null, 'draft'],
    ];

    protected function setUp(): void
    {
        $this->ensureTables();
        require_once dirname(__DIR__) . '/Support/WatcherTables.php';
        WatcherTables::ensure();
        $this->purge();
        $this->seed();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function searches(): iterable
    {
        yield 'Cosmos operator'               => [self::COSMOS, [995501]];
        yield 'Cosmos operator, in capitals'  => [strtoupper(self::COSMOS), [995501]];
        yield 'THORChain node'                => [self::THOR, [995502]];
        yield 'Polkadot stash'                => [self::POLKADOT, [995503]];
        yield 'NEAR pool'                     => [self::NEAR_NAME, [995504]];
        yield 'NEAR pool, 64 characters'      => [self::NEAR_HEX, [995505]];
        yield 'Solana identity'               => [self::IDENTITY, [995506]];
        yield 'Solana vote account, two rows' => [self::VOTE, [995506, 995507]];

        yield 'Solana in small letters'       => [strtolower(self::IDENTITY), []];
        yield 'vote account in small letters' => [strtolower(self::VOTE), []];
        yield 'Polkadot in small letters'     => [strtolower(self::POLKADOT), []];
        yield 'the end is missing'            => [substr(self::COSMOS, 0, -1), []];
        yield 'one character too many'        => [self::IDENTITY . '1', []];
        yield 'the account of the same key'   => [str_replace('valoper', '', self::COSMOS), []];
        yield 'a secret page'                 => [self::HIDDEN, []];
        yield 'an unpublished page'           => [self::DRAFT, []];
        yield 'an address nobody has'         => ['MadeUpNobodyMadeUpNobodyMadeUpNobody99', []];
    }

    /** @param list<int> $pages */
    #[DataProvider('searches')]
    public function testASearchFindsThePageOfAWholeAddress(string $search, array $pages): void
    {
        self::assertFound($pages, $search);
    }

    /** A page's owner, their wallets and their claim change nothing about what is found. */
    public function testAClaimChangesNothingAndNoWalletIsFound(): void
    {
        global $wpdb;

        $searches = [...array_column(iterator_to_array(self::searches()), 0), self::OTHER_WALLET];
        $answers  = static fn (): array => array_map(static fn (string $s): array => self::found($s), $searches);

        $before = $answers();
        self::assertSame([], end($before));

        $chain = ChainRepository::resolveIdAnyState('polkadot');
        foreach ([self::POLKADOT => 995503, self::OTHER_WALLET => 995503] as $wallet => $page) {
            self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
                'user_id' => self::MEMBER, 'post_id' => $page, 'wallet_address' => $wallet,
                'chain_id' => $chain, 'wallet_type' => 'user', 'verified_at' => '2026-01-01 00:00:00',
            ]), 'wallet fixture: ' . $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
                'user_id' => self::MEMBER, 'entity_type' => 'page', 'entity_id' => $wallet === self::POLKADOT ? 995503 : 995504,
                'wallet_address' => $wallet, 'chain_id' => $chain, 'claim_role' => 'operator', 'status' => 'verified',
            ]), 'claim fixture: ' . $wpdb->last_error);
        }
        // The page's validator row is tied to the member's other wallet, as a claim does.
        $link = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . WalletRepository::table() . ' WHERE wallet_address = %s', self::OTHER_WALLET));
        self::assertSame(1, $wpdb->update(ValidatorRepository::table(), ['wallet_link_id' => $link], ['operator_address' => self::POLKADOT]));

        self::assertSame($before, $answers());
    }

    /** The other rules of the list stay: its filters, its total and its title search. */
    public function testTheListKeepsItsOwnRules(): void
    {
        $byType = PageDiscoveryRepository::queryFromReadModel(['nft'], 'newest', false, '', 0.0, false, 0, 50, 1, self::COSMOS);
        self::assertSame([], $byType['rows'], 'the page type filter');

        $onChain = PageDiscoveryRepository::queryFromReadModel([], 'newest', false, '', 0.0, false, 0, 50, 1, self::COSMOS, false, 'solana');
        self::assertSame([], $onChain['rows'], 'the network filter');

        $first = PageDiscoveryRepository::queryFromReadModel([], 'newest', false, '', 0.0, false, 0, 1, 1, self::VOTE);
        self::assertSame([2, 2, 1], [$first['total'], $first['pages'], count($first['rows'])], 'both pages are counted');

        self::assertFound([995502], 'Made up page 995502');
    }

    /** A title that holds the address is still found, together with the page it belongs to. */
    public function testATitleWithTheAddressIsFoundAsWell(): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update($wpdb->posts, ['post_title' => 'About ' . self::THOR], ['ID' => 995504]));

        self::assertFound([995502, 995504], self::THOR);
    }

    /** When the address cannot be looked up, the title search still answers. */
    public function testAFailedLookupLeavesTheTitleSearch(): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update($wpdb->posts, ['post_title' => 'About ' . self::VOTE], ['ID' => 995504]));

        foreach (['the address' => '/operator_address AS address/', 'its page' => '/AS validator_id/'] as $read => $pattern) {
            $wpdb->failQueriesMatching = $pattern;
            self::assertSame([995504], self::found(self::VOTE), $read);
            // One failure for each search: the title search itself did run.
            self::assertSame(1, $wpdb->injectedFailures, $read);
            $wpdb->clearFaultInjection();
        }
        self::assertFound([995504, 995506, 995507], self::VOTE);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @param list<int> $pages */
    private static function assertFound(array $pages, string $search): void
    {
        self::assertSame($pages, self::found($search), 'the read model');

        $fallback = PageDiscoveryRepository::queryFromPostsTable([], 'newest', false, '', 0.0, false, 0, 50, 1, $search);
        self::assertSame($pages, self::ids($fallback['rows']), 'the posts table');
        self::assertSame(count($pages), $fallback['total']);
    }

    /** @return list<int> */
    private static function found(string $search): array
    {
        $result = PageDiscoveryRepository::queryFromReadModel([], 'newest', false, '', 0.0, false, 0, 50, 1, $search);
        self::assertSame(count($result['rows']), $result['total']);

        return self::ids($result['rows']);
    }

    /**
     * @param list<object> $rows
     * @return list<int>
     */
    private static function ids(array $rows): array
    {
        $ids = array_map(static fn (object $r): int => (int) $r->ID, $rows);
        sort($ids);

        return $ids;
    }

    private function seed(): void
    {
        global $wpdb;

        foreach (self::PAGES as $page => [$slug, $address, $vote, $state]) {
            $chain = ChainRepository::resolveIdAnyState($slug);
            self::assertIsInt($chain, "the chain registry must know {$slug}");
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID' => $page, 'post_title' => "Made up page {$page}", 'post_name' => "made-up-{$page}", 'post_type' => 'peepso-page',
                'post_status' => $state === 'draft' ? 'draft' : 'publish', 'post_date' => '2026-01-01 00:00:00',
            ]), 'page fixture: ' . $wpdb->last_error);
            self::assertNotFalse($wpdb->insert(TableRegistry::pageReadModel(), ['page_id' => $page, 'page_type' => 'validator']), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
                'operator_address' => $address, 'vote_account' => $vote, 'chain_id' => $chain, 'expires_at' => '2030-01-01 00:00:00',
            ]), 'validator fixture: ' . $wpdb->last_error);
            $meta = ['_bcc_onchain_validator_id' => (string) $wpdb->insert_id];
            if ($state === 'secret') {
                $meta[PeepSoPagePrivacy::META_KEY] = (string) PeepSoPagePrivacy::SECRET;
            }
            foreach ($meta as $key => $value) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $page, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
        }
    }

    private function ensureTables(): void
    {
        global $wpdb;

        $readModel = TableRegistry::pageReadModel();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach ([
            'post_author' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_date'   => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
            }
        }
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$wpdb->usermeta} (
                umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                meta_key VARCHAR(255) DEFAULT NULL,
                meta_value LONGTEXT,
                PRIMARY KEY (umeta_id),
                KEY user_id (user_id)
            )"
        ), $wpdb->last_error);
    }

    /** wp_posts and wp_postmeta are emptied wholesale, as the sibling discovery suites do. */
    private function purge(): void
    {
        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
        $wpdb->query('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN 995501 AND 995599');
        $wpdb->query($wpdb->prepare('DELETE FROM ' . WalletRepository::table() . ' WHERE user_id = %d', self::MEMBER));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}bcc_onchain_claims WHERE user_id = %d", self::MEMBER));
        foreach (self::PAGES as [, $address]) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . ValidatorRepository::table() . ' WHERE operator_address = %s', $address));
        }
    }
}
