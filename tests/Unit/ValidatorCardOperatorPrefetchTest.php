<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A validator card's operator decision on a LIST, from the bundle.
 *
 * The card builder decides `page_stream.can_post`, the announcement block and
 * the delegator-group controls through
 * `ValidatorPageOperatorAuthority::decideFromPrefetch()` when its
 * PageCardPrefetcher bundle resolved the page, so a signed-in grid pays no
 * claim or validator query per card. Everything else must keep deciding live.
 *
 * ── ⚠⚠ THE THINGS THAT MUST NOT HAPPEN ───────────────────────────────────
 *  1. A MISSING BUNDLE ENTRY READS AS "UNCLAIMED". CardReviewsService builds
 *     its card with an EMPTY bundle (`[]`); a builder that read the absent
 *     entry as unclaimed would deny the page's own operator on their own
 *     card. It must fall back to the live decision.
 *  2. THE BUNDLE IS IGNORED. Then the change saves nothing.
 *  3. A RESOLVED CLAIM STANDS IN FOR THE VALIDATOR ROW. The resolver does not
 *     join the chain record; the validator rows do. A page with no validator
 *     row in the bundle is out of scope, however its claim resolved.
 *  4. A PAGE THE BATCH DID NOT RESOLVE GETS NO ENTRY, or an entry the batch
 *     never answered. The prefetcher fills UNCLAIMED for every page it
 *     resolved, and resolves every page it is given, past the resolver's
 *     100-id limit too.
 *
 * The collaborators are the operator-authority doubles at their real names,
 * so every case runs in its own process. The SQL behind both inputs is pinned
 * against a real database in
 * {@see \BCC\Trust\Tests\Integration\ValidatorCardOperatorPrefetchIntegrationTest}.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CardViewService::class)]
#[CoversClass(PageCardPrefetcher::class)]
final class ValidatorCardOperatorPrefetchTest extends TestCase
{
    private const PAGE  = 4471;
    private const OWNER = 7;
    private const OTHER = 9;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/operator-authority-stubs.php';

        $page              = new \WP_Post();
        $page->ID          = self::PAGE;
        $page->post_type   = 'peepso-page';
        $page->post_status = 'publish';

        $GLOBALS['__bcc_a0_resolve_calls']     = 0;
        $GLOBALS['__bcc_a0_validator_lookups'] = 0;
        $GLOBALS['__bcc_a0_posts']             = [self::PAGE => $page];
        $GLOBALS['__bcc_a0_validator_rows']    = [self::PAGE => (object) ['validator_id' => '12', 'chain_slug' => 'cosmoshub']];
        // What the LIVE path reads: the page's real operator is OWNER.
        $GLOBALS['__bcc_a0_resolution']        = ['state' => 'RESOLVED', 'user_id' => self::OWNER];
        $GLOBALS['__bcc_a0_batch']             = [];
        $GLOBALS['__bcc_a0_batch_methods']     = [];
        $GLOBALS['__bcc_a0_batch_calls']       = [];
    }

    /**
     * @param array<string, mixed>|null $prefetched
     * @return array{decision: string, reason: string|null, operator_user_id: int|null}
     */
    private static function decision(int $viewerId, ?array $prefetched): array
    {
        $m = new \ReflectionMethod(CardViewService::class, 'operatorDecision');

        /** @var array{decision: string, reason: string|null, operator_user_id: int|null} */
        return $m->invoke(null, self::PAGE, $viewerId, $prefetched);
    }

    /**
     * The two keys the decision reads, as PageCardPrefetcher::primeFor()
     * emits them.
     *
     * @param array<int, array{state: string, user_id: int|null}> $operators
     * @param array<int, list<object>> $validatorRows
     * @return array<string, mixed>
     */
    private static function bundle(array $operators, array $validatorRows): array
    {
        return ['page_operators' => $operators, 'validator_rows' => $validatorRows];
    }

    /** @return array<int, list<object>> */
    private static function rowsForPage(): array
    {
        return [self::PAGE => [(object) ['validator_id' => '12', 'chain_slug' => 'cosmoshub']]];
    }

    // ── The bundle path ───────────────────────────────────────────────────

    public function testAListCardDecidesFromItsBundleAndReadsNothing(): void
    {
        $bundle = self::bundle([self::PAGE => ['state' => 'RESOLVED', 'user_id' => self::OWNER]], self::rowsForPage());

        self::assertSame('operator', self::decision(self::OWNER, $bundle)['decision'], 'the operator keeps can_post');
        self::assertSame('not_claimer', self::decision(self::OTHER, $bundle)['reason']);
        self::assertSame('auth_required', self::decision(0, $bundle)['reason']);

        self::assertSame(0, $GLOBALS['__bcc_a0_resolve_calls'], 'no per-card claim read');
        self::assertSame(0, $GLOBALS['__bcc_a0_validator_lookups'], 'no per-card validator read');
    }

    /** MUST-NOT-HAPPEN #2: the bundle's answer is the one used. */
    public function testTheBundleNotALiveReadDecidesTheListCard(): void
    {
        $GLOBALS['__bcc_a0_resolution'] = ['state' => 'RESOLVED', 'user_id' => self::OTHER];
        $bundle = self::bundle([self::PAGE => ['state' => 'RESOLVED', 'user_id' => self::OWNER]], self::rowsForPage());

        self::assertSame('operator', self::decision(self::OWNER, $bundle)['decision']);
        self::assertSame('denied', self::decision(self::OTHER, $bundle)['decision']);
    }

    /** MUST-NOT-HAPPEN #3: no validator row for the page, no operator. */
    public function testABundleWithNoValidatorRowForThePageIsOutOfScope(): void
    {
        $bundle = self::bundle([self::PAGE => ['state' => 'RESOLVED', 'user_id' => self::OWNER]], []);

        $d = self::decision(self::OWNER, $bundle);

        self::assertSame('denied', $d['decision']);
        self::assertSame('not_a_validator_page', $d['reason']);
        self::assertSame(0, $GLOBALS['__bcc_a0_resolve_calls']);
        self::assertSame(0, $GLOBALS['__bcc_a0_validator_lookups']);
    }

    public function testAContestedPageInTheBundleDenies(): void
    {
        $bundle = self::bundle([self::PAGE => ['state' => 'AMBIGUOUS', 'user_id' => null]], self::rowsForPage());

        self::assertSame('claim_ambiguous', self::decision(self::OWNER, $bundle)['reason']);
    }

    // ── The live fallbacks — MUST-NOT-HAPPEN #1 ───────────────────────────

    /** CardReviewsService::getPageCardForList(..., []) — the empty bundle. */
    public function testAnEmptyBundleFallsBackToTheLiveDecision(): void
    {
        $d = self::decision(self::OWNER, []);

        self::assertSame('operator', $d['decision'], "the operator keeps can_post on the reviews card");
        self::assertSame(1, $GLOBALS['__bcc_a0_resolve_calls'], 'decided live');
        self::assertSame(1, $GLOBALS['__bcc_a0_validator_lookups']);
    }

    /** The single card: no bundle at all. */
    public function testNoBundleFallsBackToTheLiveDecision(): void
    {
        self::assertSame('operator', self::decision(self::OWNER, null)['decision']);
        self::assertSame(1, $GLOBALS['__bcc_a0_resolve_calls']);
    }

    public function testAPageTheBundleDidNotResolveFallsBackToTheLiveDecision(): void
    {
        $bundle = self::bundle([self::PAGE + 1 => ['state' => 'RESOLVED', 'user_id' => self::OTHER]], self::rowsForPage());

        self::assertSame('operator', self::decision(self::OWNER, $bundle)['decision']);
        self::assertSame(1, $GLOBALS['__bcc_a0_resolve_calls']);
    }

    public function testABundleWithoutValidatorRowsFallsBackToTheLiveDecision(): void
    {
        $d = self::decision(self::OWNER, ['page_operators' => [self::PAGE => ['state' => 'RESOLVED', 'user_id' => self::OWNER]]]);

        self::assertSame('operator', $d['decision']);
        self::assertSame(1, $GLOBALS['__bcc_a0_resolve_calls'], 'half a bundle is no bundle');
    }

    // ── The prefetcher's half — MUST-NOT-HAPPEN #4 ────────────────────────

    /**
     * @param list<int> $pageIds
     * @return array{
     *     page_operators: array<int, array{state: string, user_id: int|null}>,
     *     operators: array<int, array{state: string, user_id: int|null}>,
     *     methods: array<int, list<string>>
     * }
     */
    private static function resolve(array $pageIds): array
    {
        $m = new \ReflectionMethod(PageCardPrefetcher::class, 'resolveValidatorOperators');

        /** @var array{page_operators: array<int, array{state: string, user_id: int|null}>, operators: array<int, array{state: string, user_id: int|null}>, methods: array<int, list<string>>} */
        return $m->invoke(null, $pageIds);
    }

    public function testEveryValidatorPageGetsAnEntryWithUnclaimedFilledIn(): void
    {
        $GLOBALS['__bcc_a0_batch'] = [
            101 => ['state' => 'RESOLVED', 'user_id' => self::OWNER],
            103 => ['state' => 'AMBIGUOUS', 'user_id' => null],
        ];
        $GLOBALS['__bcc_a0_batch_methods'] = [101 => ['signature']];

        $r = self::resolve([101, 102, 103]);

        self::assertSame([
            101 => ['state' => 'RESOLVED', 'user_id' => self::OWNER],
            102 => ['state' => 'UNCLAIMED', 'user_id' => null],
            103 => ['state' => 'AMBIGUOUS', 'user_id' => null],
        ], $r['page_operators']);
        // The branding read and the owner badge get the resolver's own answer.
        self::assertSame($GLOBALS['__bcc_a0_batch'], $r['operators']);
        self::assertSame([101 => ['signature']], $r['methods']);
        self::assertSame([[101, 102, 103]], $GLOBALS['__bcc_a0_batch_calls'], 'one batch read');
    }

    /**
     * The resolver answers only the first 100 ids it is given. Without the
     * chunks, page 250 would be filled UNCLAIMED although it has an operator,
     * and its operator would lose can_post on their own card.
     */
    public function testPagesPastTheResolversLimitAreResolvedToo(): void
    {
        $ids = range(1, 250);
        $GLOBALS['__bcc_a0_batch'] = [
            1   => ['state' => 'RESOLVED', 'user_id' => self::OTHER],
            150 => ['state' => 'AMBIGUOUS', 'user_id' => null],
            250 => ['state' => 'RESOLVED', 'user_id' => self::OWNER],
        ];

        $r = self::resolve($ids);

        self::assertSame([100, 100, 50], array_map('count', $GLOBALS['__bcc_a0_batch_calls']));
        self::assertCount(250, $r['page_operators']);
        self::assertSame(['state' => 'RESOLVED', 'user_id' => self::OWNER], $r['page_operators'][250]);
        self::assertSame(['state' => 'AMBIGUOUS', 'user_id' => null], $r['page_operators'][150]);
        self::assertSame(['state' => 'UNCLAIMED', 'user_id' => null], $r['page_operators'][249]);
    }

    public function testNoValidatorPagesReadNothing(): void
    {
        self::assertSame(['page_operators' => [], 'operators' => [], 'methods' => []], self::resolve([]));
        self::assertSame([], $GLOBALS['__bcc_a0_batch_calls']);
    }

    /**
     * primeFor() is too wide to run here (it primes WordPress caches and a
     * dozen repositories), so its WIRING is pinned from its code, comments
     * stripped: `page_operators` comes from resolveValidatorOperators(), is
     * assigned once, and is assigned BEFORE the validator-messaging switch is
     * read. Put back behind that switch, a signed-in grid with messaging off
     * would silently fall back to two to four live queries per card again,
     * and every behavioural test above would still pass.
     */
    public function testPrimeForFillsPageOperatorsWhateverMessagingDoes(): void
    {
        $src  = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Support/PageCardPrefetcher.php');
        $code = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($t) ? $t[1] : $t;
        }

        $from = strpos($code, 'public static function primeFor(');
        $to   = strpos($code, 'private static function resolveValidatorOperators(');
        self::assertIsInt($from);
        self::assertIsInt($to);
        $primeFor = substr($code, $from, $to - $from);

        self::assertSame(1, preg_match_all('/\$pageOperators\s*=(?!=)/', $primeFor), 'page_operators is assigned exactly once');
        $assigned  = strpos($primeFor, "\$operatorsResolved['page_operators']");
        $messaging = strpos($primeFor, 'MessagesService::validatorMessagingEnabled()');
        self::assertIsInt($assigned, 'page_operators comes from resolveValidatorOperators()');
        self::assertIsInt($messaging, 'control: the messaging switch is still read in primeFor()');
        self::assertLessThan($messaging, $assigned, 'and is filled before, so never behind, the messaging switch');
        self::assertMatchesRegularExpression("/'page_operators'\\s*=>\\s*\\\$pageOperators\\b/", $primeFor, 'and is what the bundle carries');

        // The viewer's message-eligibility batch used to be gated by
        // page_operators being EMPTY while messaging was off. Now that the map
        // is always filled, that batch must check the switch itself, or a
        // signed-in grid pays for a surface that is switched off.
        self::assertSame(
            1,
            preg_match('/if\s*\(([^{]*)\)\s*\{\s*\$byUser\s*=\s*MessagesService::canMessageMany\(/', $primeFor, $gate),
            'the message-eligibility batch is still there'
        );
        self::assertStringContainsString('$messagingArmed', $gate[1], 'and runs only when messaging is armed');
        self::assertMatchesRegularExpression(
            '/\$messagingArmed\s*=\s*\$validatorPageIds\s*!==\s*\[\]\s*&&\s*MessagesService::validatorMessagingEnabled\(\)/',
            $primeFor,
            'the flag is the messaging switch'
        );
    }
}
