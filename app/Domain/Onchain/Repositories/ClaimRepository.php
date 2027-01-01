<?php
/**
 * Claim Repository
 *
 * CRUD for on-chain entity claims (validator operator, NFT creator/holder).
 *
 * @package BCC\Trust\Onchain\Repositories
 */

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Onchain\ValueObjects\ClaimStatus;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ClaimRow object{
 *     id: string,
 *     user_id: string,
 *     entity_type: string,
 *     entity_id: string,
 *     wallet_address: string,
 *     chain_id: string,
 *     claim_role: string,
 *     status: string,
 *     verified_at: string|null,
 *     created_at: string,
 *     verification_method: string
 * }
 *
 * @phpstan-type ClaimWithClaimer object{
 *     id: string,
 *     user_id: string,
 *     entity_type: string,
 *     entity_id: string,
 *     wallet_address: string,
 *     chain_id: string,
 *     claim_role: string,
 *     status: string,
 *     verified_at: string|null,
 *     created_at: string,
 *     claimer_name: string
 * }
 *
 * @phpstan-type ClaimPublic object{
 *     id: string,
 *     user_id: string,
 *     entity_type: string,
 *     entity_id: string,
 *     chain_id: string,
 *     claim_role: string,
 *     status: string,
 *     verified_at: string|null,
 *     created_at: string,
 *     claimer_name: string,
 *     wallet_address?: string
 * }
 *
 * @phpstan-type ClaimByPageRow object{
 *     page_id: string,
 *     claimer_name: string,
 *     claim_role: string
 * }
 *
 * @phpstan-type TeamMembership array{
 *     membership_id: int,
 *     user_id: int,
 *     page_id: int,
 *     role: string,
 *     status: string,
 *     invited_by: int|null,
 *     invite_expires_at: string|null,
 *     accepted_at: string|null,
 *     added_by_staff: bool,
 *     reconfirmed: bool,
 *     show_publicly: bool,
 *     created_at: string
 * }
 */
class ClaimRepository {

    use GuardsReadFailures;

    /** @var string Explicit column list — must match schema-claims.php. */
    private const COLUMNS = 'id, user_id, entity_type, entity_id, wallet_address,
                 chain_id, claim_role, status, verified_at, created_at, verification_method';

    /** Operator-resolution states (validator-messaging routing). */
    public const OPERATOR_UNCLAIMED = 'UNCLAIMED';
    public const OPERATOR_RESOLVED  = 'RESOLVED';
    public const OPERATOR_AMBIGUOUS = 'AMBIGUOUS';

    /**
     * In-request dedup for the ambiguous-operator audit row (the
     * degradation metric still counts every observation).
     *
     * @var array<int, true>
     */
    private static array $ambiguousAudited = [];

    /**
     * D1: the `claim_role IN (...)` condition every role-scoped reader
     * adds. Roles must be ones PageClaimRolePolicy knows; anything else is
     * a programming error and throws rather than reading the wrong rows.
     *
     * @param list<string> $roles non-empty
     * @return array{0: string, 1: list<string>} the SQL fragment and its args
     */
    private static function roleCondition(string $column, array $roles): array
    {
        $known = array_merge(
            \BCC\Trust\Onchain\Services\PageClaimRolePolicy::ENTITY_CLAIM_ROLES,
            \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES
        );
        foreach ($roles as $role) {
            if (!in_array($role, $known, true)) {
                throw new \InvalidArgumentException('Unknown claim role: ' . $role);
            }
        }
        $roles = array_values(array_unique($roles));

        return [$column . ' IN (' . implode(',', array_fill(0, count($roles), '%s')) . ')', $roles];
    }

    public static function table(): string {
        return \BCC\Core\DB\DB::table('onchain_claims');
    }

    /**
     * Bulk-check which user_ids hold ANY verified operator/creator
     * claim. Used by FeedRankingService to flip the §N8 OPERATOR
     * badge on feed-item authors without an N+1 lookup.
     *
     * Returns the subset of $userIds that have at least one such
     * claim (across any entity_type / entity_id). Users with no
     * verified operator/creator claim are simply absent from the
     * result.
     *
     * Bounded by the feed-page cap (50 items, so 50 distinct authors
     * worst case) — single GROUP BY query, no fanout.
     *
     * @param list<int> $userIds
     * @return array<int, true> map keyed by user_id for O(1) lookup
     */
    public static function getOperatorUserIdSet(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        // Sanitize + dedupe + bound.
        $ids = [];
        foreach ($userIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = implode(',', array_keys($ids));

        global $wpdb;
        $table = self::table();

        /** @var list<object{user_id: numeric-string}>|null $rows */
        $rows = $wpdb->get_results(
            "SELECT DISTINCT user_id
               FROM {$table}
              WHERE user_id IN ({$idList})
                AND status     = 'verified'
                AND claim_role IN ('operator','creator')"
        );

        $out = [];
        foreach ($rows ?: [] as $row) {
            $uid = (int) $row->user_id;
            if ($uid > 0) {
                $out[$uid] = true;
            }
        }
        return $out;
    }

    /**
     * Insert or update a claim. UNIQUE on (user_id, entity_type, entity_id).
     *
     * @return array{id: int, inserted: bool}|false Claim data or false on failure.
     */
    public static function upsert(int $userId, string $entityType, int $entityId, string $walletAddress, int $chainId, string $claimRole, string $status = ClaimStatus::VERIFIED): array|false {
        global $wpdb;
        $table = self::table();

        // Validate at the persistence boundary — an invalid claim status must
        // fail loud, not silently persist (Phase 9).
        $status     = ClaimStatus::assert($status);
        $verifiedAt = ($status === ClaimStatus::VERIFIED) ? current_time('mysql', true) : null;

        // upsert() is the WALLET claim path. A row it touches is a wallet
        // claim from then on: the update clause resets how it was proven
        // (a re-claim of a once staff-approved entity must not stay 'staff',
        // or a wallet unlink and the sweep would skip it) and clears the
        // page team columns (a team member who becomes the owner is no
        // longer a team row). Staff, proof and team writes have their own
        // writers and never come through here.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (user_id, entity_type, entity_id, wallet_address, chain_id, claim_role, status, verified_at, created_at, verification_method)
             VALUES (%d, %s, %d, %s, %d, %s, %s, %s, %s, 'wallet')
             ON DUPLICATE KEY UPDATE
                wallet_address      = VALUES(wallet_address),
                chain_id            = VALUES(chain_id),
                claim_role          = VALUES(claim_role),
                status              = VALUES(status),
                verified_at         = VALUES(verified_at),
                verification_method = 'wallet',
                verified_by         = NULL,
                invited_by          = NULL,
                invite_expires_at   = NULL,
                accepted_at         = NULL,
                added_by_staff      = 0,
                reconfirmed         = 0,
                show_publicly       = 0",
            $userId,
            $entityType,
            $entityId,
            $walletAddress,
            $chainId,
            $claimRole,
            $status,
            $verifiedAt,
            current_time('mysql', true)
        ));

        // Capture rows_affected AND last_error immediately — both are
        // connection-global state that any intervening query would overwrite.
        // INSERT = 1, UPDATE (changed) = 2, UPDATE (no-op) = 0.
        $inserted  = ((int) $wpdb->rows_affected === 1);
        $lastError = (string) $wpdb->last_error;

        if ($lastError !== '') {
            return false;
        }

        $claimId = (int) $wpdb->insert_id ?: (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE user_id = %d AND entity_type = %s AND entity_id = %d",
            $userId, $entityType, $entityId
        ));

        return ['id' => $claimId, 'inserted' => $inserted];
    }

    /**
     * Get the verified primary claim (exclusive role) for an entity.
     * Returns the single operator/creator claim if one exists, or null.
     * Uses idx_entity index: (entity_type, entity_id).
     *
     * SECURITY-CRITICAL: This is the exclusivity gate for operator/creator
     * claims. If a DB error returns null, treating it as "no claim exists"
     * would let a second user bypass exclusivity while the advisory lock
     * is held. On DB error we throw so createExclusiveClaim() fails closed
     * rather than granting a collision-free claim on stale/empty state.
     *
     * @return ClaimWithClaimer|null
     * @throws \RuntimeException When the query errors (fail-closed).
     */
    public static function getPrimaryClaim(string $entityType, int $entityId, string $role): ?object {
        global $wpdb;
        $table = self::table();

        /** @var ClaimWithClaimer|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT cl.id, cl.user_id, cl.entity_type, cl.entity_id, cl.wallet_address,
                    cl.chain_id, cl.claim_role, cl.status, cl.verified_at, cl.created_at,
                    u.display_name AS claimer_name
             FROM {$table} cl
             INNER JOIN {$wpdb->users} u ON u.ID = cl.user_id
             WHERE cl.entity_type = %s AND cl.entity_id = %d
               AND cl.claim_role = %s AND cl.status = 'verified'
             LIMIT 1",
            $entityType,
            $entityId,
            $role
        ));

        // wpdb::get_row() returns null for BOTH "no row" and "DB error" — the only
        // way to distinguish is $wpdb->last_error, which is connection-GLOBAL state.
        // We snapshot it IMMEDIATELY here; any unrelated query that fires between
        // this point and the check (e.g. a shutdown handler, an autoloader touching
        // the DB, or a cache-miss triggering another query) would clobber it and
        // mask the real error. Do not insert code between these two lines.
        $lastError = (string) $wpdb->last_error;

        if ($row === null && $lastError !== '') {
            throw new \RuntimeException(
                'ClaimRepository::getPrimaryClaim DB error: ' . $lastError
            );
        }

        return $row;
    }

    /**
     * Get all verified claims for an entity in the given roles.
     *
     * D1: the caller names the roles it reads, from PageClaimRolePolicy
     * (OWNER_ROLES for "is this page claimed", ENTITY_CLAIM_ROLES for an
     * entity row), so a page TEAM row is never read as an owner.
     *
     * Wallet addresses are NOT included by default to prevent data leaks.
     * Pass $includeWalletAddress = true only when the caller needs it
     * (e.g. admin views).
     *
     * @param list<string> $roles
     * @return list<ClaimPublic> Array of claim objects with user display_name.
     */
    public static function getForEntity(string $entityType, int $entityId, array $roles, bool $includeWalletAddress = false): array {
        if ($roles === []) {
            return [];
        }
        global $wpdb;
        $table = self::table();

        $walletCol = $includeWalletAddress ? ', cl.wallet_address' : '';
        [$roleSql, $roleArgs] = self::roleCondition('cl.claim_role', $roles);

        /** @var list<ClaimPublic>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT cl.id, cl.user_id, cl.entity_type, cl.entity_id{$walletCol},
                    cl.chain_id, cl.claim_role, cl.status, cl.verified_at, cl.created_at,
                    u.display_name AS claimer_name
             FROM {$table} cl
             INNER JOIN {$wpdb->users} u ON u.ID = cl.user_id
             WHERE cl.entity_type = %s AND cl.entity_id = %d AND cl.status = 'verified'
               AND {$roleSql}
             ORDER BY cl.verified_at ASC
             LIMIT 100",
            $entityType,
            $entityId,
            ...$roleArgs
        ));

        return $rows ?: [];
    }

    /**
     * Bulk lookup by claim id — used by the feed-body hydrator to
     * resolve page_claim activity rows (act_external_id is the
     * claim id) in one round-trip.
     *
     * Bounded by LIMIT 100 — feed pages cap at 50, with margin.
     *
     * F-89: VERIFIED claims only. A revoked claim's feed card must not keep
     * saying "Claimed this page"; the feed drops the item (read time, so
     * it comes back if the claim is made again).
     *
     * @param list<int> $ids
     * @return array<int, ClaimRow>
     */
    public static function findManyByIds(array $ids): array {
        if ($ids === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<ClaimRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
              WHERE id IN ({$placeholders})
                AND status = 'verified'
              LIMIT 100",
            ...$ids
        ));

        $map = [];
        foreach ($rows ?: [] as $row) {
            $map[(int) $row->id] = $row;
        }
        return $map;
    }

    /**
     * Get a user's claim on a specific entity (if any) in the given roles.
     * D1: the roles come from PageClaimRolePolicy — see getForEntity().
     *
     * @param list<string> $roles
     * @return ClaimRow|null
     */
    public static function getUserClaim(int $userId, string $entityType, int $entityId, array $roles): ?object {
        if ($roles === []) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', $roles);

        /** @var ClaimRow|null */
        return $wpdb->get_row($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
             WHERE user_id = %d AND entity_type = %s AND entity_id = %d
               AND {$roleSql}",
            $userId, $entityType, $entityId, ...$roleArgs
        ));
    }

    /**
     * Batch variant of getUserClaim — one bounded query for a whole
     * cards-list page of entities instead of N per-card lookups. Used
     * by PageCardPrefetcher to feed `is_claimed_by_viewer` resolution.
     *
     * Mirrors getUserClaim's WHERE exactly (user + entity_type +
     * entity_id IN, no status filter — the caller checks
     * status === 'verified', same as the single path). First row per
     * entity wins, matching get_row()'s first-row semantics.
     *
     * Bounded: caller-paginated IN-list (cards per_page ≤ 50); LIMIT
     * is belt-and-suspenders.
     *
     * D1: the roles come from PageClaimRolePolicy — see getForEntity().
     *
     * @param int[] $entityIds
     * @param list<string> $roles
     * @return array<int, object> entity_id => claim row.
     * @phpstan-return array<int, ClaimRow>
     */
    public static function getUserClaimsForEntities(int $userId, string $entityType, array $entityIds, array $roles): array {
        if ($userId <= 0 || empty($entityIds) || $roles === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $ph    = implode(',', array_fill(0, count($entityIds), '%d'));
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', $roles);

        /** @var list<ClaimRow>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT " . self::COLUMNS . " FROM {$table}
             WHERE user_id = %d AND entity_type = %s AND entity_id IN ({$ph})
               AND {$roleSql}
             LIMIT 500",
            $userId,
            $entityType,
            ...[...$entityIds, ...$roleArgs]
        ));

        $map = [];
        foreach ($rows ?: [] as $row) {
            $entityId = (int) $row->entity_id;
            if (!isset($map[$entityId])) {
                $map[$entityId] = $row;
            }
        }
        return $map;
    }

    /**
     * Batch-check which page IDs have any verified primary claim
     * (operator or creator). Returns page_id => claimer_name map.
     *
     * Joins through entity tables → wallet_links to resolve page ownership.
     * Single query, no N+1.
     *
     * @param int[] $pageIds
     * @return array<int, string> page_id => claimer display_name
     */
    public static function getPrimaryClaimsByPageIds(array $pageIds): array {
        if (empty($pageIds)) {
            return [];
        }

        global $wpdb;
        $table       = self::table();
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');
        $wallets     = \BCC\Core\DB\DB::table('wallet_links');

        $ph = implode(',', array_fill(0, count($pageIds), '%d'));

        // Union validators + collections claims, joined to wallet_links for page_id.
        $sql = $wpdb->prepare(
            "SELECT w.post_id AS page_id, u.display_name AS claimer_name, cl.claim_role
             FROM {$table} cl
             JOIN {$validators} v ON v.id = cl.entity_id AND cl.entity_type = 'validator'
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             JOIN {$wpdb->users} u ON u.ID = cl.user_id
             WHERE cl.status = 'verified' AND cl.claim_role IN ('operator','creator')
               AND w.post_id IN ({$ph})

             UNION ALL

             SELECT w.post_id AS page_id, u.display_name AS claimer_name, cl.claim_role
             FROM {$table} cl
             JOIN {$collections} c ON c.id = cl.entity_id AND cl.entity_type = 'collection'
             JOIN {$wallets} w ON w.id = c.wallet_link_id
             JOIN {$wpdb->users} u ON u.ID = cl.user_id
             WHERE cl.status = 'verified' AND cl.claim_role IN ('operator','creator')
               AND w.post_id IN ({$ph})",
            ...array_merge($pageIds, $pageIds)
        );

        /** @var list<ClaimByPageRow>|null $rows */
        $rows = $wpdb->get_results($sql);

        $map = [];
        foreach ($rows ?: [] as $row) {
            // First primary claim wins per page (operator > creator by query order).
            if (!isset($map[(int) $row->page_id])) {
                $map[(int) $row->page_id] = $row->claimer_name;
            }
        }

        return $map;
    }

    /**
     * Batch-check which page IDs have a verified operator/creator claim.
     *
     * Thin wrapper over getPrimaryClaimsByPageIds() (which already applies
     * the exact `status = 'verified' AND claim_role IN ('operator','creator')`
     * filter and is bounded by the caller-paginated IN-list) — returns a
     * presence map instead of claimer names so callers that only need the
     * boolean `is_claim_verified` flag don't carry a claim-name dependency.
     *
     * Keys are page_ids with at least one verified primary claim; pages
     * without one are simply absent (O(1) `isset()` lookup).
     *
     * @param int[] $pageIds
     * @return array<int, true>
     */
    public static function getVerifiedPagesMap(array $pageIds): array {
        $map = [];
        // Late static binding so the DB-touching source method can be
        // stubbed in isolation (the SQL filter itself is exercised by the
        // integration suite); production binds to the real implementation.
        foreach (static::getPrimaryClaimsByPageIds($pageIds) as $pageId => $_claimerName) {
            $map[(int) $pageId] = true;
        }
        return $map;
    }

    /**
     * Whether a user holds a verified operator/creator claim on an entity
     * whose wallet link binds to THIS page — the canonical claim→page
     * resolution (the SAME two-leg validator+collection join as
     * getPrimaryClaimsByPageIds, which feeds has_verified_claim /
     * is_claim_verified), narrowed to one user + one page.
     *
     * Used by the page-image permission gate (PagesEndpoint::requireClaimer).
     * The gate must agree with the verified-operator state users see, so it
     * reads the underlying validator/collection claim rather than the
     * best-effort entity_type='page' mirror row — the mirror only exists
     * when the POST /pages/:id/claim mirror write succeeded, and is never
     * repaired afterwards (the idempotent re-claim path returns early).
     *
     * Bounded: point lookup (indexed user_id + post_id equality per leg);
     * the trailing LIMIT 1 applies to the whole UNION.
     */
    public static function userHasVerifiedClaimOnPage(int $userId, int $pageId): bool {
        if ($userId <= 0 || $pageId <= 0) {
            return false;
        }

        global $wpdb;
        $table       = self::table();
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');
        $wallets     = \BCC\Core\DB\DB::table('wallet_links');

        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1
             FROM {$table} cl
             JOIN {$validators} v ON v.id = cl.entity_id AND cl.entity_type = 'validator'
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             WHERE cl.user_id = %d AND w.post_id = %d
               AND cl.status = 'verified' AND cl.claim_role IN ('operator','creator')

             UNION ALL

             SELECT 1
             FROM {$table} cl
             JOIN {$collections} c ON c.id = cl.entity_id AND cl.entity_type = 'collection'
             JOIN {$wallets} w ON w.id = c.wallet_link_id
             WHERE cl.user_id = %d AND w.post_id = %d
               AND cl.status = 'verified' AND cl.claim_role IN ('operator','creator')
             LIMIT 1",
            $userId,
            $pageId,
            $userId,
            $pageId
        ));

        return $found !== null;
    }

    /**
     * Deterministic verified-OPERATOR resolution for VALIDATOR pages —
     * the routing source for the validator-messaging surface. Unlike
     * getPrimaryClaimsByPageIds (display names, first-row-wins,
     * operator OR creator, both entity legs), this resolver:
     *
     *   - considers the validator leg ONLY (project/creator pages are
     *     out of messaging scope until their claim semantics get a
     *     separate audit);
     *   - filters claim_role = 'operator' strictly;
     *   - NEVER picks a row when more than one distinct verified
     *     operator exists — that state is AMBIGUOUS and every caller
     *     fails closed. Private messages are never routed from
     *     unordered SQL output.
     *
     * States per page:
     *   UNCLAIMED — zero verified operator claims resolve to the page
     *               (absent from the returned map; use the `??
     *               UNCLAIMED` default)
     *   RESOLVED  — exactly one distinct operator user (user_id set)
     *   AMBIGUOUS — >1 distinct operator users (user_id null; fires a
     *               validator_messaging/ambiguous_operator degradation
     *               metric per observation + one audit row per page
     *               per request)
     *
     * The trailing ORDER BY only stabilizes scan output for humans —
     * correctness never depends on row order because ambiguity is
     * detected, not resolved. Bounded: IN-list capped at 100 (list
     * pages cap at 50), indexed point joins per row.
     *
     * @param int[] $pageIds
     * @return array<int, array{state: string, user_id: int|null}>
     */
    public static function resolveVerifiedOperatorForPages(array $pageIds): array {
        return self::resolveOperators($pageIds, false);
    }

    /**
     * The user's ACTIVE team role (administrator / representative) on each
     * of $pageIds, for the card's viewer_page_role: the team's own read, so a
     * team row is never read through the owner readers. An invite or any
     * other status holds no role. Bounded by the page list; read fail-soft
     * (a card flag, never an authorization: a failed read answers no role).
     *
     * @param list<int> $pageIds
     * @return array<int, string> page id => role
     */
    public static function activeTeamRolesOnPages(int $userId, array $pageIds): array {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $pageIds), static fn (int $id): bool => $id > 0))), 0, 100);
        if ($userId <= 0 || $ids === []) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);
        $ph = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<object{entity_id: numeric-string, claim_role: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT entity_id, claim_role FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND entity_id IN ({$ph})
                AND status = 'active' AND {$roleSql}
              LIMIT 100",
            $userId,
            ...[...$ids, ...$roleArgs]
        ), __FUNCTION__, false);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->entity_id] = (string) $row->claim_role;
        }

        return $out;
    }

    /**
     * The card-flag resolution of resolveVerifiedOperatorForPages() plus, for
     * each RESOLVED page, the verification methods of that owner's claims on
     * it (both binding legs). The same query; read fail-soft like the card
     * resolver, so a failed read answers no owner and no badge.
     *
     * @param array<int|string> $pageIds
     * @return array{operators: array<int, array{state: string, user_id: int|null}>, methods: array<int, list<string>>}
     */
    public static function resolveVerifiedOperatorsWithMethodsForPages(array $pageIds): array {
        $claims    = [];
        $operators = self::resolveOperators($pageIds, false, $claims);
        $methods   = [];
        foreach ($operators as $pageId => $resolution) {
            if ($resolution['state'] !== self::OPERATOR_RESOLVED) {
                continue;
            }
            foreach ($claims[$pageId] ?? [] as $claim) {
                if ($claim['user_id'] === $resolution['user_id']) {
                    $methods[$pageId][] = $claim['verification_method'];
                }
            }
        }

        return ['operators' => $operators, 'methods' => $methods];
    }

    /**
     * FAIL-CLOSED point variant: the same two-leg resolution, but a read
     * that fails THROWS instead of reading as UNCLAIMED. For authority
     * decisions that must not mistake "could not read" for "no owner" (the
     * page-ownership aligner, live team authorization).
     *
     * @return array{state: string, user_id: int|null}
     * @throws RepositoryReadFailure
     */
    public static function resolveVerifiedOperatorForPageStrict(int $pageId): array {
        if ($pageId <= 0) {
            return ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
        }
        $map = self::resolveOperators([$pageId], true);
        return $map[$pageId] ?? ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
    }

    /**
     * The verified OPERATOR claims that make a user the owner of a page
     * (both binding legs, exactly as the resolvers see them), with each
     * claim's id and verification method. Read fail-closed. More than one
     * distinct user here is the AMBIGUOUS state.
     *
     * @return list<array{claim_id: int, user_id: int, verification_method: string}>
     * @throws RepositoryReadFailure
     */
    public static function ownerClaimsForPageStrict(int $pageId, bool $observe = true): array {
        if ($pageId <= 0) {
            return [];
        }
        $claims = [];
        self::resolveOperators([$pageId], true, $claims, $observe);

        return $claims[$pageId] ?? [];
    }

    /**
     * The staff directory uses the same strict resolution in bounded batches.
     * @param list<int> $pageIds
     * @return array<int,list<array{claim_id:int,user_id:int,verification_method:string}>>
     */
    public static function ownerClaimsForPagesStrict(array $pageIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($pageIds)), 100) as $chunk) {
            $claims = [];
            self::resolveOperators($chunk, true, $claims, false);
            $out += $claims;
        }
        return $out;
    }

    /**
     * The resolution behind both variants. Reads go through runRead(), so a
     * failed read (including wpdb's pre-flush bail, which would otherwise
     * hand back a previous query's rows) is never read as rows: it answers
     * no rows, or throws when $failClosed. $claims, when passed, receives
     * the claim rows per page.
     *
     * @param array<int|string> $pageIds
     * @param array<int, list<array{claim_id: int, user_id: int, verification_method: string}>>|null $claims
     * @param-out array<int, list<array{claim_id: int, user_id: int, verification_method: string}>> $claims
     * @return array<int, array{state: string, user_id: int|null}>
     * @throws RepositoryReadFailure when $failClosed and a read fails
     */
    private static function resolveOperators(array $pageIds, bool $failClosed, ?array &$claims = null, bool $observe = true): array {
        $claims = [];
        if ($pageIds === []) {
            return [];
        }
        $unique = [];
        foreach ($pageIds as $raw) {
            $id = (int) $raw;
            if ($id > 0) {
                $unique[$id] = true;
            }
        }
        if ($unique === []) {
            return [];
        }
        $ids = array_slice(array_keys($unique), 0, 100);

        global $wpdb;
        $table      = self::table();
        $validators = \BCC\Core\DB\DB::table('onchain_validators');
        $wallets    = \BCC\Core\DB\DB::table('wallet_links');
        $ph         = implode(',', array_fill(0, count($ids), '%d'));

        /** @var list<object{page_id: string, user_id: string, claim_id: string, verification_method: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT w.post_id AS page_id, cl.user_id, cl.id AS claim_id, cl.verification_method
             FROM {$table} cl
             JOIN {$validators} v ON v.id = cl.entity_id AND cl.entity_type = 'validator'
             JOIN {$wallets} w ON w.id = v.wallet_link_id
             WHERE w.post_id IN ({$ph})
               AND cl.status = 'verified' AND cl.claim_role = 'operator'
             ORDER BY w.post_id, cl.user_id",
            ...$ids
        ), __FUNCTION__, $failClosed);

        /** @var array<int, array<int, true>> $byPage */
        $byPage = [];
        foreach ($rows as $row) {
            $byPage[(int) $row->page_id][(int) $row->user_id] = true;
            $claims[(int) $row->page_id][] = ['claim_id' => (int) $row->claim_id, 'user_id' => (int) $row->user_id, 'verification_method' => (string) $row->verification_method];
        }

        // ── ⚠⚠ SECOND LEG: the post_meta page<->validator binding ──────────
        // The query above maps validator -> page through
        // `wallet_links.post_id`, which is NOT the only binding this codebase
        // recognises. `ValidatorPageMinter` writes the page's validator id to
        // `_bcc_onchain_validator_id` post_meta, and FIVE other read paths
        // already treat that as a first-class binding:
        // `ValidatorRepository::findFirstByPageId` / `findAllByPageId` /
        // `findCardRowsByPageIds` / `findCommunityStatsByIds`, plus
        // `PageDiscoveryRepository` and `CardsListEndpoint`.
        //
        // Resolving only the wallet-link leg here made this method disagree
        // with `findFirstByPageId`, and the two are consulted BY THE SAME
        // CALLER one after the other: `ValidatorPageOperatorAuthority::decide()`
        // proves the page is a validator page with `findFirstByPageId` (two
        // legs) and then asks who the operator is with this method (one leg).
        // A page bound only through post_meta therefore passed the first gate
        // and always answered OPERATOR_UNCLAIMED, so `decide()` denied the
        // page's REAL operator with `claim_absent` — on their own page.
        //
        // ⚠ That is reachable without any data repair, because nothing writes
        // a non-zero `wallet_links.post_id`: `WalletRepository::insertOrFind`
        // is the only write path into that table, its `ON DUPLICATE KEY
        // UPDATE` clause deliberately touches only `id`, and its one caller
        // (`WalletAuthController`, wallet signup) passes `0`. So for any page
        // minted after that became true, post_meta is the only binding there
        // is.
        //
        // Fallback ONLY for pages the first leg missed, which is the semantics
        // every other two-leg reader in this codebase uses (wallet-link page
        // wins; see `WalletRepository::resolveEntitiesForPages` for the same
        // $missing shape). Deliberately NOT a union: a page that resolves to
        // one operator today through the wallet link must keep resolving to
        // that operator, and merging a second validator's claimants into its
        // set would turn a working page AMBIGUOUS.
        $missing = [];
        foreach ($ids as $id) {
            if (!isset($byPage[$id])) {
                $missing[] = $id;
            }
        }

        if ($missing !== []) {
            $phMissing = implode(',', array_fill(0, count($missing), '%d'));

            // ⚠ NO `LIMIT`, matching the first leg in this same method, and
            // that is load-bearing rather than an omission. The unit of
            // correctness here is the COMPLETE claimant set per page: the
            // count decides RESOLVED vs AMBIGUOUS. A truncating LIMIT could
            // drop a contested page's second claimant and silently convert
            // AMBIGUOUS into RESOLVED, handing one of two rival claimants
            // sole authority. Bounded by the 100-id IN-list above instead.
            // CAST per the collation note on findMissingPlaceholderPage.
            /** @var list<object{page_id: string, user_id: string, claim_id: string, verification_method: string}> $metaRows */
            $metaRows = self::runRead($wpdb->prepare(
                "SELECT pm.post_id AS page_id, cl.user_id, cl.id AS claim_id, cl.verification_method
                 FROM {$wpdb->postmeta} pm
                 JOIN {$validators} v ON v.id = CAST(pm.meta_value AS UNSIGNED)
                 JOIN {$table} cl ON cl.entity_id = v.id AND cl.entity_type = 'validator'
                 WHERE pm.meta_key = '_bcc_onchain_validator_id'
                   AND pm.post_id IN ({$phMissing})
                   AND cl.status = 'verified' AND cl.claim_role = 'operator'
                 ORDER BY pm.post_id, cl.user_id",
                ...$missing
            ), __FUNCTION__, $failClosed);

            foreach ($metaRows as $row) {
                $byPage[(int) $row->page_id][(int) $row->user_id] = true;
                $claims[(int) $row->page_id][] = ['claim_id' => (int) $row->claim_id, 'user_id' => (int) $row->user_id, 'verification_method' => (string) $row->verification_method];
            }
        }

        $out = [];
        foreach ($byPage as $pageId => $userSet) {
            if (count($userSet) === 1) {
                $out[$pageId] = [
                    'state'   => self::OPERATOR_RESOLVED,
                    'user_id' => array_key_first($userSet),
                ];
                continue;
            }
            $out[$pageId] = ['state' => self::OPERATOR_AMBIGUOUS, 'user_id' => null];
            if ($observe) {
                self::recordAmbiguousOperator($pageId, count($userSet));
            }
        }
        return $out;
    }

    /**
     * Point variant of resolveVerifiedOperatorForPages.
     *
     * @return array{state: string, user_id: int|null}
     */
    public static function resolveVerifiedOperatorForPage(int $pageId): array {
        if ($pageId <= 0) {
            return ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
        }
        $map = static::resolveVerifiedOperatorForPages([$pageId]);
        return $map[$pageId] ?? ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
    }

    /**
     * AMBIGUOUS observation plumbing: the degradation metric counts
     * every observation (any occurrence is an incident — DB state the
     * app-level claim exclusivity should make impossible); the audit
     * row is deduped per page per request so card lists cannot spam
     * bcc_trust_activity. Meta carries the claim COUNT only — never
     * claimant user ids (identity non-exposure) and never bodies.
     */
    private static function recordAmbiguousOperator(int $pageId, int $claimUserCount): void {
        \BCC\Core\Observability\DegradationMetrics::record('validator_messaging', 'ambiguous_operator');
        if (isset(self::$ambiguousAudited[$pageId])) {
            return;
        }
        self::$ambiguousAudited[$pageId] = true;
        \BCC\Trust\Core\Security\AuditLogger::log(
            'validator_operator_ambiguous',
            $pageId,
            ['claim_user_count' => $claimUserCount],
            'page',
            null
        );
    }

    /**
     * Batch-load all verified claims for multiple entities of the same type.
     * Single query replacing N per-entity lookups.
     *
     * @param string $entityType 'validator', 'collection', or 'page'
     *                           (page claims back the card-level
     *                           is_claimed flag; see CardViewService /
     *                           PageCardPrefetcher).
     * D1: the roles come from PageClaimRolePolicy — see getForEntity().
     *
     * @param int[]  $entityIds
     * @param list<string> $roles
     * @return array<int, list<ClaimWithClaimer>> entity_id => array of claim objects
     */
    public static function getForEntityBatch(string $entityType, array $entityIds, array $roles): array {
        if (empty($entityIds) || $roles === []) {
            return [];
        }

        global $wpdb;
        $table = self::table();
        $ph    = implode(',', array_fill(0, count($entityIds), '%d'));
        [$roleSql, $roleArgs] = self::roleCondition('cl.claim_role', $roles);

        /** @var list<ClaimWithClaimer>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT cl.id, cl.user_id, cl.entity_type, cl.entity_id, cl.wallet_address,
                    cl.chain_id, cl.claim_role, cl.status, cl.verified_at, cl.created_at,
                    u.display_name AS claimer_name
             FROM {$table} cl
             INNER JOIN {$wpdb->users} u ON u.ID = cl.user_id
             WHERE cl.entity_type = %s AND cl.entity_id IN ({$ph}) AND cl.status = 'verified'
               AND {$roleSql}
             ORDER BY cl.verified_at ASC
             LIMIT 500",
            $entityType,
            ...[...$entityIds, ...$roleArgs]
        ));

        $map = [];
        foreach ($rows ?: [] as $row) {
            $map[(int) $row->entity_id][] = $row;
        }

        return $map;
    }

    /**
     * Atomically create an exclusive claim (operator/creator).
     *
     * Uses a MySQL advisory lock scoped to the entity+role to serialize
     * concurrent claims. The lock prevents TOCTOU races between the
     * getPrimaryClaim check and the upsert.
     *
     * MySQL does not support partial unique indexes, so exclusivity for
     * operator/creator roles is enforced at the application level with
     * this advisory lock (not via a DB UNIQUE KEY, which would also
     * block non-exclusive holder claims).
     *
     * Under the lock, one transaction: the wallet's link row is locked
     * first and must still be there, then the claim is written. A claim is
     * never written for a wallet that was removed in the meantime.
     *
     * @return array{success: true, claim_id: int}|array{success: false, message: string, error?: string}
     */
    public static function createExclusiveClaim(
        int $userId,
        string $entityType,
        int $entityId,
        string $walletAddress,
        int $chainId,
        string $role
    ): array {
        // Advisory lock scoped to this specific entity+role.
        $lockKey = "bcc_claim:{$entityType}:{$entityId}:{$role}";
        if (!AdvisoryLock::acquire($lockKey, 5)) {
            // 'transient' so the route answers 503 (retryable) rather than
            // the default 403 'your wallet does not match' — a lock timeout
            // is a busy server, not a wrong wallet.
            return ['success' => false, 'error' => 'transient', 'message' => 'Could not acquire claim lock. Please try again.'];
        }

        try {
            return \BCC\Trust\Core\Security\TransactionManager::run(static function () use ($userId, $entityType, $entityId, $walletAddress, $chainId, $role): array {
                // First, before any claim row is locked.
                $walletLinked = WalletRepository::lockVerifiedLinkOrThrow($userId, $chainId, $walletAddress);

                // Under lock: check if anyone already holds this exclusive role.
                // getPrimaryClaim() THROWS on DB error — we deliberately let it propagate
                // to the outer catch so the lock releases and the user sees a transient
                // failure, rather than silently granting a claim on empty result.
                $existingPrimary = self::getPrimaryClaim($entityType, $entityId, $role);

                if ($existingPrimary) {
                    if ((int) $existingPrimary->user_id === $userId) {
                        // Idempotent re-claim by the same user.
                        return ['success' => true, 'claim_id' => (int) $existingPrimary->id];
                    }

                    $roleLabel = ucfirst($role);
                    return [
                        'success' => false,
                        'error'   => 'already_claimed',
                        'message' => "This project already has a verified {$roleLabel}.",
                    ];
                }

                if (!$walletLinked) {
                    // Removed since it was matched. Trying again gives the
                    // member the real reason.
                    return ['success' => false, 'error' => 'transient', 'message' => 'Could not complete the claim right now. Please try again.'];
                }

                // No one holds this role yet — safe to upsert under the lock.
                $upsertResult = self::upsert($userId, $entityType, $entityId, $walletAddress, $chainId, $role, 'verified');

                if (!$upsertResult) {
                    global $wpdb;
                    // The database's own words: run() retries a deadlock by them.
                    throw new \RuntimeException('claim write failed: ' . (string) $wpdb->last_error);
                }

                return ['success' => true, 'claim_id' => $upsertResult['id']];
            });
        } catch (\Throwable $e) {
            // Fail closed: if anything in here errored, do not grant a claim.
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[ClaimRepository] exclusive claim aborted on DB error', [
                    'entity_type' => $entityType,
                    'entity_id'   => $entityId,
                    'role'        => $role,
                    'error'       => $e->getMessage(),
                ]);
            }
            return [
                'success' => false,
                'error'   => 'transient',
                'message' => 'Temporary database error — please try again in a moment.',
            ];
        } finally {
            AdvisoryLock::release($lockKey);
        }
    }

    /** Most claims one revoke-all reads at once (F-521); more is refused, never truncated. */
    public const REVOKE_ALL_MAX = 200;

    /**
     * F-521: the ids of the VERIFIED validator/collection claims a user holds,
     * or only those on one wallet address (and chain, when given), lowest id
     * first. The same wallet/chain match as {@see deleteByUserAndWallet()}.
     *
     * Read FAIL-CLOSED and bounded: a failed read, or more than
     * REVOKE_ALL_MAX rows, THROWS rather than answering with a part, so a
     * caller never revokes some claims and purges the rest unaudited.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function verifiedEntityClaimIdsForUser(int $userId, ?string $walletAddress = null, ?int $chainId = null): array
    {
        $ids = self::verifiedEntityClaimIds($userId, $walletAddress, $chainId, self::REVOKE_ALL_MAX + 1);
        if (count($ids) > self::REVOKE_ALL_MAX) {
            throw new RepositoryReadFailure(
                static::class,
                __FUNCTION__,
                'more than ' . self::REVOKE_ALL_MAX . ' verified claims: revoke them in batches first with '
                . '`wp bcc-trust claims-revoke-user ' . $userId . ' --reason=<wallet_unlinked|account_deleted>`, then retry'
            );
        }

        return $ids;
    }

    /**
     * Up to $limit of the same ids, lowest first, WITHOUT refusing a larger
     * set: for working through a user with more than REVOKE_ALL_MAX claims
     * in batches (the claims-revoke-user command). Read fail-closed.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function verifiedEntityClaimIdsBatch(int $userId, int $limit, ?string $walletAddress = null, ?int $chainId = null): array
    {
        return self::verifiedEntityClaimIds($userId, $walletAddress, $chainId, max(1, min(self::REVOKE_ALL_MAX, $limit)));
    }

    /**
     * Does the user hold a verified VALIDATOR claim (or one on that wallet
     * and chain)? The same match as verifiedEntityClaimIdsForUser(), read
     * fail-closed: the CLI break-glass asks it before revoking.
     *
     * @throws RepositoryReadFailure
     */
    public static function verifiedValidatorClaimExists(int $userId, ?string $walletAddress = null, ?int $chainId = null): bool
    {
        return self::verifiedEntityClaimIds($userId, $walletAddress, $chainId, 1, true) !== [];
    }

    /**
     * A claim's identity: who holds it, on which entity, in which role and
     * status, proven how. Read FAIL-CLOSED (a failed read throws, never
     * reads as "no claim"). Unlocked: it names the locks a revoke then takes.
     *
     * @return array{user_id: int, entity_type: string, entity_id: int, claim_role: string, status: string, verification_method: string}|null
     * @throws RepositoryReadFailure
     */
    public static function claimEntityStrict(int $claimId): ?array
    {
        if ($claimId <= 0) {
            return null;
        }
        global $wpdb;
        $table = self::table();

        /** @var list<object{user_id: numeric-string, entity_type: string, entity_id: numeric-string, claim_role: string, status: string, verification_method: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT user_id, entity_type, entity_id, claim_role, status, verification_method
               FROM {$table} WHERE id = %d LIMIT 1",
            $claimId
        ), __FUNCTION__, true);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'user_id'             => (int) $row->user_id,
            'entity_type'         => (string) $row->entity_type,
            'entity_id'           => (int) $row->entity_id,
            'claim_role'          => (string) $row->claim_role,
            'status'              => (string) $row->status,
            'verification_method' => (string) $row->verification_method,
        ];
    }

    /**
     * Validator pages still authored by an owner who has DEPARTED, after
     * $afterPageId (ascending), at most $limit: the author's account is gone,
     * or their owner row on that page is now revoked; AND the author holds no
     * verified validator claim bound to the page. The aligner's discovery
     * pass queues them, so a page can never stay owned by a deleted user or
     * a released owner. A page whose living author never owned it through a
     * claim (a hand reassignment, a legacy page) is never returned. Read
     * fail-soft (cron; a failed read finds nothing this time).
     *
     * @return list<int>
     */
    public static function pagesOwnedByDepartedAuthors(int $afterPageId, int $limit): array
    {
        global $wpdb;
        $table = self::table();

        /** @var list<object{ID: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
               JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_bcc_onchain_validator_id'
               LEFT JOIN {$wpdb->users} u ON u.ID = p.post_author
              WHERE p.post_type = 'peepso-page' AND p.post_author > 0 AND p.ID > %d
                AND (
                     u.ID IS NULL
                  OR EXISTS (SELECT 1 FROM {$table} r
                              WHERE r.user_id = p.post_author AND r.entity_type = 'page' AND r.entity_id = p.ID
                                AND r.status = 'revoked' AND r.claim_role IN ('operator', 'creator'))
                )
                AND NOT EXISTS (SELECT 1 FROM {$table} cl
                                 WHERE cl.user_id = p.post_author AND cl.entity_type = 'validator'
                                   AND cl.status = 'verified' AND cl.claim_role IN ('operator', 'creator')
                                   AND cl.entity_id = CAST(pm.meta_value AS UNSIGNED))
              GROUP BY p.ID
              ORDER BY p.ID ASC
              LIMIT %d",
            max(0, $afterPageId),
            max(1, min(100, $limit))
        ), __FUNCTION__, false);

        $out = [];
        foreach ($rows as $row) {
            $out[] = (int) $row->ID;
        }

        return $out;
    }

    /**
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    private static function verifiedEntityClaimIds(int $userId, ?string $walletAddress, ?int $chainId, int $limit, bool $validatorsOnly = false): array
    {
        if ($userId <= 0) {
            return [];
        }
        global $wpdb;
        $table = self::table();

        $where = $validatorsOnly
            ? "user_id = %d AND status = 'verified' AND entity_type = 'validator'"
            : "user_id = %d AND status = 'verified' AND entity_type IN ('validator', 'collection')";
        $args  = [$userId];
        if ($walletAddress !== null) {
            // A wallet's claims are the ones PROVEN by that wallet. A staff
            // or proof claim stores no linked wallet ('' / 0) and never
            // matches, and a blank address is refused: it would otherwise
            // match every claim that has none.
            if (trim($walletAddress) === '') {
                throw new \InvalidArgumentException('A blank wallet address matches no claim.');
            }
            $where .= " AND wallet_address = %s AND verification_method = 'wallet'";
            $args[] = $walletAddress;
            if ($chainId !== null) {
                $where .= ' AND chain_id = %d';
                $args[] = $chainId;
            }
        }
        $args[] = $limit;

        /** @var list<object{id: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT id FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d",
            ...$args
        ), __FUNCTION__, true);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row->id;
        }

        return $ids;
    }

    /**
     * Delete all claims linked to a specific wallet address for a user on a specific chain.
     *
     * Called when a wallet is disconnected so that the trust bonus is revoked.
     * Scoped by chain_id to prevent collateral deletion of claims on other chains
     * that share the same address format (e.g., multiple EVM chains).
     *
     * One row stays: the member's ended owner row on a page they are still the
     * author of. It is what lets PageOwnershipAligner free that page, so it
     * goes as soon as they are not ({@see deleteRowsOfFormerAuthors()}).
     * Its wallet address and chain are blanked here.
     *
     * @return int Number of rows deleted.
     * @throws \RuntimeException when the delete did not run
     */
    public static function deleteByUserAndWallet(int $userId, string $walletAddress, ?int $chainId = null): int {
        // Only claims PROVEN by this wallet are its claims: a staff or proof
        // claim ('' / 0, its own verification_method) is never purged with a
        // wallet, and a blank address is refused outright.
        if (trim($walletAddress) === '') {
            throw new \InvalidArgumentException('A blank wallet address matches no claim.');
        }
        global $wpdb;
        $table = self::table();

        // First: the DELETE below no longer matches a blanked row.
        if ($chainId !== null) {
            self::blankEndedOwnerRows($userId, ' AND c.wallet_address = %s AND c.chain_id = %d', $walletAddress, $chainId);
        } else {
            self::blankEndedOwnerRows($userId, ' AND c.wallet_address = %s', $walletAddress);
        }

        // Without a chain (backward compat) the wallet is matched alone.
        $sql = $chainId !== null
            ? $wpdb->prepare(
                "DELETE FROM {$table} WHERE user_id = %d AND wallet_address = %s AND chain_id = %d
                    AND verification_method = 'wallet'",
                $userId,
                $walletAddress,
                $chainId
            )
            : $wpdb->prepare(
                "DELETE FROM {$table} WHERE user_id = %d AND wallet_address = %s
                    AND verification_method = 'wallet'",
                $userId,
                $walletAddress
            );

        // "It failed" is not "there were none": the caller commits on 0.
        $deleted = $wpdb->query($sql);
        if ($deleted === false) {
            throw new \RuntimeException('claims of a removed wallet not deleted: ' . $wpdb->last_error);
        }

        return (int) $deleted;
    }

    /**
     * Take the wallet off the member's ended owner rows on pages they are
     * still the author of.
     *
     * @param string $which more conditions on `c`, with a placeholder for each of $args
     * @throws \RuntimeException when it did not run
     */
    private static function blankEndedOwnerRows(int $userId, string $which = '', int|string ...$args): void
    {
        global $wpdb;
        $table = self::table();
        $sql   = "UPDATE {$table} c JOIN {$wpdb->posts} p ON p.ID = c.entity_id AND p.post_author = c.user_id
                    SET c.wallet_address = '', c.chain_id = 0
                  WHERE c.user_id = %d
                    AND c.entity_type = 'page' AND c.status = 'revoked' AND c.claim_role IN ('operator', 'creator')
                    AND c.verification_method = 'wallet'";
        if ($wpdb->query($wpdb->prepare($sql . $which, $userId, ...$args)) === false) {
            throw new \RuntimeException('ended owner rows were not kept: ' . $wpdb->last_error);
        }
    }

    /**
     * Delete the ended owner rows deleteByUserAndWallet() and deleteForUser()
     * kept whose member
     * is not the page's author (any more), or whose page is gone: on $pageId,
     * or on every page. Such a row must not outlive the author it is about:
     * should the page be given back to them later, it is theirs. Both
     * statements compare the author themselves, so asking is always safe. A
     * failure is logged; the next sweep asks again.
     */
    public static function deleteRowsOfFormerAuthors(?int $pageId = null): void
    {
        global $wpdb;
        $table = self::table();
        $kept  = "WHERE entity_type = 'page' AND status = 'revoked' AND claim_role IN ('operator', 'creator')
                  AND verification_method = 'wallet' AND wallet_address = ''
                  AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} p
                                   WHERE p.ID = {$table}.entity_id AND p.post_author = {$table}.user_id)";
        $sql = "SELECT id FROM {$table} {$kept}";

        // Read first: there is nearly never one, and a DELETE would lock what it looks at.
        /** @var list<object{id: numeric-string}> $rows */
        $rows = self::runRead(
            $pageId === null ? $sql . ' LIMIT 200' : $wpdb->prepare($sql . ' AND entity_id = %d LIMIT 200', $pageId),
            __FUNCTION__,
            false
        );
        if ($rows === []) {
            return;
        }
        $ids = implode(', ', array_map(static fn (object $row): int => (int) $row->id, $rows));
        if ($wpdb->query("DELETE FROM {$table} {$kept} AND id IN ({$ids})") === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] ended owner rows of former page authors not deleted', ['page_id' => $pageId, 'rows' => count($rows)]);
        }
    }

    /**
     * Delete all claims for a user (full account cleanup).
     *
     * $accountExists: the deletion may still stop, and the member live on.
     * Then one row stays, however the claim was proven: the ended owner row
     * on a page they are still the author of. Without it nothing would say
     * that the page has to be freed. A row of a wallet claim stays without
     * its wallet, as in deleteByUserAndWallet().
     *
     * @return bool false when the delete did not run
     * @throws \RuntimeException when the row to keep could not be kept; nothing is deleted then
     */
    public static function deleteForUser(int $userId, bool $accountExists = false): bool
    {
        global $wpdb;
        $table = self::table();
        if (!$accountExists) {
            return $wpdb->delete($table, ['user_id' => $userId], ['%d']) !== false;
        }
        self::blankEndedOwnerRows($userId);

        return $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
              WHERE user_id = %d
                AND NOT (entity_type = 'page' AND status = 'revoked' AND claim_role IN ('operator', 'creator')
                         AND EXISTS (SELECT 1 FROM {$wpdb->posts} p
                                      WHERE p.ID = {$table}.entity_id AND p.post_author = {$table}.user_id))",
            $userId
        )) !== false;
    }

    /**
     * Atomically purge all data tied to a disconnected wallet: the claim
     * rows (this repository) AND the signal rows (SignalRepository) in a
     * single DB transaction. Wraps both deletes so the two can never
     * diverge — the prior split across BonusService + ClaimRepository +
     * SignalRepository left raw $wpdb transaction control in a Services
     * class (architecture violation) AND could leave signals behind when
     * a PHP timeout fired between the two deletes, inflating onchain_bonus
     * until the next daily refresh.
     *
     * Returns the number of claim rows removed. Signal-row count is not
     * surfaced — callers log the claim count only.
     */
    public static function purgeDisconnectedWallet(
        int $userId,
        string $walletAddress,
        ?int $chainId,
        string $chainSlug
    ): int {
        global $wpdb;

        // Asked, and answered, BEFORE the try: its catch rolls back, which
        // must never reach a transaction this method did not start.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);
        if ($startToken === null) {
            throw new \RuntimeException('START TRANSACTION failed');
        }
        try {
            // Fail closed if the transaction never opened (DB failover): a
            // no-op START leaves the multi-table delete in autocommit with no
            // rollback if a later step fails.
            if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
                throw new \RuntimeException('START TRANSACTION failed');
            }
            $claimsRemoved  = self::deleteByUserAndWallet($userId, $walletAddress, $chainId);
            $signalsDeleted = SignalRepository::deleteByWallet($userId, $walletAddress, $chainSlug);
            // deleteByWallet returns int on success, false on DB error.
            // A false return MUST abort so the claim delete rolls back —
            // otherwise we'd leave the claim revoked but the signal row
            // intact, producing an inflated onchain_bonus that only
            // self-heals on the next daily refresh (up to 24h later).
            if ($signalsDeleted === false) {
                throw new \RuntimeException(
                    'SignalRepository::deleteByWallet returned false for '
                    . $walletAddress . ' on ' . $chainSlug
                );
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('COMMIT failed: ' . $wpdb->last_error);
            }
            return $claimsRemoved;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Compute the total claim bonus for a user's own page.
     *
     * Sums the bonus for every VERIFIED claim the user personally holds,
     * across validator and collection entities. Attribution is
     * claimant-centric: a claim credits the CLAIMANT's page, never the page
     * a claimed entity happens to be wallet-linked to. Without this, a
     * holder's verified claim on a creator-linked collection would inflate
     * the CREATOR's score (a category error — each person's on-chain
     * activity must boost their own trust, not someone else's). The caller
     * already resolves the page from this same user via getPageForOwner, so
     * the user is the sole attribution key.
     *
     * The entity JOINs restrict the sum to claims whose validator/collection
     * row still exists (stale claims on deleted entities don't count) and
     * naturally exclude the entity_type='page' mirror rows.
     *
     * Bonus map mirrors BonusService::CLAIM_BONUS_MAP:
     *   operator/creator → 5.0, holder → 1.0.
     *
     * FAIL-CLOSED: both callers SET the page's bonus from this number, so a
     * failed read must not become "no claims". They retry later.
     *
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function computePageClaimBonus(int $userId): float
    {
        global $wpdb;
        $table       = self::table();
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');

        return (float) self::runReadVar((string) $wpdb->prepare(
            "SELECT COALESCE(SUM(bonus), 0) FROM (
                /* Validator claims held by the user */
                SELECT CASE
                    WHEN cl.claim_role IN ('operator','creator') THEN 5.0
                    WHEN cl.claim_role = 'holder' THEN 1.0
                    ELSE 0
                END AS bonus
                FROM {$table} cl
                JOIN {$validators} e ON e.id = cl.entity_id AND cl.entity_type = 'validator'
                WHERE cl.user_id = %d AND cl.status = 'verified'

                UNION ALL

                /* Collection claims held by the user */
                SELECT CASE
                    WHEN cl.claim_role IN ('operator','creator') THEN 5.0
                    WHEN cl.claim_role = 'holder' THEN 1.0
                    ELSE 0
                END AS bonus
                FROM {$table} cl
                JOIN {$collections} e ON e.id = cl.entity_id AND cl.entity_type = 'collection'
                WHERE cl.user_id = %d AND cl.status = 'verified'
            ) AS combined_bonuses",
            $userId,
            $userId
        ), __FUNCTION__, true);
    }

    /**
     * Members with a verified claim on a validator or a collection, in
     * ascending user_id AFTER $afterUserId: keyset paging for the daily
     * refresh, like WalletRepository::getUserIdsWithChainSlugsAfter().
     *
     * @return list<int>
     * @throws RepositoryReadFailure when the read did not run
     */
    public static function getVerifiedClaimantIdsAfter(int $afterUserId, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        global $wpdb;
        $table = self::table();

        return array_map(
            static fn (object $row): int => (int) ($row->user_id ?? 0),
            self::runRead((string) $wpdb->prepare(
                "SELECT DISTINCT user_id
                   FROM {$table}
                  WHERE user_id > %d
                    AND status = 'verified'
                    AND entity_type IN ('validator', 'collection')
                  ORDER BY user_id ASC
                  LIMIT %d",
                max(0, $afterUserId),
                $limit
            ), __FUNCTION__, true)
        );
    }

    /**
     * Every validator page this user has a VERIFIED operator claim on,
     * across every chain — the operator dashboard's only data source.
     *
     * ⭐ MULTI-CHAIN BY CONSTRUCTION, NOT BY A FLAG. The claims table's
     * only uniqueness is `uq_user_entity (user_id, entity_type, entity_id)`
     * and the exclusivity lock in createExclusiveClaim() is keyed
     * `bcc_claim:{entityType}:{entityId}:{role}`. Neither is scoped to a
     * user or a chain, so one account holds as many operator claims as it
     * can prove and a claim on one chain cannot block a claim on another.
     * This read must never introduce a narrower rule than the table does.
     *
     * The page join casts postmeta's LONGTEXT meta_value to UNSIGNED
     * rather than casting v.id to CHAR — the other direction trips a
     * collation mismatch on this MySQL build (see
     * ValidatorRepository::findMissingPlaceholderPage()).
     *
     * ⚠ A claim whose page has been deleted yields page_id NULL rather
     * than dropping the row: the operator still holds the claim, and the
     * dashboard must be able to say so instead of silently losing it.
     *
     * @return list<object{
     *     claim_id: numeric-string,
     *     claim_role: string,
     *     claim_status: string,
     *     validator_id: numeric-string,
     *     chain_id: numeric-string,
     *     chain_slug: string|null,
     *     chain_name: string|null,
     *     chain_type: string|null,
     *     moniker: string|null,
     *     operator_address: string,
     *     validator_status: string,
     *     status: string,
     *     uptime_30d: string|null,
     *     uptime_at: string|null,
     *     uptime_window_blocks: string|null,
     *     uptime_missed_blocks: string|null,
     *     commission_rate: string|null,
     *     voting_power_rank: string|null,
     *     total_stake: string|null,
     *     self_stake: string|null,
     *     delegator_count: string|null,
     *     jailed_count: string|null,
     *     fetched_at: string|null,
     *     last_indexed_at: string|null,
     *     page_id: numeric-string|null,
     *     page_slug: string|null,
     *     page_title: string|null
     * }>
     */
    public static function listVerifiedValidatorPagesForUser(int $userId, int $limit = 100): array {
        if ($userId <= 0 || $limit <= 0) {
            return [];
        }
        if ($limit > 200) {
            $limit = 200;
        }

        global $wpdb;
        $table      = self::table();
        $validators = \BCC\Core\DB\DB::table('onchain_validators');
        $chains     = \BCC\Core\DB\DB::table('chains');

        /** @var list<object{claim_id: numeric-string, claim_role: string, claim_status: string, validator_id: numeric-string, chain_id: numeric-string, chain_slug: string|null, chain_name: string|null, chain_type: string|null, moniker: string|null, operator_address: string, validator_status: string, status: string, uptime_30d: string|null, uptime_at: string|null, uptime_window_blocks: string|null, uptime_missed_blocks: string|null, commission_rate: string|null, voting_power_rank: string|null, total_stake: string|null, self_stake: string|null, delegator_count: string|null, jailed_count: string|null, fetched_at: string|null, last_indexed_at: string|null, page_id: numeric-string|null, page_slug: string|null, page_title: string|null}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT cl.id            AS claim_id,
                    cl.claim_role    AS claim_role,
                    cl.status        AS claim_status,
                    v.id             AS validator_id,
                    v.chain_id       AS chain_id,
                    c.slug           AS chain_slug,
                    c.name           AS chain_name,
                    c.chain_type     AS chain_type,
                    v.moniker        AS moniker,
                    v.operator_address AS operator_address,
                    v.status         AS validator_status,
                    v.status         AS status,
                    v.uptime_30d, v.uptime_at, v.uptime_window_blocks,
                    v.uptime_missed_blocks, v.commission_rate, v.voting_power_rank,
                    v.total_stake, v.self_stake, v.delegator_count,
                    v.jailed_count, v.fetched_at, v.last_indexed_at,
                    p.ID             AS page_id,
                    p.post_name      AS page_slug,
                    p.post_title     AS page_title
               FROM {$table} cl
              INNER JOIN {$validators} v ON v.id = cl.entity_id
               LEFT JOIN {$chains} c ON c.id = v.chain_id
               LEFT JOIN {$wpdb->postmeta} pm
                      ON pm.meta_key = '_bcc_onchain_validator_id'
                     AND CAST(pm.meta_value AS UNSIGNED) = v.id
               LEFT JOIN {$wpdb->posts} p
                      ON p.ID = pm.post_id
                     AND p.post_type = 'peepso-page'
              WHERE cl.user_id     = %d
                AND cl.entity_type = 'validator'
                AND cl.claim_role  = 'operator'
                AND cl.status      = 'verified'
              ORDER BY c.name ASC, v.id ASC
              LIMIT %d",
            $userId,
            $limit
        ));

        return $rows ?: [];
    }

    /**
     * F-14: revoke a verified claim — `verified` → `revoked`, never a DELETE,
     * so history is kept and a re-claim (upsert ON DUPLICATE) restores it.
     *
     * The claim's PAGE MIRROR rows (entity_type 'page', which drive
     * `is_claimed` and the page capabilities) flip in the same transaction —
     * but only for pages BOUND to this claim's entity (the two legs of
     * ClaimService::isEntityBoundToPage), and only when no OTHER verified
     * claim of the same user is still bound to that page. A mirror only
     * shares user/wallet/chain/role with its claim, and one wallet can claim
     * several collections on different pages, so matching on those alone
     * would revoke the wrong page.
     *
     * Every read is FAIL-CLOSED (runRead): the existing binding readers
     * (ValidatorRepository::findAllByPageId, WalletRepository::
     * getPostIdForEntity) answer "no page" on a DB error, which here would
     * silently leave a revoked user able to edit the page. A failed read or
     * write rolls back and throws; the caller treats that as UNKNOWN.
     *
     * Idempotent: a claim that is not (or no longer) verified is a no-op.
     *
     * ⚠ NEVER call this inside an open transaction (TransactionManager::run()
     * or any other). It opens its own transaction, and a START TRANSACTION
     * inside an open one implicitly COMMITS the outer one. That is refused up
     * front, by asking the connection (F-14 PR B1, F-599).
     *
     * `bound_page_ids` are every page bound to the claim's entity; the
     * caller resyncs their read model (`has_verified_claim`).
     *
     * @return array{revoked: bool, user_id: int, entity_type: string, entity_id: int, claim_role: string, mirror_page_ids: list<int>, bound_page_ids: list<int>}
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed transaction or write
     * @throws \LogicException when a transaction is already open
     */
    public static function revoke(int $claimId): array
    {
        global $wpdb;

        // Refused first, whatever the claim id, when any transaction is
        // already open: the connection is asked, not a counter.
        $startToken = \BCC\Trust\Core\Security\TransactionGuard::mayStart(__METHOD__);

        if ($claimId <= 0) {
            return self::NOT_REVOKED;
        }

        if ($startToken === null) {
            throw new \RuntimeException('START TRANSACTION failed');
        }
        if (!\BCC\Trust\Core\Security\TransactionGuard::start($startToken)) {
            throw new \RuntimeException('START TRANSACTION failed');
        }

        try {
            $result = self::flipRevoked($claimId);

            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('COMMIT failed');
            }

            return $result;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * {@see revoke()}, but INSIDE the caller's TransactionManager::run(), so
     * the flip commits or rolls back with the caller's other writes (a staff
     * revoke and its log row; an owner swap). Refused outside a run.
     *
     * @return array{revoked: bool, user_id: int, entity_type: string, entity_id: int, claim_role: string, mirror_page_ids: list<int>, bound_page_ids: list<int>}
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed write
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function revokeInTransaction(int $claimId): array
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('ClaimRepository::revokeInTransaction() must run inside a TransactionManager transaction');
        }
        if ($claimId <= 0) {
            return self::NOT_REVOKED;
        }

        return self::flipRevoked($claimId);
    }

    /** @var array{revoked: false, user_id: 0, entity_type: '', entity_id: 0, claim_role: '', mirror_page_ids: array{}, bound_page_ids: array{}} */
    private const NOT_REVOKED = ['revoked' => false, 'user_id' => 0, 'entity_type' => '', 'entity_id' => 0, 'claim_role' => '', 'mirror_page_ids' => [], 'bound_page_ids' => []];

    /**
     * The revoke itself, with NO transaction control of its own: lock the
     * claim row, flip it to revoked, and settle each page mirror that carries
     * it. The callers own the transaction.
     *
     * A user has ONE mirror per page, however many claims hold it. When the
     * claim it carries ends and another one still holds the page, the mirror
     * is rewritten to that claim; only without one does it end too.
     *
     * @return array{revoked: bool, user_id: int, entity_type: string, entity_id: int, claim_role: string, mirror_page_ids: list<int>, bound_page_ids: list<int>}
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed write
     */
    private static function flipRevoked(int $claimId): array
    {
        global $wpdb;
        $table = self::table();

        {
            /** @var list<object{id: numeric-string, user_id: numeric-string, entity_type: string, entity_id: numeric-string, wallet_address: string, chain_id: numeric-string, claim_role: string, status: string}> $rows */
            $rows = self::runRead($wpdb->prepare(
                "SELECT id, user_id, entity_type, entity_id, wallet_address, chain_id, claim_role, status
                   FROM {$table} WHERE id = %d FOR UPDATE",
                $claimId
            ), __FUNCTION__, true);

            $claim = $rows[0] ?? null;
            if ($claim === null
                || $claim->status !== ClaimStatus::VERIFIED
                || !in_array($claim->entity_type, ['validator', 'collection'], true)) {
                return self::NOT_REVOKED;
            }

            $userId     = (int) $claim->user_id;
            $entityType = (string) $claim->entity_type;
            $entityId   = (int) $claim->entity_id;

            $mirrorIds   = [];
            $mirrorPages = [];
            $boundPages  = self::boundPageIds($entityType, $entityId);
            foreach ($boundPages as $pageId) {
                $left = self::claimLeftOnPage($userId, $claimId, $pageId, (string) $claim->claim_role, (string) $claim->wallet_address);
                /** @var list<object{id: numeric-string}> $mirrors */
                $mirrors = self::runRead($wpdb->prepare(
                    "SELECT id FROM {$table}
                      WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d
                        AND status = 'verified'
                        AND wallet_address = %s AND chain_id = %d AND claim_role = %s
                      FOR UPDATE",
                    $userId,
                    $pageId,
                    (string) $claim->wallet_address,
                    (int) $claim->chain_id,
                    (string) $claim->claim_role
                ), __FUNCTION__, true);
                foreach ($mirrors as $m) {
                    if ($left !== null) {
                        self::pointMirrorAt((int) $m->id, $left);
                        continue; // the user still holds this page through $left
                    }
                    $mirrorIds[]   = (int) $m->id;
                    $mirrorPages[] = $pageId;
                }
            }

            $ids = array_merge([$claimId], $mirrorIds);
            $ph  = implode(',', array_fill(0, count($ids), '%d'));
            $ok  = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'revoked' WHERE id IN ({$ph}) AND status = 'verified'",
                ...$ids
            ));
            if ($ok === false || (string) $wpdb->last_error !== '') {
                throw new \RuntimeException('claim revoke UPDATE failed: ' . (string) $wpdb->last_error);
            }

            return [
                'revoked'         => true,
                'user_id'         => $userId,
                'entity_type'     => $entityType,
                'entity_id'       => $entityId,
                'claim_role'      => (string) $claim->claim_role,
                'mirror_page_ids' => array_values(array_unique($mirrorPages)),
                'bound_page_ids'  => $boundPages,
            ];
        }
    }

    /**
     * Write a NON-WALLET owner claim (staff-approved or proven) for an
     * entity, and its page mirrors, INSIDE the caller's TransactionManager
     * run. Never upsert(): an existing row for the user and entity is
     * written only when it is not already a verified claim.
     *
     * Only a 'staff' claim may store no wallet ('' / chain 0), and it must
     * name the approving staff user; a proof claim names its proven address
     * and chain. The mirrors carry the same method. A page row that was a
     * TEAM row (administrator, representative) becomes the owner row; those
     * pages are returned so the caller logs the end of that membership.
     *
     * @param list<int> $pageIds the pages bound to the entity (boundPagesFor())
     * @return array{ok: true, claim_id: int, mirror_page_ids: list<int>, converted_team_roles: array<int, string>}|array{ok: false, reason: 'already_verified'}
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed write
     * @throws \InvalidArgumentException on an invalid method / wallet combination
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function writeRelationshipClaim(
        int $userId,
        string $entityType,
        int $entityId,
        string $role,
        string $method,
        ?int $verifiedBy,
        string $walletAddress,
        int $chainId,
        array $pageIds
    ): array {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('ClaimRepository::writeRelationshipClaim() must run inside a TransactionManager transaction');
        }
        if ($userId <= 0 || $entityId <= 0 || !in_array($entityType, ['validator', 'collection'], true)
            || !in_array($role, \BCC\Trust\Onchain\Services\PageClaimRolePolicy::OWNER_ROLES, true)
        ) {
            throw new \InvalidArgumentException('Invalid relationship claim target.');
        }
        if ($method === 'staff') {
            if ($walletAddress !== '' || $chainId !== 0 || $verifiedBy === null || $verifiedBy <= 0) {
                throw new \InvalidArgumentException('A staff claim stores no wallet and names its approver.');
            }
        } elseif (in_array($method, ['siws', 'solana_identity'], true)) {
            if (trim($walletAddress) === '' || $chainId <= 0 || $verifiedBy !== null) {
                throw new \InvalidArgumentException('A proof claim names its proven address and chain.');
            }
        } else {
            throw new \InvalidArgumentException('Unknown relationship claim method: ' . $method);
        }

        global $wpdb;
        $table = self::table();
        $now   = gmdate('Y-m-d H:i:s');
        $set   = [
            'wallet_address'      => $walletAddress,
            'chain_id'            => $chainId,
            'claim_role'          => $role,
            'status'              => ClaimStatus::VERIFIED,
            'verified_at'         => $now,
            'verification_method' => $method,
            'verified_by'         => $verifiedBy,
            'invited_by'          => null,
            'invite_expires_at'   => null,
            'accepted_at'         => null,
            'added_by_staff'      => 0,
            'reconfirmed'         => 0,
            'show_publicly'       => 0,
        ];

        $existing = self::lockedUserRow($userId, $entityType, $entityId);
        if ($existing !== null && $existing->status === ClaimStatus::VERIFIED) {
            return ['ok' => false, 'reason' => 'already_verified'];
        }
        $claimId = self::writeRow($existing, $set + ['user_id' => $userId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'created_at' => $now]);

        $mirrors   = [];
        $converted = [];
        foreach (array_values(array_unique(array_map('intval', $pageIds))) as $pageId) {
            if ($pageId <= 0) {
                continue;
            }
            $row = self::lockedUserRow($userId, 'page', $pageId);
            if ($row !== null && $row->status === ClaimStatus::VERIFIED
                && in_array($row->claim_role, \BCC\Trust\Onchain\Services\PageClaimRolePolicy::OWNER_ROLES, true)
            ) {
                continue; // already this user's owner row, through another claim
            }
            if ($row !== null && \BCC\Trust\Onchain\Services\PageClaimRolePolicy::isTeamRole((string) $row->claim_role)
                && in_array($row->status, [ClaimStatus::INVITED, ClaimStatus::ACTIVE], true)
            ) {
                $converted[$pageId] = (string) $row->claim_role;
            }
            self::writeRow($row, $set + ['user_id' => $userId, 'entity_type' => 'page', 'entity_id' => $pageId, 'created_at' => $now]);
            $mirrors[] = $pageId;
        }

        return ['ok' => true, 'claim_id' => $claimId, 'mirror_page_ids' => $mirrors, 'converted_team_roles' => $converted];
    }

    /**
     * Give a page made after its validator was claimed the page row that claim
     * would have written, INSIDE the caller's TransactionManager run. It is a
     * copy of the claim (wallet, chain, role, method, who approved it), so
     * ending the claim ends this row too ({@see flipRevoked()} matches a page
     * row on them). Nothing is written when the claim no longer stands or the
     * member already owns the page.
     *
     * @return bool was a row written
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed write
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function copyValidatorClaimToPage(int $claimId, int $pageId): bool
    {
        self::assertInRunTransaction(__FUNCTION__);
        if ($claimId <= 0 || $pageId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        /** @var list<object{user_id: numeric-string, wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, verified_by: numeric-string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT user_id, wallet_address, chain_id, claim_role, verified_at, verification_method, verified_by
               FROM {$table}
              WHERE id = %d AND entity_type = 'validator' AND status = 'verified' AND claim_role = 'operator'
              FOR UPDATE",
            $claimId
        ), __FUNCTION__, true);
        $claim = $rows[0] ?? null;
        if ($claim === null) {
            return false;
        }

        $userId = (int) $claim->user_id;
        $row    = self::lockedUserRow($userId, 'page', $pageId);
        if ($row !== null && $row->status === ClaimStatus::VERIFIED) {
            return false;
        }
        self::writeRow($row, [
            'user_id'             => $userId,
            'entity_type'         => 'page',
            'entity_id'           => $pageId,
            'wallet_address'      => (string) $claim->wallet_address,
            'chain_id'            => (int) $claim->chain_id,
            'claim_role'          => (string) $claim->claim_role,
            'status'              => ClaimStatus::VERIFIED,
            'verified_at'         => $claim->verified_at,
            'verification_method' => (string) $claim->verification_method,
            'verified_by'         => $claim->verified_by === null ? null : (int) $claim->verified_by,
            'invited_by'          => null,
            'invite_expires_at'   => null,
            'accepted_at'         => null,
            'added_by_staff'      => 0,
            'reconfirmed'         => 0,
            'show_publicly'       => 0,
            'created_at'          => gmdate('Y-m-d H:i:s'),
        ]);

        return true;
    }

    /**
     * Every VERIFIED owner-role row (operator / creator) on one entity, any
     * user: a validator or collection claim, or a page row. Read fail-closed,
     * for exclusivity checks made under the entity's claim lock.
     *
     * @return list<array{claim_id: int, user_id: int, verification_method: string}>
     * @throws RepositoryReadFailure
     */
    public static function verifiedOwnerRowsForEntityStrict(string $entityType, int $entityId): array
    {
        if ($entityId <= 0 || !in_array($entityType, ['validator', 'collection', 'page'], true)) {
            return [];
        }
        global $wpdb;
        $table = self::table();

        /** @var list<object{id: numeric-string, user_id: numeric-string, verification_method: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT id, user_id, verification_method FROM {$table}
              WHERE entity_type = %s AND entity_id = %d AND status = 'verified'
                AND claim_role IN ('operator', 'creator')
              ORDER BY id ASC LIMIT 50",
            $entityType,
            $entityId
        ), __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[] = ['claim_id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'verification_method' => (string) $row->verification_method];
        }

        return $out;
    }

    /**
     * The pages bound to an entity, read fail-closed (both binding legs).
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function boundPagesFor(string $entityType, int $entityId): array
    {
        return self::boundPageIds($entityType, $entityId);
    }

    /**
     * Does the user hold the page through ANY verified claim bound to it?
     * Read fail-closed (a failed read throws, never reads as "no").
     *
     * @throws RepositoryReadFailure
     */
    public static function userHoldsPageThroughAnyClaim(int $userId, int $pageId): bool
    {
        if ($userId <= 0 || $pageId <= 0) {
            return false;
        }

        return self::verifiedClaimsBoundToPage($userId, 0, $pageId) > 0;
    }

    /**
     * Does the user hold a verified claim that makes them the OWNER of this
     * page (operator or creator, never holder)? Read fail-closed.
     *
     * @throws RepositoryReadFailure
     */
    public static function userOwnsPageThroughClaim(int $userId, int $pageId): bool
    {
        if ($userId <= 0 || $pageId <= 0) {
            return false;
        }

        return self::verifiedClaimsBoundToPage($userId, 0, $pageId, true) > 0;
    }

    /**
     * The TEAM role (administrator / representative) the user holds on a
     * page through an invited or active row, read FOR UPDATE inside the
     * caller's transaction; null when their row (if any) is not a team row.
     *
     * @throws RepositoryReadFailure
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function teamRoleOnPageForUpdate(int $userId, int $pageId): ?string
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside(__METHOD__)) {
            throw new \LogicException('ClaimRepository::teamRoleOnPageForUpdate() must run inside a TransactionManager transaction');
        }
        if ($userId <= 0 || $pageId <= 0) {
            return null;
        }
        $row = self::lockedUserRow($userId, 'page', $pageId);
        if ($row !== null && \BCC\Trust\Onchain\Services\PageClaimRolePolicy::isTeamRole((string) $row->claim_role)
            && in_array($row->status, [ClaimStatus::INVITED, ClaimStatus::ACTIVE], true)
        ) {
            return (string) $row->claim_role;
        }

        return null;
    }

    // ── Validator page teams ─────────────────────────────────────────────
    //
    // A team membership is the member's ONE page row (the unique key allows
    // one per user and page) in a team role, status 'invited' or 'active',
    // never 'verified'. Ending it sets 'revoked'. The writes below never
    // upsert() (C-a): they write a row only when it is absent or is already
    // a team row that holds nothing, and every transition is a
    // compare-and-set on the row's current role and status.

    /** Days an invite stays open. */
    public const TEAM_INVITE_TTL_DAYS = 7;

    /** The method a team row carries: never a wallet, never a proof, never staff. */
    public const TEAM_ROW_METHOD = 'team';

    /** The most team rows one page read returns (the team cap is far below it). */
    public const TEAM_READ_LIMIT = 200;

    private const TEAM_COLUMNS = 'id, user_id, entity_id, claim_role, status, invited_by, invite_expires_at,
                 accepted_at, added_by_staff, reconfirmed, show_publicly, created_at';

    /** The only columns a membership transition may set. */
    private const TEAM_TRANSITION_COLUMNS = ['status', 'accepted_at', 'show_publicly', 'reconfirmed'];

    /**
     * Has an invite that expires at $expiresAt (UTC DATETIME) expired at
     * $now? A missing or unreadable expiry counts as expired: such an
     * invite can never be accepted.
     */
    public static function teamInviteExpired(?string $expiresAt, int $now): bool
    {
        if ($expiresAt === null || $expiresAt === '') {
            return true;
        }
        $at = strtotime($expiresAt . ' UTC');

        return $at === false || $at <= $now;
    }

    /**
     * C-a: invite $userId into team $role on $pageId, INSIDE the caller's
     * TransactionManager run. The one row the unique key allows is locked
     * and written only when it is absent, or is already a TEAM row holding
     * nothing (revoked, or an invite past its expiry). Anything else is
     * refused with the reason and nothing is written: a verified owner row
     * is never demoted, and an owner row that ended is never turned into a
     * team row (it stays the evidence that its holder left).
     *
     * @return array{ok: true, membership_id: int, prev: array{role: string, status: string}|null}|array{ok: false, reason: 'is_owner'|'already_member'|'invite_pending'|'invite_not_possible'}
     * @throws RepositoryReadFailure on a failed read
     * @throws \RuntimeException on a failed write
     * @throws \InvalidArgumentException on an invalid target or role
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function inviteTeamMember(int $userId, int $pageId, string $role, ?int $invitedBy, bool $addedByStaff, bool $reconfirmed, int $now): array
    {
        self::assertInRunTransaction(__FUNCTION__);
        if ($userId <= 0 || $pageId <= 0 || !\BCC\Trust\Onchain\Services\PageClaimRolePolicy::isTeamRole($role)) {
            throw new \InvalidArgumentException('Invalid team invite target.');
        }

        $row  = self::lockedUserRow($userId, 'page', $pageId);
        $prev = null;
        if ($row !== null) {
            $prev = ['role' => (string) $row->claim_role, 'status' => (string) $row->status];
            if (\BCC\Trust\Onchain\Services\PageClaimRolePolicy::isOwnerRole((string) $row->claim_role) && $row->status === ClaimStatus::VERIFIED) {
                return ['ok' => false, 'reason' => 'is_owner'];
            }
            if (!\BCC\Trust\Onchain\Services\PageClaimRolePolicy::isTeamRole((string) $row->claim_role)) {
                return ['ok' => false, 'reason' => 'invite_not_possible']; // an ended owner row too
            }
            if ($row->status === ClaimStatus::ACTIVE) {
                return ['ok' => false, 'reason' => 'already_member'];
            }
            if ($row->status === ClaimStatus::INVITED && !self::teamInviteExpired($row->invite_expires_at, $now)) {
                return ['ok' => false, 'reason' => 'invite_pending'];
            }
            if ($row->status !== ClaimStatus::INVITED && $row->status !== ClaimStatus::REVOKED) {
                return ['ok' => false, 'reason' => 'invite_not_possible'];
            }
        }

        $id = self::writeRow($row, [
            'wallet_address'      => '',
            'chain_id'            => 0,
            'claim_role'          => $role,
            'status'              => ClaimStatus::INVITED,
            'verified_at'         => null,
            'recovery_pending'    => 0,
            'verification_method' => self::TEAM_ROW_METHOD,
            'verified_by'         => null,
            'invited_by'          => $invitedBy !== null && $invitedBy > 0 ? $invitedBy : null,
            'invite_expires_at'   => gmdate('Y-m-d H:i:s', $now + self::TEAM_INVITE_TTL_DAYS * 86400),
            'accepted_at'         => null,
            'added_by_staff'      => $addedByStaff ? 1 : 0,
            'reconfirmed'         => $reconfirmed ? 1 : 0,
            'show_publicly'       => 0,
            'user_id'             => $userId,
            'entity_type'         => 'page',
            'entity_id'           => $pageId,
            'created_at'          => gmdate('Y-m-d H:i:s', $now),
        ]);

        return ['ok' => true, 'membership_id' => $id, 'prev' => $prev];
    }

    /**
     * A team membership by id, locked FOR UPDATE inside the caller's run: a
     * page row in a team role, any status. Null when there is none.
     *
     * @return TeamMembership|null
     * @throws RepositoryReadFailure
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function teamMembershipForUpdate(int $membershipId): ?array
    {
        self::assertInRunTransaction(__FUNCTION__);
        if ($membershipId <= 0) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE id = %d AND entity_type = 'page' AND {$roleSql}
              FOR UPDATE",
            $membershipId,
            ...$roleArgs
        ), __FUNCTION__, true);

        return isset($rows[0]) ? self::teamMembership($rows[0]) : null;
    }

    /**
     * A team membership by id, read FAIL-CLOSED without a lock: only to find
     * which page's locks to take. The decision re-reads it with
     * teamMembershipForUpdate() under those locks.
     *
     * @return TeamMembership|null
     * @throws RepositoryReadFailure
     */
    public static function teamMembershipStrict(int $membershipId): ?array
    {
        if ($membershipId <= 0) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE id = %d AND entity_type = 'page' AND {$roleSql}
              LIMIT 1",
            $membershipId,
            ...$roleArgs
        ), __FUNCTION__, true);

        return isset($rows[0]) ? self::teamMembership($rows[0]) : null;
    }

    /**
     * Recovery candidates, including ended memberships, in one bounded
     * page-scoped read. Missing or no-longer-team rows remain absent so the
     * caller refuses a stale inverse; a read failure never becomes absence.
     *
     * @param list<int> $membershipIds
     * @return list<TeamMembership>
     * @throws RepositoryReadFailure
     */
    public static function teamMembershipsByIdsStrict(int $pageId, array $membershipIds): array
    {
        if (count($membershipIds) > ValidatorRelationshipLogRepository::MAX_PAGE) {
            throw new \InvalidArgumentException('Too many team recovery memberships.');
        }
        $ids = array_values(array_unique(array_filter($membershipIds, static fn (int $id): bool => $id > 0)));
        if ($ids === [] || $pageId <= 0) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = self::runRead($wpdb->prepare(
            'SELECT ' . self::TEAM_COLUMNS . " FROM {$table}
             WHERE entity_type = 'page' AND entity_id = %d AND id IN ({$placeholders}) AND {$roleSql}
             ORDER BY id ASC LIMIT %d",
            $pageId,
            ...[...$ids, ...$roleArgs, count($ids)]
        ), __FUNCTION__, true);

        return array_map(self::teamMembership(...), $rows);
    }

    /**
     * The user's own team membership on a page (any status), locked FOR
     * UPDATE inside the caller's run. Null when their row is not a team row.
     *
     * @return TeamMembership|null
     * @throws RepositoryReadFailure
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function teamMembershipOfUserForUpdate(int $userId, int $pageId): ?array
    {
        self::assertInRunTransaction(__FUNCTION__);
        if ($userId <= 0 || $pageId <= 0) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d AND {$roleSql}
              FOR UPDATE",
            $userId,
            $pageId,
            ...$roleArgs
        ), __FUNCTION__, true);

        return isset($rows[0]) ? self::teamMembership($rows[0]) : null;
    }

    /**
     * Move the membership read by teamMembershipForUpdate() (or its per-user
     * twin) INSIDE the same run, setting only team columns. A compare-and-set
     * on the row's id, role and status as read: exactly that row must change.
     * Never call it with values the row already holds.
     *
     * @param TeamMembership $membership
     * @param array<string, int|string|null> $set keys from status, accepted_at, show_publicly, reconfirmed
     * @throws \InvalidArgumentException on a column or status a transition may not set
     * @throws \RuntimeException unless exactly that row changed
     * @throws \LogicException when called outside a TransactionManager run
     */
    public static function updateTeamMembership(array $membership, array $set): void
    {
        self::assertInRunTransaction(__FUNCTION__);
        if ($set === [] || array_diff(array_keys($set), self::TEAM_TRANSITION_COLUMNS) !== []) {
            throw new \InvalidArgumentException('A team transition sets only status, accepted_at, show_publicly and reconfirmed.');
        }
        if (array_key_exists('status', $set)
            && !in_array($set['status'], [ClaimStatus::INVITED, ClaimStatus::ACTIVE, ClaimStatus::REVOKED], true)
        ) {
            throw new \InvalidArgumentException('A team row is invited, active or revoked.');
        }
        global $wpdb;
        $wpdb->last_error = '';
        $ok = $wpdb->update(self::table(), $set, [
            'id'          => $membership['membership_id'],
            'entity_type' => 'page',
            'claim_role'  => $membership['role'],
            'status'      => $membership['status'],
        ]);
        if ($ok !== 1 || self::lastReadError() !== '') {
            throw new \RuntimeException('team membership update failed: ' . (string) $wpdb->last_error);
        }
    }

    /**
     * Every invited or active team row on a page, oldest first, read
     * FAIL-CLOSED (the team cap and the team lists). Expired invites are
     * included: callers filter them with teamInviteExpired().
     *
     * @return list<TeamMembership>
     * @throws RepositoryReadFailure
     */
    public static function teamMembershipsForPageStrict(int $pageId): array
    {
        if ($pageId <= 0) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE entity_type = 'page' AND entity_id = %d
                AND status IN ('invited', 'active') AND {$roleSql}
              ORDER BY id ASC LIMIT %d",
            $pageId,
            ...[...$roleArgs, self::TEAM_READ_LIMIT]
        ), __FUNCTION__, true);

        return array_map(self::teamMembership(...), $rows);
    }

    /**
     * The LIVE team rows on a page: active members, and invites that have
     * not expired. Oldest first, at most TEAM_READ_LIMIT, read FAIL-CLOSED
     * (the team cap and the owner-change clear). Expired invites can never
     * be accepted, so leaving them out means however many pile up, they
     * never push a live row out of the read.
     *
     * @return list<TeamMembership>
     * @throws RepositoryReadFailure
     */
    public static function liveTeamMembershipsForPageStrict(int $pageId, int $now): array
    {
        if ($pageId <= 0) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE entity_type = 'page' AND entity_id = %d AND {$roleSql}
                AND (status = 'active' OR (status = 'invited' AND invite_expires_at > %s))
              ORDER BY id ASC LIMIT %d",
            $pageId,
            ...[...$roleArgs, gmdate('Y-m-d H:i:s', $now), self::TEAM_READ_LIMIT]
        ), __FUNCTION__, true);

        return array_map(self::teamMembership(...), $rows);
    }

    /**
     * The invites $inviterId sent on a page that can still be accepted:
     * status invited, not added by staff, not expired. Oldest first, at
     * most TEAM_READ_LIMIT, read FAIL-CLOSED (an ending member's invites
     * are cancelled with them, however many other rows the page holds).
     *
     * @return list<TeamMembership>
     * @throws RepositoryReadFailure
     */
    public static function liveInvitesSentByStrict(int $pageId, int $inviterId, int $now): array
    {
        if ($pageId <= 0 || $inviterId <= 0) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE entity_type = 'page' AND entity_id = %d AND {$roleSql}
                AND status = 'invited' AND invited_by = %d AND added_by_staff = 0
                AND invite_expires_at > %s
              ORDER BY id ASC LIMIT %d",
            $pageId,
            ...[...$roleArgs, $inviterId, gmdate('Y-m-d H:i:s', $now), self::TEAM_READ_LIMIT]
        ), __FUNCTION__, true);

        return array_map(self::teamMembership(...), $rows);
    }

    /**
     * C-b: the user's ACTIVE team membership on a page, the live
     * authorization read, FAIL-CLOSED (a failed read throws; it never reads
     * as "no role" to a caller that would then try another path). An invite
     * holds no role.
     *
     * @return TeamMembership|null
     * @throws RepositoryReadFailure
     */
    public static function activeTeamMembershipStrict(int $userId, int $pageId): ?array
    {
        if ($userId <= 0 || $pageId <= 0) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        $rows = self::runRead($wpdb->prepare(
            "SELECT " . self::TEAM_COLUMNS . " FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d
                AND status = 'active' AND {$roleSql}
              LIMIT 1",
            $userId,
            $pageId,
            ...$roleArgs
        ), __FUNCTION__, true);

        return isset($rows[0]) ? self::teamMembership($rows[0]) : null;
    }

    /** @return TeamMembership */
    private static function teamMembership(object $row): array
    {
        /** @var object{id: numeric-string, user_id: numeric-string, entity_id: numeric-string, claim_role: string, status: string, invited_by: numeric-string|null, invite_expires_at: string|null, accepted_at: string|null, added_by_staff: numeric-string, reconfirmed: numeric-string, show_publicly: numeric-string, created_at: string} $row */
        return [
            'membership_id'     => (int) $row->id,
            'user_id'           => (int) $row->user_id,
            'page_id'           => (int) $row->entity_id,
            'role'              => (string) $row->claim_role,
            'status'            => (string) $row->status,
            'invited_by'        => $row->invited_by !== null && (int) $row->invited_by > 0 ? (int) $row->invited_by : null,
            'invite_expires_at' => $row->invite_expires_at,
            'accepted_at'       => $row->accepted_at,
            'added_by_staff'    => (int) $row->added_by_staff === 1,
            'reconfirmed'       => (int) $row->reconfirmed === 1,
            'show_publicly'     => (int) $row->show_publicly === 1,
            'created_at'        => (string) $row->created_at,
        ];
    }

    /**
     * The team-membership writes and FOR UPDATE reads run inside a
     * transaction: asked of the connection (TransactionGuard::inside(), F-599),
     * not TransactionManager's counter, so a transaction opened anywhere
     * counts and a stale counter does not. The refusal is unchanged.
     *
     * @throws \LogicException when no transaction is open, or the connection cannot say
     */
    private static function assertInRunTransaction(string $method): void
    {
        if (!\BCC\Trust\Core\Security\TransactionGuard::inside('ClaimRepository::' . $method)) {
            throw new \LogicException('ClaimRepository::' . $method . '() must run inside a TransactionManager transaction');
        }
    }

    /**
     * Does the account exist (wp_users)? Read FAIL-CLOSED: a failed read
     * THROWS, so "could not read" is never mistaken for "the account is
     * gone" (a departed owner) or "the account exists" (a link target).
     *
     * @throws RepositoryReadFailure
     */
    public static function accountExistsStrict(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        global $wpdb;

        /** @var list<object{ID: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE ID = %d LIMIT 1",
            $userId
        ), __FUNCTION__, true);

        return $rows !== [];
    }

    /**
     * Is the user the author of a page they own, or owned, through a claim?
     * After the claim has ended they still are, until PageOwnershipAligner
     * frees the page, so the row counts whatever its status. Read fail-closed.
     *
     * @throws RepositoryReadFailure
     */
    public static function isAuthorOfAPageTheyOwned(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        /** @var list<object{id: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT c.id FROM {$table} c
               JOIN {$wpdb->posts} p ON p.ID = c.entity_id AND p.post_author = c.user_id
              WHERE c.user_id = %d AND c.entity_type = 'page' AND c.claim_role IN ('operator', 'creator')
              LIMIT 1",
            $userId
        ), __FUNCTION__, true);

        return $rows !== [];
    }

    /**
     * Did the user once own the page through a claim that is now REVOKED
     * (an owner-role page row in status revoked)? Separates an owner who
     * lost their claim from an author set some other way. Read fail-closed.
     *
     * @throws RepositoryReadFailure
     */
    public static function userHadRevokedOwnerRowOnPage(int $userId, int $pageId): bool
    {
        if ($userId <= 0 || $pageId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        /** @var list<object{id: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT id FROM {$table}
              WHERE user_id = %d AND entity_type = 'page' AND entity_id = %d
                AND status = 'revoked' AND claim_role IN ('operator', 'creator')
              LIMIT 1",
            $userId,
            $pageId
        ), __FUNCTION__, true);

        return $rows !== [];
    }

    /**
     * The published validator and collection pages the member is the author of
     * AND holds through a verified claim of their own, with every claim of
     * theirs that holds each page (the binding {@see userHoldsPageThroughAnyClaim()}
     * counts), whether another member holds an owner row on the page, and
     * whether it has a team (active members, or invites that can still be
     * accepted). At most two reads, whatever the number of pages.
     *
     * Read FAIL-CLOSED, and never a part of the answer: more than
     * REVOKE_ALL_MAX rows throw as well.
     *
     * @return array<int, array{title: string, claims: list<array{wallet_address: string, chain_id: int, claim_role: string, entity_type: string, verification_method: string}>, other_owner: bool, has_team: bool}> keyed by page id
     * @throws RepositoryReadFailure
     */
    public static function pagesHeldByTheirAuthorStrict(int $userId, int $now): array
    {
        if ($userId <= 0) {
            return [];
        }
        global $wpdb;
        $table       = self::table();
        $wallets     = \BCC\Core\DB\DB::table('wallet_links');
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');
        [$roleSql, $roleArgs] = self::roleCondition('cl.claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::ENTITY_CLAIM_ROLES);

        /** @var list<object{page_id: numeric-string, title: string, wallet_address: string, chain_id: numeric-string, claim_role: string, entity_type: string, verification_method: string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT p.ID AS page_id, p.post_title AS title, cl.wallet_address, cl.chain_id,
                    cl.claim_role, cl.entity_type, cl.verification_method
               FROM {$table} cl
               JOIN {$wpdb->posts} p ON p.post_author = cl.user_id
                AND p.post_type = 'peepso-page' AND p.post_status = 'publish'
              WHERE cl.user_id = %d AND cl.status = 'verified' AND {$roleSql}
                AND (
                     (cl.entity_type = 'validator' AND (
                          EXISTS (SELECT 1 FROM {$validators} v JOIN {$wallets} w ON w.id = v.wallet_link_id
                                   WHERE v.id = cl.entity_id AND w.post_id = p.ID)
                       OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm
                                   WHERE pm.meta_key = '_bcc_onchain_validator_id'
                                     AND pm.post_id = p.ID
                                     AND CAST(pm.meta_value AS UNSIGNED) = cl.entity_id)))
                  OR (cl.entity_type = 'collection' AND
                          EXISTS (SELECT 1 FROM {$collections} c JOIN {$wallets} w ON w.id = c.wallet_link_id
                                   WHERE c.id = cl.entity_id AND w.post_id = p.ID))
                )
              ORDER BY p.ID ASC, cl.id ASC LIMIT %d",
            ...[$userId, ...$roleArgs, self::REVOKE_ALL_MAX + 1]
        ), __FUNCTION__, true);
        if (count($rows) > self::REVOKE_ALL_MAX) {
            throw new RepositoryReadFailure(static::class, __FUNCTION__, 'more than ' . self::REVOKE_ALL_MAX . ' claims on pages');
        }

        $titles = [];
        $claims = [];
        foreach ($rows as $row) {
            $titles[(int) $row->page_id]   = (string) $row->title;
            $claims[(int) $row->page_id][] = [
                'wallet_address'      => (string) $row->wallet_address,
                'chain_id'            => (int) $row->chain_id,
                'claim_role'          => (string) $row->claim_role,
                'entity_type'         => (string) $row->entity_type,
                'verification_method' => (string) $row->verification_method,
            ];
        }
        if ($titles === []) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($titles), '%d'));
        [$roleSql, $roleArgs] = self::roleCondition('claim_role', \BCC\Trust\Onchain\Services\PageClaimRolePolicy::TEAM_ROLES);

        /** @var list<object{page_id: numeric-string, is_team: numeric-string}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT entity_id AS page_id, status <> 'verified' AS is_team FROM {$table}
              WHERE entity_type = 'page' AND entity_id IN ({$ph})
                AND ((status = 'verified' AND user_id <> %d AND claim_role IN ('operator', 'creator'))
                  OR ((status = 'active' OR (status = 'invited' AND invite_expires_at > %s)) AND {$roleSql}))
              GROUP BY entity_id, is_team",
            ...[...array_keys($titles), $userId, gmdate('Y-m-d H:i:s', $now), ...$roleArgs]
        ), __FUNCTION__, true);
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->page_id][(int) $row->is_team] = true;
        }

        $pages = [];
        foreach ($titles as $pageId => $title) {
            $pages[$pageId] = [
                'title'       => $title,
                'claims'      => $claims[$pageId],
                'other_owner' => isset($found[$pageId][0]),
                'has_team'    => isset($found[$pageId][1]),
            ];
        }

        return $pages;
    }

    /**
     * The user's row for an entity, locked FOR UPDATE, or null.
     *
     * @return object{id: numeric-string, status: string, claim_role: string, invite_expires_at: string|null}|null
     * @throws RepositoryReadFailure
     */
    private static function lockedUserRow(int $userId, string $entityType, int $entityId): ?object
    {
        global $wpdb;
        $table = self::table();

        /** @var list<object{id: numeric-string, status: string, claim_role: string, invite_expires_at: string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT id, status, claim_role, invite_expires_at FROM {$table}
              WHERE user_id = %d AND entity_type = %s AND entity_id = %d FOR UPDATE",
            $userId,
            $entityType,
            $entityId
        ), __FUNCTION__, true);

        return $rows[0] ?? null;
    }

    /**
     * Insert $set, or update the existing (non-verified) row with it.
     *
     * @param object{id: numeric-string, status: string, claim_role: string}|null $existing
     * @param array<string, int|string|null> $set
     * @return int the row id
     * @throws \RuntimeException on a failed write
     */
    private static function writeRow(?object $existing, array $set): int
    {
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';

        if ($existing === null) {
            $ok = $wpdb->insert($table, $set);
            if ($ok !== 1 || self::lastReadError() !== '') {
                throw new \RuntimeException('relationship claim insert failed: ' . (string) $wpdb->last_error);
            }
            return (int) $wpdb->insert_id;
        }

        unset($set['user_id'], $set['entity_type'], $set['entity_id'], $set['created_at']);
        $ok = $wpdb->update($table, $set, ['id' => (int) $existing->id, 'status' => (string) $existing->status]);
        if ($ok !== 1 || self::lastReadError() !== '') {
            throw new \RuntimeException('relationship claim update failed: ' . (string) $wpdb->last_error);
        }

        return (int) $existing->id;
    }

    /**
     * Pages bound to a claimed entity — the two legs of
     * ClaimService::isEntityBoundToPage, read FAIL-CLOSED.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    private static function boundPageIds(string $entityType, int $entityId): array
    {
        global $wpdb;
        $wallets = \BCC\Core\DB\DB::table('wallet_links');

        if ($entityType === 'validator') {
            $validators = \BCC\Core\DB\DB::table('onchain_validators');
            $sql = $wpdb->prepare(
                "SELECT w.post_id AS page_id
                   FROM {$validators} v
                   JOIN {$wallets} w ON w.id = v.wallet_link_id
                  WHERE v.id = %d AND w.post_id > 0
                 UNION
                 SELECT pm.post_id AS page_id
                   FROM {$wpdb->postmeta} pm
                  WHERE pm.meta_key = '_bcc_onchain_validator_id'
                    AND CAST(pm.meta_value AS UNSIGNED) = %d
                    AND pm.post_id > 0
                  LIMIT 32",
                $entityId,
                $entityId
            );
        } else {
            $collections = \BCC\Core\DB\DB::table('onchain_collections');
            $sql = $wpdb->prepare(
                "SELECT w.post_id AS page_id
                   FROM {$collections} c
                   JOIN {$wallets} w ON w.id = c.wallet_link_id
                  WHERE c.id = %d AND w.post_id > 0
                  LIMIT 32",
                $entityId
            );
        }

        /** @var list<object{page_id: numeric-string}> $rows */
        $rows = self::runRead($sql, __FUNCTION__, true);

        $out = [];
        foreach ($rows as $row) {
            $out[] = (int) $row->page_id;
        }
        return array_values(array_unique($out));
    }

    /**
     * The claim that keeps the user's page mirror when $endingClaimId ends,
     * or null when the page is lost. Only an OWNER claim keeps an owner's
     * mirror (a holder never holds a page); a holder's mirror may stay with
     * any claim, an owner one first.
     *
     * A claim on another wallet comes first: the claims a removed wallet
     * proved end one after the other, so the rest of them follow. Then the
     * oldest. Read FAIL-CLOSED and locked, so it cannot end underneath.
     *
     * @return object{wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, verified_by: numeric-string|null}|null
     * @throws RepositoryReadFailure
     */
    private static function claimLeftOnPage(int $userId, int $endingClaimId, int $pageId, string $endingRole, string $endingWallet): ?object
    {
        global $wpdb;
        $table = self::table();
        [$roleSql, $roleArgs] = self::roleCondition(
            'cl.claim_role',
            \BCC\Trust\Onchain\Services\PageClaimRolePolicy::isOwnerRole($endingRole)
                ? \BCC\Trust\Onchain\Services\PageClaimRolePolicy::OWNER_ROLES
                : \BCC\Trust\Onchain\Services\PageClaimRolePolicy::ENTITY_CLAIM_ROLES
        );

        /** @var list<object{wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, verified_by: numeric-string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT cl.wallet_address, cl.chain_id, cl.claim_role, cl.verified_at, cl.verification_method, cl.verified_by
               FROM {$table} cl
              WHERE cl.user_id = %d AND cl.id <> %d AND cl.status = 'verified' AND {$roleSql}
                AND " . self::boundToPageSql($pageId) . "
              ORDER BY (cl.claim_role = 'holder') ASC, (cl.wallet_address = %s) ASC, cl.id ASC
              LIMIT 1 FOR UPDATE",
            $userId,
            $endingClaimId,
            ...[...$roleArgs, $endingWallet]
        ), __FUNCTION__, true);

        return $rows[0] ?? null;
    }

    /**
     * Make a page mirror carry $claim: its wallet, chain, role and how it was
     * proven. The caller holds the row's lock.
     *
     * @param object{wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, verified_by: numeric-string|null} $claim
     * @throws \RuntimeException on a failed write
     */
    private static function pointMirrorAt(int $mirrorId, object $claim): void
    {
        global $wpdb;
        $wpdb->last_error = '';

        $ok = $wpdb->update(self::table(), [
            'wallet_address'      => $claim->wallet_address,
            'chain_id'            => (int) $claim->chain_id,
            'claim_role'          => $claim->claim_role,
            'verified_at'         => $claim->verified_at,
            'verification_method' => $claim->verification_method,
            'verified_by'         => $claim->verified_by === null ? null : (int) $claim->verified_by,
        ], ['id' => $mirrorId]);
        // 0 rows is fine: a second claim on the same wallet changes nothing.
        if ($ok === false || self::lastReadError() !== '') {
            throw new \RuntimeException('page mirror UPDATE failed: ' . (string) $wpdb->last_error);
        }
    }

    /**
     * F-334: does ANY user still hold a verified operator/creator claim bound
     * to this page — through the page's wallet link OR its placeholder
     * binding (`_bcc_onchain_validator_id`), the same rule revoke() uses? A
     * multi-chain page binds several validators, so another operator can still
     * hold it after one claim is revoked. Read FAIL-CLOSED: a caller about to
     * free a page must not read a failure as "nobody holds it".
     *
     * @throws RepositoryReadFailure
     */
    public static function anyPrimaryClaimBoundToPage(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }

        return self::verifiedClaimsBoundToPage(null, 0, $pageId) > 0;
    }

    /**
     * Verified validator/collection claims bound to $pageId (wallet-link leg,
     * or the placeholder postmeta leg for validators). With $userId, that
     * user's claims of any role except $exceptClaimId ($ownerRolesOnly: only
     * their operator/creator ones); without, any user's OPERATOR/CREATOR
     * claims (a holder never holds a page).
     *
     * @throws RepositoryReadFailure
     */
    private static function verifiedClaimsBoundToPage(?int $userId, int $exceptClaimId, int $pageId, bool $ownerRolesOnly = false): int
    {
        global $wpdb;
        $table = self::table();

        $ownerRoles = "cl.claim_role IN ('operator','creator')";
        $who = $userId !== null
            ? $wpdb->prepare('cl.user_id = %d AND cl.id <> %d', $userId, $exceptClaimId) . ($ownerRolesOnly ? " AND {$ownerRoles}" : '')
            : $ownerRoles;

        /** @var list<object{n: numeric-string}> $rows */
        $rows = self::runRead(
            "SELECT COUNT(*) AS n
               FROM {$table} cl
              WHERE {$who}
                AND cl.status = 'verified'
                AND " . self::boundToPageSql($pageId),
            __FUNCTION__,
            true
        );

        return (int) ($rows[0]->n ?? 0);
    }

    /**
     * SQL: is the claim `cl` bound to $pageId, by the wallet link of its
     * validator or collection, or by the page's validator placeholder?
     */
    private static function boundToPageSql(int $pageId): string
    {
        global $wpdb;
        $wallets     = \BCC\Core\DB\DB::table('wallet_links');
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');

        return $wpdb->prepare(
            "(
                     (cl.entity_type = 'validator' AND (
                          EXISTS (SELECT 1 FROM {$validators} v JOIN {$wallets} w ON w.id = v.wallet_link_id
                                   WHERE v.id = cl.entity_id AND w.post_id = %d)
                       OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm
                                   WHERE pm.meta_key = '_bcc_onchain_validator_id'
                                     AND pm.post_id = %d
                                     AND CAST(pm.meta_value AS UNSIGNED) = cl.entity_id)))
                  OR (cl.entity_type = 'collection' AND
                          EXISTS (SELECT 1 FROM {$collections} c JOIN {$wallets} w ON w.id = c.wallet_link_id
                                   WHERE c.id = cl.entity_id AND w.post_id = %d))
                )",
            $pageId,
            $pageId,
            $pageId
        );
    }

    /**
     * F-14 PR B2: the re-verify sweep's keyset read — verified validator and
     * collection claims after a cursor, with what the sweep needs to decide
     * each one. FAIL-CLOSED (runRead): a DB error throws instead of reading
     * as "no more claims".
     *
     * The entity rows are LEFT JOINed, so an absent `entity_row_id` on a row
     * that WAS returned is a definite "the validator/collection row is gone"
     * — unlike ValidatorRepository::getByIdWithChain(), which reads a DB
     * error as null too.
     *
     * @return list<object{id: numeric-string, user_id: numeric-string, entity_type: string, entity_id: numeric-string, wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, entity_row_id: numeric-string|null, operator_address: string|null, vote_account: string|null, contract_address: string|null, entity_name: string|null, chain_slug: string|null, chain_type: string|null}>
     * @throws RepositoryReadFailure
     */
    public static function listVerifiedEntityClaimsAfter(int $afterId, int $limit): array
    {
        global $wpdb;
        $table       = self::table();
        $validators  = \BCC\Core\DB\DB::table('onchain_validators');
        $collections = \BCC\Core\DB\DB::table('onchain_collections');
        $chains      = \BCC\Core\DB\DB::table('chains');

        /** @var list<object{id: numeric-string, user_id: numeric-string, entity_type: string, entity_id: numeric-string, wallet_address: string, chain_id: numeric-string, claim_role: string, verified_at: string|null, verification_method: string, entity_row_id: numeric-string|null, operator_address: string|null, vote_account: string|null, contract_address: string|null, entity_name: string|null, chain_slug: string|null, chain_type: string|null}> $rows */
        $rows = self::runRead($wpdb->prepare(
            "SELECT cl.id, cl.user_id, cl.entity_type, cl.entity_id, cl.wallet_address, cl.chain_id, cl.claim_role,
                    cl.verified_at, cl.verification_method,
                    COALESCE(v.id, c.id)                 AS entity_row_id,
                    v.operator_address                   AS operator_address,
                    v.vote_account                       AS vote_account,
                    c.contract_address                   AS contract_address,
                    COALESCE(v.moniker, c.collection_name) AS entity_name,
                    ch.slug                              AS chain_slug,
                    ch.chain_type                        AS chain_type
               FROM {$table} cl
               LEFT JOIN {$validators}  v ON cl.entity_type = 'validator'  AND v.id = cl.entity_id
               LEFT JOIN {$collections} c ON cl.entity_type = 'collection' AND c.id = cl.entity_id
               LEFT JOIN {$chains}     ch ON ch.id = COALESCE(v.chain_id, c.chain_id)
              WHERE cl.id > %d
                AND cl.status = 'verified'
                AND cl.entity_type IN ('validator', 'collection')
              ORDER BY cl.id ASC
              LIMIT %d",
            max(0, $afterId),
            max(1, $limit)
        ), __FUNCTION__, true);

        return $rows;
    }
}
