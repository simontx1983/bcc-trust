<?php
/**
 * PageCardPrefetcher — shared bounded-batch prefetch helper for
 * page-card hydration (validator / project / creator kinds).
 *
 * Mirrors {@see MemberSummaryPrefetcher} for the page-card side of the
 * polymorphic Card view-model. Collapses the ~19–25 per-card signal
 * lookups inside {@see \BCC\Trust\Core\Services\CardViewService::getPageCard()}
 * into a fixed set of bounded batches keyed on `IN (pageIds)`. Without
 * this the cards-list hydration N+1's across the page (24 rows ×
 * ~20 reads); with it the list path runs a flat ~21–26 queries
 * irrespective of `count($pageIds)`.
 *
 * Call sites:
 *
 *   - CardsListEndpoint::handle        (GET /bcc/v1/cards)
 *   - OnboardingEndpoint::suggestions  (GET /bcc/v1/onboarding/suggestions)
 *
 * Single-card paths (CardsEndpoint, MemberProfileComposer) deliberately
 * do NOT prefetch — CardViewService's per-key fallback handles the
 * one-card case with the existing single queries.
 *
 * @package BCC\Trust\Core\Support
 * @since 2026-06-11 (Phase 1 backend performance)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\MessagesService;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\ValidatorMsgActivationRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\DelegatorGroupView;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type PageReadModelRow from PageReadModelRepository
 * @phpstan-import-type ClaimRow from ClaimRepository
 * @phpstan-import-type ValidatorCardRow from ValidatorRepository
 *
 * The bundle CardViewService::getPageCard() reads. Every key is ALWAYS
 * present; viewer-keyed maps (viewer_claims / viewer_votes /
 * viewer_attestations / endorse_eligibility) are empty arrays when
 * `$viewerId <= 0`, so consumers short-circuit to the empty-map default
 * rather than falling back to per-card queries. viewer_has_endorsed is
 * derived from viewer_attestations (vouch slot) — there is no separate
 * endorsements batch since the legacy endorsements-table retirement.
 * page_operators holds an entry for EVERY validator page, UNCLAIMED filled
 * in, whether or not validator messaging is armed (see
 * resolveValidatorOperators()).
 * withheld_operators holds the operators (by USER id) about whom no card says
 * anything to this viewer: no verification badge, no handle, no messages.
 *
 * @phpstan-type PageCardPrefetchBundle array{
 *   read_models: array<int, PageReadModelRow>,
 *   read_models_unreadable: bool,
 *   claimed_pages: array<int, bool>,
 *   viewer_claims: array<int, ClaimRow>,
 *   viewer_votes: array<int, true>,
 *   viewer_watches: array<int, array{follow_id: int, source: 'peepso'|'page'}|'unknown'>,
 *   viewer_attestations: array<int, array{vouch: object|null, stand_behind: object|null}>,
 *   endorse_eligibility: array<int, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>,
 *   dispute_active_counts: array<int, int>,
 *   attestation_active_counts: array<int, int>,
 *   attestation_revoked_counts: array<int, int>,
 *   caution_review_pages: array<int, true>|null,
 *   validator_rows: array<int, list<ValidatorCardRow>>,
 *   validator_logos: array<int, string>,
 *   operator_profiles: array<int, array{brand_name: string, bio: string, website_url: string, x_url: string, discord_url: string, telegram_url: string, youtube_url: string, links: string, logo_attachment_id: int|null}>,
 *   page_entities: array<int, array{entity_type: string, entity_id: int}>,
 *   page_operators: array<int, array{state: string, user_id: int|null}>,
 *   withheld_operators: array<int, true>,
 *   owner_methods: array<int, list<string>>,
 *   viewer_team_roles: array<int, string>,
 *   page_activations: array<int, true>,
 *   message_eligibility: array<int, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>,
 *   delegator_groups: array<int, array{id: int, slug: string, url: string, min_stake: string, min_stake_display: string|null, validator: array{id: int, name: string, chain_slug: string, chain_name: string}}>
 * }
 */
final class PageCardPrefetcher
{
    /**
     * Card-kind → §J.1 attestation target_kind. Mirrors
     * CardViewService::cardKindToTargetKind (the page-card kinds only —
     * member/user_profile never flows through this prefetcher).
     *
     * @var array<string, string>
     */
    private const KIND_TO_TARGET_KIND = [
        'validator' => 'validator_card',
        'project'   => 'project_card',
        'creator'   => 'creator_card',
    ];

    /**
     * Most ids `ClaimRepository::resolveOperators()` answers in one call
     * (it slices its input to 100). See resolveValidatorOperators().
     */
    private const OPERATOR_RESOLVE_CHUNK = 100;

    /**
     * Prime the per-page-signal map CardViewService reads on
     * `getPageCardForList($kind, $pageId, $viewerId, $prefetched)`.
     *
     * Also primes the WP object caches the per-card path leans on:
     * the page posts + postmeta (`_bcc_page_type`, `_thumbnail_id`,
     * post_date for NewEntityReputationVelocityCap), the page owners'
     * user rows (flags / permissions), and the thumbnail attachment
     * posts — so `get_post()` / `get_post_meta()` / `get_userdata()` /
     * `get_the_post_thumbnail_url()` inside the card build are free.
     *
     * Empty `$pageIds` returns each map empty — callers should
     * short-circuit before calling this if they have no pages to
     * hydrate, but the helper itself stays safe to call regardless.
     *
     * @param list<int> $pageIds  Bounded by caller; the IN-clause is
     *                            expected to be paginated upstream
     *                            (cards per_page ≤ 50).
     * @param int       $viewerId Current viewer (0 for anon — skips
     *                            the viewer-keyed batches entirely).
     * @return array<string, mixed>
     * @phpstan-return PageCardPrefetchBundle
     */
    public static function primeFor(array $pageIds, int $viewerId): array
    {
        $ids = [];
        foreach ($pageIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        $pageIds = array_keys($ids);

        $empty = [
            'read_models'                => [],
            // ⚠ FALSE, not true. An empty bundle means there was nothing to
            // prefetch (no page ids), which is not a failed read — and a
            // card must not claim "unknown" because the list was empty.
            'read_models_unreadable'     => false,
            'claimed_pages'              => [],
            'viewer_claims'              => [],
            'viewer_votes'               => [],
            'viewer_watches'             => [],
            'viewer_attestations'        => [],
            'endorse_eligibility'        => [],
            'dispute_active_counts'      => [],
            'attestation_active_counts'  => [],
            'attestation_revoked_counts' => [],
            'caution_review_pages'       => [],
            'validator_rows'             => [],
            'validator_logos'            => [],
            'operator_profiles'          => [],
            'page_entities'              => [],
            'page_operators'             => [],
            'withheld_operators'         => [],
            'owner_methods'              => [],
            'viewer_team_roles'          => [],
            'page_activations'           => [],
            'message_eligibility'        => [],
            'delegator_groups'           => [],
        ];
        if ($pageIds === []) {
            return $empty;
        }

        // ── 1. WP object-cache priming ──────────────────────────────
        // Posts + postmeta in one round trip each: makes get_post()
        // (title/slug/author/date), get_post_meta('_bcc_page_type') and
        // the velocity cap's post_date read all cache hits.
        _prime_post_caches($pageIds, false, true);

        // Page owners → one users + one usermeta query via cache_users,
        // so buildFlags / permissions / endorse self-checks are free.
        // Thumbnail ids → prime the attachment posts + meta so
        // get_the_post_thumbnail_url() resolves from cache.
        $ownerIds = [];
        $thumbIds = [];
        foreach ($pageIds as $pageId) {
            $post = get_post($pageId);
            if ($post instanceof \WP_Post) {
                $ownerId = (int) $post->post_author;
                if ($ownerId > 0) {
                    $ownerIds[$ownerId] = true;
                }
            }
            $thumbId = (int) get_post_meta($pageId, '_thumbnail_id', true);
            if ($thumbId > 0) {
                $thumbIds[$thumbId] = true;
            }
        }
        if ($ownerIds !== []) {
            cache_users(array_keys($ownerIds));
            // Whether the owner hides their number of watchers, per card.
            PrivacySettings::prime(array_keys($ownerIds));
        }
        if ($thumbIds !== []) {
            _prime_post_caches(array_keys($thumbIds), false, true);
        }

        // ── 2. Group pages by attestation target_kind ───────────────
        // `_bcc_page_type` is cached now; the '' → 'builder' default
        // mirrors CardViewService::getPageCard / PageReadModelRepository.
        $idsByTargetKind  = [];
        $validatorPageIds = [];
        foreach ($pageIds as $pageId) {
            $kind = PageTypeMap::kindForStoredPageType((string) get_post_meta($pageId, '_bcc_page_type', true));
            if ($kind === null) {
                // Unknown page_type — the card build will 404 the row
                // anyway; no batches needed for it.
                continue;
            }
            $targetKind = self::KIND_TO_TARGET_KIND[$kind] ?? null;
            if ($targetKind === null) {
                continue;
            }
            $idsByTargetKind[$targetKind][] = $pageId;
            if ($kind === 'validator') {
                $validatorPageIds[] = $pageId;
            }
        }

        // ── 3. Viewer-independent batches ───────────────────────────
        //
        // ⚠⚠ THE TRI-STATE READ, not getByPageIds(). That one answers `[]`
        // for a failed read exactly as it does for "none of these pages is
        // projected", and {@see \BCC\Trust\Core\Support\ScoreState} has to
        // tell those apart: absence is a FACT about a page (an
        // indexer-minted page is never projected), while a failure is not.
        // Reading `[]` as absence on a 50-card list would have every card
        // claim "no signals yet" at once.
        $readModelsOrFail        = (new PageReadModelRepository())->getByPageIdsOrFail($pageIds);
        $readModelsUnreadable    = $readModelsOrFail === null;
        $readModels              = $readModelsOrFail ?? [];

        // is_claimed ≡ getForEntity('page', id, OWNER_ROLES) !== [] — reduce
        // the verified owner-claims batch to a presence map (every page
        // keyed). D1: a team row never makes a page "claimed".
        $claimsBatch  = ClaimRepository::getForEntityBatch('page', $pageIds, PageClaimRolePolicy::OWNER_ROLES);
        $claimedPages = [];
        foreach ($pageIds as $pageId) {
            $claimedPages[$pageId] = isset($claimsBatch[$pageId]) && $claimsBatch[$pageId] !== [];
        }

        $disputeActiveCounts = DisputeRepository::countActiveDisputesForPages($pageIds);

        // Pages a Caution review counts on: they carry no "well regarded"
        // label. ⚠ null = unreadable, and stays null in the bundle: no card
        // gets the label then, and none re-reads it per row.
        $cautionReviewPages = (new VoteRepository())->pagesWithCautionReview($pageIds);

        // Attestation counts run per target_kind group (the table keys
        // on (target_kind, target_id)); page ids are unique across
        // groups so a flat merge is collision-free.
        $attestationRepo  = new AttestationRepository();
        $activeCounts     = [];
        $revokedCounts    = [];
        foreach ($idsByTargetKind as $targetKind => $targetIds) {
            $activeCounts  += $attestationRepo->countActiveByTargets($targetKind, $targetIds);
            $revokedCounts += $attestationRepo->countRevokedByTargets($targetKind, $targetIds);
        }

        $validatorRows = $validatorPageIds !== []
            ? ValidatorRepository::findCardRowsByPageIds($validatorPageIds)
            : [];

        // Auto-imported logo URLs, batched across all validator pages in
        // two queries. resolvePageAvatarUrl reads this instead of calling
        // findLogoByPageId per card — a validator whose card row carries an
        // empty logo (wallet-link row present, logo only on a meta-bound
        // validator) used to fall through to 2 per-page queries.
        $validatorLogos = $validatorPageIds !== []
            ? ValidatorRepository::findLogosByPageIds($validatorPageIds)
            : [];

        $pageEntities = WalletRepository::resolveEntitiesForPages($pageIds);

        // Each validator page's delegator community. Flat: three queries for
        // the whole grid, one when no card on it has a community.
        $delegatorGroups = $validatorRows !== []
            ? DelegatorGroupView::groupsForPages($validatorRows)
            : [];

        // ── 3.5 The verified operator of every validator page ───────
        // ONE resolution, read four ways: the public owner_verification
        // badge (owner_methods), operator branding (operator_profiles),
        // every validator card's operator decision (page_operators, through
        // ValidatorPageOperatorAuthority::decideFromPrefetch()) and, when
        // the surface is armed, validator messaging (page_operators too).
        //
        // ⚠ page_operators is NOT behind the messaging switch any more: the
        // card's operator decision needs it whatever messaging does, and
        // without it a signed-in grid paid two to four queries per
        // validator card. It costs nothing extra: this resolution always
        // ran, for the badge and the branding.
        $operatorsResolved = self::resolveValidatorOperators($validatorPageIds);
        $pageOperators     = $operatorsResolved['page_operators'];
        $profileOperators  = $operatorsResolved['operators'];
        $ownerMethods      = $operatorsResolved['methods'];
        $operatorProfiles  = $validatorPageIds !== []
            ? (new OperatorProfileRepository())->findPublicForResolvedPages($profileOperators)
            : [];

        // Prime logo attachment rows as a batch so public operator branding
        // does not add one attachment query per card in directory results.
        $operatorLogoIds = [];
        foreach ($operatorProfiles as $profile) {
            $logoId = $profile['logo_attachment_id'] ?? null;
            if (is_int($logoId) && $logoId > 0) {
                $operatorLogoIds[$logoId] = true;
            }
        }
        if ($operatorLogoIds !== []) {
            _prime_post_caches(array_keys($operatorLogoIds), false, true);
        }

        // ── 3.6 Validator messaging (viewer-independent half) ───────
        // First-activation presence for the validator pages on this page of
        // results: one flat query, skipped entirely when the surface is
        // disarmed. The operator it routes to is page_operators above.
        $pageActivations = [];
        $messagingArmed  = $validatorPageIds !== [] && MessagesService::validatorMessagingEnabled();
        if ($messagingArmed) {
            foreach (ValidatorMsgActivationRepository::getByPageIds($validatorPageIds) as $activatedPageId => $_row) {
                $pageActivations[$activatedPageId] = true;
            }
        }

        // ── 4. Viewer-keyed batches (skipped entirely for anon) ─────
        $viewerClaims       = [];
        $viewerTeamRoles    = [];
        $viewerVotes        = [];
        $viewerAttestations = [];
        $endorseEligibility = [];
        if ($viewerId > 0) {
            $plugin = Plugin::instance();

            $viewerClaims       = ClaimRepository::getUserClaimsForEntities($viewerId, 'page', $pageIds, PageClaimRolePolicy::OWNER_ROLES);
            // The viewer's ACTIVE team roles on these pages
            // (viewer_page_role): the team's own read, never an owner read.
            $viewerTeamRoles    = ClaimRepository::activeTeamRolesOnPages($viewerId, $pageIds);
            $viewerVotes        = (new VoteRepository())->getVotedPageIdsForVoter($viewerId, $pageIds);
            // viewer_has_endorsed is derived from viewer_attestations below
            // (vouch slot non-null) — no separate endorsements batch since
            // the legacy endorsements-table retirement.
            foreach ($idsByTargetKind as $targetKind => $targetIds) {
                $viewerAttestations += $attestationRepo->findActiveByAttestorForTargets(
                    $viewerId,
                    $targetKind,
                    $targetIds
                );
            }
            $endorseEligibility = $plugin->endorsementService()
                ->getEndorseEligibilityForPages($viewerId, $pageIds);
        }

        $operatorIds = [];
        foreach ($pageOperators as $resolution) {
            if ($resolution['user_id'] !== null) {
                $operatorIds[$resolution['user_id']] = true;
            }
        }

        // Which of the resolved operators no card says anything about to
        // this viewer (signed-out readers included): one read for the whole
        // grid, none without an operator. NOT behind the messaging switch,
        // because the verification badge follows it too.
        $withheldOperators = array_fill_keys(
            ProfileAccess::suspendedAuthorsHiddenFrom(array_keys($operatorIds), $viewerId),
            true
        );

        // Viewer-keyed messaging eligibility, keyed BACK to page ids.
        // One canMessageMany call over the distinct resolved operators
        // (sender gates resolve once, one blocked-set query, friends
        // fetched lazily) — flat regardless of per_page. Anon gets the
        // empty map per the bundle convention; CardViewService's
        // per-card fallback short-circuits with zero queries.
        //
        // ⚠ Gated on the messaging switch EXPLICITLY. page_operators used to
        // be empty whenever messaging was disarmed, which gated this block
        // by accident; it now holds every validator page (the card's
        // operator decision reads it), so without $messagingArmed a
        // signed-in grid would run the sender gates, the blocked set and
        // the friends read for a surface that is switched off.
        $messageEligibility = [];
        if ($viewerId > 0 && $messagingArmed && $operatorIds !== []) {
            $byUser = MessagesService::canMessageMany($viewerId, array_keys($operatorIds));
            foreach ($pageOperators as $opPageId => $resolution) {
                $operatorId = $resolution['user_id'];
                if ($operatorId !== null && isset($byUser[$operatorId])) {
                    $messageEligibility[$opPageId] = $byUser[$operatorId];
                }
            }
        }

        // F-255: the viewer's watch handle per page card — two bounded IN()
        // reads for the whole page, whatever the watchlist size. Anon gets
        // the empty map per the bundle convention.
        $viewerWatches = $viewerId > 0
            ? Plugin::instance()->viewerWatchResolver()->forPages($viewerId, $pageIds)
            : [];

        return [
            'read_models'                => $readModels,
            'read_models_unreadable'     => $readModelsUnreadable,
            'claimed_pages'              => $claimedPages,
            'viewer_claims'              => $viewerClaims,
            'viewer_votes'               => $viewerVotes,
            'viewer_watches'             => $viewerWatches,
            'viewer_attestations'        => $viewerAttestations,
            'endorse_eligibility'        => $endorseEligibility,
            'dispute_active_counts'      => $disputeActiveCounts,
            'attestation_active_counts'  => $activeCounts,
            'attestation_revoked_counts' => $revokedCounts,
            'caution_review_pages'       => $cautionReviewPages,
            'validator_rows'             => $validatorRows,
            'validator_logos'            => $validatorLogos,
            'operator_profiles'          => $operatorProfiles,
            'page_entities'              => $pageEntities,
            'page_operators'             => $pageOperators,
            'withheld_operators'         => $withheldOperators,
            'owner_methods'              => $ownerMethods,
            'viewer_team_roles'          => $viewerTeamRoles,
            'page_activations'           => $pageActivations,
            'message_eligibility'        => $messageEligibility,
            'delegator_groups'           => $delegatorGroups,
        ];
    }

    /**
     * The verified operator of EVERY validator page in the bundle, from the
     * resolver `ValidatorPageOperatorAuthority::decide()` itself uses
     * (`ClaimRepository::resolveOperators()`, here through its batch form).
     *
     * `page_operators` has an entry for every page, UNCLAIMED filled in where
     * the batch had none (the batch leaves unclaimed pages out; the point
     * resolver answers UNCLAIMED for them). A card reads it only when its
     * page HAS an entry, so a page this did not resolve falls back to the
     * live decision rather than reading as unclaimed.
     *
     * Chunked because the resolver answers only the first
     * OPERATOR_RESOLVE_CHUNK ids it is given. Every producer passes fewer
     * today (cards ≤ 50 a page); the chunks are what keep "every page has an
     * entry" true if one ever passes more.
     *
     * `operators` and `methods` are the resolver's own answer, unfilled, for
     * the branding read and the owner badge exactly as before.
     *
     * @param list<int> $validatorPageIds
     * @return array{
     *     page_operators: array<int, array{state: string, user_id: int|null}>,
     *     operators: array<int, array{state: string, user_id: int|null}>,
     *     methods: array<int, list<string>>
     * }
     */
    private static function resolveValidatorOperators(array $validatorPageIds): array
    {
        $operators = [];
        $methods   = [];
        foreach (array_chunk($validatorPageIds, self::OPERATOR_RESOLVE_CHUNK) as $chunk) {
            $resolved  = ClaimRepository::resolveVerifiedOperatorsWithMethodsForPages($chunk);
            $operators += $resolved['operators'];
            $methods   += $resolved['methods'];
        }

        $pageOperators = [];
        foreach ($validatorPageIds as $pageId) {
            $pageOperators[$pageId] = $operators[$pageId]
                ?? ['state' => ClaimRepository::OPERATOR_UNCLAIMED, 'user_id' => null];
        }

        return [
            'page_operators' => $pageOperators,
            'operators'      => $operators,
            'methods'        => $methods,
        ];
    }
}
