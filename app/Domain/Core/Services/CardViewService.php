<?php
/**
 * Card View Service — composes the GET /bcc/v1/cards/:type/:id response
 * per contract §L5 + §C1.
 *
 * The endpoint is polymorphic: one stable shape, four card kinds. The
 * frontend's <CardFactory> reads `card_kind` and dispatches to the right
 * face — but the outer envelope is identical across kinds.
 *
 * Card kind → backing entity (V1 mapping):
 *   validator → peepso-page CPT, _bcc_page_type='validator'
 *   project   → peepso-page CPT, _bcc_page_type='builder'
 *   creator   → peepso-page CPT, _bcc_page_type='nft'
 *   member    → wp_users + bcc_handle
 *
 * The "project → builder" and "creator → nft" maps are V1 backward-compat
 * with the existing CPT slugs introduced by blue-collar-crypto-peepso-
 * integration. The contract uses the canonical kind names so the frontend
 * stays stable; the server hides the legacy slug.
 *
 * Phase 1 stubs documented inline:
 *   - crest.background            → "kind:*" (page cards) / "tier:*" (member cards)
 *                                                        (real chain / colour theme deferred to onchain wiring)
 *   - stats[uptime|commission|*]  → omitted              (validator-specific signals deferred)
 *
 * Previously stubbed, now wired (kept for changelog clarity):
 *   - flags     → buildFlags() routes through UserViewService::
 *                 flagsForViewer (VIEWER-GATED — the member and admins
 *                 only, F-582), never resolveFlags directly;
 *                 page cards derive from `post_author` (the page owner),
 *                 member cards from the user themselves. V1 contract is
 *                 `string[]` of slugs (NOT the legacy {code,message,severity}
 *                 object the typedef previously declared).
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Announcements\AnnouncementCapabilityResolver;
use BCC\Trust\Core\Announcements\AnnouncementFeature;
use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Onchain\Services\DelegatorGroupView;
use BCC\Trust\Onchain\Services\ValidatorClaimSupport;
use BCC\Trust\Onchain\Services\ValidatorPageMinter;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Core\PeepSo\PeepSoMediaCache;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\CountPrivacy;
use BCC\Trust\Core\Support\MemberCardPrefetcher;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Services\DisputeVoteService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageCoverUrl;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\Permission as PermissionShape;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Core\Support\ScoreState;
use BCC\Trust\Core\ValueObjects\OwnerVerification;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\ValidatorMsgActivationRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ValidatorPageFacts;
use BCC\Trust\Onchain\Support\OperatorLinkRules;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type PageReadModelRow from PageReadModelRepository
 * @phpstan-import-type ClaimRow from ClaimRepository
 * @phpstan-import-type ValidatorCardRow from ValidatorRepository
 * @phpstan-type Flag string
 * @phpstan-type Stat array{key: string, label: string, value: string, raw: int|float|string, format: string}
 * @phpstan-type Permission array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
 * @phpstan-type Action array{method: string, href: string, body?: array<string, mixed>, idempotent: bool, requires_auth: bool}
 *
 * The page-card prefetch bundle produced by
 * Support\PageCardPrefetcher::primeFor(). Keys are optional here (the
 * consumer falls back to single-page queries per key) even though the
 * prefetcher always emits all of them — partial-bundle safety mirrors
 * how getSummary treats the MemberSummaryPrefetcher map.
 *
 * @phpstan-type PageCardPrefetch array{
 *   read_models?: array<int, PageReadModelRow>,
 *   claimed_pages?: array<int, bool>,
 *   viewer_claims?: array<int, ClaimRow>,
 *   viewer_votes?: array<int, true>,
 *   viewer_attestations?: array<int, array{vouch: object|null, stand_behind: object|null}>,
 *   endorse_eligibility?: array<int, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>,
 *   dispute_active_counts?: array<int, int>,
 *   attestation_active_counts?: array<int, int>,
 *   attestation_revoked_counts?: array<int, int>,
 *   caution_review_pages?: array<int, true>|null,
 *   validator_rows?: array<int, list<ValidatorCardRow>>,
 *   operator_profiles?: array<int, array{brand_name: string, bio: string, website_url: string, x_url: string, discord_url: string, telegram_url: string, youtube_url: string, links: string, logo_attachment_id: int|null}>,
 *   page_entities?: array<int, array{entity_type: string, entity_id: int}>,
 *   page_operators?: array<int, array{state: string, user_id: int|null}>,
 *   withheld_operators?: array<int, true>,
 *   delegator_groups?: array<int, array{id: int, slug: string, url: string, min_stake: string, min_stake_display: string|null, validator: array{id: int, name: string, chain_slug: string, chain_name: string}}>
 * }
 *
 * Already-loaded group data the community-card composer consumes. Both
 * producers (GroupsDiscoveryEndpoint list rows, GroupsService::getGroup
 * detail composition) have every key in hand before calling — the
 * composer performs ZERO queries (pure composition), so adding a card
 * to a page of discovery items costs nothing beyond the two batched
 * per-page reads the endpoint already does: viewer membership, and the
 * group covers ({@see GroupCoverUrlRepository::forGroups()}).
 *
 * @phpstan-type CommunityGroupData array{
 *   group_id: int,
 *   slug: string,
 *   name: string,
 *   type: string,
 *   privacy: string,
 *   member_count: int,
 *   description: string|null,
 *   image_url: string|null,
 *   cover_photo_url?: string|null,
 *   verification: array{kind: string, label: string}|null,
 *   collection_stats: array<string, mixed>|null,
 *   chain_tag: string|null,
 *   trust_min: int|null,
 *   viewer_is_member: bool,
 *   posts_last_7d: int|null,
 *   active_members_7d?: int|null,
 *   hall_kind?: 'chain'|'topic'|null,
 *   topic_label?: string|null,
 *   validator_count?: int|null,
 *   can_join?: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
 *   can_request_join?: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
 *   viewer_membership_status?: string|null
 * }
 */
final class CardViewService
{
    // KIND_TO_PAGE_TYPE moved to Support\PageTypeMap (single source of
    // truth shared with WatchingService, which uses the reverse direction).

    // Frontend URL prefix moved to CardUrlMap (single source of truth
    // shared with WatchingService — see §C2 watching-Phase-1 corrections).

    public function __construct(
        private readonly PageReadModelRepository $pageReadModelRepo,
        private readonly ReputationRepository $reputationRepo,
        private readonly Capability\CapabilityResolver $capabilityResolver,
        private readonly VoteService $voteService,
        private readonly EndorsementService $endorsementService,
        private readonly AttestationService $attestationService,
        private readonly NewEntityReputationVelocityCap $newEntityVelocityCap,
        private readonly DivergenceStateClassifier $divergenceClassifier,
        private readonly UserViewService $userViewService,
        private ?ViewerWatchResolver $viewerWatchResolver = null,
        private ?PublicProfileIndex $publicIndex = null
    ) {
    }

    /**
     * F-255: built lazily (no Plugin.php wiring change, and suites that
     * construct this class without it keep working); injected by tests.
     */
    private function viewerWatches(): ViewerWatchResolver
    {
        return $this->viewerWatchResolver ??= \BCC\Trust\Core\Plugin::instance()->viewerWatchResolver();
    }

    /** Built lazily, like the watch resolver above. */
    private function publicIndex(): PublicProfileIndex
    {
        return $this->publicIndex ??= \BCC\Trust\Core\Plugin::instance()->publicProfileIndex();
    }

    /**
     * Build the Card view-model. Returns null when the entity doesn't
     * resolve.
     *
     * @return array<string, mixed>|null
     */
    public function getCard(string $type, string $id, int $viewerId): ?array
    {
        $card = match ($type) {
            'validator', 'project', 'creator' => $this->getPageCard($type, $id, $viewerId),
            'member'                          => $this->getMemberCard($id, $viewerId),
            default                           => null,
        };

        return $card === null ? null : $this->withOneCardPermissions($card, $viewerId);
    }

    /**
     * The member card on that member's own profile: the list card plus the
     * permissions of withOneCardPermissions().
     *
     * @param array<string, mixed>|null $prefetched
     * @return array<string, mixed>|null
     */
    public function getMemberCardForProfile(int $userId, int $viewerId, ?array $prefetched): ?array
    {
        $card = $this->getMemberCardByUserId($userId, $viewerId, $prefetched);

        return $card === null ? null : $this->withOneCardPermissions($card, $viewerId);
    }

    /**
     * The two permissions that cost reads per page. Their forms only open
     * from a page or a profile, so every list keeps what the builders set.
     *
     * `can_review_caution`: may this viewer give a caution review here, and
     * with how many of their own points. Same answer as a click
     * (VoteEligibilityChecker::downvotePermission()), behind `can_review`.
     *
     * `can_open_dispute`: for the owner, what would stop a new dispute now.
     *
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function withOneCardPermissions(array $card, int $viewerId): array
    {
        $pageId = (int) ($card['review_target_id'] ?? $card['id']);
        if ($card['permissions']['can_open_dispute']['allowed']) {
            $card['permissions']['can_open_dispute'] = self::openDisputePermission($pageId, $viewerId);
        }

        $card = $this->withOwnReviewState($card, $viewerId, $pageId);

        /** @var Permission $review */
        $review = $card['permissions']['can_review'];

        $card['permissions']['can_review_caution'] = $review['allowed']
            ? $this->voteService->downvotePermission($viewerId, $pageId)
            : VotingPointsDTO::onEntry($review, null);

        return $card;
    }

    /**
     * `viewer_review_disputed`: only ever about the viewer's own review. And
     * `can_review` says no when a dispute about it would refuse the write,
     * with `next_action_at` when a date ends that.
     *
     * When it could not be read, the field is absent and `can_review` stays:
     * the write asks again. It is absent too when a dispute runs about a
     * review that isn't there any more.
     *
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function withOwnReviewState(array $card, int $viewerId, int $pageId): array
    {
        $hasReviewed = $card['viewer_has_reviewed'] === true;
        if ($viewerId <= 0 || (!$hasReviewed && !$card['permissions']['can_review']['allowed'])) {
            return $card;
        }
        $own = $this->voteService->ownReviewState($viewerId, $pageId);
        if ($own === null) {
            return $card;
        }

        if ($hasReviewed || !$own['disputed']) {
            $card['viewer_review_disputed'] = $own['disputed'];
        }
        if ($own['refusal'] !== null && $card['permissions']['can_review']['allowed']) {
            $card['permissions']['can_review'] = self::deny($own['refusal']->getMessage(), $own['refusal']->reason() ?? 'not_allowed')
                + ['next_action_at' => $own['refusal']->nextActionAt];
        }

        return $card;
    }

    // ──────────────────────────────────────────────────────────────────
    // Page-cards (validator / project / creator)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Public list accessor — mirror of getMemberCardForList for the
     * page kinds. The two list producers (cards directory, onboarding
     * suggestions) call this per page with a shared
     * `PageCardPrefetcher::primeFor()` bundle so the per-card signal
     * hydration inside getPageCard doesn't N+1. Thin wrapper over
     * getPageCard; exists so callers don't reach into a private method.
     *
     * @param array<string, mixed>|null $prefetched
     * @phpstan-param PageCardPrefetch|null $prefetched
     * @return array<string, mixed>|null
     */
    public function getPageCardForList(string $kind, int $pageId, int $viewerId, ?array $prefetched): ?array
    {
        return $this->getPageCard($kind, (string) $pageId, $viewerId, $prefetched);
    }

    /**
     * `$prefetched` (when non-null) is the shared PageCardPrefetcher
     * bundle; every per-card read below prefers its map and falls back
     * to the existing single-page query when the key is absent — the
     * same prefer-prefetched contract UserViewService::getSummary uses,
     * so single-card callers (CardsEndpoint, MemberProfileComposer)
     * keep working with no prefetch ceremony.
     *
     * @param array<string, mixed>|null $prefetched
     * @phpstan-param PageCardPrefetch|null $prefetched
     * @return array<string, mixed>|null
     */
    private function getPageCard(string $kind, string $id, int $viewerId, ?array $prefetched = null): ?array
    {
        $expectedPageType = PageTypeMap::KIND_TO_PAGE_TYPE[$kind] ?? null;
        if ($expectedPageType === null) {
            return null;
        }

        $post = self::resolvePagePost($id);
        if ($post === null) {
            return null;
        }

        // ⚠ SECRET PAGES on the single card (no prefetch bundle: only
        // getCard() calls this way). A viewer PageAccess refuses gets the same
        // null, and so the same 404, as for a page that does not exist. List
        // callers pass a bundle and take their ids from discovery queries that
        // already apply PeepSoPagePrivacy::notSecretSql(), so they skip this
        // per-page read rather than pay one query per card.
        if ($prefetched === null && !PageAccess::viewerMaySee($post, $viewerId)) {
            return null;
        }

        $actualPageType = (string) get_post_meta($post->ID, '_bcc_page_type', true);
        // The default for legacy pages without the meta is 'builder' —
        // mirror PageReadModelRepository::COLUMNS default.
        if ($actualPageType === '') {
            $actualPageType = 'builder';
        }
        if ($actualPageType !== $expectedPageType) {
            // URL kind doesn't match the page's actual type — return 404
            // rather than serve a mistyped card.
            return null;
        }

        $pageId = (int) $post->ID;

        // ⚠⚠ THREE OUTCOMES, NOT TWO: the row, "not projected", and "the
        // read did not run". `$rm === null` cannot tell the last two apart
        // (F-101), and `$scoreState` is the field that must not guess —
        // see {@see \BCC\Trust\Core\Support\ScoreState}. The SCORE itself is
        // unchanged in every case, including a failed read, so nothing a
        // client already renders moves.
        if ($prefetched !== null && isset($prefetched['read_models'])) {
            $rm         = $prefetched['read_models'][$pageId] ?? null;
            $rmReadable = empty($prefetched['read_models_unreadable']);
        } else {
            $fetched    = $this->pageReadModelRepo->getByPageIdOrFail($pageId);
            $rmReadable = $fetched !== false;
            $rm         = $rmReadable ? $fetched : null;
        }

        // Not projected is a FACT about the page — `ValidatorPageMinter`
        // seeds no score row, so it is the normal state of every minted
        // validator page, which is the case the directory showed as
        // `Trust 50` on every card. A read we could not trust says nothing.
        if (!$rmReadable) {
            $scoreState = null;
        } else {
            $scoreState = $rm !== null
                ? ScoreState::forReadModel($rm)
                : ScoreState::UNSCORED;
        }

        $tier        = $rm !== null ? (string) $rm->reputation_tier : 'neutral';
        $trustScore  = $rm !== null ? (int) round((float) $rm->trust_score) : 50;
        // PR-7 new-entity velocity cap: clamp entity-card scores to
        // ≤50 for the first 60 days of the entity's existence so a
        // burst of day-one attestations can't pump a fresh page into
        // a high-tier public score before sustained trust is earned.
        // Entity-only; user-account scores are not capped.
        $trustScore  = $this->newEntityVelocityCap->cap($pageId, $trustScore);
        $rep         = ReputationTierMap::resolveReputation($tier);

        $name   = (string) $post->post_title;
        $handle = (string) $post->post_name;

        if ($prefetched !== null && isset($prefetched['claimed_pages'])) {
            $isClaimed = $prefetched['claimed_pages'][$pageId] ?? false;
        } else {
            $isClaimed = self::isPageClaimed($pageId);
        }

        if ($viewerId <= 0) {
            $isClaimedByViewer = false;
        } elseif ($prefetched !== null && isset($prefetched['viewer_claims'])) {
            // Anon-safe by construction: the prefetcher emits an empty
            // map for viewerId<=0, but the gate above already handled
            // that. Same status==='verified' reduction as the fallback.
            $isClaimedByViewer = self::claimRowIsVerified($prefetched['viewer_claims'][$pageId] ?? null);
        } else {
            $isClaimedByViewer = self::viewerHasClaim($viewerId, $pageId);
        }

        // The viewer's role on this page (contract v1.NEXT): `owner` when they
        // hold its verified owner claim, a team role when they hold an ACTIVE
        // team row, else null. A card flag only: every write re-checks.
        if ($viewerId <= 0 || $isClaimedByViewer) {
            $viewerTeamRole = null;
        } elseif ($prefetched !== null && isset($prefetched['viewer_team_roles'])) {
            $viewerTeamRole = $prefetched['viewer_team_roles'][$pageId] ?? null;
        } else {
            $viewerTeamRole = ClaimRepository::activeTeamRolesOnPages($viewerId, [$pageId])[$pageId] ?? null;
        }
        $viewerPageRole = self::viewerPageRole($isClaimedByViewer, $viewerTeamRole);

        if ($viewerId <= 0) {
            $viewerHasReviewed = false;
        } elseif ($prefetched !== null && isset($prefetched['viewer_votes'])) {
            $viewerHasReviewed = isset($prefetched['viewer_votes'][$pageId]);
        } else {
            $viewerHasReviewed = $this->voteService->hasUserVotedPage($pageId, $viewerId);
        }

        // F-255: the viewer's watch on THIS card, so the button never has
        // to find it in the first page of /me/watching (there is no cap on
        // how many things a member watches). Batched by the prefetcher;
        // one resolve on the single-card path.
        if ($viewerId <= 0) {
            $watchFields = ViewerWatchResolver::fieldsFor([], $pageId);
        } elseif ($prefetched !== null && isset($prefetched['viewer_watches'])) {
            $watchFields = ViewerWatchResolver::fieldsFor($prefetched['viewer_watches'], $pageId);
        } else {
            $watchFields = ViewerWatchResolver::fieldsFor($this->viewerWatches()->forPages($viewerId, [$pageId]), $pageId);
        }

        if ($prefetched !== null && isset($prefetched['endorse_eligibility'])) {
            // Anon viewers get an empty prefetch map; the single-page
            // fallback short-circuits to the auth_required shape with
            // zero queries, so the `??` keeps anon byte-identical.
            $endorseEligibility = $prefetched['endorse_eligibility'][$pageId]
                ?? $this->endorsementService->getEndorseEligibility($viewerId, $pageId);
        } else {
            $endorseEligibility = $this->endorsementService->getEndorseEligibility($viewerId, $pageId);
        }

        // §J.6 viewer_attestation — present only for authed viewers.
        // Maps the card kind to the locked target_kind set per §J.1.
        // Always null for anon (the service returns null on viewerId<=0).
        $cardTargetKind = self::cardKindToTargetKind($kind);
        $viewerAttestation = null;
        if ($viewerId > 0 && $cardTargetKind !== null) {
            if ($prefetched !== null && isset($prefetched['viewer_attestations'])) {
                // Batched raw rows shaped through the SAME service
                // method getViewerAttestation uses, so the two paths
                // can never emit divergent shapes.
                $viewerAttestation = $this->attestationService->shapeViewerAttestationFromRows(
                    $prefetched['viewer_attestations'][$pageId] ?? ['vouch' => null, 'stand_behind' => null]
                );
            } else {
                $viewerAttestation = $this->attestationService->getViewerAttestation($viewerId, $cardTargetKind, $pageId);
            }
        }

        // viewer_has_endorsed — since the legacy endorsements-table
        // retirement this is DERIVED from the same viewer-attestation
        // read above: "endorsed" ≡ the viewer holds an active vouch on
        // this card. Field name + false-for-anon semantics unchanged;
        // both single-card and batched paths converge on one source so
        // the boolean can never disagree with viewer_attestation.vouch.
        $viewerHasEndorsed = $viewerAttestation !== null
            && ($viewerAttestation['vouch'] ?? null) !== null;

        // Validator on-chain projection — one shared batch row-set per
        // page feeds claim_target + chains + onchain_signals + the logo
        // step below (replacing 4 per-page queries). `null` = no bundle,
        // helpers fall back to their per-page queries; `[]` = bundle
        // present and the page has no validator rows.
        $validatorRows = ($prefetched !== null && isset($prefetched['validator_rows']))
            ? ($prefetched['validator_rows'][$pageId] ?? [])
            : null;
        // The single card reads the page's chain rows ONCE: `chains` and the
        // chain facts below share them (resolveChains read them itself
        // before). A list card never reads them here.
        $chainRows = ($kind === 'validator' && $prefetched === null)
            ? ValidatorRepository::findAllByPageId($pageId)
            : $validatorRows;
        // Batched auto-logo for the crest step — replaces the per-card
        // findLogoByPageId N+1 when a bundle is present. null in single-card
        // mode so resolvePageAvatarUrl keeps its per-page fallback.
        $validatorLogo = ($prefetched !== null && isset($prefetched['validator_logos']))
            ? ($prefetched['validator_logos'][$pageId] ?? null)
            : null;

        $operatorProfile  = null;
        $ownerMethods     = [];
        $pageOperator     = null;
        $operatorWithheld = false;
        if ($kind === 'validator') {
            if ($prefetched !== null && isset($prefetched['operator_profiles'])) {
                $operatorProfile  = $prefetched['operator_profiles'][$pageId] ?? null;
                $ownerMethods     = $prefetched['owner_methods'][$pageId] ?? [];
                $pageOperator     = $prefetched['page_operators'][$pageId] ?? null;
                $operatorId       = $pageOperator['user_id'] ?? 0;
                $operatorWithheld = isset($prefetched['withheld_operators'][$operatorId]);
            } else {
                $resolved         = ClaimRepository::resolveVerifiedOperatorsWithMethodsForPages([$pageId]);
                $ownerMethods     = $resolved['methods'][$pageId] ?? [];
                $pageOperator     = $resolved['operators'][$pageId] ?? null;
                $operatorProfile  = (new OperatorProfileRepository())
                    ->findPublicForResolvedPages($resolved['operators'])[$pageId] ?? null;
                $operatorId       = $pageOperator['user_id'] ?? 0;
                $operatorWithheld = ProfileAccess::suspendedAuthorsHiddenFrom([$operatorId], $viewerId) !== [];
            }
            // The card of a withheld operator says about them what a page
            // with competing claims says: nothing, the badge included.
            if ($operatorWithheld) {
                $ownerMethods = [];
            }
        }

        // Validator messaging — server-owned destination state + the
        // viewer's can_message permission, resolved together from ONE
        // operator resolution so the button and the send path cannot
        // disagree.
        $messagingState = self::resolvePageMessagingState($kind, $pageId, $viewerId, $prefetched, $operatorWithheld);

        // The badge follows the page's owner. The offer of a stronger proof
        // below does not: it is the claimant's own, on any page.
        $shownMethods = $ownerMethods;
        if (!self::claimantMaySpeakForPage((int) $post->post_author, $pageOperator['user_id'] ?? null)) {
            $operatorProfile = null;
            $shownMethods    = [];
        }
        $operatorProfileLogo = self::operatorProfileLogoUrl($operatorProfile);

        // ⛔⛔ A VALIDATOR PROFILE SHOWS THE CURRENT MONIKER.
        //
        // $name above is post_title. ValidatorPageTitleSync follows the name
        // on unclaimed pages only and a run behind, so a claimed page keeps
        // an old title. Some stale names were actively misleading: one page
        // kept the operator's old name while the operator had renamed itself
        // to say it was shutting down and to redelegate.
        //
        // ⚠ PAGE IDENTITY IS DELIBERATELY UNTOUCHED. $handle stays
        // post_name and nothing here writes to wp_posts, so every /v/<slug>
        // link keeps working across a rename. Freezing the slug is what
        // makes those links permanent; only the DISPLAY was wrong.
        //
        // ⚠ No query of its own: a list carries the prefetched rows, and the
        // single card has read the page's rows above. Kind-gated, because
        // only a validator has them.
        if ($kind === 'validator') {
            $firstRow = $chainRows[0] ?? null;
            if ($firstRow !== null) {
                $name = ValidatorDisplayName::shown($firstRow->moniker, $firstRow->operator_address, $name);
            }
        }

        $claimTarget = self::resolveClaimTarget(
            $kind,
            $pageId,
            $isClaimed,
            $validatorRows,
            self::ownerMayStillProve($viewerId, $pageOperator, $ownerMethods)
        );

        $card = [
            'id'                  => $pageId,
            'name'                => $name,
            'handle'              => $handle,
            // Was that handle CHOSEN by a person, or GENERATED at mint?
            // ENTITY cards only; see handleIsMachineMade().
            'handle_is_machine_made' => self::handleIsMachineMade($pageId),
            'card_kind'           => $kind,
            'bio'                 => self::resolvePageBio($post),
            'cover_photo_url'     => self::resolvePageCoverUrl($post),
            // Validator community branding is separate from chain identity
            // and from the frozen post title/slug. Unclaimed and ambiguous
            // pages, and a page that belongs to somebody other than the
            // claimant, receive null rather than another operator's profile.
            'operator_profile'   => self::shapeOperatorProfile($operatorProfile, $operatorProfileLogo),
            'trust_score'         => $trustScore,
            // Has anything ever moved that number? `unscored` / `scored`,
            // or null when the read could not be trusted. The client prints
            // the word; this is the fact. {@see \BCC\Trust\Core\Support\ScoreState}
            'score_state'         => $scoreState,
            'reputation_tier'     => $tier,
            // v1.57: entity cards now carry the SAME trust vocabulary as
            // members. They used to emit rarity words here and a null
            // reputation_tier_label, which is why a `risky` entity rendered
            // with no tier tag at all.
            'reputation_tier_label' => $rep['reputation_tier_label'],
            // Rank is member-only — but the fields are ALWAYS emitted
            // (nullable) per the contract, so the frontend can render
            // without a kind check.
            'rank_label'          => null,
            'current_rank_label'  => null,
            'is_in_good_standing' => self::isInGoodStanding($tier),
            'flags'               => self::buildFlags((int) $post->post_author, $viewerId),
            'is_claimed'          => $isClaimed,
            // On-chain claim-verified: true when this page has a verified
            // operator/creator claim. Read straight from the read-model row
            // ($rm->has_verified_claim, projected in syncPage) — no per-card
            // ClaimRepository query, so the prefetched-list path stays
            // N+1-free. Distinct from the owner-EMAIL verification signal.
            // It shows only while the operator can be shown, as in search
            // (ScoreReadService::withholdMarks()).
            'is_claim_verified'   => !$operatorWithheld && $rm !== null && (bool) ($rm->has_verified_claim ?? 0),
            // Contract v1.NEXT: how the page's owner proved it, as public
            // badge copy rendered verbatim: {kind: wallet|node_key|staff,
            // label, description}. Never a method or a date. null = no badge
            // (no owner, an ambiguous page, an owner other than the claimant,
            // a suspended owner, an unknown method, or not a validator page).
            'owner_verification'  => OwnerVerification::fromMethods($shownMethods)?->toApiResponse(),
            // Contract v1.NEXT: owner | administrator | representative | null.
            'viewer_page_role'    => $viewerPageRole,
            // §D2 — true when the current viewer has already cast a
            // vote on this page. Drives the entity profile's
            // "WRITE A REVIEW" → "REMOVE YOUR REVIEW" CTA swap.
            // Always false for anonymous viewers.
            'viewer_has_reviewed' => $viewerHasReviewed,
            // F-255 — is the viewer watching this card, and the handle
            // `DELETE /me/watching/:follow_id[?source=page]` takes. The
            // source of truth for every watch button; never derive it from
            // a page of /me/watching. false / null for anonymous viewers
            // and for the viewer's own card; viewer_is_watching is null
            // (unknown) when the read that answers it failed.
            'viewer_is_watching'  => $watchFields['viewer_is_watching'],
            'viewer_watch'        => $watchFields['viewer_watch'],
            // §V1.5 — true when the current viewer has already vouched for
            // this page (= holds an active vouch attestation on it).
            // Drives the entity-page vouch button's idle → "REMOVE" CTA
            // swap. Always false for anonymous viewers.
            'viewer_has_endorsed' => $viewerHasEndorsed,
            // §V1.5 — server-rendered "why is endorse disabled?" copy.
            // Null when can_endorse is true; non-null + human-readable
            // when blocked. Surfaces as the disabled-button tooltip.
            'endorse_unlock_hint' => $endorseEligibility['unlock_hint'],
            // §J.6 viewer_attestation — present for authed viewers only;
            // anon viewers get the field omitted entirely (null here so
            // the array shape is uniform; the FE treats undefined and
            // null identically per the §4.20 contract). The FE's
            // AttestationActionCluster reads the inner vouch /
            // stand_behind slots to render cast state ("VOUCHED" /
            // "BACKING") on the action buttons. The
            // viewer_has_endorsed boolean above is DERIVED from this
            // field's vouch slot (single source since the endorsements-
            // table retirement).
            'viewer_attestation'  => $viewerAttestation,
            // §N8: claim flow needs entity_type + entity_id + chain_slug
            // to drive the four-step modal. Server resolves these from
            // the page id (per §A2/§L5 — frontend never derives). Null
            // for already-claimed pages or non-validator kinds.
            'claim_target'        => $claimTarget,
            // §K3 — chains an operator runs on. Null for single-chain
            // pages (the common case) so the frontend doesn't render
            // a dead one-tab strip. Validator-only in V1.5; creator
            // gallery chain filter is V2 (per §H1).
            'chains'              => self::resolveChains($kind, $pageId, $chainRows),
            // On-chain validator signals — status, uptime, commission,
            // voting power, stake. Validator-only; null for other kinds
            // and for validator pages with no resolvable on-chain row
            // (transient indexer state). Surfaces the chain's own data
            // on a card so unclaimed placeholders still show what the
            // operator actually does on-chain.
            'onchain_signals'     => self::resolveOnchainSignals($kind, $pageId, $validatorRows),
            // member_dossier is member-only — always null on page cards
            // for shape uniformity (matches how `chains`/`onchain_signals`
            // are always present). The frontend's CardFactory reads
            // `member_dossier` only on the member face.
            'member_dossier'      => null,
            // community_dossier is community-only — always null on page
            // cards (same always-present/null pattern as member_dossier).
            'community_dossier'   => null,
            // V1: tier-keyed coloring for entity cards (chain-keyed lands
            // alongside §K3 chain-wiring in V1.5). `background_value` per
            // §2.9 is the reputation_tier slug as of v1.57; falls back to
            // 'neutral' on the edge case where the read-model hasn't
            // projected yet.
            'crest'               => self::buildCrest(
                $name,
                'tier',
                $rep['reputation_tier'],
                self::resolvePageAvatarUrl($pageId, $validatorRows, $validatorLogo, $operatorProfileLogo)
            ),
            'stats'               => self::buildPageStats($trustScore, $rm, PrivacySettings::flag((int) $post->post_author, CountPrivacy::FLAG_FOLLOWERS)),
            // Where a message to this entity would GO — the frontend
            // must not infer claim lifecycle from is_claimed (which
            // cannot tell never-claimed from previously-claimed).
            // `unavailable` deliberately collapses the
            // previously-claimed and AMBIGUOUS states so the wire never
            // reveals that competing claims exist.
            'messaging'           => $messagingState['messaging'],
            'permissions'         => $this->resolvePagePermissions(
                $viewerId,
                $isClaimedByViewer,
                $endorseEligibility,
                (int) $post->post_author,
                $cardTargetKind,
                $pageId,
                $messagingState['can_message']
            ) + [
                // F-301: whether THIS viewer may claim the page. The claim
                // CTA rendered on claim_target alone, so a suspended member
                // was offered a claim the write always refuses (F-109).
                'can_claim' => self::resolveCanClaim($viewerId, $claimTarget),
            ],
            // STUB: social_proof composition deferred (§O4). Field is
            // ALWAYS emitted (nullable) per the contract.
            'social_proof'        => null,
            // §J.6 negative_signals — PR-8a wires the under_review +
            // divergence_state real-time signals. `volatile` is the
            // nightly worker's job (Slice E.5), shipped here as
            // baseline `false`. `unresolved_claims_count` is V1 = the
            // active-dispute count; content-reports add later when
            // §J.9 reports extend to user_profile / card target kinds.
            'negative_signals'    => $this->buildNegativeSignals(
                $cardTargetKind,
                $pageId,
                $prefetched
            ),
            'links'               => self::buildLinks($kind, $handle),
            'actions'             => self::buildPageActions($kind, $pageId, $prefetched),
        ];

        // ⚠ SINGLE CARD ONLY (contract v1.NEXT). The chain facts and the
        // `indexable` flag are page-detail facts; a list card (it always
        // carries a prefetch bundle) leaves the keys ABSENT and pays no
        // query for them. See ValidatorPageFacts and
        // PublicIndexRepository::pageIsIndexable().
        if ($prefetched === null) {
            if ($kind === 'validator') {
                // A page whose chain row is missing has no chain rows; its own
                // validator still says which network it was on.
                $validatorId            = (int) ($chainRows[0]->validator_id
                    ?? get_post_meta($pageId, '_bcc_onchain_validator_id', true));
                $facts                  = ValidatorPageFacts::forValidator($validatorId);
                $card['chain']          = $facts['chain'];
                $card['chain_stopped']  = $facts['chain_stopped'];
                $card['chain_context']  = $facts['chain_context'];
                $card['neighbours']     = $facts['neighbours'];
                $card['also_listed']    = $facts['also_listed'];
            }
            if ($kind === 'validator' || $kind === 'project') {
                // true / false, or null when the read could not be trusted.
                $card['indexable'] = $this->publicIndex()->isPageIndexable($pageId);
            }
        }

        // ⚠⚠ §4.32 ANNOUNCEMENTS — THE KEY WHOSE PRESENCE IS THE FEATURE GATE.
        //
        // The frontend mounts BOTH announcement surfaces on `announcements
        // != null` and nothing else: no client flag, no env var. Without this
        // block the bar and the tab render nothing and issue no requests, which
        // is the correct fail-closed state but also makes the feature
        // unreachable however many routes are live.
        //
        // ⚠ THE KEY IS OMITTED ENTIRELY WHEN THE BLOCK IS NULL, never emitted
        // as null. `forOwnerScope()` returns null only when the switch is off,
        // and its own docblock states the contract: "an emitted-but-denied
        // block would make the client mount the surface and issue requests that
        // are all going to 404. The caller omits the key entirely on null."
        // A non-operator still gets the block, with both entries denied
        // `not_claimer` — the public bar must render for everyone.
        //
        // Validator-only: announcements are a validator-page feature, and
        // `decide()` answers `not_a_validator_page` for anything else, so
        // calling it for a builder or nft card would do work to reach null.
        if ($kind === 'validator') {
            $operatorDecision = self::operatorDecision($pageId, $viewerId, $prefetched);

            // The picture routes ask this same decision. A signed-out viewer
            // keeps the sign-in answer resolvePagePermissions() gave.
            if ($viewerId > 0) {
                $card['permissions']['can_edit_image'] = $operatorDecision['decision'] === ValidatorPageOperatorAuthority::DECISION_OPERATOR
                    ? self::allow()
                    : self::deny(null, 'not_claimer');
            }

            $announcements = AnnouncementCapabilityResolver::forOwnerScope(
                $operatorDecision,
                AnnouncementFeature::isEnabled()
            );
            if ($announcements !== null) {
                // `has_any` has two supported uses (contract §3.2
                // `announcements.has_any`, v1.308):
                //   1. the page reserves the section's height before the
                //      client's rotator read resolves, so the section does not
                //      insert itself late and displace everything below it;
                //   2. a client may skip the rotator read when it is false or
                //      absent. The frontend does that for visitors.
                //
                // ⚠ DETAIL PATH ONLY. `getPageCardForList()` loops this
                // method once per card, so computing it there would add a
                // query per validator card in the directory grid — and the
                // grid never renders the section, so it would buy nothing.
                // The key is therefore ABSENT on the list path, which is the
                // same additive-optional convention as the block that holds
                // it; a client reads absent as false.
                //
                // ⚠ Fails to FALSE, deliberately. A wrong true reserves a
                // blank strip on most validator pages, which have no
                // announcements. But since use 2 a wrong false costs more
                // than a layout shift: it HIDES a visitor's announcements for
                // that render. The page's operator is unaffected, because the
                // frontend always reads the rotator for them.
                if ($prefetched === null) {
                    try {
                        $announcements['has_any'] = (new AnnouncementRepository())
                            ->hasActive((int) $pageId);
                    } catch (\Throwable) {
                        $announcements['has_any'] = false;
                    }
                }

                $card['announcements'] = $announcements;
            }

            // The page stream. Its key is what mounts the public feed, so it
            // must NOT sit behind the announcements switch above. `can_post`
            // comes from the one decision this card resolves.
            $card['page_stream'] = [
                'can_post' => $operatorDecision['decision'] === ValidatorPageOperatorAuthority::DECISION_OPERATOR,
            ];
            // Shares the decision above and the batched rows, so a list surface
            // pays no per-card query for this block.
            $card['delegator_group'] = DelegatorGroupView::forCard(
                $pageId,
                $operatorDecision['decision'] === ValidatorPageOperatorAuthority::DECISION_OPERATOR,
                $validatorRows,
                $prefetched['delegator_groups'] ?? null
            );
        }

        return $card;
    }

    /**
     * The operator decision behind a validator card's display flags
     * (`page_stream.can_post`, the announcement block, the delegator-group
     * controls). Never a write gate: every write decides live.
     *
     * A list card decides from its PageCardPrefetcher bundle, which already
     * resolved every validator page's operator and read its validator rows,
     * so a grid pays no claim or validator query per card. That path is
     * taken only when the bundle carries BOTH for this page. Anything else
     * decides live through decide(): the single card (no bundle),
     * CardReviewsService's empty bundle, and any page the bundle did not
     * resolve. Reading a missing entry as "unclaimed" instead would deny the
     * page's own operator on their own card.
     *
     * @param array<string, mixed>|null $prefetched
     * @phpstan-param PageCardPrefetch|null $prefetched
     * @return array{decision: string, reason: string|null, operator_user_id: int|null}
     */
    private static function operatorDecision(int $pageId, int $viewerId, ?array $prefetched): array
    {
        if ($prefetched !== null
            && isset($prefetched['page_operators'][$pageId], $prefetched['validator_rows'])
        ) {
            return ValidatorPageOperatorAuthority::decideFromPrefetch(
                $pageId,
                $viewerId,
                ($prefetched['validator_rows'][$pageId] ?? []) !== [],
                $prefetched['page_operators'][$pageId]
            );
        }

        return ValidatorPageOperatorAuthority::decide($pageId, $viewerId);
    }

    /**
     * §J.6 derived negative-signals block. Pure composition of:
     *   - DisputeRepository::hasActiveDisputeForPage (real-time)
     *   - DivergenceStateClassifier::classify       (real-time per PR-8a)
     *   - DisputeRepository::countActiveDisputesForPage (real-time)
     *
     * `volatile` stays the nightly-worker slot per §J.8; ships as
     * baseline `false` until Slice E.5 lands. Surface shape is
     * contract-stable — FE renders without branching on whether
     * the field is "real" vs "baseline."
     *
     * Prefetched path: `has_active ≡ count > 0` (both per-page reads
     * use the identical `status = 'reviewing'` predicate, so one
     * grouped count yields both signals), and the divergence state
     * routes through classifyFromCounts — the same single heuristic
     * implementation classify() delegates to.
     *
     * ── id-duality (`user_profile` / member cards) ──────────────────
     * For `targetKind === 'user_profile'` the `$targetId` is a RAW user
     * id: attestation counts (active/revoked) key on it, but disputes /
     * votes / scores key on the member's self-page id
     * `MemberSelfPageService::selfPageId($targetId)`. So the dispute
     * reads here translate to the self-page id while the attestation
     * counts (and the classifier's own attestation reads inside
     * classify()) stay on the raw user id. Entity card kinds carry a
     * peepso-page post id directly, so `$disputeId === $targetId` for
     * them and nothing changes.
     *
     * Two prefetch bundle shapes feed the prefetched branch: the
     * page-card PageCardPrefetcher bundle (dispute counts keyed by page
     * id) and the member-card MemberCardPrefetcher bundle (dispute
     * counts keyed by selfPageId, attestation counts keyed by raw user
     * id). Both expose the same keys this branch reads; the `$disputeId`
     * translation above resolves the right dispute key for each, and the
     * right key into `caution_review_pages`, which is page-scoped too.
     * That map is null when the reviews couldn't be read, and a missing
     * one is treated the same: the card then carries no "well regarded"
     * label, and never a per-row read. Single-card callers pass null and take the per-row read
     * fallback. `$prefetched` is therefore typed loosely (the union of
     * the two bundle shapes) — every read is `isset`/`?? 0` guarded.
     *
     * @param array<string, mixed>|null $prefetched
     * @return array{
     *   under_review: bool,
     *   divergence_state: string|null,
     *   volatile: bool,
     *   unresolved_claims_count: int
     * }
     */
    private function buildNegativeSignals(?string $targetKind, int $targetId, ?array $prefetched = null): array
    {
        // Dispute reads are self-page-scoped for user_profile; attestation
        // counts stay on the raw user id (id-duality). Entity kinds pass
        // a page id directly, so this is a no-op for them.
        $disputeId = $targetKind === 'user_profile'
            ? MemberSelfPageService::selfPageId($targetId)
            : $targetId;

        if (
            $prefetched !== null
            && isset($prefetched['dispute_active_counts'])
            && isset($prefetched['attestation_active_counts'])
            && isset($prefetched['attestation_revoked_counts'])
        ) {
            $activeCount = $prefetched['dispute_active_counts'][$disputeId] ?? 0;
            $hasActive   = $activeCount > 0;

            $cautionPages = $prefetched['caution_review_pages'] ?? null;

            $state = $targetKind !== null
                ? $this->divergenceClassifier->classifyFromCounts(
                    $targetKind,
                    $targetId,
                    $hasActive,
                    $prefetched['attestation_active_counts'][$targetId] ?? 0,
                    $prefetched['attestation_revoked_counts'][$targetId] ?? 0,
                    is_array($cautionPages) ? isset($cautionPages[$disputeId]) : null
                )
                : DivergenceStateClassifier::STATE_UNTESTED;
        } else {
            $hasActive   = $disputeId > 0
                && DisputeRepository::hasActiveDisputeForPage($disputeId);
            $activeCount = $disputeId > 0
                ? DisputeRepository::countActiveDisputesForPage($disputeId)
                : 0;

            $state = $targetKind !== null
                ? $this->divergenceClassifier->classify($targetKind, $targetId)
                : DivergenceStateClassifier::STATE_UNTESTED;
        }

        return [
            'under_review'             => $hasActive,
            'divergence_state'         => $state,
            'volatile'                 => false,
            'unresolved_claims_count'  => $activeCount,
        ];
    }

    /**
     * Resolve a member-card handle to a user id, for a CALLER THAT MUST
     * GATE on the same user this service will render.
     *
     * ⚠⚠ EXISTS SO THE GATE AND THE PAYLOAD CANNOT DISAGREE. Both go
     * through this service's `resolveHandle()`, which now delegates to
     * {@see UserSlugResolver::resolve()}: one resolver for every per-user
     * route (exact handle, exact retired handle, member-{id} for a
     * handle-less member; never user_login or user_nicename). Earlier the
     * two resolved DIFFERENT sets, which is how a gate ends up judging one
     * user's privacy and rendering another's card.
     *
     * @see \BCC\Trust\Core\REST\CardsEndpoint::handle()
     */
    public static function resolveMemberCardHandle(string $handle): int
    {
        return self::resolveHandle($handle);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getMemberCard(string $handle, int $viewerId): ?array
    {
        $userId = self::resolveHandle($handle);
        if ($userId === 0) {
            return null;
        }
        // Single-card path stays handle-based and passes no prefetch —
        // the single-user fallback inside getSummary is fine for one card.
        return $this->getMemberCardByUserId($userId, $viewerId, null);
    }

    /**
     * Public list accessor — the three list producers (/members,
     * entity watchers, followers/following) call this per user with a
     * shared `MemberSummaryPrefetcher::primeFor()` map so the per-row
     * dossier hydration inside getSummary doesn't N+1. Thin wrapper over
     * getMemberCardByUserId; exists so callers don't reach into a
     * private method.
     *
     * @param array<string, mixed>|null $prefetched
     * @return array<string, mixed>|null
     */
    public function getMemberCardForList(int $userId, int $viewerId, ?array $prefetched): ?array
    {
        return $this->getMemberCardByUserId($userId, $viewerId, $prefetched);
    }

    /**
     * Build the member Card view-model keyed by user id. Resolves the
     * full member dossier (rank_label, verifications, engagement,
     * owned_pages_by_type, primary_hall) by delegating to
     * UserViewService::getSummary once — the SAME resolution the
     * MemberSummary surfaces use, so there is no parallel dossier query.
     *
     * `$prefetched` (when non-null) is the shared
     * MemberSummaryPrefetcher batch; getSummary reads it and falls back
     * to single-user queries when null.
     *
     * Returns null when the user doesn't resolve (deleted mid-flight).
     *
     * @param array<string, mixed>|null $prefetched
     * @return array<string, mixed>|null
     */
    private function getMemberCardByUserId(int $userId, int $viewerId, ?array $prefetched = null): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $user = get_userdata($userId);
        if ($user === false) {
            return null;
        }

        // Single delegation to the canonical member-dossier resolver.
        // getSummary returns null for a user that vanished between the
        // id list and hydration — propagate that as a null card so the
        // list producers skip the row rather than emit a half-built card.
        $summary = $this->userViewService->getSummary($userId, $viewerId, $prefetched);
        if ($summary === null) {
            return null;
        }

        $tier        = $this->reputationRepo->getTier($userId);
        $trustScore  = (int) round($this->reputationRepo->getScore($userId));

        // ⭐ No new accessor needed here: ReputationRepository already
        // answers tri-state (the row, null for "no row — a new member",
        // false for "the read did not run"), and this reuses it rather than
        // adding a second convention. `getScore()` above keeps collapsing
        // all three into the neutral default, so the NUMBER is unchanged.
        //
        // ⚠ `=== false` on purpose: a loose falsy check would read "no row"
        // as "unknown" and the card would say nothing where it should say
        // `unscored` — that repository's own docblock carries the warning.
        $repRow     = $this->reputationRepo->getByUserIdOrFail($userId);
        $scoreState = $repRow === false
            ? null
            : ($repRow !== null ? ScoreState::forReputationRow($repRow) : ScoreState::UNSCORED);
        $resolvedHandle = self::resolveMemberHandle($user);
        // §J.6 viewer_attestation on member cards. Member card
        // target_kind is `user_profile` per §J.1. Anon viewers get
        // null (service returns null when viewerId<=0). Same
        // batched-rows-or-single-read split as the page-card path —
        // both shapes flow through shapeViewerAttestationFromRows.
        $viewerAttestation = null;
        if ($viewerId > 0) {
            if ($prefetched !== null && isset($prefetched['viewer_attestations'])) {
                $viewerAttestation = $this->attestationService->shapeViewerAttestationFromRows(
                    $prefetched['viewer_attestations'][$userId] ?? ['vouch' => null, 'stand_behind' => null]
                );
            } else {
                $viewerAttestation = $this->attestationService->getViewerAttestation($viewerId, 'user_profile', $userId);
            }
        }

        // Member reviews are votes on the deterministic self-page.
        // Same prefetch-or-single split as the page-card path (the
        // MemberCardPrefetcher viewer_votes map is keyed by self-page
        // id, matching PageCardPrefetcher's page-id keying).
        $selfPageId = MemberSelfPageService::selfPageId($userId);
        if ($viewerId <= 0) {
            $viewerHasReviewed = false;
        } elseif ($prefetched !== null && isset($prefetched['viewer_votes'])) {
            $viewerHasReviewed = isset($prefetched['viewer_votes'][$selfPageId]);
        } else {
            $viewerHasReviewed = $this->voteService->hasUserVotedPage($selfPageId, $viewerId);
        }

        // F-255: the viewer's watch (follow) of this member — see the page
        // card branch.
        if ($viewerId <= 0) {
            $watchFields = ViewerWatchResolver::fieldsFor([], $userId);
        } elseif ($prefetched !== null && isset($prefetched['viewer_watches'])) {
            $watchFields = ViewerWatchResolver::fieldsFor($prefetched['viewer_watches'], $userId);
        } else {
            $watchFields = ViewerWatchResolver::fieldsFor($this->viewerWatches()->forMembers($viewerId, [$userId]), $userId);
        }

        return [
            'id'                  => $userId,
            'name'                => \BCC\Trust\Core\Support\PublicIdentity::visibleName($userId, $user->display_name, $user->user_login, $resolvedHandle, $viewerId),
            'handle'              => $resolvedHandle,
            'card_kind'           => 'member',
            'bio'                 => self::resolveMemberBio($user, $viewerId),
            'cover_photo_url'     => self::resolveMemberCoverUrl($userId),
            'trust_score'         => $trustScore,
            // {@see \BCC\Trust\Core\Support\ScoreState} — same field, same
            // vocabulary as the entity card above, so one client branch
            // serves both.
            'score_state'         => $scoreState,
            'reputation_tier'     => $tier,
            // The member trust chip (Risky…Elite) — the sole tier vocabulary
            // since v1.57.
            'reputation_tier_label' => $summary['reputation_tier_label'],
            // Member-state-derived rank label (Rank redesign Phase 5) —
            // resolved via getSummary's batched member-state path.
            // "New Member" for the §D-3 status chip; `member_state` lets
            // the FE style it distinctly. Never empty for a valid member.
            'rank_label'          => $summary['rank_label'],
            'current_rank_label'  => $summary['current_rank_label'],
            'member_state'        => $summary['member_state'],
            'is_in_good_standing' => self::isInGoodStanding($tier),
            'flags'               => self::buildFlags($userId, $viewerId),
            // §V1.5 endorse fields stay present on member cards for
            // contract uniformity, but always null/false — endorsements
            // target page cards only.
            'viewer_has_endorsed' => false,
            'endorse_unlock_hint' => null,
            // v1.49 — REAL on member cards now (was undeclared/false):
            // has the viewer reviewed this member (vote on the
            // self-page)? Drives the REMOVE-YOUR-REVIEW branch.
            'viewer_has_reviewed' => $viewerHasReviewed,
            // F-255 — is the viewer watching this card, and the handle
            // `DELETE /me/watching/:follow_id[?source=page]` takes. The
            // source of truth for every watch button; never derive it from
            // a page of /me/watching. false / null for anonymous viewers
            // and for the viewer's own card; viewer_is_watching is null
            // (unknown) when the read that answers it failed.
            'viewer_is_watching'  => $watchFields['viewer_is_watching'],
            'viewer_watch'        => $watchFields['viewer_watch'],
            // v1.49 — the self-page id member reviews live on. This is
            // the id the FE passes to DELETE /me/reviews/:id; the FE
            // must never derive ID_BASE itself (§L5). The WRITE path
            // keeps target_kind=user_profile + target_user_id.
            'review_target_id'    => $selfPageId,
            // §J.6 viewer_attestation — present on member cards now
            // that attestations land on user_profile target_kind per
            // §J.1. Anon viewers get null per the §4.20 contract.
            'viewer_attestation'  => $viewerAttestation,
            // §K3 — chains is page-only. Always null on member cards
            // for shape uniformity.
            'chains'              => null,
            // Operator branding is validator-page-only. Always null here
            // for shape uniformity (§2.9 envelope: the key is always
            // present, so a client never sees undefined vs null).
            'operator_profile'   => null,
            // §N8 — members are always claimed (a wp_user exists by
            // being on the platform). WANTED corner stamp targets
            // unclaimed page entities (validator/project/creator); on
            // member cards both fields are constant. Missing earlier;
            // their absence let the frontend `!card.is_claimed` branch
            // evaluate truthy and render the WANTED stamp on member
            // cards — fixed now by setting them explicitly.
            'is_claimed'          => true,
            // Members aren't on-chain-claimed — always false, emitted for
            // shape uniformity with entity cards (matches is_claimed above).
            'is_claim_verified'   => false,
            // Page-only (contract v1.NEXT); always present, null here.
            'owner_verification'  => null,
            'viewer_page_role'    => null,
            'claim_target'        => null,
            // Entity-addressed messaging is validator-only at V1;
            // members are messaged directly through the DM surface.
            // Emitted for shape uniformity.
            'messaging'           => ['destination' => 'none', 'operator' => null],
            'crest'               => self::buildCrest(
                \BCC\Trust\Core\Support\PublicIdentity::visibleName($userId, $user->display_name, $user->user_login, $resolvedHandle, $viewerId),
                'tier',
                $tier,
                self::resolveMemberAvatarUrl($userId)
            ),
            'stats'               => self::buildMemberStats(
                $trustScore,
                // ⚠⚠ ALL THREE COUNTS COME FROM THE SUMMARY, ALREADY
                // NARROWED (F-283 review). An earlier attempt passed
                // `$summary['privacy']` and `$summary['is_self']` and let
                // the card decide — but getSummary() returns NEITHER key
                // (both are locals), so the card always received [] and
                // false and narrowed nothing. Source-text wiring tests
                // could not see it.
                //
                // Reading the narrowed values instead makes the whole class
                // of bug impossible here: the card holds no privacy logic,
                // so it cannot forget to apply it. It also drops a second
                // read of the same count.
                (int) $summary['followers_count'],
                (int) $summary['following_count'],
                (int) ($summary['engagement']['reviews_written'] ?? 0)
            ),
            'permissions'         => $this->resolveMemberPermissions($userId, $viewerId, $prefetched),
            // STUB: social_proof composition deferred (§O4). Field is
            // ALWAYS emitted (nullable) per the contract.
            'social_proof'        => null,
            // §J.6 negative_signals — members are full trust subjects on
            // their self-page, so they carry the SAME signal block as
            // entity cards (was previously omitted on member cards). The
            // id-duality is threaded inside buildNegativeSignals: target
            // kind 'user_profile' + the raw $userId — the helper reads
            // attestation counts on the raw user id and the dispute
            // signals on selfPageId($userId). On the member-card LIST path
            // $prefetched is a MemberCardPrefetcher bundle carrying
            // dispute_active_counts (self-page keyed) + attestation
            // active/revoked counts (raw-user keyed), so this resolves
            // O(1) per page instead of N+1; single-card callers pass null
            // and take the per-row read fallback.
            'negative_signals'    => $this->buildNegativeSignals('user_profile', $userId, $prefetched),
            // member_dossier — the back-of-card signal blocks the
            // /members + watchers + followers lists used to carry as a
            // bare MemberSummary. Copied straight from getSummary's
            // already-resolved sub-arrays (same wire keys) so nothing is
            // lost when those lists move to the Card view-model. Page
            // cards emit `member_dossier: null` for shape uniformity.
            'member_dossier'      => [
                'verifications'       => $summary['verifications'],
                'engagement'          => $summary['engagement'],
                'owned_pages_by_type' => $summary['owned_pages_by_type'],
                'primary_hall'        => $summary['primary_hall'],
            ],
            // community_dossier is community-only — always null on
            // member cards (mirror of member_dossier on the other kinds).
            'community_dossier'   => null,
            'links'               => self::buildLinks('member', $resolvedHandle),
            'actions'             => self::buildMemberActions($userId),
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Community cards (PeepSo groups — §4.7 card convergence)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Server-owned kicker copy per group type. Mirrors (and supersedes,
     * per §L5) the frontend GroupCard's KICKER_BY_TYPE map — the FE
     * renders `kicker` verbatim instead of deriving from `type`.
     *
     * ⚠⚠ DELIBERATE LOCKSTEP DUPLICATE of bcc-search
     * `GroupSearchService::KIND_LABEL`, which emits the same five
     * strings as `kind_label` on group-search results. §4.9's
     * `GET /bcc/v1/search/groups` describes that field as "exactly the
     * §3.2.4 kicker vocabulary", and nothing enforces it — so EDIT BOTH
     * OR NEITHER: a one-sided change ships search results and the
     * community card beside them disagreeing about the same group.
     *
     * ⇒ That pointer only existed on the bcc-search side until
     * 2026-11-24, which is why the twin is easy to miss when you start
     * here.
     *
     * ⚠ MERGE ORDER IS NOT ENOUGH. Merge search before trust so CI
     * stays green, but DEPLOY BOTH IN THE SAME RELEASE: merge order
     * only decides what builds, while what members see is decided by
     * the release, and a release carrying one half shows the mismatch
     * in production.
     *
     * ⚠ `nft` and `validator` read "GROUP", not "COMMUNITY", and that
     * REVERSES the v1.52 "Communities vocabulary convergence" FOR THESE
     * TWO KINDS ONLY (owner decision, 2026-11-24). Structure A names the
     * surfaces Halls / Holder Groups / Delegator Groups / member-made, so
     * the two on-chain-gated kinds take "GROUP" while `hall`, `system`
     * and the `user` fallback keep the copy they have.
     *
     * ⇒ The mixture is intended. Do not "finish" the revert by moving
     * SYSTEM COMMUNITY or the COMMUNITY fallback with them.
     *
     * Display-only: `type` values are unchanged, so nothing routes,
     * gates or joins on this. Pinned by CommunityKickerCopyTest — before
     * that test nothing asserted these strings at all, which is how this
     * map and contract §3.2.4 were free to drift apart.
     */
    /**
     * A Hall's kicker by its kind (topic Halls, F-597): a chain Hall and a
     * topic Hall say which they are. A Hall whose kind is unknown (or has
     * neither) keeps the neutral COMMUNITY_KICKER_BY_TYPE['hall'], never a
     * guessed kind. bcc-search's GroupSearchService::KIND_LABEL mirrors this.
     */
    private const HALL_KICKER_BY_KIND = [
        'chain' => 'CHAIN HALL',
        'topic' => 'TOPIC HALL',
    ];

    private const COMMUNITY_KICKER_BY_TYPE = [
        'nft'       => 'HOLDER GROUP',
        'validator' => 'DELEGATOR GROUP',
        'hall'      => 'HALL',
        'system'    => 'SYSTEM COMMUNITY',
        'user'      => 'COMMUNITY',
    ];

    /**
     * Compose the community Card (card_kind: "community") FROM
     * ALREADY-LOADED group data — never from a fresh query. Both
     * callers (GroupsDiscoveryEndpoint per list item, GroupsService::
     * getGroup for the detail response) hold every input in hand, so
     * this is pure composition: zero DB reads, zero N+1 risk on the
     * bounded discovery loop.
     *
     * Shape rules (locked, contract §3.2.4):
     *   - trust fields are shape-stable placeholders — communities have
     *     no trust system (trust_score 0 / reputation_tier "neutral" /
     *     reputation_tier_label null); `kicker` carries the group-type word.
     *   - crest: chain-keyed background for NFT groups with a chain_tag,
     *     tier-keyed "common" otherwise; image_url = collection cover
     *     (nullable → FE monogram fallback).
     *   - permissions: every action denied `not_applicable` for ALL
     *     viewers (anon and authed alike) — groups use JOIN, not the
     *     watch/review/attest verbs, and the join gate lives on the
     *     group detail's own permissions block, not the card.
     *   - community_dossier: the community-only block (always present
     *     on the wire; null on the other card kinds — mirror of how
     *     member_dossier behaves).
     *
     * Privacy: callers only compose cards for groups their endpoints
     * already returned — the secret-group gates stay upstream; no new
     * privacy logic here.
     *
     * @param array<string, mixed> $groupData
     * @phpstan-param CommunityGroupData $groupData
     * @return array<string, mixed>
     */
    public function getCommunityCardFromGroupData(array $groupData, int $viewerId): array
    {
        $groupId     = $groupData['group_id'];
        $name        = $groupData['name'];
        $slug        = $groupData['slug'];
        $type        = $groupData['type'];
        $chainTag    = $groupData['chain_tag'];
        $imageUrl    = $groupData['image_url'];
        $memberCount = $groupData['member_count'];
        // Null when the moderated posts could not be read: no Posts or
        // Active stat then, never a guessed number (GroupActivityHeatService).
        $posts7d     = $groupData['posts_last_7d'];
        $actives     = $groupData['active_members_7d'] ?? null;
        // Hall-only facts (HallCardFacts); null on every other kind.
        $hallKind       = $type === 'hall' ? ($groupData['hall_kind'] ?? null) : null;
        $topicLabel     = $hallKind === 'topic' ? ($groupData['topic_label'] ?? null) : null;
        // A chain Hall's Validators stat: its chain's count, left out when
        // the count could not be read (or on a topic Hall), never a 0 guess.
        $validatorCount = $hallKind === 'chain' ? ($groupData['validator_count'] ?? null) : null;
        // Defensive: membership is only meaningful for authed viewers.
        $viewerIsMember = $viewerId > 0 && $groupData['viewer_is_member'];

        // NFT + validator/delegator groups with a resolved chain get the
        // chain-keyed band (same crest grammar page cards will use in
        // V1.5); everything else gets the tier band at the fixed
        // "common" tier.
        if (($type === 'nft' || $type === 'validator') && $chainTag !== null && $chainTag !== '') {
            $backgroundKind  = 'chain';
            $backgroundValue = $chainTag;
        } else {
            $backgroundKind  = 'tier';
            // Communities have no trust system; 'neutral' is the shape-stable
            // placeholder (was 'common' under the retired rarity palette).
            $backgroundValue = 'neutral';
        }

        return [
            'id'                  => $groupId,
            'name'                => $name,
            'handle'              => $slug,
            'card_kind'           => 'community',
            // ⚠ THROUGH THE SAME CUT AS EVERY OTHER KIND. This used to
            // pass the producers' ~200-char description straight
            // through, which was fine while the bound WAS ~200 chars
            // — but row 16 moved page and member cards to 25 words,
            // and a community card left on the old bound would have
            // made the five kinds disagree about one field.
            //
            // The producers' cut stays upstream as the cheap bound
            // (GroupsDiscoveryEndpoint::truncateDescription,
            // GroupsService::getGroup); 25 words after 200 characters
            // is strictly tighter, so nothing regresses. '' when
            // unset, matching the page/member convention.
            'bio'                 => self::bioForResponse((string) ($groupData['description'] ?? '')),
            // The group's cover, PRODUCER-SUPPLIED exactly as `image_url`
            // above is, because this builder's contract is pure
            // composition with zero queries: a meta read here would be
            // one query per card in a bounded discovery loop. Both
            // producers read it once per page
            // ({@see GroupCoverUrlRepository::forGroups()}).
            //
            // ⚠ An ABSENT key stays `null`, and that is load-bearing: it
            // is the designed empty state (the frontend draws its
            // halftone pattern), so a producer not yet taught this field
            // emits a valid envelope rather than a broken card.
            'cover_photo_url'     => $groupData['cover_photo_url'] ?? null,
            'trust_score'         => 0,
            'reputation_tier'     => 'neutral',
            'reputation_tier_label' => null,
            // The group-type kicker. Until v1.57 this rode on `tier_label`,
            // overloading a trust field to carry a category word — the FE
            // rendered it verbatim so it worked, but it meant "tier_label"
            // named two unrelated things depending on card_kind. Now its own
            // field, and `card_tier: 'common'` (a pure color key, never a
            // rarity claim) is gone with the rest of the rarity vocabulary.
            'kicker'              => self::communityKicker($type, $hallKind),
            'rank_label'          => null,
            'current_rank_label'  => null,
            'is_in_good_standing' => true,
            'flags'               => [],
            'viewer_has_reviewed' => false,
            'viewer_has_endorsed' => false,
            'endorse_unlock_hint' => null,
            'viewer_attestation'  => null,
            'chains'              => null,
            // Operator branding is validator-page-only. Always null here
            // for shape uniformity (§2.9 envelope: the key is always
            // present, so a client never sees undefined vs null).
            'operator_profile'   => null,
            'is_claimed'          => true,
            // Communities aren't on-chain-claimed — always false, emitted
            // for shape uniformity (mirrors is_claimed above).
            'is_claim_verified'   => false,
            // Page-only (contract v1.NEXT); always present, null here.
            'owner_verification'  => null,
            'viewer_page_role'    => null,
            'claim_target'        => null,
            // Entity-addressed messaging is validator-only at V1.
            'messaging'           => ['destination' => 'none', 'operator' => null],
            'onchain_signals'     => null,
            'member_dossier'      => null,
            // The community-only back-face block. collection_stats is
            // the §4.7.4 NFT market block (null for non-NFT kinds) —
            // replaces FlippableNftCard's bespoke stats display.
            'community_dossier'   => [
                'type'             => $type,
                'privacy'          => $groupData['privacy'],
                'member_count'     => $memberCount,
                'verification'     => $groupData['verification'],
                'chain_tag'        => $chainTag !== '' ? $chainTag : null,
                'trust_min'        => $groupData['trust_min'],
                'collection_stats' => $groupData['collection_stats'],
                // Topic Halls (F-597): what kind of Hall, and its topic's
                // label. Null on every other kind.
                'hall_kind'        => $hallKind,
                'topic_label'      => $topicLabel,
                'viewer_is_member' => $viewerIsMember,
                // F-244: the server's join verdicts, computed by the caller
                // through GroupsService (one source of truth with the group
                // page). Passed through, never recomputed here.
                'can_join'                 => $groupData['can_join'] ?? null,
                'can_request_join'         => $groupData['can_request_join'] ?? null,
                'viewer_membership_status' => $groupData['viewer_membership_status'] ?? null,
            ],
            'crest'               => self::buildCrest(
                $name,
                $backgroundKind,
                $backgroundValue,
                $imageUrl ?? ''
            ),
            // Four stats, and the frontend splits them: `members` is the
            // audience count and rides in the nameplate (the slot every
            // other kind uses for watchers); the other three fill the
            // grid. Communities have no trust axis, so Trust/Reviews/
            // Vouches can never appear here — these are the three real
            // numbers a community has.
            //
            // `active` is DISTINCT posters in the same 7-day window the
            // heat query already scans: "318 members, 41 active" is the
            // difference between a room and a mailing list. Window is 7d
            // rather than 30d because it rides free on that query; the
            // label deliberately omits the duration.
            //
            // Both counts exclude moderated posts. When those could not be
            // read, the two stats are left out rather than shown as a guess.
            'stats'               => array_values(array_filter([
                ['key' => 'members',  'label' => 'Members',    'value' => (string) $memberCount, 'raw' => $memberCount, 'format' => 'count'],
                $posts7d === null ? null
                    : ['key' => 'posts_7d', 'label' => 'Posts (7d)', 'value' => (string) $posts7d, 'raw' => $posts7d, 'format' => 'count'],
                // A chain Hall's validators, right after Posts (Phillip:
                // Members · Posts 7d · Validators).
                $validatorCount === null ? null
                    : ['key' => 'validators', 'label' => 'Validators', 'value' => (string) $validatorCount, 'raw' => $validatorCount, 'format' => 'count'],
                $actives === null ? null
                    : ['key' => 'active',   'label' => 'Active',     'value' => (string) $actives, 'raw' => $actives, 'format' => 'count'],
                // Access is a word, not a number — but it answers "can I
                // get in?", which is the first thing anyone asks of a
                // community. Server-rendered so the client never derives
                // the gate (§A2).
                ['key' => 'access',   'label' => 'Access',     'value' => self::communityAccessLabel($groupData), 'format' => 'text'],
            ], static fn (?array $stat): bool => $stat !== null)),
            'permissions'         => self::communityPermissions(),
            'social_proof'        => null,
            'links'               => ['self' => CardUrlMap::groupUrl($groupData['type'], $slug)],
            // `open` is the only card action — communities are joined
            // via the group detail's own join flow, never watched, so
            // no `watch` action is emitted. Self-describing GET
            // of the §4.7.5 detail endpoint, mirroring the page-card
            // action grammar.
            'actions'             => [
                'open' => [
                    'method'        => 'GET',
                    'href'          => '/wp-json/bcc/v1/groups/' . $slug,
                    'idempotent'    => true,
                    'requires_auth' => false,
                ],
            ],
        ];
    }

    /** The card's group-type word: a Hall's says which kind it is. */
    private static function communityKicker(string $type, ?string $hallKind): string
    {
        if ($type === 'hall' && $hallKind !== null && isset(self::HALL_KICKER_BY_KIND[$hallKind])) {
            return self::HALL_KICKER_BY_KIND[$hallKind];
        }

        return self::COMMUNITY_KICKER_BY_TYPE[$type] ?? 'COMMUNITY';
    }

    /**
     * Server-rendered access word for the community stat grid.
     *
     * Precedence matches the front-face standing strip and the back-face
     * dossier: a trust gate beats privacy, because trust-gated groups run
     * on PeepSo "open" privacy underneath — `trust_min` is the canonical
     * gate signal, not the privacy column.
     *
     * Kept short: this renders in a one-third-width stat cell.
     *
     * @phpstan-param CommunityGroupData $groupData
     * @param array<string, mixed> $groupData
     */
    private static function communityAccessLabel(array $groupData): string
    {
        $trustMin = $groupData['trust_min'] ?? null;
        if ($trustMin !== null) {
            return 'Trust ' . (int) $trustMin . '+';
        }
        $privacy = (string) ($groupData['privacy'] ?? 'open');
        if ($privacy === 'secret') {
            return 'Invite only';
        }
        if ($privacy === 'closed') {
            return 'Private';
        }
        return 'Public';
    }

    /**
     * The full §3.2 permission key set, every entry denied with
     * `not_applicable` — identical for anon and authed viewers because
     * none of the card verbs (watch / review / dispute / endorse /
     * attest / edit) exist for communities regardless of auth state.
     * Signing in unlocks nothing here, so no `signin_required` copy.
     *
     * @return array<string, Permission|null>
     */
    private static function communityPermissions(): array
    {
        $na = self::deny(null, 'not_applicable');
        return [
            'can_watch'          => $na,
            'can_review'         => $na,
            'can_review_caution' => null,
            'can_open_dispute'   => $na,
            'can_endorse'        => $na,
            'can_post_as_entity' => $na,
            'can_edit_bio'       => $na,
            'can_edit_image'     => $na,
            'can_vouch'          => $na,
            'can_stand_behind'   => $na,
            'can_report'         => $na,
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Resolution helpers
    // ──────────────────────────────────────────────────────────────────

    /** wp_posts.post_name is varchar(200) — the bound that decides a match. */
    private const MAX_SLUG_LENGTH = 200;

    /**
     * A cheapness bound on the raw `:id`, deliberately looser than the slug
     * bound: the frontend escapes every `%` as `%25`, so the URL spelling of a
     * 200-character slug can be meaningfully longer than the slug itself.
     */
    private const MAX_RAW_CARD_ID_LENGTH = 600;

    private static function resolvePagePost(string $id): ?\WP_Post
    {
        if ($id === '') {
            return null;
        }

        // Numeric → treat as post_id; non-numeric → treat as post_name.
        if (ctype_digit($id)) {
            $post = get_post((int) $id);
        } else {
            $slug = self::canonicalSlugFor($id);
            if ($slug === null) {
                return null;
            }
            $post = get_page_by_path($slug, OBJECT, 'peepso-page');
        }

        if (!$post instanceof \WP_Post) {
            return null;
        }
        if ($post->post_type !== 'peepso-page' || $post->post_status !== 'publish') {
            return null;
        }
        return $post;
    }

    /**
     * The `post_name` this `:id` names, or null when it names nothing we are
     * willing to look up.
     *
     * Also settles the slug of `/groups/:slug`, `/halls/:slug` and
     * `/creators/:slug/gallery`.
     *
     * Applies to the SLUG branch only. The numeric-post_id branch above and
     * the bcc_handle branch ({@see self::resolveHandle}) are untouched.
     *
     * WHY THIS EXISTS. `sanitize_title()` percent-encodes every non-ASCII
     * character, so a page whose title carries an emoji is stored with a
     * literal `%f0%9f…` in `post_name` — 126 of the 2,806 peepso-page rows.
     * Those pages had no reachable URL at all: the route rejected `%`, and the
     * `id` argument's old `sanitize_text_field` callback STRIPPED the octets
     * (`bonynode%f0%9f%92%9a-…` became `bonynode-…`), so even a widened
     * pattern would have resolved a DIFFERENT page rather than 404ing.
     *
     * Four checks, in order, each closing something that was measured rather
     * than supposed:
     *
     * 1. A loose bound on the raw id, and a 200 bound on the CANDIDATE. The id
     *    is not a `post_name`; it is a URL spelling of one, and the frontend
     *    escapes every `%` as `%25`. Bounding the raw id at 200 left the one
     *    page whose frontend spelling is 215 characters reachable by a direct
     *    API call and unreachable through the site.
     *
     * 2. A charset floor, because `id` is ALSO reachable through the query
     *    string and 'GET' outranks 'URL' in
     *    WP_REST_Request::get_parameter_order() — verified against production,
     *    where `/cards/validator/ztake-org-cosmos-54at8c?id=mantra-cosmos-uv234h`
     *    answers with the MANTRA card. So CardsEndpoint::ID_PATTERN bounds only
     *    the URL spelling and cannot be the whole check.
     *    CardIdAddressabilityTest pins the two against each other.
     *
     * 3. The candidate must be the stored slug after zero or one url-decode
     *    ({@see self::slugCandidateFor}).
     *
     * 4. ⚠⚠ And then the structural check, which is the one canonicality
     *    cannot do ({@see self::pathSegmentsFor}). `%2f` and `%20` are valid
     *    octets that `sanitize_title()` calls canonical, but
     *    get_page_by_path() decodes a SECOND time and gives them structural
     *    meaning — so `…%252Fadmin` passes every spelling test and then splits
     *    into two segments, and `…%2520cosmos` is silently rewritten to
     *    `…-cosmos`. Requiring that core will search for exactly one segment
     *    AND that it equals the chosen candidate refuses both.
     *
     * Measured across all 2,806 peepso-page rows, in BOTH the stored and the
     * frontend spelling: 0 unreachable, 0 resolved to a slug other than their
     * own. Re-derived against WordPress 7.0.2 and 7.1.4 (production's version)
     * with byte-identical results.
     *
     * ⚠ Accepted consequence: `%7A` for `z` and `%2d` for `-` still resolve the
     * page they spell, so one page can have more than one URL. That is
     * ordinary percent-encoding transparency — core's own get_page_by_path()
     * has behaved this way for every page on the site since long before this
     * route existed — and it names no page the caller did not name.
     *
     * ⚠ Deliberate non-goal: nothing here rewrites or re-slugs stored data,
     * and no redirect is issued.
     *
     * ⚠ A raw, unencoded UTF-8 id is refused by the charset floor. On the URL
     * path that is no change — the route rejected it before. On the query
     * string the position is narrower than it looks and is NOT claimed here as
     * "no change": real core (7.0.2 and 7.1.4 alike) would resolve a raw-UTF-8
     * `?id=`, yet production does not — a 2-byte character comes back
     * `bcc_invalid_request`, meaning `sanitize_text_field` returned empty, so
     * the bytes reaching the handler were not valid UTF-8. Non-ASCII does not
     * survive production's query string today, so nothing that works is lost;
     * the mechanism was not pinned down from outside and is not asserted here.
     */
    public static function canonicalSlugFor(string $id): ?string
    {
        // Cheapness only. The bound that matters is on the CANDIDATE below, not
        // on the URL spelling: the frontend escapes every `%` as `%25`, so a
        // 200-character `post_name` can legitimately arrive as a longer id.
        // Measured over all 2,806 peepso-page rows: the longest frontend
        // spelling is 215 characters, and a 200-cap here made the one page
        // behind it unreachable through the site while a direct API call with
        // its stored slug still worked.
        if ($id === '' || strlen($id) > self::MAX_RAW_CARD_ID_LENGTH) {
            return null;
        }

        // The charset floor. Repeats CardsEndpoint::ID_PATTERN because `id` is
        // ALSO reachable through the query string, which outranks the URL
        // segment, so the route pattern cannot be the only check.
        if (preg_match('/\A[A-Za-z0-9%_][A-Za-z0-9_%-]*\z/D', $id) !== 1) {
            return null;
        }

        // An id with no `%` is exactly what the pre-change pattern already
        // admitted, and it is returned UNTOUCHED — behaviour unchanged by
        // construction. The structural check below is deliberately skipped
        // here, and skipping it is safe rather than convenient: on this
        // charset `urldecode()` and `rawurlencode()` are both the identity,
        // there is no `%2F` or `%20` for core to reinterpret, and so core
        // always searches exactly one segment. Running the check anyway would
        // REFUSE an uppercase ASCII slug, because core lowercases it at lookup
        // time and the result would stop equalling the candidate — a URL that
        // works today.
        if (!str_contains($id, '%')) {
            return strlen($id) > self::MAX_SLUG_LENGTH ? null : $id;
        }

        $candidate = self::slugCandidateFor($id);

        // wp_posts.post_name is varchar(200), so a longer candidate cannot
        // match a row (§2 bounded reads).
        if ($candidate === null || $candidate === '' || strlen($candidate) > self::MAX_SLUG_LENGTH) {
            return null;
        }

        // ⚠⚠ THE BINDING CHECK, and canonicality is not a substitute for it.
        // get_page_by_path() decodes AGAIN and gives `%2F` and `%20` structural
        // meaning, so a candidate that `sanitize_title()` calls canonical can
        // still be re-interpreted: `%2f` IS a valid octet, so the
        // double-encoded `…%252Fadmin` passes every spelling test above and
        // then splits into `bonynode` + `admin`, sending core off to walk post
        // ancestry. Canonicality bounds SPELLING; it does not bound STRUCTURE.
        //
        // So do not restate core's rules — replay them, and require that what
        // core will actually search for is exactly one segment AND is the
        // candidate we chose. Anything core would rewrite or split is refused.
        if (self::pathSegmentsFor($candidate) !== [$candidate]) {
            return null;
        }

        return $candidate;
    }

    /**
     * The `post_name` this id names, before the structural check.
     *
     * Only ever called for an id containing `%`; the percent-free case returns
     * earlier, untouched. Two spellings are legitimate because two kinds of
     * caller exist: the id may BE `post_name` with its octets intact (a direct
     * API caller echoing it back), or `post_name` percent-escaped once (this
     * project's frontend — Next hands `params.slug` the normalized but still-
     * encoded path segment, and `cardEntityPath()` then applies
     * `encodeURIComponent`).
     */
    private static function slugCandidateFor(string $id): ?string
    {
        $lower = strtolower($id);

        // Spelling 1 — the id IS the stored slug, octets intact.
        if (sanitize_title(rawurldecode($lower)) === $lower) {
            return $lower;
        }

        // Spelling 2 — the stored slug escaped ONCE, which is what the
        // frontend sends: `/v/bonynode%f0%9f%92%9a-…` arrives here as
        // `bonynode%25F0%259F%2592%259A-…`.
        $decoded = strtolower(rawurldecode($id));
        if ($decoded !== '' && sanitize_title($decoded) === $decoded) {
            return $decoded;
        }

        return null;
    }

    /**
     * The `post_name` values get_page_by_path() will actually search for.
     *
     * A verbatim replay of its normalization prefix (wp-includes/post.php) —
     * byte-identical in WordPress 7.0.2 and 7.1.4, both checked. Kept as a
     * replay rather than a summary so it tracks core instead of restating a
     * conclusion about it.
     *
     * @return list<string>
     */
    private static function pathSegmentsFor(string $path): array
    {
        $path = rawurlencode(urldecode($path));
        $path = str_replace('%2F', '/', $path);
        $path = str_replace('%20', ' ', $path);

        // ⚠ Not `array_map('sanitize_title_for_query', …)`. A string callable is
        // always resolved in the GLOBAL namespace, so the string form cannot be
        // substituted in a test and would fatal in the unit suite, which runs
        // with no WordPress. The closure resolves in THIS namespace, which is
        // also what lets CardIdAddressabilityTest hand it recorded real-core
        // values instead of a reimplementation.
        return array_map(
            static fn (string $part): string => sanitize_title_for_query($part),
            explode('/', trim($path, '/'))
        );
    }

    /**
     * The member-card resolver IS UserSlugResolver: one rule set for
     * every per-user route, so the card gate and the payload (both
     * through here) and the /users/* routes all resolve the same user.
     */
    private static function resolveHandle(string $handle): int
    {
        return \BCC\Trust\Core\Support\UserSlugResolver::resolve($handle);
    }

    private static function resolveMemberHandle(\WP_User $user): string
    {
        return \BCC\Trust\Core\Support\PublicIdentity::handle(
            (int) $user->ID,
            get_user_meta($user->ID, 'bcc_handle', true)
        );
    }

    private static function isPageClaimed(int $pageId): bool
    {
        return ClaimRepository::getForEntity('page', $pageId, PageClaimRolePolicy::OWNER_ROLES) !== [];
    }

    private static function viewerHasClaim(int $viewerId, int $pageId): bool
    {
        return self::claimRowIsVerified(
            ClaimRepository::getUserClaim($viewerId, 'page', $pageId, PageClaimRolePolicy::OWNER_ROLES)
        );
    }

    /**
     * The viewer's role on a page, for the card: `owner` when they hold its
     * verified owner claim; else their ACTIVE team role
     * (ClaimRepository::activeTeamRolesOnPages: an invite or any other
     * status holds none); else null.
     */
    private static function viewerPageRole(bool $isOwner, ?string $activeTeamRole): ?string
    {
        if ($isOwner) {
            return 'owner';
        }

        return $activeTeamRole !== null && PageClaimRolePolicy::isTeamRole($activeTeamRole) ? $activeTeamRole : null;
    }

    /**
     * The status==='verified' reduction shared by the single-page
     * fallback (viewerHasClaim) and the prefetched path — one place,
     * so the two can never disagree on what "claimed by viewer" means.
     *
     * @phpstan-param ClaimRow|null $claim
     */
    private static function claimRowIsVerified(?object $claim): bool
    {
        if ($claim === null) {
            return false;
        }
        return isset($claim->status) && $claim->status === 'verified';
    }

    /**
     * Build the §N8 claim_target block. Returns null when the page is
     * already claimed (no claim flow needed) or when no on-chain
     * entity backs the page (claim flow has nothing to verify).
     *
     * One claimed page has it: the owner's own view of it, while they may
     * still bring a stronger proof ($ownerMayProve, from
     * {@see ownerMayStillProve()}) and the validator can be proven at all.
     *
     * V1: validator only. Creator (NFT collection) claims layer on
     * later via the same shape — different `entity_type`, different
     * resolver. Project pages don't claim (they aggregate validators).
     *
     * `$validatorRows` (when non-null) is the page's slice of the
     * PageCardPrefetcher batch — its first row replaces the
     * findFirstByPageId query. The batch is chain-name ordered, so
     * "first" is deterministic where the old LIMIT 1 was arbitrary
     * on multi-chain pages (benign tightening).
     *
     * F-515: it also says whether the page CAN be claimed, and if not why
     * (`claimable`, `unclaimable_reason_code`, `unclaimable_hint`), from
     * {@see ValidatorClaimSupport}, the rule POST /pages/:id/claim refuses
     * by. The block stays non-null for an unclaimable page, so the card can
     * say why.
     *
     * @phpstan-param list<ValidatorCardRow>|null $validatorRows
     * @return array{entity_type: string, entity_id: int, chain_slug: string, claimable: bool, unclaimable_reason_code: string|null, unclaimable_hint: string|null}|null
     */
    private static function resolveClaimTarget(string $kind, int $pageId, bool $isClaimed, ?array $validatorRows = null, bool $ownerMayProve = false): ?array
    {
        if (($isClaimed && !$ownerMayProve) || $kind !== 'validator') {
            return null;
        }
        $row = $validatorRows !== null
            ? ($validatorRows[0] ?? null)
            : ValidatorRepository::findFirstByPageId($pageId);
        // No claim is offered on a stopped network. Staff can still verify an
        // operator by hand.
        if ($row === null || StoppedNetworks::isStoppedRow($row)) {
            return null;
        }
        try {
            $support = ValidatorClaimSupport::assess(
                (string) $row->chain_type,
                (string) $row->chain_slug,
                (string) $row->chain_name,
                (string) $row->operator_address,
                (string) ($row->vote_account ?? '')
            );
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return null; // not known whether its key is on hold: offer no claim
        }
        if ($isClaimed && !$support['claimable']) {
            return null;
        }
        return [
            'entity_type'             => 'validator',
            'entity_id'               => (int) $row->validator_id,
            'chain_slug'              => (string) $row->chain_slug,
            'claimable'               => $support['claimable'],
            'unclaimable_reason_code' => $support['reason_code'],
            'unclaimable_hint'        => $support['hint'],
        ];
    }

    /**
     * Is the viewer this page's one verified owner, with nothing stronger
     * than a staff link or a node key so far? Then the claim takes a wallet
     * proof from them, by the same rule
     * ({@see \BCC\Trust\Onchain\Services\ClaimService::upgradableByProof()}).
     * A display flag: the claim itself decides again.
     *
     * @param array{state: string, user_id: int|null}|null $operator the page's resolved operator
     * @param list<string> $ownerMethods how that owner's claims were proven
     */
    private static function ownerMayStillProve(int $viewerId, ?array $operator, array $ownerMethods): bool
    {
        if ($viewerId <= 0 || $ownerMethods === [] || $operator === null
            || $operator['state'] !== ClaimRepository::OPERATOR_RESOLVED || $operator['user_id'] !== $viewerId
        ) {
            return false;
        }
        foreach ($ownerMethods as $method) {
            if (!\BCC\Trust\Onchain\Services\ClaimService::upgradableByProof('validator', $method)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build the `onchain_signals` view-model block from
     * bcc_onchain_validators. Surfaces the chain's own data on a card
     * so unclaimed placeholders still tell the viewer what the operator
     * actually does on-chain (uptime, commission, voting rank, status).
     *
     * Returns null for non-validator kinds and for validator pages with
     * no resolvable on-chain row (transient indexer state). Floats are
     * normalized to 0..1 ratios (uptime, commission); bigint stakes are
     * returned as strings to preserve Cosmos token precision.
     *
     * @return array{
     *     status: string,
     *     listed_without_work: bool,
     *     uptime_30d: float|null,
     *     uptime_window_blocks: int|null,
     *     uptime_missed_blocks: int|null,
     *     commission_rate: float|null,
     *     voting_power_rank: int|null,
     *     total_stake: string|null,
     *     self_stake: string|null,
     *     delegator_count: int|null,
     *     jailed_count: int|null,
     *     last_fetched_at: string|null,
     *     chain: array{slug: string, name: string}|null
     * }|null
     *
     * `chain` is the chain THESE figures belong to, on every validator card,
     * list cards and claimed pages included. Two figures mean different
     * things by chain (`jailed_count` is a lockout mark on a Cosmos-type
     * chain and slash points on THORChain), so a client needs it to name them.
     *
     * `$validatorRows` (when non-null) is the page's slice of the
     * PageCardPrefetcher batch — its first row replaces the
     * findSignalsByPageId query (same columns, same two-path
     * resolution; chain-name-ASC "first" is the documented benign
     * tightening over the old arbitrary LIMIT 1).
     *
     * @phpstan-param list<ValidatorCardRow>|null $validatorRows
     */
    private static function resolveOnchainSignals(string $kind, int $pageId, ?array $validatorRows = null): ?array
    {
        if ($kind !== 'validator') {
            return null;
        }
        $row = $validatorRows !== null
            ? ($validatorRows[0] ?? null)
            : ValidatorRepository::findSignalsByPageId($pageId);
        if ($row === null) {
            return null;
        }

        $signals = ValidatorSignalsComposer::compose($row);
        $slug    = (string) $row->chain_slug;

        // Read off the row the figures came from, so on a page backed by
        // several chains the two cannot name different validators.
        $signals['chain'] = $slug !== ''
            ? ['slug' => $slug, 'name' => (string) $row->chain_name]
            : null;

        return $signals;
    }

    /**
     * Build the §K3 `chains` array. Returns null for single-chain pages
     * (the common case) so the frontend's <ChainTabs> can self-hide
     * without a length check on the consumer side. Returns the array
     * when 2+ chains back the same page (one operator running on
     * Cosmos + Osmosis + Injective for example).
     *
     * V1.5: validator-only. Creators get their multi-chain treatment
     * via the gallery chain filter (V2 per §H1).
     *
     * `$validatorRows` (when non-null) is the page's slice of the
     * PageCardPrefetcher batch — replaces the findAllByPageId query
     * (same rows, same chain-name-ASC order).
     *
     * PRIVACY: `operator_address` was removed 2026-07-23. Validator rows
     * are keyed to a wallet link (`onchain_validators.wallet_link_id`),
     * and `ClaimService::matchValidatorWallet` matches the operator
     * address against the CLAIMANT'S VERIFIED WALLET. So on a claimed
     * page this field published an on-chain address provably bound to a
     * named member — a member↔wallet join on an anonymous surface. A
     * Cosmos `valoper` also converts trivially to the operator's account
     * address, and the frontend was rendering it truncated, which is a
     * shortened wallet address by another name.
     *
     * Replaced by the derived, non-identifying `operator_verified`: "we
     * hold a verified on-chain operator identity for this chain." It
     * supports the same UI affordance (which chains this operator runs
     * on) without disclosing an address.
     *
     * See docs/wallet-privacy-policy.md.
     *
     * @phpstan-param list<ValidatorCardRow>|list<object{validator_id: int, chain_slug: string, chain_name: string, operator_address: string}>|null $validatorRows
     * @return list<array{slug: string, name: string, operator_verified: bool}>|null
     */
    private static function resolveChains(string $kind, int $pageId, ?array $validatorRows = null): ?array
    {
        if ($kind !== 'validator') {
            return null;
        }
        $rows = $validatorRows ?? ValidatorRepository::findAllByPageId($pageId);
        if (count($rows) < 2) {
            // Single-chain (or no validator data) → no tabs to render.
            // Returning null keeps the contract uniform with member
            // cards and lets the frontend treat absence as "single chain".
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'slug'              => (string) $row->chain_slug,
                'name'              => (string) $row->chain_name,
                // Derived boolean only — never the address itself.
                'operator_verified' => ((string) $row->operator_address) !== '',
            ];
        }
        return $out;
    }

    // ──────────────────────────────────────────────────────────────────
    // Tier
    // ──────────────────────────────────────────────────────────────────

    private static function isInGoodStanding(string $tier): bool
    {
        return in_array($tier, ['neutral', 'trusted', 'elite'], true);
    }

    /**
     * Map a card_kind slug to the Trust Attestation Layer target_kind
     * per §J.1. Returns null for kinds that don't carry attestations
     * (member cards use `getMemberCard` separately with hard-coded
     * `user_profile`).
     */
    private static function cardKindToTargetKind(string $cardKind): ?string
    {
        return match ($cardKind) {
            'validator' => 'validator_card',
            'project'   => 'project_card',
            'creator'   => 'creator_card',
            default     => null,
        };
    }

    /**
     * V1 contract `flags: string[]` (api-contract-v1.md §3 / line 625).
     *
     * Page cards derive flags from the page's owner (post_author);
     * member cards from the user themselves. Both routes converge on
     * UserViewService::resolveFlags so §A4 (single source of trust
     * logic) holds — no parallel implementation, no extra repository
     * call. Page-level moderation flags are NOT a V1 source per the
     * locked contract; if the page owner is suspended/hidden/etc. that
     * state surfaces here through the owner's own flag set.
     *
     * @return list<string>
     */
    /**
     * ⚠ THE GATE LIVES HERE, not at the two call sites, because this is
     * the single place both card payloads get their flags. One copy of
     * the rule; add a third card and it inherits it.
     *
     * ⚠⚠ An empty result is AMBIGUOUS — "no flags" or "not yours to
     * see" — so nothing downstream may read emptiness as a statement
     * about the owner. See `UserViewService::flagsForViewer()`.
     *
     * @return list<string>
     */
    private static function buildFlags(int $ownerId, int $viewerId): array
    {
        return UserViewService::flagsForViewer($ownerId, $viewerId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Crest
    // ──────────────────────────────────────────────────────────────────

    /**
     * §3.2 `cover_photo_url` for a page card.
     *
     * {@see PageCoverUrl} owns the rule, because page discovery emits
     * the same cover and two copies would be two chances to get the
     * origin rebase wrong. In short: the stored value is a full URL
     * built from `content_url()` AT UPLOAD TIME, so a row written
     * before the headless cutover carries a host that may not serve
     * `/wp-content` at all — it is therefore rebased BY PATH onto the
     * current content origin, and refused when its path does not sit
     * under the content directory.
     */
    private static function resolvePageCoverUrl(\WP_Post $post): ?string
    {
        return PageCoverUrl::forPage((int) $post->ID);
    }

    /**
     * §3.2 `cover_photo_url` for a member card — the same seam the
     * PROFILE uses, so a member's card and their profile cannot show
     * different covers.
     *
     * `PeepSoMediaCache::coverPhotoUrl()` is bcc-core's cached read of
     * PeepSo's stored cover hash (1h TTL, busted on the cover-hash meta
     * write), and `UserViewService` resolves §3.1's `cover_photo_url`
     * through it already. Resolving it uncached constructs a PeepSoUser,
     * which is a per-user `peepso_users` SELECT — which is exactly why
     * the cached seam exists and why a card list must use it.
     *
     * ⚠ NO VISIBILITY GATE HERE, and that is deliberate: it matches the
     * profile, which emits `cover_photo_url` in its header block beside
     * `avatar_url` with no §F-02 section gate. Adding one here would make
     * the card contradict the profile. Whatever hides a member entirely
     * (F-182 suspension) still removes the card upstream.
     */
    private static function resolveMemberCoverUrl(int $userId): ?string
    {
        $url = PeepSoMediaCache::coverPhotoUrl($userId);

        return is_string($url) && $url !== '' ? $url : null;
    }
    /**
     * Resolve a short editorial bio for a peepso-page card. The
     * post_excerpt is the WP-canonical short-description field — use
     * it first; fall back to a truncated post_content if the excerpt
     * is empty so legacy pages that never set one still get a back-
     * face line. Returns "" when neither has any text.
     */
    private static function resolvePageBio(\WP_Post $post): string
    {
        $raw = (string) $post->post_excerpt;
        if (trim($raw) === '') {
            // wp_strip_all_tags removes shortcodes' HTML output and any
            // raw HTML; PeepSo pages can hold builder-generated markup
            // we don't want bleeding into a single-line back-face bio.
            $raw = wp_strip_all_tags((string) $post->post_content);
        }
        return self::bioForResponse($raw);
    }

    /**
     * Resolve a short editorial bio for a member card from the WP
     * user's `description` field (the standard profile-bio field).
     * Returns "" when not set.
     *
     * ⚠⚠ AND IT FOLLOWS THE MEMBER'S ABOUT VISIBILITY: "" when that
     * section is not visible to this viewer.
     *
     * F-341's accessor is the single owner of that question, and both
     * surfaces ask it: the profile returns `bio` as a documented
     * `null`, the card returns `''`. One rule, so the two cannot
     * drift — the owner always sees their own, an exempt viewer keeps
     * the §F-02 exemption, and an untouched setting reads as SHOWN.
     *
     * ⚠ The accessor's read is fail-closed: an untrusted read hides.
     * Card lists reach it through a batched meta prime, which is why
     * that distinction is made there rather than here.
     *
     * ⚠ `''`, not `null`: the card's `bio` is a `string` on every
     * kind (a group with no description sends `''` too), and the
     * frontend already renders no line for an empty bio. A `null`
     * here would change the field's type for one kind only.
     */
    private static function resolveMemberBio(\WP_User $user, int $viewerId): string
    {
        if (ProfileSectionVisibility::hides(
            ProfileSectionVisibility::SECTION_ABOUT,
            (int) $user->ID,
            $viewerId
        )) {
            return '';
        }

        $raw = (string) ($user->description ?? '');
        return self::bioForResponse($raw);
    }

    /**
     * The card's `bio` as it goes into the response. {@see truncateBio()} reads the stored
     * text as typed to count it; the response envelope then reads every `bio` ONCE more
     * (PlainTextFields). So the cut text is escaped again here, and that single pass gives
     * back exactly what truncateBio returned: stored `&amp;lt;3` is the typed text `&lt;3`
     * on the card, as it is on the profile, not `<3`.
     */
    private static function bioForResponse(string $raw): string
    {
        return htmlspecialchars(self::truncateBio($raw), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Structure A row 16 — the front-face bio is bounded in WORDS. */
    private const CARD_BIO_MAX_WORDS = 25;

    /**
     * … and in characters as well, which is not redundant.
     *
     * ⚠ A word here is a whitespace-delimited token, so text written
     * WITHOUT spaces — Chinese, Japanese, Korean — is ONE word, and the
     * word bound alone would pass a whole paragraph through onto the
     * front of a card. This is the backstop for that, and whichever
     * bound bites first wins.
     */
    private const CARD_BIO_MAX_CHARS = 120;

    /**
     * Cut a bio to the front-face bound: at most 25 words AND at most
     * 120 characters, with a single '…' when it actually got cut.
     * Server-side per §A2, so the frontend renders verbatim.
     *
     * Empty / whitespace-only input → "".
     *
     * ── THE RULES, AND WHY EACH ONE IS HERE ──────────────────
     *
     * • WORDS, not characters, because this now shows on the FRONT of
     *   the card (row 16) where the space is a line count, not a
     *   character count. The old bound was ~200 characters.
     *
     * • A URL or an @handle counts as ONE word, and is never cut into.
     *   Half a link is not a shorter link, it is a broken one, and half
     *   an @handle names somebody else. When such a token does not fit,
     *   the WHOLE token is dropped.
     *
     * ⚠ ⇒ That has one honest consequence: a bio that is nothing but a
     *   single over-long URL yields "" — no line on the card rather
     *   than a truncated link. The full bio is on the page, and the
     *   alternative (emitting a lone '…') would be a line that says
     *   nothing. Stated here because it is a choice, not an oversight.
     *
     * • Everything else MAY be cut mid-token, because that is exactly
     *   what the CJK case needs: one 400-character token has no
     *   boundary to fall back to, and the alternative is "".
     *
     * • Grapheme-safe: `grapheme_*` when intl is present, `mb_*`
     *   otherwise. `mb_substr` never splits a UTF-8 SEQUENCE, but it
     *   can still separate a combining mark from its base character or
     *   cut an emoji ZWJ sequence; `grapheme_substr` will not. Both
     *   beat `substr`, which is the last resort.
     */
    private static function truncateBio(string $raw): string
    {
        // Stored entities read as the characters they stand for BEFORE the
        // bound is counted, so "&amp;" is one character and a cut can never
        // land inside one.
        $clean = trim((string) preg_replace('/\s+/u', ' ', PlainTextFields::decode($raw)));
        if ($clean === '') {
            return '';
        }

        $tokens = explode(' ', $clean);
        $cut    = count($tokens) > self::CARD_BIO_MAX_WORDS;
        if ($cut) {
            $tokens = array_slice($tokens, 0, self::CARD_BIO_MAX_WORDS);
        }

        $kept = '';
        foreach ($tokens as $token) {
            $candidate = $kept === '' ? $token : $kept . ' ' . $token;
            if (self::bioLength($candidate) <= self::CARD_BIO_MAX_CHARS) {
                $kept = $candidate;
                continue;
            }

            // This token does not fit inside the character bound.
            $cut = true;
            if (self::bioTokenIsUnsplittable($token)) {
                break;
            }

            $used      = $kept === '' ? 0 : self::bioLength($kept) + 1;
            $remaining = self::CARD_BIO_MAX_CHARS - $used;
            if ($remaining > 0) {
                $piece = self::bioSubstr($token, $remaining);
                $kept  = $kept === '' ? $piece : $kept . ' ' . $piece;
            }
            break;
        }

        if (!$cut) {
            return $kept;
        }
        if ($kept === '') {
            // One unsplittable token, longer than the bound. See above.
            return '';
        }
        if (str_ends_with($kept, '…')) {
            // Already ellipsised upstream (group producers cut to ~200
            // and append one). Never '……'.
            return $kept;
        }

        // ASCII-only character list, so this is byte-safe on UTF-8: a
        // continuation byte is always >= 0x80 and can never match one
        // of these.
        return rtrim($kept, " \t\n\r\0\x0B,;:.") . '…';
    }

    /**
     * A token that must survive whole or not at all: a URL or an
     * @handle. {@see truncateBio()} for why.
     */
    private static function bioTokenIsUnsplittable(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if (str_starts_with($token, '@')) {
            return true;
        }

        $lower = strtolower($token);

        return str_contains($lower, '://')
            || str_starts_with($lower, 'www.')
            || str_starts_with($lower, 'mailto:');
    }

    /** Grapheme count when intl is present, else codepoints. */
    private static function bioLength(string $text): int
    {
        if (function_exists('grapheme_strlen')) {
            $n = grapheme_strlen($text);
            if (is_int($n)) {
                return $n;
            }
        }

        return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    }

    /** The first $length graphemes (or codepoints) of $text. */
    private static function bioSubstr(string $text, int $length): string
    {
        if (function_exists('grapheme_substr')) {
            $out = grapheme_substr($text, 0, $length);
            if (is_string($out)) {
                return $out;
            }
        }

        return function_exists('mb_substr')
            ? mb_substr($text, 0, $length)
            : substr($text, 0, $length);
    }

    /**
     * Whether a page may carry its claimant's badge and profile: the page is
     * theirs, or has no author yet (the claim was just made). On a page that
     * belongs to somebody else the card shows neither. Who gets its messages
     * is decided apart from this.
     */
    private static function claimantMaySpeakForPage(int $authorId, ?int $claimantId): bool
    {
        return $authorId === 0 || $authorId === $claimantId;
    }

    /**
     * @param array{brand_name: string, bio: string, website_url: string, x_url: string, discord_url: string, telegram_url: string, youtube_url: string, links: string, logo_attachment_id: int|null}|null $profile
     */
    private static function operatorProfileLogoUrl(?array $profile): ?string
    {
        $attachmentId = $profile['logo_attachment_id'] ?? null;
        if (!is_int($attachmentId) || $attachmentId <= 0) {
            return null;
        }

        // ⚠ BOUNDED SIZE, NOT 'full'. BlogCoverImageWriter accepts up to
        // 8 MiB and 24 million pixels, and this URL is rendered on every
        // validator card including directory grids — 'full' shipped the
        // original to each one. 'medium' matches the card-avatar
        // convention (resolvePageAvatarUrl uses 'thumbnail') and
        // wp_get_attachment_image_url falls back to the full URL when the
        // intermediate size is missing, so nothing breaks for an image
        // uploaded before this size existed.
        $url = wp_get_attachment_image_url($attachmentId, 'medium');
        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @param array{brand_name: string, bio: string, website_url: string, x_url: string, discord_url: string, telegram_url: string, youtube_url: string, links: string, logo_attachment_id: int|null}|null $profile
     * @return array{brand_name: string, bio: string, website_url: string, socials: array{x: string, discord: string, telegram: string, youtube: string}, links: list<array{label: string, url: string}>, logo_url: string|null}|null
     */
    private static function shapeOperatorProfile(?array $profile, ?string $logoUrl): ?array
    {
        if ($profile === null) {
            return null;
        }

        // The website draws these under the service's name, so an address saved
        // before the rule that leads somewhere else is left out.
        $onItsSite = static fn (string $field, string $url): string => OperatorLinkRules::belongs($field, $url) ? $url : '';

        return [
            'brand_name'  => $profile['brand_name'],
            'bio'         => $profile['bio'],
            'website_url' => $onItsSite('website_url', $profile['website_url']),
            'socials'     => [
                'x'        => $onItsSite('x_url', $profile['x_url']),
                'discord'  => $onItsSite('discord_url', $profile['discord_url']),
                'telegram' => $onItsSite('telegram_url', $profile['telegram_url']),
                'youtube'  => $onItsSite('youtube_url', $profile['youtube_url']),
            ],
            'links'       => OperatorLinkRules::fromStored($profile['links']),
            'logo_url'    => $logoUrl,
        ];
    }

    /**
     * Resolve a peepso-page's avatar URL — page upload, shared operator
     * branding, then the chain-imported logo. Empty string when none
     * resolves; the frontend renders the initials monogram fallback.
     *
     * `$validatorRows` (when non-null) is the page's slice of the
     * PageCardPrefetcher batch — its first row's logo_url replaces the
     * findLogoByPageId query in the final step.
     *
     * @phpstan-param list<ValidatorCardRow>|null $validatorRows
     */
    private static function resolvePageAvatarUrl(
        int $pageId,
        ?array $validatorRows = null,
        ?string $batchedValidatorLogo = null,
        ?string $operatorProfileLogo = null
    ): string
    {
        // 1. PeepSo page avatar (manual upload).
        if (class_exists('PeepSoPagePhoto')) {
            $photo = \PeepSoPagePhoto::get_instance();
            if ($photo) {
                $url = $photo->get_page_avatar_url($pageId);
                if (is_string($url) && $url !== '') {
                    return $url;
                }
            }
        }

        // 2. WP featured image — where a claimer's uploaded avatar lands
        //    (POST /pages/{id}/avatar pins it via set_post_thumbnail).
        $thumb = get_the_post_thumbnail_url($pageId, 'thumbnail');
        if (is_string($thumb) && $thumb !== '') {
            return $thumb;
        }

        // 3. Shared operator branding. A page-specific upload above wins;
        // one account logo then carries consistently across its chains.
        if ($operatorProfileLogo !== null && $operatorProfileLogo !== '') {
            return $operatorProfileLogo;
        }

        // 4. Auto-imported validator logo (self-hosted). Lowest precedence,
        //    so a claimer/manual image above always overrides it.
        if ($validatorRows !== null) {
            $first = $validatorRows[0] ?? null;
            $logo  = $first !== null ? $first->logo_url : null;
            if (!is_string($logo) || $logo === '') {
                // Prefetch mode: the card row's logo is empty (e.g. a
                // wallet-link row whose logo lives only on a meta-bound
                // validator the card-rows batch couldn't surface). Read the
                // page's slice of PageCardPrefetcher's validator_logos batch
                // instead of a per-card findLogoByPageId (the old N+1 —
                // 2 queries per validator card).
                $logo = $batchedValidatorLogo;
            }
        } else {
            // Single-card path (no prefetch bundle) — per-page resolution.
            $logo = \BCC\Trust\Onchain\Repositories\ValidatorRepository::findLogoByPageId($pageId);
        }
        if (is_string($logo) && $logo !== '') {
            // `logo_url` is stored ABSOLUTE (host baked in at sideload). A
            // sibling-host upload (stage./apex) is re-based onto this site's
            // uploads at read time — the 2026-11-12 stage-host incident.
            return (string) \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase($logo);
        }

        // 5. Empty → frontend renders the initials monogram fallback.
        return '';
    }

    /**
     * The picture each page shows on its own card, for a list that names
     * pages without building their cards: the page's upload, its operator
     * branding, its imported logo ({@see resolvePageAvatarUrl()}), and ''
     * when it has none. Never the owner's profile picture: a page and the
     * member who runs it are two separate things.
     *
     * Read in batches, so the number of queries doesn't grow with the list.
     *
     * @param list<int> $pageIds bounded by the caller (100 at most, the
     *        operator resolver's own bound)
     * @return array<int, string> page id => URL or ''
     */
    public static function pageAvatarUrls(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        _prime_post_caches($pageIds, false, true);
        $attachmentIds    = [];
        $validatorPageIds = [];
        foreach ($pageIds as $pageId) {
            $attachmentIds[] = (int) get_post_meta($pageId, '_thumbnail_id', true);
            if (PageTypeMap::kindForStoredPageType((string) get_post_meta($pageId, '_bcc_page_type', true)) === 'validator') {
                $validatorPageIds[] = $pageId;
            }
        }

        $logos    = [];
        $profiles = [];
        if ($validatorPageIds !== []) {
            $logos     = ValidatorRepository::findLogosByPageIds($validatorPageIds);
            $operators = array_filter(
                ClaimRepository::resolveVerifiedOperatorsWithMethodsForPages($validatorPageIds)['operators'],
                // The posts are primed above: no query per page.
                static fn (array $operator, int $pageId): bool => self::claimantMaySpeakForPage(
                    (int) get_post_field('post_author', $pageId),
                    $operator['user_id']
                ),
                ARRAY_FILTER_USE_BOTH
            );
            $profiles  = (new OperatorProfileRepository())->findPublicForResolvedPages($operators);
            foreach ($profiles as $profile) {
                $attachmentIds[] = (int) $profile['logo_attachment_id'];
            }
        }
        $attachmentIds = array_values(array_unique(array_filter($attachmentIds, static fn (int $id): bool => $id > 0)));
        if ($attachmentIds !== []) {
            _prime_post_caches($attachmentIds, false, true);
        }

        $urls = [];
        foreach ($pageIds as $pageId) {
            $urls[$pageId] = self::resolvePageAvatarUrl(
                $pageId,
                [],
                $logos[$pageId] ?? null,
                self::operatorProfileLogoUrl($profiles[$pageId] ?? null)
            );
        }

        return $urls;
    }

    /**
     * Resolve a WP user's avatar URL via core's get_avatar_url. Honors
     * Gravatar / Buddyboss / PeepSo overrides because they all hook
     * the `get_avatar_url` filter. Empty string when no avatar resolves.
     */
    /**
     * Resolve the URL of a member's avatar for the card crest.
     *
     * Prefers PeepSo's avatar resolution (`PeepSoUser::get_avatar`)
     * because PeepSo stores custom avatars at its own filesystem path
     * (`/wp-content/peepso/users/{id}/avatar-full.jpg`) — WordPress's
     * native `get_avatar_url()` does not see those files unless PeepSo
     * is also filtering the WP avatar pipeline (which depends on a
     * plugin option that isn't guaranteed on). Asking PeepSo directly
     * gives us the canonical resolved URL — custom upload first,
     * configured Gravatar fallback second, default avatar third.
     *
     * Falls back to WP's `get_avatar_url` when PeepSo isn't loaded so
     * the crest still resolves on installations without PeepSo.
     */
    private static function resolveMemberAvatarUrl(int $userId): string
    {
        // Cached, shared seam (§11) — see bcc-core PeepSoMediaCache for the
        // PeepSo-first resolution + why caching the URL is safe.
        return \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($userId);
    }

    /**
     * Build the §2.9 Crest view-model. `background_kind` is one of
     * `chain` / `tier` / `solid`; `background_value` is a chain slug,
     * reputation_tier, or hex string respectively. `image_url` is null when
     * the entity has no custom crest image — frontend falls back to
     * `initials + monogram_color` inside the hex.
     *
     * @return array{initials: string, monogram_color: string, background_kind: string, background_value: string, image_url: string|null, image_fallback_url: string|null}
     */
    private static function buildCrest(string $name, string $backgroundKind, string $backgroundValue, string $imageUrl = ''): array
    {
        $initials = '';
        $name = ValidatorDisplayName::forCrest(trim($name));
        if ($name !== '') {
            $tokens = preg_split('/\s+/u', $name) ?: [];
            $tokens = array_slice($tokens, 0, 2);
            foreach ($tokens as $token) {
                if ($token === '') {
                    continue;
                }
                // First grapheme of each token, uppercased.
                $first = function_exists('mb_substr')
                    ? mb_substr($token, 0, 1)
                    : substr($token, 0, 1);
                $initials .= function_exists('mb_strtoupper')
                    ? mb_strtoupper($first)
                    : strtoupper($first);
            }
        }
        if ($initials === '') {
            $initials = '?';
        }

        // V1 monogram_color: deterministic pick from a small palette
        // hashed off the name. The palette is a Phase-1 placeholder —
        // chain-aware coloring lands when onchain meta is wired.
        $palette = ['#1a0f3e', '#0f3e2a', '#3e1a0f', '#0f3e3e', '#3e0f1a', '#3e3a0f'];
        $hash    = crc32($name);
        $color   = $palette[$hash % count($palette)];

        // F-187: an IPFS image (NFT collection art, stored canonical on
        // ipfs.io) is served on BCC_IPFS_GATEWAY with the ipfs.io copy as
        // `image_fallback_url`. present() only, NOT sanitize: the crest also
        // carries uploaded page/user art, which passes through unchanged.
        $image = \BCC\Trust\Onchain\ValueObjects\IpfsImageUrl::present($imageUrl !== '' ? $imageUrl : null);

        return [
            'initials'           => $initials,
            'monogram_color'     => $color,
            'background_kind'    => $backgroundKind,
            'background_value'   => $backgroundValue,
            'image_url'          => $image['url'],
            'image_fallback_url' => $image['fallback_url'],
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Stats
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param PageReadModelRow|null $rm
     * @param bool $watchersHidden the page's owner hides their number of watchers: it is left out, for
     *                             every viewer, because a 0 would be a false number
     * @return list<Stat>
     */
    private static function buildPageStats(int $trustScore, ?object $rm, bool $watchersHidden): array
    {
        $followers    = $rm !== null ? (int) $rm->follower_count : 0;
        $reviews      = $rm !== null ? (int) $rm->vote_count : 0;
        $endorsements = $rm !== null ? (int) $rm->endorsement_count : 0;

        return [
            ['key' => 'trust',        'label' => 'Trust',        'value' => (string) $trustScore, 'raw' => $trustScore,  'format' => 'score'],
            ...($watchersHidden ? [] : [['key' => 'followers', 'label' => 'Followers', 'value' => (string) $followers, 'raw' => $followers, 'format' => 'count']]),
            ['key' => 'reviews',      'label' => 'Reviews',      'value' => (string) $reviews,    'raw' => $reviews,      'format' => 'count'],
            ['key' => 'endorsements', 'label' => 'Vouches', 'value' => (string) $endorsements, 'raw' => $endorsements, 'format' => 'count'],
        ];
    }

    /**
     * @param int $watchersCount Passed in from getSummary's
     *                           `followers_count` so the 3-col
     *                           StatsPanel isn't sparse — no re-query.
     * @param int $watchingCount Passed in from getSummary's
     *                           `following_count` — the active side of
     *                           the same graph, also already resolved.
     * @param int $reviewsWritten Passed in from getSummary's
     *                           `engagement.reviews_written`, which is
     *                           where §K2 count privacy is applied. This
     *                           method deliberately takes NO prefetch
     *                           bundle: it used to read the count from
     *                           `reviews_written_counts` itself, and that
     *                           second source is exactly how the tile came
     *                           to publish a number the profile hid
     *                           (F-283). One source, narrowed once.
     * @return list<Stat>
     */
    private static function buildMemberStats(
        int $trustScore,
        int $watchersCount,
        int $watchingCount,
        int $reviewsWritten
    ): array {
        // ⚠ A PURE MAPPER, deliberately. Every count arrives ALREADY
        // NARROWED by `UserViewService::getSummary()` (§K2 count privacy,
        // F-283), so this method holds no privacy logic and reads no
        // counts of its own. It used to read `reviews_written` from the
        // prefetch bundle directly, which is exactly how that tile came
        // to publish a number the profile hid — a second source is a
        // second chance to forget the rule. Do not reintroduce one.

        return [
            ['key' => 'trust',           'label' => 'Trust',    'value' => (string) $trustScore,     'raw' => $trustScore,     'format' => 'score'],
            ['key' => 'reviews_written', 'label' => 'Reviews',  'value' => (string) $reviewsWritten, 'raw' => $reviewsWritten, 'format' => 'count'],
            ['key' => 'watchers',        'label' => 'Watchers', 'value' => (string) $watchersCount,  'raw' => $watchersCount,  'format' => 'count'],
            // Active side of the follow graph. Emitted even at zero — the
            // card shows both sides of a member's identity block, and a
            // missing key there would read as broken rather than empty.
            ['key' => 'watching',        'label' => 'Watching', 'value' => (string) $watchingCount,  'raw' => $watchingCount,  'format' => 'count'],
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Permissions
    // ──────────────────────────────────────────────────────────────────

    /**
     * Card kinds that take no review before somebody claimed the page.
     * Reviews that exist stay readable and removable. One line per kind.
     */
    private const REVIEWED_ONCE_CLAIMED = [
        'validator_card',
    ];

    /**
     * @param array<string, mixed> $endorseEligibility
     * @param array{allowed: bool, unlock_hint: string|null, reason_code: string|null} $canMessage
     * @return array<string, mixed>
     */
    private function resolvePagePermissions(
        int $viewerId,
        bool $viewerIsClaimer,
        array $endorseEligibility,
        int $pageOwnerUserId,
        ?string $targetKind,
        int $targetId,
        array $canMessage = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'not_applicable']
    ): array {
        // §J.6 attestation permissions: the service handles both anon
        // (returns "Sign in to <verb>." aspirational copy across all
        // three actions, visible path per §N7) and authed branches
        // (tier-gated + self-target-prevented).
        //
        // Nobody vouches for or backs their own page, whichever record says
        // it is theirs: the write refuses the same (assertNotSelfTarget()).
        $ownPage          = $viewerId > 0 ? \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->isOwnPage($targetId, $viewerId) : false;
        $attestationPerms = $this->attestationService->getViewerActionPermissions(
            $viewerId,
            $ownPage === true ? $viewerId : $pageOwnerUserId
        );
        if ($ownPage === null) {
            $attestationPerms['can_vouch'] = $attestationPerms['can_stand_behind'] = [
                'allowed'     => false,
                'unlock_hint' => MemberTargetAccess::UNAVAILABLE_MESSAGE,
            ];
        }
        $attestationFields = [
            'can_vouch'        => self::attestationPermToCardPerm($attestationPerms['can_vouch']),
            'can_stand_behind' => self::attestationPermToCardPerm($attestationPerms['can_stand_behind']),
            'can_report'       => self::attestationPermToCardPerm($attestationPerms['can_report']),
        ];

        // UNCLAIMED page (post_author 0 — nobody has claimed it yet): vouch,
        // back and report are structurally unavailable, for EVERY viewer,
        // anon included. The cast write refuses the same target
        // (AttestationService::checkCastEligibility → resolveTargetOwnerUserId
        // reads the same post_author → 404), so offering the action only
        // produced a button whose write always failed. Hidden per §N7 (no
        // hint); `unclaimed` tells the client WHY, so it can show Message
        // in its place. Decided here, not in getViewerActionPermissions():
        // that resolver treats target 0 as "viewer gates only" for the
        // endorse gate (EndorsementService::resolveViewerVouchGate).
        if ($pageOwnerUserId <= 0) {
            $unclaimed = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unclaimed'];
            $attestationFields = [
                'can_vouch'        => $unclaimed,
                'can_stand_behind' => $unclaimed,
                'can_report'       => $unclaimed,
            ];
            // Same answer, same condition: a review waits for the claim too.
            if (in_array($targetKind, self::REVIEWED_ONCE_CLAIMED, true)) {
                $attestationFields['can_review'] = $unclaimed;
            }
        } elseif ($viewerId === $pageOwnerUserId) {
            // Before the member's own state: nothing they reach unlocks it.
            // POST /posts refuses it as well (VoteEligibilityChecker).
            $attestationFields['can_review'] = self::deny("You can't review your own page.", 'self_action_blocked');
        }

        if ($viewerId <= 0) {
            // Legacy permissions stay in their existing locked shape;
            // attestation fields use the service's anon copy.
            // can_message rides along so an anon viewer on a
            // messageable validator still sees the sign-in path (and
            // `not_applicable` — hidden — everywhere else).
            return array_merge(
                self::lockedPagePermissions(),
                $attestationFields,
                ['can_message' => $canMessage]
            );
        }

        return array_merge(
            [
                'can_watch'          => self::allow(),
                // An unclaimed validator and the page's owner: $attestationFields has the answer.
                'can_review'         => $this->writeReviewPermission($viewerId),
                'can_review_caution' => null, // One card only: withOneCardPermissions().
                // §4.4 can_open_dispute — the OWNER vote-dispute entry
                // (DisputeCallout → OpenDisputeModal → POST /disputes). In
                // a list it says only who owns the page (request-cached,
                // primed there); one card says what would stop a new
                // dispute, see withOneCardPermissions().
                'can_open_dispute'   => match (\BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->isOwner($targetId, $viewerId)) {
                    true  => self::allow(),
                    false => self::deny(null, 'not_page_owner'),
                    null  => self::deny(null, 'unavailable'),
                },
                // §V1.5 — endorse eligibility is precomputed by
                // EndorsementService::getEndorseEligibility, the READ-ONLY
                // preflight for the vouch write path. It is vouch-aligned:
                // it delegates to the same Neutral-standing tier gate vouch
                // uses, AttestationService::getViewerActionPermissions()
                // ['can_vouch']. Pass-through the shape it already produces.
                //
                // This used to say it mirrored "the gates inside
                // endorsePage". That method is retired and so are the
                // legacy quest / account-age / fraud gates it held, so the
                // sentence pointed at a gate set that no longer decides
                // anything. See getEndorseEligibility's own docblock.
                'can_endorse'        => $endorseEligibility,
                'can_post_as_entity' => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                'can_edit_bio'       => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                'can_edit_image'     => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                // Contract v1.NEXT: owner controls with no flag of their own
                // yet (can_edit_bio above now covers the profile text: name,
                // bio, banner). Owner-only until team members exist; then
                // the page role policy decides them.
                'can_manage_team'        => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                'can_edit_links'         => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                'can_edit_notifications' => $viewerIsClaimer ? self::allow() : self::deny(null, 'not_claimer'),
                // Mirrors the DM write gates exactly (MessagesService's
                // single policy evaluator) against the page's resolved
                // operator, or the queue-mode gates when the validator
                // has never been claimed.
                'can_message'        => $canMessage,
            ],
            // §J.6 Trust Attestation Layer permissions. Tier-gated +
            // self-target-prevented. The shapes are
            // {allowed, unlock_hint, reason_code} per CardPermissionEntry;
            // reason_code is null at V1 (the FE only needs allowed +
            // unlock_hint for the AttestationActionCluster's render).
            $attestationFields
        );
    }

    /**
     * Validator messaging: resolve WHERE a message to this page would
     * go, plus the viewer's can_message permission — from ONE operator
     * resolution so the rendered button and the send path can never
     * disagree.
     *
     * destination:
     *   none        — not a validator page, or the surface is disarmed
     *   operator    — exactly one verified operator; live DM
     *   queue       — never claimed; message is durably queued for the
     *                 FIRST verified operator
     *   unavailable — previously claimed but currently unclaimed, OR
     *                 AMBIGUOUS (>1 verified operator), OR the operator
     *                 is suspended (the profile's rule and exceptions,
     *                 {@see ProfileAccess::suspendedAuthorsHiddenFrom()}).
     *                 Deliberately ONE value for all: the wire must not
     *                 reveal which it is, and no identity is ever
     *                 emitted for them.
     *
     * Who the operator is goes to signed-in members only, as the handle and
     * nothing else; a signed-out reader gets `operator: null` beside the same
     * destination. A refusal (messages off, a block, the viewer's own
     * suspension) shows in can_message alone: destination and handle stay as
     * they are.
     *
     * @param array<string, mixed>|null $prefetched
     * @return array{
     *     messaging: array{destination: string, operator: array{handle: string}|null},
     *     can_message: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     * }
     */
    private static function resolvePageMessagingState(
        string $kind,
        int $pageId,
        int $viewerId,
        ?array $prefetched,
        bool $operatorWithheld
    ): array {
        $none = [
            'messaging'   => ['destination' => 'none', 'operator' => null],
            'can_message' => self::deny(null, 'not_applicable'),
        ];

        // V1 scope: validator pages only. Project/creator claim
        // semantics need a separate audit before they accept messages.
        if ($kind !== 'validator' || !MessagesService::validatorMessagingEnabled()) {
            return $none;
        }

        /** @var array{state: string, user_id: int|null} $resolution */
        $resolution = ($prefetched !== null && isset($prefetched['page_operators']))
            ? ($prefetched['page_operators'][$pageId]
                ?? ['state' => ClaimRepository::OPERATOR_UNCLAIMED, 'user_id' => null])
            : ClaimRepository::resolveVerifiedOperatorForPage($pageId);

        if ($resolution['state'] === ClaimRepository::OPERATOR_AMBIGUOUS) {
            return [
                'messaging'   => ['destination' => 'unavailable', 'operator' => null],
                'can_message' => self::deny(null, 'not_applicable'),
            ];
        }

        if ($resolution['state'] === ClaimRepository::OPERATOR_RESOLVED && $resolution['user_id'] !== null) {
            $operatorId = $resolution['user_id'];

            if ($operatorWithheld) {
                return [
                    'messaging'   => ['destination' => 'unavailable', 'operator' => null],
                    'can_message' => self::deny(null, 'not_applicable'),
                ];
            }

            $perm = ($prefetched !== null && isset($prefetched['message_eligibility']))
                ? ($prefetched['message_eligibility'][$pageId]
                    ?? MessagesService::canMessage($viewerId, $operatorId))
                : MessagesService::canMessage($viewerId, $operatorId);

            return [
                'messaging'   => [
                    'destination' => 'operator',
                    'operator'    => $viewerId > 0 ? self::buildOperatorMini($operatorId) : null,
                ],
                'can_message' => $perm,
            ];
        }

        // UNCLAIMED. Queue only when this page has NEVER been
        // activated — a previously activated page that is currently
        // unclaimed does not reopen the first-claim backlog.
        $activated = ($prefetched !== null && isset($prefetched['page_activations']))
            ? (bool) ($prefetched['page_activations'][$pageId] ?? false)
            : ValidatorMsgActivationRepository::getByPageId($pageId) !== null;

        if ($activated) {
            return [
                'messaging'   => ['destination' => 'unavailable', 'operator' => null],
                'can_message' => self::deny(null, 'not_applicable'),
            ];
        }

        return [
            'messaging'   => ['destination' => 'queue', 'operator' => null],
            'can_message' => MessagesService::senderEligibility($viewerId),
        ];
    }

    /**
     * @return array{handle: string}|null
     */
    private static function buildOperatorMini(int $userId): ?array
    {
        $user = get_userdata($userId);
        if ($user === false) {
            return null;
        }

        return ['handle' => \BCC\Trust\Core\Support\PublicIdentity::forUser($user)['handle']];
    }

    /**
     * Adapt an AttestationService permission entry into the
     * CardPermissionEntry shape (adds reason_code: null since the
     * §J.6 attestation flow doesn't carry reason codes at V1).
     *
     * @param array{allowed: bool, unlock_hint: string|null} $entry
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private static function attestationPermToCardPerm(array $entry): array
    {
        return [
            'allowed'     => $entry['allowed'],
            'unlock_hint' => $entry['unlock_hint'],
            'reason_code' => null,
        ];
    }

    /**
     * @param array<string, mixed>|null $prefetched MemberCardPrefetcher bundle on list paths
     * @return array<string, Permission|null>
     */
    private function resolveMemberPermissions(int $targetUserId, int $viewerId, ?array $prefetched = null): array
    {
        // §J.6 attestation permissions on member cards (target_kind=
        // user_profile per §J.1). Service handles anon ("Sign in to…")
        // + self-target (hidden) + tier-gating uniformly.
        $attestationPerms = $this->attestationService->getViewerActionPermissions(
            $viewerId,
            $targetUserId
        );
        $attestationFields = [
            'can_vouch'        => self::attestationPermToCardPerm($attestationPerms['can_vouch']),
            'can_stand_behind' => self::attestationPermToCardPerm($attestationPerms['can_stand_behind']),
            'can_report'       => self::attestationPermToCardPerm($attestationPerms['can_report']),
        ];

        if ($viewerId <= 0) {
            return array_merge(self::lockedMemberPermissions(), $attestationFields);
        }
        $isSelf = $viewerId === $targetUserId;

        return array_merge(
            [
                // "Watch" on a member card = follow that user. Self-follow is meaningless.
                'can_watch'          => $isSelf ? self::deny(null, 'self_action_blocked') : self::allow(),
                'can_review'         => $isSelf
                    ? self::deny(null, 'self_action_blocked')
                    : $this->memberReviewPermission($targetUserId, $viewerId, $prefetched),
                'can_review_caution' => null, // One card only: withOneCardPermissions().
                // The same on a member's own page, whose owner is the
                // member. Members can't dispute votes on each other.
                'can_open_dispute'   => $isSelf ? self::allow() : self::deny(null, 'not_applicable'),
                // Endorsements target page-cards (validator/project/creator)
                // only. Members are followed/reviewed via different surfaces.
                'can_endorse'        => self::deny(null, 'not_applicable'),
                'can_post_as_entity' => self::deny(null, 'not_applicable'),
                // F-246: the live DM gate for this viewer → this member,
                // so the /messages/new recipient picker and its ?to_user
                // pin can say "can't message" before the user writes. The
                // same evaluator as POST /me/conversations and the
                // profile's permissions.can_message; batched on list
                // paths (MemberCardPrefetcher), single read otherwise.
                // Self → self_action_blocked.
                'can_message'        => self::memberMessagePermission($targetUserId, $viewerId, $prefetched),
                'can_edit_bio'       => $isSelf ? self::allow() : self::deny(null, 'not_owner'),
                // Page-image editing applies to claimed validator/project/
                // creator pages; member self-avatars use /me/profile/avatar.
                'can_edit_image'     => self::deny(null, 'not_applicable'),
            ],
            $attestationFields
        );
    }

    /**
     * May the owner of this page open a dispute now, and if not, why and
     * until when. Same limits as POST /disputes.
     *
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null, next_action_at: string|null}
     */
    private static function openDisputePermission(int $pageId, int $ownerId): array
    {
        try {
            $refusal = DisputeRepository::openingRefusal($pageId, $ownerId);
        } catch (RepositoryReadFailure) {
            $refusal = ['reason_code' => 'unavailable', 'next_action_at' => null];
        }
        if ($refusal === null) {
            return self::allow() + ['next_action_at' => null];
        }

        return self::deny(match ($refusal['reason_code']) {
            'dispute_limit_reached'  => 'Only ' . BCC_DISPUTES_MAX_PER_PAGE . ' disputes can be opened here in ' . DisputeRepository::LIMIT_DAYS . ' days, and that limit is reached.',
            'reporter_limit_reached' => 'You have ' . BCC_DISPUTES_REPORTER_MAX_ACTIVE . ' open disputes. You can open another one when one of them has ended.',
            'already_disputed'       => 'Every downvote here already has a dispute.',
            'unavailable'            => MemberTargetAccess::UNAVAILABLE_MESSAGE,
            default                  => null,
        }, $refusal['reason_code']) + ['next_action_at' => DisputeVoteService::iso($refusal['next_action_at'])];
    }

    /**
     * §4.4 can_claim (F-301) — page cards only. Mirrors the claim write's
     * viewer gates (POST /pages/:id/claim): signed in, and not suspended
     * (admin bypass off, F-109). Whether the page is claimable at all is
     * `claim_target` (null → `not_applicable`). The wallet proof and the
     * page binding are checked by the write itself, never predicted here.
     *
     * An UNKNOWN suspension state (null) is allowed: display only, the
     * write gate fails closed on its own.
     *
     * F-515: a page that cannot be claimed at all (`claim_target.claimable`
     * false) answers `not_claimable` with the same hint, checked FIRST: it
     * is a fact about the page, whoever is asking, and the write refuses it
     * the same way.
     *
     * @param array{claimable: bool, unclaimable_hint: string|null}|null $claimTarget
     * @return Permission
     */
    private static function resolveCanClaim(int $viewerId, ?array $claimTarget): array
    {
        if ($claimTarget === null) {
            return self::deny(null, 'not_applicable');
        }
        if (!$claimTarget['claimable']) {
            return self::deny($claimTarget['unclaimable_hint'], 'not_claimable');
        }
        if ($viewerId <= 0) {
            return self::deny('Sign in to claim this page.', 'signin_required');
        }
        if (\BCC\Core\Permissions\Permissions::suspensionState($viewerId, false) === true) {
            return self::deny('Your account is suspended, so you cannot claim pages.', 'suspended');
        }
        return self::allow();
    }

    /**
     * @return array<string, Permission|null>
     */
    private static function lockedPagePermissions(): array
    {
        $sign = self::deny('Sign in to interact', 'signin_required');
        return [
            'can_watch'          => $sign,
            'can_review'         => $sign,
            'can_review_caution' => null,
            'can_open_dispute'   => $sign,
            'can_endorse'        => $sign,
            'can_post_as_entity' => $sign,
            // Owner-only controls are HIDDEN from a signed-out viewer (no
            // hint): signing in would not unlock them (contract v1.NEXT).
            'can_edit_bio'           => self::deny(null, 'not_claimer'),
            'can_edit_image'     => $sign,
            'can_manage_team'        => self::deny(null, 'not_claimer'),
            'can_edit_links'         => self::deny(null, 'not_claimer'),
            'can_edit_notifications' => self::deny(null, 'not_claimer'),
        ];
    }

    /**
     * F-246: a signed-in viewer's can_message on a member card. Prefers
     * the MemberCardPrefetcher batch (canMessageMany) and falls back to
     * the single read (canMessage) — the two are pinned identical for the
     * same pair (MessagesService docblock + its test).
     *
     * @param array<string, mixed>|null $prefetched
     * @return Permission
     */
    private static function memberMessagePermission(int $targetUserId, int $viewerId, ?array $prefetched): array
    {
        // Anonymous viewers keep not_applicable (contract: unchanged for
        // anon). resolveMemberPermissions() returns before reaching here
        // for anon today; this guard keeps it true if that ever changes —
        // canMessage(0, …) would answer auth_required instead.
        if ($viewerId <= 0) {
            return self::deny(null, 'not_applicable');
        }
        if ($prefetched !== null
            && isset($prefetched['message_eligibility'])
            && is_array($prefetched['message_eligibility'])
            && isset($prefetched['message_eligibility'][$targetUserId])
        ) {
            /** @var Permission $perm */
            $perm = $prefetched['message_eligibility'][$targetUserId];
            return $perm;
        }
        return MessagesService::canMessage($viewerId, $targetUserId);
    }

    /**
     * @return array<string, Permission|null>
     */
    private static function lockedMemberPermissions(): array
    {
        $sign = self::deny('Sign in to interact', 'signin_required');
        return [
            'can_watch'          => $sign,
            'can_review'         => $sign,
            'can_review_caution' => null,
            'can_open_dispute'   => self::deny(null, 'not_applicable'),
            'can_endorse'        => self::deny(null, 'not_applicable'),
            'can_post_as_entity' => self::deny(null, 'not_applicable'),
            'can_edit_bio'       => $sign,
            'can_edit_image'     => self::deny(null, 'not_applicable'),
        ];
    }

    /**
     * can_review on a MEMBER card: the member first (MemberTargetAccess, the
     * rule POST /posts applies to a review of them), then the viewer's own
     * capability (writeReviewPermission()). The member comes first so a
     * viewer who may not review them is never told what to unlock.
     *
     * The hint names no reason. A list reads both from its prefetch
     * (MemberCardPrefetcher); a single card asks here.
     *
     * @param array<string, mixed>|null $prefetched
     * @return Permission
     */
    private function memberReviewPermission(int $targetUserId, int $viewerId, ?array $prefetched): array
    {
        $access = MemberCardPrefetcher::reviewAccess($prefetched, $viewerId, $targetUserId)
            ?? MemberTargetAccess::check($viewerId, $targetUserId);
        if ($access === MemberTargetAccess::UNAVAILABLE) {
            return self::deny(MemberTargetAccess::UNAVAILABLE_MESSAGE, 'unavailable');
        }
        if ($access !== MemberTargetAccess::OPEN) {
            return self::deny("You can't review this member.", 'review_unavailable');
        }

        return $this->writeReviewPermission($viewerId, MemberCardPrefetcher::viewerWriteReview($prefetched, $viewerId));
    }

    /** @var array<int, \BCC\Trust\Core\ValueObjects\CapabilityDecision> viewer id => the write_review decision, for this request */
    private array $writeReviewDecisions = [];

    /**
     * §4.4 can_review — the CapabilityResolver is authoritative since
     * the Rank Phase 5 atomic cutover (Apprentice+ AND Neutral+; New
     * Members denied, Journeyman never required). Denials keep the
     * generic `feature_locked` reason_code the FE already renders; the
     * unlock hint states the requirement (same copy as the write path
     * in PostsService::createReview).
     *
     * F-469: a standing that could not be read is not a missing
     * requirement. It says so (the attestation entries' sentence), with
     * the `unavailable` reason code, never the "keep your standing" hint.
     *
     * The decision depends on the viewer alone, so a list of member cards
     * passes the one its prefetch computed for the page
     * (MemberCardPrefetcher::viewerWriteReview()); without it, it is read
     * here, once per viewer and request. A decision that could not be made
     * is not kept: the next card asks again.
     *
     * @return Permission
     */
    private function writeReviewPermission(int $viewerId, ?\BCC\Trust\Core\ValueObjects\CapabilityDecision $decided = null): array
    {
        $decision = $decided ?? $this->writeReviewDecisions[$viewerId] ?? null;
        if ($decision === null) {
            $decision = $this->capabilityResolver->can($viewerId, 'write_review');
            if ($decision->reason !== 'unavailable') {
                $this->writeReviewDecisions[$viewerId] = $decision;
            }
        }
        if ($decision->isAllowed()) {
            return self::allow();
        }
        if ($decision->reason === 'unavailable') {
            return self::deny(
                'Your standing could not be checked right now. Please try again.',
                'unavailable'
            );
        }
        return self::deny(
            'Become an Apprentice and keep your standing at Neutral or better to write reviews.',
            'feature_locked'
        );
    }

    /**
     * Forwarder. The shape itself now lives in
     * {@see \BCC\Trust\Core\Support\Permission}, because
     * `docs/pattern-registry.md` names THIS method as the canonical
     * producer while `private` kept every other consumer from reaching
     * it -- so the triple got open-coded in fourteen files instead. The
     * forwarder is kept so the registry entry still resolves and so the
     * 28 call sites in this file need no edit.
     *
     * @return Permission
     */
    private static function allow(): array
    {
        return PermissionShape::allow();
    }

    /**
     * Forwarder -- see {@see self::allow()}.
     *
     * WARNING: the argument order is INVERTED relative to
     * `Permission::deny()`, which takes the reason code first because it
     * is the required one. Kept as-is here so this file 28 call sites
     * are untouched; a reader comparing the two should expect the swap.
     *
     * @return Permission
     */
    private static function deny(?string $unlockHint, string $reasonCode): array
    {
        return PermissionShape::deny($reasonCode, $unlockHint);
    }

    // ──────────────────────────────────────────────────────────────────
    // Links (frontend routes) + Actions (API endpoints)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Frontend navigation routes only — not API endpoints.
     *
     * `self`   — canonical entity page in the Next.js app
     * `review` — same entity page with the review composer pre-opened
     *
     * Field names stay semantic (the resource being navigated to),
     * never UI-action-specific. For state-changing operations the
     * frontend must use `actions`, never these.
     *
     * @return array{self: string, review: string}
     */
    private static function buildLinks(string $kind, string $handle): array
    {
        $base = CardUrlMap::frontendUrl($kind, $handle);
        return [
            'self'   => $base,
            'review' => $base . '?compose=review',
        ];
    }

    /**
     * API endpoints for page-cards (validator/project/creator).
     *
     * Both `watch` and `claim` are emitted self-describing — `body`
     * pre-baked so the frontend dispatches the action with zero
     * mapping logic ("frontend is dumb" rule).
     *
     * Every action carries:
     *   - method      — HTTP verb
     *   - href        — absolute API path
     *   - body        — pre-baked request body (when applicable)
     *   - idempotent  — safe to retry on network failure
     *                   (true for our server-side dedup'd POSTs:
     *                    watch → already_watching status,
     *                    claim → already_verified status)
     *   - requires_auth — true when the endpoint rejects anonymous calls
     *
     * `claim` is omitted when the page has no resolvable underlying
     * on-chain entity (validator or collection); the page isn't
     * claimable from this surface.
     *
     * `$prefetched` routes the page→entity resolution through the
     * PageCardPrefetcher batch (resolveEntitiesForPages) instead of
     * the per-page resolveEntityForPage query.
     *
     * @param array<string, mixed>|null $prefetched
     * @phpstan-param PageCardPrefetch|null $prefetched
     * @return array<string, Action>
     */
    private static function buildPageActions(string $kind, int $pageId, ?array $prefetched = null): array
    {
        $actions = [
            'watch' => [
                'method'        => 'POST',
                'href'          => '/wp-json/bcc/v1/me/watching/watch',
                'body'          => [
                    'target_kind' => $kind,
                    'target_id'   => $pageId,
                ],
                'idempotent'    => true,
                'requires_auth' => true,
            ],
        ];

        if ($prefetched !== null && isset($prefetched['page_entities'])) {
            $entity = $prefetched['page_entities'][$pageId] ?? null;
        } else {
            $entity = WalletRepository::resolveEntityForPage($pageId);
        }
        if ($entity !== null) {
            $actions['claim'] = [
                'method'        => 'POST',
                'href'          => '/wp-json/bcc/v1/pages/' . $pageId . '/claim',
                'body'          => [
                    'entity_type' => $entity['entity_type'],
                    'entity_id'   => $entity['entity_id'],
                ],
                'idempotent'    => true,
                'requires_auth' => true,
            ];
        }

        return $actions;
    }

    /**
     * API endpoints for member-cards. Members are not claimable in V1,
     * so only `watch` is emitted — same self-describing-body shape as
     * page-cards for cross-kind frontend uniformity.
     *
     * @return array<string, Action>
     */
    private static function buildMemberActions(int $userId): array
    {
        return [
            'watch' => [
                'method'        => 'POST',
                'href'          => '/wp-json/bcc/v1/me/watching/watch',
                'body'          => [
                    'target_kind' => 'member',
                    'target_id'   => $userId,
                ],
                'idempotent'    => true,
                'requires_auth' => true,
            ],
        ];
    }
    /**
     * Was this page's HANDLE made by a machine?
     *
     * ⭐ The other half of {@see ValidatorDisplayName::shown()}. That one
     * decides the NAME, which resyncs; this one
     * describes the HANDLE, which never does — so a card can say which of
     * its two identifiers a person actually chose.
     *
     * `ValidatorPageMinter` mints a slug of
     * `{moniker-slug}-{chain-slug}-{addr-tail-6}`, falling back to
     * `{chain-slug}-validator-{addr-tail-6}` when a chain returns no moniker
     * (jailed validators sometimes do not). Nobody picked that, and a client
     * that renders it as a chosen name invents an identity for an operator
     * who has not claimed the page.
     *
     * ⭐ PERMANENT, NOT A LIFECYCLE STATE, and that is a decision rather
     * than an omission. Claiming cannot change it: `$handle` is `post_name`
     * and there is no `wp_update_post` anywhere in `Domain/Onchain`, because
     * freezing the slug is exactly what keeps a shared `/v/<slug>` link
     * working across a rename (see the ⛔ block in the entity builder above,
     * and `ValidatorProfileMonikerTest::testPageIdentityIsNotTouched()`
     * which pins it). So a `true` here never has to become `false`.
     *
     * ## ⚠⚠ TWO STATES, where score_state has three
     *
     * {@see \BCC\Trust\Core\Support\ScoreState} needs a `null` because
     * its inputs come from a SEPARATE table read that collapses a failed
     * read into "absent" — so `unscored` would have been a fabricated fact.
     * This flag's input arrives in the SAME post record the card's kind,
     * title and slug come from: `PageCardPrefetcher` primes every postmeta
     * row for the batch in one round trip, and the builder has already read
     * `_bcc_page_type` off that cache to decide this card's KIND. If that
     * read cannot be trusted there is no card to carry a flag. So `false`
     * here means "no mint marker on a page we are otherwise rendering",
     * which is a fact and not a guess.
     *
     * ⚠ COSTS NOTHING ON THE LIST PATH for the same reason — one primed
     * cache hit per card, no query and no new prefetch map. A single-card
     * request pays exactly what its `_bcc_page_type` read already pays.
     *
     * ⚠ Not kind-gated. A project or creator page has no mint marker, so it
     * answers `false` from the same cache hit; gating would make `absent`
     * mean two different things on an entity card. Member and community
     * cards do not carry the key at all.
     */
    private static function handleIsMachineMade(int $pageId): bool
    {
        $marker = get_post_meta($pageId, ValidatorPageMinter::VALIDATOR_ID_META, true);

        return is_scalar($marker) && trim((string) $marker) !== '';
    }
}
