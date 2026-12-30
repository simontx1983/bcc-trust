<?php
/**
 * Watching Service — composes the GET /bcc/v1/me/watching response.
 *
 * Two things can be watched, and they stay apart:
 *   - a MEMBER: a PeepSo follow plus its bcc_watch_meta details (§C2);
 *   - a PAGE: a row in bcc_page_follows, whether or not somebody runs the
 *     page. Watching a page never follows the person who runs it, and the
 *     list never says who that is.
 *
 * This service is the read-side composer plus the watch/unwatch
 * mutations.
 *
 * Scope (this file):
 *   - Read paginated watch items for a viewer
 *   - card_kind is the page's kind for a watched page and 'member' for a
 *     followed member, also when that member runs pages
 *
 * Stubs still in place:
 *   - reputation_tier_at_watch → null when no bcc_watch_meta row exists yet
 *   - watched_at         → null when no bcc_watch_meta row exists yet
 *
 * Pagination: offset envelope per §1.5 (watchlist is a directory, not
 * a time-ordered feed).
 *
 * @package BCC\Trust\Core\Services
 * @since V1 (2026-04, Watching Phase 1)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\PeepSo\PeepSoFollowWriter;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;
use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\MemberCardPrefetcher;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type WatchingItemRow from WatchingRepository
 *
 * The emitted watch-item shape (contract §4.5). `card` is the v1.76
 * additive hydration slot: absent entirely unless the request carried
 * `include=cards`, and `null` within a hydrated response when the
 * target doesn't resolve to a Card.
 *
 * @phpstan-type WatchingItem array{
 *   follow_id: int,
 *   follow_source: string,
 *   card_kind: string,
 *   is_resolved: bool,
 *   card_id: int,
 *   card_handle: string,
 *   card_slug: string|null,
 *   page_id: int|null,
 *   reputation_tier_at_watch: string|null,
 *   reputation_tier_label_at_watch: string|null,
 *   batch_id: string|null,
 *   watched_at: string|null,
 *   is_legacy: bool,
 *   links: array{card: string},
 *   actions: array{view: array{method: string, href: string, idempotent: bool, requires_auth: bool}},
 *   card?: array<string, mixed>|null
 * }
 */
final class WatchingService
{
    /**
     * Hard cap on page_size — defended at three layers (route arg
     * max, service clamp, repository clamp). Single value is the
     * source of truth; the endpoint mirrors it.
     */
    public const MAX_PAGE_SIZE = 50;

    /**
     * Hard cap on page_size when the caller asks for full-Card
     * hydration (`include=cards`, contract §4.5 / v1.76). Hydration
     * runs one batch prefetch per kind, but the per-row builders still
     * do real work, so the hydrated page is smaller than the
     * identifier-only page. Clamped SILENTLY (no 400) and echoed back
     * in `pagination.page_size`; the route arg max stays MAX_PAGE_SIZE.
     *
     * SCOPE: it bounds the WHOLE page (both sources together, F-255:
     * sliceWatchlist), so it is also the number of cards built per page.
     * It is a page size, never a cap on how many things a member watches.
     */
    public const HYDRATED_MAX_PAGE_SIZE = 24;

    /** @var list<string> */
    public const VALID_TARGET_KINDS = ['validator', 'project', 'creator', 'member'];

    // Frontend URL prefix moved to CardUrlMap (single source of truth
    // shared with CardViewService — see §C2 watching-Phase-1 corrections).
    //
    // Reputation tier → display label mapping is in
    // ReputationTierMap (Support/) — shared with CardViewService,
    // UserViewService, TierUpgradeListener, CardsSearchEndpoint.

    public function __construct(
        private readonly WatchingRepository $watchingRepo,
        private readonly WatchMetaRepository $watchMetaRepo,
        private readonly ReputationRepository $reputationRepo,
        private readonly PageFollowRepository $pageFollowRepo
    ) {
    }

    /**
     * Build the watchlist view-model for a viewer.
     *
     * `$includeCards` is the §4.5 `include=cards` switch: every item
     * gains a `card` key (full §3.2 Card view-model, or null when the
     * target is unhydratable).
     *
     * What hydration does and does not change (stated precisely — an
     * earlier version of this docblock over-claimed full parity):
     *   - `total` is IDENTICAL with and without `include=cards`. It is
     *     computed below from $peepsoTotal + $pageFollowCount and
     *     hydration never touches it.
     *   - Hydration never drops, filters or reorders rows FROM A
     *     RETURNED PAGE. An unhydratable target stays in place with
     *     `card: null`.
     *   - Requesting page_size > 24 with `include=cards` returns a
     *     SMALLER page (clamped to HYDRATED_MAX_PAGE_SIZE), so both
     *     `items` length and `total_pages` differ from the same
     *     unclamped identifier-only request. That is the clamp, not
     *     row dropping.
     *
     * `$nameQuery` (structure A row 14) narrows BOTH sources, and `total`
     * counts the narrowed list. A followed member matches by @handle or by
     * display name only where others see it (bcc-core's shared filter,
     * F-512); never by a page they run, which would name its owner. A watched
     * page matches by its title or slug when it is published and not secret.
     * A secret page's title is never searched. NULL when the deployed bcc-core has no name filter yet: the
     * caller answers 503 rather than an unfiltered list.
     *
     * @return array{
     *   items: list<WatchingItem>,
     *   pagination: array{page: int, page_size: int, total: int, total_pages: int}
     * }|null
     */
    public function getWatching(int $userId, int $page, int $pageSize, bool $includeCards = false, string $nameQuery = ''): ?array
    {
        $page = max(1, $page);
        // Clamp BEFORE the offset math so the LIMIT, the offset and the
        // echoed pagination.page_size can never disagree.
        $pageSize = self::clampPageSize($pageSize, $includeCards);
        $offset   = ($page - 1) * $pageSize;

        // Structure A row 14: the one normalised LIKE argument, or no filter.
        $like = null;
        if (trim($nameQuery) !== '') {
            if (!self::coreHasNameSearch()) {
                return null;
            }
            $like = UserMetaRepository::nameQueryLike($nameQuery);
            if ($like === false) {
                // Not valid UTF-8: it matches nothing.
                return [
                    'items'      => [],
                    'pagination' => ['page' => $page, 'page_size' => $pageSize, 'total' => 0, 'total_pages' => 0],
                ];
            }
        }

        // ────────────────────────────────────────────────────────────
        //  Two-source watchlist (V1.6+), paged as ONE ordered list:
        //    1. bcc_page_follows          (watched pages) take positions
        //       [0, pageFollowTotal);
        //    2. PeepSo user→user follows  (members) take the positions
        //       after them.
        //
        //  F-255 (user decision 2026-11-12): there is NO cap on how many
        //  things a member watches; page_size is only a page size. This
        //  used to fetch at most 100 page follows, all on page 1, and
        //  page 2+ offset the PeepSo side by (page - 1) * page_size as if
        //  page 1 had held only PeepSo rows. So page follows past the
        //  100th never appeared, and as many PeepSo follows as page 1 had
        //  page follows were skipped at every page boundary. Each source is
        //  now sliced from the global offset (sliceWatchlist()), so every
        //  row appears exactly once across pages, and a page never holds
        //  more than page_size rows (which also bounds card hydration).
        //
        //  Queries: two COUNTs + at most one ranged read per source +
        //  one batched page-privacy read + bulk get_post for the watched
        //  pages.
        // ────────────────────────────────────────────────────────────
        $pageFollowTotal = $this->pageFollowRepo->countByUserId($userId, $like);
        $peepsoTotal     = $this->watchingRepo->countItemsForUser($userId, $like);
        $slice           = self::sliceWatchlist($offset, $pageSize, $pageFollowTotal);

        // ── Watched pages ────────────────────────────────────────────
        // A page that is no longer published, or that became SECRET without
        // the viewer in it, is left out: the row would name it. `total`
        // still counts it, so a page of the list can be a row short.
        $pageFollowItems = [];
        if ($slice['page_follow_take'] > 0) {
            $pageFollowRows = $this->pageFollowRepo->findByUserId(
                $userId,
                $slice['page_follow_take'],
                $slice['page_follow_offset'],
                $like
            );
            if ($pageFollowRows !== []) {
                $pageIds = array_map(fn($r) => (int) $r->page_id, $pageFollowRows);
                _prime_post_caches($pageIds, false, false);
                $isVisible = array_flip(PageAccess::visibleAmong($pageIds, $userId));
                foreach ($pageFollowRows as $pfRow) {
                    $post = ViewerWatchResolver::watchablePage((int) $pfRow->page_id);
                    if ($post !== null && isset($isVisible[(int) $post->ID])) {
                        $pageFollowItems[] = self::buildItemFromPageFollow($pfRow, $post);
                    }
                }
            }
        }

        // ── PeepSo follows ───────────────────────────────────────────
        $rows = $slice['peepso_take'] > 0
            ? $this->watchingRepo->findItemsForUser($userId, $slice['peepso_offset'], $slice['peepso_take'], $like)
            : [];

        $items = [...$pageFollowItems, ...array_map(self::buildItem(...), $rows)];

        // ────────────────────────────────────────────────────────────
        //  LOAD-BEARING FOR THE ADDITIVE CONTRACT (§4.5 / v1.76):
        //  this `if` is the ONE line that makes `card` absent rather
        //  than null on an identifier-only request. attachBuiltCards
        //  writes a `card` key on EVERY row it walks (null included),
        //  so the absent-vs-null distinction lives here and nowhere
        //  else. Do not hoist, inline or "simplify" this guard.
        //
        //  HYDRATION BOUND: a page holds at most page_size rows from
        //  both sources together (F-255, sliceWatchlist), so the
        //  hydrated bound is HYDRATED_MAX_PAGE_SIZE cards.
        // ────────────────────────────────────────────────────────────
        if ($includeCards) {
            $items = $this->attachCards($items, $userId);
        }

        $total      = $peepsoTotal + $pageFollowTotal;
        $totalPages = $total > 0 ? (int) ceil($total / $pageSize) : 0;

        return [
            'items' => $items,
            'pagination' => [
                'page'        => $page,
                'page_size'   => $pageSize,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * Does the deployed bcc-core have the shared member-name filter
     * (structure A row 14)? nameQueryLike() and publicNameMatchSql() ship
     * together, so one method stands for both.
     */
    private static function coreHasNameSearch(): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType (an older bcc-core may be deployed alongside)
        return method_exists(UserMetaRepository::class, 'publicNameMatchSql');
    }

    /**
     * F-255: which rows of each source a page holds, treating the
     * watchlist as ONE ordered list — the page follows first (positions
     * [0, $pageFollowTotal)), then the PeepSo follows. Pure, so the paging
     * is unit-testable: every row lands on exactly one page, a page holds
     * at most $pageSize rows, and nothing is capped.
     *
     * @return array{page_follow_offset: int, page_follow_take: int, peepso_offset: int, peepso_take: int}
     */
    private static function sliceWatchlist(int $offset, int $pageSize, int $pageFollowTotal): array
    {
        $offset          = max(0, $offset);
        $pageSize        = max(0, $pageSize);
        $pageFollowTotal = max(0, $pageFollowTotal);

        $pageFollowTake = max(0, min($pageSize, $pageFollowTotal - $offset));

        return [
            'page_follow_offset' => $pageFollowTake > 0 ? $offset : 0,
            'page_follow_take'   => $pageFollowTake,
            'peepso_offset'      => max(0, $offset - $pageFollowTotal),
            'peepso_take'        => $pageSize - $pageFollowTake,
        ];
    }

    /**
     * Effective page_size cap for a request. Pure — no WP, no DB — so
     * the hydrated/identifier-only split is unit-testable without a
     * live site.
     */
    private static function clampPageSize(int $pageSize, bool $includeCards): int
    {
        $max = $includeCards ? self::HYDRATED_MAX_PAGE_SIZE : self::MAX_PAGE_SIZE;
        return max(1, min($max, $pageSize));
    }

    // ──────────────────────────────────────────────────────────────────
    // Full-Card hydration (§4.5 `include=cards`, v1.76)
    //
    // Three phases, deliberately separated so the two that need no I/O
    // stay pure statics:
    //   1. group   — items → hydration targets      (pure)
    //   2. prefetch+build — one batch per kind      (I/O)
    //   3. attach  — targets + built cards → items  (pure)
    //
    // Reuses the canonical list-hydration seam (MemberCardPrefetcher /
    // PageCardPrefetcher + CardViewService::get{Member,Page}CardForList)
    // that /members, /cards and the followers lists already run on — no
    // parallel card builder lives here.
    // ──────────────────────────────────────────────────────────────────

    /**
     * Derive the hydration target for every item, reading ONLY fields
     * the item already carries. Pure: no DB, no WP.
     *
     * Grouping rules (LOCKED with the §4.5 field semantics):
     *   - card_kind 'member' AND follow_source 'peepso' → member target
     *     on `card_id`. `card_id` is the followee user_id ONLY on peepso
     *     rows (see the card_id contract note on buildItem);
     *     buildItemFromPageFollow sets it to the page's wp_post ID
     *     instead, so hydrating a member card from a page row would
     *     resolve user #<post_id> — a wrong-entity leak. The premise
     *     that page rows are never 'member' is upheld three call-frames
     *     away by watch(), which sends a 'member' target elsewhere and
     *     is the only writer of bcc_page_follows.card_kind.
     *     Checking follow_source here makes that invariant local and
     *     enforced rather than assumed: a member-kind page row yields NO
     *     target and ships with card = null.
     *   - card_kind validator/project/creator      → page target on
     *     `page_id`. A null/absent page_id yields no target rather than a guess.
     *   - anything else                            → no target (the row
     *     still ships, with card = null).
     *
     * `member_ids` / `page_ids` are deduped for the prefetch IN() lists;
     * two rows pointing at the same target both resolve to the same
     * built card at attach time.
     *
     * @param list<array<string, mixed>> $items
     * @return array{
     *   member_targets: array<int, int>,
     *   page_targets: array<int, array{kind: string, page_id: int}>,
     *   member_ids: list<int>,
     *   page_ids: list<int>
     * }
     */
    private static function groupHydrationTargets(array $items): array
    {
        /** @var array<int, int> $memberTargets */
        $memberTargets = [];
        /** @var array<int, array{kind: string, page_id: int}> $pageTargets */
        $pageTargets = [];
        /** @var array<int, true> $memberIds */
        $memberIds = [];
        /** @var array<int, true> $pageIds */
        $pageIds = [];

        foreach ($items as $index => $item) {
            $kind = isset($item['card_kind']) ? (string) $item['card_kind'] : '';

            if ($kind === 'member') {
                // Defensive: only peepso rows carry a user_id in
                // card_id. A member-kind page row (which watch() never
                // writes) would otherwise hydrate the member card for user #<post_id>. No target → card: null.
                $source = isset($item['follow_source']) ? (string) $item['follow_source'] : '';
                if ($source !== 'peepso') {
                    continue;
                }

                $userId = isset($item['card_id']) ? (int) $item['card_id'] : 0;
                if ($userId > 0) {
                    $memberTargets[$index] = $userId;
                    $memberIds[$userId]    = true;
                }
                continue;
            }

            if (!in_array($kind, ['validator', 'project', 'creator'], true)) {
                continue;
            }

            $pageId = isset($item['page_id']) ? (int) $item['page_id'] : 0;
            if ($pageId <= 0) {
                continue;
            }
            $pageTargets[$index] = ['kind' => $kind, 'page_id' => $pageId];
            $pageIds[$pageId]    = true;
        }

        return [
            'member_targets' => $memberTargets,
            'page_targets'   => $pageTargets,
            'member_ids'     => array_keys($memberIds),
            'page_ids'       => array_keys($pageIds),
        ];
    }

    /**
     * Walk the items in their original order and append the built card
     * as the LAST key of each. Pure: takes already-built card maps, so
     * it is unit-testable without CardViewService.
     *
     * Every item gets a `card` key — null when no target was derived or
     * the builder returned null. Nothing is filtered: count and order
     * are identical to the input.
     *
     * This seam UNCONDITIONALLY writes `card` on every row it walks, so
     * it can never produce the identifier-only shape. "Key absent unless
     * `include=cards`" is owned solely by the `if ($includeCards)` guard
     * in getWatching — see the note there.
     *
     * @param list<WatchingItem> $items
     * @param array{
     *   member_targets: array<int, int>,
     *   page_targets: array<int, array{kind: string, page_id: int}>,
     *   member_ids: list<int>,
     *   page_ids: list<int>
     * } $grouped
     * @param array<int, array<string, mixed>>    $memberCards user_id => Card
     * @param array<string, array<string, mixed>> $pageCards   "kind:page_id" => Card
     * @return list<WatchingItem>
     */
    private static function attachBuiltCards(
        array $items,
        array $grouped,
        array $memberCards,
        array $pageCards
    ): array {
        $out = [];
        foreach ($items as $index => $item) {
            $card = null;
            if (isset($grouped['member_targets'][$index])) {
                $card = $memberCards[$grouped['member_targets'][$index]] ?? null;
            } elseif (isset($grouped['page_targets'][$index])) {
                $target = $grouped['page_targets'][$index];
                $card   = $pageCards[self::pageCardKey($target['kind'], $target['page_id'])] ?? null;
            }
            // Assigned last so `card` is the final key of the item —
            // the contract shows it as the trailing field.
            $item['card'] = $card;
            $out[]        = $item;
        }
        return $out;
    }

    private static function pageCardKey(string $kind, int $pageId): string
    {
        return $kind . ':' . $pageId;
    }

    /**
     * Hydrate a page of watch items with full Card view-models.
     *
     * One MemberCardPrefetcher batch + one PageCardPrefetcher batch at
     * most (each skipped when its list is empty), then per-target
     * builders that read from the bundle. CardViewService is resolved
     * here rather than injected so the identifier-only path never
     * constructs it.
     *
     * @param list<WatchingItem> $items
     * @return list<WatchingItem>
     */
    private function attachCards(array $items, int $viewerId): array
    {
        if ($items === []) {
            return $items;
        }

        $grouped = self::groupHydrationTargets($items);

        // §F-02: a member's card is a read about that member. One this
        // viewer may not open gets `card: null`, like an unhydratable
        // target; its card is never built. The row itself stays: it is the
        // viewer's own follow and carries the follow_id they unwatch with.
        $grouped['member_ids'] = self::viewableMembers($grouped['member_ids']);

        // A SECRET page the viewer may not see has no row here at all
        // (getWatching()), so no page target needs the same check.

        if ($grouped['member_ids'] === [] && $grouped['page_ids'] === []) {
            // Nothing hydratable on this page — still emit `card: null`
            // on every row so the shape is uniform.
            return self::attachBuiltCards($items, $grouped, [], []);
        }

        $cardView = \BCC\Trust\Core\Plugin::instance()->cardViewService();

        /** @var array<int, array<string, mixed>> $memberCards */
        $memberCards = [];
        if ($grouped['member_ids'] !== []) {
            $memberBundle = MemberCardPrefetcher::primeFor($grouped['member_ids'], $viewerId);
            foreach ($grouped['member_ids'] as $memberId) {
                $card = $cardView->getMemberCardForList($memberId, $viewerId, $memberBundle);
                if ($card !== null) {
                    $memberCards[$memberId] = $card;
                }
            }
        }

        /** @var array<string, array<string, mixed>> $pageCards */
        $pageCards = [];
        if ($grouped['page_ids'] !== []) {
            // Dedupe (kind, page_id) pairs — two rows watching the same
            // page build the card once.
            /** @var array<string, array{kind: string, page_id: int}> $uniqueTargets */
            $uniqueTargets = [];
            foreach ($grouped['page_targets'] as $target) {
                $uniqueTargets[self::pageCardKey($target['kind'], $target['page_id'])] = $target;
            }

            $pageBundle = PageCardPrefetcher::primeFor($grouped['page_ids'], $viewerId);
            foreach ($uniqueTargets as $key => $target) {
                // getPageCardForList's internal _bcc_page_type check
                // returns null on a kind/page mismatch — the null card
                // for an unhydratable row falls out for free.
                $card = $cardView->getPageCardForList(
                    $target['kind'],
                    $target['page_id'],
                    $viewerId,
                    $pageBundle
                );
                if ($card !== null) {
                    $pageCards[$key] = $card;
                }
            }
        }

        return self::attachBuiltCards($items, $grouped, $memberCards, $pageCards);
    }

    /**
     * Of $memberIds, the members the current viewer may open (§F-02), in
     * order. One profile-gate verdict each (ProfileAccess::canViewProfile:
     * the profile ladder + F-182 suspension, owner and admin exemptions),
     * at most HYDRATED_MAX_PAGE_SIZE of them.
     *
     * `hide_from_search` is NOT applied: it hides a member from search and
     * the directory, and the viewer's own watchlist is neither (the same
     * rule as the attestation roster).
     *
     * ⚠ Current viewer only, like the gate: getWatching is only called for
     * the signed-in viewer's own list.
     *
     * @param list<int> $memberIds
     * @return list<int>
     */
    private static function viewableMembers(array $memberIds): array
    {
        return array_values(array_filter(
            $memberIds,
            static fn (int $id): bool => ProfileAccess::canViewProfile($id)
        ));
    }

    /**
     * The row of a followed MEMBER. That they run a page, and which, is not
     * part of it.
     *
     * @param WatchingItemRow $row
     * @return array{
     *   follow_id: int,
     *   follow_source: string,
     *   card_kind: string,
     *   is_resolved: bool,
     *   card_id: int,
     *   card_handle: string,
     *   card_slug: string|null,
     *   page_id: int|null,
     *   reputation_tier_at_watch: string|null,
     *   reputation_tier_label_at_watch: string|null,
     *   batch_id: string|null,
     *   watched_at: string|null,
     *   is_legacy: bool,
     *   links: array{card: string},
     *   actions: array{view: array{method: string, href: string, idempotent: bool, requires_auth: bool}}
     * }
     */
    private static function buildItem(object $row): array
    {
        // Handle resolution: bcc_handle preferred (per §B6); the
        // PublicIdentity fallback never exposes user_login.
        $handle = \BCC\Trust\Core\Support\PublicIdentity::handle((int) $row->card_user_id, $row->card_handle);

        $watchedAt = $row->watched_at !== null && $row->watched_at !== ''
            ? self::toIso8601($row->watched_at)
            : null;

        // ────────────────────────────────────────────────────────────
        //  is_legacy contract (LOCKED — do not violate in UI/feed):
        //
        //    true  → no bcc_watch_meta sidecar row exists for this
        //            follow. The follow pre-dates the V1 watch pipeline
        //            OR was created via PeepSo's native UI. There is
        //            no real watched_at timestamp.
        //
        //  Legacy items MUST NOT be surfaced as "recent watches" in any
        //  UI or feed. They are historical follows with no real watch
        //  moment; treating them as recent activity falsifies history.
        // ────────────────────────────────────────────────────────────
        $isLegacy = $watchedAt === null;

        $cardLink   = CardUrlMap::frontendUrl('member', $handle);
        $cardApiUrl = CardUrlMap::cardApiUrl('member', $handle);

        // ────────────────────────────────────────────────────────────
        //  Renderable invariant (LOCKED): every watch item MUST carry
        //  enough to render a card link + fetch the card view-model:
        //    - card_kind     (always set, even at the 'member' default)
        //    - card_id + card_handle (both populated below)
        //    - links.card    (frontend route)
        //    - actions.view  (API endpoint with method/href + meta)
        //  Do not introduce a code path that elides any of these.
        //
        //  card_id semantics (LOCKED): the followee's user_id. The
        //  frontend uses card_id as a stable React key.
        // ────────────────────────────────────────────────────────────
        // bcc_watch_meta.tier_at_watch stores REPUTATION tier values
        // (risky/caution/neutral/trusted/elite) as of v1.57 — it previously
        // stored the retired card rarity slugs, and `watch_tier_vocabulary_v1`
        // rewrote the historical rows. Emitted under the
        // reputation_tier_at_watch field name; the label is pre-rendered
        // per §A2.
        $tierAtWatch      = $row->tier_at_watch;
        $tierLabelAtWatch = $tierAtWatch !== null && $tierAtWatch !== ''
            ? ReputationTierMap::toReputationTierLabel((string) $tierAtWatch)
            : null;

        return [
            'follow_id'           => (int) $row->follow_id,
            // follow_source tells a followed member (the PeepSo
            // user→user graph, 'peepso') from a watched page ('page'). The frontend echoes
            // it back on DELETE /me/watching/{id} so the server routes
            // the unwatch to the right table without an ID collision.
            'follow_source'       => 'peepso',
            'card_kind'           => 'member',
            // "Resolved to a page", which a member's row never is.
            'is_resolved'         => false,
            'card_id'             => (int) $row->card_user_id,
            'card_handle'         => $handle,
            'card_slug'           => null,
            'page_id'             => null,
            'reputation_tier_at_watch'       => $tierAtWatch,
            'reputation_tier_label_at_watch' => $tierLabelAtWatch,
            'batch_id'            => $row->batch_id,
            'watched_at'          => $watchedAt,
            'is_legacy'           => $isLegacy,
            'links' => [
                'card' => $cardLink,
            ],
            'actions' => [
                'view' => [
                    'method'        => 'GET',
                    'href'          => $cardApiUrl,
                    // /cards/:kind/:id is GET + anonymous-OK per
                    // CardsEndpoint, so the read action is safe to
                    // retry and doesn't require auth.
                    'idempotent'    => true,
                    'requires_auth' => false,
                ],
            ],
        ];
    }

    /**
     * The row of a watched PAGE, from its `bcc_page_follows` row and the
     * page itself. The same fields as `buildItem`. Nothing in it names the
     * person who runs the page.
     *
     * @param object{
     *     id: numeric-string,
     *     user_id: numeric-string,
     *     page_id: numeric-string,
     *     card_kind: string,
     *     tier_at_watch: string|null,
     *     created_at: string
     * } $row
     * @return array{
     *   follow_id: int,
     *   follow_source: string,
     *   card_kind: string,
     *   is_resolved: bool,
     *   card_id: int,
     *   card_handle: string,
     *   card_slug: string|null,
     *   page_id: int|null,
     *   reputation_tier_at_watch: string|null,
     *   reputation_tier_label_at_watch: string|null,
     *   batch_id: string|null,
     *   watched_at: string|null,
     *   is_legacy: bool,
     *   links: array{card: string},
     *   actions: array{view: array{method: string, href: string, idempotent: bool, requires_auth: bool}}
     * }
     */
    private static function buildItemFromPageFollow(object $row, \WP_Post $page): array
    {
        $cardKind = (string) $row->card_kind;
        $slug     = $page->post_name !== '' ? $page->post_name : null;
        $pageId   = (int) $page->ID;

        $cardLink   = CardUrlMap::frontendUrl($cardKind, $slug ?? '');
        $cardApiUrl = CardUrlMap::cardApiUrl($cardKind, $slug ?? '');

        $tierAtWatch = $row->tier_at_watch;
        $tierLabel   = $tierAtWatch !== null && $tierAtWatch !== '' ? ReputationTierMap::toReputationTierLabel((string) $tierAtWatch) : null;

        $createdAt = self::toIso8601($row->created_at);

        return [
            // The id here is the bcc_page_follows row id — disambiguated
            // from peepso follow IDs by the follow_source field below.
            // Server uses both (id + source) to route DELETE.
            'follow_id'           => (int) $row->id,
            'follow_source'       => 'page',
            'card_kind'           => $cardKind,
            'is_resolved'         => true,
            // For page-follows, card_id is the page's wp_post ID so the
            // frontend's "{kind}-{id}" lookup against the cards-list
            // response (where Card.id is the wp_post ID) matches the
            // same key. Members never go through this code path.
            'card_id'             => $pageId,
            'card_handle'         => $slug ?? (string) $pageId,
            'card_slug'           => $slug,
            'page_id'             => $pageId,
            'reputation_tier_at_watch'       => $tierAtWatch,
            'reputation_tier_label_at_watch' => $tierLabel,
            'batch_id'            => null,
            'watched_at'          => $createdAt !== '' ? $createdAt : null,
            // Page-follows are always a real watch moment — never legacy
            // (legacy means "PeepSo follow with no BCC watch record").
            'is_legacy'          => false,
            'links' => [
                'card' => $cardLink,
            ],
            'actions' => [
                'view' => [
                    'method'        => 'GET',
                    'href'          => $cardApiUrl,
                    'idempotent'    => true,
                    'requires_auth' => false,
                ],
            ],
        ];
    }

    /**
     * Watch a page, and only the page: nobody is followed, whoever runs it.
     * Idempotent — a second watch answers 'already_watching' and does NOT
     * re-fire `bcc_card_watched`.
     *
     * @return array{
     *   status: 'watched'|'already_watching',
     *   item: array<string, mixed>
     * }|array{error: string, message: string}
     */
    private function watchPage(int $viewerId, string $targetKind, int $targetId): array
    {
        // A SECRET page the viewer may not see answers exactly as a missing
        // page does, before anything is written or anyone is belled.
        $page = PageAccess::viewerMaySeeId($targetId, $viewerId)
            ? ViewerWatchResolver::watchablePage($targetId)
            : null;
        if ($page === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Target not found.'];
        }

        $ownerId = (int) $page->post_author;
        if ($ownerId > 0) {
            $refusal = self::refusalBetween($viewerId, $ownerId);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $tierAtWatch = $this->resolveTierForPage($targetId);

        $result = $this->pageFollowRepo->insertOrFind($viewerId, $targetId, $targetKind, $tierAtWatch);
        if ($result['id'] === 0) {
            return ['error' => 'bcc_internal_error', 'message' => 'Failed to record follow.'];
        }

        if ($result['inserted']) {
            // Canonical watch event — subscribers attach here.
            do_action('bcc_card_watched', $viewerId, $result['id'], $targetKind, $targetId);
            PageReadModelSync::markDirty($targetId);
        }

        $row = $this->pageFollowRepo->findById($result['id']);
        if ($row === null) {
            return ['error' => 'bcc_internal_error', 'message' => 'Watch recorded but item not retrievable.'];
        }

        return [
            'status' => $result['inserted'] ? 'watched' : 'already_watching',
            'item'   => self::buildItemFromPageFollow($row, $page),
        ];
    }

    /**
     * A page's current read-model reputation tier, for
     * tier_at_watch. Returns null when the read-model row hasn't projected
     * yet — same null semantics buildItem already handles.
     *
     * Since v1.57 this is a pass-through rather than a mapping: the column
     * stores the reputation tier directly.
     */
    private function resolveTierForPage(int $pageId): ?string
    {
        $tier = \BCC\Trust\Core\Plugin::instance()
            ->pageReadModelRepository()
            ->getReputationTier($pageId);

        if ($tier === null || $tier === '') {
            return null;
        }
        return $tier;
    }

    private static function toIso8601(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return '';
        }
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    // ──────────────────────────────────────────────────────────────────
    // Mutations (watch / unwatch). A member goes through
    // PeepSoFollowWriter, a page through bcc_page_follows. NO batching here (the §C3 10-minute
    // rolling-window aggregator owns that, see WatchBatchAggregator).
    //
    // ──────────────────────────────────────────────────────────────────

    /**
     * Watch a card (add it to the viewer's watchlist).
     *
     * A page is watched as a page ({@see watchPage()}). A member, per §C2:
     * watching = creating a peepso_user_followers row + writing a
     * bcc_watch_meta sidecar. The follow itself is the source of truth;
     * bcc_watch_meta carries the BCC-specific extras (tier_at_watch,
     * batch_id, watched_at).
     *
     * Idempotent: if the viewer is already following the resolved
     * target, returns the existing item with status='already_watching'
     * and does NOT re-fire the bcc_card_watched event or rewrite
     * tier_at_watch (preserves historical record of the original watch).
     *
     * @return array{
     *   status: 'watched'|'already_watching',
     *   item: array<string, mixed>
     * }|array{error: string, message: string}
     */
    public function watch(int $viewerId, string $targetKind, int $targetId): array
    {
        if (!in_array($targetKind, self::VALID_TARGET_KINDS, true)) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Invalid target_kind.'];
        }
        if ($viewerId <= 0 || $targetId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'viewer and target_id are required.'];
        }

        if ($targetKind !== 'member') {
            return $this->watchPage($viewerId, $targetKind, $targetId);
        }

        $user = get_userdata($targetId);
        if ($user === false) {
            return ['error' => 'bcc_not_found', 'message' => 'Target not found.'];
        }
        $followeeId = (int) $user->ID;

        $refusal = self::refusalBetween($viewerId, $followeeId);
        if ($refusal !== null) {
            return $refusal;
        }

        $followId = PeepSoFollowWriter::follow($viewerId, $followeeId);
        if ($followId === 0) {
            return ['error' => 'bcc_internal_error', 'message' => 'Failed to record follow.'];
        }

        $existingMeta = $this->watchMetaRepo->find($followId);
        $alreadyWatching = $existingMeta !== null;

        if (!$alreadyWatching) {
            // First-time watch: write the sidecar with the followee's
            // current reputation_tier preserved (v1.57 — the column used to
            // hold the retired card rarity slug, which lost `risky` entirely).
            $tierAtWatch = $this->resolveTierForUser($followeeId);
            $this->watchMetaRepo->insert($followId, $tierAtWatch, null /* batch_id — owned by WatchBatchAggregator */);
            // Canonical watch event — subscribers attach here.
            do_action('bcc_card_watched', $viewerId, $followId, $targetKind, $targetId);
        }

        $row = $this->watchingRepo->findItemByFollowId($viewerId, $followId);
        if ($row === null) {
            // Should not happen: we just inserted the follow + meta.
            // If it does, the writer failed and surfacing the row
            // wouldn't help anyway — return an honest error.
            return ['error' => 'bcc_internal_error', 'message' => 'Watch recorded but item not retrievable.'];
        }

        return [
            'status' => $alreadyWatching ? 'already_watching' : 'watched',
            'item'   => self::buildItem($row),
        ];
    }

    /**
     * Unwatch (remove a card from the viewer's watchlist).
     *
     * Sets uf_follow=0 on the existing PeepSo row (preserves uf_id
     * for audit) and DELETEs the bcc_watch_meta sidecar (per §C2 cascade).
     *
     * Returns success only when the viewer actually owned the follow
     * — cross-user unwatch attempts get 'bcc_not_found' to avoid
     * leaking ownership info.
     *
     * @return array{status: 'unwatched', follow_id: int}|array{error: string, message: string}
     */
    public function unwatch(int $viewerId, int $followId, string $source = 'peepso'): array
    {
        if ($viewerId <= 0 || $followId <= 0) {
            return ['error' => 'bcc_invalid_request', 'message' => 'follow_id is required.'];
        }

        // Source = 'page' → look up + delete in the page-follow table.
        // The IDs in bcc_page_follows are auto-increment and overlap with
        // PeepSo follow IDs, so the discriminator is load-bearing — we
        // can't deduce the table from the id alone.
        if ($source === 'page') {
            $row = $this->pageFollowRepo->findById($followId);
            if ($row === null || (int) $row->user_id !== $viewerId) {
                return ['error' => 'bcc_not_found', 'message' => 'Follow not found in your watchlist.'];
            }
            $deleted = $this->pageFollowRepo->deleteById($followId);
            if ($deleted === false || $deleted === 0) {
                return ['error' => 'bcc_internal_error', 'message' => 'Failed to remove follow.'];
            }
            PageReadModelSync::markDirty((int) $row->page_id);

            return ['status' => 'unwatched', 'follow_id' => $followId];
        }

        // Default path — PeepSo user→user unfollow.
        $followeeId = $this->watchingRepo->getFolloweeForOwner($viewerId, $followId);
        if ($followeeId === 0) {
            return ['error' => 'bcc_not_found', 'message' => 'Follow not found in your watchlist.'];
        }

        $unfollowed = PeepSoFollowWriter::unfollow($viewerId, $followeeId);
        if (!$unfollowed) {
            return ['error' => 'bcc_internal_error', 'message' => 'Failed to remove follow.'];
        }

        // §C2 cascade: bcc_watch_meta does not outlive its follow.
        $this->watchMetaRepo->delete($followId);

        return ['status' => 'unwatched', 'follow_id' => $followId];
    }

    /**
     * F-29 (user decision): a block removes follows in BOTH directions, the
     * blocker's of the blocked user and the blocked user's of the blocker,
     * each with its bcc_watch_meta sidecar, exactly as unwatch() does. So it
     * does with the watches of a page the other one runs.
     * Unblocking restores nothing.
     *
     * Idempotent: a direction with no follow, or one already unfollowed, is
     * a no-op. Returns how many follows were removed.
     *
     * Never throws for one direction's failure, and never fails the block:
     * a follow read that did not run, or an unfollow that did not happen,
     * is logged with both user ids and the other direction still runs. A
     * failed unfollow keeps its sidecar (the follow is still there), as
     * unwatch() does.
     */
    public function severFollowsBetween(int $userA, int $userB): int
    {
        if ($userA <= 0 || $userB <= 0 || $userA === $userB) {
            return 0;
        }

        $removed = 0;
        foreach ([[$userA, $userB], [$userB, $userA]] as [$active, $passive]) {
            try {
                $followId = $this->watchingRepo->findFollowIdForPair($active, $passive);
            } catch (RepositoryReadFailure $e) {
                \BCC\Core\Log\Logger::error('[bcc-trust] block: follow read failed, this direction was NOT removed', [
                    'active_user_id'  => $active,
                    'passive_user_id' => $passive,
                    'error'           => $e->getMessage(),
                ]);
                continue;
            }
            if ($followId <= 0) {
                continue;
            }
            if (!PeepSoFollowWriter::unfollow($active, $passive)) {
                \BCC\Core\Log\Logger::error('[bcc-trust] block: unfollow failed, this direction was NOT removed', [
                    'active_user_id'  => $active,
                    'passive_user_id' => $passive,
                    'follow_id'       => $followId,
                ]);
                continue;
            }
            $removed++;
            // §C2 cascade: bcc_watch_meta does not outlive its follow.
            $this->watchMetaRepo->delete($followId);
        }

        return $removed + $this->endWatchesOfPagesOf($userA, $userB) + $this->endWatchesOfPagesOf($userB, $userA);
    }

    /**
     * The block's other half: `$watcherId` stops watching the pages that
     * `$ownerId` runs. Like the follows, a failure is logged and never fails
     * the block. One batch (PageFollowRepository::DELETE_BATCH) covers it:
     * more would take one member watching over 200 pages of one owner.
     */
    private function endWatchesOfPagesOf(int $watcherId, int $ownerId): int
    {
        try {
            $pages = $this->pageFollowRepo->findRowsOnPagesOf($watcherId, $ownerId);
        } catch (RepositoryReadFailure) {
            $pages = null;
        }
        $deleted = $pages === null ? false : $this->pageFollowRepo->deleteByIds(array_keys($pages));
        if ($pages === null || $deleted === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] block: the watches of the other\'s pages were NOT removed', [
                'watcher_id' => $watcherId,
                'owner_id'   => $ownerId,
            ]);

            return 0;
        }
        array_map(PageReadModelSync::markDirty(...), array_unique($pages));

        return $deleted;
    }

    /**
     * Why `$viewerId` may not watch this member, or a page this member runs;
     * null when they may.
     *
     * F-29: a block in EITHER direction prevents it. bcc-core's
     * PeepSoFollowWriter::follow() enforces the same rule for every follow;
     * it is asked here as well so the viewer gets a clear, generic refusal
     * (it does not say who blocked whom) instead of an internal error, and
     * because a page watch has no other check. An unreadable block state is
     * not a refusal: nothing is written, and it is the existing failure.
     *
     * @return array{error: string, message: string}|null
     */
    private static function refusalBetween(int $viewerId, int $memberId): ?array
    {
        if ($memberId === $viewerId) {
            return ['error' => 'bcc_invalid_request', 'message' => 'You cannot watch yourself.'];
        }

        return match (PeepSoBlockRepository::isMutuallyBlockedOrUnknown($viewerId, $memberId)) {
            false => null,
            true  => ['error' => 'bcc_forbidden', 'message' => "You can't watch this account."],
            null  => ['error' => 'bcc_internal_error', 'message' => 'Failed to record follow.'],
        };
    }

    /**
     * The followee's current reputation tier, snapshotted at watch time.
     *
     * Was a reputation_tier → card_tier mapping until v1.57, which meant a
     * risky followee snapshotted as NULL and their watch tile rendered with
     * no tier at all. All five tiers now round-trip.
     */
    private function resolveTierForUser(int $userId): string
    {
        return $this->reputationRepo->getTier($userId);
    }
}
