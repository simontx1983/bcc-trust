<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Support\PageCardPrefetcher;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The two inputs a LIST card's operator decision takes from its prefetch
 * bundle are, on a real database, the inputs the live decision reads.
 *
 * `ValidatorPageOperatorAuthority::decideFromPrefetch()` runs the same ladder
 * as `decide()` (pinned in ValidatorPageOperatorAuthorityTest, every state).
 * What a unit test cannot show is that the BATCH reads behind the bundle
 * answer what the per-page reads answer:
 *
 *   validator-backed   ValidatorRepository::findCardRowsByPageIds() has rows
 *                      ⇔ ValidatorRepository::findFirstByPageId() !== null
 *   the resolution     PageCardPrefetcher's page_operators entry
 *                      ≡ ClaimRepository::resolveVerifiedOperatorForPage()
 *
 * Equal inputs through one ladder are equal decisions. The published-page
 * check is the same live get_post() call on both paths, so it is not repeated
 * here.
 *
 * ── ⚠⚠ THE THINGS THAT MUST NOT HAPPEN ───────────────────────────────────
 *  1. A PAGE BOUND ONLY THROUGH post_meta (every page minted since wallet
 *     links stopped carrying a page) loses its operator on the list.
 *  2. A CONTESTED PAGE resolves on the list.
 *  3. A REMOVED NETWORK'S PAGE, whose claim still resolves because the
 *     resolver does not join the chain record, is in scope on the list.
 *  4. A FAILED CLAIM READ grants anything on either path.
 *  5. A PAGE PAST THE RESOLVER'S 100-ID LIMIT reads as unclaimed.
 *  6. A FAILED VALIDATOR-ROW READ leaves a page validator-backed on the list.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(PageCardPrefetcher::class)]
final class ValidatorCardOperatorPrefetchIntegrationTest extends TestCase
{
    private const USER_A = 611;
    private const USER_B = 612;

    private const P_WALLET    = 7701;
    private const P_META      = 7702;
    private const P_CONTESTED = 7703;
    private const P_UNCLAIMED = 7704;
    private const P_REMOVED   = 7705;
    private const P_NONE      = 7706;
    private const P_TWO_ROWS  = 7707;
    private const P_PENDING   = 7708;

    private int $chainId = 0;

    /**
     * The contested page writes an audit row, and AuditLogger calls
     * get_current_user_id() unqualified from BCC\Trust\Core\Security. Same
     * guarded shim, same body, as VerifiedOperatorResolverStatesIntegrationTest,
     * so whichever suite loads first behaves identically.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!function_exists('BCC\Trust\Core\Security\get_current_user_id')) {
            eval('namespace BCC\Trust\Core\Security; function get_current_user_id(): int { return $GLOBALS[\'bcc_itest_current_user\'] ?? 0; }');
        }
    }

    protected function setUp(): void
    {
        self::clean();

        global $wpdb;
        $chain = $wpdb->get_var(
            'SELECT id FROM `' . ChainRepository::table() . "` WHERE chain_type = 'cosmos' ORDER BY id ASC LIMIT 1"
        );
        self::assertNotNull($chain, 'the bootstrap must seed a Cosmos chain');
        $this->chainId = (int) $chain;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::clean();
    }

    /**
     * TRUNCATE resets AUTO_INCREMENT, so validator id 1 recurs in every case:
     * a leaked `_bcc_onchain_validator_id` row would bind this suite's page to
     * a later case's validator. postmeta is shared, so only this suite's
     * pages are cleared there.
     */
    private static function clean(): void
    {
        global $wpdb;
        foreach (['bcc_onchain_claims', 'bcc_onchain_validators', 'bcc_wallet_links'] as $t) {
            $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . $t . '`');
        }
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . $wpdb->postmeta . "` WHERE meta_key = '_bcc_onchain_validator_id' AND post_id BETWEEN %d AND %d",
            self::P_WALLET,
            self::P_PENDING
        ));
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function walletLink(int $userId, int $pageId, int $chainId): int
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => $userId,
            'post_id'        => $pageId,
            'wallet_address' => 'cosmos1prefetch' . $userId . 'p' . $pageId . uniqid(),
            'chain_id'       => $chainId,
            'wallet_type'    => 'validator',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertNotFalse($ok, 'wallet fixture: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function validator(?int $walletLinkId, int $chainId): int
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id'   => $walletLinkId,
            'operator_address' => 'cosmosvaloper1prefetch' . uniqid(),
            'chain_id'         => $chainId,
            'moniker'          => 'Prefetch Fixture',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        self::assertNotFalse($ok, 'validator fixture: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function claim(int $userId, int $validatorId, string $status = 'verified'): void
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => $userId,
            'entity_type'    => 'validator',
            'entity_id'      => $validatorId,
            'wallet_address' => 'cosmos1prefetch' . $userId,
            'chain_id'       => $this->chainId,
            'claim_role'     => 'operator',
            'status'         => $status,
            'verified_at'    => $status === 'verified' ? gmdate('Y-m-d H:i:s') : null,
            'created_at'     => gmdate('Y-m-d H:i:s'),
        ]);
        // $wpdb->insert fails SILENTLY on a column mismatch; an empty table
        // would make every comparison below agree vacuously.
        self::assertNotFalse($ok, 'claim fixture: ' . $wpdb->last_error);
    }

    /** One validator on $pageId through a wallet link, claimed by $userId unless null. */
    private function walletBoundValidator(int $pageId, int $walletOwner, ?int $claimant, int $chainId = 0): int
    {
        $chainId = $chainId > 0 ? $chainId : $this->chainId;
        $vid     = $this->validator($this->walletLink($walletOwner, $pageId, $chainId), $chainId);
        if ($claimant !== null) {
            $this->claim($claimant, $vid);
        }
        return $vid;
    }

    /** Every case's pages, in the states the class docblock names. */
    private function seedEveryState(): void
    {
        global $wpdb;

        $this->walletBoundValidator(self::P_WALLET, self::USER_A, self::USER_A);

        // The binding ValidatorPageMinter writes: post_meta only, no wallet link.
        $metaValidator = $this->validator(null, $this->chainId);
        self::assertTrue(update_post_meta(self::P_META, '_bcc_onchain_validator_id', (string) $metaValidator));
        $this->claim(self::USER_A, $metaValidator);

        // Two validators on one page, each with its own verified operator.
        $this->walletBoundValidator(self::P_CONTESTED, self::USER_A, self::USER_A);
        $this->walletBoundValidator(self::P_CONTESTED, self::USER_B, self::USER_B);

        $this->walletBoundValidator(self::P_UNCLAIMED, self::USER_A, null);

        // A network whose chain record is gone.
        $missingChain = (int) $wpdb->get_var('SELECT COALESCE(MAX(id), 0) + 1000 FROM `' . ChainRepository::table() . '`');
        $this->walletBoundValidator(self::P_REMOVED, self::USER_A, self::USER_A, $missingChain);

        // One operator, two validator rows on one page.
        $this->walletBoundValidator(self::P_TWO_ROWS, self::USER_A, self::USER_A);
        $this->walletBoundValidator(self::P_TWO_ROWS, self::USER_A, self::USER_A);

        $pending = $this->walletBoundValidator(self::P_PENDING, self::USER_A, null);
        $this->claim(self::USER_A, $pending, 'pending');
    }

    /**
     * @param list<int> $pageIds
     * @return array<int, array{state: string, user_id: int|null}>
     */
    private static function bundleOperators(array $pageIds): array
    {
        $m = new \ReflectionMethod(PageCardPrefetcher::class, 'resolveValidatorOperators');

        /** @var array{page_operators: array<int, array{state: string, user_id: int|null}>} $r */
        $r = $m->invoke(null, $pageIds);
        return $r['page_operators'];
    }

    /** @return list<int> */
    private static function everyPage(): array
    {
        return [
            self::P_WALLET, self::P_META, self::P_CONTESTED, self::P_UNCLAIMED,
            self::P_REMOVED, self::P_NONE, self::P_TWO_ROWS, self::P_PENDING,
        ];
    }

    // ── The cases ─────────────────────────────────────────────────────────

    /** MUST-NOT-HAPPEN #1, #2, #3: the batch inputs are the live inputs, page by page. */
    public function testTheBundleInputsAreTheLiveInputsForEveryState(): void
    {
        $this->seedEveryState();
        $pages = self::everyPage();

        $rows      = ValidatorRepository::findCardRowsByPageIds($pages);
        $operators = self::bundleOperators($pages);

        $resolved   = ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::USER_A];
        $unclaimed  = ['state' => ClaimRepository::OPERATOR_UNCLAIMED, 'user_id' => null];
        $contested  = ['state' => ClaimRepository::OPERATOR_AMBIGUOUS, 'user_id' => null];
        $expected   = [
            self::P_WALLET    => [true, $resolved],
            self::P_META      => [true, $resolved],
            self::P_CONTESTED => [true, $contested],
            self::P_UNCLAIMED => [true, $unclaimed],
            self::P_REMOVED   => [false, $resolved],
            self::P_NONE      => [false, $unclaimed],
            self::P_TWO_ROWS  => [true, $resolved],
            self::P_PENDING   => [true, $unclaimed],
        ];

        foreach ($pages as $pageId) {
            $liveBacked = ValidatorRepository::findFirstByPageId($pageId) !== null;
            $listBacked = ($rows[$pageId] ?? []) !== [];
            $live       = ClaimRepository::resolveVerifiedOperatorForPage($pageId);

            self::assertSame($liveBacked, $listBacked, "validator-backed, page {$pageId}");
            self::assertArrayHasKey($pageId, $operators, "every page has an entry, page {$pageId}");
            self::assertSame($live, $operators[$pageId], "resolution, page {$pageId}");

            // Agreement alone could be two reads that are both wrong.
            self::assertSame($expected[$pageId], [$listBacked, $operators[$pageId]], "expected state, page {$pageId}");
        }
    }

    /** MUST-NOT-HAPPEN #4: a failed claim read denies on both paths. */
    public function testAFailedClaimReadReadsAsUnclaimedOnBothPaths(): void
    {
        global $wpdb;
        $this->walletBoundValidator(self::P_WALLET, self::USER_A, self::USER_A);
        self::assertSame(
            ClaimRepository::OPERATOR_RESOLVED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::P_WALLET)['state'],
            'control: the page resolves while the read works'
        );

        $wpdb->failQueriesMatching = '/FROM\s+\S*bcc_onchain_claims\s/';
        $before = $wpdb->injectedFailures;

        $live = ClaimRepository::resolveVerifiedOperatorForPage(self::P_WALLET);
        $list = self::bundleOperators([self::P_WALLET])[self::P_WALLET];

        self::assertGreaterThan($before, $wpdb->injectedFailures, 'control: the fault fired');
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, $live['state']);
        self::assertSame($live, $list, 'the list card denies exactly as the live path does');
    }

    /**
     * MUST-NOT-HAPPEN #6: a failed validator-row read can only take operator
     * flags away. The list card takes "validator-backed" from the batch rows,
     * so when that read fails the page has no rows and
     * `decideFromPrefetch()` answers `not_a_validator_page` (pinned in
     * ValidatorPageOperatorAuthorityTest and by mutation control M9), even
     * though the claim still resolves to this operator. Nothing is granted.
     */
    public function testAFailedValidatorRowReadLeavesThePageNotValidatorBacked(): void
    {
        global $wpdb;
        $this->walletBoundValidator(self::P_WALLET, self::USER_A, self::USER_A);
        self::assertNotSame(
            [],
            ValidatorRepository::findCardRowsByPageIds([self::P_WALLET])[self::P_WALLET] ?? [],
            'control: the page has rows while the read works'
        );

        // Both card-row legs (the wallet link, then post_meta for pages the
        // first leg missed) and nothing else: the admin binding query opens
        // the same way but selects no chain slug.
        $wpdb->failQueriesMatching = '/SELECT\s+(?:w|pm)\.post_id AS page_id,\s+v\.id AS validator_id,\s+c\.slug AS chain_slug/';
        $before = $wpdb->injectedFailures;

        $rows = ValidatorRepository::findCardRowsByPageIds([self::P_WALLET]);
        self::assertSame(2, $wpdb->injectedFailures - $before, 'control: the fault fired on both legs');

        $operators = self::bundleOperators([self::P_WALLET]);
        self::assertSame(2, $wpdb->injectedFailures - $before, 'control: the claim read is not faulted');

        self::assertSame([], $rows[self::P_WALLET] ?? [], 'the list reads the page as not validator-backed');
        self::assertSame(
            ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::USER_A],
            $operators[self::P_WALLET],
            'the claim still resolves, so the denial comes from the failed row read alone'
        );
    }

    /** The other viewer-independent map a list card reads: who has a Caution review that counts. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheBundleNamesThePagesACautionReviewCountsOn(): void
    {
        global $wpdb;
        // primeFor()'s WordPress lookups, which this map doesn't use.
        foreach ([
            '_prime_post_caches' => '(array $ids, bool $terms = true, bool $meta = true): void {}',
            'get_post'           => '(int $id) { return null; }',
            'get_post_meta'      => '(int $id, string $key = "", bool $single = false) { return ""; }',
        ] as $function => $body) {
            if (!function_exists($function)) {
                eval("function {$function}{$body}");
            }
        }
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_votes', [
            'voter_user_id' => self::USER_A,
            'page_id'       => self::P_META,
            'vote_type'     => -1,
            'weight'        => 1.0,
            'status'        => 1,
            'created_at'    => '2026-01-01 00:00:00',
        ]), $wpdb->last_error);
        $voteId = (int) $wpdb->insert_id;

        try {
            $ask = static fn (): ?array => PageCardPrefetcher::primeFor([self::P_WALLET, self::P_META], 0)['caution_review_pages'];
            self::assertSame([self::P_META => true], $ask());

            $wpdb->failQueriesMatching = '/SELECT DISTINCT v\.page_id.*vote_type = -1/s';
            self::assertNull($ask(), 'unreadable is not "none"');
        } finally {
            $wpdb->clearFaultInjection();
            $wpdb->delete($wpdb->prefix . 'bcc_trust_votes', ['id' => $voteId]);
        }
        self::assertSame([], PageCardPrefetcher::primeFor([], 0)['caution_review_pages']);
    }

    /**
     * MUST-NOT-HAPPEN #5. The resolver reads at most 100 ids a call, and the
     * control proves that limit is real: one call with 101 ids does not
     * resolve the last. The prefetcher's chunks do.
     */
    public function testAPagePastTheResolversLimitIsStillResolved(): void
    {
        $this->walletBoundValidator(self::P_WALLET, self::USER_A, self::USER_A);
        // 100 bare ids first, so the claimed page is the 101st. A bare id
        // needs no rows: the limit slices the id list itself.
        $ids   = range(90001, 90100);
        $ids[] = self::P_WALLET;

        $oneCall = ClaimRepository::resolveVerifiedOperatorsWithMethodsForPages($ids)['operators'];
        self::assertArrayNotHasKey(self::P_WALLET, $oneCall, 'control: one call stops at 100 ids');

        $operators = self::bundleOperators($ids);
        self::assertCount(101, $operators);
        self::assertSame(
            ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::USER_A],
            $operators[self::P_WALLET]
        );
    }
}
