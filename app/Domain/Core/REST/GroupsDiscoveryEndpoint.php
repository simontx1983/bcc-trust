<?php
/**
 * GroupsDiscoveryEndpoint — handles GET /bcc/v1/groups.
 *
 * Cross-kind discovery list, ordered by activity (the project owner's
 * decision, 2026-12-08):
 *   posts in the last 7 days DESC, member_count DESC, group id DESC
 * See activityOrder(). Being on-chain verified is NOT a sort key any
 * more: it put every auto-managed holder and delegator group first,
 * even with one member and no posts, so the busiest rooms sank below
 * empty ones. Nothing is hidden; a quiet group just ranks lower.
 *
 * The verified set is `_bcc_group_kind IN ('holders','delegators')`:
 * both carry GroupVerification::onChain() from GroupContextResolver, so
 * the `verified=1` filter widened to delegator communities
 * automatically when that arm landed. Wire value
 * of `verification.kind` stays `on_chain` for both — the badge is one
 * vocabulary, not one per gate.
 *
 * Filters:
 *   ?verified=1 → only on-chain verified groups (holders + delegators)
 *   ?page / ?page_size → standard pagination (default 20, max 50)
 *
 * Privacy: secret groups never appear here regardless of viewer.
 * Closed groups appear but content is private at PeepSo's layer.
 *
 * Each item carries the same `verification` + `activity` blocks the
 * holder-groups endpoint emits, so the frontend can render heat
 * indicators and the "On-Chain Verified" badge consistently.
 *
 * Cache: an anonymous read without `mine` is `public, max-age=60` — heat is
 * recomputed on each fetch, so cold groups warming up surface within a
 * minute. A signed-in viewer's read, or any `mine=1` read, is
 * `private, no-store`, an empty list included (see respond()).
 *
 * @package BCC\Trust\Core\REST
 * @since V2 (Verified-has-teeth wiring)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\GroupCoverUrlRepository;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Repositories\TrustGateMinRepository;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedUnavailable;
use BCC\Trust\Core\Support\HallCardFacts;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class GroupsDiscoveryEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE     = 50;

    /** Limit on the candidate pool fetched + sorted in PHP before pagination. */
    private const CANDIDATE_LIMIT   = 500;

    public static function register(): void
    {
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/groups',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'getList'],
                'permission_callback' => '__return_true',
                'args' => [
                    'verified'  => ['sanitize_callback' => 'absint'],
                    'mine'      => ['sanitize_callback' => 'absint'],
                    'chain'     => ['sanitize_callback' => 'sanitize_key'],
                    'kind'      => ['sanitize_callback' => 'sanitize_key'],
                    'q' => [
                        'required'          => false,
                        'type'              => 'string',
                        // A longer q is a 400 before the handler runs; the
                        // handler checks again (same wiring as GET /cards).
                        'maxLength'         => CardsListEndpoint::Q_MAX_LENGTH,
                        'validate_callback' => 'rest_validate_request_arg',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'page'      => ['sanitize_callback' => 'absint'],
                    'page_size' => ['sanitize_callback' => 'absint'],
                ],
            ]
        );
    }

    /**
     * The groups a list may show, before any other filter: every browsable
     * (non-secret) group, or with `mine`, the viewer's own memberships among
     * them. An optional name `q` rides on the browsable read, in the same
     * statement as the secret exclusion, so a name never finds a secret
     * group, a viewer's own secret memberships included.
     *
     * An anonymous viewer asking for `mine` gets none: an empty result, not
     * a 401, so the page can render its empty state with a sign-in hint.
     *
     * @return list<int>|null null when they could not be read
     */
    public static function candidateGroupIds(int $viewerId, bool $mineOnly, string $query): ?array
    {
        $browsable = PeepSoGroupRepository::listBrowsableGroupIdsOrUnknown(self::CANDIDATE_LIMIT, $query);
        if ($browsable === null || !$mineOnly) {
            return $browsable;
        }
        if ($viewerId <= 0 || $browsable === []) {
            return [];
        }

        $memberIds = PeepSoGroupRepository::getUserMemberGroupIdsOrUnknown($viewerId, self::CANDIDATE_LIMIT);
        if ($memberIds === null) {
            return null;
        }
        $allowed   = array_flip($browsable);

        return array_values(array_filter(
            $memberIds,
            static fn(int $id): bool => isset($allowed[$id])
        ));
    }

    private static function unavailable(): WP_REST_Response
    {
        return FeedUnavailable::response('Communities are temporarily unavailable. Please try again.');
    }

    /**
     * `kind`: only the groups of that type, keyed and ordered as they came.
     *
     * @param array<int, GroupContext> $contexts
     * @return array<int, GroupContext>
     */
    public static function filterContextsByKind(array $contexts, GroupType $kind): array
    {
        return array_filter($contexts, static fn(GroupContext $c): bool => $c->type === $kind);
    }

    /**
     * The discovery list's order (the project owner's decision,
     * 2026-12-08): the most posts in
     * the last 7 days first, then the most members, then the newest group
     * (the higher id). Both counts are reads getList() already makes for
     * every candidate: posts from GroupActivityHeatService (one batched
     * count, which yields null on a failed read, sorted here as 0) and
     * members from PeepSoGroupRepository::findManyByIdsOrUnknown (one batched
     * count). The id makes ties deterministic, so paging is stable; it
     * matches the candidate read's own `ORDER BY p.ID DESC`.
     *
     * Being on-chain verified is deliberately not an input.
     *
     * @param array{posts: int, members: int, id: int} $a
     * @param array{posts: int, members: int, id: int} $b
     */
    public static function activityOrder(array $a, array $b): int
    {
        return [$b['posts'], $b['members'], $b['id']] <=> [$a['posts'], $a['members'], $a['id']];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function getList(WP_REST_Request $request): WP_REST_Response
    {
        $verifiedOnly = (int) $request->get_param('verified') === 1;
        $mineOnly     = (int) $request->get_param('mine') === 1;
        $chainSlug    = (string) $request->get_param('chain');
        $kindParam    = (string) $request->get_param('kind');
        $query        = (string) $request->get_param('q');
        $page         = max(1, (int) $request->get_param('page') ?: 1);
        $pageSize     = (int) $request->get_param('page_size') ?: self::DEFAULT_PAGE_SIZE;
        $pageSize     = max(1, min(self::MAX_PAGE_SIZE, $pageSize));

        // A name search is the expensive call, so only searches are
        // throttled, with GET /cards's numbers. Before any query work.
        if ($query !== '' && !\BCC\Core\Security\Throttle::allow('groups_list', CardsListEndpoint::Q_RATE_LIMIT, CardsListEndpoint::Q_RATE_WINDOW)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many searches. Please wait a few seconds.', 429);
        }
        // Defence in depth behind the arg's maxLength.
        if (mb_strlen($query) > CardsListEndpoint::Q_MAX_LENGTH) {
            return ApiResponse::error(
                'bcc_invalid_request',
                sprintf('q must be at most %d characters.', CardsListEndpoint::Q_MAX_LENGTH),
                400
            );
        }

        // `kind` takes the group `type` values cards and search already use.
        $kind = null;
        if ($kindParam !== '') {
            $kind = GroupType::tryFrom($kindParam);
            if ($kind === null) {
                return ApiResponse::error(
                    'bcc_invalid_request',
                    'kind must be one of: ' . implode(', ', array_map(static fn(GroupType $t): string => $t->value, GroupType::cases())) . '.',
                    400
                );
            }
        }

        $viewerId = get_current_user_id();

        // F-671 — one condition for every exit below. A signed-in viewer's
        // list is viewer-scoped whatever it holds (each card carries
        // `community_dossier.viewer_is_member`), as is any `mine=1` read.
        // The empty-list returns used to pass `$mineOnly` alone, so a
        // signed-in viewer's empty list went out `public, max-age=60`.
        $perViewer = $mineOnly || $viewerId > 0;

        // A read that did not run is a 503 no cache keeps, never an empty or
        // shorter list. No candidate is a secret group, so it tells nothing.
        $candidateIds = self::candidateGroupIds($viewerId, $mineOnly, $query);
        if ($candidateIds === null) {
            return self::unavailable();
        }
        if ($candidateIds === []) {
            return $this->respond([], $page, $pageSize, 0, $perViewer);
        }

        $resolver = Plugin::instance()->groupContextResolver();
        $contexts = $resolver->forManyGroups($candidateIds);
        if (!$resolver->couldRead($candidateIds)) {
            return self::unavailable();
        }

        if ($kind !== null) {
            $contexts = self::filterContextsByKind($contexts, $kind);
            if ($contexts === []) {
                return $this->respond([], $page, $pageSize, 0, $perViewer);
            }
        }

        if ($verifiedOnly) {
            $contexts = array_filter(
                $contexts,
                static fn(GroupContext $c): bool => $c->isVerified()
            );
            if ($contexts === []) {
                return $this->respond([], $page, $pageSize, 0, $perViewer);
            }
        }

        // Chain filter — restricts to groups whose chain meta resolves to the
        // requested slug: `_bcc_gate_chain_id` (holder and delegator groups)
        // or `_bcc_chain_tag` (Halls and chain-tagged groups), the same two
        // keys the card's chain chip reads. Member-made and system groups
        // without one drop out of chain-scoped views. Unknown chain slugs
        // return an empty result rather than 400 — the chain dropdown is
        // client-driven and a stale slug shouldn't surface as an error.
        if ($chainSlug !== '') {
            $contexts = $this->filterContextsByChain($contexts, $chainSlug);
            if ($contexts === []) {
                return $this->respond([], $page, $pageSize, 0, $perViewer);
            }
        }

        $orderedIds  = array_keys($contexts);
        $displays    = PeepSoGroupRepository::findManyByIdsOrUnknown($orderedIds);
        if ($displays === null) {
            return self::unavailable();
        }
        $activity    = Plugin::instance()->groupActivityHeatService()->forGroups($orderedIds);

        // Cross-domain enrichment: NFT-type cards carry their collection's
        // image_url + market stats (floor, holders, volume, etc.) so the
        // discovery surface can render cover art and the flip-card back
        // can render decision-grade signals. Locals, system, and user-
        // created groups have no equivalent in V1 (PeepSo group avatars
        // are V1.5; non-NFT groups have no `collection_stats`). Two
        // Onchain repo calls, both batched. Cap-at-500 matches
        // CANDIDATE_LIMIT above.
        $enrichmentByGroup = $this->resolveCollectionEnrichment($orderedIds);

        // Validator/delegator communities carry `validator_stats` instead
        // of `collection_stats`. Two batched lookups (gate configs +
        // validator projection), no N+1; empty map when the candidate
        // pool has no delegator communities.
        $validatorStatsByGroup = $this->resolveValidatorEnrichment($orderedIds);

        // Chain + trust enrichment — both surfaces want them on the card
        // (chain chip alongside the kind label; trust threshold replaces
        // the OPEN privacy chip when set). Bulk-resolve to avoid N+1:
        //   - chain slugs come from one indexed SELECT joining wp_postmeta
        //     → bcc_onchain_chains.
        //   - trust gate min: for the PAGE only, below, beside the cover
        //     read (F-477) - it is not a sort key, so the pool needs none.
        $chainSlugByGroup = \BCC\Core\ServiceLocator::resolveChainRead()->resolveSlugsForGroups($orderedIds);

        // Build sortable rows.
        $rows = [];
        foreach ($contexts as $groupId => $ctx) {
            $display = $displays[$groupId] ?? null;
            $heat    = $activity[$groupId] ?? [
                'posts_last_7d'    => 0,
                'active_members_7d' => 0,
                'last_activity_at' => null,
                'heat'             => 'cold',
                'heat_label'       => 'Quiet',
            ];
            $enrichment = $enrichmentByGroup[$groupId] ?? null;
            $description = self::truncateDescription(
                $display !== null ? (string) $display->post_content : ''
            );
            $rows[] = [
                'group_id'          => $groupId,
                'context'           => $ctx,
                'display'           => $display,
                'activity'          => $heat,
                'image_url'         => $enrichment['image_url'] ?? null,
                'collection_stats'  => $enrichment['stats'] ?? null,
                'validator_stats'   => $validatorStatsByGroup[$groupId] ?? null,
                'description'       => $description,
                'chain_tag'         => $chainSlugByGroup[$groupId] ?? null,
                'sort'              => [
                    'posts'   => (int) ($heat['posts_last_7d'] ?? 0),
                    'members' => $display !== null ? (int) $display->member_count : 0,
                    'id'      => (int) $groupId,
                ],
            ];
        }

        // Activity, then size, then the newest group: activityOrder().
        usort($rows, static fn(array $a, array $b): int => self::activityOrder($a['sort'], $b['sort']));

        $total      = count($rows);
        $offset     = ($page - 1) * $pageSize;
        $pagedRows  = array_slice($rows, $offset, $pageSize);

        // Viewer membership for the PAGE of items only — one batched
        // repo call (active-status filtered), powering each item card's
        // community_dossier.viewer_is_member without a per-item query.
        $pagedGroupIds = [];
        foreach ($pagedRows as $row) {
            $pagedGroupIds[] = (int) $row['group_id'];
        }
        // F-244: the viewer's RAW status per group (pending and banned too),
        // so each card carries the same join verdict as the group page. A
        // failed read is null → every card says `unavailable`, never a
        // guessed Join.
        $statusByGroup = ($viewerId > 0 && $pagedGroupIds !== [])
            ? PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $pagedGroupIds)
            : [];

        // ⭐ ONE batched cover read for THE PAGE OF ITEMS ONLY, beside
        // the membership read above and bounded the same way.
        //
        // ⚠⚠ NOT the candidate pool. The pool is up to CANDIDATE_LIMIT
        // ids to emit at most MAX_PAGE_SIZE cards, and core's reader
        // chunks at CHUNK_POSTS ids per query, so a pool-wide read is
        // several queries for rows most of which are then sliced away.
        // A page fits inside one chunk, so this is one query.
        //
        // ⚠ Reading per row instead would be one query per card in a
        // bounded loop, and core's PostMetaRepository keeps no memo to
        // hide it ({@see GroupCoverUrlRepository::forGroups()}).
        $coverByGroup = GroupCoverUrlRepository::forGroups($pagedGroupIds);

        // The trust minimum, for the page only and through the ONE guarded
        // reader every surface shares (F-477). Null = the read could not be
        // trusted: no card on this page shows a minimum, and every plain
        // group's join verdict answers `unavailable`, never a guessed Join.
        $trustMinByGroup = TrustGateMinRepository::forGroups($pagedGroupIds);

        $cardView = Plugin::instance()->cardViewService();

        // Topic Halls (F-597): the page's Halls carry their kind, topic and
        // validators on the card. One helper for every Hall card producer.
        $hallFacts = HallCardFacts::forHalls(
            array_values(array_map(
                static fn (array $row): int => (int) $row['group_id'],
                array_filter($pagedRows, static fn (array $row): bool => $row['context']->type === GroupType::Hall)
            )),
            array_column($pagedRows, 'chain_tag', 'group_id')
        );
        $groups   = Plugin::instance()->groupsService();

        $items = [];
        foreach ($pagedRows as $row) {
            $groupId = (int) $row['group_id'];
            /** @var GroupContext $ctx */
            $ctx     = $row['context'];
            $display = $row['display'];
            // F-477: 0 = no minimum, a real answer; null = it could not be
            // read, which the verdict answers as `unavailable` and the wire
            // shows as no minimum (never an invented one).
            $trustGateMin     = $trustMinByGroup === null ? null : ($trustMinByGroup[$groupId] ?? 0);
            $row['trust_min'] = $trustGateMin !== null && $trustGateMin > 0 ? $trustGateMin : null;
            $rawStatus = $statusByGroup === null ? false : ($statusByGroup[$groupId] ?? null);
            $joinFields = $groups->listJoinFields(
                $ctx,
                $viewerId,
                $rawStatus,
                $trustGateMin,
                is_string($row['validator_stats']['min_stake_display'] ?? null) ? $row['validator_stats']['min_stake_display'] : null
            );
            // §4.4 community Card — pure composition from the row data
            // already in hand (zero queries per item). Additive: the
            // legacy flat fields stay untouched for the migration window.
            $card = $cardView->getCommunityCardFromGroupData(
                [
                    'group_id'         => $groupId,
                    'slug'             => $display !== null ? (string) $display->post_name : '',
                    'name'             => $display !== null ? (string) $display->post_title : '',
                    'type'             => $ctx->type->value,
                    'privacy'          => $ctx->privacy->value,
                    'member_count'     => $display !== null ? (int) $display->member_count : 0,
                    'description'      => $row['description'],
                    'image_url'        => $row['image_url'],
                    'cover_photo_url'  => $coverByGroup[$groupId] ?? null,
                    'verification'     => $ctx->verification?->toApiResponse(),
                    'collection_stats' => $row['collection_stats'],
                    'chain_tag'        => $row['chain_tag'],
                    'trust_min'        => $row['trust_min'],
                    'viewer_is_member' => $joinFields['viewer_membership_status'] === 'member',
                    // Null when the moderated posts could not be read
                    // (GroupActivityHeatService): no stat, never a guessed 0.
                    'posts_last_7d'    => $row['activity']['posts_last_7d'] ?? null,
                    'active_members_7d' => $row['activity']['active_members_7d'] ?? null,
                    'hall_kind'        => $hallFacts[$groupId]['hall_kind'] ?? null,
                    'topic_label'      => $hallFacts[$groupId]['topic_label'] ?? null,
                    'validator_count'  => $hallFacts[$groupId]['validator_count'] ?? null,
                    'can_join'                 => $joinFields['can_join'],
                    'can_request_join'         => $joinFields['can_request_join'],
                    'viewer_membership_status' => $joinFields['viewer_membership_status'],
                ],
                $viewerId
            );
            $items[] = $this->composeItem(
                $row['context'],
                $row['display'],
                $row['activity'],
                $row['image_url'],
                $row['collection_stats'],
                $row['validator_stats'],
                $row['description'],
                $row['chain_tag'],
                $row['trust_min'],
                $card
            );
        }

        // Each item's card carries `community_dossier.viewer_is_member`, so
        // a signed-in viewer's list is viewer-scoped and must never sit in a
        // shared cache; an anonymous one is viewer-agnostic (membership is
        // always false) and keeps the 60s public cache. Same `$perViewer`
        // as the empty-list returns above.
        return $this->respond($items, $page, $pageSize, $total, $perViewer);
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function respond(array $items, int $page, int $pageSize, int $total, bool $perViewer = false): WP_REST_Response
    {
        $response = ApiResponse::ok([
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'page_size'   => $pageSize,
                'total'       => $total,
                'total_pages' => $pageSize > 0 ? (int) ceil($total / $pageSize) : 0,
            ],
        ]);
        // A viewer-scoped list (getList()'s `$perViewer`: a signed-in viewer,
        // or `mine=1`) must NEVER be served from a shared cache, an empty
        // list included; a viewer-agnostic one stays on the 60s public cache.
        if ($perViewer) {
            $response->header('Cache-Control', 'private, no-store');
        } else {
            $response->header('Cache-Control', 'public, max-age=60');
        }
        // F-666 — sent UNCONDITIONALLY, as on `GET /halls`. `private` keeps a
        // viewer-scoped body out of a shared cache, but says nothing about a
        // public body already stored under the same URL being replayed to a
        // signed-in viewer. Vary is what keys those apart.
        $response->header('Vary', 'Authorization, Cookie');
        return $response;
    }

    /**
     * @param object{id: numeric-string, post_name: string, post_title: string, post_content: string, member_count: numeric-string}|null $display
     * @param array{posts_last_7d: int|null, active_members_7d?: int|null, last_activity_at: string|null, heat: string|null, heat_label: string|null} $activity
     * @param array<string, mixed>|null $stats
     * @param array<string, mixed>|null $validatorStats
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function composeItem(
        GroupContext $ctx,
        ?object $display,
        array $activity,
        ?string $imageUrl,
        ?array $stats,
        ?array $validatorStats,
        ?string $description,
        ?string $chainTag,
        ?int $trustMin,
        array $card
    ): array {
        // F-187: an IPFS collection image (stored canonical on ipfs.io) is
        // served on BCC_IPFS_GATEWAY, with the ipfs.io copy as the fallback.
        // present() only — a non-IPFS URL passes through unchanged.
        $image = \BCC\Trust\Onchain\ValueObjects\IpfsImageUrl::present($imageUrl);

        return [
            'group_id'         => $ctx->groupId,
            'slug'             => $display !== null ? (string) $display->post_name : '',
            'name'             => $display !== null ? (string) $display->post_title : '',
            'type'             => $ctx->type->value,
            'member_count'     => $display !== null ? (int) $display->member_count : 0,
            'privacy'          => $ctx->privacy->value,
            'verification'     => $ctx->verification?->toApiResponse(),
            'description'      => $description,
            'image_url'        => $image['url'],
            'image_fallback_url' => $image['fallback_url'],
            'collection_stats' => $stats,
            'validator_stats'  => $validatorStats,
            'activity'         => $activity,
            // Same key vocabulary as CreatePlainGroupResponse + the detail
            // view-model — single contract shape across all surfaces.
            'chain_tag'        => $chainTag,
            'trust_min'        => $trustMin,
            // §4.4 card convergence (additive): the full community Card
            // view-model. New consumers render `item.card` via the
            // CardFactory; the flat fields above remain for the
            // migration window.
            'card'             => $card,
        ];
    }

    /**
     * Resolve collection enrichment per NFT-type group in the candidate
     * pool — image_url for the cover surface plus a `stats` block for
     * the flip-card back face. Two batched lookups (gate configs +
     * collections), no N+1. Non-NFT groups (locals, system, user) yield
     * nothing in the map — the caller falls back to null/null.
     *
     * Stats include both the raw values (mirror of wp_bcc_onchain_collections
     * columns) AND server-pre-formatted `*_display` strings. The frontend
     * renders `*_display` verbatim per §A2 / §S; raw values are kept
     * for future use (sorting, charts) and contract debuggability.
     * Em-dash ("—") is used for missing/zero values so the wire never
     * surfaces "0.00 STARS" as a fake-low signal.
     *
     * @param list<int> $groupIds
     * @return array<int, array{
     *     image_url: string|null,
     *     stats: array{
     *         token_standard: string|null,
     *         total_supply: int|null,
     *         unique_holders: int|null,
     *         floor_price: string|null,
     *         floor_currency: string|null,
     *         total_volume: string|null,
     *         listed_percentage: float|null,
     *         royalty_percentage: float|null,
     *         distribution_pct: int|null,
     *         min_balance: int|null,
     *         floor_display: string|null,
     *         volume_display: string|null,
     *         holders_display: string|null,
     *         supply_display: string|null,
     *         listed_display: string|null,
     *         royalty_display: string|null,
     *         min_balance_display: string|null,
     *         marketplace: array{url: string, label: string}|null
     *     }|null
     * }>
     */
    /**
     * Drop GroupContexts whose chain meta doesn't resolve to the
     * requested chain slug. Matches EITHER `_bcc_gate_chain_id` (NFT
     * holder groups — the gate config writes it at admin claim time)
     * OR `_bcc_chain_tag` (user-created plain groups — written at
     * create-time on /communities/new and locked from there on).
     * Single bulk SELECT scoped to the candidate set — no N+1.
     *
     * Groups without either meta key (Locals, legacy user/system
     * groups that pre-date the chain-tag field) drop out of chain-
     * scoped results. Locals fall out by design — they bind to a
     * chain via post_title prefix, not post_meta. When that needs
     * to be chain-filterable, this helper expands to include a
     * Local-specific path without touching the endpoint wiring.
     *
     * @param array<int, GroupContext> $contexts
     * @return array<int, GroupContext>
     */
    private function filterContextsByChain(array $contexts, string $chainSlug): array
    {
        if ($contexts === []) {
            return [];
        }

        // Caller passes a slug; resolve to a chain id once (cached in
        // ChainRepository). Any-state lookup preserves the pre-refactor
        // behavior of gating on deactivated chains too (the old inline query
        // had no is_active filter).
        $chainId = ChainRepository::resolveIdAnyState($chainSlug);
        if ($chainId === null || $chainId <= 0) {
            return [];
        }

        $groupIds   = array_map('intval', array_keys($contexts));
        $gatedIds   = PageDiscoveryRepository::findPostIdsGatedByChain($groupIds, $chainId);
        if ($gatedIds === []) {
            return [];
        }

        $allowed = [];
        foreach ($gatedIds as $postId) {
            $allowed[$postId] = true;
        }

        $out = [];
        foreach ($contexts as $gid => $ctx) {
            if (isset($allowed[$gid])) {
                $out[$gid] = $ctx;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $groupIds
     * @return array<int, array{image_url: string|null, stats: array<string, mixed>}>
     */
    private function resolveCollectionEnrichment(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        $wantedGroups = array_flip($groupIds);

        // Pull all gate configs (cap matches CANDIDATE_LIMIT). For v1 scale
        // this is at most one SELECT + a warmed post_meta cache.
        $configs = GatedGroupRepository::listAllGatedGroupConfigs(self::CANDIDATE_LIMIT);

        $collectionIdByGroup = [];
        $minBalanceByGroup   = [];
        $wantedCollectionIds = [];
        foreach ($configs as $cfg) {
            if (!isset($wantedGroups[$cfg->groupId])) {
                continue;
            }
            if ($cfg->collectionId === null) {
                continue;
            }
            $collectionIdByGroup[$cfg->groupId] = $cfg->collectionId;
            $minBalanceByGroup[$cfg->groupId]   = $cfg->minBalance;
            $wantedCollectionIds[$cfg->collectionId] = true;
        }

        if ($collectionIdByGroup === []) {
            return [];
        }

        $collections = CollectionRepository::findManyByIds(
            array_keys($wantedCollectionIds)
        );

        $enrichmentByGroup = [];
        foreach ($collectionIdByGroup as $groupId => $collectionId) {
            $row = $collections[$collectionId] ?? null;
            if ($row === null) {
                continue;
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
            $minBalance        = $minBalanceByGroup[$groupId] ?? null;

            $enrichmentByGroup[$groupId] = [
                'image_url' => $imageUrl,
                'stats'     => [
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
                ],
            ];
        }

        return $enrichmentByGroup;
    }

    /**
     * Resolve `validator_stats` per delegator community in the candidate
     * pool. Two batched lookups (gate configs + the validator projection),
     * no N+1 — mirrors resolveCollectionEnrichment's shape. Non-validator
     * groups yield nothing; the caller falls back to null.
     *
     * Composition is delegated to
     * {@see \BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint::composeValidatorStats}
     * so this block can never drift from the detail + buckets surfaces.
     *
     * @param list<int> $groupIds
     * @return array<int, array<string, mixed>>
     */
    private function resolveValidatorEnrichment(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        $configs = \BCC\Trust\Onchain\Repositories\ValidatorGroupRepository::findManyByGroupIds($groupIds);
        if ($configs === []) {
            return [];
        }

        $validatorIds = [];
        foreach ($configs as $cfg) {
            $validatorIds[] = $cfg->validatorId;
        }
        $rows = \BCC\Trust\Onchain\Repositories\ValidatorRepository::findCommunityStatsByIds($validatorIds);

        $out = [];
        foreach ($configs as $groupId => $cfg) {
            $block = \BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint::composeValidatorStats(
                $rows[$cfg->validatorId] ?? null,
                $cfg->minStake
            );
            if ($block !== null) {
                $out[$groupId] = $block;
            }
        }
        return $out;
    }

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

    /**
     * Compact-format a number — 640601464 → "640.6M", 1234567 → "1.2M",
     * 1234 → "1.2K". Mirrors `Intl.NumberFormat({ notation: 'compact' })`
     * client-side for the simple thresholds we care about.
     */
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

    /**
     * Format a min-balance gate threshold as a display string ("1 NFT"
     * vs "5 NFTs"). Returns null when the gate is unset or zero — a
     * truly ungated group has no "Requires" line on the card.
     */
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
     * Strip tags + collapse whitespace + truncate group post_content
     * to a card-friendly snippet. Returns null when the description is
     * empty after stripping (so the wire never carries an empty string
     * the frontend would have to nullable-check separately).
     */
    private static function truncateDescription(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }
        $stripped = trim((string) wp_strip_all_tags($raw, true));
        $stripped = (string) preg_replace('/\s+/u', ' ', $stripped);
        if ($stripped === '') {
            return null;
        }
        if (function_exists('mb_strlen') && mb_strlen($stripped) > 200) {
            return rtrim(mb_substr($stripped, 0, 200)) . '…';
        }
        if (strlen($stripped) > 200) {
            return rtrim(substr($stripped, 0, 200)) . '…';
        }
        return $stripped;
    }

    /**
     * Resolve the canonical marketplace URL + display label for an NFT
     * collection from chain_slug + contract_address. Returns null when
     * the chain isn't mapped — the frontend hides the link.
     *
     * The mapping is filterable via `bcc_marketplace_link_map` so new
     * chains can be added (or canonical marketplaces swapped) without
     * a code release. Each entry: `['template' => sprintf-string with one
     * %s for the contract address, 'label' => display label]`.
     *
     * V1 covers the Cosmos Hub (stargaze.zone — the Stargaze marketplace
     * app survived the 2026 chain migration and now serves Hub-hosted
     * collections) and the major EVM chains via OpenSea. Solana, NEAR,
     * and the long tail of cosmos chains (Osmosis/Juno/Akash/etc.)
     * return null until canonical marketplace URLs are picked — the
     * surface degrades gracefully.
     *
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
