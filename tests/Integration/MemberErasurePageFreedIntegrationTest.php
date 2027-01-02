<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\ScoreContributorService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\MemberErasureRepository;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Services\MemberErasure;
use BCC\Trust\Core\Services\MemberErasureJob;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\PageOwnershipAligner;
use BCC\Trust\Tests\Support\MemberErasureTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The page of a claimed validator when its owner's account is deleted and the
 * page can't be freed at the first try: PageOwnershipAligner frees it later,
 * also when the account turns out to live on. On a real database, with the
 * deletion and the aligner as they run.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberErasurePageFreedIntegrationTest extends TestCase
{
    private const ALICE  = 986711;
    private const BOB    = 986712;
    private const PAGE   = 986721;
    private const WALLET = 'cosmos1erasurepage';
    private const SLUG   = 'erasure-page-test';

    private MysqliWpdb $db;
    private int $chain;
    private int $validator;

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-erasure-integration-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        foreach ([
            'function add_filter(...$a): bool { return true; }',
            'function remove_filter(...$a): bool { return true; }',
            'function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }',
            'function clean_post_cache($post): void {}',
            'function get_post_field(string $field, $post = null) { return (string) $GLOBALS["wpdb"]->get_var("SELECT post_author FROM wp_posts WHERE ID = " . (int) $post); }',
            'function wp_update_post($p = [], $e = false, $f = true) { $GLOBALS["wpdb"]->query("UPDATE wp_posts SET post_author = " . (int) $p["post_author"] . " WHERE ID = " . (int) $p["ID"]); return $p["ID"]; }',
            'final class PeepSoPageUser {
                public function __construct(private int $page, private int $user) {}
                public function member_modify(string $status): bool {
                    return $GLOBALS["wpdb"]->query("UPDATE wp_peepso_page_members SET pm_user_status = \'{$status}\' WHERE pm_page_id = {$this->page} AND pm_user_id = {$this->user}") !== false;
                }
            }',
        ] as $code) {
            eval($code);
        }
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'erasure-page-test-key');
        }
        $this->db = $GLOBALS['wpdb'];
        $this->db->clearFaultInjection();
        $GLOBALS['__erasure_hooks']         = [];
        $GLOBALS['__bcc_current_user']      = self::ALICE;
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['bcc_scheduled']           = [];

        $cache    = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved = (array) $cache->getValue();
        $resolved['bcc.resolve.score_contributor']   = new ScoreContributorService(Plugin::instance()->scoreRepository());
        $resolved['bcc.resolve.page_owner_resolver'] = new PageOwnerResolver();
        $cache->setValue(null, $resolved);

        require_once dirname(__DIR__) . '/Support/MemberErasureTables.php';
        MemberErasureTables::ensure();
        $this->db->query("CREATE TABLE IF NOT EXISTS `{$this->db->prefix}peepso_page_members` (pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pm_user_id BIGINT UNSIGNED NOT NULL, pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (pm_id))");
        $this->removeRows();

        foreach ([self::ALICE, self::BOB] as $id) {
            $this->insert($this->db->users, ['ID' => $id, 'user_login' => 'u_' . $id]);
            $this->insert($this->db->usermeta, ['user_id' => $id, 'meta_key' => HandleService::META_HANDLE, 'meta_value' => 'handle' . $id]);
            $this->insert($this->db->usermeta, ['user_id' => $id, 'meta_key' => $this->db->prefix . 'capabilities', 'meta_value' => 'a:0:{}']);
        }
        $this->insert(ChainRepository::table(), ['slug' => self::SLUG, 'name' => self::SLUG, 'chain_type' => 'cosmos', 'is_active' => 1]);
        $this->chain = $this->db->insert_id;
        $this->insert($this->db->posts, ['ID' => self::PAGE, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => self::ALICE]);
        $this->insert($this->db->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => null, 'operator_address' => 'erasure-page', 'chain_id' => $this->chain,
            'moniker' => 'Erasure page', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        $this->validator = $this->db->insert_id;
        $this->insert($this->db->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]);
        $this->insert($this->db->prefix . 'peepso_page_members', ['pm_user_id' => self::ALICE, 'pm_page_id' => self::PAGE, 'pm_user_status' => 'member_owner']);
        $this->insert(TableRegistry::scores(), ['page_id' => self::PAGE, 'category_id' => 0, 'page_owner_id' => self::ALICE, 'total_score' => 62.0, 'reputation_tier' => 'neutral']);
        $this->insert(WalletRepository::table(), [
            'user_id' => self::ALICE, 'post_id' => 0, 'wallet_address' => self::WALLET, 'chain_id' => $this->chain,
            'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00',
        ]);

        (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->register();
    }

    protected function tearDown(): void
    {
        $this->db->clearFaultInjection();
        $this->removeRows();
    }

    // ── the account goes ────────────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function whatGoesWrong(): iterable
    {
        yield 'the page could not be freed'         => ['release'];
        yield 'the claims could not be read'        => ['claims'];
        yield 'a claim came late, and the same then' => ['late'];
        yield 'the score rows could not be moved'   => ['scores'];
    }

    #[DataProvider('whatGoesWrong')]
    public function testAPageLeftBehindIsFreedOnceTheAccountIsGone(string $what): void
    {
        if ($what === 'late') {
            \add_action('delete_user', fn () => $this->claim(), 99);
        } else {
            $this->claim();
        }
        $this->refuse($what);

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertGreaterThan(0, $this->db->injectedFailures);
        $this->db->clearFaultInjection();
        self::assertSame([], $this->claimsOf(self::ALICE), 'nothing of the claim stays, freed or not');
        self::assertContains(self::ALICE, $this->namedOnThePage(), 'the page still names them');

        PageOwnershipAligner::sweep();

        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
        self::assertSame([], PageOwnershipAligner::pending());
    }

    // ── the account stays ───────────────────────────────────────────────

    /** @return iterable<string, array{string, string}> */
    public static function whereItStops(): iterable
    {
        foreach (['wallet' => 'a wallet', 'staff' => 'staff', 'siws' => 'a signature'] as $method => $proof) {
            yield "claimed with {$proof}, before WordPress begins"          => ['request', $method];
            yield "claimed with {$proof}, WordPress leaves it half deleted" => ['wordpress', $method];
        }
    }

    /** ⭐ Their claims are ended, so the page is not theirs any more. */
    #[DataProvider('whereItStops')]
    public function testAPageLeftBehindIsFreedWhenTheAccountStays(string $stop, string $method): void
    {
        $this->claim($method);
        $this->deleteAndStop($stop, true);
        self::assertSame([self::ALICE, self::ALICE, 'member_owner'], $this->namedOnThePage());

        $this->runTheJob();
        PageOwnershipAligner::sweep();

        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
        self::assertSame([], PageOwnershipAligner::pending());
        self::assertSame(match ($method) {
            'wallet' => [], // and then that goes, too
            'staff'  => ['page:revoked::0'], // as after any ended claim of this kind
            'siws'   => ['page:revoked:' . self::WALLET . ':' . $this->chain],
        }, $this->claimsOf(self::ALICE));
        self::assertSame(1, (new MemberErasureRepository())->countRows(WalletRepository::table(), 'user_id', self::ALICE), 'their wallet stays');
    }

    /** Then nothing of the claims is deleted either: the row still says whose page it was. */
    public function testAPageIsFreedAlsoWhenItsRowCouldNotBeKept(): void
    {
        $this->claim();
        $this->deleteAndStop('request', true, '^UPDATE `?' . ClaimRepository::table() . '`? c JOIN');
        self::assertCount(2, $this->claimsOf(self::ALICE));

        $this->runTheJob();
        PageOwnershipAligner::sweep();

        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
    }

    /** @return iterable<string, array{string}> */
    public static function whatKeepsAClaim(): iterable
    {
        yield 'the claims could not be read' => ['SELECT id FROM %s\s+WHERE user_id = \d+ AND status = \'verified\''];
        yield 'the claim could not be ended' => ['UPDATE %s SET status = \'revoked\''];
    }

    /** Then the claim stands, and the page is still theirs. The next deletion ends both. */
    #[DataProvider('whatKeepsAClaim')]
    public function testAClaimThatCouldNotBeEndedStaysWithTheAccount(string $pattern): void
    {
        $this->claim();
        $before = $this->claimsOf(self::ALICE);
        $this->deleteAndStop('request', false, sprintf($pattern, ClaimRepository::table()));
        self::assertSame($before, $this->claimsOf(self::ALICE));

        $this->runTheJob();
        PageOwnershipAligner::sweep();

        self::assertSame($before, $this->claimsOf(self::ALICE));
        self::assertSame([self::ALICE, self::ALICE, 'member_owner'], $this->namedOnThePage());

        $GLOBALS['__erasure_hooks']['delete_user'][99] = [];
        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        self::assertSame([], $this->claimsOf(self::ALICE));
        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
    }

    /** The first try freed it: nothing is kept. */
    public function testAPageThatWasFreedKeepsNoRow(): void
    {
        $this->claim();
        $this->deleteAndStop('request', false);

        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
        self::assertSame([], $this->claimsOf(self::ALICE));
    }

    /** The second try deletes the account: the kept row goes with it, freed or not. */
    public function testTheKeptRowGoesWithTheAccount(): void
    {
        $this->claim();
        $this->deleteAndStop('request', true);
        self::assertCount(1, $this->claimsOf(self::ALICE));
        $GLOBALS['__erasure_hooks']['delete_user'][99] = [];
        $this->refuse('release');

        self::assertTrue(MemberErasure::deleteAccount(self::ALICE));

        $this->db->clearFaultInjection();
        self::assertSame([], $this->claimsOf(self::ALICE));
        PageOwnershipAligner::sweep();
        self::assertSame([0, 0, 'member'], $this->namedOnThePage());
    }

    /** Everything else of the claims goes at once, and nobody else's row is touched. */
    public function testOnlyTheEndedOwnerRowOfAPageStillTheirsStays(): void
    {
        $this->claim();
        $this->claimRow('page', self::PAGE + 1, 'revoked');                          // somebody else's page
        $this->claimRow('page', self::PAGE + 2, 'active', 'administrator', 'team');  // a team place
        $this->claimRow('collection', 77, 'revoked');
        $this->insert($this->db->posts, ['ID' => self::PAGE + 1, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => self::BOB]);
        $this->claimRow('page', self::PAGE + 1, 'verified', user: self::BOB);

        $this->deleteAndStop('request', true);

        self::assertSame(['page:revoked::0'], $this->claimsOf(self::ALICE));
        self::assertSame(['page:verified:' . self::WALLET . ':' . $this->chain], $this->claimsOf(self::BOB));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function claim(string $method = 'wallet'): void
    {
        $this->claimRow('validator', $this->validator, method: $method);
        $this->claimRow('page', self::PAGE, method: $method);
    }

    private function claimRow(string $type, int $entity, string $status = 'verified', string $role = 'operator', string $method = 'wallet', int $user = self::ALICE): void
    {
        $this->insert(ClaimRepository::table(), [
            'user_id' => $user, 'entity_type' => $type, 'entity_id' => $entity,
            'wallet_address' => $method === 'staff' ? '' : self::WALLET, 'chain_id' => $method === 'staff' ? 0 : $this->chain,
            'claim_role' => $role, 'status' => $status, 'verification_method' => $method, 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** The database refuses what one part needs, for as long as the request runs. */
    private function refuse(string $what): void
    {
        $this->db->failQueriesMatching = match ($what) {
            'claims' => '/SELECT id FROM ' . ClaimRepository::table() . '\s+WHERE user_id = \d+ AND status = \'verified\'/',
            'scores' => '/^\s*UPDATE .*' . TableRegistry::scores() . '.* SET s?\.?page_owner_id = /s',
            default  => '/SELECT.*peepso_page_members/s',
        };
    }

    /** @param string $refusesToo one more pattern the database refuses */
    private function deleteAndStop(string $stop, bool $pageRefuses, string $refusesToo = ''): void
    {
        $refused = array_filter([$pageRefuses ? 'SELECT.*peepso_page_members' : '', $refusesToo]);
        if ($refused !== []) {
            $this->db->failQueriesMatching = '/' . implode('|', $refused) . '/s';
        }
        \add_action('delete_user', function () use ($stop, $refused): void {
            self::assertSame($refused !== [], $this->db->injectedFailures > 0, 'the database refused what it should');
            $this->db->clearFaultInjection();
            if ($stop === 'request') {
                throw new \RuntimeException('the request ends here');
            }
            $this->db->failQueriesMatching = '/^DELETE FROM `' . $this->db->users . '`/';
        }, 99);
        try {
            self::assertFalse(MemberErasure::deleteAccount(self::ALICE));
        } catch (\RuntimeException $e) {
            self::assertSame('the request ends here', $e->getMessage());
        }
        $this->db->clearFaultInjection();
        self::assertSame(1, (new MemberErasureRepository())->countRows($this->db->users, 'ID', self::ALICE), 'the account is still there');
    }

    private function runTheJob(): void
    {
        $this->db->update(TableRegistry::memberErasures(), ['next_run_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['user_id' => self::ALICE]);
        MemberErasureJob::run();
    }

    /** @return array{int, int, string} author, owner in the score row, place in PeepSo */
    private function namedOnThePage(): array
    {
        return [
            (int) $this->db->get_var('SELECT post_author FROM wp_posts WHERE ID = ' . self::PAGE),
            (int) $this->db->get_var('SELECT page_owner_id FROM `' . TableRegistry::scores() . '` WHERE page_id = ' . self::PAGE),
            (string) $this->db->get_var("SELECT pm_user_status FROM `{$this->db->prefix}peepso_page_members` WHERE pm_page_id = " . self::PAGE),
        ];
    }

    /** @return list<string> "type:status:address:chain" */
    private function claimsOf(int $userId): array
    {
        return $this->db->get_col("SELECT CONCAT_WS(':', entity_type, status, wallet_address, chain_id) FROM `" . ClaimRepository::table() . "` WHERE user_id = {$userId} ORDER BY id");
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($this->db->insert($table, $row), $table . ': ' . $this->db->last_error);
    }

    private function removeRows(): void
    {
        $members = self::ALICE . ', ' . self::BOB;
        $pages   = implode(', ', [self::PAGE, self::PAGE + 1, self::PAGE + 2]);
        foreach ([ClaimRepository::table() => 'user_id', WalletRepository::table() => 'user_id', SignalRepository::table() => 'user_id', $this->db->usermeta => 'user_id', $this->db->users => 'ID', TableRegistry::memberErasures() => 'user_id'] as $table => $column) {
            $this->db->query("DELETE FROM `{$table}` WHERE {$column} IN ({$members})");
        }
        foreach ([$this->db->posts => 'ID', $this->db->postmeta => 'post_id', TableRegistry::scores() => 'page_id', $this->db->prefix . 'peepso_page_members' => 'pm_page_id'] as $table => $column) {
            $this->db->query("DELETE FROM `{$table}` WHERE {$column} IN ({$pages})");
        }
        $this->db->query('DELETE FROM `' . TableRegistry::goneHandles() . '`');
        $this->db->query("DELETE FROM `{$this->db->prefix}bcc_onchain_validators` WHERE moniker = 'Erasure page'");
        $this->db->query('DELETE FROM `' . ChainRepository::table() . "` WHERE slug = '" . self::SLUG . "'");
        \delete_option(PageOwnershipAligner::PENDING);
        \delete_option(PageOwnershipAligner::DISCOVERY_CURSOR);
    }
}
