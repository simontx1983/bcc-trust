<?php
/**
 * Halls Service — composes the GET /bcc/v1/halls view-model per §4.7 of
 * the API contract.
 *
 * A Hall is an auto-provisioned, one-per-chain, open-membership union
 * hall (system-created by HallProvisioningService). It replaced the
 * retired member-less numbered-chapter "Local" model — no title parsing,
 * no chapter numbers; the discriminator is the `_bcc_group_kind='hall'`
 * post-meta and chain association is the `_bcc_chain_tag` meta (resolved
 * to a slug via ChainRepository).
 *
 * Single-graph rule (LOCKED): PeepSo's peepso_group_members IS the
 * membership ledger. BCC stores ONLY ONE piece of per-user state
 * about Halls:
 *
 *     wp_usermeta.bcc_primary_hall_group_id (int)
 *
 * Membership existence + joined_at come from peepso_group_members
 * (read via PeepSoGroupRepository::findUserMemberships). is_primary is
 * derived by comparing the iterated group_id against the user's
 * bcc_primary_hall_group_id pointer. There is NO bcc_user_halls table.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\GroupLeaveGuard;
use BCC\Trust\Core\Support\HallCardFacts;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\StoppedNetworks;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;

if (!defined('ABSPATH')) {
    exit;
}

final class HallsService
{
    private const MAX_PAGE_SIZE = 50;

    /**
     * How many chain-scoped entries the Hall DETAIL view previews.
     *
     * A Hall exists to be worth entering before anyone is in it: the
     * reputation graph cannot be seeded, but validator and collection
     * data is already indexed, so a Hall with zero members can still
     * answer "who secures this chain?". This is a PREVIEW, not a
     * directory — /validators and /cards remain the full lists, and the
     * client links to them filtered by chain rather than paginating here.
     */
    private const PREVIEW_LIMIT = 6;

    /**
     * wp_usermeta key for the viewer's primary-Hall pointer (single-graph
     * rule — the ONLY per-user Halls state BCC stores; membership lives in
     * PeepSo's peepso_group_members ledger). Paired-coupling with
     * bcc-core PeepSoGroupRepository::PRIMARY_HALL_META_KEY — change in
     * lockstep.
     */
    private const META_PRIMARY_GROUP = 'bcc_primary_hall_group_id';

    private GroupContextResolver $groupContext;

    public function __construct(GroupContextResolver $groupContext)
    {
        $this->groupContext = $groupContext;
    }

    /**
     * Render the /halls response payload, or null when the list could not
     * be read (a 503, never an empty directory).
     *
     * @return array{
     *   items: list<array{
     *     id: int,
     *     slug: string,
     *     name: string,
     *     chain: string|null,
     *     hall_kind: 'chain'|'topic'|null,
     *     topic: array{slug: string, label: string}|null,
     *     member_count: int,
     *     validator_count: int|null,
     *     collection_count: int,
     *     viewer_membership: array{is_member: bool, is_primary: bool, joined_at: string|null}|null,
     *     links: array{self: string},
     *     card: array<string, mixed>|null
     *   }>,
     *   pagination: array{page: int, page_size: int, total: int, total_pages: int}
     * }|null
     *
     * @param PeepSoGroupRepository::HALL_KIND_*|null $hallKind
     */
    public function getHalls(int $viewerId, int $page, int $pageSize, ?string $chain, string $query = '', ?string $hallKind = null): ?array
    {
        $found = $this->hallRows($page, $pageSize, $chain, $query, $hallKind);
        if ($found === null) {
            return null;
        }
        $rows = $found['rows'];
        if ($rows === []) {
            return ['items' => [], 'pagination' => $found['pagination']];
        }

        $groupIds       = array_map(static fn($r) => (int) $r->id, $rows);
        $myMemberships  = $this->loadViewerMemberships($viewerId, $groupIds);
        $primaryGroupId = $this->loadPrimaryGroupId($viewerId);
        $chainSlugs     = $groupIds === [] ? [] : ChainRepository::resolveSlugsForGroups($groupIds);
        $contentCounts  = $this->loadChainContentCounts($chainSlugs);
        $kindFacts      = self::loadKindFacts($groupIds);
        $cards          = $this->hallCards($groupIds, $viewerId, $chainSlugs);

        $items = [];
        foreach ($rows as $row) {
            $groupId = (int) $row->id;
            $items[] = [
                'id'                => $groupId,
                'slug'              => $row->post_name,
                'name'              => $row->post_title,
                'chain'             => $chainSlugs[$groupId] ?? null,
                'hall_kind'         => $kindFacts[$groupId]['hall_kind'] ?? null,
                'topic'             => $kindFacts[$groupId]['topic'] ?? null,
                'member_count'      => (int) $row->member_count,
                'validator_count'   => self::validatorCountFor($chainSlugs[$groupId] ?? null, $contentCounts[$groupId] ?? null),
                'collection_count'  => (int) ($contentCounts[$groupId]['collections'] ?? 0),
                'viewer_membership' => $this->renderViewerMembership(
                    $viewerId,
                    $groupId,
                    $myMemberships[$groupId] ?? null,
                    $primaryGroupId
                ),
                'links'             => ['self' => CardUrlMap::groupUrl(GroupType::Hall->value, (string) $row->post_name)],
                'card'              => $cards[$groupId] ?? null,
            ];
        }

        return ['items' => $items, 'pagination' => $found['pagination']];
    }

    /**
     * One page of published Halls and its pagination, rendered as nothing:
     * GET /halls' filters (chain slug, name, Hall kind), page clamp and
     * order. getHalls() builds the public view of these rows (cards, counts,
     * the viewer's membership); the admin Halls list
     * (AdminHallsService::list) builds its own from the ids, so it reads
     * none of the public extras.
     *
     * A chain slug that names no chain is an empty page, never every Hall.
     * The name and kind filters go to both reads, so a page and its total
     * always agree. If a read did not run, the chain lookup included, the
     * answer is null: a caller says so, and never shows a failure as "no
     * Halls" or a wrong total.
     *
     * Secret Halls are left out unless `$includeSecret` is on, which only
     * the administrators' list does.
     *
     * @param PeepSoGroupRepository::HALL_KIND_*|null $hallKind
     * @return array{
     *   rows: list<object{id: numeric-string, post_name: string, post_title: string, member_count: numeric-string}>,
     *   pagination: array{page: int, page_size: int, total: int, total_pages: int}
     * }|null
     */
    public function hallRows(int $page, int $pageSize, ?string $chain, string $query = '', ?string $hallKind = null, bool $includeSecret = false): ?array
    {
        $page     = max(1, $page);
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));

        $chainId = null;
        if ($chain !== null) {
            // Null here is "no such chain" or a read that failed; only the
            // strict read can tell which, so it runs for an unknown slug only.
            $chainId = ChainRepository::resolveIdAnyState($chain);
            if ($chainId === null) {
                try {
                    $known = ChainRepository::findBySlugAnyStateStrict($chain);
                } catch (RepositoryReadFailure) {
                    return null;
                }
                if ($known === null) {
                    return ['rows' => [], 'pagination' => self::pagination($page, $pageSize, 0)];
                }
                $chainId = (int) $known->id;
            }
        }

        $offset = ($page - 1) * $pageSize;
        $rows   = PeepSoGroupRepository::listHallsOrUnknown($chainId, $offset, $pageSize, $query, $hallKind, $includeSecret);
        if ($rows === null) {
            return null;
        }
        $total = PeepSoGroupRepository::countHallsOrUnknown($chainId, $query, $hallKind, $includeSecret);
        if ($total === null) {
            return null;
        }

        return ['rows' => $rows, 'pagination' => self::pagination($page, $pageSize, $total)];
    }

    /**
     * @return array{page: int, page_size: int, total: int, total_pages: int}
     */
    private static function pagination(int $page, int $pageSize, int $total): array
    {
        return [
            'page'        => $page,
            'page_size'   => $pageSize,
            'total'       => $total,
            'total_pages' => $total === 0 ? 0 : (int) ceil($total / $pageSize),
        ];
    }

    /**
     * Chain-scoped content counts for the DIRECTORY rows.
     *
     * Both repositories expose a whole-table GROUP BY keyed by chain_id
     * and cache it, so this is TWO queries for the entire page (and zero
     * on a warm object cache) regardless of page size — deliberately not
     * a per-Hall lookup, which would be a textbook N+1 across 20 rows.
     *
     * Reason it exists: a Hall with one member reads as dead. The same
     * Hall showing "12 validators · 4 collections" reads as somewhere
     * worth opening, and that is true on day one because the on-chain
     * indexers already populated it.
     *
     * Takes the slug map getHalls() has already resolved rather than
     * re-querying: ChainRepository::resolveIdAnyState scans the cached
     * active-chain list in memory, so slug→id costs nothing.
     *
     * @param array<int, string|null> $chainSlugs group_id => chain slug
     * @return array<int, array{validators: int, collections: int}> keyed by group_id
     */
    private function loadChainContentCounts(array $chainSlugs): array
    {
        if ($chainSlugs === []) {
            return [];
        }

        $validatorCounts  = ValidatorRepository::getCountsByChain();
        $collectionCounts = CollectionRepository::getCountsByChain();

        $out = [];
        foreach ($chainSlugs as $groupId => $slug) {
            if (!is_string($slug) || $slug === '') {
                continue;
            }
            $chainId = ChainRepository::resolveIdAnyState($slug);
            if ($chainId === null) {
                continue;
            }
            $out[(int) $groupId] = [
                'validators'  => (int) ($validatorCounts[$chainId]->cnt ?? 0),
                'collections' => (int) ($collectionCounts[$chainId]->cnt ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Render the /halls/:slug single-item payload.
     *
     * Superset of the directory's `items[]` entries — same keys, plus the
     * `validators` / `collections` previews the detail page renders above
     * the feed. A miss returns null so the endpoint can map to the
     * canonical 404 envelope; a look-up that did not run is not a miss.
     * A secret Hall is a miss for everybody but its members and the people
     * invited to it, as on GET /groups/{slug} (GroupsService::getGroup()).
     *
     * @return array{
     *   id: int,
     *   slug: string,
     *   name: string,
     *   chain: string|null,
     *   hall_kind: 'chain'|'topic'|null,
     *   topic: array{slug: string, label: string}|null,
     *   member_count: int,
     *   validator_count: int|null,
     *   collection_count: int,
     *   validators: list<array{id: int, moniker: string, logo_url: string|null, total_stake: string|null, delegator_count: int|null, uptime_30d: string|null, voting_power_rank: int|null, commission_rate: string|null}>,
     *   collections: list<array{id: int, name: string|null, image_url: string|null, image_fallback_url: string|null, contract_address: string}>,
     *   chain_profile: array{slug: string, name: string, native_token: string|null, chain_type: string, explorer_url: string|null, icon_url: string|null, color: string|null, description: string|null}|null,
     *   viewer_membership: array{is_member: bool, is_primary: bool, joined_at: string|null}|null,
     *   links: array{self: string}
     * }|null
     * @throws RepositoryReadFailure when the look-up did not run
     */
    public function getHall(int $viewerId, string $slug): ?array
    {
        $row = PeepSoGroupRepository::findHallBySlugOrUnknown($slug, max(0, $viewerId));
        if ($row === false) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the Hall could not be looked up');
        }
        if ($row === null) {
            return null;
        }

        $groupId        = (int) $row->id;
        $myMemberships  = $this->loadViewerMemberships($viewerId, [$groupId]);
        $primaryGroupId = $this->loadPrimaryGroupId($viewerId);
        $chainSlugs     = ChainRepository::resolveSlugsForGroups([$groupId]);
        $chainSlug      = $chainSlugs[$groupId] ?? null;
        $contentCounts  = $this->loadChainContentCounts($chainSlugs);
        $preview        = $this->loadChainPreview($chainSlug);
        $chainProfile   = $this->loadChainProfile($chainSlug);
        $kindFacts      = self::loadKindFacts([$groupId]);

        return [
            'id'                => $groupId,
            'slug'              => $row->post_name,
            'name'              => $row->post_title,
            'chain'             => $chainSlug,
            'hall_kind'         => $kindFacts[$groupId]['hall_kind'] ?? null,
            'topic'             => $kindFacts[$groupId]['topic'] ?? null,
            'member_count'      => (int) $row->member_count,
            'validator_count'   => self::validatorCountFor($chainSlug, $contentCounts[$groupId] ?? null),
            'collection_count'  => (int) ($contentCounts[$groupId]['collections'] ?? 0),
            'validators'        => $preview['validators'],
            'collections'       => $preview['collections'],
            'chain_profile'     => $chainProfile,
            'viewer_membership' => $this->renderViewerMembership(
                $viewerId,
                $groupId,
                $myMemberships[$groupId] ?? null,
                $primaryGroupId
            ),
            'links'             => ['self' => CardUrlMap::groupUrl(GroupType::Hall->value, (string) $row->post_name)],
        ];
    }

    /**
     * Each Hall's community card (topic Halls, F-597), from the same builder
     * and the same inputs as GET /groups' cards, so a Hall's card is the
     * same wherever it appears:
     *  - the join verdict from GroupsService::listJoinFields() over the
     *    viewer's raw membership statuses (one batched read; a failed read
     *    is `unavailable`, never a guessed Join), which is the Hall join
     *    door's rule: sign-in, membership, ban, suspension, open privacy;
     *  - the 7-day activity (GroupActivityHeatService, uncast: null when the
     *    moderated posts could not be read, and the card leaves the stats out);
     *  - the Hall's kind, topic and validators (HallCardFacts);
     *  - `links.self` = /communities/{slug} (CardUrlMap, F-594).
     * Bounded: a handful of batched reads for the page. A Hall whose group
     * context cannot be resolved gets no card (null), never a wrong one.
     *
     * @param list<int>               $groupIds
     * @param array<int, string|null> $chainSlugs
     * @return array<int, array<string, mixed>>
     */
    private function hallCards(array $groupIds, int $viewerId, array $chainSlugs): array
    {
        if ($groupIds === []) {
            return [];
        }

        $plugin   = Plugin::instance();
        $contexts = $this->groupContext->forManyGroups($groupIds);
        $groups   = PeepSoGroupRepository::findManyByIds($groupIds);
        $activity = $plugin->groupActivityHeatService()->forGroups($groupIds);
        $facts    = HallCardFacts::forHalls($groupIds, $chainSlugs);
        // F-244: the viewer's RAW status per Hall (pending and banned too); a
        // failed read is null, so every card says `unavailable`.
        $statuses = $viewerId > 0 ? PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $groupIds) : [];

        $cards = [];
        foreach ($groupIds as $groupId) {
            $ctx   = $contexts[$groupId] ?? null;
            $group = $groups[$groupId] ?? null;
            if ($ctx === null || $group === null) {
                continue;
            }
            $rawStatus  = $statuses === null ? false : ($statuses[$groupId] ?? null);
            $joinFields = $plugin->groupsService()->listJoinFields($ctx, $viewerId, $rawStatus);

            $cards[$groupId] = $plugin->cardViewService()->getCommunityCardFromGroupData(
                [
                    'group_id'          => $groupId,
                    'slug'              => (string) $group->post_name,
                    'name'              => (string) $group->post_title,
                    'type'              => $ctx->type->value,
                    'privacy'           => $ctx->privacy->value,
                    'member_count'      => (int) $group->member_count,
                    'description'       => GroupsService::truncateDescription((string) $group->post_content),
                    'image_url'         => null,
                    'verification'      => $ctx->verification?->toApiResponse(),
                    'collection_stats'  => null,
                    'chain_tag'         => $chainSlugs[$groupId] ?? null,
                    'trust_min'         => null,
                    'viewer_is_member'  => $joinFields['viewer_membership_status'] === 'member',
                    'posts_last_7d'     => $activity[$groupId]['posts_last_7d'] ?? null,
                    'active_members_7d' => $activity[$groupId]['active_members_7d'] ?? null,
                    'hall_kind'         => $facts[$groupId]['hall_kind'] ?? null,
                    'topic_label'       => $facts[$groupId]['topic_label'] ?? null,
                    'validator_count'   => $facts[$groupId]['validator_count'] ?? null,
                    'can_join'                 => $joinFields['can_join'],
                    'can_request_join'         => $joinFields['can_request_join'],
                    'viewer_membership_status' => $joinFields['viewer_membership_status'],
                ],
                $viewerId
            );
        }

        return $cards;
    }

    /**
     * Each Hall's `hall_kind` and `topic` (HallRepository::kindFactsForHalls).
     * They describe the Hall, nothing more, so a read that cannot be
     * trusted leaves both null for this response (the same as a Hall with
     * neither) rather than failing the page or guessing; nothing is cached.
     *
     * @param list<int> $groupIds
     * @return array<int, array{hall_kind: 'chain'|'topic'|null, topic: array{slug: string, label: string}|null}>
     */
    private static function loadKindFacts(array $groupIds): array
    {
        return HallRepository::kindFactsForHalls($groupIds) ?? [];
    }

    /**
     * The chain-scoped content a Hall previews above its feed.
     *
     * Both reads are bounded (PREVIEW_LIMIT) and already exist on the
     * Onchain repositories — no new SQL, no parallel chain-content
     * service. A chainless Hall (or an unknown slug) yields empty lists
     * rather than an error, so the detail page degrades to exactly what
     * it rendered before this existed.
     *
     * Field selection is deliberately narrow. ValidatorRepository::COLUMNS
     * also carries `wallet_link_id` and `operator_address`; neither is
     * projected here. The first is a link into a member's wallet and has
     * no business on a public read (contract v1.51 closed 14 cross-user
     * wallet-disclosure paths — do not reopen one), and the second is not
     * needed to decide whether a validator is worth a look.
     *
     * @return array{
     *   validators: list<array{id: int, moniker: string, logo_url: string|null, total_stake: string|null, delegator_count: int|null, uptime_30d: string|null, voting_power_rank: int|null, commission_rate: string|null}>,
     *   collections: list<array{id: int, name: string|null, image_url: string|null, image_fallback_url: string|null, contract_address: string}>
     * }
     */
    private function loadChainPreview(?string $chainSlug): array
    {
        $empty = ['validators' => [], 'collections' => []];

        if ($chainSlug === null || $chainSlug === '') {
            return $empty;
        }
        $chainId = ChainRepository::resolveIdAnyState($chainSlug);
        if ($chainId === null) {
            return $empty;
        }

        // Ordered by total_stake DESC in the repository — the "who secures
        // this chain" question a newcomer actually has. Nobody secures a
        // stopped network, so it previews no validators.
        return self::previewFromRows(
            StoppedNetworks::isStoppedSlug($chainSlug) ? [] : self::previewValidatorRows($chainId),
            CollectionRepository::listVerifiedByChain($chainId, self::PREVIEW_LIMIT),
            (string) (ChainRepository::getById($chainId)->chain_type ?? '')
        );
    }

    /**
     * A Hall's validator count: null for a stopped network, whose stored rows
     * are not current; otherwise the chain's count, 0 when it has none.
     *
     * @param array{validators: int, collections: int}|null $counts
     */
    private static function validatorCountFor(?string $chainSlug, ?array $counts): ?int
    {
        if (StoppedNetworks::isStoppedSlug($chainSlug)) {
            return null;
        }

        return (int) ($counts['validators'] ?? 0);
    }

    /**
     * The validator rows a Hall previews: only validators the chain still
     * lists, by the same rules as the status members see
     * (ValidatorStatusProjection).
     *
     * - A stale chain previews none: nothing it stores is current.
     * - A chain with an unseen cutoff previews only rows its recent clean
     *   index runs returned. A validator that left the set keeps its last
     *   rank and stake, so without this it could take a "who secures this
     *   chain" slot it no longer holds.
     * - A chain without a cutoff yet (fewer than two clean runs) previews
     *   as before.
     *
     * Bounded: one LIMIT PREVIEW_LIMIT read, plus the projection's per-chain
     * memoised checks.
     *
     * @return list<object>
     */
    private static function previewValidatorRows(int $chainId): array
    {
        if (ValidatorStatusProjection::isStale($chainId)) {
            return [];
        }

        return ValidatorRepository::getActiveForChain(
            $chainId,
            self::PREVIEW_LIMIT,
            ValidatorStatusProjection::unseenCutoff($chainId)
        );
    }

    /**
     * Pure projection of repository rows → the preview view-model.
     *
     * Split out from loadChainPreview (which does the I/O) so the field
     * selection is testable without WordPress or a database — the same
     * pure-core / I-O-wrapper split as EliteEligibilityService::evaluate.
     *
     * That matters most for what is ABSENT: `wallet_link_id` and
     * `operator_address` are in ValidatorRepository::COLUMNS and are
     * deliberately not projected. The first points at a member's linked
     * wallet, and contract v1.51 closed 14 cross-user wallet-disclosure
     * paths — a public Hall preview must not reopen one. HallsChainPreviewTest
     * asserts their absence so a future "just add one more field" cannot
     * quietly leak them.
     *
     * @param iterable<object> $validatorRows
     * @param iterable<object> $collectionRows
     * @return array{
     *   validators: list<array{id: int, moniker: string, logo_url: string|null, total_stake: string|null, delegator_count: int|null, uptime_30d: string|null, voting_power_rank: int|null, commission_rate: string|null}>,
     *   collections: list<array{id: int, name: string|null, image_url: string|null, image_fallback_url: string|null, contract_address: string}>
     * }
     */
    public static function previewFromRows(iterable $validatorRows, iterable $collectionRows, string $chainType): array
    {
        $validators = [];
        foreach ($validatorRows as $v) {
            // Only an active validator is shown with a rank. The preview query
            // already leaves inactive and jailed ones out; this checks again.
            $unranked = in_array((string) ($v->status ?? ''), ['inactive', 'jailed'], true);

            // Preview rows are already filtered for a stale chain and for
            // unlisted rows (previewValidatorRows), so none is hidden here.
            $signed = ValidatorStatusProjection::servedUptime($v, $chainType, false);

            $validators[] = [
                'id'                => (int) ($v->id ?? 0),
                'moniker'           => ValidatorDisplayName::shown($v->moniker ?? null, (string) ($v->operator_address ?? '')),
                // Stored absolute; a sibling-host upload is re-based (2026-11-12).
                'logo_url'          => \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase(self::nonEmptyString($v->logo_url ?? null)),
                'total_stake'       => self::nonEmptyString($v->total_stake ?? null),
                'delegator_count'   => isset($v->delegator_count) ? (int) $v->delegator_count : null,
                'uptime_30d'        => $signed['percent'] !== null ? self::nonEmptyString($v->uptime_30d ?? null) : null,
                'voting_power_rank' => !$unranked && isset($v->voting_power_rank) ? (int) $v->voting_power_rank : null,
                'commission_rate'   => self::nonEmptyString($v->commission_rate ?? null),
            ];
        }

        $collections = [];
        foreach ($collectionRows as $c) {
            // F-187: IPFS cover on the configured gateway + ipfs.io fallback.
            $image = \BCC\Trust\Onchain\ValueObjects\IpfsImageUrl::present(self::nonEmptyString($c->image_url ?? null));
            $collections[] = [
                'id'               => (int) ($c->id ?? 0),
                'name'             => self::nonEmptyString($c->collection_name ?? null),
                'image_url'        => $image['url'],
                'image_fallback_url' => $image['fallback_url'],
                'contract_address' => (string) ($c->contract_address ?? ''),
            ];
        }

        return ['validators' => $validators, 'collections' => $collections];
    }

    /**
     * The chain-identity block a Hall detail renders — "which chain is
     * this, and what is it?".
     *
     * One cached read: ChainRepository::getBySlug serves from the in-memory
     * active-chains set (no new SQL). A chainless Hall (null/empty slug) or
     * a slug that resolves to no active chain yields null, so the detail
     * page degrades to exactly what it rendered before this existed — a
     * chainless Hall must never error.
     *
     * The projection itself is the pure chainProfileFromRow static (same
     * I/O-wrapper / pure-core split as loadChainPreview + previewFromRows),
     * so the whitelisted field set is testable without WordPress or MySQL.
     *
     * @return array{slug: string, name: string, native_token: string|null, chain_type: string, explorer_url: string|null, icon_url: string|null, color: string|null, description: string|null}|null
     */
    private function loadChainProfile(?string $chainSlug): ?array
    {
        if ($chainSlug === null || $chainSlug === '') {
            return null;
        }
        return self::chainProfileFromRow(ChainRepository::getBySlug($chainSlug));
    }

    /**
     * Pure projection of a chain-registry row → the chain_profile view-model.
     *
     * Split out from loadChainProfile (the I/O) so the field selection is
     * testable without WordPress or a database, matching previewFromRows.
     *
     * PRIVACY / whitelist discipline (mirror of the validator preview): only
     * the public chain-IDENTITY fields are projected. ChainRepository::COLUMNS
     * also carries `rpc_url` and `rest_url` — internal infrastructure endpoints
     * that have no business on a public read — and neither is projected here.
     * HallsChainPreviewTest asserts their absence so a future "just add one
     * more field" cannot quietly leak them onto the wire.
     *
     * @return array{slug: string, name: string, native_token: string|null, chain_type: string, explorer_url: string|null, icon_url: string|null, color: string|null, description: string|null}|null
     */
    public static function chainProfileFromRow(?object $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return [
            'slug'         => (string) ($row->slug ?? ''),
            'name'         => (string) ($row->name ?? ''),
            'native_token' => self::nonEmptyString($row->native_token ?? null),
            'chain_type'   => (string) ($row->chain_type ?? ''),
            'explorer_url' => self::nonEmptyString($row->explorer_url ?? null),
            // A Media Library icon is stored with its host baked in; a
            // sibling-host copy (DB restore) is served from this site.
            'icon_url'     => \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase(self::nonEmptyString($row->icon_url ?? null)),
            'color'        => self::nonEmptyString($row->color ?? null),
            'description'  => self::nonEmptyString($row->description ?? null),
        ];
    }

    /**
     * Normalise a nullable DB string: an empty string is absence, not a
     * value. Rendering `logo_url: ""` would have the client attempt an
     * image load against the site root.
     *
     * @param mixed $value
     */
    private static function nonEmptyString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = (string) $value;
        return $string === '' ? null : $string;
    }

    /**
     * Mark a group as the viewer's primary Hall. Gated on actual
     * membership — non-members get `bcc_forbidden` so the §N7 client
     * UI can render a clear "Join first" disabled state without the
     * server silently no-op'ing the write.
     *
     * On success returns the same `viewer_membership` block the
     * client already speaks (member + is_primary=true), so a single
     * cache patch reflects the new state without a refetch.
     *
     * @return array{
     *   ok: true,
     *   group_id: int,
     *   viewer_membership: array{is_member: bool, is_primary: bool, joined_at: string|null}
     * }|array{error: string, message: string}
     */
    public function setPrimaryHall(int $viewerId, int $groupId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if ($groupId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid group id.'];
        }

        $myMemberships = $this->loadViewerMemberships($viewerId, [$groupId]);
        $row = $myMemberships[$groupId] ?? null;
        if ($row === null) {
            return ['error' => 'bcc_forbidden', 'message' => 'Join the Hall before setting it as your home Hall.'];
        }

        // A home Hall accepts only published Halls. Anything else gets the
        // same answer as a non-member, so the reply says nothing more about
        // the group; a check that cannot be read is retryable, never a yes.
        try {
            $isHall = HallRepository::publishedHallIds([$groupId]) === [$groupId];
        } catch (RepositoryReadFailure) {
            return ['error' => 'bcc_unavailable', 'message' => "We couldn't check this Hall just now. Please try again in a moment."];
        }
        if (!$isHall) {
            return ['error' => 'bcc_forbidden', 'message' => 'Join the Hall before setting it as your home Hall.'];
        }

        update_user_meta($viewerId, self::META_PRIMARY_GROUP, $groupId);

        return [
            'ok'                => true,
            'group_id'          => $groupId,
            'viewer_membership' => [
                'is_member'  => true,
                'is_primary' => true,
                'joined_at'  => self::joinedAtIso($row),
            ],
        ];
    }

    /**
     * Clear the viewer's primary-Hall pointer. Idempotent — clearing
     * an already-empty pointer is a successful no-op.
     *
     * @return array{ok: true, group_id: null}|array{error: string, message: string}
     */
    public function clearPrimaryHall(int $viewerId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }

        delete_user_meta($viewerId, self::META_PRIMARY_GROUP);

        return [
            'ok'       => true,
            'group_id' => null,
        ];
    }

    /**
     * Join the viewer to $groupId via PeepSo's canonical write path.
     *
     * Pre-checks (in order):
     *   - viewer authed                   → bcc_unauthorized
     *   - groupId > 0                     → bcc_invalid_request
     *   - a Hall this viewer may see      → bcc_not_found (the same answer for
     *                                       a missing Hall and a secret one),
     *                                       bcc_unavailable if it can't be read
     *   - Hall is open                    → bcc_forbidden, reason_code `hall_not_open`
     *   - already a member                → idempotent success
     *   - not banned                      → bcc_forbidden, reason_code `opt_out_active`
     *
     * The two refusals carry `data.reason_code` (F-505, private tracker): the
     * frontend may not render `error.message` (§γ), so the code is the only
     * way it can tell them apart. `opt_out_active` is the code the holder
     * and delegator joins already return for the same moderator removal.
     *
     * Delegates the actual write to PeepSoGroupWriter::join (single-graph
     * rule §C2 — PeepSo owns peepso_group_members). On success returns
     * the same `viewer_membership` shape the directory + detail endpoints
     * speak, so the client can patch its cache without a refetch.
     *
     * @return array{
     *   ok: true,
     *   group_id: int,
     *   viewer_membership: array{is_member: bool, is_primary: bool, joined_at: string|null}
     * }|array{error: string, message: string, data?: array{reason_code: string}}
     */
    public function joinHall(int $viewerId, int $groupId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if ($groupId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid group id.'];
        }

        // Gate BEFORE the PeepSoGroupWriter::join door. The writer lands the
        // user as `member` unconditionally — it bypasses PeepSo's UI approval
        // (see PeepSoGroupWriter docblock), so without a server-side gate any
        // peepso-group id, including a closed/secret or NFT-gated holder group,
        // could be joined through this door. Halls are open by definition;
        // NFT and plain groups have their own gated endpoints
        // (/me/holder-groups, /me/groups) and MUST NOT be joinable here.
        $refusal = self::hallRefusal($viewerId, $groupId);
        if ($refusal !== null) {
            return $refusal;
        }
        $context = $this->groupContext->forManyGroups([$groupId])[$groupId] ?? null;
        // The look-up above found the Hall, so no context means that its row
        // could not be read just now, not that there is no such Hall.
        if ($context === null || !$this->groupContext->couldRead([$groupId])) {
            return self::membershipUnavailable();
        }
        if ($context->type !== GroupType::Hall) {
            return ['error' => 'bcc_not_found', 'message' => 'Hall not found.'];
        }
        if ($context->privacy !== PeepSoPrivacy::Open) {
            return ['error' => 'bcc_forbidden', 'message' => 'This Hall does not accept open membership.', 'data' => ['reason_code' => 'hall_not_open']];
        }

        $existing = $this->loadViewerMemberships($viewerId, [$groupId]);
        if (isset($existing[$groupId])) {
            // Already a member — no-op success with the existing
            // viewer_membership block.
            $primaryGroupId = $this->loadPrimaryGroupId($viewerId);
            return [
                'ok'                => true,
                'group_id'          => $groupId,
                'viewer_membership' => [
                    'is_member'  => true,
                    'is_primary' => $primaryGroupId === $groupId,
                    'joined_at'  => self::joinedAtIso($existing[$groupId]),
                ],
            ];
        }

        // F-271: a PeepSo ban is a moderator removal: 403, not a 503.
        if (PeepSoGroupRepository::getMembershipStatus($viewerId, $groupId) === 'banned') {
            return ['error' => 'bcc_forbidden', 'message' => 'A moderator removed you from this Hall, so you cannot rejoin it.', 'data' => ['reason_code' => 'opt_out_active']];
        }

        $ok = PeepSoGroupWriter::join($viewerId, $groupId);
        if (!$ok) {
            return ['error' => 'bcc_unavailable', 'message' => 'Group membership service is unavailable.'];
        }

        // Re-read so the response carries the canonical joined_at PeepSo
        // wrote (we don't mirror the timestamp ourselves — single source).
        $after = $this->loadViewerMemberships($viewerId, [$groupId]);
        $row   = $after[$groupId] ?? null;
        if ($row === null) {
            // The group was gated to an open Hall above, so member_join
            // always yields an active `member` row. A null here means the
            // PeepSo write silently failed — surface as unavailable.
            return ['error' => 'bcc_unavailable', 'message' => 'Group membership service is unavailable.'];
        }

        return [
            'ok'                => true,
            'group_id'          => $groupId,
            'viewer_membership' => [
                'is_member'  => true,
                'is_primary' => false,
                'joined_at'  => self::joinedAtIso($row),
            ],
        ];
    }

    /**
     * Remove the viewer from $groupId via PeepSo's canonical write path.
     *
     * The Hall is looked up as in joinHall(): a secret Hall is "not found"
     * for an outsider, and its members can leave it.
     *
     * The membership is read next, fail-closed, through the same decision
     * the other leave routes use (GroupLeaveGuard::classify, F-667):
     *   - the read failed       → bcc_unavailable, nothing written;
     *   - the viewer is owner   → 403 `hall_owner`, and the writer is never
     *                             called (it would refuse anyway, which used
     *                             to surface as a non-retryable 503);
     *   - no membership row     → the writer is not called; the idempotent
     *                             200 below, as before (F-668);
     *   - any other row (an active member, a pending row, a ban) goes to
     *     the writer, which keeps a ban in place.
     *
     * The primary pointer is cleared only AFTER PeepSo accepts the leave,
     * on purpose: a failed write must not strand a member with a cleared
     * primary. Idempotent — leaving when not a member returns success with
     * the non-member shape.
     *
     * @return array{
     *   ok: true,
     *   group_id: int,
     *   primary_cleared: bool,
     *   viewer_membership: array{is_member: false, is_primary: false, joined_at: null}
     * }|array{error: string, message: string, data?: array{reason_code: string}}
     */
    public function leaveHall(int $viewerId, int $groupId): array
    {
        if ($viewerId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        if ($groupId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid group id.'];
        }
        $missing = self::hallRefusal($viewerId, $groupId);
        if ($missing !== null) {
            return $missing;
        }

        [$refusal, $status] = GroupLeaveGuard::classify($viewerId, $groupId);
        if ($refusal === GroupLeaveGuard::UNAVAILABLE) {
            return ['error' => 'bcc_unavailable', 'message' => 'Group membership service is unavailable.'];
        }
        if ($refusal === GroupLeaveGuard::OWNER) {
            return [
                'error'   => 'bcc_forbidden',
                'message' => "A Hall's owner cannot leave it.",
                'data'    => ['reason_code' => 'hall_owner'],
            ];
        }

        $wasPrimary = $this->loadPrimaryGroupId($viewerId) === $groupId;

        if ($status !== null && !PeepSoGroupWriter::leave($viewerId, $groupId)) {
            return ['error' => 'bcc_unavailable', 'message' => 'Group membership service is unavailable.'];
        }

        // Clear the pointer ONLY after PeepSo accepts the leave, so a
        // failed write doesn't strand the user with a cleared primary
        // and a still-active membership. A non-member with a stale
        // pointer is harmless — `renderViewerMembership` requires an
        // active row before setting is_primary=true.
        $primaryCleared = false;
        if ($wasPrimary) {
            delete_user_meta($viewerId, self::META_PRIMARY_GROUP);
            $primaryCleared = true;
        }

        return [
            'ok'                => true,
            'group_id'          => $groupId,
            'primary_cleared'   => $primaryCleared,
            'viewer_membership' => [
                'is_member'  => false,
                'is_primary' => false,
                'joined_at'  => null,
            ],
        ];
    }

    /**
     * Join and leave start here: null when $groupId is a Hall this viewer
     * may see. A missing Hall and one the viewer may not see get the same
     * answer, and so does a look-up that did not run, whichever Hall it was.
     *
     * @return array{error: string, message: string}|null
     */
    private static function hallRefusal(int $viewerId, int $groupId): ?array
    {
        return match (PeepSoGroupRepository::findHallByIdOrUnknown($groupId, $viewerId)) {
            false   => self::membershipUnavailable(),
            null    => ['error' => 'bcc_not_found', 'message' => 'Hall not found.'],
            default => null,
        };
    }

    /** @return array{error: string, message: string} */
    private static function membershipUnavailable(): array
    {
        return ['error' => 'bcc_unavailable', 'message' => 'Group membership service is unavailable.'];
    }

    /**
     * Bulk-load the viewer's PeepSo group memberships, indexed by
     * group_id. One query for the whole page; no N+1.
     *
     * @param list<int> $groupIds
     * @return array<int, object{group_id: numeric-string, joined_at: string}>
     */
    private function loadViewerMemberships(int $viewerId, array $groupIds): array
    {
        if ($viewerId <= 0 || $groupIds === []) {
            return [];
        }
        return PeepSoGroupRepository::findUserMemberships($viewerId, $groupIds);
    }

    /**
     * Read the viewer's primary-Hall pointer from user-meta. Returns
     * null when unset, zero, or non-numeric.
     */
    private function loadPrimaryGroupId(int $viewerId): ?int
    {
        if ($viewerId <= 0) {
            return null;
        }
        $value = get_user_meta($viewerId, self::META_PRIMARY_GROUP, true);
        if (!is_numeric($value)) {
            return null;
        }
        $intVal = (int) $value;
        return $intVal > 0 ? $intVal : null;
    }

    /**
     * Three states (per contract §4.7):
     *   - viewer anonymous           → null
     *   - viewer authed, not member  → {is_member: false, ...}
     *   - viewer authed, member      → {is_member: true, ...}
     *
     * @param object{group_id: numeric-string, joined_at: string, gm_joined_utc?: numeric-string}|null $row
     * @return array{is_member: bool, is_primary: bool, joined_at: string|null}|null
     */
    private function renderViewerMembership(
        int $viewerId,
        int $groupId,
        ?object $row,
        ?int $primaryGroupId
    ): ?array {
        if ($viewerId <= 0) {
            return null;
        }

        if ($row === null) {
            return [
                'is_member'  => false,
                'is_primary' => false,
                'joined_at'  => null,
            ];
        }

        return [
            'is_member'  => true,
            'is_primary' => $primaryGroupId === $groupId,
            'joined_at'  => self::joinedAtIso($row),
        ];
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
}
