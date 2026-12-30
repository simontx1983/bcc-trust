<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\ScoreContributorService;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\BonusRetryService;
use BCC\Trust\Onchain\Services\BonusService;
use BCC\Trust\Onchain\Services\PageOwnershipAligner as A;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A page counts as aligned only when its score rows name its author too, on a
 * real database: the claims, the page, its PeepSo owner row and its score rows.
 *
 * Doubled: WordPress's own post functions, which work on the real rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(A::class)]
#[CoversClass(ScoreRepository::class)]
final class ScoreRowsFollowThePageOwnerIntegrationTest extends TestCase
{
    private const FORMER = 986501;
    private const NEXT   = 986502;
    private const THIRD  = 986503;
    private const OWN    = 986511;
    private const PAGE   = 986512;
    private const VALIDATOR = 986521;

    private const THE_MOVE = '/^\s*UPDATE .*bcc_trust_page_scores.* SET s?\.?page_owner_id = /s';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        foreach ([
            'do_action'           => 'function do_action(string $hook, ...$args): void {}',
            'get_current_user_id' => 'function get_current_user_id(): int { return 0; }',
            'add_action'          => 'function add_action(...$a): bool { return true; }',
            'add_filter'          => 'function add_filter(...$a): bool { return true; }',
            'remove_filter'       => 'function remove_filter(...$a): bool { return true; }',
            'wp_next_scheduled'   => 'function wp_next_scheduled(string $hook, array $args = []): int|false { return false; }',
            'clean_post_cache'    => 'function clean_post_cache($post): void {}',
            'get_post_field'      => 'function get_post_field(string $field, $post = null) { return (string) $GLOBALS["wpdb"]->get_var("SELECT post_author FROM wp_posts WHERE ID = " . (int) $post); }',
            'wp_update_post'      => 'function wp_update_post($p = [], $e = false, $f = true) { $GLOBALS["wpdb"]->query("UPDATE wp_posts SET post_author = " . (int) $p["post_author"] . " WHERE ID = " . (int) $p["ID"]); (array_shift($GLOBALS["__bcc_after_author"]) ?? static fn () => null)(); return $p["ID"]; }',
        ] as $name => $code) {
            if (!function_exists($name)) {
                eval($code);
            }
        }
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['bcc_scheduled']           = [];
        $GLOBALS['__bcc_after_author']      = []; // steps of somebody else, right after an author is written
        $wpdb = $GLOBALS['wpdb'];

        $cache    = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved = (array) $cache->getValue();
        $resolved['bcc.resolve.score_contributor']   = new ScoreContributorService(\BCC\Trust\Core\Plugin::instance()->scoreRepository());
        $resolved['bcc.resolve.page_owner_resolver'] = new PageOwnerResolver();
        $cache->setValue(null, $resolved);

        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_page_members` (pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pm_user_id BIGINT UNSIGNED NOT NULL, pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (pm_id))");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', SignalRepository::table())) !== SignalRepository::table()) {
            SignalRepository::install_own_table();
        }
        $this->removeRows();

        // The former owner's wallet carries a bonus of 4, on both of their pages.
        $chain = $wpdb->get_row('SELECT id, slug FROM `' . ChainRepository::table() . '` ORDER BY id LIMIT 1');
        $this->insert(WalletRepository::table(), ['user_id' => self::FORMER, 'post_id' => 0, 'wallet_address' => 'former-wallet', 'chain_id' => (int) $chain->id, 'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00']);
        $this->insert(SignalRepository::table(), ['user_id' => self::FORMER, 'wallet_address' => 'former-wallet', 'chain' => $chain->slug, 'score_contribution' => 4.0]);
        foreach ([self::FORMER, self::NEXT, self::THIRD] as $user) {
            $this->insert('wp_users', ['ID' => $user, 'user_login' => 'member-' . $user]);
        }
        foreach ([self::OWN, self::PAGE] as $page) {
            $this->insert('wp_posts', ['ID' => $page, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => self::FORMER]);
            $this->scoreRow($page, 0);
        }
        // Their claim on one of them has ended.
        $this->insert(ClaimRepository::table(), [
            'user_id' => self::FORMER, 'entity_type' => 'page', 'entity_id' => self::PAGE, 'wallet_address' => '', 'chain_id' => 0,
            'claim_role' => 'operator', 'status' => 'revoked', 'verification_method' => 'wallet',
        ]);
        A::schedule(self::PAGE);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->removeRows();
    }

    public function testAFreedPageKeepsNothingOfItsFormerOwner(): void
    {
        self::assertSame(A::OUTCOME_ALIGNED, A::align(self::PAGE));

        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE));
        self::assertSame([[self::FORMER, 4.0, 66.0, 'trusted']], self::rows(self::OWN), 'the page they still own is untouched');
        self::assertSame([], A::pending());
    }

    /**
     * The rows can't be moved at first. The former owner's next refresh still
     * finds them there; the next run takes both the rows and the bonus.
     */
    public function testRowsThatCouldNotBeMovedAreMovedByTheNextRun(): void
    {
        $this->failTheMove(2); // the release's own try, and this run's

        self::assertSame(A::OUTCOME_UNKNOWN, A::align(self::PAGE));
        self::assertSame(2, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame('0', get_post_field('post_author', self::PAGE), 'the page itself is free');
        self::assertSame([self::PAGE], A::pending(), 'but not done');
        self::assertSame(0, self::endedClaims(), 'the record of the ended claim is gone, and is not needed');

        BonusService::recomputeForMember(self::FORMER);
        A::sweep();

        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE));
        self::assertSame([], A::pending());
        BonusService::recomputeForMember(self::FORMER);
        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE), 'and nothing comes back');
    }

    /** Their claim has ended but the page can't be freed yet: it is still theirs, with the bonus, until it is. */
    public function testAPageThatCannotBeFreedYetLosesTheBonusWithItsOwner(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->prefix . 'peepso_page_members', ['pm_user_id' => self::FORMER, 'pm_page_id' => self::PAGE, 'pm_user_status' => 'banned']);

        self::assertSame(A::OUTCOME_MISALIGNED, A::align(self::PAGE));
        BonusService::recomputeForMember(self::FORMER);
        self::assertSame([[self::FORMER, 4.0, 66.0, 'trusted']], self::rows(self::PAGE));
        self::assertSame(1, self::endedClaims(), 'the record that lets a later run free it');

        $wpdb->delete($wpdb->prefix . 'peepso_page_members', ['pm_page_id' => self::PAGE]);
        self::assertSame(A::OUTCOME_ALIGNED, A::align(self::PAGE));
        BonusService::recomputeForMember(self::FORMER);

        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE));
        self::assertSame([[self::FORMER, 4.0, 66.0, 'trusted']], self::rows(self::OWN));
        self::assertSame(0, self::endedClaims());
    }

    /** Every row of the page moves, not only the first. */
    public function testEveryCategoryRowFollows(): void
    {
        $this->scoreRow(self::PAGE, 7);
        $this->failTheMove(1); // the release's own try

        self::assertSame(A::OUTCOME_ALIGNED, A::align(self::PAGE));
        self::assertSame([0, 0], array_column(self::rows(self::PAGE), 0));
    }

    /** Somebody else owns the page by the time of the retry: the rows go to them, never to nobody. */
    public function testTheNextOwnerGetsTheRows(): void
    {
        $GLOBALS['wpdb']->query('UPDATE wp_posts SET post_author = ' . self::NEXT . ' WHERE ID = ' . self::PAGE);

        self::scores()->releaseOwner(self::OWN, self::FORMER, self::THIRD); // another page that differs

        self::scores()->followTheAuthor(self::PAGE);

        self::assertSame([self::NEXT], array_column(self::rows(self::PAGE), 0));
        self::assertSame([self::THIRD], array_column(self::rows(self::OWN), 0), 'only the page that was named');
        self::assertFalse(self::scores()->namesAnotherThanTheAuthor(self::PAGE));
    }

    /** @return iterable<string, array{int, string}> author, and the third person's place on the page */
    public static function undecided(): iterable
    {
        yield 'an author the claims never named'   => [self::NEXT, 'member'];
        yield 'nobody, but somebody else is owner' => [0, 'member_owner'];
    }

    #[DataProvider('undecided')]
    public function testAnUndecidedPageKeepsItsRows(int $author, string $place): void
    {
        $GLOBALS['wpdb']->query('UPDATE wp_posts SET post_author = ' . $author . ' WHERE ID = ' . self::PAGE);
        $this->insert($GLOBALS['wpdb']->prefix . 'peepso_page_members', ['pm_user_id' => self::THIRD, 'pm_page_id' => self::PAGE, 'pm_user_status' => $place]);

        self::assertSame(A::OUTCOME_MISALIGNED, A::align(self::PAGE));

        self::assertSame([[self::FORMER, 4.0, 66.0, 'trusted']], self::rows(self::PAGE));
        self::assertSame([self::PAGE], A::pending());
    }

    public function testAPageWithoutScoreRowsHasNothingToMove(): void
    {
        $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->prefix . 'bcc_trust_page_scores', ['page_id' => self::PAGE]);

        self::assertSame(A::OUTCOME_ALIGNED, A::align(self::PAGE));
        self::assertSame([], self::rows(self::PAGE));
        self::assertSame([], A::pending());
    }

    // ── a claim that ends while its page is handed over ─────────────────

    /** @return iterable<string, array{bool}> */
    public static function momentsAClaimCanEnd(): iterable
    {
        yield 'before the page is handed over' => [false];
        yield 'while it is handed over'        => [true];
    }

    /** The claim writes its bonus first and hands the page over second, as the two hooks do. */
    #[DataProvider('momentsAClaimCanEnd')]
    public function testAPageThatEndsUpWithoutAnOwnerKeepsNoBonus(bool $during): void
    {
        $this->claimOfTheUnownedPage(self::FORMER);
        BonusService::applyClaimBonus(self::FORMER, 'validator', self::VALIDATOR, 'operator');
        self::assertSame([[0, 5.0, 67.0, 'trusted']], self::rows(self::PAGE), 'control');

        $end = fn () => $GLOBALS['wpdb']->delete(ClaimRepository::table(), ['user_id' => self::FORMER]);
        $during ? $GLOBALS['__bcc_after_author'][] = $end : $end();
        \BCC\Trust\Core\Plugin::instance()->peepSoIntegration()->onPageClaimed(self::FORMER, self::PAGE);

        self::assertSame('0', get_post_field('post_author', self::PAGE));
        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE));
        BonusRetryService::processAll();
        self::assertSame([[0, 0.0, 62.0, 'neutral']], self::rows(self::PAGE), 'and nothing brings it back');
    }

    public function testAClaimThatStandsKeepsItsBonus(): void
    {
        $this->claimOfTheUnownedPage(self::FORMER);
        BonusService::applyClaimBonus(self::FORMER, 'validator', self::VALIDATOR, 'operator');

        \BCC\Trust\Core\Plugin::instance()->peepSoIntegration()->onPageClaimed(self::FORMER, self::PAGE);

        self::assertSame([[self::FORMER, 5.0, 67.0, 'trusted']], self::rows(self::PAGE));
    }

    /** Somebody else has claimed the page since: their bonus is on it, and they get the page next. */
    public function testTheNextClaimersBonusStays(): void
    {
        $this->claimOfTheUnownedPage(self::NEXT);
        BonusService::applyClaimBonus(self::NEXT, 'validator', self::VALIDATOR, 'operator');
        self::assertSame([[0, 5.0, 67.0, 'trusted']], self::rows(self::PAGE), 'control');

        \BCC\Trust\Core\Plugin::instance()->peepSoIntegration()->onPageClaimed(self::FORMER, self::PAGE); // their own claim is gone

        self::assertSame([[0, 5.0, 67.0, 'trusted']], self::rows(self::PAGE));
        self::assertSame([], get_option('bcc_onchain_pending_bonus', []));
    }

    /** Not known whether somebody holds the page: nothing is written now, the retry decides. */
    public function testClaimsThatCannotBeReadLeaveItToTheRetry(): void
    {
        $this->claimOfTheUnownedPage(self::FORMER);
        BonusService::applyClaimBonus(self::FORMER, 'validator', self::VALIDATOR, 'operator');
        $GLOBALS['wpdb']->failQueriesMatching = "/claim_role IN \\('operator','creator'\\)/";

        BonusService::clearForUnownedPage(self::PAGE);

        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame([[0, 5.0, 67.0, 'trusted']], self::rows(self::PAGE));
        self::assertSame([self::PAGE], array_keys(get_option('bcc_onchain_pending_bonus', [])));
    }

    /** Nobody owns the page, as after an earlier release, and this member has just claimed its validator. */
    private function claimOfTheUnownedPage(int $claimer): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('UPDATE wp_posts SET post_author = 0 WHERE ID = ' . self::PAGE);
        $wpdb->update($wpdb->prefix . 'bcc_trust_page_scores', ['page_owner_id' => 0, 'onchain_bonus' => 0, 'total_score' => 62, 'reputation_tier' => 'neutral'], ['page_id' => self::PAGE]);
        $wpdb->delete(ClaimRepository::table(), ['user_id' => self::FORMER]);
        $wpdb->delete(SignalRepository::table(), ['user_id' => self::FORMER]); // only the claim gives a bonus: 5
        $chain = (int) $wpdb->get_var('SELECT id FROM `' . ChainRepository::table() . '` ORDER BY id LIMIT 1');
        $this->insert(ValidatorRepository::table(), ['id' => self::VALIDATOR, 'operator_address' => 'validator-of-the-page', 'chain_id' => $chain, 'moniker' => 'Sample', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $this->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) self::VALIDATOR]);
        $this->insert(ClaimRepository::table(), [
            'user_id' => $claimer, 'entity_type' => 'validator', 'entity_id' => self::VALIDATOR, 'wallet_address' => 'former-wallet', 'chain_id' => $chain,
            'claim_role' => 'operator', 'status' => 'verified',
        ]);
    }

    private static function scores(): ScoreRepository
    {
        return \BCC\Trust\Core\Plugin::instance()->scoreRepository();
    }

    private function failTheMove(int $times): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::THE_MOVE;
        $GLOBALS['wpdb']->failQueriesLimit    = $times;
    }

    /** 62 by itself, 66 with the bonus of 4; Trusted starts at 65. */
    private function scoreRow(int $page, int $category): void
    {
        $this->insert($GLOBALS['wpdb']->prefix . 'bcc_trust_page_scores', [
            'page_id' => $page, 'category_id' => $category, 'page_owner_id' => self::FORMER, 'positive_score' => 20.0,
            'vote_count' => 4, 'unique_voters' => 4, 'total_score' => 66.0, 'onchain_bonus' => 4.0, 'reputation_tier' => 'trusted',
        ]);
    }

    /** @return list<array{int, float, float, string}> owner, bonus, score, tier */
    private static function rows(int $page): array
    {
        return array_map(
            static fn (object $r): array => [(int) $r->page_owner_id, (float) $r->onchain_bonus, (float) $r->total_score, (string) $r->reputation_tier],
            $GLOBALS['wpdb']->get_results('SELECT page_owner_id, onchain_bonus, total_score, reputation_tier FROM wp_bcc_trust_page_scores WHERE page_id = ' . $page . ' ORDER BY category_id')
        );
    }

    private static function endedClaims(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . ClaimRepository::table() . '` WHERE entity_type = "page" AND entity_id = ' . self::PAGE);
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->insert($table, $row), $GLOBALS['wpdb']->last_error);
    }

    private function removeRows(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $pages = implode(',', [self::OWN, self::PAGE, MemberSelfPageService::ID_BASE + self::FORMER]);
        foreach (['bcc_trust_page_scores', 'bcc_trust_page_scores_velocity'] as $table) {
            $wpdb->query("DELETE FROM `{$wpdb->prefix}{$table}` WHERE page_id IN ({$pages})");
        }
        $wpdb->query("DELETE FROM wp_posts WHERE ID IN ({$pages})");
        $wpdb->query('DELETE FROM wp_users WHERE ID IN (' . implode(',', [self::FORMER, self::NEXT, self::THIRD]) . ')');
        $wpdb->query("DELETE FROM `{$wpdb->prefix}peepso_page_members` WHERE pm_page_id IN ({$pages})");
        foreach ([SignalRepository::table(), WalletRepository::table(), ClaimRepository::table()] as $table) {
            $wpdb->delete($table, ['user_id' => self::FORMER]);
        }
        $wpdb->delete(ClaimRepository::table(), ['user_id' => self::NEXT]);
        $wpdb->delete(ValidatorRepository::table(), ['id' => self::VALIDATOR]);
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::PAGE]);
        \delete_option('bcc_onchain_pending_bonus');
        \delete_option(A::PENDING);
        \delete_option(A::DISCOVERY_CURSOR);
    }
}
