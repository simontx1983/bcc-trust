<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Application\ScoreContributorService;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\BonusRetryService;
use BCC\Trust\Onchain\Services\BonusService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Where a person's on-chain bonus lives, end to end on a real database
 * (user decisions 2026-11-17 / 2026-11-18):
 *
 *   - the BONUS PAGE is the owner's oldest owned entity page, else their
 *     member self-page (ScoreRepository::getPageIdForOwner). It used to be
 *     `LIMIT 1` with no ORDER, so the owner's lowest-scoring row won and a
 *     bonus write could flip the target;
 *   - the bonus counts ONCE: a self-page carries it only while its owner has
 *     no entity page, and a write to an entity page takes it off the
 *     self-page — in the live recompute AND in the retry queue;
 *   - owner-0: a released page's score rows leave the old owner, the page is
 *     cleared to an explicit 0 (its existing ownerless row accepts the
 *     write), and the owner's bonus is recomputed onto a page they own;
 *   - a released page draws no vouch edge.
 *
 * Real ScoreRepository, ScoreContributorService, BonusService,
 * BonusRetryService, AdvisoryLock, signal and claims reads. The owner has one
 * linked wallet worth 4.0; the claims table holds none of this owner's rows,
 * so the person bonus is exactly 4.0.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(BonusService::class)]
#[CoversClass(ScoreRepository::class)]
final class BonusPageRoutingIntegrationTest extends TestCase
{
    private const OWNER    = 986501;
    private const OTHER    = 986502;
    private const ATTESTOR = 986503;
    private const OLDER    = 986511; // entity pages: the lower id is the older page
    private const NEWER    = 986512;
    private const SIGNALS  = 4.0;
    private const OPTION   = 'bcc_onchain_pending_bonus';

    private int $self;
    private ScoreRepository $scores;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/claim-bonus-stubs.php';
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->self   = MemberSelfPageService::ID_BASE + self::OWNER;
        $this->scores = new ScoreRepository();

        // The real writer and resolver, where the harness's pass-through
        // apply_filters would otherwise resolve bcc-core's null services.
        $cache    = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved = (array) $cache->getValue();
        $resolved['bcc.resolve.score_contributor']   = new ScoreContributorService($this->scores);
        $resolved['bcc.resolve.page_owner_resolver'] = new PageOwnerResolver();
        $cache->setValue(null, $resolved);

        // The entity pages' owner, as the resolver holds it. bcc-core's
        // PeepSo::get_page_owner() asks this same resolver.
        $owners = new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache');
        $owners->setValue(null, [self::OLDER => self::OWNER, self::NEWER => self::OWNER]);

        $this->purge();
        $this->ownerSignals();
        delete_option(self::OPTION);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->delete(SignalRepository::table(), ['user_id' => self::OWNER]);
        $wpdb->delete(WalletRepository::table(), ['user_id' => self::OWNER]);
        $this->purge();
        delete_option(self::OPTION);
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([self::OLDER, self::NEWER, $this->self] as $pageId) {
            $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores', ['page_id' => $pageId]);
            $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores_velocity', ['page_id' => $pageId]);
        }
        $att = \BCC\Trust\Core\Database\TableRegistry::trustAttestations();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $att)) === $att) {
            $wpdb->delete($att, ['attestor_user_id' => self::ATTESTOR]);
        }
    }

    /** One verified wallet of the owner and its points. */
    private function ownerSignals(): void
    {
        global $wpdb;
        $signals = SignalRepository::table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $signals)) !== $signals) {
            SignalRepository::install_own_table();
        }
        $wpdb->delete($signals, ['user_id' => self::OWNER]);
        $wpdb->delete(WalletRepository::table(), ['user_id' => self::OWNER]);

        $chain = $wpdb->get_row('SELECT id, slug FROM `' . ChainRepository::table() . '` ORDER BY id LIMIT 1');
        self::assertNotNull($chain, 'precondition: the installer seeded chains');
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
            'user_id' => self::OWNER, 'post_id' => 0, 'wallet_address' => 'bonus-routing-wallet',
            'chain_id' => (int) $chain->id, 'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00',
        ]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($signals, [
            'user_id' => self::OWNER, 'wallet_address' => 'bonus-routing-wallet', 'chain' => $chain->slug,
            'score_contribution' => self::SIGNALS,
        ]), $wpdb->last_error);
    }

    private function row(int $pageId, int $owner, float $total, float $bonus = 0.0): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', [
            'page_id'       => $pageId,
            'category_id'   => 0,
            'page_owner_id' => $owner,
            'total_score'   => $total,
            'onchain_bonus' => $bonus,
        ]), $wpdb->last_error);
    }

    private function bonus(int $pageId): float
    {
        global $wpdb;
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT onchain_bonus FROM `{$wpdb->prefix}bcc_trust_page_scores` WHERE page_id = %d AND category_id = 0",
            $pageId
        ));
    }

    private function owner(int $pageId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT page_owner_id FROM `{$wpdb->prefix}bcc_trust_page_scores` WHERE page_id = %d AND category_id = 0",
            $pageId
        ));
    }

    /** The daily look asks what the bonus should be; asking must not write it. */
    public function testComputingTheBonusWritesNothingAndAFailedReadIsNotZero(): void
    {
        global $wpdb;
        $this->row($this->self, self::OWNER, 50.0, 9.0);
        self::assertSame(self::SIGNALS, BonusService::computeBonus(self::OLDER, self::OWNER));
        $this->row(self::OLDER, self::OWNER, 50.0, 9.0);
        self::assertSame(self::SIGNALS, BonusService::computeBonus(self::OLDER, self::OWNER));
        self::assertSame(0.0, BonusService::computeBonus($this->self, self::OWNER), 'it lives on the entity page');
        self::assertSame([9.0, 9.0], [$this->bonus(self::OLDER), $this->bonus($this->self)]);

        $wpdb->failQueriesMatching = '/SELECT s\.id, s\.wallet_address/';
        try {
            BonusService::computeBonus(self::OLDER, self::OWNER);
            self::fail('a failed read is not 0');
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
        } finally {
            $wpdb->clearFaultInjection();
        }
    }

    // ── the bonus page ──────────────────────────────────────────────────

    public function testTheBonusPageIsTheOldestOwnedEntityPageNotTheLowestScoringRow(): void
    {
        self::assertSame(0, $this->scores->getPageIdForOwner(self::OWNER), 'no row: no page');

        $this->row($this->self, self::OWNER, 30.0);
        self::assertSame($this->self, $this->scores->getPageIdForOwner(self::OWNER), 'no entity page: the self-page');

        $this->row(self::NEWER, self::OWNER, 10.0); // the lowest score, which LIMIT 1 used to return
        $this->row(self::OLDER, self::OWNER, 60.0);

        self::assertSame(self::OLDER, $this->scores->getPageIdForOwner(self::OWNER));
        self::assertSame([self::OLDER, self::NEWER, $this->self], $this->scores->getOwnedPageIds(self::OWNER, 10));
        self::assertSame([self::OLDER], $this->scores->getOwnedPageIds(self::OWNER, 1), 'bounded');
    }

    // ── option (a): the bonus counts once ───────────────────────────────

    public function testAnEntityPageWriteTakesTheBonusOffTheSelfPage(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 57.0, 7.0); // stale: written before they ran a page

        BonusService::recomputeAndApply(self::OLDER, self::OWNER);

        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001);
        self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'counted once');
    }

    public function testASelfPageCarriesTheBonusOnlyWhileItsOwnerHasNoEntityPage(): void
    {
        $this->row($this->self, self::OWNER, 50.0);

        BonusService::recomputeAndApply($this->self, self::OWNER);
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus($this->self), 0.0001, 'a member with no page keeps their bonus');

        $this->row(self::OLDER, self::OWNER, 50.0);
        BonusService::recomputeAndApply($this->self, self::OWNER);
        self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'once they run a page, it lives there');
    }

    public function testARetryNeverPutsTheBonusBackOnASelfPageAndSettlesIt(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 57.0, 7.0);

        BonusRetryService::queue($this->self, 0.0);
        BonusRetryService::processAll();
        self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'the retry applies the same rule');

        global $wpdb;
        $wpdb->update($wpdb->prefix . 'bcc_trust_page_scores', ['onchain_bonus' => 7.0, 'total_score' => 57.0], ['page_id' => $this->self]);
        $GLOBALS['__bcc_test_object_cache'] = []; // a raw write: drop the cached row, as a repository write would
        // A later day: the first clear spent the page's daily velocity budget.
        $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores_velocity', ['page_id' => $this->self]);
        BonusRetryService::queue(self::OLDER, 0.0);
        BonusRetryService::processAll();
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001);
        self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'an entity-page retry settles the self-page');
    }

    // ── the answer: written, queued, or neither ─────────────────────────

    public function testTheAnswerSaysWhetherAnythingWillComeOfIt(): void
    {
        global $wpdb;
        $this->row(self::OLDER, self::OWNER, 57.0, 7.0);
        self::assertSame(self::OLDER, $this->scores->getPageIdForOwnerOrThrow(self::OWNER));
        self::assertSame(0, $this->scores->getPageIdForOwnerOrThrow(self::OTHER), 'read, and there is none');

        // The claims can't be read: the page keeps what it has and waits.
        $wpdb->failQueriesMatching = '/combined_bonuses/';
        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertSame(1, $wpdb->injectedFailures);
        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::OLDER, self::OWNER), 'queued twice in one second is still queued');
        self::assertEqualsWithDelta(7.0, $this->bonus(self::OLDER), 0.0001);
        self::assertArrayHasKey(self::OLDER, get_option(self::OPTION, []));

        // The retry can't read them either: a failed attempt, not a smaller bonus.
        BonusRetryService::processAll();
        self::assertSame(1, get_option(self::OPTION, [])[self::OLDER]['attempts'] ?? null);
        self::assertEqualsWithDelta(7.0, $this->bonus(self::OLDER), 0.0001);

        // And the queue is busy: nothing will repeat it, and the answer says so.
        $other = new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
        self::assertSame('1', $other->query("SELECT GET_LOCK('bcc_bonus_retry', 0)")->fetch_row()[0]);
        self::assertSame(BonusService::FAILED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        $other->close();

        $wpdb->clearFaultInjection();
        self::assertSame(BonusService::WRITTEN, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001);
    }

    // ── owner-0: the whole release ──────────────────────────────────────

    public function testAReleasedPageLeavesItsOwnerAndTheirBonusMovesToAPageTheyStillOwn(): void
    {
        $this->row(self::OLDER, self::OWNER, 54.0, self::SIGNALS);
        $this->row($this->self, self::OWNER, 50.0);
        // After the release nobody owns the page (post_author 0, no PeepSo owner).
        $GLOBALS['__bcc_posts'][self::OLDER] = (object) ['ID' => self::OLDER, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => 0];
        $resolverCache = new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache');
        $resolverCache->setValue(null, [self::OLDER => []]);

        self::assertSame(0, $this->scores->releaseOwner(self::OLDER, self::OTHER, 0), 'guarded: rows of another owner never move');
        self::assertSame(1, $this->scores->releaseOwner(self::OLDER, self::OWNER, 0));
        self::assertSame(0, $this->owner(self::OLDER));
        self::assertSame($this->self, $this->scores->getPageIdForOwner(self::OWNER), 'they no longer own it');

        BonusService::clearForUnownedPage(self::OLDER);
        self::assertEqualsWithDelta(0.0, $this->bonus(self::OLDER), 0.0001, 'the ownerless row accepts the explicit 0');
        $pending = get_option(self::OPTION, []);
        self::assertArrayNotHasKey(self::OLDER, is_array($pending) ? $pending : [], 'written, not queued');

        BonusService::recomputeAndApply($this->scores->getPageIdForOwner(self::OWNER), self::OWNER);
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus($this->self), 0.0001, 'their bonus lives on their self-page again');
    }

    public function testAnOwnerlessPageStillNeverGetsANewRow(): void
    {
        $GLOBALS['__bcc_posts'][self::NEWER] = (object) ['ID' => self::NEWER, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_author' => 0];
        $resolverCache = new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache');
        $resolverCache->setValue(null, [self::NEWER => []]);

        self::assertFalse((new ScoreContributorService($this->scores))->applyBonus(self::NEWER, 'onchain', 0.0));
        self::assertFalse($this->scores->existsForPage(self::NEWER));
    }

    // ── owner-0: no vouch edge to nobody ────────────────────────────────

    public function testAVouchForAReleasedPageDrawsNoEdgeWhileAProfileVouchStill(): void
    {
        global $wpdb;
        $att = \BCC\Trust\Core\Database\TableRegistry::trustAttestations();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $att)) !== $att) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-trust-attestations.php';
            \bcc_trust_create_trust_attestations_table();
        }
        $this->row(self::OLDER, 0, 50.0);           // released
        $this->row(self::NEWER, self::OTHER, 50.0); // owned
        foreach ([['validator_card', self::OLDER], ['validator_card', self::NEWER], ['user_profile', self::OWNER]] as [$kind, $target]) {
            self::assertNotFalse($wpdb->insert($att, [
                'attestor_user_id' => self::ATTESTOR,
                'target_kind'      => $kind,
                'target_id'        => $target,
                'kind'             => 'vouch',
            ]), $wpdb->last_error);
        }

        $mine = array_values(array_filter(
            (new AttestationRepository())->getVouchEdges(),
            static fn (object $e): bool => (int) $e->endorser_user_id === self::ATTESTOR
        ));
        $targets = array_map(static fn (object $e): int => (int) $e->page_owner_id, $mine);
        sort($targets);

        self::assertSame([self::OWNER, self::OTHER], $targets, 'the profile and the owned page; nobody for the released one');
    }
}
