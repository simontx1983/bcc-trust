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
 * (owner decisions 2026-11-17, 2026-11-18 and 2026-12-25):
 *
 *   - EVERY entity page a person owns carries their full bonus, the same on
 *     each, whichever page the recompute starts from;
 *   - a self-page carries it only while its owner has no entity page, and a
 *     write to an entity page takes it off the self-page — in the live
 *     recompute AND in the retry queue;
 *   - the owner's first page is their oldest entity page, else the self-page
 *     (ScoreRepository::getPageIdForOwner);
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
        if (!function_exists('get_current_user_id')) {
            eval('function get_current_user_id(): int { return 0; }'); // the audit row of a capped score
        }
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->self   = MemberSelfPageService::ID_BASE + self::OWNER;
        $this->scores = \BCC\Trust\Core\Plugin::instance()->scoreRepository(); // one for all, as in a request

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
        $owners->setValue(null, [self::OLDER => [self::OWNER], self::NEWER => [self::OWNER]]);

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
        foreach ([self::OWNER, self::OTHER, self::ATTESTOR] as $userId) {
            $wpdb->delete(\BCC\Trust\Onchain\Repositories\ClaimRepository::table(), ['user_id' => $userId]);
        }
        $wpdb->query('DELETE FROM `' . \BCC\Trust\Onchain\Repositories\ValidatorRepository::table() . '` WHERE id BETWEEN 986591 AND 986599');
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

    /** The limit on how far a page's score moves in a day starts anew. */
    private function nextDay(): void
    {
        global $wpdb;
        foreach ([self::OLDER, self::NEWER, $this->self] as $pageId) {
            $wpdb->delete($wpdb->prefix . 'bcc_trust_page_scores_velocity', ['page_id' => $pageId]);
        }
    }

    /** A minute goes by: writing the same values again is a write again. */
    private function later(): void
    {
        global $wpdb;
        $wpdb->query("UPDATE `{$wpdb->prefix}bcc_trust_page_scores` SET last_calculated_at = '2026-01-01 00:00:00' WHERE page_owner_id = " . self::OWNER);
    }

    private function otherConnection(): \mysqli
    {
        return new \mysqli(
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            getenv('BCC_TEST_DB_NAME') ?: 'bcc_test',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005)
        );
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

    // ── the first page ──────────────────────────────────────────────────

    public function testTheFirstPageIsTheOldestOwnedEntityPageNotTheLowestScoringRow(): void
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

    // ── every entity page ───────────────────────────────────────────────

    /** @return list<float> older, newer, self */
    private function bonuses(): array
    {
        return array_map(fn (int $p): float => round($this->bonus($p), 2), [self::OLDER, self::NEWER, $this->self]);
    }

    /** One verified operator claim of $userId, worth 5.0. */
    private function claim(int $userId, int $validatorId, string $status = 'verified'): void
    {
        global $wpdb;
        $validators = \BCC\Trust\Onchain\Repositories\ValidatorRepository::table();
        $chain      = (int) $wpdb->get_var('SELECT id FROM `' . ChainRepository::table() . '` ORDER BY id LIMIT 1');
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$validators} (id, chain_id, operator_address) VALUES (%d, %d, %s)",
            $validatorId,
            $chain,
            'bonus-routing-operator-' . $validatorId
        ));
        self::assertNotFalse($wpdb->insert(\BCC\Trust\Onchain\Repositories\ClaimRepository::table(), [
            'user_id' => $userId, 'entity_type' => 'validator', 'entity_id' => $validatorId, 'wallet_address' => '',
            'chain_id' => 0, 'claim_role' => 'operator', 'status' => $status,
        ]), $wpdb->last_error);
    }

    public function testEveryEntityPageCarriesTheSameFullBonusWhicheverPageIsRecomputed(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 52.0, 2.0);
        $this->row($this->self, self::OWNER, 53.0, 3.0);

        self::assertSame(BonusService::WRITTEN, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());

        // The claims count on each of them too.
        $this->claim(self::OWNER, 986591);
        self::assertSame(BonusService::WRITTEN, BonusService::recomputeAndApply(self::NEWER, self::OWNER));
        // At most 8 points up a day per page: 4 are used on the older, 2 on the newer.
        self::assertSame([8.0, 9.0, 0.0], $this->bonuses());
        $this->nextDay();
        BonusService::recomputeForMember(self::OWNER);
        self::assertSame([9.0, 9.0, 0.0], $this->bonuses());
    }

    /** A page that is right already is left alone, also when it is asked twice in one second. */
    public function testAnotherPageThatIsRightAlreadyIsNotWrittenAgain(): void
    {
        global $wpdb;
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 54.0, 4.0);
        $wpdb->update($wpdb->prefix . 'bcc_trust_page_scores', ['last_calculated_at' => '2026-01-01 00:00:00'], ['page_id' => self::NEWER]);
        BonusRetryService::queue(self::NEWER, 0.0);

        self::assertSame(BonusService::WRITTEN, BonusService::recomputeOtherPages(self::OWNER, self::OLDER));
        self::assertSame(BonusService::WRITTEN, BonusService::recomputeOtherPages(self::OWNER, self::OLDER));

        self::assertSame('2026-01-01 00:00:00', $wpdb->get_var($wpdb->prepare(
            "SELECT last_calculated_at FROM `{$wpdb->prefix}bcc_trust_page_scores` WHERE page_id = %d",
            self::NEWER
        )));
        self::assertSame([], get_option(self::OPTION, []), 'and no retry is left for it');
    }

    /** A wallet or a claim went away: the smaller bonus reaches the other pages too. */
    public function testALowerBonusReachesTheOwnersOtherPages(): void
    {
        $this->row(self::OLDER, self::OWNER, 59.0, 9.0);
        $this->row(self::NEWER, self::OWNER, 59.0, 9.0);

        BonusService::recomputeAndApply(self::OLDER, self::OWNER);

        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());
    }

    /** The points come from the member, not from who the page's owner cache names. */
    public function testAPageJustTakenOverGetsTheSameBonus(): void
    {
        $owners = new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache');
        $owners->setValue(null, [self::OLDER => [self::OWNER], self::NEWER => []]);
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 50.0);

        BonusService::recomputeAndApply(self::NEWER, self::OWNER);

        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());
    }

    public function testAPageThatGetsItsRowLaterIsBroughtUpToDateNextTime(): void
    {
        $this->row(self::NEWER, self::OWNER, 50.0);
        BonusService::recomputeForMember(self::OWNER);
        self::assertSame([0.0, 4.0, 0.0], $this->bonuses());
        self::assertFalse($this->scores->existsForPage(self::OLDER), 'no row is made for a page without one');

        $this->row(self::OLDER, self::OWNER, 50.0); // a first review, say
        BonusService::recomputeForMember(self::OWNER);
        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());
    }

    public function testSomebodyElsesPageIsNotTouched(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OTHER, 57.0, 7.0);

        BonusService::recomputeAndApply(self::OLDER, self::OWNER);

        self::assertSame([4.0, 7.0, 0.0], $this->bonuses());
    }

    /** One page that can't be written now is queued by itself; the others go on. */
    public function testABusyPageIsQueuedAndTheOthersAreWritten(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 50.0);
        $other = $this->otherConnection();
        self::assertSame('1', $other->query("SELECT GET_LOCK('bcc_onchain_bonus_" . self::NEWER . "', 0)")->fetch_row()[0]);

        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertSame([4.0, 0.0, 0.0], $this->bonuses());
        self::assertSame([self::NEWER], array_keys(get_option(self::OPTION, [])));

        $other->query("SELECT RELEASE_LOCK('bcc_onchain_bonus_" . self::NEWER . "')");
        $other->close();
        BonusRetryService::processAll();
        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());
        self::assertSame([], get_option(self::OPTION, []));
    }

    /** A stored score that does not add up can't be loaded: that page waits, the others go on. */
    public function testAPageWhoseScoreDoesNotAddUpIsQueuedAndTheOthersAreWritten(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0, 2.0); // 50 + 2 is not 50
        $this->row(self::NEWER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 54.0, self::SIGNALS);

        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::NEWER, self::OWNER));

        self::assertSame([2.0, 4.0, 0.0], $this->bonuses());
        self::assertSame([self::OLDER], array_keys(get_option(self::OPTION, [])));
    }

    public function testASelfPageWhoseScoreDoesNotAddUpIsQueued(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 50.0, 2.0);

        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));

        self::assertSame([4.0, 0.0, 2.0], $this->bonuses());
        self::assertSame([$this->self], array_keys(get_option(self::OPTION, [])));
    }

    /** A list that can't be read is not "no other pages". */
    public function testAnUnreadableListOfPagesIsTriedAgain(): void
    {
        global $wpdb;
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 50.0);

        $wpdb->failQueriesMatching = '/SELECT DISTINCT page_id/';
        self::assertSame(BonusService::QUEUED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertSame([4.0, 0.0, 0.0], $this->bonuses());
        self::assertSame([self::OLDER], array_keys(get_option(self::OPTION, [])));
        $wpdb->clearFaultInjection();

        $this->later();
        BonusRetryService::processAll();
        self::assertSame([4.0, 4.0, 0.0], $this->bonuses(), 'the retry of one page brings the others along');
        self::assertSame([], get_option(self::OPTION, []));
    }

    public function testARecomputeIsBounded(): void
    {
        global $wpdb;
        $base = 986600;
        $max  = BonusService::OWNER_PAGES_MAX;
        for ($i = 1; $i <= $max + 2; $i++) {
            $this->row($base + $i, self::OWNER, 50.0);
        }
        $this->row($this->self, self::OWNER, 53.0, 3.0);

        try {
            BonusService::recomputeAndApply($base + 1, self::OWNER);

            self::assertSame(
                range($base + 1, $base + $max),
                array_map('intval', $wpdb->get_col("SELECT page_id FROM `{$wpdb->prefix}bcc_trust_page_scores` WHERE page_id BETWEEN {$base} AND " . ($base + 99) . ' AND onchain_bonus = 4 ORDER BY page_id'))
            );
            self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'the self-page is settled however many there are');
        } finally {
            foreach (['bcc_trust_page_scores', 'bcc_trust_page_scores_velocity'] as $table) {
                $wpdb->query("DELETE FROM `{$wpdb->prefix}{$table}` WHERE page_id BETWEEN {$base} AND " . ($base + 99));
            }
        }
    }

    public function testMembersWithAVerifiedClaimAreListedInOrder(): void
    {
        $this->claim(self::OTHER, 986591);
        $this->claim(self::OWNER, 986592);
        $this->claim(self::OWNER, 986593);
        $this->claim(self::ATTESTOR, 986594, 'revoked');
        $read = static fn (int $after, int $limit): array => \BCC\Trust\Onchain\Repositories\ClaimRepository::getVerifiedClaimantIdsAfter($after, $limit);

        self::assertSame([self::OWNER, self::OTHER], $read(self::OWNER - 1, 2));
        self::assertSame([self::OWNER], $read(self::OWNER - 1, 1));
        self::assertNotContains(self::OWNER, $read(self::OWNER, 20));
        self::assertNotContains(self::ATTESTOR, $read(self::OWNER, 20));

        global $wpdb;
        $wpdb->failQueriesMatching = '/SELECT DISTINCT user_id/';
        try {
            $read(0, 20);
            self::fail('a failed read is not "nobody"');
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
        } finally {
            $wpdb->clearFaultInjection();
        }
    }

    // ── option (a): the self-page ───────────────────────────────────────

    public function testAnEntityPageWriteTakesTheBonusOffTheSelfPage(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 57.0, 7.0); // stale: written before they ran a page

        BonusService::recomputeAndApply(self::OLDER, self::OWNER);

        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001);
        self::assertEqualsWithDelta(0.0, $this->bonus($this->self), 0.0001, 'not on the self-page as well');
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
        $this->later();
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
        $other = $this->otherConnection();
        self::assertSame('1', $other->query("SELECT GET_LOCK('bcc_bonus_retry', 0)")->fetch_row()[0]);
        self::assertSame(BonusService::FAILED, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        $other->query("SELECT RELEASE_LOCK('bcc_bonus_retry')");
        $other->close();

        $wpdb->clearFaultInjection();
        self::assertSame(BonusService::WRITTEN, BonusService::recomputeAndApply(self::OLDER, self::OWNER));
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001);
    }

    // ── the best wallet per network ─────────────────────────────────────

    /**
     * The live recompute and the retry read the same rows and must agree,
     * also after the best wallet is gone.
     */
    public function testBothPathsCountTheBestWalletPerNetworkAndFallToTheNextBest(): void
    {
        $best   = ['solana', 2.5];
        $others = [['solana', 1.5], ['solana', 1.5], ['ethereum', 0.75]];

        foreach ([[[$best, ...$others], 3.25], [$others, 2.25]] as [$wallets, $expected]) {
            $this->wallets($wallets);
            foreach (['live', 'retry'] as $path) {
                $this->purge();
                $GLOBALS['__bcc_test_object_cache'] = [];
                $this->row(self::OLDER, self::OWNER, 50.0);

                if ($path === 'live') {
                    BonusService::recomputeAndApply(self::OLDER, self::OWNER);
                } else {
                    BonusRetryService::queue(self::OLDER, 0.0);
                    BonusRetryService::processAll();
                }

                self::assertEqualsWithDelta($expected, $this->bonus(self::OLDER), 0.0001, $path);
            }
        }
    }

    /**
     * The owner has these wallets and no others.
     *
     * @param list<array{string, float}> $wallets network and points of each
     */
    private function wallets(array $wallets): void
    {
        global $wpdb;
        $wpdb->delete(SignalRepository::table(), ['user_id' => self::OWNER]);
        $wpdb->delete(WalletRepository::table(), ['user_id' => self::OWNER]);

        foreach ($wallets as $i => [$network, $points]) {
            $chainId = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM `' . ChainRepository::table() . '` WHERE slug = %s', $network));
            self::assertGreaterThan(0, $chainId, 'precondition: the installer seeded ' . $network);
            self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
                'user_id' => self::OWNER, 'post_id' => 0, 'wallet_address' => "bonus-routing-{$i}",
                'chain_id' => $chainId, 'wallet_type' => 'user', 'verified_at' => '2026-11-01 00:00:00',
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert(SignalRepository::table(), [
                'user_id' => self::OWNER, 'wallet_address' => "bonus-routing-{$i}", 'chain' => $network,
                'score_contribution' => $points,
            ]), $wpdb->last_error);
        }
    }

    /** ⭐ Removing the best wallet of a network through the real way: the next best one counts from then on. */
    public function testRemovingTheBestWalletLeavesTheNextBest(): void
    {
        global $wpdb;
        $chain = $wpdb->get_row('SELECT id, slug FROM `' . ChainRepository::table() . '` ORDER BY id LIMIT 1');
        self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
            'user_id' => self::OWNER, 'post_id' => 0, 'wallet_address' => 'bonus-routing-second',
            'chain_id' => (int) $chain->id, 'verified_at' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00',
        ]), $wpdb->last_error);
        $first = $wpdb->get_row('SELECT * FROM `' . SignalRepository::table() . '` WHERE user_id = ' . self::OWNER, ARRAY_A);
        self::assertIsArray($first);
        self::assertNotFalse($wpdb->insert(SignalRepository::table(), array_diff_key(
            ['wallet_address' => 'bonus-routing-second', 'score_contribution' => 2.5] + $first,
            ['id' => 1]
        )), $wpdb->last_error);
        $GLOBALS['__bcc_test_object_cache'] = [];
        $this->row(self::OLDER, self::OWNER, 50.0);

        BonusService::recomputeAndApply(self::OLDER, self::OWNER);
        self::assertEqualsWithDelta(self::SIGNALS, $this->bonus(self::OLDER), 0.0001, 'two wallets, one network: the best one');

        $wpdb->delete(WalletRepository::table(), ['user_id' => self::OWNER, 'wallet_address' => 'bonus-routing-wallet']);
        BonusService::handleWalletDisconnect(self::OWNER, (string) $chain->slug, 'bonus-routing-wallet');

        self::assertEqualsWithDelta(2.5, $this->bonus(self::OLDER), 0.0001);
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

    /** The list of an owner's pages was read, then one of them was released. */
    public function testAPageReleasedDuringTheWalkDoesNotGetTheBonusBack(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 50.0);
        $real = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = $this->databaseThatRunsBeforeTheLockOf(
            self::NEWER,
            fn () => $this->scores->releaseOwner(self::NEWER, self::OWNER, 0)
        );
        try {
            BonusService::recomputeAndApply(self::OLDER, self::OWNER);
        } finally {
            $GLOBALS['wpdb'] = $real;
        }

        self::assertSame(0, $this->owner(self::NEWER), 'control: it was released');
        self::assertSame([4.0, 0.0, 0.0], $this->bonuses());
        self::assertSame([], get_option(self::OPTION, []));
    }

    /** The real test database, with one step of somebody else's put in before a page's bonus lock is taken. */
    private function databaseThatRunsBeforeTheLockOf(int $pageId, \Closure $step): object
    {
        return new class ($GLOBALS['wpdb'], "bcc_onchain_bonus_{$pageId}'", $step) {
            public function __construct(private object $db, private string $lock, private ?\Closure $step) {}

            public function get_var(?string $sql = null, int $x = 0, int $y = 0): mixed
            {
                if ($this->step !== null && str_contains((string) $sql, 'GET_LOCK') && str_contains((string) $sql, $this->lock)) {
                    $step       = $this->step;
                    $this->step = null;
                    $step();
                }

                return $this->db->get_var($sql, $x, $y);
            }

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                return $this->db->$name(...$args);
            }

            public function __get(string $name): mixed
            {
                return $this->db->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->db->$name = $value;
            }

            public function __isset(string $name): bool
            {
                return isset($this->db->$name);
            }
        };
    }

    /** The claim on one of several pages ends: that page loses the bonus, the others keep it. */
    public function testAReleasedPageLosesTheBonusAndTheOwnersOtherPageKeepsIt(): void
    {
        $this->row(self::OLDER, self::OWNER, 50.0);
        $this->row(self::NEWER, self::OWNER, 50.0);
        $this->row($this->self, self::OWNER, 50.0);
        BonusService::recomputeForMember(self::OWNER);
        self::assertSame([4.0, 4.0, 0.0], $this->bonuses());

        // The steps ClaimService::afterRevokeCommitted() takes, in its order.
        self::assertSame(1, $this->scores->releaseOwner(self::OLDER, self::OWNER, 0));
        BonusService::clearForUnownedPage(self::OLDER);
        BonusService::recomputeAndApply($this->scores->getPageIdForOwner(self::OWNER), self::OWNER);

        self::assertSame([0.0, 4.0, 0.0], $this->bonuses());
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
