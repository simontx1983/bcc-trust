<?php
/**
 * Admin "Verify Collections" page.
 *
 * Reviews collections from existing discovery feeds. Approve records
 * verification and explicit intent, then creates the holder community.
 * Hide retains the collection for later review and withdraws pending intent.
 * Verification by itself never creates a community.
 *
 * @package BCC\Trust\Onchain\Admin
 */

namespace BCC\Trust\Onchain\Admin;

use BCC\Trust\Core\Admin\AdminMenus;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Onchain\OnchainPlugin;
// ── S4: SIX IMPORTS WENT WITH THE SCANNER PANELS ────────────────────────
//
// CosmwasmScannerPanel, DiscoveryScanPanel, DiscoveryReadiness,
// CosmwasmContractRepository, CosmwasmCodeFamilyRepository and
// CosmwasmDiscoveryHealthSnapshot were all reachable only from the two
// withdrawn panels and the data gathering that fed them. This page no longer
// names the scanner in executable code at all.
use BCC\Trust\Onchain\Factories\FetcherFactory;
use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\NftSpamContractRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Services\CollectionDemandService;
use BCC\Trust\Onchain\Services\CollectionStateClassifier;
use BCC\Trust\Onchain\Services\CommunityRequestService;
use BCC\Trust\Onchain\Services\GatedGroupProvisioningService;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Onchain\ValueObjects\ChainDescriptionState;
use BCC\Trust\Onchain\ValueObjects\ProvisioningFailureCode;
use BCC\Trust\Onchain\ValueObjects\ProvisioningState;

if (!defined('ABSPATH')) {
    exit;
}

final class VerifyCollectionsPage
{
    public const PAGE_SLUG  = 'bcc-verify-collections';

    /*
     * `bcc_verify_collections_nonce` / `_bcc_vc_nonce` USED TO LIVE HERE.
     *
     * One nonce action authorised fourteen different operations, from a
     * read-only CW-721 probe to a hard delete to a chain-wide backfill.
     * VC-A, VC-B1, VC-B2 and VC-B3b moved every one of those onto its own
     * admin-post route with its own action-scoped nonce, and VC-B3b removed
     * the last thing that verified the shared token. The constants are gone
     * with it — leaving them would let a future control reach for a
     * ready-made nonce whose whole history is excessive authority.
     *
     * The string is still named in the test suite, only ever as the token a
     * route must REFUSE.
     */

    /**
     * Separate nonce for the inline AJAX actions (instant verify toggle,
     * per-row community create). Kept distinct from the form-POST nonce
     * so the two flows don't interfere — mirrors ChainsPage's pattern.
     */
    public const AJAX_NONCE_KEY    = 'bcc_vc_ajax_nonce';
    public const AJAX_ACTION_TOGGLE  = 'bcc_vc_toggle_verified';
    public const AJAX_ACTION_PROVISION = 'bcc_vc_provision_one';

    /**
     * VC-A admin-post routes (batch: Verify Collections handler hardening).
     *
     * Each of these was previously an action BRANCH inside handlePost(),
     * reached after ONE `bcc_verify_collections_nonce` check that covered
     * fourteen different operations — so a nonce minted by the read-only
     * "Test CW-721" button also authorised a hard delete. Each is now its
     * own admin-post route with its own nonce action, and the per-row ones
     * bind that nonce to the collection id as well.
     *
     * The nonce action string IS the route name (per-target routes append
     * `_<collectionId>`), so a route can never verify a nonce minted for a
     * different operation.
     */
    public const ACTION_SAVE       = 'bcc_vc_save';
    public const ACTION_PROVISION  = 'bcc_vc_provision';
    public const ACTION_DELETE     = 'bcc_vc_delete';
    public const ACTION_TESTQUERY  = 'bcc_vc_testquery';

    /**
     * PR 6 per-row community intent.
     *
     * Request and Withdraw are two routes for the same reason Hide and
     * Unhide are: a single "toggle" decides its direction from the state the
     * page had at RENDER time, so a stale tab or a double-submit applies the
     * opposite of what the operator is looking at. Here that would mean
     * withdrawing a request by clicking a button labelled "Request".
     *
     * RETRY of a failed provisioning is ACTION_REQUEST_COMMUNITY, not a third
     * route — `failed -> requested` is the same transition with the same
     * guards, and a second mutation path is a second place for those guards
     * to drift.
     */
    public const ACTION_REQUEST_COMMUNITY  = 'bcc_vc_request_community';
    public const ACTION_WITHDRAW_REQUEST   = 'bcc_vc_withdraw_request';

    /**
     * RETIRED in PR 6: `bcc_vc_add_collection` and `bcc_vc_add_cosmos`.
     *
     * They were two divergent manual-intake forms on this page — one over
     * every active chain with NO on-chain validation for EVM or Solana, one
     * cosmos-only that always validated; one writing `source='manual'` via
     * `addManual()`, the other writing a discovery-sourced row via
     * `bulkUpsert()` so the "Manual" badge never appeared. Both are replaced
     * by ONE chain-locked entry point in the NFT Discovery control plane
     * ({@see \BCC\Trust\Onchain\Admin\NftDiscoveryPage}). Neither action is
     * registered any more, so a stale bookmark or replayed form POST reaches
     * no handler at all.
     */

    /**
     * VC-B1 admin-post routes: per-row Hide / Unhide.
     *
     * Hide and Unhide are DELIBERATELY two routes rather than one "toggle",
     * for the same reason the CosmWasm discovery control is two actions: a
     * toggle decides its direction from the state the page had at RENDER
     * time, so a stale tab or a double-submit silently applies the opposite
     * of what the operator is looking at. Here that would mean un-hiding a
     * scam contract by clicking a button labelled "Hide".
     *
     * Two routes also make the nonce meaningful. Because the nonce action is
     * `<route>_<collectionId>`, a Hide nonce for collection 7 cannot drive
     * Unhide on 7, Hide on 8, any VC-A route, or any remaining `cw_*` branch.
     */
    public const ACTION_HIDE   = 'bcc_vc_hide';
    public const ACTION_UNHIDE = 'bcc_vc_unhide';

    /**
     * PR E — NFT Collection Description review.
     *
     * ⚠ THIS IS THE MISSING REVIEW CONTROL. `importChainDescription()` writes
     * a description as `pending` and `setChainDescriptionState()` can move it
     * out of review, but until PR E **nothing in production called the
     * latter** — so an imported description could be stored and could never be
     * reviewed. A review state with no reviewer is a queue that only fills up.
     *
     * ── ⚠⚠⚠ APPROVAL DOES NOT PUBLISH ANYTHING (DECISION 17, settled) ───
     * "Approved" is a REVIEW OUTCOME, not publication. During scanner
     * retirement the NFT Collection Description is **stored and reviewed, not
     * published**: it gets no public REST field, no view-model field, and no
     * place in any picker, stance panel or Hall preview. **The admin review
     * interface is the reader.**
     *
     * `findApprovedChainDescription()` therefore has no public production
     * consumer ON PURPOSE. Public display waits for a dedicated
     * collection-detail surface where the text can be attributed to the
     * project or on-chain provider and carry a clear statement that BCC does
     * not endorse it. The plan is explicit that a public reader is not to be
     * built merely to stop the field looking unused.
     *
     * ⚠⚠ THIS IS NOT THE COMMUNITY DESCRIPTION, and never becomes one. That
     * text is BCC's own voice and belongs to PR G; nothing here writes a
     * PeepSo group description.
     */
    public const ACTION_DESC_APPROVE = 'bcc_vc_desc_approve';
    public const ACTION_DESC_REJECT  = 'bcc_vc_desc_reject';

    /** Audit actions for the description review decision. */
    public const AUDIT_DESC_APPROVED = 'admin_vc_chain_description_approved';
    public const AUDIT_DESC_REJECTED = 'admin_vc_chain_description_rejected';

    /**
     * Maximum collection ids accepted from one bulk-save submission.
     *
     * Not an arbitrary limit: listForAdminVerification() is called with a
     * per-page of 50, so 50 is exactly how many `known[]` checkboxes one
     * rendered page can legitimately submit. An oversized payload is
     * REJECTED rather than truncated — silently dropping ids would leave
     * the operator believing rows were saved that were not.
     */
    public const MAX_BULK_IDS = 50;

    /**
     * F-313 (M11): the description-review closure's "nothing was pending"
     * result. A non-false value, so TransactionManager commits the no-op
     * instead of throwing.
     */
    private const DESC_NOT_PENDING = 'not_pending';

    /** Operator-scoped, short-lived carrier for PRG result notices. */
    private const NOTICE_TRANSIENT_PREFIX = 'bcc_vc_notices_';
    private const NOTICE_TTL              = 60;

    /**
     * Chain slugs surfaced as quick-filter pills above the dropdown.
     * Pills only render if the slug also appears in the active chains
     * registry — a missing/disabled chain silently drops its pill
     * rather than producing a broken link.
     *
     * Filterable via `bcc_verify_collections_pill_chains` for future
     * tuning without code changes.
     *
     * @var list<string>
     */
    private const PILL_CHAIN_SLUGS = ['ethereum', 'solana', 'cosmos'];

    /**
     * Column count of the verification table.
     *
     * The CosmWasm candidate detail renders as a full-width sub-row under
     * its collection, so it needs the same colspan the "no rows" cell
     * uses. Naming it once stops the two drifting apart the next time a
     * column is added.
     */
    /**
     * Data columns in the review table, for the "no rows" cell's colspan.
     * ⚠ Bumped 12 → 13 by the Metadata column. The new column sits AFTER
     * Community deliberately: inserting it earlier would shift the column
     * index that VerifyCollectionsCommunityCellPrefetchTest pins, and an
     * off-by-one there reads as "the community cell is empty".
     */
    private const TABLE_COLSPAN = 13;

    /*
     * FORCE_RETRY_LIMIT, ADMIN_BACKFILL_REQUESTS and ADMIN_BACKFILL_SECONDS
     * moved to ChainsPage in VC-B3b, together with the four scanner controls
     * that were the only things reading them. Their reasoning moved with
     * them — a bound documented next to a page that can no longer apply it
     * is worse than no comment at all.
     */

    public static function register_page(): void
    {
        // Landing page of the "BCC On-Chain" top-level menu (registered
        // in AdminMenus). Page slug unchanged.
        add_submenu_page(
            AdminMenus::ONCHAIN,
            'Verify Collections',
            'Verify Collections',
            'manage_options',
            self::PAGE_SLUG,
            [__CLASS__, 'render_page']
        );
    }

    /**
     * Register the inline AJAX handlers. Called from the plugin
     * bootstrap alongside ChainsPage::register_ajax().
     */
    /**
     * Resolve every community cell on the page in a BOUNDED number of
     * reads, independent of how many rows are rendered.
     *
     * ── WHAT THIS REPLACED ──────────────────────────────────────────────
     * The render loop used to call, per row with a community:
     *   1. `GatedGroupRepository::findGroupForCollection()`  — 1 query, and
     *      internally a `ChainRepository::getById()` per row as well
     *   2. `PeepSoGroupRepository::countGroupMembers()`      — 1 query
     *   3. `get_permalink()`                                 — 1 post read
     *
     * At the 100-row page size that is up to ~300 reads for one screen. The
     * comment above the loop claimed the N+1 was "gone" because PR 6
     * projected community EXISTENCE; these three were not existence and
     * were not projected.
     *
     * ── WHAT IT DOES INSTEAD — THREE READS, NOT THREE PER ROW ───────────
     *   1. `findGroupsForCollections()` — ONE query for every
     *      (chain, contract) pair, using the SAME canonicalisation and the
     *      SAME `utf8mb4_bin` comparison as the single lookup, so identity
     *      behaviour is unchanged. Chain families are resolved once per
     *      DISTINCT chain inside it.
     *   2. `PeepSoGroupRepository::findManyByIds()` — ONE query returning
     *      `member_count` per group. ⚠ Reused rather than written: it
     *      already aggregates `COUNT(gm.gm_id)` under the identical
     *      `gm_user_status LIKE` filter that `countGroupMembers()` uses, so
     *      the number displayed is the same number. Writing a second
     *      counter would have been a §11 duplicate AND a chance for the two
     *      to disagree.
     *   3. `_prime_post_caches()` — ONE query, so the `get_permalink()`
     *      calls still in the loop are cache hits rather than post reads.
     *      Same precedent as `CardsSearchEndpoint` and
     *      `EndorsementService`.
     *
     * ⚠ A read failure yields an empty map, and the loop then renders
     * "community present, identity unresolved" — exactly what a single
     * failed lookup already produced. It never renders "no community" for a
     * row that has one.
     *
     * @param list<object> $rows the FINAL page of rows, after any re-rank
     * @return array{0: array<int,int>, 1: array<int,int>}
     *         [collection row id => group post id, group post id => member count]
     */
    private static function prefetch_community_cells(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if ((int) ($row->has_community ?? 0) !== 1) {
                continue;
            }
            $rowId = (int) ($row->id ?? 0);
            if ($rowId <= 0) {
                continue;
            }
            // Same value the per-row lookup passed: the canonical identifier
            // when present, else the contract address.
            $pairs[$rowId] = [
                'chain_id' => (int) ($row->chain_id ?? 0),
                'contract' => (string) ($row->canonical_identifier ?? $row->contract_address ?? ''),
            ];
        }

        if ($pairs === []) {
            return [[], []];
        }

        $groupIds = GatedGroupRepository::findGroupsForCollections($pairs);
        if ($groupIds === []) {
            return [[], []];
        }

        $distinctGroupIds = array_values(array_unique(array_map('intval', $groupIds)));

        $counts = [];
        foreach (PeepSoGroupRepository::findManyByIds($distinctGroupIds) as $groupId => $group) {
            $counts[(int) $groupId] = (int) ($group->member_count ?? 0);
        }

        // Prime the post cache so the loop's get_permalink() calls do not
        // each read a post. `false, false` — neither terms nor meta are
        // needed for a permalink.
        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($distinctGroupIds, false, false);
        }

        return [$groupIds, $counts];
    }

    public static function register_ajax(): void
    {
        add_action('wp_ajax_' . self::AJAX_ACTION_TOGGLE, [__CLASS__, 'ajax_toggle_verified']);
        add_action('wp_ajax_' . self::AJAX_ACTION_PROVISION, [__CLASS__, 'ajax_provision_one']);
    }

    /**
     * Register the VC-A admin-post routes.
     *
     * These replace six action branches that previously posted back to the
     * rendering page, where a browser refresh re-submitted them. Each now
     * ends in a redirect (PRG), so a reload re-issues an inert GET.
     */
    public static function register_actions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE,       [__CLASS__, 'handleSavePost']);
        add_action('admin_post_' . self::ACTION_PROVISION,  [__CLASS__, 'handleProvisionPost']);
        add_action('admin_post_' . self::ACTION_DELETE,     [__CLASS__, 'handleDeletePost']);
        add_action('admin_post_' . self::ACTION_TESTQUERY,  [__CLASS__, 'handleTestQueryPost']);

        // VC-B1.
        add_action('admin_post_' . self::ACTION_HIDE,       [__CLASS__, 'handleHidePost']);
        add_action('admin_post_' . self::ACTION_UNHIDE,     [__CLASS__, 'handleUnhidePost']);

        // PR 6 community intent.
        add_action('admin_post_' . self::ACTION_REQUEST_COMMUNITY, [__CLASS__, 'handleRequestCommunityPost']);
        add_action('admin_post_' . self::ACTION_WITHDRAW_REQUEST,  [__CLASS__, 'handleWithdrawRequestPost']);

        // PR E — NFT Collection Description review. Registered
        // unconditionally: this reviews provider-authored text on a manually
        // added collection and has nothing to do with the frozen scanner.
        add_action('admin_post_' . self::ACTION_DESC_APPROVE, [__CLASS__, 'handleDescriptionApprovePost']);
        add_action('admin_post_' . self::ACTION_DESC_REJECT,  [__CLASS__, 'handleDescriptionRejectPost']);

        // NOT registered, deliberately: ACTION_ADD / ACTION_ADD_COSMOS. See
        // the constant block above — Add Collection now lives in one
        // chain-locked form on the NFT Discovery page.
    }

    // ────────────────────────────────────────────────────────────────────
    // VC-A admin-post handlers
    //
    // Ordering in every one of them is: capability → input shape →
    // scoped nonce → authoritative lookup → mutation. No repository,
    // provider or PeepSo work happens before CSRF validation.
    //
    // Each delegates the actual domain work to the SAME private handler
    // the page used before, so verification semantics, collection
    // creation, delete protection and provisioning behaviour are
    // unchanged — only the request boundary moved.
    // ────────────────────────────────────────────────────────────────────

    public static function handleSavePost(): void
    {
        AdminActionSupport::requireCapability();
        // PR 6: every mutation route this PR retains or adds enforces POST.
        // admin-post.php dispatches on $_REQUEST['action'] and
        // check_admin_referer() reads $_REQUEST['_wpnonce'], so without this
        // the route is reachable by GET with a valid nonce — which makes it
        // reachable from an <img> tag.
        AdminActionSupport::requirePost();
        AdminActionSupport::requireNonce(self::ACTION_SAVE, '_vc_save_nonce');

        self::finish(self::handleSave(), 'save');
    }

    /**
     * Create holder communities for collections that are ALREADY verified
     * in the database.
     *
     * This deliberately no longer calls handleSave() first. The button
     * used to persist every checkbox on the page as a hidden side effect,
     * so "Create Communities" quietly did "Save Verification Changes"'s
     * job — an operator who ticked a box to look at it, then clicked
     * Create Communities, silently committed that tick. Provisioning now
     * reads persisted state only; unsaved ticks are ignored and revert
     * visibly on the redirect, and the button copy says so.
     */
    public static function handleProvisionPost(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();
        AdminActionSupport::requireNonce(self::ACTION_PROVISION, '_vc_provision_nonce');

        self::finish(self::handleProvision(), 'provision');
    }

    /**
     * Approve a collection and immediately create its holder community.
     *
     * Also the RETRY path for a failed provisioning — same route, same
     * nonce, same guards.
     */
    public static function handleRequestCommunityPost(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        // Shape first: the nonce action is derived from the id, so it must be
        // read before the nonce can be checked. Nothing touches the database
        // until the nonce has proven the request authentic.
        $collectionId = self::requireCollectionIdShape();
        AdminActionSupport::requireNonce(self::ACTION_REQUEST_COMMUNITY . '_' . $collectionId);

        try {
            $notices = self::approveCommunity($collectionId);
        } catch (\Throwable $e) {
            $ref = AdminActionSupport::failure($e, 'admin_vc_approval_failed', 'collection', $collectionId);
            $notices = [['type' => 'error', 'message' => AdminActionSupport::failureMessage($ref)]];
        }
        self::finish($notices, 'approve');
    }

    /** Withdraw a PENDING request. Never touches a provisioned community. */
    public static function handleWithdrawRequestPost(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        $collectionId = self::requireCollectionIdShape();
        AdminActionSupport::requireNonce(self::ACTION_WITHDRAW_REQUEST . '_' . $collectionId);

        self::finish(self::withdrawCommunityRequest($collectionId), 'withdraw');
    }

    public static function handleDeletePost(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        // Shape first — the nonce action is derived from this id, so it has
        // to be read before the nonce can be checked. Nothing touches the
        // database until the nonce has proven the request authentic.
        $collectionId = self::requireCollectionIdShape();
        AdminActionSupport::requireNonce(self::ACTION_DELETE . '_' . $collectionId);

        self::finish(self::handleDeleteCollection($collectionId), 'delete');
    }

    /**
     * Read-only CW-721 probe.
     *
     * Kept as POST + PRG rather than converted to AJAX: it makes an
     * outbound Cosmos LCD request, so replay resistance matters more than
     * avoiding a page reload — under the old inline-POST shape a refresh
     * re-issued the LCD call. The result is carried across the redirect in
     * the same short-lived operator-scoped transient the other actions use,
     * so the probe runs exactly once per click.
     */
    public static function handleTestQueryPost(): void
    {
        AdminActionSupport::requireCapability();

        // ⚠ The docblock below has always said this route is "kept as POST +
        // PRG rather than converted to AJAX" BECAUSE it makes an outbound
        // Cosmos LCD request and replay resistance matters. It never enforced
        // that, so a GET carrying a valid nonce reached the provider — and a
        // nonce that leaked through a referrer header, browser history or a
        // server log became a replayable outbound request against somebody
        // else's endpoint, one per `<img>` tag render.
        //
        // Read-only is not the same as free: the cost and the rate limit are
        // the chain's, not ours. Checked before the id shape so a GET is
        // refused on its METHOD (405) rather than on its arguments.
        AdminActionSupport::requirePost();

        $collectionId = self::requireCollectionIdShape();
        AdminActionSupport::requireNonce(self::ACTION_TESTQUERY . '_' . $collectionId);

        // FAILURE POLICY (read-only probe), two cases, deliberately different:
        //
        //  1. An expected negative result — wrong chain type, contract is not
        //     a CW-721, LCD returns an error shape. handleTestQuery() returns
        //     a notice; technical detail goes to the provider path's own log.
        //     NO durable audit row: nothing changed, and recording that an
        //     operator looked at something is noise.
        //
        //  2. An UNEXPECTED exception escaping the probe. That is not a
        //     verdict about the contract, it is a fault in our code or
        //     transport, and it must be traceable. AdminActionSupport::
        //     failure() is the one path that mints a correlation ID, and it
        //     writes a durable row as part of that contract — so rather than
        //     leave an unnamed event outside the vocabulary, the event is
        //     named `admin_vc_testquery_failed` and declared with the rest.
        //     Read-only or not, an authorized operation that crashed is worth
        //     one row.
        try {
            $notices = self::handleTestQuery($collectionId);
        } catch (\Throwable $e) {
            $ref = AdminActionSupport::failure(
                $e,
                'admin_vc_testquery_failed',
                'collection',
                $collectionId
            );
            $notices = [[
                'type'    => 'error',
                'message' => AdminActionSupport::failureMessage($ref),
            ]];
        }

        self::finish($notices, 'testquery');
    }

    // ────────────────────────────────────────────────────────────────────
    // VC-B1 admin-post handlers: Hide / Unhide
    // ────────────────────────────────────────────────────────────────────

    /**
     * Mark an imported NFT Collection Description as reviewed and accepted.
     *
     * ⚠ NOT a publication step. Per DECISION 17 the text is stored and
     * reviewed but not published during scanner retirement; the admin review
     * screen is its only reader. Approving one here writes nothing to any
     * group, any REST payload or any view-model.
     */
    public static function handleDescriptionApprovePost(): void
    {
        self::handleDescriptionReview(true);
    }

    /** Reject an imported NFT Collection Description. */
    public static function handleDescriptionRejectPost(): void
    {
        self::handleDescriptionReview(false);
    }

    /**
     * The shared review path.
     *
     * Same guard shape as the hide/unhide toggle: capability, POST, an id of
     * the right shape, and a per-row nonce bound to BOTH the route and the id,
     * so a nonce minted for one collection cannot approve another's text.
     *
     * The transition is a compare-and-swap from `pending`
     * ({@see CollectionRepository::setChainDescriptionState()}), so two
     * administrators reviewing the same row concurrently cannot both succeed —
     * the loser matches zero rows and is reported as not applied.
     */
    private static function handleDescriptionReview(bool $approve): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        $collectionId = self::requireCollectionIdShape();
        $route        = $approve ? self::ACTION_DESC_APPROVE : self::ACTION_DESC_REJECT;

        AdminActionSupport::requireNonce($route . '_' . $collectionId);

        $target = $approve
            ? ChainDescriptionState::APPROVED
            : ChainDescriptionState::REJECTED;

        try {
            // ⚠⚠⚠ THE TRANSITION AND ITS AUDIT ARE ONE UNIT.
            // Before this, the state was changed and THEN the audit written —
            // so a failed audit left the description approved or rejected with
            // no record of who decided it or when. An unattributable review
            // decision is exactly what the checked-audit contract exists to
            // prevent, and the same contract already governs manual intake.
            //
            // Throwing inside the transaction rolls the state change back, so
            // the description stays `pending` and can be reviewed again.
            $applied = TransactionManager::run(function () use ($collectionId, $target, $approve) {
                // ⚠ FROM `pending`, ALWAYS. A description may only move out of
                // review — never straight from `none`, which would decide text
                // nobody looked at. Compare-and-swap, so two administrators
                // acting at once cannot both win.
                $moved = CollectionRepository::setChainDescriptionState(
                    $collectionId,
                    ChainDescriptionState::PENDING,
                    $target
                );

                if (!$moved) {
                    // An EXPECTED negative: nothing pending, or somebody else
                    // reviewed it first. Not an error, and nothing to roll
                    // back — return without writing an audit row, because a
                    // record saying a decision happened would be
                    // indistinguishable later from one that did.
                    //
                    // ⚠ F-313 (M11): NOT `false`. TransactionManager reads a
                    // `false` return as "roll back" and THROWS, so the catch
                    // below showed "The operation failed" and wrote a durable
                    // *_failed audit row for an ordinary stale tab. Nothing
                    // was written here, so committing is a no-op.
                    return self::DESC_NOT_PENDING;
                }

                $auditId = AuditLogger::logChecked(
                    $approve ? self::AUDIT_DESC_APPROVED : self::AUDIT_DESC_REJECTED,
                    $collectionId,
                    [
                        'collection_id' => $collectionId,
                        'from_state'    => ChainDescriptionState::PENDING,
                        'to_state'      => $target,
                    ],
                    'collection',
                    get_current_user_id()
                );

                if ($auditId === null) {
                    throw new \RuntimeException(
                        'checked audit write failed; rolling back the description state change'
                    );
                }

                return true;
            });

            if ($applied === self::DESC_NOT_PENDING) {
                $notices = [[
                    'type'    => 'warning',
                    'message' => 'No pending description was found for that collection, so nothing changed. '
                        . 'It may already have been reviewed.',
                ]];
            } else {
                $notices = [[
                    'type'    => 'success',
                    'message' => $approve
                        // ⚠ "Approved" is a REVIEW OUTCOME, not publication.
                        // DECISION 17 keeps the NFT Collection Description
                        // stored and reviewed but NOT published during scanner
                        // retirement: no REST field, no picker, no stance
                        // panel, no Hall preview, no group description. The
                        // admin review screen is the only reader.
                        ? 'Description approved. It stays on the admin review screen and is not published anywhere '
                            . 'yet (DECISION 17). It is never used as a community description.'
                        : 'Description rejected. It stays stored for reference and is not shown.',
                ]];
            }
        } catch (\Throwable $e) {
            $ref = AdminActionSupport::failure(
                $e,
                $approve ? self::AUDIT_DESC_APPROVED . '_failed' : self::AUDIT_DESC_REJECTED . '_failed',
                'collection',
                $collectionId
            );
            $notices = [[
                'type'    => 'error',
                'message' => AdminActionSupport::failureMessage($ref),
            ]];
        }

        self::finish($notices, $approve ? 'desc_approve' : 'desc_reject');
    }

    public static function handleHidePost(): void
    {
        self::handleHideRequest(true);
    }

    public static function handleUnhidePost(): void
    {
        self::handleHideRequest(false);
    }

    /**
     * Shared request boundary for both directions.
     *
     * One method, not two copies: the ONLY thing that differs between Hide
     * and Unhide at the boundary is which route name the nonce is bound to,
     * and duplicating the gate order is how one copy later drifts out of
     * step with the other.
     *
     * Order is capability → method → id shape → scoped nonce → domain work.
     * The id is read before the nonce because the nonce action is derived
     * from it, but nothing touches a repository until the nonce has proven
     * the request authentic, and the shape check deliberately does no
     * lookup — an unauthenticated request must not be able to probe which
     * collection ids exist.
     */
    private static function handleHideRequest(bool $hide): never
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        $collectionId = self::requireCollectionIdShape();
        $route        = $hide ? self::ACTION_HIDE : self::ACTION_UNHIDE;

        AdminActionSupport::requireNonce($route . '_' . $collectionId);

        // FAILURE POLICY, matching the VC-A Test CW-721 rule:
        //
        //  - an EXPECTED negative (unknown collection, id mismatch, the rule
        //    write reporting failure) returns an operator notice and writes
        //    NO durable row. Nothing changed, and a row saying so would be
        //    indistinguishable later from a change that did happen.
        //
        //  - an UNEXPECTED exception is a fault in our code or transport,
        //    not a verdict about the collection. It routes through
        //    AdminActionSupport::failure(), which is the one path that mints
        //    a correlation ID and writes a durable row as part of that
        //    contract — so the event is named rather than left anonymous.
        try {
            $notices = self::handleHideToggle($collectionId, $hide);
        } catch (\Throwable $e) {
            $ref = AdminActionSupport::failure(
                $e,
                self::hideFailedAction($hide),
                'collection',
                $collectionId
            );
            $notices = [[
                'type'    => 'error',
                'message' => AdminActionSupport::failureMessage($ref),
            ]];
        }

        self::finish($notices, $hide ? 'hide' : 'unhide');
    }

    /**
     * The per-row VC-A forms (Remove, Test CW-721).
     *
     * Public so the wiring can be asserted structurally: the buttons that
     * drive these live inside the big verification form and reach them via
     * the HTML5 `form=` attribute, which only works if every id here is
     * unique and matches exactly one button.
     *
     * @param list<int>          $rowIds
     * @param array<int, bool>   $hiddenById  row id => is currently hidden
     * @param array<int, string> $intentById  row id => provisioning state
     */
    public static function renderRowActionForms(
        array $rowIds,
        int $page,
        string $chain,
        string $tokenStandard,
        string $tab,
        array $hiddenById = [],
        array $intentById = []
    ): void {
        foreach ($rowIds as $rowId) {
            $rowId = (int) $rowId;
            if ($rowId <= 0) {
                continue;
            }

            // VC-B1: exactly ONE of the two directions is emitted per row —
            // the one the row is not already in. Rendering both would put a
            // live Unhide form on a visible collection, and the whole point
            // of splitting the routes is that a direction is never implied.
            $isHidden   = (bool) ($hiddenById[$rowId] ?? false);
            $hideRoute  = $isHidden ? self::ACTION_UNHIDE : self::ACTION_HIDE;
            $hideFormId = self::hideFormId($rowId, $isHidden);
            ?>
            <form id="<?php echo esc_attr($hideFormId); ?>" method="post"
                  action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="<?php echo esc_attr($hideRoute); ?>">
                <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                <?php wp_nonce_field($hideRoute . '_' . $rowId); ?>
                <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
            </form><?php ?>
            <form id="vc-a-del-<?php echo $rowId; ?>" method="post"
                  action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_DELETE); ?>">
                <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                <?php wp_nonce_field(self::ACTION_DELETE . '_' . $rowId); ?>
                <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
            </form>
            <form id="vc-a-test-<?php echo $rowId; ?>" method="post"
                  action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_TESTQUERY); ?>">
                <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                <?php wp_nonce_field(self::ACTION_TESTQUERY . '_' . $rowId); ?>
                <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
            </form>
            <?php
            // PR 6 community intent. Exactly ONE direction is rendered per
            // row — the one the row is not already in — for the same reason
            // Hide/Unhide are two routes: a toggle decides its direction from
            // the state the page had at RENDER time, so a stale tab would
            // withdraw a request through a button labelled "Request".
            //
            // `provisioned` renders NEITHER: there is nothing to request and
            // nothing an operator may withdraw. That is not a rendering
            // nicety — `withdraw` refuses `provisioned` at the service and at
            // the repository too, so this is the third independent place the
            // same rule holds.
            $intent = (string) ($intentById[$rowId] ?? ProvisioningState::NONE);
            if ($intent === ProvisioningState::NONE || $intent === ProvisioningState::FAILED) {
                $intentRoute = self::ACTION_REQUEST_COMMUNITY;
            } elseif ($intent === ProvisioningState::REQUESTED) {
                $intentRoute = self::ACTION_WITHDRAW_REQUEST;
            } else {
                $intentRoute = '';
            }

            if ($intentRoute !== ''):
            ?>
            <form id="vc-intent-<?php echo $rowId; ?>" method="post"
                  action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="<?php echo esc_attr($intentRoute); ?>">
                <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                <?php wp_nonce_field($intentRoute . '_' . $rowId); ?>
                <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
            </form>
            <?php
            endif;
            if ($intent === ProvisioningState::REQUESTED
                || ($intent === ProvisioningState::PROVISIONED && $isHidden)):
            ?>
            <form id="vc-approve-<?php echo $rowId; ?>" method="post"
                  action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_REQUEST_COMMUNITY); ?>">
                <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                <?php wp_nonce_field(self::ACTION_REQUEST_COMMUNITY . '_' . $rowId); ?>
                <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
            </form>
            <?php endif;
        }
    }

    /**
     * The per-row community-intent button, as it appears inside the big form.
     *
     * A visible provisioned row has no creation action. A hidden one may
     * be approved again to restore the existing community without duplication.
     */
    public static function renderIntentButton(int $rowId, string $intent, bool $hidden = false): void
    {
        switch ($intent) {
            case ProvisioningState::NONE:
                ?>
                <button type="submit" form="vc-intent-<?php echo (int) $rowId; ?>"
                        class="button button-small button-primary">Approve</button>
                <?php
                break;

            case ProvisioningState::FAILED:
                ?>
                <button type="submit" form="vc-intent-<?php echo (int) $rowId; ?>"
                        class="button button-small button-primary">Retry approval</button>
                <?php
                break;

            case ProvisioningState::REQUESTED:
                ?>
                <button type="submit" form="vc-approve-<?php echo (int) $rowId; ?>"
                        class="button button-small button-primary">Approve</button>
                <button type="submit" form="vc-intent-<?php echo (int) $rowId; ?>"
                        class="button button-small">Withdraw request</button>
                <?php
                break;

            case ProvisioningState::PROVISIONED:
                if ($hidden) {
                    ?>
                    <button type="submit" form="vc-approve-<?php echo (int) $rowId; ?>"
                            class="button button-small button-primary">Approve</button>
                    <?php
                }
                break;

            default:
                // provisioned, or an unrecognised value. Render nothing
                // rather than guessing an action.
                break;
        }
    }

    /**
     * The two per-row VC-A buttons, as they appear inside the big form.
     *
     * Extracted alongside renderRowActionForms() so a test can compose the
     * exact structure render_page() produces — buttons inside the big form,
     * their forms after it closes — and assert the pairing with a real DOM
     * parse rather than substring matching.
     */
    public static function renderRowActionButtons(int $rowId, bool $isCosmos): void
    {
        if ($isCosmos) {
            ?>
            <button type="submit" form="vc-a-test-<?php echo (int) $rowId; ?>" class="button button-small">
                Test CW-721
            </button>
            <?php
        }
    }

    /**
     * The id of a row's Hide-or-Unhide form.
     *
     * Direction is part of the id, so the two can never collide and a DOM
     * assertion can tell from the id alone which direction a row offers.
     */
    public static function hideFormId(int $rowId, bool $isHidden): string
    {
        return ($isHidden ? 'vc-b-unhide-' : 'vc-b-hide-') . (int) $rowId;
    }

    /**
     * The per-row Hide / Unhide button.
     *
     * Called by render_page() AND by the DOM wiring test, so the assertion
     * is made against the markup production actually emits rather than
     * against a copy of it that can drift.
     *
     * The confirmation text states what the control really does: it applies
     * (or lifts) a platform-wide DENY rule on the CONTRACT, which is what
     * governs visibility and rediscovery. It deliberately does NOT describe
     * the scanner-cache sync — that is downstream bookkeeping, and calling
     * it the security control would be untrue.
     */
    /** The hidden form id for one description transition. */
    private static function descFormId(int $rowId, bool $approve): string
    {
        return 'vc-desc-' . ($approve ? 'ok' : 'no') . '-' . $rowId;
    }

    /**
     * Is this row's imported description awaiting a decision?
     *
     * ⚠ `pending` AND non-empty text. The handler's compare-and-swap is FROM
     * `pending`, so any other state is terminal and a control on it would be a
     * button that can never succeed. And a `pending` marker with no text is
     * nothing to review — offering a decision on absent text would record an
     * administrator approving something they could not have read.
     */
    private static function descriptionAwaitsReview(object $row): bool
    {
        $state = $row->chain_description_state ?? null;
        $text  = $row->chain_description ?? null;

        return $state === ChainDescriptionState::PENDING
            && is_string($text)
            && trim($text) !== '';
    }

    /**
     * The hidden approve/reject forms for every row awaiting a decision.
     *
     * ── ⚠⚠⚠ WHY THIS EXISTS ─────────────────────────────────────────────
     * PR E shipped `ACTION_DESC_APPROVE` / `ACTION_DESC_REJECT`, registered
     * them and wrote a careful handler — and NOTHING RENDERED THEM. The actions
     * appeared only in the constant block, the registrations and the handlers,
     * so an imported description could be stored and could never be reviewed.
     * DECISION 17's "the admin review interface is the reader" was false: the
     * text was unreadable by anyone, which is a different thing from
     * unpublished.
     *
     * Emitted outside the table for the same reason as the other row forms:
     * HTML forbids nested forms, and the buttons reach these through the HTML5
     * `form=` attribute.
     *
     * ⚠ EACH NONCE IS BOUND TO ROUTE **AND** COLLECTION ID, matching
     * `handleDescriptionReview()`'s `requireNonce($route . '_' . $id)` exactly.
     * A shared nonce, or one bound to the route alone, would let a token minted
     * for one collection decide another collection's text.
     *
     * @param list<object> $rows the listing rows, as rendered
     */
    public static function renderDescriptionReviewForms(
        array $rows,
        int $page,
        string $chain,
        string $tokenStandard,
        string $tab
    ): void {
        foreach ($rows as $row) {
            if (!is_object($row) || !self::descriptionAwaitsReview($row)) {
                continue;
            }

            $rowId = (int) ($row->id ?? 0);
            if ($rowId <= 0) {
                continue;
            }

            foreach ([true, false] as $approve) {
                $route = $approve ? self::ACTION_DESC_APPROVE : self::ACTION_DESC_REJECT;
                ?>
                <form id="<?php echo esc_attr(self::descFormId($rowId, $approve)); ?>" method="post"
                      action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                    <input type="hidden" name="action" value="<?php echo esc_attr($route); ?>">
                    <input type="hidden" name="collection_id" value="<?php echo $rowId; ?>">
                    <?php wp_nonce_field($route . '_' . $rowId); ?>
                    <?php self::renderReturnContext($page, $chain, $tokenStandard, $tab); ?>
                </form>
                <?php
            }
        }
    }

    /**
     * The imported NFT Collection Description, as an administrator reviews it.
     *
     * ── WHAT IS SHOWN ───────────────────────────────────────────────────
     * The text, where it came from, its current review state, and — only while
     * `pending` — an Approve and a Reject control. A decided description stays
     * visible for reference with NO transition control, because `approved` and
     * `rejected` are terminal at the repository too.
     *
     * ── ⚠⚠⚠ THE TEXT IS UNTRUSTED ───────────────────────────────────────
     * It is imported from contract metadata a contract author controls, which
     * makes it the most attacker-influenced string on this screen — and it is
     * rendered beside live POST forms holding valid nonces. It is escaped as
     * plain text with `esc_html()`, never echoed raw and never passed through
     * any markup-permitting filter. The SOURCE label is provider-influenced
     * too and is escaped identically.
     *
     * ── AND IT IS NOT THE COMMUNITY DESCRIPTION ─────────────────────────
     * Community About is the PeepSo community biography, written by community
     * managers. Approving this text writes nothing to it.
     */
    public static function renderDescriptionReview(object $row): void
    {
        $text = $row->chain_description ?? null;
        if (!is_string($text) || trim($text) === '') {
            return; // nothing imported; no block, no empty scaffolding
        }

        $rowId = (int) ($row->id ?? 0);
        $state = is_string($row->chain_description_state ?? null)
            ? (string) $row->chain_description_state
            : ChainDescriptionState::NONE;
        $source = $row->chain_description_source ?? null;

        $label = match ($state) {
            ChainDescriptionState::PENDING  => 'Pending review',
            ChainDescriptionState::APPROVED => 'Approved',
            ChainDescriptionState::REJECTED => 'Rejected',
            default                         => 'Not reviewed',
        };
        $colour = match ($state) {
            ChainDescriptionState::PENDING  => '#dba617',
            ChainDescriptionState::APPROVED => '#00a32a',
            ChainDescriptionState::REJECTED => '#d63638',
            default                         => '#646970',
        };
        ?>
        <div style="margin-top:6px;padding:6px 8px;border-left:3px solid <?php echo esc_attr($colour); ?>;background:var(--bcc-bg-raised);max-width:32em;">
            <div style="font-size:12px;text-transform:uppercase;letter-spacing:.04em;">
                Collection description — <?php echo esc_html($label); ?>
            </div>
            <div style="font-size:12px;color:var(--bcc-text-strong);margin-top:2px;">
                <?php echo esc_html($text); ?>
            </div>
            <?php if (is_string($source) && trim($source) !== ''): ?>
                <div style="font-size:12px;color:var(--bcc-text-muted);margin-top:2px;">
                    Imported from <code><?php echo esc_html($source); ?></code>
                </div>
            <?php endif; ?>
            <div style="font-size:12px;color:var(--bcc-text-muted);margin-top:2px;">
                Stored for review only. It is <strong>not published anywhere</strong> and is never the
                community&rsquo;s description.
            </div>
            <?php if (self::descriptionAwaitsReview($row)): ?>
                <p style="margin:6px 0 0;">
                    <button type="submit"
                            form="<?php echo esc_attr(self::descFormId($rowId, true)); ?>"
                            class="button button-small"
                            title="Record that you read this text and accept it. It stays unpublished."
                            onclick="return confirm(<?php echo esc_attr(AdminActionSupport::confirmLiteral(
                                'Approve this imported collection description?' . "\n\n"
                                . 'It records that you read and accepted this exact text. It does NOT publish it: '
                                . 'the text stays on this admin screen and reaches no public page, API or community.'
                            )); ?>);">
                        Approve
                    </button>
                    <button type="submit"
                            form="<?php echo esc_attr(self::descFormId($rowId, false)); ?>"
                            class="button button-small"
                            title="Refuse this text so it is not queued for review again."
                            onclick="return confirm(<?php echo esc_attr(AdminActionSupport::confirmLiteral(
                                'Reject this imported collection description?' . "\n\n"
                                . 'The text is kept so it is not offered again, and nothing is published either way.'
                            )); ?>);">
                        Reject
                    </button>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * PURE RENDER. The metadata-status cell.
     *
     * ⚠ THE LABEL NAMES THE SCOPE, because `metadata_state` is computed PER
     * FAMILY: a fully successful EVM read reaches `complete` while fetching
     * fewer fields than Cosmos, and a field the family never fetches is
     * `not_applicable` rather than a shortfall. A bare "Complete" badge
     * would invite comparing an EVM row to a Cosmos row as if one scale
     * applied to both.
     *
     * ⚠ AND IT DISTINGUISHES "NEVER CHECKED" FROM "CHECKED AND FOUND
     * NOTHING". Both store `unavailable`; only `metadata_checked_at`
     * separates them, and that distinction is the whole reason an operator
     * would look at this cell — one is a gap in our work, the other is a
     * fact about the collection.
     *
     * An unrecognised value renders as itself, escaped, rather than being
     * coerced into a known badge: a value from a newer build must not be
     * shown as something it is not.
     */
    private static function renderMetadataStatus(string $state, ?string $checkedAt): void
    {
        $known = [
            'complete'    => ['Complete',    '#00a32a', 'Every field this chain family fetches was read.'],
            'partial'     => ['Partial',     '#dba617', 'Some fields this chain family fetches are missing.'],
            'unavailable' => ['Unavailable', '#d63638', 'No metadata could be read for this collection.'],
        ];

        $checked = is_string($checkedAt) && $checkedAt !== '' && $checkedAt !== '0000-00-00 00:00:00';

        if ($state === '') {
            echo '<span style="color:var(--bcc-text-muted);" title="This build did not record a metadata state for this row.">&mdash;</span>';
            return;
        }

        if (isset($known[$state])) {
            [$label, $colour, $why] = $known[$state];
            // ⚠ "Not checked" is NOT the same as "nothing found", and only
            // metadata_checked_at tells them apart.
            if ($state === 'unavailable' && !$checked) {
                printf(
                    '<span style="color:var(--bcc-text-muted);" title="%s">%s</span>',
                    esc_attr('No metadata read has been attempted for this row yet, so this is not a statement about the collection.'),
                    esc_html__('Not checked', 'bcc-trust')
                );
                return;
            }
            printf(
                '<span style="color:%s;" title="%s">%s</span>',
                esc_attr($colour),
                esc_attr($why . ' Scoped to this chain family — not comparable across families.'),
                esc_html($label)
            );
        } else {
            printf(
                '<span style="color:var(--bcc-text-muted);" title="%s">%s</span>',
                esc_attr('Unrecognised metadata state; shown verbatim rather than mapped to a known label.'),
                esc_html($state)
            );
        }

        if ($checked) {
            printf(
                '<div style="color:var(--bcc-text-muted);font-size:12px;" title="%s">%s</div>',
                esc_attr('When a metadata read was last ATTEMPTED — not when it last succeeded.'),
                // ⚠ `mysql2date()` returns int|string|false, so the cast is
                // load-bearing: a false would otherwise reach esc_html().
                esc_html((string) mysql2date(
                    is_string(get_option('date_format')) && get_option('date_format') !== ''
                        ? (string) get_option('date_format')
                        : 'Y-m-d',
                    (string) $checkedAt
                ))
            );
        }
    }

    public static function renderHideButton(int $rowId, bool $isHidden): void
    {
        $rowId  = (int) $rowId;
        $formId = self::hideFormId($rowId, $isHidden);

        $confirm = $isHidden
            ? 'Lift the platform-wide hide rule?' . "\n\n"
                . 'This applies a platform-wide ALLOW rule to the contract, lifting the deny decision. '
                . 'The collection may become visible again on user-facing surfaces where it otherwise '
                . 'qualifies, and discovery may consider it eligible from now on.' . "\n\n"
                . 'It does NOT verify the collection, and it does NOT create or provision its community. '
                . 'You still do that yourself.'
            : 'Hide this collection from users?' . "\n\n"
                . 'This applies a platform-wide DENY rule to the contract. The collection is removed from every '
                . 'user-facing surface, and discovery will no longer treat it as eligible or visible — so it stays '
                . 'hidden even if wallets holding it link later.' . "\n\n"
                . 'The row is kept in Hidden for later approval. Pending community creation is cancelled. '
                . 'Existing discovery feeds reuse this collection rather than creating it again. Reversible with Unhide or Approve.';

        $title = $isHidden
            ? 'Apply a platform-wide ALLOW rule to this contract and lift the deny decision. The collection may '
                . 'become visible again where it otherwise qualifies. This does not verify it or create its community.'
            : 'Apply a platform-wide DENY rule to this contract: hidden from users everywhere and never treated '
                . 'as eligible by discovery. Retained in Hidden for later approval; pending creation is cancelled.';
        ?>
        <button type="submit"
                form="<?php echo esc_attr($formId); ?>"
                class="button button-small"
                title="<?php echo esc_attr($title); ?>"
                onclick="return confirm(<?php echo esc_attr(AdminActionSupport::confirmLiteral($confirm)); ?>);">
            <?php echo $isHidden ? 'Unhide' : 'Hide'; ?>
        </button>
        <?php
    }

    /**
     * Hidden inputs carrying the operator's list context through an
     * admin-post round trip, so the PRG redirect lands back on the same
     * page/filter/sub-tab instead of page 1 unfiltered.
     */
    private static function renderReturnContext(
        int $page,
        string $chain,
        string $tokenStandard,
        string $tab
    ): void {
        printf('<input type="hidden" name="paged" value="%d">', $page);
        printf('<input type="hidden" name="chain" value="%s">', esc_attr($chain));
        printf('<input type="hidden" name="token_standard" value="%s">', esc_attr($tokenStandard));
        // PR 6: carries the four-state tab, not a verified/unverified flag.
        // Re-resolved on the way out as well as the way in, so a hand-edited
        // value cannot round-trip an unknown tab back into a URL.
        printf('<input type="hidden" name="vstate" value="%s">', esc_attr(self::resolveTab($tab)));
        // F-313 (M10): and the search term. returnArgs() already reads `s`
        // back, but nothing posted it, so every row action dropped the search
        // while keeping `paged` — landing on page N of the UNSEARCHED list.
        $search = self::currentSearch();
        if ($search !== '') {
            printf('<input type="hidden" name="s" value="%s">', esc_attr($search));
        }
    }

    /**
     * The list's search term, bounded at the boundary: a 200-char cap keeps
     * the LIKE term and the URL sane. One parse for the page and every form
     * that carries the list context back.
     */
    private static function currentSearch(): string
    {
        return isset($_GET['s'])
            ? trim(mb_substr(sanitize_text_field((string) $_GET['s']), 0, 200))
            : '';
    }

    /**
     * Map any incoming `vstate` value onto exactly one of the four tabs.
     *
     * ── WHY LEGACY VALUES ARE MAPPED, NOT REJECTED ──────────────────────
     * `vstate` was `verified` | anything-else before PR 6. Bookmarks, the
     * operator's browser history and the PRG round trip all still carry
     * those values. `verified` means the tab that now describes the same
     * rows; everything unrecognised — including the old implicit
     * "unverified" — collapses to the discovery queue, which is the default
     * working view and was the old default too.
     *
     * Nothing unknown ever reaches the query builder: an unrecognised tab
     * would otherwise have to be handled somewhere further in, and "somewhere
     * further in" is where it would eventually mean "no filter at all".
     */
    private static function resolveTab(string $raw): string
    {
        if (CollectionStateClassifier::isTab($raw)) {
            return $raw;
        }

        if ($raw === 'verified') {
            return CollectionStateClassifier::TAB_VERIFIED_WITH_COMMUNITY;
        }

        return CollectionStateClassifier::TAB_DISCOVERED_UNVERIFIED;
    }

    /**
     * Shape-only validation of the per-row collection id.
     *
     * Deliberately does no repository work: the id feeds the nonce action,
     * so it must be read pre-CSRF, and an unauthenticated request must not
     * be able to probe which collection ids exist. Existence is checked by
     * the domain handler, after the nonce.
     */
    private static function requireCollectionIdShape(): int
    {
        $collectionId = isset($_POST['collection_id']) ? (int) $_POST['collection_id'] : 0;

        if ($collectionId <= 0) {
            wp_die(
                esc_html__('Invalid collection.', 'bcc-trust'),
                esc_html__('Bad Request', 'bcc-trust'),
                ['response' => 400]
            );
        }

        return $collectionId;
    }

    /**
     * Stash notices and PRG back to the page.
     *
     * The existing handlers return rich operator-facing notice arrays; the
     * transient carries them across the redirect verbatim so no message
     * regresses, while the redirect itself is what makes a refresh inert.
     *
     * @param list<array{type: string, message: string}> $notices
     */
    private static function finish(array $notices, string $op): never
    {
        if ($notices !== []) {
            set_transient(
                self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
                $notices,
                self::NOTICE_TTL
            );
        }

        AdminActionSupport::redirect(self::returnArgs(['bcc_vc_done' => $op]));
    }

    /**
     * Preserve the operator's list context (page, filters, sub-tab) across
     * the redirect so PRG doesn't dump them back on page 1 unfiltered.
     *
     * @param array<string, string|int> $extra
     * @return array<string, string|int>
     */
    private static function returnArgs(array $extra = []): array
    {
        $args = ['page' => self::PAGE_SLUG];

        foreach (['paged', 'chain', 'token_standard', 'vstate', 's'] as $key) {
            if (isset($_POST[$key]) && $_POST[$key] !== '') {
                $args[$key] = sanitize_text_field((string) $_POST[$key]);
            }
        }

        return array_merge($args, $extra);
    }

    /**
     * Pull and clear the PRG notices for the current operator.
     *
     * @return list<array{type: string, message: string}>
     */
    private static function takeNotices(): array
    {
        $key    = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
        $stored = get_transient($key);

        if (!is_array($stored)) {
            return [];
        }

        delete_transient($key);

        $out = [];
        foreach ($stored as $n) {
            if (is_array($n) && isset($n['type'], $n['message'])) {
                $out[] = ['type' => (string) $n['type'], 'message' => (string) $n['message']];
            }
        }

        return $out;
    }

    /**
     * AJAX: flip a single collection's is_verified flag. Returns the new
     * state so the row UI can re-render without a page reload.
     */
    public static function ajax_toggle_verified(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized.']);
        }

        // Shape before nonce: both values feed the nonce action, which is
        // bound to the collection AND the intended state, so a nonce minted
        // to verify row 7 cannot unverify it — nor touch row 8.
        $collectionId = (int) ($_POST['collection_id'] ?? 0);
        // empty() already treats '0', '', and absent as false — the JS
        // sends '1' to verify and '0' to unverify.
        $verify       = !empty($_POST['verify']);

        if ($collectionId <= 0) {
            wp_send_json_error(['message' => 'Invalid collection id.']);
        }

        check_ajax_referer(
            self::AJAX_ACTION_TOGGLE . '_' . $collectionId . '_' . ($verify ? '1' : '0'),
            'nonce'
        );

        // PR 6: the AJAX toggle and the bulk save now share ONE writer, so
        // the "unverify withdraws a pending request" rule cannot hold on one
        // path and not the other. Writing straight to the repository here was
        // exactly how that kind of divergence used to happen.
        $result = OnchainPlugin::instance()->communityRequestService()->applyVerification(
            $verify ? [$collectionId] : [],
            $verify ? [] : [$collectionId],
            get_current_user_id()
        );

        if (!$result['ok']) {
            wp_send_json_error(['message' => 'The change was rolled back; nothing was saved.']);
        }

        $changed = $result['changed'];

        AdminActionSupport::audit(
            $verify ? 'admin_vc_collection_verified' : 'admin_vc_collection_unverified',
            'collection',
            $collectionId,
            ['changed' => $changed, 'withdrawn' => $result['withdrawn']]
        );

        \BCC\Core\Log\Logger::info('[bcc-trust] Verify Collections toggle (ajax)', [
            'action'        => 'verify_collections_toggle_ajax',
            'collection_id' => $collectionId,
            'verify'        => $verify,
            'changed'       => $changed,
            'withdrawn'     => $result['withdrawn'],
            'operator'      => get_current_user_id(),
        ]);

        $message = $verify
            // Say plainly what verification now does and does not do — the
            // whole point of PR 6 is that this click no longer creates a
            // community, and an operator who believes otherwise will wait
            // for one that never arrives.
            ? 'Marked verified. Use "Approve" to create its community.'
            : 'Marked unverified.';

        if (!$verify && $result['withdrawn'] > 0) {
            $message .= ' A pending community request was withdrawn. An existing community would not have been removed.';
        }

        wp_send_json_success([
            'verified' => $verify,
            'message'  => $message,
        ]);
    }

    /**
     * AJAX: create the holder community for one collection that has a
     * RECORDED REQUEST.
     *
     * ── PR 6: CONVERTED, NOT RETIRED ────────────────────────────────────
     * This used to be "provision the community for one VERIFIED collection"
     * — a second path by which verification alone produced a community. It
     * is now a convenience for running the queue one row early: the intent
     * gate lives inside `provisionOne()`, which refuses anything not in
     * `requested`, so this route cannot bypass recorded intent however it is
     * called. The button is only rendered for rows that are actually
     * `requested`; reaching it any other way returns "no community has been
     * requested" and writes nothing.
     */
    public static function ajax_provision_one(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized.']);
        }

        $collectionId = (int) ($_POST['collection_id'] ?? 0);
        if ($collectionId <= 0) {
            wp_send_json_error(['message' => 'Invalid collection id.']);
        }

        // Bound to this collection: a nonce for row 7 cannot create the
        // community for row 8.
        check_ajax_referer(self::AJAX_ACTION_PROVISION . '_' . $collectionId, 'nonce');

        $result = OnchainPlugin::instance()->gatedGroupProvisioningService()->provisionOne($collectionId);

        // ── THE READ FAILED: NO CONCLUSION WAS REACHED ──────────────────
        // Handled BEFORE the failed/skipped/unconfirmed block, and returning
        // an error rather than success, because `unavailable` is not an
        // outcome for this collection — it is the absence of one. The
        // previous code matched neither branch and fell through to
        // `wp_send_json_success()`, so an operator whose database had just
        // declined to answer was told the action had worked.
        //
        // ⚠ AND NO DURABLE AUDIT ROW.
        // `admin_vc_community_provision_failed` is a durable statement that
        // provisioning was attempted and refused FOR THIS COLLECTION. The
        // database read established nothing of the sort: no PeepSo call was
        // made, no state was written, and the collection may be in perfect
        // order. Writing that row would put a permanent, misleading claim in
        // the activity log for an infrastructure hiccup — and it is the trail
        // someone reads months later when asking why a community was refused.
        // The fault belongs in the short-retention application log, which the
        // repository already wrote.
        if ($result['status'] === 'unavailable') {
            wp_send_json_error([
                'message' => 'The collection and its hidden state could not be read just now, so nothing was attempted. '
                    . 'No community was created and no state was changed. Please try again.',
            ]);
        }

        // F-313 (M9): another provisioning run holds this collection's lock,
        // so NOTHING was attempted. It used to fall through to the success
        // branch, and the row read "Community created". Like `unavailable`,
        // it is the absence of an outcome: an error with the server's own
        // message, the button back, and no durable failure audit row.
        if ($result['status'] === 'busy') {
            wp_send_json_error(['message' => $result['message']]);
        }

        if ($result['status'] === 'failed'
            || $result['status'] === 'skipped'
            || $result['status'] === 'unconfirmed'
        ) {
            // ── WHAT THE SERVICE DID, AND WHAT THIS ROW IS ──────────────
            // The service writes the durable `failed` state and its CHECKED
            // audit row in ONE transaction, so either both exist or neither
            // does. `failure_record` says which — and this admin-surface
            // trace carries that verbatim rather than assuming the durable
            // record landed.
            //
            // An earlier revision of this comment claimed the service "already
            // wrote" a checked audit; at the time it wrote an UNCHECKED one
            // after a separate state write, so a lost encode left a durable
            // `failed` row with nothing behind it. The code now genuinely
            // does what this comment says.
            //
            // It carries the bounded code, never the message, so no free text
            // becomes durable here either.
            AdminActionSupport::audit(
                'admin_vc_community_provision_failed',
                'collection',
                $collectionId,
                [
                    'status'         => (string) $result['status'],
                    'failure_code'   => (string) ($result['failure_code'] ?? 'none'),
                    'failure_record' => (string) ($result['failure_record'] ?? 'not_applicable'),
                    'audit_degraded' => !empty($result['audit_degraded']) ? 'yes' : 'no',
                ]
            );
            wp_send_json_error(['message' => $result['message']]);
        }

        wp_send_json_success([
            'status'   => $result['status'],
            'group_id' => $result['group_id'],
            'message'  => $result['message'],
        ]);
    }

    /**
     * The LIST CONTEXT an operator came from, for the Back link.
     *
     * ⚠ Only the four keys the list itself reads. An allowlist, not a
     * passthrough of `$_GET`: a Back link built from whatever arrived would
     * carry an attacker-chosen query string back into an admin URL.
     *
     * @return array<string, string|int>
     */
    private static function listContextArgs(): array
    {
        $args = ['page' => self::PAGE_SLUG];

        foreach (['vstate', 's', 'chain', 'token_standard', 'paged'] as $key) {
            if (!isset($_GET[$key])) {
                continue;
            }
            $value = trim(sanitize_text_field((string) $_GET[$key]));
            if ($value !== '') {
                $args[$key] = $key === 'paged' ? max(1, (int) $value) : $value;
            }
        }

        return $args;
    }

    /** The URL back to the list, with the operator's filters intact. */
    private static function listUrl(): string
    {
        return add_query_arg(self::listContextArgs(), admin_url('admin.php'));
    }

    /**
     * READ-ONLY collection detail.
     *
     * ── WHAT IT IS FOR ──────────────────────────────────────────────────
     * The review table answers "which rows need me". It cannot answer "what
     * do we actually know about THIS one" — the contract and canonical
     * identifier are truncated, the description is a badge, and the chain is
     * a slug. An operator deciding whether to verify a collection had to
     * read the database.
     *
     * ── WHAT IT DELIBERATELY IS NOT ─────────────────────────────────────
     * ⚠⚠ OPENING IT MUST NOT FETCH OR MUTATE ANYTHING. There is exactly one
     * collection read, one community lookup, one member-count read and one
     * hide-rule read. No provider is contacted, no option or transient is
     * written, no cache is primed, and nothing here acts on GET.
     *
     * The ONE set of controls it surfaces is the existing description
     * review, through the existing {@see renderDescriptionReview()} with its
     * own per-row nonce and its own handler. Permissions and behaviour are
     * untouched; the buttons simply become reachable from here as well.
     * F-309: that needs the forms they point at, so this view prints them
     * with {@see renderDescriptionReviewForms()} for its one row. Minting
     * those nonces writes nothing; acting still takes a POST to the handler.
     *
     * ── PERMISSIONS ─────────────────────────────────────────────────────
     * Reuses `render_page()`'s gate — this renders from inside it, after
     * `current_user_can('manage_options')` has already run and `wp_die`d
     * otherwise. The submenu is registered with the same capability. No new
     * capability, no new route.
     */
    private static function render_detail(int $collectionId): void
    {
        $listUrl = self::listUrl();

        // ── the read, and its three distinguishable outcomes ────────────
        $row   = null;
        $error = null;
        try {
            $row = CollectionRepository::findForAdminDetail($collectionId);
        } catch (RepositoryReadFailure $e) {
            // ⚠ NOT "not found". Nothing was established about this id, so
            // nothing is asserted about it.
            $error = $e;
        }

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin">';

        if ($error !== null) {
            printf('<h1>%s</h1>', esc_html__('Collection could not be loaded', 'bcc-trust'));
            echo '<div class="notice notice-error"><p><strong>';
            echo esc_html__('This is a database read failure, not a statement about the collection.', 'bcc-trust');
            echo '</strong> ';
            echo esc_html__('Nothing is shown rather than a partial or misleading record. Try again, and check the bcc-trust error log if it persists.', 'bcc-trust');
            echo '</p></div>';
            printf('<p><a href="%s">%s</a></p>', esc_url($listUrl), esc_html__('Back to the list', 'bcc-trust'));
            echo '</div>';
            return;
        }

        if ($row === null) {
            printf('<h1>%s</h1>', esc_html__('Collection not found', 'bcc-trust'));
            echo '<div class="notice notice-warning"><p>';
            printf(
                /* translators: %d: collection row id */
                esc_html__('No collection with id %d exists. It may have been removed since the link was made.', 'bcc-trust'),
                $collectionId
            );
            echo '</p></div>';
            printf('<p><a href="%s">%s</a></p>', esc_url($listUrl), esc_html__('Back to the list', 'bcc-trust'));
            echo '</div>';
            return;
        }

        $name      = (string) ($row->collection_name ?? '');
        $heading   = $name !== '' ? $name : sprintf('Collection #%d', (int) ($row->id ?? 0));
        $family    = (string) ($row->chain_type ?? '');
        $contract  = (string) ($row->contract_address ?? '');
        $canonical = $row->canonical_identifier ?? null;

        printf(
            '<h1 style="margin-bottom:4px;">%s</h1>',
            esc_html($heading)
        );
        printf(
            '<p style="margin-top:0;"><a href="%s">&larr; %s</a></p>',
            esc_url($listUrl),
            esc_html__('Back to the list', 'bcc-trust')
        );

        if ($name === '') {
            echo '<div class="notice notice-info inline"><p>';
            echo esc_html__('This collection has no name recorded. That is normal for a row discovered from a wallet before any metadata read succeeded.', 'bcc-trust');
            echo '</p></div>';
        }

        // ── 1. identity and chain ───────────────────────────────────────
        self::renderDetailSection(__('Identity and chain', 'bcc-trust'), [
            __('Row id', 'bcc-trust')      => (string) (int) ($row->id ?? 0),
            __('Chain', 'bcc-trust')       => self::detailChain($row),
            __('Family', 'bcc-trust')      => $family !== '' ? $family : null,
            __('Contract', 'bcc-trust')    => $contract !== '' ? self::detailMono($contract) : null,
            __('Canonical identifier', 'bcc-trust') => is_string($canonical) && $canonical !== ''
                ? self::detailMono($canonical)
                    . ($canonical !== $contract
                        ? '<div style="color:var(--bcc-text-muted);font-size:12px;">'
                            . esc_html__('Differs from the contract address above — the canonical form is what identity comparisons use.', 'bcc-trust')
                            . '</div>'
                        : '')
                : '<em>' . esc_html__('none recorded', 'bcc-trust') . '</em>',
            __('Symbol', 'bcc-trust')         => self::detailOrNull($row->collection_symbol ?? null),
            __('Token standard', 'bcc-trust') => self::detailOrNull($row->token_standard ?? null),
            __('Total supply', 'bcc-trust')   => self::detailCount($row->total_supply ?? null),
            __('Marketplace holders', 'bcc-trust') => self::detailCount(
                $row->unique_holders ?? null,
                __('BCC has no marketplace-wide holder figure for this collection. This is not a count of zero.', 'bcc-trust')
            ),
            __('Source', 'bcc-trust')  => self::detailOrNull($row->source ?? null),
            __('Verified', 'bcc-trust') => (int) ($row->is_verified ?? 0) === 1
                ? '<strong style="color:var(--bcc-success);">' . esc_html__('Yes', 'bcc-trust') . '</strong>'
                : esc_html__('No', 'bcc-trust'),
        ]);

        // ── 2. validation and metadata ──────────────────────────────────
        self::renderDetailSection(__('Validation and metadata', 'bcc-trust'), [
            __('Metadata state', 'bcc-trust') => self::detailMetadata($row, $family),
            __('Metadata last attempted', 'bcc-trust') => self::detailStamp(
                $row->metadata_checked_at ?? null,
                __('When a metadata read was last ATTEMPTED — not when it last succeeded.', 'bcc-trust'),
                __('never attempted', 'bcc-trust')
            ),
            __('Holdings last fetched', 'bcc-trust') => self::detailStamp(
                $row->fetched_at ?? null,
                __('Any holdings write bumps this, which is why it is not the metadata timestamp.', 'bcc-trust')
            ),
            __('Cache expires', 'bcc-trust') => self::detailStamp($row->expires_at ?? null),
        ]);

        // ── 3. description review ───────────────────────────────────────
        echo '<h2>' . esc_html__('Imported description', 'bcc-trust') . '</h2>';
        $descText = $row->chain_description ?? null;
        if (!is_string($descText) || trim($descText) === '') {
            echo '<p style="color:var(--bcc-text-muted);">'
                . esc_html__('No description has been imported for this collection, so there is nothing to review.', 'bcc-trust')
                . '</p>';
        } else {
            // ⚠ The EXISTING renderer, with its existing per-row nonce and
            // its existing handler. Reachable from here; unchanged.
            self::renderDescriptionReview($row);

            // F-309: its Approve / Reject buttons submit by form="" id, and
            // only the LIST page printed those forms. Here the ids pointed at
            // nothing: the confirm prompt showed, then nothing happened. Print
            // the same forms for this one row. Their return context is the
            // list the admin came from (the Back link's), and the handler's
            // PRG notice lands there.
            $ctx = self::listContextArgs();
            self::renderDescriptionReviewForms(
                [$row],
                (int) ($ctx['paged'] ?? 1),
                (string) ($ctx['chain'] ?? ''),
                (string) ($ctx['token_standard'] ?? ''),
                (string) ($ctx['vstate'] ?? '')
            );
        }

        // ── 4. community linkage ────────────────────────────────────────
        self::renderDetailCommunity((int) ($row->id ?? 0));

        // ── 5. hide status ──────────────────────────────────────────────
        self::renderDetailHide($row);

        printf(
            '<p style="margin-top:24px;"><a href="%s">&larr; %s</a></p>',
            esc_url($listUrl),
            esc_html__('Back to the list', 'bcc-trust')
        );

        echo '</div>';
    }

    /**
     * PURE RENDER. A labelled definition list.
     *
     * A `<dl>` rather than a table because this is label/value pairs, not
     * tabular data — a screen reader announces each term with its
     * definition, and the section heading gives it a landmark. Values are
     * pre-escaped HTML fragments; a null value renders the em dash.
     *
     * @param array<string, string|null> $rows
     */
    private static function renderDetailSection(string $heading, array $rows): void
    {
        printf('<h2>%s</h2>', esc_html($heading));
        echo '<dl class="bcc-collection-summary">';
        foreach ($rows as $label => $value) {
            printf('<dt style="font-weight:600;color:var(--bcc-text-strong);">%s</dt>', esc_html((string) $label));
            printf(
                '<dd style="margin:0;">%s</dd>',
                $value === null || $value === ''
                    ? '<span style="color:var(--bcc-text-muted);">&mdash;</span>'
                    : $value
            );
        }
        echo '</dl>';
    }

    /** PURE. Monospaced, selectable, full value — never truncated here. */
    private static function detailMono(string $value): string
    {
        return sprintf(
            '<code style="font-size:12px;word-break:break-all;">%s</code>',
            esc_html($value)
        );
    }

    /** PURE. An escaped scalar, or null so the caller renders the dash. */
    private static function detailOrNull(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : esc_html($text);
    }

    /**
     * PURE. A count, distinguishing NULL from zero.
     *
     * ⚠ The same defect #292 fixed in the table: `(int) null` is 0, and
     * rendering that as "0 holders" states a fact BCC does not have.
     */
    private static function detailCount(mixed $value, ?string $nullTitle = null): ?string
    {
        if ($value === null || $value === '') {
            return $nullTitle === null
                ? null
                : sprintf(
                    '<span style="color:var(--bcc-text-muted);" title="%s">%s</span>',
                    esc_attr($nullTitle),
                    esc_html__('not known', 'bcc-trust')
                );
        }

        return esc_html(number_format_i18n((int) $value));
    }

    /** PURE. A datetime, or an explicit statement that there is none. */
    private static function detailStamp(mixed $value, ?string $title = null, ?string $absent = null): ?string
    {
        $ok = is_string($value) && $value !== '' && $value !== '0000-00-00 00:00:00';
        if (!$ok) {
            return $absent === null
                ? null
                : sprintf('<em style="color:var(--bcc-text-muted);">%s</em>', esc_html($absent));
        }

        $formatted = (string) mysql2date('Y-m-d H:i', (string) $value);

        return $title === null
            ? esc_html($formatted)
            : sprintf('<span title="%s">%s</span>', esc_attr($title), esc_html($formatted));
    }

    /** PURE. The chain, with its family, and an explorer link when there is one. */
    private static function detailChain(object $row): string
    {
        $name = (string) ($row->chain_name ?? '');
        $slug = (string) ($row->chain_slug ?? '');
        if ($name === '' && $slug === '') {
            // A LEFT JOIN that found no chain row. Say so: the collection
            // references a chain this install does not have.
            return sprintf(
                '<span style="color:var(--bcc-danger);">%s</span>',
                esc_html__('unknown chain — the referenced chain row is missing', 'bcc-trust')
            );
        }

        $label = $name !== '' ? $name : $slug;
        $out   = esc_html($label);
        if ($slug !== '' && $slug !== $label) {
            $out .= ' <span style="color:var(--bcc-text-muted);">(' . esc_html($slug) . ')</span>';
        }

        // ⚠ The explorer root only. There is no per-chain path convention
        // in this codebase, so a deep link to the contract would 404 on
        // most families — linking the root is honest, guessing is not.
        $explorer = $row->explorer_url ?? null;
        if (is_string($explorer) && $explorer !== '') {
            $out .= sprintf(
                ' &middot; <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url($explorer),
                esc_html__('explorer', 'bcc-trust')
            );
        }

        return $out;
    }

    /**
     * PURE. Metadata state, with its family-specific meaning spelled out.
     *
     * ⚠ The state is COMPUTED PER FAMILY, so `complete` does not mean the
     * same field count on EVM as on Cosmos — a field the family never
     * fetches is `not_applicable`, not a shortfall. The detail view has
     * room to say that in words rather than only in a tooltip.
     */
    private static function detailMetadata(object $row, string $family): string
    {
        $state   = (string) ($row->metadata_state ?? '');
        $checked = is_string($row->metadata_checked_at ?? null)
            && (string) $row->metadata_checked_at !== ''
            && (string) $row->metadata_checked_at !== '0000-00-00 00:00:00';

        $familyNote = $family !== ''
            ? sprintf(
                /* translators: %s: chain family, e.g. evm */
                esc_html__('Scoped to the %s family: a field this family never fetches counts as not applicable, not as missing.', 'bcc-trust'),
                $family
            )
            : esc_html__('Scoped to this collection\'s chain family.', 'bcc-trust');

        if ($state === '') {
            return '<span style="color:var(--bcc-text-muted);">&mdash;</span><div style="color:var(--bcc-text-muted);font-size:12px;">'
                . esc_html__('This build recorded no metadata state for this row.', 'bcc-trust')
                . '</div>';
        }

        if ($state === 'unavailable' && !$checked) {
            return '<strong style="color:var(--bcc-text-muted);">' . esc_html__('Not checked', 'bcc-trust') . '</strong>'
                . '<div style="color:var(--bcc-text-muted);font-size:12px;">'
                . esc_html__('No metadata read has been attempted, so this is not a statement about the collection.', 'bcc-trust')
                . '</div>';
        }

        $known = [
            'complete'    => ['Complete',    '#00a32a', __('Every field this family fetches was read.', 'bcc-trust')],
            'partial'     => ['Partial',     '#dba617', __('Some fields this family fetches are missing.', 'bcc-trust')],
            'unavailable' => ['Unavailable', '#d63638', __('A read was attempted and no metadata could be obtained.', 'bcc-trust')],
        ];

        if (!isset($known[$state])) {
            return sprintf(
                '<span style="color:var(--bcc-text-muted);">%s</span><div style="color:var(--bcc-text-muted);font-size:12px;">%s</div>',
                esc_html($state),
                esc_html__('Unrecognised state, shown verbatim rather than mapped to a known label.', 'bcc-trust')
            );
        }

        [$label, $colour, $why] = $known[$state];

        return sprintf(
            '<strong style="color:%s;">%s</strong><div style="color:var(--bcc-text-muted);font-size:12px;">%s %s</div>',
            esc_attr($colour),
            esc_html($label),
            esc_html($why),
            $familyNote
        );
    }

    /**
     * Community linkage. READ-ONLY, and fail-closed.
     *
     * ⚠ Keyed on the ROW ID via the authoritative link, not on a
     * canonicalised address — the same correction the Remove path carries,
     * and for the same reason: an address that is not a valid identity on
     * its chain resolves to null without a query, and a live community
     * would read as absent.
     *
     * ⚠⚠ An unreadable check says so. "No community" and "we could not
     * look" are different facts, and only one of them is safe to act on.
     */
    private static function renderDetailCommunity(int $collectionId): void
    {
        echo '<h2>' . esc_html__('Holder community', 'bcc-trust') . '</h2>';

        try {
            $groupId = GatedGroupRepository::findPublishedGroupIdForCollectionId($collectionId);
        } catch (RepositoryReadFailure $e) {
            echo '<div class="notice notice-error inline"><p><strong>';
            echo esc_html__('Could not determine whether this collection has a holder community.', 'bcc-trust');
            echo '</strong> ';
            echo esc_html__('This is a database read failure, not a statement that no community exists. Do not act on it.', 'bcc-trust');
            echo '</p></div>';
            return;
        }

        if ($groupId === null) {
            echo '<p style="color:var(--bcc-text-muted);">'
                . esc_html__('No published holder community is linked to this collection.', 'bcc-trust')
                . '</p>';
            return;
        }

        $members   = null;
        $groupRows = PeepSoGroupRepository::findManyByIds([$groupId]);
        if (isset($groupRows[$groupId])) {
            $members = (int) ($groupRows[$groupId]->member_count ?? 0);
        }

        $permalink = get_permalink($groupId);

        self::renderDetailSection(__('Linked community', 'bcc-trust'), [
            __('Group id', 'bcc-trust') => (string) $groupId,
            __('Members', 'bcc-trust')  => $members === null
                ? sprintf(
                    '<span style="color:var(--bcc-text-muted);" title="%s">%s</span>',
                    esc_attr__('The group exists but its member count could not be read.', 'bcc-trust'),
                    esc_html__('not known', 'bcc-trust')
                )
                : esc_html(number_format_i18n($members)),
            __('Link', 'bcc-trust') => is_string($permalink) && $permalink !== ''
                ? sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    esc_url($permalink),
                    esc_html__('open the community', 'bcc-trust')
                )
                : null,
        ]);
    }

    /**
     * Hide status. READ-ONLY — this view states it and offers no control.
     *
     * ⚠ NO TOGGLE HERE, DELIBERATELY. Hide semantics are a separate
     * decision; this view only reports what the existing deny rule says,
     * and the existing control stays on the list where its nonce and
     * handler already live.
     */
    private static function renderDetailHide(object $row): void
    {
        echo '<h2>' . esc_html__('Hide status', 'bcc-trust') . '</h2>';

        $chainId  = (int) ($row->chain_id ?? 0);
        $contract = (string) ($row->contract_address ?? '');

        // ⚠⚠ THE FAIL-CLOSED ARM, DELIBERATELY.
        //
        // `getRule()` returns null for "no rule" AND for a failed query,
        // so this view used to print "not hidden" for a database fault —
        // stating, about a contract an operator may have deliberately
        // suppressed, the exact opposite of what was known.
        //
        // `getRuleOrThrow()` is the same query with an honest answer.
        // Nothing here acts on the result, so throwing costs only a
        // section of the page, and the section it costs is the one that
        // would otherwise lie.
        try {
            $rule = NftSpamContractRepository::getRuleOrThrow($chainId, $contract);
        } catch (RepositoryReadFailure $e) {
            echo '<div class="notice notice-error inline"><p><strong>';
            echo esc_html__('Could not read the hide rules for this contract.', 'bcc-trust');
            echo '</strong> ';
            echo esc_html__('This is a database read failure, not a statement that the collection is visible. Do not act on it.', 'bcc-trust');
            echo '</p></div>';
            echo '<p style="color:var(--bcc-text-muted);font-size:12px;">'
                . esc_html__('Hide and Unhide are operated from the list, where the control and its nonce live.', 'bcc-trust')
                . '</p>';
            return;
        }

        $hidden = $rule === NftSpamContractRepository::RULE_DENY;

        if ($hidden) {
            echo '<p><span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;color:#fff;background:var(--bcc-danger);">'
                . esc_html__('HIDDEN', 'bcc-trust')
                . '</span> '
                . esc_html__('A deny rule on this contract keeps it out of the lists, and survives rediscovery.', 'bcc-trust')
                . '</p>';
        } elseif ($rule !== null) {
            printf(
                '<p>%s <code>%s</code></p>',
                esc_html__('Not hidden. An explicit rule is recorded:', 'bcc-trust'),
                esc_html($rule)
            );
        } else {
            echo '<p style="color:var(--bcc-text-muted);">'
                . esc_html__('No deny rule is recorded for this contract, so it is not hidden.', 'bcc-trust')
                . '</p>';
        }

        echo '<p style="color:var(--bcc-text-muted);font-size:12px;">'
            . esc_html__('Hide and Unhide are operated from the list, where the control and its nonce live.', 'bcc-trust')
            . '</p>';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        // ── READ-ONLY DETAIL VIEW ───────────────────────────────────────
        //
        // ⚠ AFTER the capability gate, so the detail view inherits it
        // rather than declaring its own — one gate, one place.
        //
        // ⚠⚠ AND BEFORE handlePost(). A GET carrying `collection` is a
        // read; routing it through the POST handler first would mean a
        // detail link could reach a mutation path, and would also make the
        // view's "nothing here acts" claim false. A malformed id falls
        // through to the list rather than rendering an error page for a
        // typo.
        if (isset($_GET['collection'])) {
            $detailId = (int) $_GET['collection'];
            if ($detailId > 0) {
                self::render_detail($detailId);
                return;
            }
        }

        // VC-B branches still post back to this page and return notices
        // inline; VC-A actions redirect and leave theirs in a short-lived
        // operator-scoped transient.
        $notices = array_merge(self::takeNotices(), self::handlePost());

        $page                  = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $selectedChain         = isset($_GET['chain']) ? sanitize_text_field((string) $_GET['chain']) : '';
        $selectedTokenStandard = isset($_GET['token_standard'])
            ? sanitize_text_field((string) $_GET['token_standard'])
            : '';
        // ⚠ Bounded at the boundary. A 200-char cap keeps the LIKE term and
        // the URL sane; nothing downstream depends on the length, and a
        // longer term would narrow to nothing anyway.
        $searchTerm = self::currentSearch();

        $availableChains    = ChainRepository::getActive();
        $availableStandards = CollectionRepository::getDistinctTokenStandards();

        // Validate token_standard against the auto-derived whitelist
        // before passing it on — defends against a malformed query
        // string slipping a non-existent value into the SQL (it would
        // be safely placeholdered either way, but rejecting unknowns
        // keeps the dropdown's selected-state honest).
        if ($selectedTokenStandard !== '' && !in_array($selectedTokenStandard, $availableStandards, true)) {
            $selectedTokenStandard = '';
        }

        // PR 6: four collection-state tabs replace the Verified/Unverified
        // pair. `vstate` is kept as the query parameter so existing bookmarks
        // and the return-context round trip keep working; the two legacy
        // values map onto the two tabs that mean the same thing.
        //
        // Defaults to the discovery queue — rows awaiting a decision — which
        // is what "unverified" defaulted to before.
        $vstate = isset($_GET['vstate']) ? sanitize_key((string) $_GET['vstate']) : '';
        $vstate = self::resolveTab($vstate);

        // Retained for the row renderer and the bulk-save form, both of which
        // ask "is this the verified view?" to decide what to draw.
        $isVerified = $vstate === CollectionStateClassifier::TAB_VERIFIED_WITH_COMMUNITY;

        $chainArg    = $selectedChain !== '' ? $selectedChain : null;
        $standardArg = $selectedTokenStandard !== '' ? $selectedTokenStandard : null;

        $listing = CollectionRepository::listForAdminState(
            $vstate,
            $page,
            // Same constant the bulk-save bound uses, so page size and the
            // accepted id count cannot drift apart.
            self::MAX_BULK_IDS,
            $chainArg,
            $standardArg,
            $searchTerm !== '' ? $searchTerm : null
        );

        // Demand signals, strongest first:
        //   1. Waitlist count — EXPLICIT user opt-ins ("activate this and
        //      count me in"). Airdrop-proof: a scammer can put tokens in
        //      every wallet but can't check the box for anyone.
        //   2. Linked holders — passive holdings, from BCC's own holdings
        //      index ONLY (EVM/SOL). Forgeable by airdrop, so it's the
        //      tiebreaker, not the rank.
        // Spam flags render red and sort flagged rows to the bottom.
        //
        // ⚠ NOTHING HERE LEAVES THE SERVER. Cosmos Hub counts used to be
        // built from a third-party marketplace API at render time, which
        // sent every linked Hub wallet address off-platform whenever this
        // page was opened. They are now NOT CALCULATED, and the cell says
        // so — see CollectionDemandService. Rendering this page must make no
        // outbound request; `VerifyCollectionsRenderIsolationTest` pins it.
        $demand  = CollectionDemandService::linkedHolderCounts();
        $signals = [];
        foreach (\BCC\Trust\Onchain\Repositories\CollectionSignalRepository::countsByCollection() as $t) {
            $signals[CollectionDemandService::key((int) $t->chain_id, (string) $t->contract_address)] = [
                'waitlist' => (int) $t->waitlist_count,
                'spam'     => (int) $t->spam_count,
            ];
        }

        // Re-rank the unverified queue. The repo caps perPage at 100, so
        // ranking re-fetches the scope in chunks up to a 500-row ceiling
        // — same fetch-sort-paginate-in-PHP posture as the §4.7
        // groups-discovery sort. Past the ceiling ranking is DISABLED
        // (not silently partial): SQL order is already a sane fallback
        // and a lying rank order is worse than none.
        $demandRanked = false;
        if ($vstate === CollectionStateClassifier::TAB_DISCOVERED_UNVERIFIED
            && $listing['available']
            && $listing['total'] > 0
            && $listing['total'] <= 500
        ) {
            $all = [];
            $chunkPages = (int) ceil($listing['total'] / 100);
            for ($p = 1; $p <= $chunkPages; $p++) {
                $chunk = CollectionRepository::listForAdminState(
                    CollectionStateClassifier::TAB_DISCOVERED_UNVERIFIED,
                    $p,
                    100,
                    $chainArg,
                    $standardArg,
                    // ⚠ The SAME term. Without it the re-rank re-fetches a
                    // WIDER scope than the page is showing and then slices
                    // 50 rows out of it, so a searched page would silently
                    // display rows that do not match the search.
                    $searchTerm !== '' ? $searchTerm : null
                );
                if (!$chunk['available']) {
                    // A failed chunk read must not silently produce a
                    // partial ranking presented as complete.
                    $all = [];
                    break;
                }
                foreach ($chunk['items'] as $chunkRow) {
                    $all[] = $chunkRow;
                }
                if (count($chunk['items']) < 100) {
                    break;
                }
            }

            usort($all, static function (object $a, object $b) use ($demand, $signals): int {
                $ka = CollectionDemandService::key((int) $a->chain_id, (string) $a->contract_address);
                $kb = CollectionDemandService::key((int) $b->chain_id, (string) $b->contract_address);
                $sa = $signals[$ka] ?? ['waitlist' => 0, 'spam' => 0];
                $sb = $signals[$kb] ?? ['waitlist' => 0, 'spam' => 0];

                // Spam-flagged rows sink below everything unflagged.
                if (($sa['spam'] > 0) !== ($sb['spam'] > 0)) {
                    return $sa['spam'] > 0 ? 1 : -1;
                }
                if ($sa['waitlist'] !== $sb['waitlist']) {
                    return $sb['waitlist'] <=> $sa['waitlist'];
                }
                // Rows with MORE indexed linked holders sort first. A row with
                // no indexed count — not calculated, unavailable, or none in
                // the index — carries no evidence either way and ties here;
                // the ordering uses what is known and asserts nothing about
                // what is not. The CELL is what must never show a zero.
                $da = $demand['counts'][$ka] ?? 0;
                $db = $demand['counts'][$kb] ?? 0;
                if ($da !== $db) {
                    return $db <=> $da;
                }
                // Tie-break: marketplace-wide holders (nulls last), then id.
                $ha = $a->unique_holders !== null ? (int) $a->unique_holders : -1;
                $hb = $b->unique_holders !== null ? (int) $b->unique_holders : -1;
                if ($ha !== $hb) {
                    return $hb <=> $ha;
                }
                return (int) $b->id <=> (int) $a->id;
            });
            // `$all === []` means a chunk read failed above. Leaving the SQL
            // ordering in place and NOT claiming `demandRanked` is the honest
            // fallback; presenting a partial ranking as a complete one is the
            // failure mode this guard exists for.
            if ($all !== []) {
                $listing['items'] = array_slice($all, ($page - 1) * 50, 50);
                $demandRanked     = true;
            }
        }

        $stateCountsResult = CollectionRepository::countsByState($chainArg, $standardArg);
        $stateCounts       = $stateCountsResult['counts'];
        $countsAvailable   = $stateCountsResult['available'];

        // ⚠ AFTER the re-rank, because the re-rank REPLACES
        // `$listing['items']`. Prefetching before it would resolve the
        // wrong page of rows.
        [$communityGroupIds, $communityMemberCounts] =
            self::prefetch_community_cells($listing['items']);

        // Pill chains: intersection of PILL_CHAIN_SLUGS (filterable) and
        // the active chains registry, in the configured order. A
        // missing/disabled chain silently drops its pill.
        /** @var list<string> $pillSlugs */
        $pillSlugs = (array) apply_filters(
            'bcc_verify_collections_pill_chains',
            self::PILL_CHAIN_SLUGS
        );
        $availableChainsBySlug = [];
        foreach ($availableChains as $chain) {
            $availableChainsBySlug[(string) $chain->slug] = $chain;
        }
        $pillChains = [];
        foreach ($pillSlugs as $slug) {
            $slug = (string) $slug;
            if (isset($availableChainsBySlug[$slug])) {
                $pillChains[] = $availableChainsBySlug[$slug];
            }
        }
        ?>
        <div class="wrap bcc-admin-wrap bcc-trust-admin">
            <h1>Verify Collections</h1>

            <p class="bcc-page-lead">Approve a discovered collection to create its community, or hide it for later review.</p>
            <p class="bcc-form-actions"><a class="button button-primary" href="<?php echo esc_url(add_query_arg(['page' => 'bcc-onchain-nft-discovery'], admin_url('admin.php'))); ?>">Create an NFT community</a></p>

            <details class="bcc-help">
            <summary>Verification and community creation</summary>
            <p><strong>Verification and community creation are two separate
            decisions.</strong> Marking a collection <strong>On-Chain Verified</strong>
            says its identity is sound — it does <em>not</em> create a community.
            Use <em>Approve</em> on a collection to verify it and create its
            community in one action. <em>Hide</em> retains the collection in
            the Hidden tab for later approval and cancels pending creation.
            Existing discovery feeds reuse the retained collection. Holders see
            "you qualify" suggestions; joining is explicit
            (suggest-don't-auto-join).</p>
            </details>

            <?php foreach ($notices as $notice): ?>
                <div class="notice notice-<?php echo esc_attr($notice['type']); ?> is-dismissible">
                    <p><?php echo esc_html($notice['message']); ?></p>
                </div>
            <?php endforeach; ?>

            <?php
            // Four collection-state sub-tabs. Switching state resets
            // pagination (paged=false) but preserves chain + token_standard
            // filters so the operator stays in the same scope.
            $tabBaseArgs = ['page' => self::PAGE_SLUG, 'paged' => false];
            if ($selectedChain !== '') {
                $tabBaseArgs['chain'] = $selectedChain;
            }
            if ($selectedTokenStandard !== '') {
                $tabBaseArgs['token_standard'] = $selectedTokenStandard;
            }
            ?>
            <nav class="nav-tab-wrapper" aria-label="Collection state">
                <?php foreach (CollectionStateClassifier::tabs() as $tabKey):
                    $tabUrl = add_query_arg(
                        $tabBaseArgs + ['vstate' => $tabKey],
                        admin_url('admin.php')
                    );
                    ?>
                    <a href="<?php echo esc_url($tabUrl); ?>"
                       class="nav-tab <?php echo $vstate === $tabKey ? 'nav-tab-active' : ''; ?>"
                       <?php echo $vstate === $tabKey ? 'aria-current="page"' : ''; ?>>
                        <?php echo esc_html(CollectionStateClassifier::tabLabel($tabKey)); ?>
                        <span class="count">(<?php
                            // A count we could not compute is shown as "—",
                            // never as 0. A zero that means "the query failed"
                            // is how an operator concludes there is nothing to
                            // do when there might be a great deal.
                            echo $countsAvailable
                                ? esc_html(number_format_i18n($stateCounts[$tabKey] ?? 0))
                                : '&mdash;';
                        ?>)</span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if (!$countsAvailable): ?>
                <div class="notice notice-warning">
                    <p>Tab counts could not be read, so they are shown as &mdash;.
                    The rows below are still accurate for this tab.</p>
                </div>
            <?php endif; ?>

            <?php if (!$listing['available']): ?>
                <div class="notice notice-error">
                    <p><strong>This tab could not be loaded.</strong> Nothing is shown
                    rather than a partial or mislabelled list. See the bcc-trust error
                    log.</p>
                </div>
            <?php endif; ?>

            <?php if ($vstate === CollectionStateClassifier::TAB_NEEDS_ATTENTION): ?>
                <p style="margin:-6px 0 12px 0;color:var(--bcc-text-muted);font-size:12px;">
                    Rows that no other tab describes honestly: verified with no
                    community, a request that has not been created yet, a failed
                    creation, a community whose collection is no longer verified, or a
                    community whose on-chain identity cannot be resolved.
                </p>
            <?php endif; ?>

            <?php if ($vstate === CollectionStateClassifier::TAB_HIDDEN_BY_OPERATOR): ?>
                <p style="margin:-6px 0 12px 0;color:var(--bcc-text-muted);font-size:12px;">
                    Collections kept for later review. Hiding retains their identity
                    and history; existing discovery feeds do not create another row.
                    Approve a collection here when it is ready for a community.
                </p>
            <?php endif; ?>

            <?php if ($vstate === CollectionStateClassifier::TAB_DISCOVERED_UNVERIFIED && $demandRanked): ?>
                <p style="margin:-6px 0 12px 0;color:var(--bcc-text-muted);font-size:12px;">
                    Queue ranked by <strong>Linked holders</strong> — collections that
                    real platform wallets hold sort first. Linked holders are counted from
                    BCC's own holdings index, which covers EVM and Solana; other chains show
                    <em>Not calculated</em>.
                </p>
            <?php endif; ?>

            <?php if ($pillChains !== []): ?>
                <div style="margin:0 0 10px 0;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <strong style="margin-right:4px;">Quick filter:</strong>
                    <?php
                    // "All" pill — clears the chain filter while preserving
                    // other filter state (token_standard).
                    $allUrl = add_query_arg(
                        ['page' => self::PAGE_SLUG, 'chain' => false, 'paged' => false],
                        admin_url('admin.php')
                    );
                    if ($selectedTokenStandard !== '') {
                        $allUrl = add_query_arg('token_standard', $selectedTokenStandard, $allUrl);
                    }
                    $allUrl = add_query_arg('vstate', $vstate, $allUrl);
                    $allClass = $selectedChain === '' ? 'button button-primary' : 'button';
                    ?>
                    <a href="<?php echo esc_url($allUrl); ?>" class="<?php echo esc_attr($allClass); ?>">All</a>
                    <?php foreach ($pillChains as $pillChain):
                        $pillSlug   = (string) $pillChain->slug;
                        $isActive   = $selectedChain === $pillSlug;
                        // Clicking the active pill clears the filter; clicking
                        // an inactive pill switches to it. Preserve token_standard.
                        $pillUrl = add_query_arg(
                            [
                                'page'  => self::PAGE_SLUG,
                                'chain' => $isActive ? false : $pillSlug,
                                'paged' => false,
                            ],
                            admin_url('admin.php')
                        );
                        if ($selectedTokenStandard !== '') {
                            $pillUrl = add_query_arg('token_standard', $selectedTokenStandard, $pillUrl);
                        }
                        $pillUrl = add_query_arg('vstate', $vstate, $pillUrl);
                        $pillClass = $isActive ? 'button button-primary' : 'button';
                        ?>
                        <a href="<?php echo esc_url($pillUrl); ?>"
                           class="<?php echo esc_attr($pillClass); ?>"
                           aria-pressed="<?php echo $isActive ? 'true' : 'false'; ?>">
                            <?php echo esc_html((string) $pillChain->name); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>


            <form method="get" action="" class="bcc-toolbar" aria-label="Filter collections">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                <input type="hidden" name="vstate" value="<?php echo esc_attr($vstate); ?>">
                <span class="bcc-field">
                    <label for="bcc-vc-chain-filter">
                        <strong>Chain:</strong>
                    </label>
                    <select name="chain" id="bcc-vc-chain-filter">
                        <option value="">All chains</option>
                        <?php foreach ($availableChains as $chainOption): ?>
                            <option value="<?php echo esc_attr((string) $chainOption->slug); ?>"
                                <?php selected($selectedChain, (string) $chainOption->slug); ?>>
                                <?php echo esc_html((string) $chainOption->name); ?>
                                (<?php echo esc_html((string) $chainOption->chain_type); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </span>
                <?php if ($availableStandards !== []): ?>
                    <span class="bcc-field">
                        <label for="bcc-vc-token-filter">
                            <strong>Token standard:</strong>
                        </label>
                        <select name="token_standard" id="bcc-vc-token-filter">
                            <option value="">All standards</option>
                            <?php foreach ($availableStandards as $standard): ?>
                                <option value="<?php echo esc_attr($standard); ?>"
                                    <?php selected($selectedTokenStandard, $standard); ?>>
                                    <?php echo esc_html($standard); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                <?php endif; ?>
                <span class="bcc-field">
                    <label for="bcc-vc-search">
                        <strong>Search:</strong>
                    </label>
                    <input type="search"
                           name="s"
                           id="bcc-vc-search"
                           value="<?php echo esc_attr($searchTerm); ?>"
                           placeholder="Name, contract or identifier"
                           class="regular-text"
                           spellcheck="false"
                           autocomplete="off">
                </span>

                <?php
                // ⚠⚠ AN ALWAYS-PRESENT SUBMIT, AND THE SELECTS NO LONGER
                // AUTO-SUBMIT.
                //
                // Both selects carried `onchange="this.form.submit()"` with
                // this button inside <noscript>. So with JavaScript ON —
                // which is every real admin session — there was NO submit
                // control at all, and a keyboard user moving through the
                // options with the arrow keys fired a form submission on
                // EVERY keystroke, navigating away mid-selection. The
                // control was effectively mouse-only.
                //
                // One button, always rendered, serves mouse, keyboard and
                // no-JS identically, and it is also what makes the search
                // field submittable. The selects are now ordinary selects.
                ?>
                <button type="submit" class="button">Filter</button>

                <?php if ($searchTerm !== '' || $selectedChain !== '' || $selectedTokenStandard !== ''): ?>
                    <a class="button-link"
                       href="<?php echo esc_url(add_query_arg(
                           ['page' => self::PAGE_SLUG, 'vstate' => $vstate],
                           admin_url('admin.php')
                       )); ?>">Clear filters</a>
                <?php endif; ?>
            </form>

            <?php
            // NO SHARED NONCE ON THIS FORM ANY MORE.
            //
            // It carried `bcc_verify_collections_nonce` for as long as
            // handlePost() still dispatched real actions from it. VC-B3b
            // moved the last of those (pause / resume / backfill / retry) to
            // Chains ▸ NFT Discovery, so nothing verifies that token now —
            // and a nonce nobody checks is not defence, it is a token minted
            // on every page load that only teaches the next reader the form
            // is protected.
            //
            // The form still exists and still posts to the page, because it
            // carries the VC-A verification checkboxes. Every control that
            // acts overrides the destination with `formaction` and brings its
            // OWN action-scoped nonce: Save and Create Communities below,
            // and the per-row Hide/Unhide, Remove and Test CW-721 forms that
            // are emitted after this one closes.
            ?>
            <?php
            // Collection ids that rendered a VC-A per-row control. Their
            // dedicated forms are emitted after this one closes, because a
            // form cannot be nested inside another.
            $vcRowForms   = [];
            $vcHiddenById = [];
            $vcIntentById = [];
            ?>
            <form method="post" action="">
                <?php wp_nonce_field(self::ACTION_SAVE, '_vc_save_nonce', false); ?>
                <?php wp_nonce_field(self::ACTION_PROVISION, '_vc_provision_nonce', false); ?>
                <input type="hidden" name="paged" value="<?php echo (int) $page; ?>">
                <input type="hidden" name="chain" value="<?php echo esc_attr($selectedChain); ?>">
                <input type="hidden" name="token_standard" value="<?php echo esc_attr($selectedTokenStandard); ?>">
                <input type="hidden" name="vstate" value="<?php echo esc_attr($vstate); ?>">
                <?php if ($searchTerm !== ''): // F-313 (M10): the bulk Save keeps the search too ?>
                    <input type="hidden" name="s" value="<?php echo esc_attr($searchTerm); ?>">
                <?php endif; ?>

                <p class="submit bcc-form-actions">
                    <button type="submit"
                            class="button button-primary"
                            name="action"
                            value="<?php echo esc_attr(self::ACTION_SAVE); ?>"
                            formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>">Save Verification Changes</button>
                    <button type="submit"
                            name="action"
                            value="<?php echo esc_attr(self::ACTION_PROVISION); ?>"
                            formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                            class="button"
                            onclick="return confirm(<?php echo esc_attr(AdminActionSupport::confirmLiteral(
                                "Create the communities that have been REQUESTED?\n\n"
                                . 'This processes only collections an administrator explicitly requested a community for. '
                                . 'Verified collections with no recorded request are not touched — verification on its own '
                                . 'no longer creates anything.'
                                . "\n\n"
                                . 'This does not save your tick boxes first: any unsaved changes on this page are ignored '
                                . 'and will revert. Existing communities are left untouched and no members are added.'
                            )); ?>);">Process requested communities</button>
                </p>

                <p class="bcc-table-hint" id="bcc-vc-table-hint">Scroll the table to see all collection details and actions.</p>
                <div class="bcc-table-region" role="region" aria-label="Collections" aria-describedby="bcc-vc-table-hint" tabindex="0">
                <table class="widefat striped bcc-collection-table">
                    <thead>
                        <tr>
                            <th style="width:90px;">Verified</th>
                            <th style="width:60px;"></th>
                            <th>Collection</th>
                            <th style="width:90px;">Source</th>
                            <th>Chain</th>
                            <th>Contract</th>
                            <th style="width:90px;"
                                title="Users who explicitly opted in via the stance panel — the strongest demand signal (airdrop-proof). The unverified queue ranks by it.">
                                Waitlist
                            </th>
                            <th style="width:80px;"
                                title="Users who flagged this as airdropped scam junk. Flagged rows sink to the bottom; at the soft-hide threshold the collection stops surfacing to users.">
                                Flags
                            </th>
                            <th style="width:110px;"
                                title="Linked platform wallets BCC's holdings index records as holding this collection (EVM and Solana only; passive — airdrops inflate it; tiebreaker only). Never fetched from outside services while this page loads.">
                                Linked holders
                            </th>
                            <th style="width:100px;" title="Marketplace-wide unique holders (upstream metadata).">Holders</th>
                            <th style="width:160px;" title="Members of the collection's holder community (only meaningful once verified).">
                                Community
                            </th>
                            <th style="width:110px;" title="What BCC knows about this collection's metadata. COMPUTED per chain family, so it is not comparable across families.">
                                Metadata
                            </th>
                            <th style="width:80px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($listing['items'] === []): ?>
                            <tr>
                                <td colspan="<?php echo (int) self::TABLE_COLSPAN; ?>"><em>
                                    <?php
                                    // ⚠⚠ THREE DIFFERENT REASONS FOR NO ROWS, AND THEY
                                    // MUST NOT SHARE ONE MESSAGE.
                                    //
                                    // 1. PAST THE LAST PAGE. `paged` is clamped only at
                                    //    the bottom, so `&paged=99` on a 1-page tab gave
                                    //    an offset past the end: zero rows, and the tab
                                    //    its own counter says holds 38. The page then
                                    //    said "No unverified collections. Add one from
                                    //    NFT Discovery" — contradicting the counter
                                    //    beside it and advising the operator to create
                                    //    data that already exists. Verified in a browser
                                    //    before this fix.
                                    // 2. A SEARCH OR FILTER THAT MATCHES NOTHING. The
                                    //    rows exist; the operator narrowed past them.
                                    //    Telling them to go and add a collection is the
                                    //    wrong instruction.
                                    // 3. GENUINELY EMPTY for this tab — the only case
                                    //    the original per-tab copy was written for.
                                    //
                                    // This is the same class of defect the per-tab
                                    // messages already guard against ("no collections"
                                    // when three other tabs are full), one level down.
                                    $hasAnyInTab  = ($listing['total'] ?? 0) > 0;
                                    $isFiltered   = $searchTerm !== ''
                                        || $selectedChain !== ''
                                        || $selectedTokenStandard !== '';
                                    $clearUrl     = add_query_arg(
                                        ['page' => self::PAGE_SLUG, 'vstate' => $vstate],
                                        admin_url('admin.php')
                                    );

                                    if ($hasAnyInTab && $page > 1) {
                                        printf(
                                            /* translators: 1: requested page, 2: last page with rows */
                                            esc_html__('Page %1$d is past the end of this list — it has %2$d page(s). Nothing is missing.', 'bcc-trust'),
                                            (int) $page,
                                            max(1, (int) $listing['pages'])
                                        );
                                        printf(
                                            ' <a href="%s">%s</a>',
                                            esc_url(add_query_arg(
                                                ['page' => self::PAGE_SLUG, 'vstate' => $vstate, 'paged' => 1]
                                                + ($searchTerm !== '' ? ['s' => $searchTerm] : [])
                                                + ($selectedChain !== '' ? ['chain' => $selectedChain] : [])
                                                + ($selectedTokenStandard !== '' ? ['token_standard' => $selectedTokenStandard] : []),
                                                admin_url('admin.php')
                                            )),
                                            esc_html__('Back to the first page', 'bcc-trust')
                                        );
                                    } elseif ($isFiltered) {
                                        echo esc_html__('No collections in this tab match the current search or filters.', 'bcc-trust');
                                        printf(
                                            ' <a href="%s">%s</a>',
                                            esc_url($clearUrl),
                                            esc_html__('Clear filters', 'bcc-trust')
                                        );
                                    } else {
                                    // The empty state is per tab, and says nothing about
                                    // rows in the OTHER tabs — "no collections" when three
                                    // other tabs are full is how an operator concludes the
                                    // page is broken.
                                    switch ($vstate) {
                                        case CollectionStateClassifier::TAB_VERIFIED_WITH_COMMUNITY:
                                            echo 'No approved collections with a community yet. Approve a discovered collection to create one.';
                                            break;
                                        case CollectionStateClassifier::TAB_NEEDS_ATTENTION:
                                            echo 'Nothing needs attention. Every collection is either healthy, hidden, or awaiting review.';
                                            break;
                                        case CollectionStateClassifier::TAB_HIDDEN_BY_OPERATOR:
                                            echo 'No collections are hidden.';
                                            break;
                                        default:
                                            echo 'No unverified collections. Add one from NFT Discovery, or connect a wallet to populate this list.';
                                    }
                                    }
                                    ?>
                                </em></td>
                            </tr>
                        <?php else: foreach ($listing['items'] as $row): ?>
                            <?php
                            $tokenStandard = (string) ($row->token_standard ?? '');
                            $rowId         = (int) $row->id;
                            $rowVerified   = (int) $row->is_verified === 1;
                            $source        = (string) ($row->source ?? 'discovery');
                            ?>
                            <tr data-collection-id="<?php echo $rowId; ?>">
                                <td>
                                    <input type="hidden" name="known[]" value="<?php echo $rowId; ?>">
                                    <input type="hidden" name="was_verified[<?php echo $rowId; ?>]" value="<?php echo $rowVerified ? '1' : '0'; ?>">
                                    <label class="bcc-vc-toggle" style="display:inline-flex;align-items:center;gap:4px;">
                                        <input type="checkbox"
                                               class="bcc-vc-verify"
                                               name="verified[<?php echo $rowId; ?>]"
                                               value="1"
                                               <?php checked($rowVerified); ?>>
                                        <span class="bcc-vc-toggle-status" role="status" aria-live="polite" aria-atomic="true"></span>
                                    </label>
                                </td>
                                <td>
                                    <?php
                                    // F-117: no remote fetch from wp-admin. image_url is chosen by
                                    // the collection / its metadata host, so an <img> here made every
                                    // admin's browser call that host on every page view (IP + UA leak,
                                    // and a beacon on admin visits). A neutral placeholder instead; the
                                    // image opens only on an explicit click, https-only, no referrer.
                                    $imageHref = \BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules::sanitizeImageUrl($row->image_url ?? null);
                                    ?>
                                    <?php if ($imageHref !== null): ?>
                                        <span aria-hidden="true" style="display:inline-block;width:40px;height:40px;border-radius:4px;background:var(--bcc-bg-raised, #f0f0f1);vertical-align:middle;"></span>
                                        <a href="<?php echo esc_url($imageHref); ?>"
                                           target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"
                                           style="font-size:12px;margin-left:4px;">open image &#8599;</a>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    // ⚠ The NAME is the link, which is what a
                                    // screen reader and a keyboard user expect:
                                    // the accessible name of the control is the
                                    // thing it opens. A bare "View" link in the
                                    // Actions column would announce as "View"
                                    // forty times with no subject.
                                    //
                                    // The list context rides along, so Back
                                    // returns to the same tab, page, search and
                                    // filters.
                                    $detailUrl = add_query_arg(
                                        self::listContextArgs() + ['collection' => $rowId],
                                        admin_url('admin.php')
                                    );
                                    printf(
                                        '<strong><a href="%s" title="%s">%s</a></strong>',
                                        esc_url($detailUrl),
                                        esc_attr__('Open the read-only detail view for this collection', 'bcc-trust'),
                                        esc_html($row->collection_name ?? '(no name)')
                                    );
                                    ?>
                                    <?php if ($tokenStandard !== ''): ?>
                                        <br>
                                        <span style="color:var(--bcc-text-muted);font-size:12px;"><?php echo esc_html($tokenStandard); ?></span>
                                    <?php endif; ?>
                                    <?php
                                    // DECISION 17's reader. Rendered inside the
                                    // name cell deliberately: a new column would
                                    // shift every cell index downstream, and the
                                    // description belongs with the collection it
                                    // describes rather than in a column that is
                                    // empty for most rows.
                                    self::renderDescriptionReview($row);
                                    ?>
                                </td>
                                <td>
                                    <?php
                                    // Source badge — where the row came from.
                                    //   manual    → an operator added it by hand (safe to remove)
                                    //   toplist   → an automated job wrote it. MIXED provenance:
                                    //               the pre-2026 Stargaze marketplace importer
                                    //               (renamed from 'stargaze' by
                                    //               includes/database/retire-stargaze-chain.php)
                                    //               AND CosmWasm discovery, which wrote through
                                    //               CollectionRepository::bulkUpsert(). Neither is
                                    //               curated, and neither implies anyone looked.
                                    //   discovery → seen by the holdings transfer indexer
                                    //
                                    // ⚠⚠ THE LABEL IS NOT THE STORED VALUE, AND THE KEY MUST NOT
                                    // CHANGE. 'toplist' is the value on disk — 218 production rows
                                    // carry it, 190 of them still unverified — and
                                    // SolanaGateIdentityManifest::EXPECTED_SOURCE asserts it
                                    // before and after the Solana gate repair. Renaming the key
                                    // without migrating rows would drop every one of those rows
                                    // through to the `??` default, silently mislabelling them
                                    // again, which is the defect this arm exists to fix. Pinned by
                                    // CollectionSourceBadgeTest. See #206.
                                    //
                                    // "Top list" was the old label and it misinformed the one
                                    // person it is rendered for: it implies a curated marketplace
                                    // ranking, when the row is the opposite — an automated write
                                    // nobody has reviewed. This screen is where the operator
                                    // decides whether to verify it.
                                    $badge = [
                                        'manual'    => ['Manual',     '#2271b1', 'Added by hand by an operator.'],
                                        'toplist'   => ['Auto-added', '#646970', 'Written automatically by the legacy marketplace import or the CosmWasm scanner — not curated, not reviewed. Stored source value: toplist.'],
                                        'discovery' => ['Discovered', '#646970', 'Seen by the holdings transfer indexer — not curated, not reviewed.'],
                                    ][$source] ?? ['Discovered', '#646970', 'Unrecognised source value — treat as unreviewed.'];
                                    ?>
                                    <span title="<?php echo esc_attr($badge[2]); ?>" style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;color:#fff;background:<?php echo esc_attr($badge[1]); ?>;">
                                        <?php echo esc_html($badge[0]); ?>
                                    </span>
                                </td>
                                <td><code><?php echo esc_html($row->chain_slug); ?></code></td>
                                <td>
                                    <code style="font-size:12px;"><?php echo esc_html($row->contract_address); ?></code>
                                    <?php
                                    // V2 Phase 2: per-row CW-721 sanity-check button. Only
                                    // shown on cosmos-typed rows because the test validates
                                    // CW-721 `contract_info`; clicking it from a non-cosmos
                                    // row would emit a "wrong chain type" notice (handler
                                    // covers gracefully).
                                    $isCosmos = (string) ($row->chain_type ?? '') === 'cosmos';
                                    if ($isCosmos):
                                    ?>
                                        <br>
                                        <?php $vcRowForms[(int) $row->id] = true; ?>
                                        <button type="submit"
                                                form="vc-a-test-<?php echo (int) $row->id; ?>"
                                                class="button button-small"
                                                style="margin-top:4px;font-size:12px;"
                                                title="Run CW-721 contract_info — confirms the contract is a real CW-721 NFT before flipping is_verified.">
                                            Test CW-721
                                        </button>
                                    <?php endif; ?>
                                </td>
                                <?php
                                $rowKey    = CollectionDemandService::key((int) $row->chain_id, (string) $row->contract_address);
                                $rowSignal = $signals[$rowKey] ?? ['waitlist' => 0, 'spam' => 0];
                                ?>
                                <td>
                                    <?php if ($rowSignal['waitlist'] > 0): ?>
                                        <strong style="color:var(--bcc-accent);"><?php echo number_format_i18n($rowSignal['waitlist']); ?></strong>
                                    <?php else: ?>
                                        <span style="color:var(--bcc-text-muted);">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($rowSignal['spam'] > 0): ?>
                                        <strong style="color:var(--bcc-danger);">⚑ <?php echo number_format_i18n($rowSignal['spam']); ?></strong>
                                    <?php else: ?>
                                        <span style="color:var(--bcc-text-muted);">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    // ⚠ FOUR STATES, AND NONE OF THEM IS A FABRICATED ZERO.
                                    // The dash this cell used to print for "no count" meant
                                    // "nobody holds it" to a reader, whether the truth was
                                    // that, a failed read, or a chain BCC never counts.
                                    $demandCell = CollectionDemandService::rowState(
                                        $demand,
                                        (string) ($row->chain_type ?? ''),
                                        (int) $row->chain_id,
                                        (string) $row->contract_address
                                    );
                                    switch ($demandCell['state']):
                                        case CollectionDemandService::STATE_COUNTED: ?>
                                        <strong style="color:var(--bcc-success);"><?php echo number_format_i18n((int) $demandCell['count']); ?></strong>
                                        <?php break;
                                        case CollectionDemandService::STATE_NONE_INDEXED: ?>
                                        <span style="color:var(--bcc-text-muted);" title="No linked wallet is recorded as holding this collection in BCC's holdings index. The index can lag behind the chain.">None indexed</span>
                                        <?php break;
                                        case CollectionDemandService::STATE_UNAVAILABLE: ?>
                                        <span style="color:var(--bcc-text-muted);" title="Linked-holder counts could not be read completely just now, so this row's count is unknown.">Unavailable</span>
                                        <?php break;
                                        default: ?>
                                        <span style="color:var(--bcc-text-muted);" title="BCC keeps no holdings index for this chain, so it does not count linked holders here. Counts are never fetched from outside services while this page loads.">Not calculated</span>
                                    <?php endswitch; ?>
                                </td>
                                  <td>
                                      <?php
                                      // ⚠ NULL IS NOT ZERO. `unique_holders` is
                                      // `INT UNSIGNED DEFAULT NULL` and is only populated for
                                      // chains BCC counts marketplace-wide, so `?? 0` printed a
                                      // confident "0 holders" for "we have no figure".
                                      //
                                      // The cell immediately above already refuses exactly this
                                      // ("FOUR STATES, AND NONE OF THEM IS A FABRICATED ZERO"),
                                      // and the demand sort comparator maps null to -1 rather
                                      // than 0 for the same reason. This cell was the one place
                                      // that still conflated them.
                                      if ($row->unique_holders === null) {
                                          echo '<span style="color:var(--bcc-text-muted);" title="BCC has no marketplace-wide holder figure for this collection. This is not a count of zero.">&mdash;</span>';
                                      } else {
                                          echo number_format_i18n((int) $row->unique_holders);
                                      }
                                      ?>
                                  </td>
                                  <td class="bcc-vc-community">
                                      <?php
                                      // ⚠ RENDER THE CAUSE THE CLASSIFIER ALREADY COMPUTES.
                                      // CollectionStateClassifier::attentionCause() and
                                      // causeLabel() existed with no production caller — the
                                      // page printed one static paragraph listing all six
                                      // causes and left the operator to infer which applied to
                                      // each row. The classifier docblock claims each row is
                                      // "rendered with its cause"; this makes that true.
                                      //
                                      // Shown only on the Needs-attention tab, where it is the
                                      // question being asked. All four inputs are already on
                                      // the projected row, so there is no extra query.
                                      if ($vstate === CollectionStateClassifier::TAB_NEEDS_ATTENTION) {
                                          $cause = CollectionStateClassifier::attentionCause(
                                              (int) ($row->is_verified ?? 0) === 1,
                                              $row->canonical_identifier !== null,   // matches the tab predicate exactly:
                                              // CollectionStateClassifier uses
                                              // `canonical_identifier IS NOT NULL`, so an
                                              // empty string must NOT be treated as unresolved
                                              // or the rendered cause could disagree with the
                                              // predicate that selected the row onto this tab.
                                              (int) ($row->has_community ?? 0) === 1,
                                              (string) ($row->provisioning_state ?? ProvisioningState::NONE)
                                          );
                                          if ($cause !== null) {
                                              printf(
                                                  '<div style="font-weight:600;margin-bottom:2px;">%s</div>',
                                                  esc_html(CollectionStateClassifier::causeLabel($cause))
                                              );
                                          }
                                      }
                                      ?>
                                    <?php
                                    // PR 6 projected community EXISTENCE into
                                    // listForAdminState(), which removed one N+1.
                                    // ⚠ Three per-row reads survived it — the
                                    // group lookup, its member count and its
                                    // permalink — and the comment that used to sit
                                    // here claimed the N+1 was "gone", which made
                                    // them easy to miss. All three are now resolved
                                    // in bounded set-based reads BEFORE this loop
                                    // ({@see prefetch_community_cells()}), and this
                                    // block does array lookups only. Nothing here
                                    // may issue a query.
                                    //
                                    // Cell semantics follow the state machine, not
                                    // verification:
                                    //   community exists → linked member count
                                    //   requested        → "awaiting creation"
                                    //   failed           → the bounded failure reason
                                    //   none             → what to do about it
                                    $hasCommunity = (int) ($row->has_community ?? 0) === 1;
                                    $rowState     = (string) ($row->provisioning_state ?? ProvisioningState::NONE);

                                    if ($hasCommunity) {
                                        $groupId = $communityGroupIds[(int) $row->id] ?? null;
                                        if ($groupId !== null) {
                                            $count     = $communityMemberCounts[$groupId] ?? 0;
                                            $permalink = get_permalink($groupId);
                                            $label     = number_format_i18n($count) . ' member' . ($count === 1 ? '' : 's');
                                            if (is_string($permalink) && $permalink !== '') {
                                                printf(
                                                    '<a href="%s" target="_blank" rel="noopener">%s</a>',
                                                    esc_url($permalink),
                                                    esc_html($label)
                                                );
                                            } else {
                                                echo esc_html($label);
                                            }
                                        } else {
                                            // The set-based predicate found a community
                                            // the canonical lookup cannot resolve. Say so
                                            // rather than rendering "no community", which
                                            // would invite creating a second one.
                                            echo '<span style="color:var(--bcc-danger);">community present, identity unresolved</span>';
                                        }
                                    } elseif ($rowState === ProvisioningState::REQUESTED) {
                                        echo '<span style="color:var(--bcc-accent);">Requested &mdash; awaiting creation</span>';
                                        ?>
                                        <?php
                                    } elseif ($rowState === ProvisioningState::FAILED) {
                                        $code = (string) ($row->provisioning_failure_code ?? '');
                                        printf(
                                            '<span style="color:var(--bcc-danger);">Failed: %s</span>',
                                            esc_html(ProvisioningFailureCode::label($code))
                                        );
                                      } elseif ($rowState === ProvisioningState::PROVISIONED) {
                                          // ⚠ `provisioned` WITH NO LIVE COMMUNITY IS A
                                          // CONTRADICTION, not an absence. The community was
                                          // trashed or deleted out from under the row.
                                          //
                                          // This arm used to fall through to "No community
                                          // requested" below, which is the mis-render
                                          // CollectionStateClassifier::attentionCause()
                                          // explicitly warns against: it "would invite an
                                          // operator to create a second one". The adjacent
                                          // identity-unresolved arm above already applies that
                                          // reasoning; this state was the one that did not.
                                          printf(
                                              '<span style="color:var(--bcc-danger);">%s</span>',
                                              esc_html(CollectionStateClassifier::causeLabel(
                                                  CollectionStateClassifier::CAUSE_CONTRADICTORY_STATE
                                              ))
                                          );
                                      } elseif ($rowVerified) {
                                          echo '<span style="color:var(--bcc-text-muted);">No community requested</span>';
                                    } else {
                                        echo '<span style="color:var(--bcc-text-muted);">&mdash;</span>';
                                    }
                                    ?>
                                </td>
                                <td>
                                    <?php
                                    // ── METADATA STATUS ────────────────────
                                    //
                                    // ⚠ These two columns have been written on
                                    // intake since PR E and surfaced in NO
                                    // admin view, so an administrator could
                                    // not see how much metadata BCC actually
                                    // holds for a row it is being asked to
                                    // verify.
                                    //
                                    // `metadata_state` is COMPUTED and scoped
                                    // PER FAMILY, so `complete` does not mean
                                    // the same field count on EVM as on
                                    // Cosmos — a field the family never
                                    // fetches is not a shortfall. The title
                                    // says so rather than implying a single
                                    // scale.
                                    //
                                    // `metadata_checked_at` is when metadata
                                    // was ATTEMPTED, not when it succeeded,
                                    // and is deliberately NOT `fetched_at`
                                    // (any holdings write bumps that one).
                                    self::renderMetadataStatus(
                                        (string) ($row->metadata_state ?? ''),
                                        $row->metadata_checked_at ?? null
                                    );
                                    ?>
                                </td>
                                <td>
                                    <?php
                                    // Hide/Unhide — the flag-don't-delete kill switch. A
                                    // DENY rule on the contract survives rediscovery
                                    // (delete doesn't: the next wallet link would land
                                    // the row again).
                                    // PR 6: projected by listForAdminState() using the
                                    // SAME predicate the tabs classify on, so the badge
                                    // and the tab can never disagree. It also removes the
                                    // second per-row lookup on this page.
                                    $isHidden = (int) ($row->is_hidden ?? 0) === 1;
                                    ?>
                                    <?php if ($isHidden): ?>
                                        <span style="display:inline-block;margin-bottom:4px;padding:1px 8px;border-radius:10px;font-size:12px;color:#fff;background:var(--bcc-danger);">HIDDEN</span>
                                    <?php endif; ?>
                                    <?php
                                    // VC-B1: the button reaches its own form
                                    // via form=, because HTML forbids nesting
                                    // one form inside another and this row
                                    // sits inside the big verification form.
                                    self::renderHideButton($rowId, $isHidden);
                                    $vcRowForms[$rowId]  = true;
                                    $vcHiddenById[$rowId] = $isHidden;

                                    // PR 6: the community-intent affordance.
                                    // Projected on the row by listForAdminState(),
                                    // so this costs no query.
                                    $rowIntent = (string) ($row->provisioning_state ?? ProvisioningState::NONE);
                                    $vcIntentById[$rowId] = $rowIntent;
                                    self::renderIntentButton($rowId, $rowIntent, $isHidden);
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
                </div>

                <p class="submit bcc-form-actions">
                    <button type="submit"
                            class="button"
                            name="action"
                            value="<?php echo esc_attr(self::ACTION_SAVE); ?>"
                            formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>">Save Verification Changes</button>
                    <span style="color:var(--bcc-text-muted);font-size:12px;margin-left:8px;">
                        Verify toggles save instantly. This button is a fallback if JavaScript is off.
                    </span>
                </p>
            </form>

            <?php
            // VC-A per-row forms.
            //
            // Emitted here rather than inside the table because HTML forbids
            // nested forms; the buttons in the rows reach them through the
            // HTML5 `form=` attribute. Each carries its OWN target-scoped
            // nonce, so a Remove nonce for collection 7 cannot delete
            // collection 8 and cannot run a CW-721 probe either.
            self::renderRowActionForms(
                array_map('intval', array_keys($vcRowForms)),
                $page,
                $selectedChain,
                $selectedTokenStandard,
                $vstate,
                $vcHiddenById,
                $vcIntentById
            );

            // The description review forms, for the same reason and by the
            // same mechanism. Driven from the listing rows rather than from
            // $vcRowForms because only rows whose description is PENDING get a
            // form at all.
            self::renderDescriptionReviewForms(
                is_array($listing['items'] ?? null) ? $listing['items'] : [],
                $page,
                $selectedChain,
                $selectedTokenStandard,
                $vstate
            );
            ?>

            <?php if ($listing['pages'] > 1): ?>
                <div class="tablenav-pages">
                    <?php
                    echo paginate_links([
                        'base'    => add_query_arg('paged', '%#%'),
                        'format'  => '',
                        'current' => $page,
                        'total'   => $listing['pages'],
                    ]);
                    ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
        // Per-row, per-intent AJAX nonces.
        //
        // One page-wide nonce previously covered both AJAX actions and every
        // row, so a nonce handed to the page could verify any collection,
        // unverify any collection, or provision any community. Each intent
        // now gets its own nonce bound to the collection id — and, for the
        // toggle, to the direction as well.
        $vcAjaxNonces = [];
        foreach ($listing['items'] as $nonceRow) {
            $nonceRowId = (int) $nonceRow->id;
            $vcAjaxNonces[$nonceRowId] = [
                'verify'    => wp_create_nonce(self::AJAX_ACTION_TOGGLE . '_' . $nonceRowId . '_1'),
                'unverify'  => wp_create_nonce(self::AJAX_ACTION_TOGGLE . '_' . $nonceRowId . '_0'),
                'provision' => wp_create_nonce(self::AJAX_ACTION_PROVISION . '_' . $nonceRowId),
            ];
        }
        ?>
        <script>
        (function () {
            var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            var NONCES  = <?php echo wp_json_encode($vcAjaxNonces); ?>;
            var ACTION_TOGGLE    = <?php echo wp_json_encode(self::AJAX_ACTION_TOGGLE); ?>;
            var ACTION_PROVISION = <?php echo wp_json_encode(self::AJAX_ACTION_PROVISION); ?>;

            function nonceFor(collectionId, intent) {
                var row = NONCES[String(collectionId)];
                return row ? row[intent] : '';
            }

            function post(action, collectionId, intent, extra) {
                var body = new FormData();
                body.append('action', action);
                body.append('nonce', nonceFor(collectionId, intent));
                body.append('collection_id', collectionId);
                if (extra) { Object.keys(extra).forEach(function (k) { body.append(k, extra[k]); }); }
                return fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function (r) { return r.json(); });
            }

            // Instant verify toggle.
            document.querySelectorAll('.bcc-vc-verify').forEach(function (cb) {
                cb.addEventListener('change', function () {
                    var row    = cb.closest('tr');
                    var id     = row && row.getAttribute('data-collection-id');
                    var status = row && row.querySelector('.bcc-vc-toggle-status');
                    if (!id) { return; }
                    cb.disabled = true;
                    if (status) { status.textContent = 'Saving…'; status.style.color = 'var(--bcc-text-secondary)'; }
                    post(ACTION_TOGGLE, id, cb.checked ? 'verify' : 'unverify', { verify: cb.checked ? '1' : '0' })
                        .then(function (resp) {
                            cb.disabled = false;
                            if (resp && resp.success) {
                                if (status) { status.textContent = 'Saved'; status.style.color = 'var(--bcc-success)'; }
                            } else {
                                cb.checked = !cb.checked; // revert
                                if (status) { status.textContent = 'Not saved. Try again.'; status.style.color = 'var(--bcc-danger)'; }
                            }
                        })
                        .catch(function () {
                            cb.disabled = false;
                            cb.checked = !cb.checked;
                            if (status) { status.textContent = 'Not saved. Try again.'; status.style.color = 'var(--bcc-danger)'; }
                        });
                });
            });

            // Inline "Create now" community provisioning.
            document.querySelectorAll('.bcc-vc-create-community').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var row  = btn.closest('tr');
                    var cell = btn.closest('.bcc-vc-community');
                    var id   = row && row.getAttribute('data-collection-id');
                    if (!id) { return; }
                    btn.disabled = true;
                    btn.textContent = 'Creating…';
                    post(ACTION_PROVISION, id, 'provision')
                        .then(function (resp) {
                            if (resp && resp.success) {
                                // F-313 (M9): say which success it was, and drop the row's
                                // now-stale request control ("Withdraw request").
                                var existed = resp.data && resp.data.status === 'exists';
                                if (cell) { cell.innerHTML = '<span style="color:var(--bcc-success);font-size:12px;">' + (existed ? 'Community already existed' : 'Community created') + '</span>'; }
                                if (row) { row.querySelectorAll('button[form="vc-intent-' + id + '"]').forEach(function (b) { b.remove(); }); }
                            } else {
                                btn.disabled = false;
                                btn.textContent = 'Create now';
                                alert((resp && resp.data && resp.data.message) || 'Could not create community.');
                            }
                        })
                        .catch(function () {
                            btn.disabled = false;
                            btn.textContent = 'Create now';
                            alert('Network error creating community.');
                        });
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * INERT. Every action this dispatcher once owned has moved.
     *
     * ── WHY IT STILL EXISTS ─────────────────────────────────────────────
     * A browser tab opened before the moves still carries the old markup
     * and will POST `bcc_vc_action` here. Falling through silently would
     * render a perfectly normal page and let an operator believe a scam
     * contract had been hidden, a chain opted out, or a backfill started,
     * when nothing whatsoever happened. So a stale submission is answered
     * explicitly.
     *
     * ── WHY IT NO LONGER CHECKS A NONCE ─────────────────────────────────
     * It performs no lookup, no write, no provider call and no audit, so
     * there is nothing here for a nonce to protect. Keeping the broad
     * `bcc_verify_collections_nonce` alive purely to decorate a warning
     * would preserve the exact excessive-authority token this programme
     * spent three batches removing. The nonce is gone with the last
     * action that needed it.
     *
     * ── WHAT IT MUST NOT DO ─────────────────────────────────────────────
     * The submitted value is attacker-controlled. It is never echoed, never
     * logged, and never used to decide anything beyond "something stale
     * arrived" — so this cannot become a log-injection or reflection
     * surface on the way out.
     *
     * @return list<array{type: string, message: string}>
     */
    private static function handlePost(): array
    {
        if (empty($_POST['bcc_vc_action'])) {
            return [];
        }

        \BCC\Core\Log\Logger::warning('[bcc-trust] Verify Collections: stale legacy submission refused', [
            'action'   => 'verify_collections_stale_post',
            'operator' => get_current_user_id(),
        ]);

        return [[
            'type'    => 'error',
            'message' => 'That control has moved and this page is out of date, so NOTHING was changed — '
                . 'no rule was written, no chain setting was touched, and no scanner work was started. '
                . 'Reload this page. Hide and Unhide are here; discovery, pause, resume, backfill and '
                . 'retry are in Chains ▸ NFT Discovery.',
        ]];
    }

    /**
     * Hide = RULE_DENY (drops from every user-facing surface + blocks
     * rediscovery). Unhide = RULE_ALLOW (explicit operator allow — also
     * wins over the name heuristics, which is exactly what "I looked at
     * this and it's fine" means).
     *
     * ── THE RULE IS THE WHOLE JOB (S3) ──────────────────────────────────
     * This handler writes the authoritative rule and nothing else. It used
     * to also push the CosmWasm scanner's `denied` flag — a CACHE on the
     * scanner's own inventory, kept so its queue predicates stayed cheap
     * and indexed — and then report partial completion when that push could
     * not be confirmed. That coupling is gone.
     *
     * ⚠ WHY REMOVING IT CHANGES NOTHING AN OPERATOR OR A MEMBER CAN SEE.
     * The cache was only ever read by the scanner's own queue
     * ({@see CosmwasmContractRepository::findEmittable()}) and its own count
     * ({@see CosmwasmContractRepository::countDenied()}). The authority is
     * `wp_bcc_nft_spam_contracts.rule`, in a DIFFERENT table, and the emit
     * path re-checks it live on every pass — which is exactly what
     * `test_the_live_rule_recheck_still_blocks_the_emit_when_the_cached_flag_goes_stale`
     * asserts, and that test is unchanged by this commit. A stale flag
     * therefore costs a candidate being reconsidered and re-refused each
     * sweep, never a hidden collection becoming visible.
     *
     * And the scanner is FROZEN — `ScannerFreeze` refuses every entry point,
     * so nothing sweeps, nothing emits and nothing reads the cache at all.
     * The column stops being updated from here; existing values go inert and
     * are dropped with the table in S9.
     *
     * ⚠ PUBLIC VISIBILITY, JOINING, MEMBERSHIP AND REVOCATION ARE UNTOUCHED.
     * None of them ever consulted the scanner cache; they read the rule and
     * the holdings path, neither of which this commit goes near.
     *
     * ── THE LOOKUP IS KEYED, NOT POSITIONAL ─────────────────────────────
     * {@see CollectionRepository::findManyByIds()} returns a map keyed by
     * collection id. This handler read `$rows[0]`, which is null for every
     * id the admin page can actually emit, so hide and unhide both stopped
     * at "collection not found" and never wrote a rule at all. See the
     * comment on the lookup below before touching it.
     *
     * @return list<array{type: string, message: string}>
     */
    private static function handleHideToggle(int $collectionId, bool $hide): array
    {
        $locked = GatedGroupProvisioningService::withCollectionLock(
            $collectionId,
            static fn (): array => self::applyHideToggleLocked($collectionId, $hide)
        );
        if (!$locked['acquired'] || $locked['result'] === null) {
            return [['type' => 'error', 'message' =>
                'This collection is being updated. Nothing was hidden or restored. Try again in a moment.']];
        }
        return $locked['result'];
    }

    /** @return list<array{type: string, message: string}> */
    private static function applyHideToggleLocked(int $collectionId, bool $hide): array
    {
        // THE LOOKUP CONTRACT. `findManyByIds()` ends
        // `$map[(int) $row->id] = $row` — a MAP KEYED BY COLLECTION ID,
        // not a positional list. The original `$rows[0]` therefore
        // resolved to null for every id except the impossible 0, and
        // EVERY hide and unhide answered "Hide: collection not found."
        // while writing nothing. Proven on staging:
        // `findManyByIds_keys=261764, rows[0]_is_NULL`.
        //
        // Index by the id that was asked for. NOT `reset()`, NOT
        // `array_values()[0]`, NOT `current()` — a first-row shortcut
        // turns a wrongly-shaped map into a plausible WRONG answer, and
        // the wrong answer here is a permanent DENY rule on somebody
        // else's contract.
        $rows = CollectionRepository::findManyByIds([$collectionId]);
        $row  = $rows[$collectionId] ?? null;
        if ($row === null) {
            return [['type' => 'error', 'message' => 'Hide: collection not found.']];
        }

        // Belt AND braces. The map key already implies this for the real
        // repository — that is exactly why it is cheap to assert and why
        // it stays: one comparison makes "we denied the wrong contract"
        // unreachable however the lookup is re-implemented later. A row
        // whose own id disagrees with the key is a data-integrity anomaly,
        // not a miss, so it is logged and NOTHING is written: no rule, no
        // cached flag, no inventory sync.
        $rowId = (int) $row->id;
        if ($rowId !== $collectionId) {
            \BCC\Core\Log\Logger::error('[bcc-trust] hide toggle: collection lookup returned a mismatched row', [
                'action'       => 'verify_collections_hide_id_mismatch',
                'requested_id' => $collectionId,
                'returned_id'  => $rowId,
                'operator'     => get_current_user_id(),
            ]);

            return [[
                'type'    => 'error',
                'message' => 'Hide: the collection lookup returned a different collection than the one asked for. '
                    . 'Nothing was changed. Check the bcc-trust error log.',
            ]];
        }

        $chainId  = (int) $row->chain_id;
        $contract = (string) $row->contract_address;
        $rule     = $hide
            ? \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::RULE_DENY
            : \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::RULE_ALLOW;

        $pending = $hide ? CollectionRepository::readProvisioningRow($collectionId) : null;
        if ($pending !== null && (!$pending['available'] || $pending['row'] === null)) {
            return [['type' => 'error', 'message' => 'The community request could not be read. '
                . 'Hide was not applied; please try again.']];
        }

        $refused = false;
        $withdrawalRefused = false;
        try {
            $ok = TransactionManager::run(static function () use (
                $collectionId, $hide, $pending, $chainId, $contract, $rule, &$refused, &$withdrawalRefused
            ): bool {
                if ($pending !== null && $pending['row'] !== null) {
                    if (in_array((string) $pending['row']->provisioning_state,
                        [ProvisioningState::REQUESTED, ProvisioningState::FAILED], true)) {
                        $withdrawn = OnchainPlugin::instance()->communityRequestService()
                            ->withdraw($collectionId, get_current_user_id());
                        if (!$withdrawn['ok']) {
                            $refused = true;
                            $withdrawalRefused = true;
                            throw new \RuntimeException('The pending community request could not be withdrawn.');
                        }
                    }
                }
                if (!\BCC\Trust\Onchain\Repositories\NftSpamContractRepository::addRule(
                    $chainId, $contract, $rule,
                    sprintf('operator %s via Verify Collections', $hide ? 'hide' : 'unhide')
                )) {
                    $refused = true;
                    throw new \RuntimeException('The collection visibility rule could not be recorded.');
                }
                return true;
            });
        } catch (\Throwable $e) {
            if (!$refused) {
                throw $e;
            }
            $ok = false;
        }

        if ($withdrawalRefused) {
            return [['type' => 'error', 'message' => 'The pending community request could not be withdrawn. '
                . 'Hide was not applied; please try again.']];
        }

        if (!$ok) {
            // The rule did not land, so the cached flag is deliberately NOT
            // touched: syncing it here would suppress (or un-suppress) a
            // contract on the strength of a rule that does not exist.
            //
            // THIS IS A DURABLE FAILURE, not a validation mistake. Capability,
            // method, target and nonce all passed — an authorised operator
            // asked for a state change and the authoritative write refused
            // it. "Nothing changed" is exactly the fact worth being able to
            // reconstruct later, so it gets a row.
            //
            // Same action name as an unexpected exception, deliberately:
            // both mean "the authoritative rule was NOT applied", which is
            // the only thing the durable row can carry. The cause lives in
            // the technical log. No correlation ID is minted — that contract
            // belongs to AdminActionSupport::failure() and is reserved for
            // exceptions; inventing one here would promise an engineer a
            // stack trace that was never captured.
            \BCC\Core\Log\Logger::error('[bcc-trust] Verify Collections hide toggle: rule write refused', [
                'action'        => 'verify_collections_hide_rule_write_failed',
                'collection_id' => $collectionId,
                'chain_id'      => $chainId,
                'contract'      => $contract,
                'rule'          => $rule,
                'operator'      => get_current_user_id(),
            ]);

            AdminActionSupport::audit(
                self::hideFailedAction($hide),
                'collection',
                $collectionId,
                ['chain_id' => $chainId, 'contract' => $contract, 'rule' => $rule]
            );

            return [['type' => 'error', 'message' => 'Hide: rule write failed. Check the bcc-trust error log.']];
        }

        // THE DURABLE RECORD (VC-B1).
        //
        // The outcome is in the ACTION NAME, not in $meta: AuditLogger::log()
        // accepts $meta and the insert array drops it, so anything encoded
        // there is not durable.
        //
        // ⚠ THE VOCABULARY NARROWED IN S3, AND THE OLD NAMES STAY VALID.
        // `admin_vc_hide_sync_unconfirmed` and its unhide twin can no longer
        // be emitted, because there is no cache push left to be unconfirmed.
        // Rows already carrying them are ACCURATE HISTORY and must not be
        // rewritten or reinterpreted: each one means "the rule was written
        // and the scanner cache push could not be confirmed", which was true
        // when it was recorded.
        //
        // The target is the COLLECTION row — never the chain. A chain id
        // stored under target_type 'collection' would be indistinguishable
        // from a real collection id in any later forensic query.
        AdminActionSupport::audit(
            self::hideAuditAction($hide),
            'collection',
            $collectionId,
            ['chain_id' => $chainId, 'contract' => $contract, 'rule' => $rule]
        );

        \BCC\Core\Log\Logger::info('[bcc-trust] Verify Collections hide toggle', [
            'action'        => 'verify_collections_hide',
            'collection_id' => $collectionId,
            'chain_id'      => $chainId,
            'contract'      => $contract,
            'rule'          => $rule,
            'operator'      => get_current_user_id(),
        ]);

        $name = (string) ($row->collection_name ?? $contract);

        return [[
            'type'    => 'success',
            'message' => sprintf(
                '%s "%s" %s users (%s rule on the contract). The collection is retained for later review.',
                $hide ? 'Hid' : 'Restored',
                $name,
                $hide ? 'from' : 'for',
                $rule
            ),
        ]];
    }

    /**
     * The VC-B1 audit vocabulary, in one place.
     *
     * Four names survive S3, all inside the 50-character `action` column:
     *
     *   admin_vc_hide_applied      (21) the rule was written
     *   admin_vc_unhide_applied    (23) the rule was written
     *   admin_vc_hide_failed       (20) the rule was NOT written
     *   admin_vc_unhide_failed     (22) the rule was NOT written
     *
     * ⚠ TWO RETIRED NAMES ARE STILL VALID HISTORY.
     * `admin_vc_hide_sync_unconfirmed` and `admin_vc_unhide_sync_unconfirmed`
     * are no longer emitted — S3 removed the scanner-cache push they
     * described, so the condition cannot arise. Existing rows keep them AND
     * keep their meaning: at the moment each was written, the rule HAD been
     * written and the cache push could not be confirmed. Nothing migrates
     * them, and a forensic reader should not read them as errors.
     *
     * "applied" now carries exactly one fact, which is the only fact the
     * durable row could ever act on: the authoritative rule is in force.
     */
    private static function hideAuditAction(bool $hide): string
    {
        return $hide ? 'admin_vc_hide_applied' : 'admin_vc_unhide_applied';
    }
    /**
     * The "the authoritative rule was NOT applied" event.
     *
     *   admin_vc_hide_failed    (20)
     *   admin_vc_unhide_failed  (22)
     *
     * Shared by BOTH failure shapes on purpose: a repository write that
     * returned false, and an unexpected exception escaping the handler.
     * The durable row can only carry one fact, and for both shapes that
     * fact is identical — the operator asked, the rule did not land, and
     * nothing downstream was touched. Splitting them would invent a
     * distinction the row cannot act on; the CAUSE lives in the technical
     * log, which is where an engineer looks anyway.
     */
    private static function hideFailedAction(bool $hide): string
    {
        return $hide ? 'admin_vc_hide_failed' : 'admin_vc_unhide_failed';
    }

    /**
     * V2 Phase 2: pre-verify CW-721 sanity check. Hits the contract's
     * `contract_info` smart query via the per-chain fetcher; renders
     * the result as an admin notice. Catches:
     *   - non-CW-721 contracts (response shape mismatch)
     *   - chains without CosmWasm enabled (Crypto.org returns 501)
     *   - mis-pasted contract addresses (404 from the wasm module)
     *
     * @return list<array{type: string, message: string}>
     */
    private static function handleTestQuery(int $collectionId): array
    {
        if ($collectionId <= 0) {
            return [['type' => 'error', 'message' => 'Test query: invalid collection id.']];
        }

        $coll = CollectionRepository::getByIdWithChain($collectionId);
        if ($coll === null) {
            return [['type' => 'error', 'message' => 'Test query: collection not found.']];
        }

        $contract  = (string) $coll->contract_address;
        $chainSlug = (string) $coll->chain_slug;
        $chainType = (string) $coll->chain_type;

        if ($chainType !== 'cosmos') {
            return [[
                'type'    => 'warning',
                'message' => sprintf(
                    'Test query: %s is %s — this button only validates CW-721 (Cosmos) contracts.',
                    $contract,
                    $chainType
                ),
            ]];
        }

        $chain = ChainRepository::getById((int) $coll->chain_id);
        if ($chain === null) {
            return [['type' => 'error', 'message' => 'Test query: chain not found.']];
        }

        if (!FetcherFactory::has_driver($chainType)) {
            return [['type' => 'error', 'message' => 'Test query: no fetcher driver for ' . $chainSlug]];
        }

        $fetcher = FetcherFactory::make_for_chain($chain);
        if (!($fetcher instanceof CosmosFetcher)) {
            return [['type' => 'error', 'message' => 'Test query: fetcher driver mismatch for ' . $chainSlug]];
        }

        $info = $fetcher->testCw721ContractInfo($contract);
        if ($info === null) {
            return [[
                'type'    => 'error',
                'message' => sprintf(
                    'Test query: contract_info call FAILED on %s for %s. Likely causes: contract is not CW-721, contract address is wrong, or the chain has no CosmWasm enabled (Crypto.org returns 501 Not Implemented). Check the bcc-trust error log for the LCD response.',
                    $chainSlug,
                    $contract
                ),
            ]];
        }

        $name = isset($info['name']) && is_string($info['name']) ? $info['name'] : '(missing)';
        $symbol = isset($info['symbol']) && is_string($info['symbol']) ? $info['symbol'] : '(missing)';
        return [[
            'type'    => 'success',
            'message' => sprintf(
                'Test query OK on %s — name="%s", symbol="%s". Safe to verify.',
                $chainSlug,
                $name,
                $symbol
            ),
        ]];
    }

    /**
     * Per-row "Remove" handler. Deletes a single collection row, with a
     * guard: a row whose holder community already exists is refused, so
     * deletion can't silently orphan a live PeepSo group. The operator
     * must unverify (and tear the group down) first.
     *
     * ── THE GUARD ASKS THE AUTHORITATIVE LINK, AND FAILS CLOSED ─────────
     * It used to ask `findGroupForCollection($chainId, $contract_address)`.
     * Two problems, both in the direction that permits a delete:
     *
     *   1. `_bcc_gate_contract_address` is legacy/display; the identity is
     *      `_bcc_gate_collection_id`. Matching on the contract string means
     *      canonicalising it first, and a value that is not a valid
     *      identity on its chain — the marketplace symbols the eight
     *      production Solana gates stored — returns null WITHOUT RUNNING A
     *      QUERY. A live community read as absent.
     *   2. A failed query also returns null, and null was read as
     *      permission to delete.
     *
     * Both are closed by keying on the row id and guarding the read:
     * {@see GatedGroupRepository::findPublishedGroupIdForCollectionId()}
     * throws rather than answering null when it could not look. Note the
     * row's own `contract_address` is still used for the MESSAGE and the
     * audit meta — it just no longer decides anything.
     *
     * The published-community policy is unchanged: only a published
     * `peepso-group` blocks, so a trashed group does not strand a row.
     *
     * @return list<array{type: string, message: string}>
     */
    private static function handleDeleteCollection(int $collectionId): array
    {
        if ($collectionId <= 0) {
            return [['type' => 'error', 'message' => 'Remove: invalid collection id.']];
        }

        $coll = CollectionRepository::getByIdWithChain($collectionId);
        if ($coll === null) {
            return [['type' => 'error', 'message' => 'Remove: collection not found (already deleted?).']];
        }

        $contract = (string) $coll->contract_address;
        $chainId  = (int) $coll->chain_id;

        // ⚠⚠ F-130: THE CHECK AND THE DELETE RUN UNDER THE PROVISIONING LOCK.
        // GatedGroupProvisioningService::provisionOne() serialises on the same
        // per-collection lock; without it a provision landing between "no
        // community?" and the DELETE left a new community pointing at a
        // collection that no longer exists. Not acquired ⇒ nothing removed.
        $locked = GatedGroupProvisioningService::withCollectionLock(
            $collectionId,
            static fn (): array => self::deleteCollectionLocked($collectionId, $contract, $chainId)
        );
        if (!$locked['acquired']) {
            return [[
                'type'    => 'error',
                'message' => 'Remove: a holder community for this collection is being created or '
                    . 'repaired right now, so nothing was removed. Try again in a moment.',
            ]];
        }

        /** @var list<array{type: string, message: string}> $notices */
        $notices = $locked['result'];
        return $notices;
    }

    /**
     * The delete itself — called ONLY under the per-collection provisioning
     * lock ({@see handleDeleteCollection()}).
     *
     * @return list<array{type: string, message: string}>
     */
    private static function deleteCollectionLocked(int $collectionId, string $contract, int $chainId): array
    {
        try {
            // F-130: ANY holder group blocks — a trashed, draft or pending one
            // too. Only a permanently deleted group does not.
            $group = GatedGroupRepository::findHolderGroupForCollectionIdAnyStatus($collectionId);
        } catch (RepositoryReadFailure $e) {
            // ⚠ FAIL CLOSED, AND NO DURABLE AUDIT ROW.
            //
            // Nothing was established about this collection, so nothing is
            // asserted about it. An audit row here would durably record a
            // statement about a community we never managed to look at — the
            // same reasoning as the AJAX provision path above. The fault
            // belongs in the application log, which the repository already
            // wrote once; this adds the operator-facing half.
            \BCC\Core\Log\Logger::error('[bcc-trust] Verify Collections remove: community check unreadable', [
                'action'        => 'verify_collections_remove_community_check_failed',
                'collection_id' => $collectionId,
                'method'        => $e->repositoryMethod(),
                'db_error'      => $e->dbError(),
                'operator'      => get_current_user_id(),
            ]);

            return [[
                'type'    => 'error',
                'message' => 'Remove: could not determine whether this collection still has a '
                    . 'holder community, so nothing was removed. This is a database read failure, '
                    . 'not a statement about the collection — try again, and if it persists check '
                    . 'the database before removing anything.',
            ]];
        }

        if ($group !== null) {
            $live = $group['status'] === 'publish';
            return [[
                'type'    => 'warning',
                'message' => $live
                    ? sprintf(
                        'Remove blocked: %s still has a holder community (group #%d). Unverify it and remove the community first, then delete.',
                        $contract,
                        $group['id']
                    )
                    : sprintf(
                        'Remove blocked: %s still has a holder community (group #%d, %s). Delete that group permanently first — restoring it later would point it at a missing collection.',
                        $contract,
                        $group['id'],
                        $group['status'] === 'trash' ? 'in the trash' : $group['status']
                    ),
            ]];
        }

        $deleted = CollectionRepository::deleteById($collectionId);
        if ($deleted < 1) {
            // Authorized destructive operation that began and did not
            // complete — that gets a durable row, unlike an ordinary
            // validation rejection.
            AdminActionSupport::audit(
                'admin_vc_collection_delete_failed',
                'collection',
                $collectionId
            );
            return [['type' => 'error', 'message' => 'Remove: nothing was deleted.']];
        }

        AdminActionSupport::audit(
            'admin_vc_collection_deleted',
            'collection',
            $collectionId,
            ['chain_id' => $chainId, 'contract' => $contract]
        );

        \BCC\Core\Log\Logger::info('[bcc-trust] Verify Collections remove', [
            'action'        => 'verify_collections_remove',
            'collection_id' => $collectionId,
            'chain_id'      => $chainId,
            'contract'      => $contract,
            'operator'      => get_current_user_id(),
        ]);

        return [[
            'type'    => 'success',
            'message' => sprintf('Removed collection %s.', $contract),
        ]];
    }

    // ADD_TOKEN_STANDARDS was removed with the Add Collection form it
    // constrained. The consolidated form derives the standard from the
    // family instead of asking an operator to type one, so there is no
    // free-typed standard left to allowlist.


    /**
     * Which of the submitted rows THIS operator changed (F-117).
     *
     * A row whose checkbox still matches the state it was rendered with
     * ($was) was not touched here and is skipped, so saving from a stale
     * tab cannot revert another admin's change. A row with no rendered
     * state (a page from before was_verified existed) is written as
     * submitted, the old behaviour.
     *
     * @param list<int>          $known   Row ids the page rendered.
     * @param array<int, true>   $checked Row ids submitted checked.
     * @param array<int, bool>   $was     Rendered verified state per row id.
     * @return array{0: list<int>, 1: list<int>, 2: int} [verify, unverify, untouched]
     */
    public static function partitionChanges(array $known, array $checked, array $was): array
    {
        $verify    = [];
        $unverify  = [];
        $untouched = 0;
        foreach ($known as $collectionId) {
            $now = isset($checked[$collectionId]);
            if (array_key_exists($collectionId, $was) && $was[$collectionId] === $now) {
                $untouched++;
                continue;
            }
            if ($now) {
                $verify[] = $collectionId;
            } else {
                $unverify[] = $collectionId;
            }
        }
        return [$verify, $unverify, $untouched];
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    private static function handleSave(): array
    {
        $knownRaw = isset($_POST['known']) && is_array($_POST['known'])
            ? $_POST['known']
            : [];

        // Positive integers only, de-duplicated. `known[]` is entirely
        // client-controlled and used to build an IN() list, so it is
        // normalised before it can reach the repository.
        $known = [];
        foreach ($knownRaw as $raw) {
            $id = (int) $raw;
            if ($id > 0) {
                $known[$id] = true;
            }
        }
        $known = array_keys($known);

        // REJECT rather than truncate. One rendered page can submit at
        // most MAX_BULK_IDS checkboxes; more than that is not a bigger
        // page, it is a crafted payload. Truncating would report success
        // for rows that were never written.
        if (count($known) > self::MAX_BULK_IDS) {
            return [[
                'type'    => 'error',
                'message' => sprintf(
                    'Save rejected: %d collections submitted but at most %d can be saved in one request. Nothing was changed.',
                    count($known),
                    self::MAX_BULK_IDS
                ),
            ]];
        }

        $checkedRaw = isset($_POST['verified']) && is_array($_POST['verified'])
            ? $_POST['verified']
            : [];
        $checked = [];
        foreach ($checkedRaw as $id => $_v) {
            $checked[(int) $id] = true;
        }

        // F-117: write only the rows THIS operator changed. Each row also
        // posts the state it was rendered with (was_verified[id]); a row whose
        // checkbox still matches it was not touched here, so it is left alone
        // — otherwise saving from a stale tab re-wrote every row on the page
        // to its old state and silently reverted other admins' changes.
        // A row without was_verified (a page rendered before this field
        // existed) keeps the old write-everything behaviour.
        $wasRaw = isset($_POST['was_verified']) && is_array($_POST['was_verified'])
            ? $_POST['was_verified']
            : [];
        $was = [];
        foreach ($wasRaw as $id => $v) {
            $was[(int) $id] = ((string) $v) === '1';
        }

        [$verify, $unverify, $untouched] = self::partitionChanges($known, $checked, $was);

        // PR 6: routed through the service, not straight to the repository.
        // The verification write, the withdrawal of any pending request on a
        // row being unverified, and the checked audit are ONE transaction —
        // so this can no longer report "saved" while a withdrawal silently
        // failed and left the daily sweep about to provision a community for
        // a collection nobody verifies any more.
        $result = OnchainPlugin::instance()->communityRequestService()->applyVerification(
            $verify,
            $unverify,
            get_current_user_id()
        );

        if (!$result['ok']) {
            return [[
                'type'    => 'error',
                'message' => 'Verification changes were rolled back; nothing was saved. See the bcc-trust error log.',
            ]];
        }

        \BCC\Core\Log\Logger::info('[bcc-trust] Verify Collections save', [
            'action'     => 'verify_collections_save',
            'verified'   => count($verify),
            'unverified' => count($unverify),
            'changed'    => $result['changed'],
            'withdrawn'  => $result['withdrawn'],
            'untouched'  => $untouched,
            'operator'   => get_current_user_id(),
        ]);

        $message = sprintf(
            'Verification flags saved (%d processed, %d actually changed).',
            count($verify) + count($unverify),
            $result['changed']
        );

        if ($result['withdrawn'] > 0) {
            $message .= sprintf(
                ' %d pending community request%s withdrawn. Existing communities were not affected.',
                $result['withdrawn'],
                $result['withdrawn'] === 1 ? '' : 's'
            );
        }

        return [['type' => 'success', 'message' => $message]];
    }

    /**
     * Record or withdraw a community request for one collection.
     *
     * @return list<array{type: string, message: string}>
     */
    private static function approveCommunity(int $collectionId): array
    {
        $rows = CollectionRepository::findManyByIds([$collectionId]);
        $row = $rows[$collectionId] ?? null;
        if ($row === null || (int) $row->id !== $collectionId) {
            return [['type' => 'error', 'message' => 'The collection could not be found. Refresh the review list.']];
        }
        if (trim((string) ($row->collection_name ?? '')) === '') {
            return [['type' => 'error', 'message' => 'A collection name is required before approval. '
                . 'Open Create an NFT community, look up the contract and enter its name, then approve it.']];
        }

        // Clearing a retained Hide decision, verification and recorded intent
        // commit together. The creator still owns its existing per-row lock.
        $refused = false;
        $preparation = GatedGroupProvisioningService::withCollectionLock(
            $collectionId,
            static function () use ($collectionId, $row, &$refused): array {
                try {
                    return TransactionManager::run(static function () use ($collectionId, $row, &$refused): array {
                        $operator = get_current_user_id();
                        $chainId = (int) $row->chain_id;
                        $contract = (string) $row->contract_address;
                        \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::flushCache();
                        $rule = \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::getRuleOrThrow($chainId, $contract);
                        if ($rule === \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::RULE_DENY) {
                            if (!\BCC\Trust\Onchain\Repositories\NftSpamContractRepository::addRule(
                                $chainId, $contract,
                                \BCC\Trust\Onchain\Repositories\NftSpamContractRepository::RULE_ALLOW,
                                'operator approval via Verify Collections'
                            ) || AuditLogger::logChecked('admin_vc_unhide_applied', $collectionId, [], 'collection', $operator) === null) {
                                $refused = true;
                                throw new \RuntimeException('The retained hide decision could not be cleared.');
                            }
                        }
                        $requests = OnchainPlugin::instance()->communityRequestService();
                        if (!$requests->applyVerification([$collectionId], [], $operator)['ok']) {
                            $refused = true;
                            throw new \RuntimeException('Collection verification could not be recorded.');
                        }
                        $request = $requests->request($collectionId, $operator);
                        if (!$request['ok']) {
                            $refused = true;
                            throw new \RuntimeException('Community approval could not be recorded.');
                        }
                        return $request;
                    });
                } catch (\Throwable $e) {
                    if (!$refused) {
                        throw $e;
                    }
                    return ['ok' => false, 'status' => 'refused'];
                }
            }
        );
        if (!$preparation['acquired'] || $preparation['result'] === null) {
            return [['type' => 'warning', 'message' => 'Another operation is updating this collection. Please try approval again in a moment.']];
        }
        $request = $preparation['result'];
        if (!$request['ok']) {
            return [['type' => 'error', 'message' => 'Approval could not be recorded. Check the collection identity and try again.']];
        }
        if ($request['status'] === 'exists') {
            return [['type' => 'info', 'message' => 'This collection already has a community.']];
        }
        $result = OnchainPlugin::instance()->gatedGroupProvisioningService()->provisionOne($collectionId);
        return [[
            'type' => match ($result['status']) {
                'created' => 'success',
                'exists' => 'info',
                'busy', 'unconfirmed' => 'warning',
                default => 'error',
            },
            'message' => $result['message'],
        ]];
    }

    /** @return list<array{type: string, message: string}> */
    private static function withdrawCommunityRequest(int $collectionId): array
    {
        $service  = OnchainPlugin::instance()->communityRequestService();
        $operator = get_current_user_id();

        $result = $service->withdraw($collectionId, $operator);

        if (!$result['ok']) {
            return [[
                'type'    => 'error',
                'message' => self::intentRefusalMessage((string) ($result['reason'] ?? '')),
            ]];
        }

        switch ($result['status']) {
            case 'withdrawn':
                return [['type' => 'success', 'message' => 'Community request withdrawn. Nothing was created or deleted.']];
            case 'nothing_pending':
                return [['type' => 'info', 'message' => 'There was no pending request to withdraw.']];
            case 'provisioned':
                return [['type' => 'info', 'message' =>
                    'This collection already has a community. Withdrawing a request never removes one.']];
            default:
                return [['type' => 'info', 'message' => 'No change was made.']];
        }
    }

    /**
     * Bounded refusal reasons → operator copy.
     *
     * Never renders a raw reason token, and never a database or exception
     * message: an unrecognised reason gets a generic sentence rather than
     * being echoed.
     */
    private static function intentRefusalMessage(string $reason): string
    {
        switch ($reason) {
            case CommunityRequestService::REFUSED_NOT_FOUND:
                return 'That collection no longer exists.';
            case CommunityRequestService::REFUSED_NOT_VERIFIED:
                return 'Verify the collection first. Verification is required before a community can be requested — and on its own it no longer creates one.';
            case CommunityRequestService::REFUSED_IDENTITY:
                return 'This collection has no resolved on-chain identity, so a holder gate built on it could never be satisfied. No request was recorded.';
            case CommunityRequestService::REFUSED_COMMUNITY_EXISTS:
                return 'A community already exists for this collection.';
            case CommunityRequestService::REFUSED_BAD_OPERATOR:
                return 'Your administrator account could not be resolved for this action.';
            case CommunityRequestService::REFUSED_ILLEGAL_TRANSITION:
            case CommunityRequestService::REFUSED_WRITE_FAILED:
            default:
                return 'The request could not be recorded and nothing was changed. See the bcc-trust error log.';
        }
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    private static function handleProvision(): array
    {
        // Deliberately does NOT call handleSave() any more — see
        // handleProvisionPost(). A button must not quietly perform another
        // button's write.
        //
        // PR 6: this is "process requested communities", not "provision every
        // verified collection". It drains the queue of collections an
        // administrator explicitly asked for; a verified collection with no
        // recorded request is not in that queue and cannot be reached here.
        $result = OnchainPlugin::instance()->gatedGroupProvisioningService()->processRequested();

        AdminActionSupport::audit(
            'admin_vc_communities_provisioned',
            'collection',
            null,
            [
                'created' => (int) ($result['created'] ?? 0),
                'skipped' => (int) ($result['skipped'] ?? 0),
                'failed'  => (int) ($result['failed'] ?? 0),
                'errors'  => count($result['errors'] ?? []),
            ]
        );

        \BCC\Core\Log\Logger::info('[bcc-trust] Verify Collections provision (manual)', [
            'action'   => 'gated_group_provision_manual',
            'created'  => (int) ($result['created'] ?? 0),
            'skipped'  => (int) ($result['skipped'] ?? 0),
            'failed'   => (int) ($result['failed'] ?? 0),
            'errors'   => count($result['errors'] ?? []),
            'operator' => get_current_user_id(),
        ]);

        $message = sprintf(
            'Requested communities processed: %d created, %d already existed, %d failed.',
            (int) ($result['created'] ?? 0),
            (int) ($result['skipped'] ?? 0),
            (int) ($result['failed'] ?? 0)
        );
        $errors = $result['errors'] ?? [];

        $notices = [];
        $notices[] = [
            'type'    => empty($errors) ? 'success' : 'warning',
            'message' => $message,
        ];

        foreach ($errors as $err) {
            $notices[] = ['type' => 'error', 'message' => (string) $err];
        }

        return $notices;
    }
}
