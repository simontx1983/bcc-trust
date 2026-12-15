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
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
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
 * @phpstan-import-type PageIdentity from \BCC\Trust\Core\Services\CardViewService
 * @phpstan-import-type CommunityControlFacts from DelegatorGroupView
 * @phpstan-type OperatorProfile array{brand_name:string,bio:string,website_url:string,x_url:string,discord_url:string,telegram_url:string,logo_attachment_id:int|null}
 * @phpstan-type IdentityParts array{posts:array<int,\WP_Post>,page_types:array<int,string>,validator_rows:array<int,list<ValidatorCardRow>>,validator_logos:array<int,string>,operator_profiles:array<int,OperatorProfile>}
 * @phpstan-type ValidatorBranding array{validator_rows:array<int,list<ValidatorCardRow>>,validator_logos:array<int,string>,operators:array<int,array{state:string,user_id:int|null}>,methods:array<int,list<string>>,operator_profiles:array<int,OperatorProfile>}
 *
 * The bundle CardViewService::getPageCard() reads. Every key is ALWAYS
 * present; viewer-keyed maps (viewer_claims / viewer_votes /
 * viewer_attestations / endorse_eligibility) are empty arrays when
 * `$viewerId <= 0`, so consumers short-circuit to the empty-map default
 * rather than falling back to per-card queries. viewer_has_endorsed is
 * derived from viewer_attestations (vouch slot) — there is no separate
 * endorsements batch since the legacy endorsements-table retirement.
 *
 * @phpstan-type PageCardPrefetchBundle array{
 *   posts: array<int,\WP_Post>,
 *   page_types: array<int,string>,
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
 *   validator_rows: array<int, list<ValidatorCardRow>>,
 *   validator_logos: array<int, string>,
 *   operator_profiles: array<int, array{brand_name: string, bio: string, website_url: string, x_url: string, discord_url: string, telegram_url: string, logo_attachment_id: int|null}>,
 *   page_entities: array<int, array{entity_type: string, entity_id: int}>,
 *   page_operators: array<int, array{state: string, user_id: int|null}>,
 *   owner_methods: array<int, list<string>>,
 *   viewer_team_roles: array<int, string>,
 *   page_activations: array<int, true>,
 *   message_eligibility: array<int, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>,
 *   delegator_groups: array<int, array{id: int, slug: string, url: string, min_stake: string, min_stake_display: string|null, validator: array{id: int, name: string, chain_slug: string, chain_name: string}}>,
 *   validator_tool_facts: array{contexts:array<int,PagePowerContext|null>,community:array<int,CommunityControlFacts>}
 * }
 */
final class PageCardPrefetcher
{
    /** Invocation-only controls, shared by direct and prefetched Cards.
     * @param list<int> $pageIds
     * @return array{contexts:array<int,PagePowerContext|null>,community:array<int,CommunityControlFacts>}
     */
    public static function validatorToolFacts(array $pageIds, int $viewerId): array
    {
        $out = ['contexts' => [], 'community' => []];
        if ($pageIds === [] || $viewerId <= 0 || !function_exists('get_current_user_id') || get_current_user_id() !== $viewerId) {
            return $out;
        }
        try {
            $pairs = array_map(static fn(int $page): array => ['page_id' => $page, 'user_id' => $viewerId], $pageIds);
            $facts = PagePowerAccess::readForPairs($pairs);
            $owners = [];
            foreach ($pageIds as $page) {
                $context = $facts['contexts'][$page . ':' . $viewerId] ?? null;
                $out['contexts'][$page] = $context;
                if ($context !== null && $context->may('edit_community') && $context->ownerUserId !== null && $context->ownerUserId > 0) {
                    $owners[$page] = $context->ownerUserId;
                }
            }
            $out['community'] = DelegatorGroupView::controlFactsForPages($owners);
        } catch (RepositoryReadFailure|RelationshipRefusal) {
            // Unknown optional community facts deny community actions. Keep
            // already-confirmed powers for independent tools in this read.
        }
        return $out;
    }
    /**
     * Named identities for the current viewer from a caller's confirmed
     * published-page facts. Scope-only/unpublished facts never enter here.
     * No per-row control or authority resolver, and no single-card fallback.
     *
     * @param array<int,int> $publishedPages page => actual post author
     * @return array<int,PageIdentity>
     */
    public static function identitiesForPublishedPages(array $publishedPages, int $viewerId): array
    {
        if ($publishedPages === [] || count($publishedPages) > PageAccess::HIDDEN_LIST_CAP
            || !function_exists('get_current_user_id') || $viewerId !== get_current_user_id()
        ) {
            return [];
        }
        $pairs = [];
        foreach ($publishedPages as $id => $author) {
            if ($id <= 0 || $author < 0) {
                return [];
            }
            $pairs[] = ['page_id' => $id, 'user_id' => $viewerId];
        }
        try {
            // This is the ACTUAL request viewer's canonical exemption. It
            // must never be used when evaluating another content author.
            $visible = ProfileAccess::viewerIsExemptFromVisibility()
                ? array_fill_keys(array_keys($publishedPages), true)
                : null;
            if ($visible === null) {
                $byPair = PageAccess::visiblePairs($pairs, $publishedPages);
                if ($byPair === null) {
                    return [];
                }
                $visible = [];
                foreach ($publishedPages as $id => $_author) {
                    if (($byPair[$id . ':' . $viewerId] ?? false) === true) {
                        $visible[$id] = true;
                    }
                }
            }
            if ($visible === []) {
                return [];
            }
            $prefetched = self::primeIdentityParts(array_keys($visible));
            $cards = Plugin::instance()->cardViewService();
            $out = [];
            foreach ($visible as $id => $_admitted) {
                $identity = $cards->getPageIdentityForList('validator', $id, $prefetched);
                if ($identity !== null) {
                    $out[$id] = $identity;
                }
            }
            return $out;
        } catch (RepositoryReadFailure) {
            return [];
        }
    }

    /**
     * Only the existing identity inputs, without Card controls or scores.
     * Read the caches just primed by the bounded WP batches directly: a cache
     * miss is unreadable, never permission to fall back to a query per page.
     *
     * @param list<int> $pageIds
     * @return IdentityParts
     */
    private static function primeIdentityParts(array $pageIds): array
    {
        _prime_post_caches($pageIds, false, true);
        $posts = [];
        $types = [];
        $attachments = [];
        foreach ($pageIds as $pageId) {
            $cached = wp_cache_get($pageId, 'posts');
            $meta = wp_cache_get($pageId, 'post_meta');
            if (!is_object($cached) || !is_array($meta)
                || !isset($cached->ID, $cached->post_type, $cached->post_status, $cached->post_title, $cached->post_name)
                || !(is_int($cached->ID) || is_string($cached->ID) && ctype_digit($cached->ID))
                || (int) $cached->ID !== $pageId || !is_string($cached->post_type)
                || !is_string($cached->post_status) || !is_string($cached->post_title) || !is_string($cached->post_name)
                || $cached->post_type !== 'peepso-page' || $cached->post_status !== 'publish'
            ) {
                continue;
            }
            $storedType = $meta['_bcc_page_type'] ?? [];
            $thumbnail = $meta['_thumbnail_id'] ?? [];
            if (!is_array($storedType) || !is_array($thumbnail)) {
                continue;
            }
            $type = $storedType[0] ?? '';
            $thumb = $thumbnail[0] ?? '0';
            if (!is_string($type) || !(is_int($thumb) || is_string($thumb) && ($thumb === '' || ctype_digit($thumb)))) {
                continue;
            }
            $posts[$pageId] = $cached instanceof \WP_Post ? $cached : new \WP_Post($cached);
            $types[$pageId] = $type;
            if ((int) $thumb > 0) {
                $attachments[$pageId][] = (int) $thumb;
            }
        }
        $validatorIds = array_keys(array_filter($types, static fn(string $type): bool => PageTypeMap::kindForStoredPageType($type) === 'validator'));
        $branding = ['validator_rows' => [], 'validator_logos' => [], 'operator_profiles' => []];
        foreach (array_chunk($validatorIds, 50) as $chunk) {
            $rows = ValidatorRepository::findCardRowsByPageIdsStrict($chunk);
            $logos = ValidatorRepository::findLogosByPageIdsStrict($chunk);
            $operators = ClaimRepository::resolveVerifiedOperatorForPagesStrict($chunk);
            $profiles = (new OperatorProfileRepository())->findPublicForResolvedPagesStrict($operators);
            if ($rows === null || $logos === null || $profiles === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page identity branding is unavailable.');
            }
            $branding['validator_rows'] += $rows;
            $branding['validator_logos'] += $logos;
            $branding['operator_profiles'] += $profiles;
        }
        foreach ($branding['operator_profiles'] as $pageId => $profile) {
            $logo = $profile['logo_attachment_id'];
            if ($logo !== null && $logo > 0) {
                $attachments[$pageId][] = $logo;
            }
        }
        if ($attachments !== []) {
            _prime_post_caches(array_values(array_unique(array_merge(...array_values($attachments)))), false, true);
        }
        foreach ($attachments as $pageId => $pageAttachments) {
            foreach ($pageAttachments as $attachment) {
                if (!is_object(wp_cache_get($attachment, 'posts')) || !is_array(wp_cache_get($attachment, 'post_meta'))) {
                    unset($posts[$pageId], $types[$pageId]);
                    break;
                }
            }
        }
        return ['posts' => $posts, 'page_types' => $types, 'validator_rows' => $branding['validator_rows'],
            'validator_logos' => $branding['validator_logos'], 'operator_profiles' => $branding['operator_profiles']];
    }

    /** The same bounded validator branding producers for full and slim Cards.
     * @param list<int> $validatorPageIds
     * @return ValidatorBranding
     */
    private static function validatorBranding(array $validatorPageIds): array
    {
        $rows = $validatorPageIds !== [] ? ValidatorRepository::findCardRowsByPageIds($validatorPageIds) : [];
        $logos = $validatorPageIds !== [] ? ValidatorRepository::findLogosByPageIds($validatorPageIds) : [];
        $resolved = $validatorPageIds !== []
            ? ClaimRepository::resolveVerifiedOperatorsWithMethodsForPages($validatorPageIds)
            : ['operators' => [], 'methods' => []];
        $profiles = $validatorPageIds !== []
            ? (new OperatorProfileRepository())->findPublicForResolvedPages($resolved['operators']) : [];
        $logoIds = [];
        foreach ($profiles as $profile) {
            $logoId = $profile['logo_attachment_id'];
            if ($logoId !== null && $logoId > 0) {
                $logoIds[$logoId] = true;
            }
        }
        if ($logoIds !== []) {
            _prime_post_caches(array_keys($logoIds), false, true);
        }
        return ['validator_rows' => $rows, 'validator_logos' => $logos, 'operators' => $resolved['operators'],
            'methods' => $resolved['methods'], 'operator_profiles' => $profiles];
    }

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
            'posts'                      => [],
            'page_types'                 => [],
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
            'validator_rows'             => [],
            'validator_logos'            => [],
            'operator_profiles'          => [],
            'page_entities'              => [],
            'page_operators'             => [],
            'owner_methods'              => [],
            'viewer_team_roles'          => [],
            'page_activations'           => [],
            'message_eligibility'        => [],
            'delegator_groups'           => [],
            'validator_tool_facts'        => ['contexts' => [], 'community' => []],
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
        $posts = [];
        foreach ($pageIds as $pageId) {
            $post = get_post($pageId);
            if ($post instanceof \WP_Post) {
                if ((int) $post->ID === $pageId) {
                    $posts[$pageId] = $post;
                }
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
        }
        if ($thumbIds !== []) {
            _prime_post_caches(array_keys($thumbIds), false, true);
        }

        // ── 2. Group pages by attestation target_kind ───────────────
        // `_bcc_page_type` is cached now; the '' → 'builder' default
        // mirrors CardViewService::getPageCard / PageReadModelRepository.
        $idsByTargetKind  = [];
        $validatorPageIds = [];
        $pageTypes = [];
        foreach ($pageIds as $pageId) {
            $pageTypes[$pageId] = (string) get_post_meta($pageId, '_bcc_page_type', true);
            $kind = PageTypeMap::kindForStoredPageType($pageTypes[$pageId]);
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

        $branding = self::validatorBranding($validatorPageIds);
        $validatorRows = $branding['validator_rows'];

        // Auto-imported logo URLs, batched across all validator pages in
        // two queries. resolvePageAvatarUrl reads this instead of calling
        // findLogoByPageId per card — a validator whose card row carries an
        // empty logo (wallet-link row present, logo only on a meta-bound
        // validator) used to fall through to 2 per-page queries.
        $validatorLogos = $branding['validator_logos'];

        $pageEntities = WalletRepository::resolveEntitiesForPages($pageIds);

        // Each validator page's delegator community. Flat: three queries for
        // the whole grid, one when no card on it has a community.
        $delegatorGroups = $validatorRows !== []
            ? DelegatorGroupView::groupsForPages($validatorRows)
            : [];

        // ── 3.5 Validator messaging (viewer-independent half) ───────
        // Deterministic operator resolution + first-activation presence
        // for the validator pages on this page of results. Two flat
        // queries; unclaimed/never-activated pages cost nothing extra
        // downstream. Skipped entirely when the surface is disarmed.
        $pageOperators   = [];
        $pageActivations = [];
        // The same single resolution, now also carrying how each page's
        // owner proved it (the public owner_verification badge).
        $profileOperators = $branding['operators'];
        $ownerMethods     = $branding['methods'];
        $operatorProfiles = $branding['operator_profiles'];

        if ($validatorPageIds !== [] && MessagesService::validatorMessagingEnabled()) {
            $pageOperators = $profileOperators;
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

        // Viewer-keyed messaging eligibility, keyed BACK to page ids.
        // One canMessageMany call over the distinct resolved operators
        // (sender gates resolve once, one blocked-set query, friends
        // fetched lazily) — flat regardless of per_page. Anon gets the
        // empty map per the bundle convention; CardViewService's
        // per-card fallback short-circuits with zero queries.
        $messageEligibility = [];
        if ($viewerId > 0 && $pageOperators !== []) {
            $operatorIds = [];
            foreach ($pageOperators as $resolution) {
                if ($resolution['user_id'] !== null) {
                    $operatorIds[$resolution['user_id']] = true;
                }
            }
            if ($operatorIds !== []) {
                $byUser = MessagesService::canMessageMany($viewerId, array_keys($operatorIds));
                foreach ($pageOperators as $opPageId => $resolution) {
                    $operatorId = $resolution['user_id'];
                    if ($operatorId !== null && isset($byUser[$operatorId])) {
                        $messageEligibility[$opPageId] = $byUser[$operatorId];
                    }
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
            'posts'                      => $posts,
            'page_types'                 => $pageTypes,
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
            'validator_rows'             => $validatorRows,
            'validator_logos'            => $validatorLogos,
            'operator_profiles'          => $operatorProfiles,
            'page_entities'              => $pageEntities,
            'page_operators'             => $pageOperators,
            'owner_methods'              => $ownerMethods,
            'viewer_team_roles'          => $viewerTeamRoles,
            'page_activations'           => $pageActivations,
            'message_eligibility'        => $messageEligibility,
            'delegator_groups'           => $delegatorGroups,
            'validator_tool_facts'        => self::validatorToolFacts($validatorPageIds, $viewerId),
        ];
    }
}
