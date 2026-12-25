<?php
/**
 * User View Service — composes the GET /bcc/v1/users/:handle response
 * per contract §3.1 and §4.4.
 *
 * Two output variants:
 *   - is_self === true  → includes living, progression, capabilities,
 *     ux_helpers (the four own-only blocks)
 *   - is_self === false → omits the four own-only blocks entirely
 *
 * V1 wiring status (all real, no Phase-1 stubs remain):
 *   - flags                        → resolveFlags() composes the V1 slug
 *                                    list from Permissions ALONE. The only
 *                                    slug is `suspended` (F-582).
 *                                    ⚠ That is the UNGATED list. A payload
 *                                    carries flagsForViewer(), which decides
 *                                    whether this viewer may be told at all.
 *   - wallets                      → resolveWallets() reads WalletRepository::getForUser
 *   - living                       → delegated to LivingService::compose
 *   - counts.disputes_signed       → DisputeRepository::countByReporter
 *                                    (disputes FILED by the user; live bcc_disputes.reporter_id)
 *   - counts.solids_given/received → PeepSoReactionRepository::countGivenByUser /
 *                                    countReceivedByUser, gated on §D5 reaction-id
 *                                    presence (returns 0 pre-seeder)
 *   - member_state / rank / rank_label → RankStateService::memberState
 *                                    (Rank redesign Phase 5 — rank_state
 *                                    row or the explicit New Member state)
 *   - progression (own only)       → RankStateService::progressionFor (§2.5)
 *   - capabilities (own only)      → RankStateService::capabilitiesBlock
 *                                    (§2.6 — replaced feature_access at
 *                                    the Phase 5 atomic cutover)
 *
 * Intentional V1 design (NOT a stub):
 *   - counts.watching_size = followers_count proxy. §C2 single-graph rule:
 *     watchlist IS the follow set; page-resolution lights every follow as
 *     a renderable card, so a "filter to BCC kinds" would remove valid
 *     watch entries. Field stays equal to following count by design.
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Permissions\Permissions;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\PeepSoFollowerRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Repositories\PeepSoReactionRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserSyncRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\CountPrivacy;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileGroupVisibility;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\Support\ReactionTypeRegistry;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\WalletAddressValidator;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Rank\Services\RankStateService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type MemberSummary array{
 *   id: int,
 *   handle: string,
 *   display_name: string,
 *   avatar_url: string,
 *   cover_photo_url: string|null,
 *   joined_at: string,
 *   reputation_tier: string,
 *   reputation_tier_label: string,
 *   member_state: string,
 *   rank_label: string|null,
 *   current_rank_label: string|null,
 *   is_in_good_standing: bool,
 *   flags: list<string>,
 *   trust_score: int,
 *   followers_count: int,
 *   following_count: int,
 *   primary_hall: array{id: int, slug: string, name: string}|null,
 *   owned_pages_count: int,
 *   owned_pages_by_type: array{validator: int, project: int, nft: int, dao: int},
 *   verifications: array{
 *     x_verified: bool,
 *     x_username: string|null,
 *     github_verified: bool,
 *     github_username: string|null,
 *     wallets_verified: int
 *   },
 *   engagement: array{
 *     endorsements_received: int,
 *     solids_received: int,
 *     reviews_written: int,
 *     disputes_signed: int
 *   }
 * }
 */
final class UserViewService
{
    /**
     * The usermeta keys behind three of resolveFlags()' slugs. Public so
     * the public index (F-518, PublicProfileIndex) reads the very same keys:
     * a flagged member must be out of the sitemap AND noindex on the page.
     */

    private VoteRepository $voteRepo;
    private ReputationRepository $reputationRepo;
    private RankStateService $rankStateService;
    private LivingService $livingService;
    private PeepSoReactionRepository $reactionRepo;
    private AttestationService $attestationService;

    /**
     * Per-request memoization of resolveAugmentedTrustScore — UserViewService
     * is request-scoped, so this cache lives one HTTP request and dies. Same
     * user requested twice in one request (e.g. a profile view that also
     * mounts a card for the same user) reads the second from memory.
     *
     * @var array<int, int>
     */
    private array $trustScoreCache = [];

    public function __construct(
        VoteRepository $voteRepo,
        ReputationRepository $reputationRepo,
        RankStateService $rankStateService,
        LivingService $livingService,
        PeepSoReactionRepository $reactionRepo,
        AttestationService $attestationService
    ) {
        $this->voteRepo            = $voteRepo;
        $this->reputationRepo      = $reputationRepo;
        $this->rankStateService    = $rankStateService;
        $this->livingService       = $livingService;
        $this->reactionRepo        = $reactionRepo;
        $this->attestationService  = $attestationService;
    }

    /**
     * Build the User view-model. Returns null when the user_id doesn't
     * resolve to a real wp_user.
     *
     * `$prefetched` (optional) is the shared MemberSummaryPrefetcher /
     * MemberCardPrefetcher map — MemberProfileComposer primes it once for
     * the hero card and passes it here so the rank/counts resolutions
     * reuse the batch instead of re-running their single-user queries.
     * Same prefer-prefetched-else-fallback semantics as getSummary.
     *
     * @param array{
     *   member_states?: array<int, array{member_state: string, rank: string|null, rank_label: string|null}>,
     *   reviews_written_counts?: array<int, int>,
     *   disputes_signed_counts?: array<int, int>,
     *   solids_received_counts?: array<int, int>
     * }|null $prefetched
     * @return array<string, mixed>|null
     */
    public function getUser(int $userId, int $viewerId, ?array $prefetched = null): ?array
    {
        $user = get_userdata($userId);
        if ($user === false) {
            return null;
        }

        $isSelf = $userId > 0 && $userId === $viewerId;

        $tier         = $this->reputationRepo->getTier($userId);
        $handle       = self::resolveHandle($user);
        $followCounts = PeepSoFollowerRepository::getCounts($userId);
        $halls        = $this->resolveHalls($userId, $viewerId, true);
        $primaryHall  = $this->resolvePrimaryHall($userId, $halls);

        // Member state (Rank redesign Phase 5) — prefer the prefetched
        // batched member-state map (RankStateService::memberStatesFor via
        // MemberSummaryPrefetcher); fall back to the single-user read.
        // A missing rank_state row IS the New Member state — explicit,
        // never an error shape.
        $state = $prefetched['member_states'][$userId]
            ?? $this->rankStateService->memberState($userId);

        $privacy = self::resolvePrivacy($userId);

        // §K2: when the viewer isn't the owner, apply each toggle to the
        // outgoing fields. Owner always sees full data so the settings
        // surface can show "you've hidden X" without lying to itself.
        // "Hide my real name" (§K2): the shared rule, so the profile and
        // every other surface agree (F-28).
        $effectiveName = \BCC\Trust\Core\Support\PublicIdentity::visibleName($userId, $user->display_name, $user->user_login, $handle, $viewerId);

        $payload = [
            'id'                  => $userId,
            'handle'              => $handle,
            'display_name'        => $effectiveName,
            'avatar_url'             => self::resolveAvatar($userId),
            'cover_photo_url'        => self::resolveCoverPhotoUrl($userId),
            'cover_photo_position'   => self::resolveCoverPhotoPosition($userId),
            // Exact for the member, the month for everyone else (R12).
            'joined_at'              => \BCC\Trust\Core\Support\PublicIdentity::joinedAt(
                $userId,
                self::toIso8601((string) $user->user_registered),
                $viewerId
            ),
            'is_self'             => $isSelf,
            'trust_score'         => $this->resolveAugmentedTrustScore($userId),
            'reputation_tier'     => $tier,
            // The member trust chip (Risky…Elite), rendered verbatim per §A2.
            // Sole tier vocabulary since v1.57 — the retired rarity words had
            // no slot for `risky` at all, so the most safety-relevant state in
            // the system was invisible wherever they were used.
            'reputation_tier_label' => ReputationTierMap::toReputationTierLabel($tier),
            // Rank redesign Phase 5 — member_state distinguishes the New
            // Member account state (no rank_state row) from ranked
            // members (C8); rank / rank_label are nullable for new
            // members. current_rank_label mirrors rank_label.
            'member_state'        => $state['member_state'],
            'rank'                => $state['rank'],
            'rank_label'          => $state['rank_label'],
            'current_rank_label'  => $state['rank_label'],
            'is_in_good_standing' => self::isInGoodStanding($tier),
            'flags'               => self::flagsForViewer($userId, $viewerId),
            // F-341 — the ABOUT section. A documented EMPTY (null), never
            // an omitted key: a missing key breaks the client's shape, and
            // a refusal would disclose that something is being withheld.
            'bio'                 => ProfileSectionVisibility::hides(
                ProfileSectionVisibility::SECTION_ABOUT,
                $userId,
                $viewerId
            ) ? null : self::resolveBio($user),
            'primary_hall'        => $primaryHall,
            'halls'               => $halls,
            'wallets'             => self::resolveWallets($userId, $isSelf),
            'counts'              => $this->resolveCounts($userId, $followCounts, $isSelf, $privacy, $prefetched, $viewerId),
            'permissions'         => $this->resolvePermissions($userId, $viewerId, $isSelf),
            // §K1 Phase A — true when the viewer is currently blocking
            // this profile's owner. Drives the "Block"/"Unblock" copy
            // swap on the profile actions strip without a separate
            // /me/blocks fetch per profile render.
            'viewer_blocking'     => self::resolveViewerBlocking($userId, $viewerId, $isSelf),
            'links'               => self::buildLinks($handle),
        ];

        if ($isSelf) {
            // The member's own switches, for their own eyes. Everyone else
            // gets the RESULT of them (the fields above), never the settings.
            $payload['privacy']      = $privacy;
            // §O3 living header — composed by LivingService:
            //   - streak_days (peepso_activities walker)
            //   - today (reviews + disputes_signed; solids stub)
            //   - comparison (V1 stub; §O3.1 percentile aggregator deferred)
            $payload['living']       = $this->livingService->compose($userId);
            // §2.5 progression — the canonical backend-built block
            // (rank math for ranked members, §5.1 readiness for New
            // Members). Same source the removed GET /me/progression served.
            $payload['progression']  = $this->rankStateService->progressionFor($userId);
            // §2.6 capabilities — replaced the retired feature_access
            // block at the Phase 5 atomic cutover.
            $payload['capabilities'] = $this->rankStateService->capabilitiesBlock($userId);
            $payload['ux_helpers']   = self::resolveUxHelpers($userId);
        }

        return self::enforceWalletPrivacyAtEgress($payload, $isSelf);
    }

    /**
     * Fail-closed egress safety net for the §3.1 `wallets` block.
     *
     * ALLOWLIST, not denylist. The previous implementation stripped one
     * hard-coded key (`address`) and passed everything else through —
     * which is why `address_short` leaked to every non-self viewer for
     * the entire life of the endpoint without a single log line. A
     * denylist can only ever catch the leaks someone already thought of.
     *
     * The rule this enforces is absolute and needs no field vocabulary:
     * **for a non-self viewer the only legal value of `wallets` is `[]`.**
     * Any non-empty array at this point is a P0 privacy violation
     * regardless of which keys it carries, so a future field added
     * upstream is caught by default instead of shipping silently.
     *
     * The violation log deliberately records only the KEY NAMES and the
     * entry count — never a value. Logging the offending address (even
     * truncated) to report an address leak would be the same leak with
     * extra steps.
     *
     * See docs/wallet-privacy-policy.md.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function enforceWalletPrivacyAtEgress(array $payload, bool $isSelf): array
    {
        // Own account data — the owner is entitled to their own wallets.
        if ($isSelf) {
            return $payload;
        }
        if (!isset($payload['wallets']) || !is_array($payload['wallets'])) {
            return $payload;
        }
        if ($payload['wallets'] === []) {
            return $payload;
        }

        // Non-self viewer with a non-empty wallets block. Collect the key
        // names only, so the alert is actionable without being a leak.
        $offendingKeys = [];
        foreach ($payload['wallets'] as $wallet) {
            if (is_array($wallet)) {
                foreach (array_keys($wallet) as $key) {
                    $offendingKeys[(string) $key] = true;
                }
            }
        }

        \BCC\Core\Log\Logger::error(
            '[UserViewService] P0 PRIVACY VIOLATION: non-empty wallets block for non-self viewer; forced to [] at egress',
            [
                'profile_user_id' => isset($payload['id']) ? (int) $payload['id'] : 0,
                'entry_count'     => count($payload['wallets']),
                // Key names only. Never a value.
                'offending_keys'  => implode(',', array_keys($offendingKeys)),
            ]
        );

        $payload['wallets'] = [];
        return $payload;
    }

    /**
     * Slim view-model for the /members directory list. Drops the heavy
     * blocks `getUser` carries (counts, locals, wallets, permissions,
     * privacy, viewer_blocking, plus the self-only living/progression/
     * capabilities bundles) — those are profile-page concerns. List
     * surfaces want a card-sized read-only payload.
     *
     * Privacy: still honors `real_name_hidden` — if set and viewer
     * isn't self, returns `@handle` as display_name (same rule as
     * `getUser`). The directory shouldn't leak names the user opted
     * out of.
     *
     * Returns null when $userId doesn't resolve to a real wp_user.
     *
     * `reputation_tier` mirrors the slug already exposed by `getUser`
     * (full /users/:handle payload). Surfaced here so list-shaped UIs
     * (members directory rows, member cards in feeds) can encode the
     * tier as a color/border treatment rather than rendering the
     * label as a duplicate word next to the rank_label.
     *
     * `trust_score`, `followers_count`, `primary_hall`, and
     * `owned_pages_count` populate the directory card with social-proof
     * signals (the directory was previously sparse — handle + chips
     * only — and couldn't carry "is this a real operator" weight).
     * Where single-user resolvers exist (trust score is per-request
     * memoized; followers/primary_hall/owned_pages have single-user
     * fallbacks) `getSummary` will resolve these per-row when called
     * outside a list path.
     *
     * **List-shape callers should pass `$prefetched`** — that's the
     * batched-map path used by `UsersEndpoint::members`. Without it,
     * each row triggers up to four extra SQL queries (followers count,
     * primary-local lookup, page-owner count, plus the trust-score
     * row), N+1ing across the page. The prefetch path collapses those
     * to one batched SQL each (~4 queries total per page-load
     * regardless of `per_page`). Note: the field named `primary_hall`
     * still reads the (renamed) primary-Hall prefetch bucket.
     *
     * `owned_pages_by_type` carries a per-canonical-type breakdown of
     * the user's PeepSo page ownership (validator/project/nft/dao),
     * driven by the page-categories taxonomy. PeepSo pages are tags-not-
     * types — a single page can carry multiple categories — so the sum
     * across the four buckets may exceed `owned_pages_count` for a
     * multi-categorized portfolio. Pages with no recognized category
     * slug don't contribute to any bucket but still increment the
     * total `owned_pages_count`.
     *
     * `cover_photo_url`, `verifications`, and `engagement` populate the
     * back-of-card "trust dossier" on the directory's flippable cards.
     * All four `engagement` counts (endorsements_received, solids_received,
     * reviews_written, disputes_signed) come from established single-user
     * resolvers; the prefetch path collapses the per-row N+1 to one
     * batched SQL each. `verifications.x_*` and `verifications.github_*`
     * are connection presence + provider username for the X / GitHub
     * social-link panel; tokens are NEVER decrypted into this payload.
     *
     * @param array{
     *   follower_counts?: array<int, int>,
     *   following_counts?: array<int, int>,
     *   primary_halls?: array<int, object{id: numeric-string, post_name: string, post_title: string, post_content: string, member_count: numeric-string}>,
     *   owned_pages_counts?: array<int, int>,
     *   owned_pages_by_type?: array<int, array{validator: int, project: int, nft: int, dao: int}>,
     *   endorsements_received_counts?: array<int, int>,
     *   solids_received_counts?: array<int, int>,
     *   reviews_written_counts?: array<int, int>,
     *   disputes_signed_counts?: array<int, int>,
     *   wallets_verified_counts?: array<int, int>,
     *   x_connections?: array<int, array{provider_username: string|null, verified_at: string|null}>,
     *   github_connections?: array<int, array{provider_username: string|null, verified_at: string|null}>,
     *   member_states?: array<int, array{member_state: string, rank: string|null, rank_label: string|null}>,
     *   viewer_attestations?: array<int, array{vouch: object|null, stand_behind: object|null}>
     * }|null $prefetched
     *
     * @return MemberSummary|null
     */
    public function getSummary(int $userId, int $viewerId, ?array $prefetched = null): ?array
    {
        $user = get_userdata($userId);
        if ($user === false) {
            return null;
        }

        $isSelf  = $userId > 0 && $userId === $viewerId;
        $tier    = $this->reputationRepo->getTier($userId);
        $handle  = self::resolveHandle($user);
        $privacy = self::resolvePrivacy($userId);

        // Member state (Rank redesign Phase 5) — prefer the prefetched
        // batched member-state map (RankStateService::memberStatesFor via
        // MemberSummaryPrefetcher; one bounded query per page), fall back
        // to the single-user read for non-list callers.
        $state = $prefetched['member_states'][$userId]
            ?? $this->rankStateService->memberState($userId);

        // "Hide my real name" (§K2): the shared rule, so the profile and
        // every other surface agree (F-28).
        $effectiveName = \BCC\Trust\Core\Support\PublicIdentity::visibleName($userId, $user->display_name, $user->user_login, $handle, $viewerId);

        // Followers count — prefer prefetched batch, fall back to the
        // single-user repo call so non-list callers (admin tools,
        // tests) still work without a prefetch ceremony.
        // Both sides of the follow graph. getCounts() resolves BOTH in one
        // call, so the fallback is memoized rather than called twice —
        // otherwise adding the watching count would have doubled this
        // path from 2 COUNT queries to 4.
        $graphCounts = null;
        if ($prefetched !== null && isset($prefetched['follower_counts'])) {
            $followersCount = $prefetched['follower_counts'][$userId] ?? 0;
        } else {
            $graphCounts    = PeepSoFollowerRepository::getCounts($userId);
            $followersCount = $graphCounts['followers'];
        }
        if ($prefetched !== null && isset($prefetched['following_counts'])) {
            $followingCount = $prefetched['following_counts'][$userId] ?? 0;
        } else {
            if ($graphCounts === null) {
                $graphCounts = PeepSoFollowerRepository::getCounts($userId);
            }
            $followingCount = $graphCounts['following'];
        }

        // Primary Hall — same prefer-prefetched pattern. The prefetch
        // delivers the raw group post info; we build the same wire shape
        // in both paths so the format is identical.
        if ($prefetched !== null && array_key_exists('primary_halls', $prefetched)) {
            $primaryHallInfo = $prefetched['primary_halls'][$userId] ?? null;
            $primaryHall     = $primaryHallInfo === null
                ? null
                : [
                    'id'   => (int) $primaryHallInfo->id,
                    'slug' => $primaryHallInfo->post_name,
                    'name' => $primaryHallInfo->post_title,
                ];
        } else {
            $halls       = $this->resolveHalls($userId, $viewerId);
            $primaryHall = $this->resolvePrimaryHall($userId, $halls);
        }

        // F-401 — the home-Hall chip follows the per-Hall hide list.
        //
        // ⭐ Applied to the RESULT of the branch above, not inside the
        // prefetched arm. The two arms had already drifted: the fallback
        // inherits the drop from ProfileGroupVisibility::filter() through
        // resolveHalls(), while the prefetch reads the pointer straight
        // from the batch and published a chip the member had hidden. One
        // call here is idempotent on the fallback and cannot be reopened
        // by a refactor of either arm — two copies of one fact that later
        // disagreed is the shape of both F-283 and F-323.
        if ($primaryHall !== null && ProfileGroupVisibility::hidesPrimaryHall(
            $userId,
            $primaryHall['id'],
            $viewerId
        )) {
            // A documented NULL, never an omitted key — same rule as the
            // F-341 sections and as `primary_hall` already uses for a
            // member with no primary Hall, so no client learns that one
            // is being withheld.
            $primaryHall = null;
        }

        // Owned-pages count — published, non-secret `member_owner`
        // pages. Distinguishes "regular community member" from
        // "operator/builder" at a glance on the directory. The fallback
        // uses the SAME reader as the prefetch (not fetchCountsForUser(),
        // whose count feeds the internal user_info sync), so a profile and
        // its directory card always show the same number.
        if ($prefetched !== null && isset($prefetched['owned_pages_counts'])) {
            $ownedPagesCount = $prefetched['owned_pages_counts'][$userId] ?? 0;
        } else {
            $ownedPagesCount = UserSyncRepository::getOwnedPageCountsForUsers([$userId])[$userId] ?? 0;
        }

        // Owned-pages typed breakdown — joins page-categories to
        // canonical type slugs. Falls back to per-row resolution
        // (single-element batch) when `$prefetched` doesn't include
        // the map; non-list callers are rare enough that the extra
        // SQL is acceptable.
        if ($prefetched !== null && isset($prefetched['owned_pages_by_type'])) {
            $ownedPagesByType = $prefetched['owned_pages_by_type'][$userId]
                ?? ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0];
        } else {
            $batched = PeepSoPageRepository::getOwnedPageTypeCountsForUsers([$userId]);
            $ownedPagesByType = $batched[$userId]
                ?? ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0];
        }

        // Back-of-card engagement counts (endorsements_received,
        // solids_received, reviews_written, disputes_signed). Same
        // prefer-prefetched / fall-back-to-single-user pattern as the
        // other batched signals above.
        if ($prefetched !== null && isset($prefetched['endorsements_received_counts'])) {
            $endorsementsReceived = $prefetched['endorsements_received_counts'][$userId] ?? 0;
        } else {
            $endorsementsReceived = (new AttestationRepository())
                ->countActiveVouchesByTargets('user_profile', [$userId])[$userId] ?? 0;
        }

        // Solids: PeepSo reaction of kind=KIND_SOLID. ReactionTypeRegistry
        // returns null when the reaction set isn't seeded yet — surface 0
        // rather than crash; the back-of-card row is supplementary chrome.
        $solidId = ReactionTypeRegistry::solidId();
        if ($prefetched !== null && isset($prefetched['solids_received_counts'])) {
            $solidsReceived = $prefetched['solids_received_counts'][$userId] ?? 0;
        } else {
            $solidsReceived = $solidId === null
                ? 0
                : $this->reactionRepo->countReceivedByUser($userId, $solidId);
        }

        // F-571: the single-member counts leave out the SECRET pages this
        // viewer may not see, as the member's Reviews and Disputes lists do.
        if ($prefetched !== null && isset($prefetched['reviews_written_counts'])) {
            $reviewsWritten = $prefetched['reviews_written_counts'][$userId] ?? 0;
        } else {
            $hidden         = $this->secretPagesHiddenFrom($userId, $viewerId);
            $reviewsWritten = $hidden === null ? 0 : $this->voteRepo->countByVoter($userId, $hidden['votes']);
        }

        if ($prefetched !== null && isset($prefetched['disputes_signed_counts'])) {
            $disputesSigned = $prefetched['disputes_signed_counts'][$userId] ?? 0;
        } else {
            $hidden         = $this->secretPagesHiddenFrom($userId, $viewerId);
            $disputesSigned = $hidden === null ? 0 : DisputeRepository::countByReporter($userId, null, $hidden['disputes']);
        }

        // Verifications. X / GitHub are batched-prefetched maps of
        // {provider_username, verified_at}; presence in the map (with a
        // non-null verified_at) means active+verified. Wallet count is
        // verified-only by construction.
        if ($prefetched !== null && isset($prefetched['x_connections'])) {
            $xConnection = $prefetched['x_connections'][$userId] ?? null;
        } else {
            $xConnections = (new XRepository())->getConnectionsForUsers([$userId]);
            $xConnection  = $xConnections[$userId] ?? null;
        }
        if ($prefetched !== null && isset($prefetched['github_connections'])) {
            $githubConnection = $prefetched['github_connections'][$userId] ?? null;
        } else {
            $githubConnections = (new GitHubRepository())->getConnectionsForUsers([$userId]);
            $githubConnection  = $githubConnections[$userId] ?? null;
        }
        if ($prefetched !== null && isset($prefetched['wallets_verified_counts'])) {
            $walletsVerified = $prefetched['wallets_verified_counts'][$userId] ?? 0;
        } else {
            $walletsVerified = WalletRepository::getVerifiedCountsForUsers([$userId])[$userId] ?? 0;
        }

        // ── F-341 section privacy, applied to the INPUTS ───────────────
        //
        // ⚠ GATED HERE because this method feeds the member CARD (and its
        // `member_dossier`) as well as the profile. The same fact on two
        // surfaces has to be narrowed in one place, or it leaks on the one
        // that was forgotten — which is exactly what F-283 was.
        //
        // ⭐ The INPUTS are narrowed rather than the array literal below,
        // deliberately: nulling the connections makes the existing
        // expressions yield precisely the hidden values (claims false,
        // usernames null, count 0), so the emitted SHAPE is unchanged. A
        // ternary per field instead made PHPStan infer a union of two array
        // shapes and stop matching this method's declared return.
        if (ProfileSectionVisibility::hides(
            ProfileSectionVisibility::SECTION_OPERATOR,
            $userId,
            $viewerId
        )) {
            $ownedPagesCount  = 0;
            // ⚠ NOT `[]`. The declared shape is sealed —
            // array{validator: int, project: int, nft: int, dao: int} — so an
            // empty array neither type-checks nor serves the client, which
            // would have to special-case a different shape. Zeroes keep the
            // documented-empty promise AND the wire shape.
            $ownedPagesByType = ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0];
        }
        if (ProfileSectionVisibility::hides(
            ProfileSectionVisibility::SECTION_VERIFICATIONS,
            $userId,
            $viewerId
        )) {
            $xConnection      = null;
            $githubConnection = null;
            $walletsVerified  = 0;
        }

        return [
            'id'                  => $userId,
            'handle'              => $handle,
            'display_name'        => $effectiveName,
            'avatar_url'          => self::resolveAvatar($userId),
            'cover_photo_url'     => self::resolveCoverPhotoUrl($userId),
            // Exact for the member, the month for everyone else (R12).
            'joined_at'           => \BCC\Trust\Core\Support\PublicIdentity::joinedAt(
                $userId,
                self::toIso8601((string) $user->user_registered),
                $viewerId
            ),
            'reputation_tier'       => $tier,
            'reputation_tier_label' => ReputationTierMap::toReputationTierLabel($tier),
            // Rank redesign Phase 5 — nullable for New Members; the
            // explicit member_state field is the C8 disambiguator.
            'member_state'        => $state['member_state'],
            'rank_label'          => $state['rank_label'],
            'current_rank_label'  => $state['rank_label'],
            'is_in_good_standing' => self::isInGoodStanding($tier),
            'flags'               => self::flagsForViewer($userId, $viewerId),
            'trust_score'         => $this->resolveAugmentedTrustScore($userId),
            // ⚠ §K2 count privacy (F-283). These two are what
            // `CardViewService::buildMemberStats()` renders as the
            // `watchers` and `watching` tiles, and they were emitted RAW
            // while `getUser()`'s `counts` block zeroed the same numbers
            // — so the profile hid them and the card printed them.
            'followers_count'     => CountPrivacy::hides($privacy, CountPrivacy::FLAG_FOLLOWERS, $isSelf)
                ? 0
                : $followersCount,
            // Active side of the same graph — accounts this member
            // watches. Surfaced on the member trading card beside
            // followers_count so the identity block shows both.
            'following_count'     => CountPrivacy::hides($privacy, CountPrivacy::FLAG_WATCHING, $isSelf)
                ? 0
                : $followingCount,
            'primary_hall'        => $primaryHall,
            'owned_pages_count'   => $ownedPagesCount,
            'owned_pages_by_type' => $ownedPagesByType,
            'verifications'       => [
                'x_verified'      => $xConnection !== null && $xConnection['verified_at'] !== null,
                'x_username'      => $xConnection['provider_username'] ?? null,
                'github_verified' => $githubConnection !== null && $githubConnection['verified_at'] !== null,
                'github_username' => $githubConnection['provider_username'] ?? null,
                'wallets_verified' => $walletsVerified,
            ],
            // ⚠⚠ §K2 count privacy (F-283 review). This block is copied
            // WHOLESALE onto every member card as `member_dossier.engagement`
            // by CardViewService, so leaving it raw meant the card's stat
            // tiles read 0 while the dossier on the SAME card printed the
            // real numbers. `endorsements_received` and `solids_received`
            // have no privacy flag and are deliberately untouched.
            'engagement' => [
                'endorsements_received' => $endorsementsReceived,
                'solids_received'       => $solidsReceived,
                'reviews_written'       => CountPrivacy::hides($privacy, CountPrivacy::FLAG_REVIEWS, $isSelf)
                    ? 0
                    : $reviewsWritten,
                'disputes_signed'       => CountPrivacy::hides($privacy, CountPrivacy::FLAG_DISPUTES, $isSelf)
                    ? 0
                    : $disputesSigned,
            ],
        ];
    }

    /**
     * The summary of a member who stands in a list although this viewer may
     * not open their profile: who they are (id, handle, name, picture) and
     * their standing (tier, rank, score), as a comment shows its author.
     * Every other field is empty, under the same keys and types, so a client
     * reads one shape.
     *
     * The caller decides whose profile the viewer may open, with one
     * ProfileAccess::filterVisible() for the whole page.
     *
     * ⚠ The fields are written out on purpose: a field added to
     * getSummary() does not pass type checks here until someone decides
     * whether it belongs to the basics.
     *
     * @param MemberSummary $summary
     * @return MemberSummary
     */
    public static function basicSummary(array $summary): array
    {
        return [
            'id'                    => $summary['id'],
            'handle'                => $summary['handle'],
            'display_name'          => $summary['display_name'],
            'avatar_url'            => $summary['avatar_url'],
            'cover_photo_url'       => null,
            'joined_at'             => '',
            'reputation_tier'       => $summary['reputation_tier'],
            'reputation_tier_label' => $summary['reputation_tier_label'],
            'member_state'          => $summary['member_state'],
            'rank_label'            => $summary['rank_label'],
            'current_rank_label'    => $summary['current_rank_label'],
            'is_in_good_standing'   => $summary['is_in_good_standing'],
            'flags'                 => [],
            'trust_score'           => $summary['trust_score'],
            'followers_count'       => 0,
            'following_count'       => 0,
            'primary_hall'          => null,
            'owned_pages_count'     => 0,
            'owned_pages_by_type'   => ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0],
            'verifications'         => [
                'x_verified'       => false,
                'x_username'       => null,
                'github_verified'  => false,
                'github_username'  => null,
                'wallets_verified' => 0,
            ],
            'engagement'            => [
                'endorsements_received' => 0,
                'solids_received'       => 0,
                'reviews_written'       => 0,
                'disputes_signed'       => 0,
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Tier & rank
    // ──────────────────────────────────────────────────────────────────

    /**
     * Reputation tiers considered "in good standing" per §E1.
     * Single source of truth — `isInGoodStanding()` reads from this
     * list, and the directory's `good_standing_only` filter
     * (PageDiscoveryRepository) `IN`-clauses the same list so the
     * frontend chip and the per-row stamp can never diverge.
     *
     * @var list<string>
     */
    public const GOOD_STANDING_TIERS = ['neutral', 'trusted', 'elite'];

    /**
     * Pure tier → good-standing boolean. Public so AuthEndpoint can
     * reuse it when minting the login response (the chrome stamp slot
     * on the frontend reads from the session, which carries this bool
     * from the JWT). Single source of truth for the tier-to-standing
     * mapping — do NOT duplicate the in_array list elsewhere.
     */
    public static function isInGoodStanding(string $tier): bool
    {
        // §E1: tier ≥ neutral. Tier-fail and moderation flags are now
        // surfaced through separate channels — `is_in_good_standing`
        // tracks tier alone; `flags` (resolveFlags) carries explicit
        // moderation slugs from Permissions + wp_usermeta.
        return in_array($tier, self::GOOD_STANDING_TIERS, true);
    }

    /**
     * Trust score for the user view-model.
     *
     * The §D5 panel-participation read-time bonus is RETIRED (Rank
     * Phase 6, D-7): the panel died and its trust credit died with it,
     * so trust_score now equals the reputation base — clamped to
     * [0, 100] as a defensive bound.
     *
     * Memoized per request — UserViewService is request-scoped and the
     * same user can be composed multiple times in one render (profile +
     * an embedded card for the same user). Cache lifetime = HTTP request.
     */
    private function resolveAugmentedTrustScore(int $userId): int
    {
        if (isset($this->trustScoreCache[$userId])) {
            return $this->trustScoreCache[$userId];
        }

        // The shared display rule (clamp 0–100, round) — the feed/comment
        // author block reads the same helper, so the two never disagree.
        return $this->trustScoreCache[$userId] = $this->reputationRepo->getDisplayScore($userId);
    }

    /**
     * May this viewer be told a member's moderation flags?
     *
     * The member themselves, and administrators. Nobody else — including
     * signed-out visitors, who have no id at all.
     *
     * ⚠⚠ NOT INSIDE {@see resolveFlags()}, and that is deliberate: its
     * per-request memo is keyed by MEMBER ONLY, so a gate placed there
     * would cache the first viewer's answer and hand it to the next one.
     * The gate belongs where a payload is assembled — which is what
     * {@see flagsForViewer()} is for.
     *
     * ⚠ The admin test is `BearerAuth::userIsAdmin()`, the same check
     * `AuthSupport::resolveCanModerate()` wraps for the `can_moderate`
     * field the client already receives, so the two cannot disagree about
     * who is an administrator.
     *
     * ⛔ A capability lookup that THROWS yields NO flags. That is the
     * strict direction: the cost is an administrator briefly not seeing a
     * list they can also read in wp-admin, against disclosing a member's
     * moderation state to a stranger.
     */
    public static function viewerMaySeeFlags(int $viewerId, int $subjectId): bool
    {
        if ($viewerId <= 0) {
            return false;
        }

        if ($viewerId === $subjectId) {
            return true;
        }

        try {
            return BearerAuth::userIsAdmin($viewerId);
        } catch (\Throwable $e) {
            unset($e);

            return false;
        }
    }

    /**
     * The flags a given viewer may be told — the ONLY form a payload
     * should carry.
     *
     * ⚠⚠ AN EMPTY LIST FROM HERE IS AMBIGUOUS BY CONSTRUCTION: it means
     * EITHER "no flags" OR "not yours to see". No consumer may read
     * emptiness as a statement about the member. The one that did —
     * `MemberProfileComposer::buildStanding()`, which turned an empty
     * list into the fact "No active moderation flags" — now takes
     * {@see viewerMaySeeFlags()} and OMITS the fact instead, because
     * silence is the only honest answer when the list is withheld.
     *
     * One implementation, used by every assembly point, so the payloads
     * cannot drift apart on who sees what.
     *
     * @return list<string>
     */
    public static function flagsForViewer(int $userId, int $viewerId): array
    {
        return self::viewerMaySeeFlags($viewerId, $userId)
            ? self::resolveFlags($userId)
            : [];
    }
    /**
     * V1 contract `flags: string[]`.
     *
     * ⚠⚠ THIS IS THE UNGATED LIST, AND IT IS NOT WHAT A PAYLOAD CARRIES.
     * It answers "what is true of this member", with no view of who is
     * asking. Every assembly point must route through
     * {@see flagsForViewer()}, which is the only thing that decides whether
     * a given viewer may be told.
     *
     * Allowed slugs (exhaustive): suspended.
     *   - suspended ← Permissions::is_not_suspended($userId, false) === false
     *
     * ⚠ `shadow_limited`, `hidden` and `under_review` were REMOVED (F-582).
     * NOTHING IN THE CODEBASE EVER WROTE THEM — no service, admin screen or
     * command — so nothing was orphaned by removing them. They are not
     * dormant features to be revived:
     * reintroducing one means a contract amendment and a writer, not just a
     * slug. ⭐ The real reach limit is the Caution/Risky reputation tier,
     * which is a different mechanism entirely and never wrote these keys.
     *
     * Per-request memoisation: resolveFlags is invoked from both
     * UserViewService (for the user view-model) AND CardViewService
     * (for member cards + page-owner flags on every card render). The
     * static $memo dedupes repeat lookups within a single request.
     * Stale-mid-request risk is acceptable for V1 — moderation actions
     * complete before the next request anyway.
     *
     * Public so CardViewService can route page-owner / member-card flags
     * through the same composer (§A4 — single source of trust logic).
     *
     * @return list<string>
     */
    public static function resolveFlags(int $userId): array
    {
        /** @var array<int, list<string>> $memo */
        static $memo = [];

        if ($userId <= 0) {
            return [];
        }
        if (isset($memo[$userId])) {
            return $memo[$userId];
        }

        // The second arg (allowAdminBypass=false) is intentional: a
        // suspended admin's `flags` MUST still surface the slug so the
        // moderation UI is consistent with the actual account state.
        $suspended = !Permissions::is_not_suspended($userId, false);

        return $memo[$userId] = self::composeFlagSlugs($suspended);
    }

    /**
     * Pure decision function: maps the one boolean signal V1 has to the
     * flag-slug list. Extracted for testability — exercised directly by
     * tests/Unit/UserViewFlagsTest.php without needing WordPress or
     * Permissions in scope.
     *
     * ⚠ `suspended` is the ONLY slug this can emit (F-582), so there is
     * no ordering left to keep stable and nothing to dedupe. A
     * reintroduction guard in that test pins the one-slug shape, so
     * widening this signature goes red rather than quietly shipping a
     * slug no contract describes.
     *
     * @return list<string>
     */
    public static function composeFlagSlugs(bool $suspended): array
    {
        return $suspended ? ['suspended'] : [];
    }

    /**
     * Verified wallet links for the user — OWN-ACCOUNT ONLY.
     *
     * Wallet connections are private account data. A viewer who is not
     * the wallet owner receives an EMPTY LIST — not a full address, not
     * a shortened one, not a hash, not an ENS name, and not the
     * wallet-link `id` (a stable cross-user join key that made
     * enumeration possible even without an address).
     *
     * The only wallet signal permitted to cross a member boundary is the
     * non-identifying `verifications.wallets_verified` count, which
     * MemberProfileComposer sources directly from
     * WalletRepository::getVerifiedCountsForUsers() — never by counting
     * this array.
     *
     * Fail-closed by construction: `$isSelf` is false whenever the viewer
     * is anonymous, unresolved, or a different user, so every uncertain
     * identity lands on the empty branch.
     *
     * Unverified wallets remain excluded even for the owner — the surface
     * only shows wallets proven via signature.
     *
     * See docs/wallet-privacy-policy.md.
     *
     * @return list<array{
     *   id: int,
     *   address: string,
     *   address_short: string,
     *   chain_slug: string,
     *   chain_name: string,
     *   is_primary: bool,
     *   verified_at: string
     * }>
     */
    private static function resolveWallets(int $userId, bool $isSelf): array
    {
        if ($userId <= 0 || !$isSelf) {
            return [];
        }

        $rows = WalletRepository::getForUser($userId, null, true);
        $items = [];
        foreach ($rows as $row) {
            $address = (string) $row->wallet_address;
            $items[] = [
                'id'            => (int) $row->id,
                'address'       => $address,
                'address_short' => WalletAddressValidator::shorten($address),
                'chain_slug'    => (string) $row->chain_slug,
                'chain_name'    => (string) $row->chain_name,
                'is_primary'    => ((int) $row->is_primary) === 1,
                'verified_at'   => self::toIso8601((string) ($row->verified_at ?? '')),
            ];
        }
        return $items;
    }

    // ──────────────────────────────────────────────────────────────────
    // Identity
    // ──────────────────────────────────────────────────────────────────

    private static function resolveHandle(\WP_User $user): string
    {
        return \BCC\Trust\Core\Support\PublicIdentity::handle(
            (int) $user->ID,
            get_user_meta($user->ID, 'bcc_handle', true)
        );
    }

    /**
     * Resolve the absolute URL of a user's avatar.
     *
     * Mirrors `CardViewService::resolveMemberAvatarUrl` — prefers
     * PeepSo's avatar resolution (`PeepSoUser::get_avatar`) because
     * PeepSo stores custom uploads under its own image dir; WP's
     * `get_avatar_url()` only sees them when PeepSo is filtering the
     * native pipeline (a plugin option). Asking PeepSo directly is
     * reliable across PeepSo configurations.
     *
     * Falls back to WP's `get_avatar_url` when PeepSo isn't loaded so
     * the profile avatar still resolves on installations without it.
     * §1.7 "Asset / media URLs are absolute" is satisfied either way.
     */
    private static function resolveAvatar(int $userId): string
    {
        // Cached, shared seam (§11) — see bcc-core PeepSoMediaCache for the
        // PeepSo-first resolution + why caching the URL is safe.
        return \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($userId);
    }

    private static function resolveBio(\WP_User $user): string
    {
        return (string) ($user->description ?? '');
    }

    /**
     * §3.1 cover_photo_url — reads PeepSo's stored cover hash from
     * user_meta and returns the absolute URL. Returns null when no
     * custom cover is set (frontend falls back to a default treatment;
     * spec §1.7 — absolute URLs for media).
     *
     * Wraps PeepSoUser::get_cover() when PeepSo is loaded; falls back
     * to direct user_meta read if PeepSo is missing (defense — bio +
     * the rest of the profile still work without PeepSo, only the
     * cover photo URL is unavailable).
     */
    private static function resolveCoverPhotoUrl(int $userId): ?string
    {
        // Cached, shared seam (§11) — see bcc-core PeepSoMediaCache.
        // Resolving this constructs a PeepSoUser (a per-user peepso_users
        // SELECT), so it is cached alongside the avatar and busted on
        // peepso_cover_hash user-meta writes.
        return \BCC\Core\PeepSo\PeepSoMediaCache::coverPhotoUrl($userId);
    }

    /**
     * §3.1 cover_photo_position — `{x, y}` percentages (0–100) for
     * the cover photo crop position. Stored in PeepSo's
     * `peepso_cover_position_x` / `peepso_cover_position_y` user_meta;
     * defaults to center (50, 50) when no row exists.
     *
     * @return array{x: int, y: int}
     */
    private static function resolveCoverPhotoPosition(int $userId): array
    {
        if ($userId <= 0) {
            return ['x' => 50, 'y' => 50];
        }
        $x = get_user_meta($userId, 'peepso_cover_position_x', true);
        $y = get_user_meta($userId, 'peepso_cover_position_y', true);
        return [
            'x' => is_numeric($x) ? max(0, min(100, (int) $x)) : 50,
            'y' => is_numeric($y) ? max(0, min(100, (int) $y)) : 50,
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Halls
    // ──────────────────────────────────────────────────────────────────

    /**
     * The member's group memberships, primary-Hall flagged. Despite the
     * name this is the "groups I'm in" surface and carries EVERY group,
     * not just halls.
     *
     * ⚠⚠ F-323 (High): this used to take only $userId and apply NO
     * filter of any kind, so the `halls` field of the user view-model
     * published the owner's complete membership - SECRET groups included
     * - to any profile reader. The Groups tab next door was the stricter
     * of the two. It now applies the SAME rules, through the one shared
     * owner: {@see ProfileGroupVisibility::filter()}.
     *
     * ⚠ Fail-closed on an unresolvable context. A group whose
     * GroupContext cannot be resolved cannot be privacy-classified, so
     * for a non-owner viewer it is DROPPED rather than shown. Previously
     * such a group was listed unconditionally.
     *
     * The OWNER's own view is deliberately unfiltered. Without $withRoles
     * it makes no resolver call at all; with them, one batched call
     * supplies each row's `type`.
     *
     * $withRoles (the full profile only): each row also carries the
     * member's `role` / `role_label` in that group (GroupRole, the roster's
     * vocabulary) — but ONLY where this viewer could already see that
     * group's roster (§4.7.7): the member themself, an open group or a
     * Hall, or a group the viewer is an active member of. Elsewhere both
     * are null, so a profile never reveals who moderates a closed group. A
     * failed status read is null too, never a guessed role.
     *
     * @return list<array{id: int, slug: string, name: string, is_primary: bool, role?: string|null, role_label?: string|null, type?: string|null}>
     */
    private function resolveHalls(int $userId, int $viewerId, bool $withRoles = false): array
    {
        if ($userId <= 0) {
            return [];
        }

        // §C2 single-graph rule: membership comes from PeepSo. We don't
        // have a "list user's groups" repository method that returns
        // everything (only findUserMemberships which expects group_ids).
        // For the User view-model, we need every group the user is in,
        // not just a filtered set. So: query membership table directly
        // for the user, then bulk-resolve group display info.
        $myGroupIds = $this->collectUserGroupIds($userId);
        if ($myGroupIds === []) {
            return [];
        }

        // F-270 / F-323 - what may THIS viewer see of them? Skipped
        // entirely for the owner, who always sees their own groups.
        $isSelf   = $viewerId > 0 && $viewerId === $userId;
        $contexts = [];
        if (!$isSelf) {
            $contexts = Plugin::instance()->groupContextResolver()->forManyGroups($myGroupIds);
            $visible  = ProfileGroupVisibility::filter(
                $contexts,
                $userId,
                $viewerId
            );
            $myGroupIds = array_values(array_filter(
                $myGroupIds,
                static fn(int $id): bool => isset($visible[$id])
            ));
            if ($myGroupIds === []) {
                // ⚠ EMPTY, never a refusal. A 403 here would disclose
                // that groups exist and are being withheld.
                return [];
            }
        }

        $primaryGroupId = self::publishedHallOrNull(self::loadPrimaryGroupId($userId));
        $groupInfo      = PeepSoGroupRepository::findManyByIds($myGroupIds);

        // Roles: the member's status per group, and (for anyone but the
        // member) the viewer's, each in ONE batched read. A failed read is
        // null → no role shown for it.
        $memberStatuses = $withRoles
            ? PeepSoGroupRepository::findUserMembershipStatuses($userId, $myGroupIds)
            : null;
        $viewerStatuses = ($withRoles && !$isSelf && $viewerId > 0)
            ? PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $myGroupIds)
            : null;
        // The row's group kind (hall | user | system | nft | validator), so
        // a client can tell a Hall from any other group. The owner's own
        // view resolved no contexts above; one batched call here.
        if ($withRoles && $contexts === []) {
            $contexts = Plugin::instance()->groupContextResolver()->forManyGroups($myGroupIds);
        }

        $items = [];
        foreach ($myGroupIds as $groupId) {
            $info = $groupInfo[$groupId] ?? null;
            if ($info === null) {
                continue;
            }
            $item = [
                'id'         => $groupId,
                'slug'       => $info->post_name,
                'name'       => $info->post_title,
                'is_primary' => $primaryGroupId === $groupId,
            ];
            if ($withRoles) {
                $role = null;
                $raw  = $memberStatuses[$groupId] ?? null;
                if ($raw !== null && self::rosterVisible($isSelf, $contexts[$groupId] ?? null, $viewerStatuses[$groupId] ?? null)) {
                    $role = \BCC\Trust\Core\Support\GroupRole::normalize($raw);
                }
                $item['role']       = $role;
                $item['role_label'] = $role !== null ? \BCC\Trust\Core\Support\GroupRole::label($role) : null;
                $item['type']       = isset($contexts[$groupId]) ? $contexts[$groupId]->type->value : null;
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * Could this viewer already see the group's roster? The member
     * themself always; anyone else by the group page's OWN rule
     * (GroupsService::resolveMembersVisible — open → everyone, closed /
     * secret → active members only, no exception for Halls), so the badge
     * and the member list can never disagree. An unresolved context fails
     * closed (not visible).
     */
    private static function rosterVisible(bool $isSelf, ?\BCC\Trust\Core\ValueObjects\GroupContext $ctx, ?string $viewerStatus): bool
    {
        if ($isSelf) {
            return true;
        }
        if ($ctx === null) {
            return false;
        }
        $viewerIsMember = $viewerStatus !== null
            && in_array($viewerStatus, CommentService::READ_ALLOWED_STATUSES, true);
        return GroupsService::resolveMembersVisible($ctx, $viewerIsMember);
    }

    /**
     * @return list<int>
     */
    private function collectUserGroupIds(int $userId): array
    {
        // Delegates to the canonical bcc-core repo helper; the
        // active-membership filter (`gm_user_status LIKE 'member%'`)
        // and the LIMIT 200 cap are owned there. A user is realistically
        // in 1–3 Halls + a few holder groups, well under the cap.
        return \BCC\Core\Repositories\PeepSoGroupRepository::getUserMemberGroupIds($userId);
    }

    /**
     * @param list<array{id: int, slug: string, name: string, is_primary: bool}> $halls
     * @return array{id: int, slug: string, name: string}|null
     */
    private function resolvePrimaryHall(int $userId, array $halls): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        foreach ($halls as $hall) {
            if ($hall['is_primary']) {
                return [
                    'id'   => $hall['id'],
                    'slug' => $hall['slug'],
                    'name' => $hall['name'],
                ];
            }
        }
        return null;
    }

    /**
     * The home-Hall pointer, kept only when it names a published,
     * non-secret Hall (HallRepository::publishedHallIds). A read that
     * cannot be verified shows no home Hall rather than an unchecked group.
     */
    private static function publishedHallOrNull(?int $groupId): ?int
    {
        if ($groupId === null) {
            return null;
        }
        try {
            return \BCC\Trust\Onchain\Repositories\HallRepository::publishedHallIds([$groupId]) === [$groupId] ? $groupId : null;
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return null;
        }
    }

    private static function loadPrimaryGroupId(int $userId): ?int
    {
        $value = get_user_meta($userId, 'bcc_primary_hall_group_id', true);
        if (!is_numeric($value)) {
            return null;
        }
        $intVal = (int) $value;
        return $intVal > 0 ? $intVal : null;
    }

    // ──────────────────────────────────────────────────────────────────
    // Counts
    // ──────────────────────────────────────────────────────────────────

    /** @var array<string, array{votes: list<int>, disputes: list<int>}|null> */
    private array $hiddenSecretPages = [];

    /**
     * F-571: the SECRET pages among $userId's reviews and disputes that
     * $viewerId may not see. The single-member counts leave them out, as the
     * member's Reviews and Disputes lists do (UserReviewsService /
     * UserDisputesService, F-528), so a chip agrees with its list.
     *
     * None for the member themselves, or for a site admin, who see every
     * page. ⚠ The admin exemption is the REQUEST's user's: a viewer who is
     * not the request's user is never treated as exempt, so a summary built
     * for someone else cannot borrow the requester's rights.
     *
     * Null when it could not be read, or the member is over
     * PageAccess::HIDDEN_LIST_CAP (logged and counted there): the caller
     * shows 0 rather than a count that includes hidden pages. A whole
     * profile cannot answer 503 over one count. Read once per member and
     * viewer per request. Rationale: F-571 (private tracker).
     *
     * @return array{votes: list<int>, disputes: list<int>}|null
     */
    private function secretPagesHiddenFrom(int $userId, int $viewerId): ?array
    {
        $none = ['votes' => [], 'disputes' => []];
        if ($viewerId > 0 && $viewerId === $userId) {
            return $none;
        }
        if ($viewerId > 0 && $viewerId === (int) get_current_user_id()
            && \BCC\Trust\Core\Support\ProfileAccess::viewerIsExemptFromVisibility()) {
            return $none;
        }

        $key = $userId . ':' . $viewerId;
        if (array_key_exists($key, $this->hiddenSecretPages)) {
            return $this->hiddenSecretPages[$key];
        }

        try {
            $hidden = [
                'votes'    => \BCC\Trust\Core\Support\PageAccess::hiddenAmong(
                    $this->voteRepo->findSecretPageIdsReviewedBy($userId),
                    $viewerId,
                    false
                ),
                'disputes' => \BCC\Trust\Core\Support\PageAccess::hiddenAmong(
                    DisputeRepository::findSecretPageIdsDisputedBy($userId),
                    $viewerId,
                    false
                ),
            ];
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            \BCC\Core\Log\Logger::error('[UserViewService] secret-page read failed, member counts shown as 0', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            $hidden = null;
        }

        return $this->hiddenSecretPages[$key] = $hidden;
    }

    /**
     * §K2: when the viewer isn't the owner, hidden categories collapse
     * to 0 in the publicly-visible counts. Owner always sees the truth
     * so the settings UI can surface "you've hidden X · Y items affected"
     * if we ever need it. Counts kept as ints (vs nullable) to preserve
     * the §3.1 contract shape — the privacy block is the signal.
     *
     * @param array{following: int, followers: int} $followCounts
     * @param array{
     *   watching_hidden: bool,
     *   reviews_hidden: bool,
     *   disputes_hidden: bool,
     *   delegations_hidden: bool,
     *   follower_count_hidden: bool,
     *   real_name_hidden: bool,
     *   email_hidden: bool
     * } $privacy
     * @param array{
     *   reviews_written_counts?: array<int, int>,
     *   disputes_signed_counts?: array<int, int>,
     *   solids_received_counts?: array<int, int>
     * }|null $prefetched
     * @return array{
     *   followers: int,
     *   following: int,
     *   watching_size: int,
     *   reviews_written: int,
     *   disputes_signed: int,
     *   solids_given: int,
     *   solids_received: int
     * }
     *
     * (Plus reviews_received + blog_posts_written — see the return
     * block; the phpstan shape above narrows only the legacy keys.)
     */
    private function resolveCounts(int $userId, array $followCounts, bool $isSelf, array $privacy, ?array $prefetched = null, int $viewerId = 0): array
    {
        // Prefer the shared member batch where a key exists — identical
        // repository sources (countByVoters / countByReporters /
        // countReceivedByUsers with the same solid-id gate), single-user
        // fallbacks otherwise. Same pattern as getSummary's signal blocks.
        // F-571: the single-member counts leave out the SECRET pages this
        // viewer may not see (secretPagesHiddenFrom()), so the chip agrees
        // with the member's Reviews and Disputes lists.
        $hidden = ($prefetched !== null && isset($prefetched['reviews_written_counts'], $prefetched['disputes_signed_counts']))
            ? ['votes' => [], 'disputes' => []]
            : $this->secretPagesHiddenFrom($userId, $viewerId);
        $reviewsWritten = ($prefetched !== null && isset($prefetched['reviews_written_counts']))
            ? (int) ($prefetched['reviews_written_counts'][$userId] ?? 0)
            : ($hidden === null ? 0 : (int) $this->voteRepo->countByVoter($userId, $hidden['votes']));
        // disputes_signed: disputes this user has FILED, read from the
        // live bcc_disputes table keyed on reporter_id (the filer). For
        // a member, reporter_id = their user id (they own the self-page
        // being defended), so the per-user count is direct.
        $disputesSigned = ($prefetched !== null && isset($prefetched['disputes_signed_counts']))
            ? (int) ($prefetched['disputes_signed_counts'][$userId] ?? 0)
            : ($hidden === null ? 0 : DisputeRepository::countByReporter($userId, null, $hidden['disputes']));

        // §C2 single-graph rule: watchlist IS the follow set;
        // watching_size equals the following count by design. Do not
        // "filter to BCC card kinds" — page-resolution makes every
        // follow renderable as a card, so any filter would remove
        // valid watch entries.
        $watchingSize = $followCounts['following'];

        // §K2 count privacy is applied to the BUILT block below, by
        // {@see CountPrivacy::applyToCounts()}. It used to be four inline
        // `if`s here — and that was the only place it happened, which is
        // how the member CARD came to publish the numbers this method
        // zeroes and `/followers` came to serve the true total as
        // `pagination.total` (F-283). One owner now; do not re-inline.
        return CountPrivacy::applyToCounts([
            'followers'         => $followCounts['followers'],
            'following'         => $followCounts['following'],
            'watching_size'     => $watchingSize,
            'reviews_written'   => $reviewsWritten,
            // v1.49 — reviews RECEIVED: votes filed on the member's
            // self-page (what the /u Reviews tab lists since v1.48).
            // Public by decision (2026-07-22) — deliberately NOT zeroed
            // under reviews_hidden, which governs the written list only.
            'reviews_received'  => (int) $this->voteRepo->countByPageId(
                MemberSelfPageService::selfPageId($userId)
            ),
            'disputes_signed'   => $disputesSigned,
            'solids_given'      => $this->countSolidsGiven($userId),
            'solids_received'   => ($prefetched !== null && isset($prefetched['solids_received_counts']))
                ? (int) ($prefetched['solids_received_counts'][$userId] ?? 0)
                : $this->countSolidsReceived($userId),
            // §D6 blog tab count — lifetime published blog posts authored
            // by the user. Sourced from peepso_activities rows where
            // act_module_id='blog' joined against wp_posts for the
            // published filter. Mirrors what /u/:handle/blog renders.
            // F-341 — the BLOGS section. Zeroed rather than omitted, like
            // every other governed count (§K2, F-283).
            'blog_posts_written' => ProfileSectionVisibility::hides(
                ProfileSectionVisibility::SECTION_BLOGS,
                $userId,
                $viewerId
            ) ? 0 : \BCC\Core\Repositories\PeepSoActivityRepository::countBlogsByAuthor($userId),
        ], $privacy, $isSelf);
    }

    /**
     * Lifetime count of Solid reactions the user has placed.
     * Returns 0 when the §D5 reactions haven't been seeded
     * (idFor returns null) — same contract as before the seeder
     * shipped, just data-driven now.
     */
    private function countSolidsGiven(int $userId): int
    {
        $solidId = ReactionTypeRegistry::solidId();
        if ($solidId === null) {
            return 0;
        }
        return $this->reactionRepo->countGivenByUser($userId, $solidId);
    }

    /**
     * Lifetime count of Solid reactions the user's content has received.
     */
    private function countSolidsReceived(int $userId): int
    {
        $solidId = ReactionTypeRegistry::solidId();
        if ($solidId === null) {
            return 0;
        }
        return $this->reactionRepo->countReceivedByUser($userId, $solidId);
    }

    // ──────────────────────────────────────────────────────────────────
    // Privacy, permissions, ux helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * §K2 privacy block — read from `wp_usermeta.bcc_privacy_*` via
     * PrivacySettings. Always returns a complete array; missing meta
     * defaults to false (V1 baseline: everything public per §K2).
     *
     * @return array{
     *   watching_hidden: bool,
     *   reviews_hidden: bool,
     *   disputes_hidden: bool,
     *   delegations_hidden: bool,
     *   follower_count_hidden: bool,
     *   real_name_hidden: bool,
     *   email_hidden: bool
     * }
     */
    private static function resolvePrivacy(int $userId): array
    {
        return PrivacySettings::readProfile($userId);
    }

    /**
     * Permissions for what the *viewer* can do TO this user — distinct
     * from the member's own action-class gates (those live in the §2.6
     * capabilities block). For V1:
     *
     *   can_follow      — true for any other authed viewer
     *   can_message     — true when the recipient has chat enabled
     *                     (cheap PeepSoChatModel check). Server still
     *                     re-runs the deeper gates (chat_friends_only +
     *                     friendship, mutual blocks, rate limit) on
     *                     every actual send (§4.19); this flag is a
     *                     UI-affordance signal only.
     *   can_block       — true for any other authed viewer
     *   can_edit_profile — true only on own profile
     *
     * §J.6 attestation extension — the trust-attestation gates
     * (can_vouch / can_stand_behind / can_report) are resolved by
     * reusing the same primitives the entity-card resolver uses
     * (CardViewService::resolveMemberPermissions) via AttestationService.
     * The sole person-level negative action is can_report; vote-disputes
     * are owner-only via can_open_dispute (page / self-page surfaces).
     * Same gates, same shape — so the frontend's AttestationActionCluster
     * renders identically on member profiles and entity cards.
     *
     * @return array<string, array{allowed: bool, unlock_hint: string|null}>
     */
    private function resolvePermissions(int $userId, int $viewerId, bool $isSelf): array
    {
        $isAuthed = $viewerId > 0;
        $isOther  = $isAuthed && !$isSelf;

        // can_message — the SAME evaluator the send path uses
        // (MessagesService's single messaging policy), so the rendered
        // button and the POST agree on every permanent rule. It used to
        // be a bare chat-enabled probe, which meant a friends-only or
        // mutually-blocked recipient rendered an enabled "Message"
        // button that always 403'd/404'd on submit. Transient state
        // (the rate limit) stays POST-only by design.
        $canMessagePerm = MessagesService::canMessage($viewerId, $userId);

        // §J.6 attestation gates — same resolver as entity cards.
        // getViewerActionPermissions ships {allowed, unlock_hint} for
        // vouch / stand_behind / report; we forward them verbatim.
        $attestationPerms = $this->attestationService->getViewerActionPermissions(
            $viewerId,
            $userId
        );

        return [
            'can_follow'       => ['allowed' => $isOther,    'unlock_hint' => null],
            // ⚠ `reason_code` IS FORWARDED, and leaving it out was an
            // oversight rather than a convention: `CardViewService`
            // emits the whole `canMessage()` return for its own
            // `can_message`, so the card surfaces have always carried
            // three keys while this one carried two. Adding it makes the
            // two surfaces AGREE.
            //
            // ⚠⚠ Without it `/u/[handle]` cannot see
            // `reason_code: 'unavailable'` at all, and the frontend's
            // omit branch would appear to work only by accident — via
            // the `unlock_hint: null` pairing, which is a second
            // safeguard, not the signal.
            //
            // It is always present (null when messaging is allowed), so
            // a client reads `null` rather than `undefined`.
            'can_message'      => [
                'allowed'     => $canMessagePerm['allowed'],
                'unlock_hint' => $canMessagePerm['unlock_hint'],
                'reason_code' => $canMessagePerm['reason_code'],
            ],
            'can_block'        => ['allowed' => $isOther,    'unlock_hint' => null],
            'can_edit_profile' => ['allowed' => $isSelf,     'unlock_hint' => null],
            'can_vouch'        => $attestationPerms['can_vouch'],
            'can_stand_behind' => $attestationPerms['can_stand_behind'],
            'can_report'       => $attestationPerms['can_report'],
        ];
    }

    /**
     * §K1 Phase A — viewer-relative "is this viewer blocking the profile
     * owner?" flag. Anonymous viewers and self-views are always false.
     */
    private static function resolveViewerBlocking(int $userId, int $viewerId, bool $isSelf): bool
    {
        if ($isSelf || $viewerId <= 0 || $userId <= 0) {
            return false;
        }
        return PeepSoBlockRepository::isBlocking($viewerId, $userId);
    }

    /**
     * @return array{show_helpers: bool}
     */
    private static function resolveUxHelpers(int $userId): array
    {
        $familiar = (bool) get_user_meta($userId, 'bcc_ui_familiar', true);
        return ['show_helpers' => !$familiar];
    }

    // ──────────────────────────────────────────────────────────────────
    // Misc
    // ──────────────────────────────────────────────────────────────────

    /**
     * The member's own pages on the website. List only an address that is a
     * real page there: signed-out profile pages carry this block as plain
     * text, so a crawler can follow whatever stands in it.
     *
     * @return array{self: string, reviews: string}
     */
    private static function buildLinks(string $handle): array
    {
        $base = '/u/' . $handle;
        return [
            'self'    => $base,
            'reviews' => $base . '/reviews',
        ];
    }

    private static function toIso8601(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return '';
        }
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
