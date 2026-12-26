<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ClaimRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pins the THREE STATES of
 * ClaimRepository::resolveVerifiedOperatorForPage(s) against real MySQL /
 * MariaDB.
 *
 * ⚠ THIS METHOD HAD NO TEST COVERAGE OF ANY KIND before this file. Verified
 * with a positive control: `userHasVerifiedClaimOnPage` is found in `tests/`,
 * `resolveVerifiedOperatorForPage` and `OPERATOR_RESOLVED` were found in zero
 * test files. It is nonetheless:
 *
 *   - the routing authority for validator direct messages
 *     (`MessagesService`, `ValidatorMsgQueueWorker`, `CardViewService`'s
 *     `can_message`), and
 *   - named by api-contract-v1.md §4.32.2 as the SOLE authority for
 *     operator-authored validator announcements.
 *
 * The states it must distinguish:
 *
 *   UNCLAIMED — absent from the batch map; the point variant defaults it
 *   RESOLVED  — exactly ONE DISTINCT operator user, id returned
 *   AMBIGUOUS — more than one distinct operator user, id NULL, never resolved
 *
 * ── ⚠⚠⚠ THE THINGS THAT MUST NOT HAPPEN ─────────────────────────────────
 *  1. A CONTESTED PAGE RESOLVES. The method must never return a user id when
 *     two distinct operators resolve to one page. Nothing in the DATABASE
 *     prevents that state: the only key is
 *     `uq_user_entity (user_id, entity_type, entity_id)`, which stops one user
 *     holding two rows and says nothing about two users holding one entity.
 *     Exclusivity is advisory-lock-and-check inside `createExclusiveClaim()`,
 *     which the repository documents as deliberate because "MySQL does not
 *     support partial unique indexes". So the state is reachable by manual
 *     SQL, by a migration, and by any row predating that code.
 *  2. ONE OPERATOR ACROSS A MULTI-CHAIN PAGE READS AS CONTESTED. A validator
 *     page can carry several validator rows (one per chain). The resolver
 *     aggregates by DISTINCT USER, not by row, so the same operator holding
 *     both chains is RESOLVED. Counting rows would lock that operator out of
 *     their own page — and the only visible symptom would be a generic 403.
 *  3. THE COLLECTION LEG OR THE CREATOR ROLE LEAKS IN. The page-image
 *     gate for other pages (`userHasVerifiedClaimOnPage`) accepts both. This resolver must
 *     not, or a verified NFT creator could speak as a validator.
 *  4. A DEAD CLAIM STILL RESOLVES. A pending/revoked status, a deleted
 *     validator row, or an entity whose `wallet_link_id` is NULL must all
 *     drop out. Claim revocation is a row DELETE, so "absent" is the normal
 *     revoked representation and must read as UNCLAIMED.
 *
 * The AMBIGUOUS fixtures are inserted directly rather than through
 * `createExclusiveClaim()`, because that method exists precisely to refuse
 * them. Going through it would assert that the guard works (already covered)
 * instead of asserting what the resolver does when the guard has been
 * bypassed, which is the only reason the AMBIGUOUS branch exists.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ClaimRepository::class)]
final class VerifiedOperatorResolverStatesIntegrationTest extends TestCase
{
    private const USER_A   = 401;
    private const USER_B   = 402;
    private const PAGE_ID  = 5501;
    private const OTHER_PAGE = 5502;
    private const META_PAGE     = 5503;
    private const META_PAGE_TWO = 5504;
    private const CHAIN_ID = 8;

    /**
     * The ambiguous-operator path writes an audit row, and AuditLogger calls
     * get_current_user_id() unqualified from BCC\Trust\Core\Security. This
     * suite used to lean on AuditLoggerMetaWriteIntegrationTest declaring
     * that shim at file level: it passed under `--filter` (PHPUnit loads
     * every test file during discovery) and fataled when this file ran on its
     * own. Same guarded shim, same body, so whichever loads first behaves
     * identically.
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
        global $wpdb;
        foreach (['bcc_onchain_claims', 'bcc_onchain_validators', 'bcc_onchain_collections', 'bcc_wallet_links'] as $t) {
            $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . $t . '`');
        }

        // ⚠⚠ The post_meta bindings MUST be cleared between cases, and the
        // reason is the TRUNCATE above: truncating resets AUTO_INCREMENT, so
        // validator id 1 recurs in every case. A leaked
        // `_bcc_onchain_validator_id` row would therefore bind one case's page
        // to a LATER case's unrelated validator — and it would do it quietly,
        // by making a page resolve that the later case asserts is unclaimed.
        // postmeta is shared with every other suite in the run, so this is
        // scoped to this suite's own page ids rather than a blanket DELETE.
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . $wpdb->postmeta . '`'
            . " WHERE meta_key = '_bcc_onchain_validator_id'"
            . ' AND post_id IN (%d, %d, %d, %d)',
            self::PAGE_ID,
            self::OTHER_PAGE,
            self::META_PAGE,
            self::META_PAGE_TWO
        ));

        self::normaliseClaimsSchema();
    }

    /**
     * Put the claims table in the shape this suite asserts against: the
     * shipped `schema-claims.php` shape, WITHOUT the optional
     * `verified_operator_slot` + `uq_verified_operator` pair.
     *
     * ⚠⚠ THIS IS NOT DEFENSIVE TIDYING — WITHOUT IT THIS SUITE FAILS IN CI,
     * AND IT FAILED EXACTLY THAT WAY ON THE FIRST RUN. The constraint is
     * added by the hand-run `scripts/claims-verified-operator-constraint.php`,
     * and `VerifiedOperatorConstraintAuditIntegrationTest` executes that
     * script for real. That file clears the constraint in its own `setUp()`
     * rather than a `tearDown()` — deliberately, so that IT is hermetic
     * whatever the order — which means it LEAVES THE CONSTRAINT APPLIED on
     * the shared throwaway database when its last case finishes. This class
     * sorts immediately after it, so it inherited the constraint and the
     * second verified-operator insert was rejected.
     *
     * ⚠ That is also why the first run FAILED ON MySQL AND PASSED ON MariaDB,
     * which reads at a glance like an engine difference and is not: the
     * constraint suite carries `#[Group('integration')]` only, so it never
     * runs in the `--group mariadb` job, and that job's schema was simply
     * never modified.
     *
     * Dropping the pair here is safe ONLY because the integration database is
     * disposable and rebuilt per run. Nothing here touches a real environment,
     * and the production default is "not applied" on any environment where
     * nobody has run that script.
     *
     * Making the precondition explicit is better than inheriting it: this
     * suite exercises the `AMBIGUOUS` branch, and `AMBIGUOUS` is the state the
     * constraint exists to prevent. A fixture for it has to say which schema
     * it is speaking about.
     */
    private static function normaliseClaimsSchema(): void
    {
        global $wpdb;
        $claims = $wpdb->prefix . 'bcc_onchain_claims';

        if (self::claimsColumnExists('verified_operator_slot')) {
            $wpdb->query(
                'ALTER TABLE `' . $claims . '`'
                . ' DROP INDEX uq_verified_operator, DROP COLUMN verified_operator_slot'
            );
        }

        // The constraint suite drops uq_user_entity in one case to prove its
        // audit does not lean on it. Restore it, because two cases here rely
        // on it holding (one user cannot hold two rows on one entity).
        $hasUserEntity = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
                AND INDEX_NAME = 'uq_user_entity'",
            $claims
        ));
        if ($hasUserEntity === 0) {
            $wpdb->query(
                'ALTER TABLE `' . $claims . '`'
                . ' ADD UNIQUE KEY uq_user_entity (user_id, entity_type, entity_id)'
            );
        }

        // Postcondition, asserted rather than assumed: a silently failed
        // ALTER would otherwise make every AMBIGUOUS case below fail with an
        // opaque "insert must succeed", which is precisely the diagnosis that
        // cost a CI round here.
        self::assertFalse(
            self::claimsColumnExists('verified_operator_slot'),
            'the optional verified-operator constraint must be absent for this suite'
        );
    }

    private static function claimsColumnExists(string $column): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            $wpdb->prefix . 'bcc_onchain_claims',
            $column
        )) > 0;
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function walletLink(int $userId, int $postId): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => $userId,
            'post_id'        => $postId,
            'wallet_address' => 'cosmos1resolver' . $userId . 'p' . $postId . uniqid(),
            'chain_id'       => self::CHAIN_ID,
            'wallet_type'    => 'validator',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        return (int) $wpdb->insert_id;
    }

    private function validator(?int $walletLinkId): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id'   => $walletLinkId,
            'operator_address' => 'cosmosvaloper1resolver' . uniqid(),
            'chain_id'         => self::CHAIN_ID,
            'moniker'          => 'Resolver Fixture',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        return (int) $wpdb->insert_id;
    }

    private function collection(?int $walletLinkId): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'bcc_onchain_collections', [
            'wallet_link_id'   => $walletLinkId,
            'contract_address' => '0xresolver' . uniqid(),
            'chain_id'         => self::CHAIN_ID,
            'collection_name'  => 'Resolver Fixture Collection',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        return (int) $wpdb->insert_id;
    }

    /**
     * Direct insert, deliberately. See the class docblock: the exclusive
     * write path refuses the contested fixtures this suite is here to
     * exercise, and routing the clean fixtures through a different path from
     * the contested ones would make the two incomparable.
     */
    private function claim(
        int $userId,
        string $entityType,
        int $entityId,
        string $role = 'operator',
        string $status = 'verified'
    ): void {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => $userId,
            'entity_type'    => $entityType,
            'entity_id'      => $entityId,
            'wallet_address' => 'cosmos1resolver' . $userId,
            'chain_id'       => self::CHAIN_ID,
            'claim_role'     => $role,
            'status'         => $status,
            'verified_at'    => $status === 'verified' ? gmdate('Y-m-d H:i:s') : null,
            'created_at'     => gmdate('Y-m-d H:i:s'),
        ]);
        // ⚠ $wpdb->insert returns false SILENTLY on a column mismatch, which
        // would make every assertion below vacuous against an empty table.
        self::assertNotFalse($ok, 'fixture claim insert must succeed');
    }

    /**
     * The `_bcc_onchain_validator_id` binding `ValidatorPageMinter` writes.
     *
     * Through `update_post_meta()` rather than a raw INSERT, because that is
     * the function the minter itself calls — a raw insert could satisfy the
     * join while disagreeing with how the row is really shaped.
     */
    private function bindByPostMeta(int $pageId, int $validatorId): void
    {
        $ok = update_post_meta($pageId, '_bcc_onchain_validator_id', (string) $validatorId);
        self::assertTrue($ok, 'fixture post_meta binding must be written');
    }

    private function countWalletLinksFor(int $pageId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'bcc_wallet_links` WHERE post_id = %d',
            $pageId
        ));
    }

    /** A validator on $pageId claimed by $userId as a verified operator. */
    private function claimedValidatorOn(int $pageId, int $userId): int
    {
        $vid = $this->validator($this->walletLink($userId, $pageId));
        $this->claim($userId, 'validator', $vid);
        return $vid;
    }

    // ── RESOLVED ──────────────────────────────────────────────────────────

    public function testOneVerifiedOperatorResolvesToThatUser(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);

        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $r['state']);
        self::assertSame(self::USER_A, $r['user_id']);
    }

    /**
     * MUST-NOT-HAPPEN #2. One operator, two chains, one page. Two claim rows,
     * ONE distinct user — RESOLVED, not AMBIGUOUS. A row-counting
     * implementation locks a multi-chain operator out of their own page.
     */
    public function testOneOperatorHoldingTwoValidatorsOnOnePageStillResolves(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);

        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $r['state'], 'two rows, one user');
        self::assertSame(self::USER_A, $r['user_id']);
    }

    // ── AMBIGUOUS — MUST-NOT-HAPPEN #1 ────────────────────────────────────

    public function testTwoDistinctOperatorsOnOneValidatorAreAmbiguousAndNeverResolved(): void
    {
        $vid = $this->validator($this->walletLink(self::USER_A, self::PAGE_ID));
        $this->claim(self::USER_A, 'validator', $vid);
        $this->claim(self::USER_B, 'validator', $vid);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);

        self::assertSame(ClaimRepository::OPERATOR_AMBIGUOUS, $r['state']);
        self::assertNull($r['user_id'], 'an ambiguous page must never name a winner');
    }

    /**
     * The multi-chain shape of the same hazard: two DIFFERENT validators on
     * one page, each claimed by a different user. Per-validator exclusivity
     * is satisfied — `createExclusiveClaim` would allow BOTH, because it locks
     * on `entity_id`, not on the page. So this contested state is reachable
     * through the ORDINARY write path, with no manual SQL at all.
     */
    public function testTwoOperatorsOnDifferentValidatorsOfOnePageAreAmbiguous(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_B);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);

        self::assertSame(ClaimRepository::OPERATOR_AMBIGUOUS, $r['state']);
        self::assertNull($r['user_id']);
    }

    /** Ambiguity on one page must not contaminate a clean neighbour. */
    public function testAmbiguityIsScopedToItsOwnPage(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_B);
        $this->claimedValidatorOn(self::OTHER_PAGE, self::USER_A);

        $map = ClaimRepository::resolveVerifiedOperatorForPages([self::PAGE_ID, self::OTHER_PAGE]);

        self::assertSame(ClaimRepository::OPERATOR_AMBIGUOUS, $map[self::PAGE_ID]['state']);
        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $map[self::OTHER_PAGE]['state']);
        self::assertSame(self::USER_A, $map[self::OTHER_PAGE]['user_id']);
    }

    // ── UNCLAIMED, and absence as revocation ──────────────────────────────

    public function testAPageWithNoClaimsIsAbsentFromTheMapAndUnclaimedAtThePoint(): void
    {
        $this->validator($this->walletLink(self::USER_A, self::PAGE_ID));

        self::assertArrayNotHasKey(
            self::PAGE_ID,
            ClaimRepository::resolveVerifiedOperatorForPages([self::PAGE_ID]),
            'the batch map omits unclaimed pages — callers rely on the ?? default'
        );

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);
        self::assertSame(ClaimRepository::OPERATOR_UNCLAIMED, $r['state']);
        self::assertNull($r['user_id']);
    }

    /**
     * MUST-NOT-HAPPEN #4. Revocation is a row DELETE — `ClaimStatus::REVOKED`
     * is declared but assigned by no code path, and the only mutators are
     * `upsert`, `deleteByUserAndWallet` (wallet unlink) and `deleteForUser`.
     * So a revoked operator presents as UNCLAIMED, and anything rechecking
     * ownership must read absence as revocation.
     */
    public function testDeletingTheClaimRowReturnsThePageToUnclaimed(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);
        self::assertSame(
            ClaimRepository::OPERATOR_RESOLVED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state']
        );

        global $wpdb;
        $wpdb->query('DELETE FROM `' . $wpdb->prefix . 'bcc_onchain_claims` WHERE user_id = ' . self::USER_A);

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state']
        );
    }

    public function testANonPositivePageIdIsUnclaimedAndTheEmptyBatchIsEmpty(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        foreach ([0, -1] as $bad) {
            self::assertSame(
                ClaimRepository::OPERATOR_UNCLAIMED,
                ClaimRepository::resolveVerifiedOperatorForPage($bad)['state'],
                "pageId {$bad}"
            );
        }
        self::assertSame([], ClaimRepository::resolveVerifiedOperatorForPages([]));
        self::assertSame([], ClaimRepository::resolveVerifiedOperatorForPages([0, -3]));
    }

    // ── Exclusions — MUST-NOT-HAPPEN #3 and #4 ────────────────────────────

    /**
     * The creator role and the collection leg are both accepted by the live
     * page-image gate and must both be invisible here.
     */
    public function testCreatorRoleAndCollectionLegAreBothExcluded(): void
    {
        $link = $this->walletLink(self::USER_A, self::PAGE_ID);

        // Creator role on the validator leg.
        $this->claim(self::USER_A, 'validator', $this->validator($link), 'creator');
        // Operator role on the collection leg.
        $this->claim(self::USER_B, 'collection', $this->collection($link));

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state']
        );
    }

    public function testHolderRoleIsExcluded(): void
    {
        $this->claim(self::USER_A, 'validator', $this->validator($this->walletLink(self::USER_A, self::PAGE_ID)), 'holder');

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state']
        );
    }

    public function testNonVerifiedStatusesAreExcluded(): void
    {
        foreach (['pending', 'revoked'] as $status) {
            $this->setUp();
            $this->claim(
                self::USER_A,
                'validator',
                $this->validator($this->walletLink(self::USER_A, self::PAGE_ID)),
                'operator',
                $status
            );

            self::assertSame(
                ClaimRepository::OPERATOR_UNCLAIMED,
                ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state'],
                "status {$status}"
            );
        }
    }

    /**
     * A claim whose validator row is gone, and a validator whose
     * `wallet_link_id` is NULL, both drop out — the resolver's INNER JOINs
     * are what bind a claim to a page at all, so neither can be reached.
     */
    public function testAClaimWithNoLiveJoinPathIsExcluded(): void
    {
        // Validator row deleted after the claim was made.
        $vid = $this->validator($this->walletLink(self::USER_A, self::PAGE_ID));
        $this->claim(self::USER_A, 'validator', $vid);
        global $wpdb;
        $wpdb->query('DELETE FROM `' . $wpdb->prefix . 'bcc_onchain_validators` WHERE id = ' . $vid);

        // A second validator with no wallet link at all.
        $this->claim(self::USER_B, 'validator', $this->validator(null));

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID)['state']
        );
    }

    // ── Bounds ────────────────────────────────────────────────────────────

    /**
     * The IN-list is capped at 100. Pages beyond the cap are not answered —
     * and because the map omits unanswered pages, a caller applying the
     * documented `?? UNCLAIMED` default reads them as unclaimed rather than
     * as an error. Pinned here so the cap is a known, deliberate bound and
     * not a silent truncation someone discovers in production.
     */
    public function testTheBatchIsCappedAtOneHundredPages(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $ids = range(9000, 9000 + 104);   // 105 ids, none of them PAGE_ID
        $ids[] = self::PAGE_ID;           // the 106th — beyond the cap

        $map = ClaimRepository::resolveVerifiedOperatorForPages($ids);

        self::assertArrayNotHasKey(
            self::PAGE_ID,
            $map,
            'a page past the 100-id cap is simply not answered'
        );

        // Positive control: the same page inside the cap IS answered, so the
        // assertion above is about the cap and not about a broken fixture.
        $withinCap = ClaimRepository::resolveVerifiedOperatorForPages([self::PAGE_ID]);
        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $withinCap[self::PAGE_ID]['state']);
    }

    // ── The optional constraint, and the gap it does not close ────────────

    /**
     * ⚠⚠⚠ THE FINDING, PINNED. The optional `uq_verified_operator` constraint
     * is scoped to an ENTITY, so it closes the one-validator contested state
     * and leaves the PER-PAGE one wide open.
     *
     * With the constraint applied:
     *   - two verified operators on ONE validator  → the insert is REJECTED
     *   - two verified operators on TWO validators
     *     bound to the SAME page                   → both inserts SUCCEED,
     *                                                and the page is AMBIGUOUS
     *
     * `createExclusiveClaim()` has the same blind spot for the same reason:
     * it locks on `bcc_claim:{type}:{entity_id}:{role}` and checks
     * `getPrimaryClaim` for that entity. So on a multi-chain validator page
     * the contested state is reachable through the ORDINARY write path, with
     * no manual SQL and with the constraint in place.
     *
     * Pinned, NOT fixed — whether a multi-validator page should be claimable
     * per chain is a product decision. This case exists so the gap cannot be
     * closed by accident and reopened by accident.
     */
    public function testTheOptionalConstraintStopsTheOneValidatorCaseAndNotThePerPageCase(): void
    {
        global $wpdb;
        $claims = $wpdb->prefix . 'bcc_onchain_claims';

        $applied = $wpdb->query(
            'ALTER TABLE `' . $claims . '`'
            . " ADD COLUMN verified_operator_slot VARCHAR(64)"
            . "   GENERATED ALWAYS AS (CASE WHEN claim_role = 'operator' AND status = 'verified'"
            . "     THEN CONCAT(entity_type, ':', entity_id) END) VIRTUAL,"
            . ' ADD UNIQUE KEY uq_verified_operator (verified_operator_slot)'
        );
        self::assertNotFalse($applied, 'the fixture constraint must apply for this case to mean anything');
        self::assertTrue(self::claimsColumnExists('verified_operator_slot'));

        try {
            // ── One validator, two operators: the constraint bites.
            $vid = $this->validator($this->walletLink(self::USER_A, self::PAGE_ID));
            self::assertNotFalse($this->rawClaim(self::USER_A, 'validator', $vid), 'first claim');
            self::assertFalse(
                $this->rawClaim(self::USER_B, 'validator', $vid),
                'the constraint must reject a SECOND verified operator on one validator'
            );

            // ── Two validators on the same page: it does not.
            $vid2 = $this->validator($this->walletLink(self::USER_B, self::PAGE_ID));
            self::assertNotFalse(
                $this->rawClaim(self::USER_B, 'validator', $vid2),
                'a different entity is a different slot, so this is permitted'
            );

            $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);
            self::assertSame(
                ClaimRepository::OPERATOR_AMBIGUOUS,
                $r['state'],
                'the page is contested even though every per-entity constraint is satisfied'
            );
            self::assertNull($r['user_id']);
        } finally {
            // Restore the shipped shape for whatever runs next, and do it in a
            // finally — the whole reason this suite failed its first CI round
            // was a sibling leaving this constraint behind.
            $wpdb->query(
                'ALTER TABLE `' . $claims . '`'
                . ' DROP INDEX uq_verified_operator, DROP COLUMN verified_operator_slot'
            );
        }
    }

    /** Insert without asserting success — the caller decides what to expect. */
    private function rawClaim(int $userId, string $entityType, int $entityId): bool
    {
        global $wpdb;
        return (bool) $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => $userId,
            'entity_type'    => $entityType,
            'entity_id'      => $entityId,
            'wallet_address' => 'cosmos1resolver' . $userId,
            'chain_id'       => self::CHAIN_ID,
            'claim_role'     => 'operator',
            'status'         => 'verified',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
            'created_at'     => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function testDuplicatePageIdsAreDedupedRatherThanMultiplyingRows(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $map = ClaimRepository::resolveVerifiedOperatorForPages(
            [self::PAGE_ID, self::PAGE_ID, self::PAGE_ID]
        );

        self::assertCount(1, $map);
        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $map[self::PAGE_ID]['state']);
    }
    // ── The post_meta binding leg ─────────────────────────────────────────

    /**
     * ⚠⚠ THE DEFECT THIS SECTION EXISTS FOR.
     *
     * `ValidatorPageOperatorAuthority::decide()` proves a page is a validator
     * page with `ValidatorRepository::findFirstByPageId()`, which resolves
     * EITHER through `wallet_links.post_id` OR through the
     * `_bcc_onchain_validator_id` post_meta binding `ValidatorPageMinter`
     * writes. It then asks THIS resolver who the operator is — and this
     * resolver used to read only the wallet-link leg. So a page bound only
     * through post_meta passed the first gate and answered UNCLAIMED, and
     * `decide()` denied the page's real operator with `claim_absent`.
     *
     * The fixture below is the PRODUCTION shape, not a contrived one: the
     * wallet link carries `post_id = 0`, because
     * `WalletRepository::insertOrFind` is the only write path into that table,
     * its `ON DUPLICATE KEY UPDATE` clause touches only `id`, and its one
     * caller passes `0`.
     */
    public function testAPageBoundOnlyByPostMetaResolvesItsOperator(): void
    {
        $vid = $this->validator($this->walletLink(self::USER_A, 0));
        $this->claim(self::USER_A, 'validator', $vid);
        $this->bindByPostMeta(self::META_PAGE, $vid);

        // Anti-vacuity: the wallet-link leg must genuinely MISS this page,
        // or the case would pass without the second leg existing.
        self::assertSame(
            0,
            $this->countWalletLinksFor(self::META_PAGE),
            'the fixture must not bind this page through wallet_links'
        );

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::META_PAGE);

        self::assertSame(ClaimRepository::OPERATOR_RESOLVED, $r['state']);
        self::assertSame(self::USER_A, $r['user_id']);
    }

    /**
     * The second leg is a FALLBACK, not a union, and this is the case that
     * pins the difference. A page that resolves today through its wallet link
     * must keep resolving to that same operator — merging a second validator's
     * claimants into its set would turn a working page AMBIGUOUS and lock out
     * an operator who is working fine right now.
     */
    public function testTheWalletLinkLegStillWinsOverThePostMetaBinding(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $other = $this->validator($this->walletLink(self::USER_B, 0));
        $this->claim(self::USER_B, 'validator', $other);
        $this->bindByPostMeta(self::PAGE_ID, $other);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::PAGE_ID);

        self::assertSame(
            ClaimRepository::OPERATOR_RESOLVED,
            $r['state'],
            'a page that resolves through its wallet link must not become contested'
        );
        self::assertSame(self::USER_A, $r['user_id']);
    }

    /**
     * Ambiguity is not weakened by the new leg: two rival operators reached
     * ONLY through post_meta are still AMBIGUOUS with no user_id, exactly as
     * they are through the wallet link. This is the reason the fallback query
     * carries no LIMIT — truncating a contested page's second claimant would
     * hand one of two rivals sole authority.
     */
    public function testTwoOperatorsReachedOnlyThroughPostMetaAreAmbiguous(): void
    {
        $vid = $this->validator($this->walletLink(self::USER_A, 0));
        $this->claim(self::USER_A, 'validator', $vid);
        $this->claim(self::USER_B, 'validator', $vid);
        $this->bindByPostMeta(self::META_PAGE, $vid);

        $r = ClaimRepository::resolveVerifiedOperatorForPage(self::META_PAGE);

        self::assertSame(ClaimRepository::OPERATOR_AMBIGUOUS, $r['state']);
        self::assertNull($r['user_id']);
    }

    /**
     * The new leg carries the SAME role and status predicates as the first.
     * A fallback that relaxed either would be a privilege widening dressed up
     * as a bug fix — a creator or a pending row must stay invisible whichever
     * leg reaches it.
     */
    public function testThePostMetaLegAppliesTheSameRoleAndStatusFilters(): void
    {
        $creatorVid = $this->validator($this->walletLink(self::USER_A, 0));
        $this->claim(self::USER_A, 'validator', $creatorVid, 'creator');
        $this->bindByPostMeta(self::META_PAGE, $creatorVid);

        $pendingVid = $this->validator($this->walletLink(self::USER_B, 0));
        $this->claim(self::USER_B, 'validator', $pendingVid, 'operator', 'pending');
        $this->bindByPostMeta(self::META_PAGE_TWO, $pendingVid);

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::META_PAGE)['state'],
            'a creator claim must not resolve as the operator through the meta leg'
        );
        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::META_PAGE_TWO)['state'],
            'an unverified claim must not resolve through the meta leg'
        );
    }

    /**
     * ⚠ The constraint this change was made under: do not change collection
     * creators' permissions. The fallback joins the validators table and keys
     * on `cl.entity_type = 'validator'`, so a collection claim cannot be
     * reached by it even when a `_bcc_onchain_validator_id` row names the
     * collection's own id.
     *
     * ⚠ The fixture makes the collection id and a validator id COLLIDE, which
     * is what gives the case teeth. `setUp()` truncates both tables, so each
     * one's AUTO_INCREMENT restarts and the first row of each is id 1. The
     * meta row then names an id that exists in BOTH tables, so the only thing
     * keeping the collection's operator claim out of the answer is
     * `cl.entity_type = 'validator'`. With an empty validators table — the
     * first version of this case — nothing could match either way and the
     * assertion passed for a reason unrelated to the predicate.
     */
    public function testACollectionClaimIsNotReachedByTheValidatorMetaLeg(): void
    {
        $vid = $this->validator($this->walletLink(self::USER_B, 0));   // no claim
        $cid = $this->collection($this->walletLink(self::USER_A, 0));
        $this->claim(self::USER_A, 'collection', $cid);

        self::assertSame($vid, $cid, 'the ids must collide for this case to mean anything');

        $this->bindByPostMeta(self::META_PAGE, $cid);

        self::assertSame(
            ClaimRepository::OPERATOR_UNCLAIMED,
            ClaimRepository::resolveVerifiedOperatorForPage(self::META_PAGE)['state']
        );
    }

    /** Both legs answer within ONE batch call, each page from its own leg. */
    public function testBothLegsAnswerInOneBatch(): void
    {
        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);

        $vid = $this->validator($this->walletLink(self::USER_B, 0));
        $this->claim(self::USER_B, 'validator', $vid);
        $this->bindByPostMeta(self::META_PAGE, $vid);

        $map = ClaimRepository::resolveVerifiedOperatorForPages(
            [self::PAGE_ID, self::META_PAGE]
        );

        self::assertCount(2, $map);
        self::assertSame(self::USER_A, $map[self::PAGE_ID]['user_id']);
        self::assertSame(self::USER_B, $map[self::META_PAGE]['user_id']);
    }

    /**
     * The fallback is ONE extra statement for the whole batch, and it does not
     * run at all when every page already resolved. Pinned because the obvious
     * wrong implementation — resolve each missed page on its own — would pass
     * every assertion above while turning a cards list into an N+1.
     */
    public function testTheFallbackIsOneExtraQueryAndIsSkippedWhenNothingWasMissed(): void
    {
        global $wpdb;

        $this->claimedValidatorOn(self::PAGE_ID, self::USER_A);
        $this->claimedValidatorOn(self::OTHER_PAGE, self::USER_B);

        $wpdb->resetQueryCount();
        ClaimRepository::resolveVerifiedOperatorForPages([self::PAGE_ID, self::OTHER_PAGE]);
        self::assertSame(
            1,
            $wpdb->queryCount,
            'every page resolved on the first leg, so the second must not run'
        );

        $vidA = $this->validator($this->walletLink(self::USER_A, 0));
        $this->claim(self::USER_A, 'validator', $vidA);
        $this->bindByPostMeta(self::META_PAGE, $vidA);

        $vidB = $this->validator($this->walletLink(self::USER_B, 0));
        $this->claim(self::USER_B, 'validator', $vidB);
        $this->bindByPostMeta(self::META_PAGE_TWO, $vidB);

        $wpdb->resetQueryCount();
        $map = ClaimRepository::resolveVerifiedOperatorForPages(
            [self::PAGE_ID, self::OTHER_PAGE, self::META_PAGE, self::META_PAGE_TWO]
        );
        self::assertSame(
            2,
            $wpdb->queryCount,
            'two missed pages must cost ONE fallback statement, not one each'
        );
        self::assertCount(4, $map);
    }
}
