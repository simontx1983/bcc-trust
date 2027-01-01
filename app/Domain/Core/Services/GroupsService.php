<?php
/**
 * Groups Service — composes the cross-kind /bcc/v1/groups/{slug}
 * single-group view-model per §A2 + the group-detail page plan.
 *
 * Sibling to {@see HallsService} but cross-kind (nft / hall / system /
 * user). The Halls service stays Hall-only because it owns the
 * primary-Hall pointer state; this service is the read-only seam for
 * "any group, any kind."
 *
 * Composition (verbatim from the HallsService recipe, generalized
 * across kinds):
 *
 *   1. PeepSoGroupRepository::findGroupBySlugOrUnknown → display row
 *   2. GroupContextResolver::forGroup → type / privacy / verification
 *   3. PRIVACY GATE (defense-in-depth):
 *       - secret + viewer not member → null (endpoint maps to 404,
 *         never leaks existence)
 *       - closed + viewer not member → view-model with feed_visible
 *         + members_visible = false (description still surfaces;
 *         encourages buying in / requesting access)
 *       - open OR (any privacy + viewer is member) → full view-model
 *   4. GroupActivityHeatService::forGroups → activity heat tile
 *   5. PeepSoGroupRepository::findUserMemberships →
 *      viewer_membership block (anon → null)
 *   6. NFT enrichment (when type === 'nft'):
 *      - GatedGroupRepository::findManyByGroupIds + CollectionRepository
 *        ::findManyByIds → image_url + collection_stats
 *      - Non-holder viewer → permissions.can_join.unlock_hint with
 *        the standard "Hold an NFT…" copy (server-rendered, FE
 *        renders verbatim per §A4 / §N7)
 *
 * Per §1 the only DB seam this service uses is repositories. Per §8
 * the return value is a plain array; the endpoint wraps it in
 * ApiResponse::ok().
 *
 * @package BCC\Trust\Core\Services
 * @since V2 (group-detail page; 2026-05-08)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\GroupCoverUrlRepository;
use BCC\Trust\Core\Repositories\GroupPostPolicyRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\TrustGateMinRepository;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\HallCardFacts;
use BCC\Trust\Core\Support\PublicAllPolicy;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class GroupsService
{
    /**
     * Truncation length for the group description on the detail surface.
     * Same target as the discovery card (§4.7.4) — keeps the wire shape
     * consistent across surfaces.
     */
    private const DESCRIPTION_LIMIT = 200;

    public function __construct(
        private readonly ReputationRepository $reputationRepo,
        private readonly GroupContextResolver $groupContextResolver
    ) {
    }

    /**
     * Per-request memo for `getMembershipStatus` keyed by "viewer:group".
     * A single group-detail render asks the same (viewer, group) up to five
     * times (active-member, owner, can-use, can-manage, author gates); this
     * collapses those to one indexed lookup. GroupsService never mutates
     * membership, so within a request the value can't go stale.
     *
     * @var array<string, string|null>
     */
    private array $membershipStatusCache = [];

    /** @var array<int, int> Request-scoped viewer reputation (trust-gate checks over a list). */
    private array $viewerScoreMemo = [];

    /**
     * Server-pinned copy for the NFT-gate unlock hint surfaced on
     * permissions.can_join.unlock_hint when a non-holder views an
     * NFT-gated group. Mirrors UserGroupsEndpoint's standard copy so
     * the frontend can de-dupe a single string. Filterable so deployments
     * can localize without a code release.
     */
    private const NFT_UNLOCK_HINT_DEFAULT = 'Hold an NFT from this collection to join.';

    /**
     * Compose the /bcc/v1/groups/{slug} detail view-model. Cross-kind.
     *
     * Returns null when:
     *   - the slug doesn't resolve to a published peepso-group, OR
     *   - the group is `secret` AND the viewer isn't an active member
     *     (defense-in-depth — never leak existence).
     *
     * The endpoint maps a null return to a 404 envelope.
     *
     * Only the look-up of the slug can answer "could not be read", because
     * it fails alike for a group that exists and one that doesn't. From
     * there on a group whose kind can't be read stays null: any other answer
     * would tell a non-member that a secret group is there.
     *
     * @throws RepositoryReadFailure when the look-up did not run
     *
     * @return array{
     *   id: int,
     *   slug: string,
     *   name: string,
     *   type: string,
     *   privacy: string,
     *   description: string|null,
     *   image_url: string|null,
     *   member_count: int,
     *   verification: array{kind: string, label: string}|null,
     *   activity: array{posts_last_7d: int|null, active_members_7d?: int|null, last_activity_at: string|null, heat: string|null, heat_label: string|null},
     *   collection_stats: array<string, mixed>|null,
     *   validator_stats: array<string, mixed>|null,
     *   viewer_membership: array{is_member: bool, joined_at: string|null}|null,
     *   permissions: array{
     *     can_join: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *     can_leave: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *     can_read_feed: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     *   },
     *   feed_visible: bool,
     *   members_visible: bool,
     *   can_use_public_all: bool,
     *   can_manage_public_all_policy: bool,
     *   public_all_members_enabled: bool,
     *   can_edit: bool,
     *   chain_tag: string|null,
     *   trust_min: int|null,
     *   links: array{self: string},
     *   card: array<string, mixed>
     * }|null
     */
    public function getGroup(int $viewerId, string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }

        $row = PeepSoGroupRepository::findGroupBySlugOrUnknown($slug);
        if ($row === false) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the group could not be looked up');
        }
        if ($row === null) {
            return null;
        }

        $groupId = (int) $row->id;
        $ctx     = $this->groupContextResolver->forGroup($groupId);
        if ($ctx === null) {
            // Resolver returned null: post exists but isn't a peepso-group
            // (post-type mismatch). Safe to 404 — the row shape is wrong.
            return null;
        }

        $isMember = $this->viewerIsActiveMember($viewerId, $groupId);
        // Owners get a dedicated `can_leave` branch because
        // PeepSoGroupWriter::leave returns false (group would be
        // orphaned). Surfacing the gate on the permissions block lets
        // the FE render a disabled button with a server-pinned hint
        // instead of a live button that always 403s.
        $isOwner  = $isMember
            ? $this->viewerIsGroupOwner($viewerId, $groupId)
            : false;

        // F-272: the viewer's pending state (requested / invited), if any.
        $rawStatus = $this->membershipStatus($viewerId, $groupId);
        $isInvited = !$isMember && $rawStatus === PeepSoGroupRepository::PENDING_INVITE;

        // ── §S defense-in-depth gate #1: secret group, non-member → 404 ──
        // The one exception is the group's own invitee (F-272): the
        // invitation already told them it exists, and they need the page to
        // accept. They still read no feed or roster (see below).
        if ($ctx->privacy === PeepSoPrivacy::Secret && !$isMember && !$isInvited) {
            return null;
        }

        $heat = Plugin::instance()->groupActivityHeatService()->forGroups([$groupId]);
        $activity = $heat[$groupId] ?? [
            'posts_last_7d'    => 0,
            'active_members_7d' => 0,
            'last_activity_at' => null,
            'heat'             => 'cold',
            'heat_label'       => 'Quiet',
        ];

        $viewerMembership = $this->renderViewerMembership($viewerId, $groupId);

        // NFT enrichment is collection-driven; only NFT-type groups carry
        // image_url + collection_stats. Plain (Hall / system / user)
        // groups return null for both — the frontend falls back to the
        // initials cover used on /communities.
        $imageUrl        = null;
        $collectionStats = null;
        $isNftHolder     = null; // F-359: unknown unless a surface really checks
        if ($ctx->type === GroupType::Nft) {
            [$imageUrl, $collectionStats, $isNftHolder] =
                $this->resolveNftEnrichment($ctx, $viewerId, $isMember);
        }

        // Validator/delegator communities carry `validator_stats` instead
        // of `collection_stats` — nullable, so every other kind (and an
        // un-indexed validator) emits null and the FE renders nothing.
        $validatorStats = null;
        if ($ctx->type === GroupType::Validator) {
            $validatorStats = $this->resolveValidatorEnrichment($ctx);
        }

        // BCC trust-gate read (F-477): the canonical threshold (25/50/75)
        // the create flow locked at creation, through the ONE guarded reader
        // every surface shares. Plain-group only — NFT/Hall/delegator groups
        // use other gate paths. Null = the minimum could not be read: the
        // join verdict answers `unavailable` and the wire shows no minimum,
        // never a guessed "none" with a Join button beside it.
        $trustGateMin = 0;
        if ($ctx->type !== GroupType::Nft
            && $ctx->type !== GroupType::Hall
            && $ctx->type !== GroupType::Validator
        ) {
            $trustGateMin = TrustGateMinRepository::forGroup($groupId);
        }

        $permissions = $this->buildPermissions(
            $ctx,
            $viewerId,
            $isMember,
            $isNftHolder,
            $isOwner,
            $trustGateMin,
            is_string($validatorStats['min_stake_display'] ?? null) ? $validatorStats['min_stake_display'] : null,
            // F-271: a ban is a moderator removal; never offer Join.
            !$isMember && $this->membershipStatus($viewerId, $groupId) === 'banned'
        );

        // A secret group's invitee sees the page, never its posts: the feed
        // route still 404s every secret non-member (gateGroupFeed).
        if ($ctx->privacy === PeepSoPrivacy::Secret && !$isMember) {
            $permissions['can_read_feed'] = [
                'allowed'     => false,
                'unlock_hint' => 'Accept the invitation to read this community.',
                'reason_code' => 'not_member',
            ];
        }
        $permissions['can_request_join'] = $this->resolveCanRequestJoin($ctx, $viewerId, $isMember, $rawStatus, $groupId);

        $feedVisible    = $permissions['can_read_feed']['allowed'];
        $membersVisible = self::resolveMembersVisible($ctx, $isMember);

        // Owners/managers of a closed or secret plain group decide its
        // membership (requests, invites): the panel gate. Everyone else,
        // and every other kind, gets false.
        $canManageMembership = self::canManageMembership($ctx, $viewerId, $groupId);

        // Those same admins see how many requests wait on them; everyone
        // else gets null (no disclosure of the queue size). Requests exist
        // only on closed groups — a secret group is invite-only.
        $pendingRequestCount = null;
        if ($canManageMembership && $ctx->privacy === PeepSoPrivacy::Closed) {
            $pendingRequestCount = PeepSoGroupRepository::countPendingMembers($groupId, PeepSoGroupRepository::PENDING_REQUEST);
        }

        // Public-all fields for the group composer + owner control:
        //  - `can_use_public_all` (per-viewer) gates the composer's "PUBLIC"
        //    option. Only members author here, so the query is skipped for
        //    non-members (false).
        //  - `can_manage_public_all_policy` (per-viewer) reveals the owner
        //    control (owner/manager/site-admin — moderator excluded), via the
        //    canonical GroupsService::canManagePublicAllPolicy (no role logic
        //    re-derived here). Secret-non-members never reach this code (§S
        //    gate above 404s them).
        //  - `public_all_members_enabled` is the raw group opt-in. MINIMUM
        //    EXPOSURE: only actionable by managers (to render the toggle
        //    state), so it reflects the real value only when the viewer can
        //    manage it; every other viewer sees `false` (no config disclosure
        //    to ordinary/anon viewers). `can_use_public_all` already tells an
        //    ordinary member whether they may syndicate.
        $canUsePublicAll         = $isMember && $this->canUsePublicAll($viewerId, $groupId);
        $canManagePublicAll      = $this->canManagePublicAllPolicy($viewerId, $groupId);
        $publicAllMembersEnabled = $canManagePublicAll
            ? GroupPostPolicyRepository::publicAllMembersEnabled($groupId)
            : false;

        // Chain-tag resolution: reads from either `_bcc_gate_chain_id`
        // (NFT) or `_bcc_chain_tag` (plain). Halls + legacy untagged
        // groups return null — the FE renders no chip in that case.
        $chainMap = \BCC\Core\ServiceLocator::resolveChainRead()->resolveSlugsForGroups([$groupId]);
        $chainTag = $chainMap[$groupId] ?? null;

        $description  = self::truncateDescription((string) $row->post_content);
        // Topic Halls (F-597): a Hall's kind, topic and validators.
        $hallFacts    = $ctx->type === GroupType::Hall
            ? (HallCardFacts::forHalls([$groupId], [$groupId => $chainTag])[$groupId] ?? null)
            : null;
        $trustMinWire = $trustGateMin !== null && $trustGateMin > 0 ? $trustGateMin : null;

        // §4.4 card convergence (additive): the full community Card,
        // composed from the data already resolved above — zero extra
        // queries. New consumers render `group.card` via CardFactory;
        // the flat fields below remain for the migration window.
        $card = Plugin::instance()->cardViewService()->getCommunityCardFromGroupData(
            [
                'group_id'         => $groupId,
                'slug'             => (string) $row->post_name,
                'name'             => (string) $row->post_title,
                'type'             => $ctx->type->value,
                'privacy'          => $ctx->privacy->value,
                'member_count'     => (int) $row->member_count,
                'description'      => $description,
                'image_url'        => $imageUrl,
                // ⚠⚠ The group's own cover upload, rebased onto the
                // current content origin. ONE batched read, and null both
                // for no cover and for an untrusted read.
                // {@see GroupCoverUrlRepository::forGroups()}
                'cover_photo_url'  => GroupCoverUrlRepository::forGroups([$groupId])[$groupId] ?? null,
                'verification'     => $ctx->verification?->toApiResponse(),
                'collection_stats' => $collectionStats,
                'chain_tag'        => $chainTag,
                'trust_min'        => $trustMinWire,
                'viewer_is_member' => $isMember,
                // Null when the moderated posts could not be read: the card
                // then shows no posts or active stat (GroupActivityHeatService).
                'posts_last_7d'    => $activity['posts_last_7d'],
                'active_members_7d' => $activity['active_members_7d'] ?? null,
                'hall_kind'        => $hallFacts['hall_kind'] ?? null,
                'topic_label'      => $hallFacts['topic_label'] ?? null,
                'validator_count'  => $hallFacts['validator_count'] ?? null,
                // F-244: the page's own verdicts (real holder check here),
                // so the hero card and the membership strip cannot disagree.
                'can_join'                 => $permissions['can_join'],
                'can_request_join'         => $permissions['can_request_join'],
                'viewer_membership_status' => $viewerMembership['status'] ?? null,
            ],
            $viewerId
        );

        // F-187: an IPFS collection image (stored canonical on ipfs.io) is
        // served on BCC_IPFS_GATEWAY, with the ipfs.io copy as the fallback.
        // present() only — a non-IPFS URL passes through unchanged.
        $image = \BCC\Trust\Onchain\ValueObjects\IpfsImageUrl::present($imageUrl);

        return [
            'id'                => $groupId,
            'slug'              => (string) $row->post_name,
            'name'              => (string) $row->post_title,
            'type'              => $ctx->type->value,
            'privacy'           => $ctx->privacy->value,
            'description'       => $description,
            'image_url'         => $image['url'],
            'image_fallback_url' => $image['fallback_url'],
            'member_count'      => (int) $row->member_count,
            'verification'      => $ctx->verification?->toApiResponse(),
            'activity'          => $activity,
            'collection_stats'  => $collectionStats,
            'validator_stats'   => $validatorStats,
            'viewer_membership' => $viewerMembership,
            'permissions'       => $permissions,
            'feed_visible'      => $feedVisible,
            'members_visible'   => $membersVisible,
            'can_use_public_all'           => $canUsePublicAll,
            'can_manage_public_all_policy' => $canManagePublicAll,
            'public_all_members_enabled'   => $publicAllMembersEnabled,
            'pending_request_count'        => $pendingRequestCount,
            'can_manage_membership'        => $canManageMembership,
            // Staff only: opens the edit form (GET /me/groups/{id}/settings).
            'can_edit'                     => CommunitySettingsService::canEdit($viewerId, $ctx),
            // Same key vocabulary as the create-response on POST /me/groups
            // (MyGroupsEndpoint::postCreate) — `trust_min` is the canonical
            // signal that the group is reputation-gated (privacy === "open"
            // under the hood for trust groups). `chain_tag` is the chain
            // slug; null means untagged.
            'chain_tag'         => $chainTag,
            'trust_min'         => $trustMinWire,
            'links'             => ['self' => CardUrlMap::groupUrl($ctx->type->value, (string) $row->post_name)],
            'card'              => $card,
        ];
    }

    /**
     * Privacy-gate check for the group-scoped feed endpoint.
     *
     * Returns:
     *   - {kind: 'not_found'}     — group missing OR secret + non-member
     *   - {kind: 'allowed', group_id: int, public_only: bool}
     *                              — caller proceeds with
     *                                FeedRankingService::getGroupFeed.
     *                                `public_only` is FALSE for members
     *                                (they see members_only posts too) and
     *                                TRUE for non-members of any surviving
     *                                kind (nft / closed / open) — they get
     *                                the PUBLIC-only teaser feed.
     *
     * Phase 2 (per-post visibility teaser): non-members of nft/closed
     * groups are NO LONGER `forbidden` here. Instead they are `allowed`
     * with `public_only = true`, and the SQL filter in
     * PeepSoActivityRepository::getActivities restricts their candidate
     * set to `public_group` / `public_all` posts via an INNER JOIN —
     * `members_only` and absent-meta posts can never reach them. Secret
     * groups still short-circuit to `not_found` above (never leak
     * existence), so the security invariant holds at two layers: the
     * 404 here for secret, and the visibility INNER JOIN downstream for
     * the rest.
     *
     * Same defense-in-depth model as `getGroup()` but returns a typed
     * gate decision rather than a view-model, so the endpoint can
     * separately set 404 vs 403 status codes per the contract.
     *
     * @return array{kind: 'not_found'}|array{kind: 'allowed', group_id: int, public_only: bool}
     */
    public function gateGroupFeed(int $viewerId, int $groupId): array
    {
        $access = $this->resolveGroupAccess($viewerId, $groupId);
        if ($access === null) {
            // Covers: missing group AND secret + non-member (never leaked).
            return ['kind' => 'not_found'];
        }

        $isMember = $access['isMember'];

        if ($isMember) {
            // Members read the full feed, including members_only posts.
            return ['kind' => 'allowed', 'group_id' => $groupId, 'public_only' => false];
        }

        // Non-member of a surviving (non-secret) group — nft / closed /
        // open. They get the PUBLIC-only teaser; the downstream INNER JOIN
        // enforces that members_only / absent-meta posts are excluded.
        return ['kind' => 'allowed', 'group_id' => $groupId, 'public_only' => true];
    }

    /**
     * Read what {@see gateGroupFeed()} asks about these groups, for all of
     * them at once. It decides nothing: each later call finds its group and
     * the viewer's membership already read.
     *
     * A membership read that did not run counts as "not a member" for every
     * group, as {@see PeepSoGroupRepository::getMembershipStatus()} answers
     * for one.
     *
     * @param list<int> $groupIds at most 200, the bound of the membership read; the rest are asked one by one
     */
    public function primeGroupGates(int $viewerId, array $groupIds): void
    {
        $groupIds = array_slice(
            array_values(array_unique(array_filter($groupIds, static fn (int $id): bool => $id > 0))),
            0,
            200
        );
        $this->groupContextResolver->forManyGroups($groupIds);

        $ask = array_values(array_filter(
            $groupIds,
            fn (int $id): bool => !array_key_exists($viewerId . ':' . $id, $this->membershipStatusCache)
        ));
        if ($viewerId <= 0 || $ask === []) {
            return;
        }
        $statuses = PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $ask);
        foreach ($ask as $id) {
            $this->membershipStatusCache[$viewerId . ':' . $id] = $statuses[$id] ?? null;
        }
    }

    /**
     * Resolve the (group context, viewer membership) pair both gate
     * paths need: detail-page read AND members/feed sub-routes. Returns
     * `null` for "missing group OR secret + non-member" — callers map
     * to 404 without needing to peek inside the value object.
     *
     * Extracted from `gateGroupFeed()` so the §4.7.7 members endpoint
     * can apply a different post-resolution policy (closed-non-member
     * → 403 even though feed-non-member of an open group → allowed).
     * Both routes agree on existence (404 logic) and viewer-active-
     * membership; only the post-resolution decision differs.
     *
     * @return array{ctx: GroupContext, isMember: bool}|null
     */
    public function resolveGroupAccess(int $viewerId, int $groupId): ?array
    {
        if ($groupId <= 0) {
            return null;
        }

        $ctx = $this->groupContextResolver->forGroup($groupId);
        if ($ctx === null) {
            return null;
        }

        $isMember = $this->viewerIsActiveMember($viewerId, $groupId);

        // Defense-in-depth: secret + non-member never leaks existence.
        if ($ctx->privacy === PeepSoPrivacy::Secret && !$isMember) {
            return null;
        }

        return ['ctx' => $ctx, 'isMember' => $isMember];
    }

    /**
     * Request-memoized {@see PeepSoGroupRepository::getMembershipStatus}.
     *
     * @return string|null the raw PeepSo status, or null if no membership row.
     */
    private function membershipStatus(int $viewerId, int $groupId): ?string
    {
        if ($viewerId <= 0 || $groupId <= 0) {
            return null;
        }
        $key = $viewerId . ':' . $groupId;
        if (!array_key_exists($key, $this->membershipStatusCache)) {
            $this->membershipStatusCache[$key] = PeepSoGroupRepository::getMembershipStatus($viewerId, $groupId);
        }
        return $this->membershipStatusCache[$key];
    }

    /**
     * May this viewer AUTHOR a post in the group (any visibility)?
     *
     * Active membership (the READ set) admits `member_readonly`, but PeepSo's
     * read-only role is "read but not contribute" — a muted member may see the
     * group feed yet must not post. Authoring is therefore gated on the
     * posting-capable set (owner/manager/moderator/member; readonly excluded) —
     * the same set {@see PublicAllPolicy} uses for its `public_all` sub-gate.
     */
    public function viewerCanAuthorInGroup(int $viewerId, int $groupId): bool
    {
        $status = $this->membershipStatus($viewerId, $groupId);
        return $status !== null
            && in_array($status, PublicAllPolicy::POSTING_CAPABLE_STATUSES, true);
    }

    /**
     * Has the viewer an active membership row in the group? Wraps
     * PeepSoGroupRepository::getMembershipStatus + the canonical
     * READ_ALLOWED_STATUSES set so the gate matches the comment-count
     * gate {@see FeedRankingService::hydrateCommentCounts} byte-for-byte.
     */
    private function viewerIsActiveMember(int $viewerId, int $groupId): bool
    {
        if ($viewerId <= 0 || $groupId <= 0) {
            return false;
        }

        $status = $this->membershipStatus($viewerId, $groupId);
        if ($status === null) {
            return false;
        }
        return in_array($status, CommentService::READ_ALLOWED_STATUSES, true);
    }

    /**
     * Is the viewer the group's owner? `member_owner` is PeepSo's
     * canonical role enum value (one per group). Used to gate
     * `permissions.can_leave` on the detail-page response so the FE
     * renders the button server-disabled instead of a live action
     * that always 403s via PeepSoGroupWriter::leave's owner guard.
     *
     * Cheap: one indexed lookup against peepso_group_members. Same
     * source of truth PeepSoGroupWriter::leave uses for its own guard,
     * so the gate UI + write reject can never drift.
     */
    private function viewerIsGroupOwner(int $viewerId, int $groupId): bool
    {
        if ($viewerId <= 0 || $groupId <= 0) {
            return false;
        }
        $status = $this->membershipStatus($viewerId, $groupId);
        return $status === 'member_owner';
    }

    /**
     * May this author set `visibility='public_all'` on a post in this
     * group — i.e. syndicate it to the global / anonymous feed?
     *
     * Resolves the group privacy, the author's PeepSo role, and the
     * group's ordinary-member opt-in, then delegates the decision to the
     * canonical {@see PublicAllPolicy::canSyndicate}. This is the
     * AUTHORITATIVE backend gate: PostsService::gateGroupPost calls it
     * before every status/photo/gif writer, so a direct REST call cannot
     * bypass it. It is also surfaced read-only on the group-detail
     * `can_use_public_all` flag so the composer can hide the option a
     * member isn't allowed to use.
     *
     * Cost: one indexed membership lookup + one cached post-meta read;
     * the GroupContext is request-memoized by GroupContextResolver.
     */
    public function canUsePublicAll(int $authorId, int $groupId): bool
    {
        if ($authorId <= 0 || $groupId <= 0) {
            return false;
        }

        $ctx = $this->groupContextResolver->forGroup($groupId);
        if ($ctx === null) {
            return false;
        }

        $status = $this->membershipStatus($authorId, $groupId);

        return PublicAllPolicy::canSyndicate(
            $ctx->privacy,
            $status,
            GroupPostPolicyRepository::publicAllMembersEnabled($groupId)
        );
    }

    /**
     * Canonical authorization: may this actor CHANGE the group-wide
     * `_bcc_group_public_all_members` opt-in?
     *
     * Distinct from {@see canUsePublicAll} (may I set `public_all` on MY
     * OWN post): a `member_moderator` may *use* `public_all` on their own
     * post but may **not** flip the group-wide policy. The management set
     * is therefore narrower than the use set:
     *
     *   MAY manage: `member_owner`, `member_manager`, site admin (`manage_options`).
     *   MAY NOT:    `member_moderator`, ordinary member, readonly/pending/
     *               banned, non-member, anonymous.
     *
     * This is the single source of truth for the write route AND the
     * group-detail `can_manage_public_all_policy` flag — the response shaper
     * must not re-derive the role logic. Existence / secret-visibility is
     * the caller's gate ({@see setPublicAllMembersPolicy} via
     * `resolveGroupAccess`; {@see getGroup} via its §S secret-gate), so this
     * method never leaks existence on its own.
     */
    public function canManagePublicAllPolicy(int $actorId, int $groupId): bool
    {
        if ($actorId <= 0 || $groupId <= 0) {
            return false;
        }

        // Site admins manage any group they can resolve (caller-gated).
        if (user_can($actorId, 'manage_options')) {
            return true;
        }

        $status = $this->membershipStatus($actorId, $groupId);
        return $status === 'member_owner' || $status === 'member_manager';
    }

    /**
     * Owner/manager/admin control: enable or disable ordinary-member
     * `public_all` syndication for a closed/secret group (the
     * {@see PublicAllPolicy} opt-in). No-op on open groups where members
     * may already syndicate, but the flag is still stored so the setting
     * round-trips.
     *
     * Authorization is the canonical {@see canManagePublicAllPolicy}
     * (owner / manager / site admin — moderator excluded). Existence uses
     * {@see resolveGroupAccess} so a secret group never leaks to a
     * non-member (404, indistinguishable from missing). Returns the new
     * state on success; an error envelope otherwise (same shape the post
     * gates return, so the endpoint can `return $result`).
     *
     * @return array{ok: true, public_all_members_enabled: bool}|array{error: string, message: string}
     */
    public function setPublicAllMembersPolicy(int $actorId, int $groupId, bool $enabled): array
    {
        if ($actorId <= 0 || $groupId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'A valid group is required.'];
        }

        // Existence + secret-gate: null = missing OR secret-and-not-a-member.
        // Same 404 both ways — never leaks a secret group's existence.
        if ($this->resolveGroupAccess($actorId, $groupId) === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Group not found.'];
        }

        if (!$this->canManagePublicAllPolicy($actorId, $groupId)) {
            return [
                'error'   => 'bcc_permission_denied',
                'message' => 'Only the group owner or a manager can change this setting.',
            ];
        }

        GroupPostPolicyRepository::setPublicAllMembers($groupId, $enabled);

        return ['ok' => true, 'public_all_members_enabled' => $enabled];
    }

    /**
     * Three states per the contract §4.7 viewer_membership block (cross-
     * kind shape — no `is_primary` because that's Hall-only):
     *   - viewer anon                       → null
     *   - viewer authed, not active member  → {is_member: false, joined_at: null}
     *   - viewer authed, active member      → {is_member: true, joined_at: <iso>}
     *
     * @return array{is_member: bool, joined_at: string|null, status: string}|null
     */
    private function renderViewerMembership(int $viewerId, int $groupId): ?array
    {
        if ($viewerId <= 0) {
            return null;
        }

        $rows = PeepSoGroupRepository::findUserMemberships($viewerId, [$groupId]);
        $row  = $rows[$groupId] ?? null;
        if ($row === null) {
            // F-272: requested (pending_admin) / invited (pending_user) /
            // none. A banned row reads as "none" — no disclosure here.
            $raw = $this->membershipStatus($viewerId, $groupId);
            return [
                'is_member' => false,
                'joined_at' => null,
                'status'    => match ($raw) {
                    PeepSoGroupRepository::PENDING_REQUEST => 'requested',
                    PeepSoGroupRepository::PENDING_INVITE  => 'invited',
                    default                                => 'none',
                },
            ];
        }

        return [
            'is_member' => true,
            'joined_at' => self::joinedAtIso($row),
            'status'    => 'member',
        ];
    }

    /**
     * Resolve image_url + collection_stats + holder-eligibility for
     * NFT-type groups.
     *
     * Reuses the discovery endpoint's enrichment shape (§4.7.4) so the
     * detail page renders with the same field set as the discovery card
     * — frontend can keep one renderer for `collection_stats` across
     * both surfaces.
     *
     * `is_nft_holder` is NULL — "not checked on this render" — so the
     * page answers `verify_on_join` like every list surface (F-359): the
     * holder join door (/me/holder-groups) does the live wallet check. It
     * is FALSE only when the group has no gate config, i.e. nothing a
     * holder could satisfy. Anonymous viewers and members are answered
     * upstream of it (auth_required / already_member).
     *
     * @return array{0: string|null, 1: array<string, mixed>|null, 2: bool|null}
     *         [image_url, collection_stats, is_nft_holder]
     */
    private function resolveNftEnrichment(GroupContext $ctx, int $viewerId, bool $isMember): array
    {
        $configs = GatedGroupRepository::findManyByGroupIds([$ctx->groupId]);
        $config  = $configs[$ctx->groupId] ?? null;
        if ($config === null) {
            return [null, null, false];
        }

        $collectionId = $config->collectionId;
        if ($collectionId === null || $collectionId <= 0) {
            // NFT-kind group with no resolved collection FK — surface the
            // wire shape with empty enrichment rather than 500'ing.
            return [null, null, false];
        }

        $collections = CollectionRepository::findManyByIds([$collectionId]);
        $row         = $collections[$collectionId] ?? null;
        if ($row === null) {
            return [null, null, false];
        }

        $imageUrl = ($row->image_url !== null && $row->image_url !== '')
            ? (string) $row->image_url
            : null;

        $totalSupply       = $row->total_supply !== null ? (int) $row->total_supply : null;
        $uniqueHolders     = $row->unique_holders !== null ? (int) $row->unique_holders : null;
        $floorPrice        = $row->floor_price !== null ? (string) $row->floor_price : null;
        $floorCurrency     = $row->floor_currency !== null ? (string) $row->floor_currency : null;
        $totalVolume       = $row->total_volume !== null ? (string) $row->total_volume : null;
        $listedPct         = $row->listed_percentage !== null ? (float) $row->listed_percentage : null;
        $royaltyPct        = $row->royalty_percentage !== null ? (float) $row->royalty_percentage : null;
        $distributionPct   = self::distributionPct($uniqueHolders, $totalSupply);
        $minBalance        = $config->minBalance;

        $stats = [
            'token_standard'      => $row->token_standard !== null ? (string) $row->token_standard : null,
            'total_supply'        => $totalSupply,
            'unique_holders'      => $uniqueHolders,
            'floor_price'         => $floorPrice,
            'floor_currency'      => $floorCurrency,
            'total_volume'        => $totalVolume,
            'listed_percentage'   => $listedPct,
            'royalty_percentage'  => $royaltyPct,
            'distribution_pct'    => $distributionPct,
            'min_balance'         => $minBalance,
            'floor_display'       => self::formatPriceDisplay($floorPrice, $floorCurrency),
            'volume_display'      => self::formatVolumeDisplay($totalVolume, $floorCurrency),
            'holders_display'     => self::formatHoldersDisplay($uniqueHolders, $distributionPct),
            'supply_display'      => self::formatIntegerDisplay($totalSupply),
            'listed_display'      => self::formatPercentDisplay($listedPct),
            'royalty_display'     => self::formatPercentDisplay($royaltyPct),
            'min_balance_display' => self::formatMinBalanceDisplay($minBalance),
            'marketplace'         => self::resolveMarketplaceLink(
                (string) $row->chain_slug,
                (string) $row->contract_address
            ),
        ];

        // Holder eligibility is NOT checked on this render (no fast holder
        // cache yet); the join door (/me/holder-groups) does the canonical
        // wallet round-trip. So the answer is "unknown" (null) and the page
        // offers Join with `verify_on_join`, the same verdict as the lists
        // (F-359). It used to be `false`, which told every eligible holder
        // they were not eligible. Members never reach eligibility.
        $isNftHolder = null;
        unset($viewerId, $isMember);

        return [$imageUrl, $stats, $isNftHolder];
    }

    /**
     * Resolve the `validator_stats` block for a delegator community.
     *
     * Composition is delegated to
     * {@see \BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint::composeValidatorStats}
     * — the SINGLE source for this wire shape — so the detail surface,
     * the discovery list, and the /me/validator-groups buckets can never
     * drift from each other.
     *
     * @return array<string, mixed>|null
     */
    private function resolveValidatorEnrichment(GroupContext $ctx): ?array
    {
        $configs = \BCC\Trust\Onchain\Repositories\ValidatorGroupRepository::findManyByGroupIds([$ctx->groupId]);
        $config  = $configs[$ctx->groupId] ?? null;
        if ($config === null) {
            return null;
        }

        $rows = \BCC\Trust\Onchain\Repositories\ValidatorRepository::findCommunityStatsByIds([$config->validatorId]);
        $row  = $rows[$config->validatorId] ?? null;

        return \BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint::composeValidatorStats($row, $config->minStake);
    }

    /**
     * F-272 (b): may the viewer run this group's membership panels
     * (pending requests, invitations)? True only for an owner, manager or
     * site admin ({@see GroupJoinRequestService::isGroupAdmin}) of a
     * closed or SECRET plain group — a secret group's only way in is an
     * invitation, so its admins need the invite panel as much as a closed
     * group's need the request queue. Holder, Hall and delegator groups
     * have their own on-chain doors and no membership panel.
     */
    private static function canManageMembership(GroupContext $ctx, int $viewerId, int $groupId): bool
    {
        if ($ctx->type === GroupType::Nft || $ctx->type === GroupType::Hall || $ctx->type === GroupType::Validator) {
            return false;
        }
        if ($ctx->privacy !== PeepSoPrivacy::Closed && $ctx->privacy !== PeepSoPrivacy::Secret) {
            return false;
        }
        return GroupJoinRequestService::isGroupAdmin($viewerId, $groupId);
    }

    /**
     * Build the {can_join, can_leave, can_read_feed} block.
     *
     * Mirrors `UserGroupsEndpoint::canJoin` for the join branch (single
     * source of truth for the per-kind copy) and adds the read-feed
     * branch the detail page needs (Halls discovery doesn't carry one).
     *
     * @param int|null $trustGateMin 0 = no minimum; null = it could not be read (F-477)
     * @return array{
     *   can_join: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *   can_leave: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *   can_read_feed: array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     * }
     */
    private function buildPermissions(
        GroupContext $ctx,
        int $viewerId,
        bool $isMember,
        ?bool $isNftHolder,
        bool $isOwner = false,
        ?int $trustGateMin = 0,
        ?string $validatorMinStakeDisplay = null,
        bool $isBanned = false
    ): array {
        $canJoin     = $this->resolveCanJoin($ctx, $viewerId, $isMember, $isNftHolder, $trustGateMin, $validatorMinStakeDisplay, $isBanned);
        $canLeave    = $this->resolveCanLeave($viewerId, $isMember, $isOwner);
        $canReadFeed = $this->resolveCanReadFeed($ctx, $viewerId, $isMember);

        return [
            'can_join'      => $canJoin,
            'can_leave'     => $canLeave,
            'can_read_feed' => $canReadFeed,
        ];
    }

    /**
     * @param int|null $trustGateMin 0 = no minimum; null = it could not be read (F-477)
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private function resolveCanJoin(
        GroupContext $ctx,
        int $viewerId,
        bool $isMember,
        ?bool $isNftHolder,
        ?int $trustGateMin = 0,
        ?string $validatorMinStakeDisplay = null,
        bool $isBanned = false
    ): array {
        if ($viewerId <= 0) {
            return [
                'allowed'     => false,
                'unlock_hint' => 'Sign in to join.',
                'reason_code' => 'auth_required',
            ];
        }

        if ($isMember) {
            return [
                'allowed'     => false,
                'unlock_hint' => null,
                'reason_code' => 'already_member',
            ];
        }

        // F-271: a PeepSo ban (a moderator removal). Every join door refuses
        // it, so the button must not be offered. Above every type branch:
        // holding the NFT or the delegation does not lift a ban.
        if ($isBanned) {
            return [
                'allowed'     => false,
                'unlock_hint' => 'A moderator removed you from this community.',
                'reason_code' => 'removed',
            ];
        }

        // Every join door refuses a suspended account (HallsEndpoint::join,
        // MyGroupsEndpoint), so the button must not be offered. The doors'
        // own setting: no admin bypass. An UNKNOWN suspension state is
        // `unavailable`, never a guessed Join and never a false "suspended".
        $suspended = \BCC\Core\Permissions\Permissions::suspensionState($viewerId, false);
        if ($suspended !== false) {
            return [
                'allowed'     => false,
                'unlock_hint' => $suspended === true ? 'Your account is suspended.' : null,
                'reason_code' => $suspended === true ? 'suspended' : 'unavailable',
            ];
        }

        if ($ctx->type === GroupType::Nft) {
            // F-244: list surfaces don't run the live wallet check (too
            // costly per item). The join itself verifies ownership, so the
            // button is offered and says so.
            if ($isNftHolder === null) {
                return [
                    'allowed'     => true,
                    'unlock_hint' => null,
                    'reason_code' => 'verify_on_join',
                ];
            }
            if ($isNftHolder) {
                return [
                    'allowed'     => true,
                    'unlock_hint' => null,
                    'reason_code' => null,
                ];
            }
            return [
                'allowed'     => false,
                'unlock_hint' => self::nftUnlockHint(),
                'reason_code' => 'not_eligible',
            ];
        }

        // Delegator communities are stored `closed`, so without this
        // branch they'd surface the "request to join" copy — wrong: there
        // is no approval queue, the gate is on-chain delegation. Live
        // delegation is not computed here (an LCD call per render), so —
        // exactly like a holder group — Join is offered and the join door
        // (/me/validator-groups) verifies it (F-359). It used to answer
        // `not_eligible` to everyone, delegators included. The hint still
        // states the requirement the join will check.
        if ($ctx->type === GroupType::Validator) {
            return [
                'allowed'     => true,
                'unlock_hint' => $validatorMinStakeDisplay !== null
                    ? sprintf('Delegate at least %s to this validator to join its community.', $validatorMinStakeDisplay)
                    : 'Delegate to this validator to join its community.',
                'reason_code' => 'verify_on_join',
            ];
        }

        // BCC trust gate — ranked above the PeepSo privacy checks
        // because trust-gated groups use PeepSo's `open` privacy at
        // the storage layer (the gate is purely a BCC-layer concept).
        // Same threshold semantics as MyGroupsEndpoint::postJoin so
        // the FE hint and the server reject can't drift.
        //
        // F-477: a minimum that could not be read (TrustGateMinRepository)
        // is `unavailable`, the reason code a failed membership or score
        // read already answers, never a guessed "no minimum" Join.
        if ($trustGateMin === null) {
            return ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unavailable'];
        }
        if ($trustGateMin > 0) {
            // Memoized per request: a list of trust-gated groups reads the
            // viewer's score once, not once per item.
            //
            // F-469: a score that could not be read is not memoised, and the
            // verdict is `unavailable` (the reason code a failed membership
            // read already answers), never the neutral 50.
            if (!isset($this->viewerScoreMemo[$viewerId])) {
                $score = $this->reputationRepo->getScoreOrUnknown($viewerId);
                if ($score === null) {
                    return ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unavailable'];
                }
                $this->viewerScoreMemo[$viewerId] = (int) round($score);
            }
            $viewerScore = $this->viewerScoreMemo[$viewerId];
            if ($viewerScore < $trustGateMin) {
                return [
                    'allowed'     => false,
                    'unlock_hint' => sprintf(
                        'Earn a reputation score of %d to join. You\'re at %d.',
                        $trustGateMin,
                        $viewerScore
                    ),
                    'reason_code' => 'trust_threshold',
                ];
            }
            // Score passes — fall through to the open-privacy allow path
            // below. PeepSo privacy for trust groups is `open` per the
            // create-flow mapping, so the Secret/Closed checks here are
            // no-ops for the trust path.
        }

        if ($ctx->privacy === PeepSoPrivacy::Secret) {
            // Secret-non-member never reaches this branch (gated to 404
            // upstream). Belt-and-braces in case the call shape changes.
            return [
                'allowed'     => false,
                'unlock_hint' => null,
                'reason_code' => 'invite_only',
            ];
        }

        if ($ctx->privacy === PeepSoPrivacy::Closed) {
            return [
                'allowed'     => false,
                'unlock_hint' => 'Visit the group page to request to join.',
                'reason_code' => 'requires_approval',
            ];
        }

        return [
            'allowed'     => true,
            'unlock_hint' => null,
            'reason_code' => null,
        ];
    }

    /**
     * F-244 — the join verdict for LIST surfaces (community cards, the
     * profile Groups tab), from the same logic the group page uses, so a
     * card can never offer what the page refuses.
     *
     * $rawStatus is the viewer's gm_user_status in the group from
     * PeepSoGroupRepository::findUserMembershipStatuses() (null = no row,
     * FALSE = the batched read failed). A failed read answers `unavailable`
     * rather than guessing a Join. Holder groups are not wallet-checked
     * here unless the caller already knows ($nftHolder; null →
     * `verify_on_join`), and delegator groups are always `verify_on_join`;
     * the group page answers the same, and only the join door does the
     * live check (F-359).
     *
     * @param int|null $trustGateMin 0 = no minimum; null = it could not be read, `unavailable` (F-477)
     * @return array{
     *   can_join: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *   can_request_join: array{allowed: bool, unlock_hint: string|null, reason_code: string|null},
     *   viewer_membership_status: 'none'|'requested'|'invited'|'member'|null
     * }
     */
    public function listJoinFields(
        GroupContext $ctx,
        int $viewerId,
        string|null|false $rawStatus,
        ?int $trustGateMin = 0,
        ?string $validatorMinStakeDisplay = null,
        ?bool $nftHolder = null
    ): array {
        if ($viewerId > 0 && $rawStatus === false) {
            $unavailable = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'unavailable'];
            return ['can_join' => $unavailable, 'can_request_join' => $unavailable, 'viewer_membership_status' => null];
        }
        $status   = is_string($rawStatus) ? $rawStatus : null;
        $isMember = $status !== null && in_array($status, CommentService::READ_ALLOWED_STATUSES, true);

        return [
            'can_join'         => $this->resolveCanJoin(
                $ctx,
                $viewerId,
                $isMember,
                $nftHolder,
                $trustGateMin,
                $validatorMinStakeDisplay,
                $status === 'banned'
            ),
            'can_request_join' => $this->resolveCanRequestJoin($ctx, $viewerId, $isMember, $status, $ctx->groupId),
            'viewer_membership_status' => $viewerId > 0 ? self::membershipStatusLabel($isMember, $status) : null,
        ];
    }

    /**
     * F-244 — the leave verdict from a raw status (the profile Groups tab).
     *
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    public function leavePermission(int $viewerId, ?string $rawStatus): array
    {
        $isMember = $rawStatus !== null && in_array($rawStatus, CommentService::READ_ALLOWED_STATUSES, true);
        return $this->resolveCanLeave($viewerId, $isMember, $rawStatus === 'member_owner');
    }

    /** @return 'none'|'requested'|'invited'|'member' */
    private static function membershipStatusLabel(bool $isMember, ?string $status): string
    {
        if ($isMember) {
            return 'member';
        }
        return match ($status) {
            PeepSoGroupRepository::PENDING_REQUEST => 'requested',
            PeepSoGroupRepository::PENDING_INVITE  => 'invited',
            default                                => 'none', // a banned row reads as none
        };
    }

    /**
     * F-272 — may this viewer ask to join (closed plain groups only)?
     * Mirrors GroupJoinRequestService::requestJoin's gates so the button and
     * the server reject cannot drift.
     *
     * reason_code ∈ auth_required | already_member | not_applicable |
     * already_requested | invited | not_eligible | cooldown
     *
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private function resolveCanRequestJoin(GroupContext $ctx, int $viewerId, bool $isMember, ?string $rawStatus, int $groupId): array
    {
        $deny = static fn (string $code, ?string $hint = null): array =>
            ['allowed' => false, 'unlock_hint' => $hint, 'reason_code' => $code];

        if ($viewerId <= 0) {
            return $deny('auth_required', 'Sign in to ask to join.');
        }
        if ($isMember) {
            return $deny('already_member');
        }
        if ($ctx->privacy !== PeepSoPrivacy::Closed
            || $ctx->type === GroupType::Nft || $ctx->type === GroupType::Hall || $ctx->type === GroupType::Validator) {
            return $deny('not_applicable');
        }
        if ($rawStatus === PeepSoGroupRepository::PENDING_REQUEST) {
            return $deny('already_requested', 'Your request is waiting on the owner or a manager.');
        }
        if ($rawStatus === PeepSoGroupRepository::PENDING_INVITE) {
            return $deny('invited', 'You have an invitation to this community.');
        }
        if ($rawStatus === 'banned' || !\BCC\Core\Permissions\Permissions::is_not_suspended($viewerId, false)) {
            return $deny('not_eligible');
        }
        if (Plugin::instance()->groupJoinRequestService()->inDenyCooldown($viewerId, $groupId)) {
            return $deny('cooldown', "You can't ask to join this community again yet.");
        }
        return ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];
    }

    /**
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private function resolveCanLeave(int $viewerId, bool $isMember, bool $isOwner = false): array
    {
        if ($viewerId <= 0) {
            return [
                'allowed'     => false,
                'unlock_hint' => null,
                'reason_code' => 'auth_required',
            ];
        }
        if (!$isMember) {
            return [
                'allowed'     => false,
                'unlock_hint' => null,
                'reason_code' => 'not_member',
            ];
        }
        // Owners cannot leave their own group via the regular path —
        // PeepSoGroupWriter::leave guards on member_owner status to
        // prevent orphaning. Mirror that guard at the permissions
        // boundary so the FE renders a disabled button + the same
        // copy MyGroupsEndpoint::postLeave returns on a server-rejected
        // POST. Single source of truth for the unlock_hint.
        if ($isOwner) {
            return [
                'allowed'     => false,
                'unlock_hint' => 'Owners cannot leave their own community. Hand off ownership or delete the group first.',
                'reason_code' => 'owner_cannot_leave',
            ];
        }
        return [
            'allowed'     => true,
            'unlock_hint' => null,
            'reason_code' => null,
        ];
    }

    /**
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
     */
    private function resolveCanReadFeed(GroupContext $ctx, int $viewerId, bool $isMember): array
    {
        // Phase 2 (per-post visibility teaser): the feed surface is now
        // readable by EVERYONE who reaches this method — members get the
        // full feed, non-members (and anonymous viewers) get a PUBLIC-only
        // teaser. `feed_visible` therefore mirrors the gate: it is true so
        // the FE renders the (filtered) feed instead of a locked notice.
        //
        // Secret groups never reach here — getGroup() short-circuits to a
        // 404 for secret + non-member upstream (defense-in-depth gate #1),
        // so the only groups whose view-model is built are non-secret
        // (open / closed / nft) plus any privacy for an active member.
        //
        // The members_only / absent-meta posts are never exposed to
        // non-members: the SQL INNER JOIN in
        // PeepSoActivityRepository::getActivities (driven by the gate's
        // `public_only` flag) enforces that, NOT this advisory flag.
        unset($ctx, $viewerId, $isMember);

        return [
            'allowed'     => true,
            'unlock_hint' => null,
            'reason_code' => null,
        ];
    }

    /**
     * May a viewer see this group's member roster? THE rule — the group
     * page's `members_visible` and the profile's role disclosure
     * (UserViewService) both call it, so the two cannot drift.
     */
    public static function resolveMembersVisible(GroupContext $ctx, bool $isMember): bool
    {
        if ($ctx->privacy === PeepSoPrivacy::Open) {
            return true;
        }
        // closed / secret: members list is private to active members.
        return $isMember;
    }

    private static function nftUnlockHint(): string
    {
        /** @var string $copy */
        $copy = apply_filters('bcc_group_nft_unlock_hint', self::NFT_UNLOCK_HINT_DEFAULT);
        return $copy === '' ? self::NFT_UNLOCK_HINT_DEFAULT : $copy;
    }

    /**
     * A group's `post_content` as a community card's description: tags
     * stripped, whitespace collapsed, at most DESCRIPTION_LIMIT characters
     * (then "…"), and null when nothing is left. Public so every community
     * card producer (this detail read, GET /halls' cards) shows the same
     * snippet.
     */
    public static function truncateDescription(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }
        $stripped = trim((string) wp_strip_all_tags($raw, true));
        $stripped = (string) preg_replace('/\s+/u', ' ', $stripped);
        if ($stripped === '') {
            return null;
        }
        if (function_exists('mb_strlen') && mb_strlen($stripped) > self::DESCRIPTION_LIMIT) {
            return rtrim(mb_substr($stripped, 0, self::DESCRIPTION_LIMIT)) . '…';
        }
        if (strlen($stripped) > self::DESCRIPTION_LIMIT) {
            return rtrim(substr($stripped, 0, self::DESCRIPTION_LIMIT)) . '…';
        }
        return $stripped;
    }

    /**
     * Clock-split fix: prefer the DB-computed epoch projection
     * (`UNIX_TIMESTAMP(gm_joined) AS gm_joined_utc` — bcc-core ships
     * it; deploy core FIRST) over PHP-side strtotime of the naive
     * datetime, which skews when MySQL's session time_zone (SYSTEM,
     * UTC−5 locally) disagrees with the BCC norm of UTC. The fallback
     * keeps an old bcc-core (no gm_joined_utc alias) rendering
     * exactly as before.
     */
    private static function joinedAtIso(object $row): ?string
    {
        if (isset($row->gm_joined_utc) && is_numeric($row->gm_joined_utc)) {
            $ts = (int) $row->gm_joined_utc;
            return $ts > 0 ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
        }
        return self::toIso8601((string) ($row->joined_at ?? ''));
    }

    private static function toIso8601(string $mysqlDatetime): ?string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return null;
        }
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    // ── Formatting helpers (mirror GroupsDiscoveryEndpoint exactly) ───
    // Single source of truth for the *_display strings. If a divergence
    // appears the discovery endpoint is canonical — pull a shared helper
    // out then.

    private static function distributionPct(?int $holders, ?int $supply): ?int
    {
        if ($holders === null || $supply === null || $supply <= 0) {
            return null;
        }
        return (int) round(($holders / $supply) * 100);
    }

    private static function formatPriceDisplay(?string $rawPrice, ?string $currency): ?string
    {
        if ($rawPrice === null || $currency === null) {
            return null;
        }
        $n = (float) $rawPrice;
        if (!is_finite($n) || $n <= 0.0) {
            return '—';
        }
        return number_format($n, 2) . ' ' . $currency;
    }

    private static function formatVolumeDisplay(?string $rawVolume, ?string $currency): ?string
    {
        if ($rawVolume === null || $currency === null) {
            return null;
        }
        $n = (float) $rawVolume;
        if (!is_finite($n) || $n <= 0.0) {
            return '—';
        }
        return self::compactNumber($n) . ' ' . $currency;
    }

    private static function formatHoldersDisplay(?int $holders, ?int $distributionPct): ?string
    {
        if ($holders === null) {
            return null;
        }
        $base = number_format($holders);
        if ($distributionPct === null) {
            return $base;
        }
        return $base . ' (' . $distributionPct . '% dist.)';
    }

    private static function formatIntegerDisplay(?int $n): ?string
    {
        if ($n === null) {
            return null;
        }
        if ($n <= 0) {
            return '—';
        }
        return number_format($n);
    }

    private static function formatPercentDisplay(?float $n): ?string
    {
        if ($n === null) {
            return null;
        }
        return number_format($n, 2) . '%';
    }

    private static function compactNumber(float $n): string
    {
        $abs = abs($n);
        if ($abs >= 1.0e9) {
            return number_format($n / 1.0e9, 1) . 'B';
        }
        if ($abs >= 1.0e6) {
            return number_format($n / 1.0e6, 1) . 'M';
        }
        if ($abs >= 1.0e3) {
            return number_format($n / 1.0e3, 1) . 'K';
        }
        return number_format($n);
    }

    private static function formatMinBalanceDisplay(?int $minBalance): ?string
    {
        if ($minBalance === null || $minBalance < 1) {
            return null;
        }
        if ($minBalance === 1) {
            return '1 NFT';
        }
        return number_format($minBalance) . ' NFTs';
    }

    /**
     * @return array{url: string, label: string}|null
     */
    private static function resolveMarketplaceLink(string $chainSlug, string $contractAddress): ?array
    {
        if ($contractAddress === '' || $chainSlug === '') {
            return null;
        }

        $defaults = [
            // Bare /m/{contract} — the post-Hub-migration app parses a
            // trailing /tokens segment as token_id "tokens" (verified
            // 2026-07-02).
            'cosmos'    => ['template' => 'https://www.stargaze.zone/m/%s',             'label' => 'Stargaze'],
            'ethereum'  => ['template' => 'https://opensea.io/assets/ethereum/%s',     'label' => 'OpenSea'],
            'polygon'   => ['template' => 'https://opensea.io/assets/matic/%s',        'label' => 'OpenSea'],
            'arbitrum'  => ['template' => 'https://opensea.io/assets/arbitrum/%s',     'label' => 'OpenSea'],
            'optimism'  => ['template' => 'https://opensea.io/assets/optimism/%s',     'label' => 'OpenSea'],
            'base'      => ['template' => 'https://opensea.io/assets/base/%s',         'label' => 'OpenSea'],
            'avalanche' => ['template' => 'https://opensea.io/assets/avalanche/%s',    'label' => 'OpenSea'],
            'bsc'       => ['template' => 'https://opensea.io/assets/bsc/%s',          'label' => 'OpenSea'],
        ];

        /** @var array<string, array{template: string, label: string}> $map */
        $map = apply_filters('bcc_marketplace_link_map', $defaults);

        $entry = $map[$chainSlug] ?? null;
        if ($entry === null) {
            return null;
        }

        return [
            'url'   => sprintf($entry['template'], $contractAddress),
            'label' => $entry['label'],
        ];
    }
}
