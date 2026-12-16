<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\REST\MultiChainOperatorsEndpoint;
use BCC\Trust\Onchain\Services\MultiChainOperators;
use BCC\Trust\Onchain\Services\ValidatorPageFacts;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The facts a validator page links out to, on REAL ROWS: its chain, the
 * chain's middle values, the neighbours by stake, the same operator's pages
 * on other chains, the `indexable` flag against the sitemap's own list, and
 * the homepage's "on several chains" read.
 *
 * Every exclusion has its own seeded row, and every "kept out" case has a
 * control that brings it back. A hidden row (the card's own projection rule)
 * is seeded on a chain whose clean runs no longer list the validator, and on
 * a chain whose index went stale.
 *
 * Fixture pages live in 9951xx-9952xx; chains and validators are created here
 * and removed by their own markers.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ValidatorPageFacts::class)]
#[CoversClass(PublicIndexRepository::class)]
#[CoversClass(MultiChainOperators::class)]
final class ValidatorSeoFactsIntegrationTest extends TestCase
{
    private const FIRST_PAGE = 995100;
    private const LAST_PAGE  = 995299;
    private const CUTOFF_RUN = '2026-12-15 14:00:00';
    private const PRIOR_RUN  = '2026-12-15 10:00:00';
    private const OLD_RUN    = '2026-12-14 00:00:00';

    /** @var array<string, int> label => validator id */
    private array $validators = [];

    /** @var array<string, int> label => page id */
    private array $pages = [];

    private int $nextPage = self::FIRST_PAGE;

    private int $nextAddress = 1;

    protected function setUp(): void
    {
        $this->ensureTables();
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->resetProjectionMemo();
        $this->purge();
        // A fresh cache generation for every test: the chain rows are cached.
        ValidatorPageFacts::bumpGeneration();

        if (!class_exists('WP_REST_Response', false)) {
            eval('class WP_REST_Response { public array $headers = []; public function __construct(public $data = null, public int $status = 200) {} public function get_data() { return $this->data; } public function get_status(): int { return $this->status; } public function header(string $k, string $v): void { $this->headers[$k] = $v; } }');
        }
        if (!class_exists('WP_REST_Request', false)) {
            eval('class WP_REST_Request {}');
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->resetProjectionMemo();
    }

    // ══════════════════════════════════════════════════════════════
    // chain, chain_context, neighbours
    // ══════════════════════════════════════════════════════════════

    /** @return array{0: int, 1: int} [chain id, subject validator id] */
    private function seedChainA(): array
    {
        $a = $this->chain('seo-a', 'Seo Alpha Chain', 'cosmos', true);

        // Shown, ranked: the neighbours' pool. Commission is the stored percent.
        $this->validator('a1', $a, 'Alpha', rank: 1, commission: '5.00');
        $this->validator('a2', $a, 'Bravo', rank: 2, commission: '6.00');
        $this->validator('a3', $a, 'Charlie', rank: 3, commission: '7.00', identity: 'ID-CHARLIE');
        $this->validator('a4', $a, 'Delta', rank: 4, commission: '8.00');
        $this->validator('a5', $a, 'Echo', rank: 5, commission: '9.00');
        $this->validator('a6', $a, 'Foxtrot', rank: 6, commission: '10.00');
        // Shown, but with no rank: counts towards the chain, never a neighbour.
        $this->validator('an', $a, 'Hotel', rank: null, commission: '11.00');
        // Hidden by the projection: the chain's clean runs no longer list it.
        $this->validator('a7', $a, 'Golf', rank: 7, commission: '90.00', lastIndexed: self::OLD_RUN);
        // Not active: not part of "the chain's active validators".
        $this->validator('ag', $a, 'Ghost', status: 'jailed', rank: 8, commission: '99.00');

        foreach (['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'an', 'a7', 'ag'] as $label) {
            $this->page($label, $this->validators[$label]);
        }

        // Two clean runs since Golf was last returned: its row now reads `unknown`.
        ValidatorIndexCleanRuns::record($a, self::PRIOR_RUN);
        ValidatorIndexCleanRuns::record($a, self::CUTOFF_RUN);

        return [$a, $this->validators['a3']];
    }

    public function testTheChainIsNamedAndTheMiddleValuesCoverOnlyShownActiveValidators(): void
    {
        [, $subject] = $this->seedChainA();

        $facts = ValidatorPageFacts::forValidator($subject);

        self::assertSame(['slug' => 'seo-a', 'name' => 'Seo Alpha Chain'], $facts['chain']);
        // Seven shown active validators: a1..a6 and the unranked one. The
        // hidden Golf (90 %) and the jailed Ghost (99 %) are in no figure.
        // 5, 6, 7, 8, 9, 10, 11 -> 8 % -> 0.08, on the card's own 0..1 scale.
        self::assertSame(
            ['active_count' => 7, 'median_commission' => 0.08, 'median_delegators' => null],
            $facts['chain_context']
        );
    }

    public function testTheMedianOfAnEvenCountIsTheMeanOfTheTwoMiddleValues(): void
    {
        $rows = [];
        foreach ([0.05, 0.10, 0.20, 0.30] as $i => $commission) {
            $rows[] = ['id' => $i + 1, 'name' => 'V' . $i, 'rank' => $i + 1, 'commission' => $commission];
        }

        $context = ValidatorPageFacts::chainContext($rows);

        self::assertNotNull($context);
        self::assertSame(4, $context['active_count']);
        self::assertSame(0.15, $context['median_commission'], '(0.10 + 0.20) / 2');
        self::assertNull($context['median_delegators'], 'held back until the delegator counts are refreshed');
    }

    public function testOneValidatorIsItsOwnMiddleAndNoneIsNullNotZero(): void
    {
        self::assertSame(
            ['active_count' => 1, 'median_commission' => 0.07, 'median_delegators' => null],
            ValidatorPageFacts::chainContext([['id' => 1, 'name' => 'Solo', 'rank' => 1, 'commission' => 0.07]])
        );
        self::assertNull(ValidatorPageFacts::chainContext([]), 'nothing to measure is null, never 0');
        // A chain whose validators report no commission: the count stands, the middle is null.
        self::assertSame(
            ['active_count' => 1, 'median_commission' => null, 'median_delegators' => null],
            ValidatorPageFacts::chainContext([['id' => 1, 'name' => 'NoFee', 'rank' => null, 'commission' => null]])
        );
    }

    public function testAChainThatStoppedAnsweringHasNoFiguresAndNoNeighbours(): void
    {
        $stale = $this->chain('seo-stale', 'Seo Stale Chain', 'cosmos', false);
        $this->validator('s1', $stale, 'Sierra', rank: 1, commission: '5.00');
        $this->validator('s2', $stale, 'Tango', rank: 2, commission: '6.00');
        $this->page('s1', $this->validators['s1']);
        $this->page('s2', $this->validators['s2']);

        $facts = ValidatorPageFacts::forValidator($this->validators['s1']);

        // The chain is still NAMED (a fact of the page); every figure is
        // missing, because every one of its validators reads `unknown`.
        self::assertSame(['slug' => 'seo-stale', 'name' => 'Seo Stale Chain'], $facts['chain']);
        self::assertNull($facts['chain_context']);
        self::assertSame([], $facts['neighbours']);
    }

    public function testNeighboursAreTheTwoAboveAndTheTwoBelowByStakeRank(): void
    {
        [, $subject] = $this->seedChainA();

        $facts = ValidatorPageFacts::forValidator($subject);

        self::assertSame(
            [
                ['name' => 'Alpha', 'rank' => 1, 'url' => '/v/' . $this->slug('a1')],
                ['name' => 'Bravo', 'rank' => 2, 'url' => '/v/' . $this->slug('a2')],
                ['name' => 'Delta', 'rank' => 4, 'url' => '/v/' . $this->slug('a4')],
                ['name' => 'Echo', 'rank' => 5, 'url' => '/v/' . $this->slug('a5')],
            ],
            $facts['neighbours']
        );
    }

    public function testANeighbourWithoutAPublicPageIsSkippedForTheNextOneAlong(): void
    {
        [, $subject] = $this->seedChainA();
        $this->setPageStatus('a4', 'draft');

        $ranks = array_column(ValidatorPageFacts::forValidator($subject)['neighbours'], 'rank');

        self::assertSame([1, 2, 5, 6], $ranks, 'Delta has no published page, so Echo and Foxtrot follow');

        // The control: published again, Delta is back.
        $this->setPageStatus('a4', 'publish');
        self::assertSame([1, 2, 4, 5], array_column(ValidatorPageFacts::forValidator($subject)['neighbours'], 'rank'));
    }

    public function testAPageThePublicCannotSeeIsNeverANeighbour(): void
    {
        [, $subject] = $this->seedChainA();
        // Not "publish": a signed-out visitor cannot open it.
        $this->setPageStatus('a2', 'private');

        $ranks = array_column(ValidatorPageFacts::forValidator($subject)['neighbours'], 'rank');

        self::assertNotContains(2, $ranks);
        self::assertSame([1, 4, 5], $ranks);
    }

    public function testAHiddenValidatorIsNeitherANeighbourNorHasNeighbours(): void
    {
        $this->seedChainA();

        // Foxtrot (6) is last among the shown; Golf (7) is hidden, so nothing sits below it.
        $foxtrot = ValidatorPageFacts::forValidator($this->validators['a6']);
        self::assertSame([4, 5], array_column($foxtrot['neighbours'], 'rank'));

        // Golf's own rank is as old as a status the card hides: no neighbours.
        self::assertSame([], ValidatorPageFacts::forValidator($this->validators['a7'])['neighbours']);
    }

    public function testAPageWithNoRankHasNoNeighboursAndPolkadotNeverDoes(): void
    {
        $this->seedChainA();
        self::assertSame([], ValidatorPageFacts::forValidator($this->validators['an'])['neighbours'], 'no rank, no neighbours');

        $dot = $this->chain('seo-dot', 'Seo Polkadot', 'polkadot', true);
        $this->validator('p1', $dot, 'Pol One', rank: 1, commission: '1.00');
        $this->validator('p2', $dot, 'Pol Two', rank: 2, commission: '2.00');
        $this->page('p1', $this->validators['p1']);
        $this->page('p2', $this->validators['p2']);

        $facts = ValidatorPageFacts::forValidator($this->validators['p1']);
        self::assertSame([], $facts['neighbours'], 'rank means little on Polkadot');
        self::assertNotNull($facts['chain_context'], 'its chain figures are still sent');
    }

    public function testAValidatorWhoseChainRowIsMissingNamesNoChain(): void
    {
        $this->validator('lost', 999_999, 'Lost Chain');
        $this->page('lost', $this->validators['lost']);

        $facts = ValidatorPageFacts::forValidator($this->validators['lost']);

        self::assertNull($facts['chain']);
        self::assertNull($facts['chain_context']);
        self::assertSame([], $facts['neighbours']);
    }

    public function testAFailedReadLeavesTheFactsOutAndCachesNothing(): void
    {
        [, $subject] = $this->seedChainA();

        $GLOBALS['wpdb']->failQueriesMatching = '/AND status = \'active\'/';
        $facts = ValidatorPageFacts::forValidator($subject);

        self::assertNull($facts['chain_context']);
        self::assertSame([], $facts['neighbours']);
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault must have fired');

        // The failure was not remembered: the next read answers.
        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertNotNull(ValidatorPageFacts::forValidator($subject)['chain_context']);
    }

    // ══════════════════════════════════════════════════════════════
    // also_listed
    // ══════════════════════════════════════════════════════════════

    public function testAlsoListedNeedsTheSameNameAndTheSameNonEmptyIdentityCode(): void
    {
        [$a, $subject] = $this->seedChainA();
        $b = $this->chain('seo-b', 'Seo Beta Chain', 'cosmos', true);
        $c = $this->chain('seo-c', 'Seo Charlie Chain', 'cosmos', true);
        $d = $this->chain('seo-d', 'Seo Delta Chain', 'cosmos', true);
        $e = $this->chain('seo-e', 'Seo Echo Chain', 'cosmos', false);   // stale: its rows are hidden
        $f = $this->chain('seo-f', 'Seo Foxtrot Chain', 'cosmos', true);

        // Listed: the same name and the same code.
        $this->validator('b1', $b, 'Charlie', rank: 9, identity: 'ID-CHARLIE');
        // Listed: the name differs only in case.
        // Listed, with no rank: it is inactive, so its stored rank is left over.
        $this->validator('f1', $f, 'charlie', status: 'inactive', rank: 142, identity: 'ID-CHARLIE');
        // Not listed: the name alone (anyone can copy one) ...
        $this->validator('c1', $c, 'Charlie', identity: 'SOMEONE-ELSE');
        $this->validator('d1', $d, 'Charlie', identity: null);
        // ... a stale chain's row (hidden) ...
        $this->validator('e1', $e, 'Charlie', identity: 'ID-CHARLIE');
        // ... a row with no page a signed-out visitor can open ...
        $this->validator('b2', $b, 'Charlie', identity: 'ID-CHARLIE');
        // ... and the subject's own chain.
        $this->validator('a8', $a, 'Charlie', identity: 'ID-CHARLIE');
        foreach (['b1', 'f1', 'c1', 'd1', 'e1', 'a8'] as $label) {
            $this->page($label, $this->validators[$label]);
        }
        $this->page('b2', $this->validators['b2'], status: 'draft');

        $listed = ValidatorPageFacts::forValidator($subject)['also_listed'];

        self::assertSame(
            [
                ['chain' => ['slug' => 'seo-b', 'name' => 'Seo Beta Chain'], 'name' => 'Charlie', 'rank' => 9, 'url' => '/v/' . $this->slug('b1')],
                ['chain' => ['slug' => 'seo-f', 'name' => 'Seo Foxtrot Chain'], 'name' => 'charlie', 'rank' => null, 'url' => '/v/' . $this->slug('f1')],
            ],
            $listed
        );
        self::assertStringNotContainsString('ID-CHARLIE', (string) json_encode($listed), 'the code itself is never sent');
    }

    public function testAnUnnamedOrCodelessValidatorHasNoSameNamePages(): void
    {
        $a = $this->chain('seo-a', 'Seo Alpha Chain', 'cosmos', true);
        $b = $this->chain('seo-b', 'Seo Beta Chain', 'cosmos', true);

        // A placeholder name (the moniker is the operator address) with a matching code.
        $this->validator('u1', $a, 'seoph-same', identity: 'ID-X', address: 'seoph-same');
        $this->validator('u2', $b, 'seoph-same', identity: 'ID-X', address: 'seoph-same');
        // A real name with no code.
        $this->validator('n1', $a, 'Nameless', identity: null);
        $this->validator('n2', $b, 'Nameless', identity: null);
        foreach (['u1', 'u2', 'n1', 'n2'] as $label) {
            $this->page($label, $this->validators[$label]);
        }

        self::assertSame([], ValidatorPageFacts::forValidator($this->validators['u1'])['also_listed']);
        self::assertSame([], ValidatorPageFacts::forValidator($this->validators['n1'])['also_listed']);
    }

    // ══════════════════════════════════════════════════════════════
    // indexable: the card and the sitemap, one rule
    // ══════════════════════════════════════════════════════════════

    /**
     * label => [expected indexable, why]
     *
     * @return array<string, array{0: bool, 1: string}>
     */
    private function seedIndexableCases(): array
    {
        $cur   = $this->chain('seo-i', 'Seo Index Chain', 'cosmos', true);
        $stale = $this->chain('seo-i-stale', 'Seo Index Stale', 'cosmos', false);

        // ── validators ──────────────────────────────────────────
        // No name and nothing has happened: kept out.
        $this->validatorPage('v_quiet_unnamed', $cur, 'seoph-1');
        // The same page, each way of coming back.
        $this->validatorPage('v_review', $cur, 'seoph-2', votes: 1);
        $this->validatorPage('v_vouch', $cur, 'seoph-3', endorsements: 1);
        $this->validatorPage('v_watcher', $cur, 'seoph-4', followers: 1);
        $this->validatorPage('v_claim', $cur, 'seoph-5', claimed: true);
        $this->validatorPage('v_named', $cur, 'A Real Name');
        // No chain record and nothing has happened: kept out; a name does not save it.
        $this->validatorPage('v_nochain_named', 999_998, 'Named But Chainless');
        $this->validatorPage('v_nochain_review', 999_997, 'Chainless With Review', votes: 1);
        // A page with no validator row at all and nothing on it: no chain record.
        $this->plainPage('v_novalidator', 'validator');
        // NEVER the status: a named validator on a stale chain, reading unknown, stays in.
        $this->validatorPage('v_stale_named', $stale, 'Named On Stale', status: 'unknown');
        // An unnamed, quiet page is out whatever its status says.
        $this->validatorPage('v_active_unnamed', $cur, 'seoph-6', status: 'active');
        // No read-model row at all, and no name: nothing has happened.
        $this->validatorPage('v_noreadmodel', $cur, 'seoph-7', readModel: false);

        // ── projects ────────────────────────────────────────────
        $this->plainPage('p_test', 'builder', content: 'test');
        $this->plainPage('p_long', 'builder', content: str_repeat('A real description of a project. ', 3));
        $this->plainPage('p_review', 'builder', content: 'test', votes: 1);
        $this->plainPage('p_tags', 'builder', content: '<p><strong></strong><em></em></p><div class="x"></div> ok');
        $this->plainPage('p_excerpt', 'builder', content: 'test', excerpt: 'A description held in the excerpt, forty characters or more.');
        $this->plainPage('p_untyped', '', content: 'test');
        // ── anything else is never judged ───────────────────────
        $this->plainPage('c_creator', 'nft', content: '');

        return [
            'v_quiet_unnamed'  => [false, 'unnamed and quiet'],
            'v_review'         => [true, 'a review brings it back'],
            'v_vouch'          => [true, 'a vouch brings it back'],
            'v_watcher'        => [true, 'a watcher brings it back'],
            'v_claim'          => [true, 'a claim brings it back'],
            'v_named'          => [true, 'a real name brings it back'],
            'v_nochain_named'  => [false, 'no chain record, quiet'],
            'v_nochain_review' => [true, 'no chain record but a review'],
            'v_novalidator'    => [false, 'no validator row, quiet'],
            'v_stale_named'    => [true, 'the status is never the rule'],
            'v_active_unnamed' => [false, 'an active status does not save an unnamed quiet page'],
            'v_noreadmodel'    => [false, 'no read-model row says nothing for the page'],
            'p_test'           => [false, 'a project with no review and a description of "test"'],
            'p_long'           => [true, 'a real description'],
            'p_review'         => [true, 'a review brings it back'],
            'p_tags'           => [false, 'markup is not a description'],
            'p_excerpt'        => [true, 'the excerpt is the description the card shows'],
            'p_untyped'        => [false, 'a page with no type is a project'],
            'c_creator'        => [true, 'only validators and projects are judged'],
        ];
    }

    public function testTheCardAndTheSitemapAgreeOnEveryCase(): void
    {
        $cases = $this->seedIndexableCases();
        $index = new PublicIndexRepository(new UserInfoRepository());

        $listed = [];
        $after  = self::FIRST_PAGE - 1;
        do {
            $batch = $index->pagesAfter($after, 3);   // small pages: the keyset walks past kept-out pages
            self::assertNotNull($batch, 'the page list answered');
            foreach ($batch as $row) {
                $listed[$row['id']] = true;
                $after = max($after, $row['id']);
            }
        } while (count($batch) === 3);

        foreach ($cases as $label => [$expected, $why]) {
            $pageId = $this->pages[$label];
            self::assertSame($expected, $index->pageIsIndexable($pageId), "{$label}: {$why} (the card's flag)");
            self::assertSame($expected, isset($listed[$pageId]), "{$label}: {$why} (the sitemap)");
        }
    }

    public function testAPageThatIsNotPublishedIsNeverListedWhateverTheRuleSays(): void
    {
        $this->seedIndexableCases();
        $this->setPageStatus('v_named', 'draft');
        $index = new PublicIndexRepository(new UserInfoRepository());

        $ids = array_column($index->pagesAfter(self::FIRST_PAGE - 1, PublicIndexRepository::PAGE_MAX) ?? [], 'id');

        self::assertNotContains($this->pages['v_named'], $ids);
    }

    public function testAFailedReadIsNullNeverFalse(): void
    {
        $this->seedIndexableCases();
        $index = new PublicIndexRepository(new UserInfoRepository());

        $GLOBALS['wpdb']->failQueriesMatching = '/LEFT JOIN\s+\S*page_read_model|LEFT JOIN\s+\S+\s+rm\s+ON/s';

        self::assertNull($index->pageIsIndexable($this->pages['v_quiet_unnamed']), 'a page that would be kept out is still null, not false');
        self::assertNull($index->pagesAfter(self::FIRST_PAGE - 1, 10), 'the sitemap read fails whole, as it did');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault must have fired');

        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertFalse($index->pageIsIndexable($this->pages['v_quiet_unnamed']));
    }

    // ══════════════════════════════════════════════════════════════
    // "On several chains"
    // ══════════════════════════════════════════════════════════════

    public function testTheOperatorsListGroupsByNameAndCodeMostChainsFirstThenAlphabetical(): void
    {
        $chains = [];
        foreach (['a', 'b', 'c', 'd'] as $slug) {
            $chains[$slug] = $this->chain('seo-op-' . $slug, 'Seo Op ' . strtoupper($slug), 'cosmos', true);
        }
        $stale = $this->chain('seo-op-stale', 'Seo Op Stale', 'cosmos', false);

        // Zed: three chains. Then Alpha Two, Beta, Gamma: two each, alphabetical.
        foreach (['a', 'b', 'c'] as $slug) {
            $this->operatorPage('zed_' . $slug, $chains[$slug], 'Zed', 'ID-ZED');
        }
        foreach (['Gamma', 'Beta', 'Alpha Two'] as $name) {
            foreach (['a', 'b'] as $slug) {
                $this->operatorPage($name . $slug, $chains[$slug], $name, 'ID-' . $name);
            }
        }
        // One chain only: not "several".
        $this->operatorPage('solo', $chains['a'], 'Solo', 'ID-SOLO');
        // The same name with a different code is two operators, each on one chain.
        $this->operatorPage('twin_a', $chains['a'], 'Twin', 'ID-TWIN-1');
        $this->operatorPage('twin_b', $chains['b'], 'Twin', 'ID-TWIN-2');
        // A second chain only a stale chain's hidden row supplies: not several.
        $this->operatorPage('ghost_a', $chains['a'], 'Ghost', 'ID-GHOST');
        $this->operatorPage('ghost_s', $stale, 'Ghost', 'ID-GHOST');
        // A second chain with no public page: not several.
        $this->operatorPage('half_a', $chains['a'], 'Half', 'ID-HALF');
        $this->operatorPage('half_b', $chains['b'], 'Half', 'ID-HALF', draft: true);
        // A placeholder name never groups.
        $this->operatorPage('ph_a', $chains['a'], 'seoph-x', 'ID-PH', address: 'seoph-x');
        $this->operatorPage('ph_b', $chains['b'], 'seoph-x', 'ID-PH', address: 'seoph-x');
        // Not active: not listed.
        $this->operatorPage('off_a', $chains['a'], 'Offline', 'ID-OFF');
        $this->operatorPage('off_b', $chains['b'], 'Offline', 'ID-OFF', status: 'jailed');

        $list = MultiChainOperators::list();

        self::assertNotNull($list);
        self::assertSame(['Zed', 'Alpha Two', 'Beta', 'Gamma'], array_column($list, 'name'));
        self::assertCount(3, $list[0]['pages']);
        self::assertSame(['Seo Op A', 'Seo Op B', 'Seo Op C'], array_map(static fn (array $p): string => $p['chain']['name'], $list[0]['pages']));
        self::assertSame(
            ['chain' => ['slug' => 'seo-op-a', 'name' => 'Seo Op A'], 'url' => '/v/' . $this->slug('zed_a')],
            $list[0]['pages'][0]
        );
        // A fact, not a ranking: nothing but a name and links.
        self::assertSame(['name', 'pages'], array_keys($list[0]));
    }

    public function testTheOperatorsListIsCappedAtSix(): void
    {
        $a = $this->chain('seo-op-a', 'Seo Op A', 'cosmos', true);
        $b = $this->chain('seo-op-b', 'Seo Op B', 'cosmos', true);
        foreach (range(1, 8) as $n) {
            $name = 'Operator ' . $n;
            $this->operatorPage('cap_a' . $n, $a, $name, 'ID-CAP-' . $n);
            $this->operatorPage('cap_b' . $n, $b, $name, 'ID-CAP-' . $n);
        }

        $list = MultiChainOperators::list();

        self::assertNotNull($list);
        self::assertSame(
            ['Operator 1', 'Operator 2', 'Operator 3', 'Operator 4', 'Operator 5', 'Operator 6'],
            array_column($list, 'name')
        );
    }

    public function testNobodyOnSeveralChainsIsAnEmptyListAndAFailedReadIsAnErrorNotAnEmptyList(): void
    {
        self::assertSame([], MultiChainOperators::list(), 'a successful read of nothing is an empty list');

        $endpoint = new MultiChainOperatorsEndpoint();
        $ok       = $endpoint->handle(new \WP_REST_Request());
        self::assertSame(200, $ok->get_status());
        self::assertSame('public, max-age=3600', $ok->headers['Cache-Control']);
        self::assertSame([], $ok->get_data()['data']['items']);

        MultiChainOperators::forget();
        $GLOBALS['wpdb']->failQueriesMatching = '/v\.identity IS NOT NULL/';
        self::assertNull(MultiChainOperators::list());
        $failed = $endpoint->handle(new \WP_REST_Request());
        self::assertSame(503, $failed->get_status(), 'the homepage leaves the section out on an error');
        self::assertSame('bcc_unavailable', $failed->get_data()['error']['code']);
        self::assertSame('no-store', $failed->headers['Cache-Control']);
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault must have fired');
    }

    // ══════════════════════════════════════════════════════════════
    // the identity lookup
    // ══════════════════════════════════════════════════════════════

    public function testTheSameNameLookupUsesTheIdentityIndex(): void
    {
        global $wpdb;

        $table   = ValidatorRepository::table();
        $indexes = array_column((array) $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A), 'Key_name');
        self::assertContains('identity', $indexes, 'the validators table has an index on identity');

        $plan = (array) $wpdb->get_results(
            "EXPLAIN SELECT v.id FROM {$table} v WHERE v.identity = 'X' AND v.moniker = 'Y' AND v.chain_id <> 1",
            ARRAY_A
        );
        self::assertSame('identity', $plan[0]['key'] ?? null, 'the same-name read matches on the identity index');
    }

    // ══════════════════════════════════════════════════════════════
    // fixtures
    // ══════════════════════════════════════════════════════════════

    private function chain(string $slug, string $name, string $type, bool $current): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(\BCC\Core\DB\DB::table('chains'), [
            'slug' => $slug, 'name' => $name, 'chain_type' => $type,
        ]), 'chain fixture: ' . $wpdb->last_error);
        $id = (int) $wpdb->insert_id;

        if ($current) {
            update_option('bcc_onchain_last_success_' . $id, time());
        } else {
            delete_option('bcc_onchain_last_success_' . $id);
        }

        return $id;
    }

    private function validator(
        string $label,
        int $chainId,
        string $moniker,
        string $status = 'active',
        ?int $rank = null,
        ?string $commission = null,
        ?string $identity = null,
        ?string $lastIndexed = self::CUTOFF_RUN,
        ?string $address = null
    ): int {
        global $wpdb;
        $row = [
            'operator_address'  => $address ?? ('seoaddr' . $this->nextAddress++),
            'chain_id'          => $chainId,
            'moniker'           => $moniker,
            'status'            => $status,
            'commission_rate'   => $commission,
            'voting_power_rank' => $rank,
            'identity'          => $identity,
            'last_indexed_at'   => $lastIndexed,
            'expires_at'        => '2030-01-01 00:00:00',
        ];
        self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), $row), 'validator fixture: ' . $wpdb->last_error);
        $this->validators[$label] = (int) $wpdb->insert_id;

        return $this->validators[$label];
    }

    private function page(string $label, ?int $validatorId, string $status = 'publish', string $type = 'validator'): int
    {
        global $wpdb;
        $id = $this->nextPage++;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_title' => 'seo ' . $label, 'post_name' => 'seo-' . $id,
            'post_type' => 'peepso-page', 'post_status' => $status, 'post_content' => '',
        ]), 'page fixture: ' . $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => $type,
        ]));
        if ($validatorId !== null) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id' => $id, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $validatorId,
            ]));
        }
        $this->pages[$label] = $id;

        return $id;
    }

    private function readModel(int $pageId, string $type, int $votes = 0, int $endorsements = 0, int $followers = 0): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(TableRegistry::pageReadModel(), [
            'page_id' => $pageId, 'trust_score' => 50.0, 'page_type' => $type === '' ? 'builder' : $type,
            'vote_count' => $votes, 'endorsement_count' => $endorsements, 'follower_count' => $followers,
        ]), 'read-model fixture: ' . $wpdb->last_error);
    }

    private function validatorPage(
        string $label,
        int $chainId,
        string $moniker,
        string $status = 'active',
        int $votes = 0,
        int $endorsements = 0,
        int $followers = 0,
        bool $claimed = false,
        bool $readModel = true
    ): void {
        // A placeholder moniker (seoph-*) is the operator address itself.
        $address = str_starts_with($moniker, 'seoph-') ? $moniker : null;
        $this->validator($label, $chainId, $moniker, $status, address: $address);
        $pageId = $this->page($label, $this->validators[$label]);
        if ($readModel) {
            $this->readModel($pageId, 'validator', $votes, $endorsements, $followers);
        }
        if ($claimed) {
            global $wpdb;
            self::assertNotFalse($wpdb->insert(ClaimRepository::table(), [
                'user_id' => 995_100 + $pageId, 'entity_type' => 'page', 'entity_id' => $pageId,
                'wallet_address' => 'cosmos1seo' . $pageId, 'chain_id' => $chainId,
                'claim_role' => 'operator', 'status' => 'verified', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]), 'claim fixture: ' . $wpdb->last_error);
        }
    }

    private function plainPage(string $label, string $type, string $content = '', ?string $excerpt = null, int $votes = 0): void
    {
        global $wpdb;
        $pageId = $this->page($label, null, type: $type);
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_content = %s, post_excerpt = %s WHERE ID = %d",
            $content,
            $excerpt ?? '',
            $pageId
        )), $wpdb->last_error);
        $this->readModel($pageId, $type, $votes);
    }

    private function operatorPage(string $label, int $chainId, string $name, string $identity, string $status = 'active', bool $draft = false, ?string $address = null): void
    {
        $this->validator($label, $chainId, $name, $status, identity: $identity, address: $address);
        $this->page($label, $this->validators[$label], status: $draft ? 'draft' : 'publish');
    }

    private function slug(string $label): string
    {
        return 'seo-' . $this->pages[$label];
    }

    private function setPageStatus(string $label, string $status): void
    {
        global $wpdb;
        // Nothing to clear: the page lookup behind the links is never cached.
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_status = %s WHERE ID = %d", $status, $this->pages[$label]));
    }

    private function resetProjectionMemo(): void
    {
        ValidatorStatusProjection::reset();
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
        $adds = [];
        foreach (['post_excerpt' => 'TEXT NULL', 'post_date' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'"] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)), $wpdb->last_error);
        }
    }

    private function purge(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id BETWEEN %d AND %d", self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN %d AND %d", self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::pageReadModel() . '` WHERE page_id BETWEEN %d AND %d', self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ClaimRepository::table() . '` WHERE entity_type = %s AND entity_id BETWEEN %d AND %d', 'page', self::FIRST_PAGE, self::LAST_PAGE));
        $wpdb->query('DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE 'seoaddr%' OR operator_address LIKE 'seoph-%'");
        $chains = \BCC\Core\DB\DB::table('chains');
        foreach ((array) $wpdb->get_col("SELECT id FROM `{$chains}` WHERE slug LIKE 'seo-%'") as $id) {
            delete_option('bcc_onchain_last_success_' . (int) $id);
        }
        $wpdb->query("DELETE FROM `{$chains}` WHERE slug LIKE 'seo-%'");
        delete_option(ValidatorIndexCleanRuns::OPTION);
        MultiChainOperators::forget();
        $this->validators = [];
        $this->pages      = [];
        $this->nextPage   = self::FIRST_PAGE;
        $this->nextAddress = 1;
    }
}
