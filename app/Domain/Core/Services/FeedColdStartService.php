<?php
/**
 * Cold-start bridge surface — civic map, not a recommendation engine.
 *
 * This service composes three blocks (halls + recent operators + hot
 * posts) for the home-feed empty state. It exists so a cold-start
 * viewer sees "the room is still here," NOT to maximize engagement.
 *
 * Load-bearing rules (changing any of these silently destroys the
 * surface):
 *
 *   - ORDER BY last_activity_at DESC. Never by trust score, reputation,
 *     follower count, review volume, engagement count, or any other
 *     ranking metric. Recency is the only honest order.
 *
 *   - Bounded: 3 halls, 4 operators, 2 hot posts. No pagination,
 *     no "load more." This is a bridge surface, not a browser.
 *
 *   - Stable-random operator selection seeded by (viewer_user_id, date).
 *     Rotates daily so the same 4 operators don't accumulate gravity
 *     across thousands of cold-start sessions.
 *
 *   - Server-rendered `recent_action` text uses ONLY the feed-kind
 *     verb allowlist (REVIEWED, POSTED, WATCHED, VOUCHED, DISPUTED,
 *     DROPPED, RELEASED). No "Has been active" or "Recently engaged" —
 *     present-continuous phrasings imply ongoing demand on the viewer.
 *
 *   - Auth-permissive. Anon viewers see the same panel shape (without
 *     chain-alignment personalization). Forces civic-by-construction.
 *
 *   - If the operators block ever ranks, personalizes, or grows: RETIRE
 *     IT BEFORE THE OTHER TWO. It is the highest-drift-risk block.
 *
 * Deliberately NOT tracked (do not add analytics here):
 *   - Click-through rate on any block.
 *   - Time-spent on DiscoverPanel.
 *   - Per-operator surfacing count.
 *   - "Discover → Follow" conversion (and don't add a Follow button).
 *   - A/B test infrastructure for layout variants.
 *   - Per-block "performance" comparison.
 *
 * Operational telemetry that IS allowed: response latency, error rate,
 * all-three-empty alarm signal.
 *
 * @package BCC\Trust\Core\Services
 * @since   V1 (2026-05, Sprint 3 cold-start)
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Repositories\UserSyncRepository;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\Mentions\MentionPolicy;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Onchain\Repositories\ChainRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedColdStartService
{
    /** Bounded counts — see class doctype. Do NOT widen. */
    private const HALLS_LIMIT           = 3;
    private const OPERATORS_LIMIT       = 4;
    private const OPERATORS_CANDIDATES  = 12; // wider pool for stable-random shuffle
    private const OPERATORS_WINDOW_DAYS = 7;
    private const HOT_POSTS_LIMIT       = 2;

    /**
     * Verb allowlist by feed module-id (peepso_activities.act_module_id).
     * Mapping mirrors {@see \BCC\Core\Feed\FeedItemNormalizer::MODULE_TO_KIND}
     * but in PAST TENSE so the wire text is never present-continuous.
     *
     * Modules outside this list resolve to the fall-back "Recently on
     * the floor." — DO NOT add a generic "is active" mapping. The whole
     * point of the allowlist is to refuse phrasings that imply demand
     * on the viewer.
     */
    private const VERB_BY_MODULE = [
        '1'          => 'POSTED a status',
        '4'          => 'POSTED a photo',
        'status'     => 'POSTED a status',
        'review'     => 'REVIEWED a card',
        'dispute'    => 'SIGNED a dispute',
        'signal'     => 'WATCHED a card',
        'watch_batch' => 'WATCHED cards',
        'page_claim' => 'VOUCHED for a page',
        'project'    => 'DROPPED a release',
        'nft'        => 'RELEASED a piece',
        'blog'       => 'POSTED a blog excerpt',
        // §4.32.8 — module 205. Without an entry here an announcement fell
        // through to FALLBACK_RECENT_ACTION ('Recently on the floor.'), which
        // is not wrong but says nothing. Both spellings are listed because
        // this map is keyed by numeric id for PeepSo-native modules and by
        // name for BCC modules, and the announcement path can present either.
        //
        // ⚠ §2.7 / §J.5 cadence-pressure policy: this is a PAST-TENSE
        // statement of what happened, never a nudge. It must not acquire a
        // second clause about what the reader should do next.
        '205'          => 'POSTED an announcement',
        'announcement' => 'POSTED an announcement',
    ];

    private const FALLBACK_RECENT_ACTION = 'Recently on the floor.';

    private UserViewService $userViewService;
    private FeedRankingService $feedRankingService;

    public function __construct(
        UserViewService $userViewService,
        FeedRankingService $feedRankingService
    ) {
        $this->userViewService    = $userViewService;
        $this->feedRankingService = $feedRankingService;
    }

    /**
     * Compose the three-block cold-start payload for a viewer.
     *
     * `$viewerId === null` (or 0) → anon caller. The Halls block is NOT
     * filtered by chain alignment (no usermeta to read); operators
     * block stable-random seed uses the date alone, so all anon viewers
     * see the same 4 operators on a given UTC day.
     *
     * @return array{
     *   halls: list<array{slug:string,name:string,chain_slug:?string,member_count:int}>,
     *   recent_operators: list<array{handle:string,display_name:string,avatar_url:string,reputation_tier:string,reputation_tier_label:string,rank_label:string|null,recent_action:string,link:string}>,
     *   hot_posts: list<array<string, mixed>>
     * }
     */
    public function getColdStart(?int $viewerId): array
    {
        $viewerIdInt = ($viewerId !== null && $viewerId > 0) ? $viewerId : 0;

        return [
            'halls'            => $this->composeHalls($viewerIdInt),
            'recent_operators' => $this->composeOperators($viewerIdInt),
            'hot_posts'        => $this->composeHotPosts($viewerIdInt),
        ];
    }

    /**
     * Halls block — 3 entries.
     *
     * Chain-alignment: when the viewer has `bcc_home_chain` usermeta set
     * (written by OnboardingEndpoint on the §B4 wizard), the Halls for that
     * chain come first, and topic Halls (post_title ASC) fill what is left,
     * so a viewer with a home chain is never shown chain Halls only. Anon
     * viewers and authed-without-chain see the default order (post_title
     * ASC across every Hall, matching /halls). A topic Hall has no chain,
     * so its `chain_slug` is null.
     *
     * Returns < 3 entries gracefully (the FE collapses missing entries).
     *
     * @return list<array{slug:string,name:string,chain_slug:?string,member_count:int}>
     */
    private function composeHalls(int $viewerId): array
    {
        // Resolve the viewer's home-chain slug to a numeric chain id for
        // the meta-based Hall filter. An unknown/absent slug → null → the
        // default (all-chains) Hall ordering.
        $chainSlug = $this->resolveHomeChain($viewerId);
        $chainId   = $chainSlug !== null ? ChainRepository::resolveIdAnyState($chainSlug) : null;

        $rows = self::hallRows($chainId, self::HALLS_LIMIT);

        $groupIds   = array_map(static fn($r) => (int) $r->id, $rows);
        $chainByGroup = $groupIds === [] ? [] : ChainRepository::resolveSlugsForGroups($groupIds);

        $out = [];
        foreach ($rows as $row) {
            // Chain slug comes from the Hall's `_bcc_chain_tag` meta via
            // ChainRepository — the canonical source, shared with /halls,
            // so the cold-start surface and directory can never diverge.
            $out[] = [
                'slug'         => (string) $row->post_name,
                'name'         => (string) $row->post_title,
                'chain_slug'   => $chainByGroup[(int) $row->id] ?? null,
                'member_count' => (int) $row->member_count,
            ];
        }
        return $out;
    }

    /**
     * The cold-start Hall rows: with a home chain, that chain's Halls, then
     * topic Halls (post_title ASC) for what is left; without one, the first
     * Halls by title. A topic Hall has no chain, so it never repeats a chain
     * Hall above it.
     *
     * @return list<object{id: numeric-string, post_name: string, post_title: string, member_count: numeric-string}>
     */
    public static function hallRows(?int $chainId, int $limit): array
    {
        $rows = PeepSoGroupRepository::listHalls($chainId, 0, $limit);
        if ($chainId === null || count($rows) >= $limit) {
            return $rows;
        }

        return [...$rows, ...PeepSoGroupRepository::listHalls(
            null,
            0,
            $limit - count($rows),
            '',
            PeepSoGroupRepository::HALL_KIND_TOPIC
        )];
    }

    /**
     * Resolve the viewer's home chain from wp_usermeta.bcc_home_chain.
     * Returns null for anon, missing meta, or non-string values.
     */
    private function resolveHomeChain(int $viewerId): ?string
    {
        if ($viewerId <= 0) {
            return null;
        }
        $value = get_user_meta($viewerId, 'bcc_home_chain', true);
        if (!is_string($value) || $value === '') {
            return null;
        }
        return $value;
    }

    /**
     * Operators block — 4 entries, stable-randomized within a 12-wide
     * candidate pool of the most-recently-active users (last 7 days,
     * ORDER BY usr_last_activity DESC).
     *
     * Stable-random seed: hash('sha256', viewerId|YYYY-MM-DD). Same
     * viewer + same UTC day → same ordering. Next UTC day → different
     * ordering. Anon viewers share the per-day seed (viewerId=0 is the
     * constant input for that branch).
     *
     * @return list<array{handle:string,display_name:string,avatar_url:string,reputation_tier:string,reputation_tier_label:string,rank_label:string|null,recent_action:string,link:string}>
     */
    private function composeOperators(int $viewerId): array
    {
        // F-78: only candidates this viewer may see; see the helper.
        $candidateIds = $this->visibleOperatorCandidates($viewerId);
        if ($candidateIds === []) {
            return [];
        }

        $shuffled = self::stableShuffle($candidateIds, $viewerId);
        $selected = array_slice($shuffled, 0, self::OPERATORS_LIMIT);

        // Reuse the SAME prefetch bundle UsersEndpoint::members uses, so
        // operator hydration stays N+1-free and the row shape is
        // identical to the /members directory rows. Keep the bundle
        // narrow — we drop the visualizations the cold-start panel
        // doesn't render (verifications, owned_pages_by_type, etc.)
        // BUT the UserViewService::getSummary contract reads ALL keys
        // optionally — missing prefetch keys fall through to per-user
        // queries. To stay strictly N+1-free for the 4 rows we DO render
        // we include the full bundle. The 4-row scale makes the cost
        // trivial vs. the simpler reasoning.
        $prefetched = self::buildOperatorPrefetch($selected, $viewerId);

        $out = [];
        foreach ($selected as $userId) {
            $summary = $this->userViewService->getSummary($userId, $viewerId, $prefetched);
            if ($summary === null) {
                continue;
            }
            $out[] = self::projectOperatorRow($summary, self::resolveRecentAction($userId));
        }
        return $out;
    }

    /**
     * The operator candidates this viewer may see (F-78).
     *
     * Candidate selection is recency only (see the repository), so it
     * includes banned and unvalidated accounts, private profiles and anyone
     * blocked either way with the viewer, and nothing downstream removed
     * them. They go through the SAME privacy gate as the members directory
     * and @-mention search (PeepSoUserSearch, via MentionPolicy):
     * banned/unvalidated roles, private profiles, bidirectional blocks,
     * hidden-from-listing, discovery opt-out. This runs BEFORE the shuffle,
     * so ordering never encodes who was removed. No PeepSo → no gate →
     * nobody (fail closed).
     *
     * @return list<int>
     */
    private function visibleOperatorCandidates(int $viewerId): array
    {
        $candidateIds = UserSyncRepository::getRecentlyActiveUserIds(
            self::OPERATORS_WINDOW_DAYS,
            self::OPERATORS_CANDIDATES,
            $viewerId // excludes self when > 0; no-op when 0 (anon)
        );
        if ($candidateIds === []) {
            return [];
        }
        return MentionPolicy::filterMentionable($viewerId, $candidateIds);
    }

    /**
     * Project the rich UserViewService::getSummary() row down to the
     * cold-start operator wire shape. Server-resolves every visible
     * field (§A2) — the frontend renders the strings verbatim.
     *
     * @param array<string, mixed> $summary
     * @return array{handle:string,display_name:string,avatar_url:string,reputation_tier:string,reputation_tier_label:string,rank_label:string|null,recent_action:string,link:string}
     */
    private static function projectOperatorRow(array $summary, string $recentAction): array
    {
        $handle = is_string($summary['handle'] ?? null) ? (string) $summary['handle'] : '';
        return [
            'handle'        => $handle,
            'display_name'  => is_string($summary['display_name'] ?? null)
                ? (string) $summary['display_name']
                : '',
            'avatar_url'    => is_string($summary['avatar_url'] ?? null)
                ? (string) $summary['avatar_url']
                : '',
            'reputation_tier' => isset($summary['reputation_tier']) && is_string($summary['reputation_tier'])
                ? (string) $summary['reputation_tier']
                : 'neutral',
            'reputation_tier_label' => isset($summary['reputation_tier_label']) && is_string($summary['reputation_tier_label'])
                ? (string) $summary['reputation_tier_label']
                : ReputationTierMap::toReputationTierLabel('neutral'),
            // Nullable since the Rank redesign Phase 5 cutover — New
            // Members carry no rank chip on the operator row.
            'rank_label'    => is_string($summary['rank_label'] ?? null)
                ? (string) $summary['rank_label']
                : null,
            'recent_action' => $recentAction,
            'link'          => $handle !== '' ? '/u/' . $handle : '/',
        ];
    }

    /**
     * Resolve the past-tense `recent_action` line for a user from their
     * single most recent feed-emitting activity row.
     *
     * Locked vocabulary — see {@see VERB_BY_MODULE}. When the user has
     * no qualifying recent activity (their last-seen was a non-feed
     * event — e.g. a profile view), we surface
     * {@see FALLBACK_RECENT_ACTION}. We DO NOT invent a verb.
     *
     * §11 reuse: PeepSoActivityRepository::getActivities is the
     * canonical seam for "activities by author" — same one
     * ActivityFeedService uses for the `following` scope.
     */
    private static function resolveRecentAction(int $userId): string
    {
        if ($userId <= 0) {
            return self::FALLBACK_RECENT_ACTION;
        }

        // F-275: a read that did not run THROWS ActivityReadFailedException
        // rather than answering [], which would put the fallback line on a
        // member as if they had posted nothing. FeedColdStartEndpoint turns
        // it into 503 bcc_unavailable, as it does for the hot-posts block.
        //
        // ⚠ The flag is the 20th parameter and is passed POSITIONALLY, so
        // every default before it is spelled out. A bcc-core that predates
        // the flag ignores an extra positional argument; a named
        // `throwOnReadFailure:` would be a fatal "unknown named parameter".
        // Every value below is that parameter's own default.
        $rows = PeepSoActivityRepository::getActivities(
            [$userId],
            null,    // moduleIds: any module
            null,    // cursorTime
            null,    // cursorActId
            1,       // limit: the single most-recent row
            null,    // excludedAuthorIds
            null,    // excludedActIds
            null,    // onlyForGroupId
            null,    // excludedGroupIds
            null,    // groupVisibilityIn
            null,    // hashtag
            null,    // hallFeed
            null,    // onlyForPageId
            null,    // restrictedGroupIds
            null,    // groupGateMode
            null,    // viewerMemberGroupIds
            0,       // viewerId
            null,    // viewerFriendIds
            false,   // enforcePostVisibility
            true     // throwOnReadFailure
        );
        if ($rows === []) {
            return self::FALLBACK_RECENT_ACTION;
        }

        $row    = $rows[0];
        $module = (string) ($row->act_module_id ?? '');

        return self::VERB_BY_MODULE[$module] ?? self::FALLBACK_RECENT_ACTION;
    }

    /**
     * Deterministic shuffle of `$ids` seeded by `(viewerId, UTC date)`.
     *
     * Idiom is intentionally inline (per the brief's "no premature
     * utility extraction" rule). The only other place a deterministic
     * hash appears in this codebase is WatchBatchAggregator's batch_id
     * generator, where the inputs and entropy budget are different
     * enough that a shared helper would couple two unrelated concerns.
     *
     * Algorithm: deterministic Fisher–Yates using per-position bytes
     * from a SHA-256 stream over the seed + position counter. This
     * avoids any reliance on PHP's `mt_srand` (which is process-global
     * state and gets clobbered by other code running in the same
     * request).
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private static function stableShuffle(array $ids, int $viewerId): array
    {
        $count = count($ids);
        if ($count <= 1) {
            return $ids;
        }

        $seedInput = $viewerId . '|' . gmdate('Y-m-d');

        $arr = $ids;
        for ($i = $count - 1; $i > 0; $i--) {
            // 4 bytes of entropy per swap is more than enough for
            // candidate pools of size <= 100 (well below the cap on
            // UserSyncRepository::getRecentlyActiveUserIds).
            $hash = hash('sha256', $seedInput . '|' . $i, true);
            /** @var array{1: int} $bytes */
            $bytes = unpack('N', substr($hash, 0, 4));
            $rand  = $bytes[1];
            $j     = $rand % ($i + 1);

            $tmp     = $arr[$i];
            $arr[$i] = $arr[$j];
            $arr[$j] = $tmp;
        }
        // array_values to satisfy `list<int>` — swaps preserve density
        // but PHPStan reads the indexed writes as a possibly-sparse map.
        return array_values($arr);
    }

    /**
     * Build the §11-reused prefetch bundle for operator hydration. Same
     * shape UsersEndpoint::members assembles, so UserViewService::getSummary
     * can serve identical row data with zero N+1 across the four
     * selected user_ids.
     *
     * We intentionally instantiate the repository helpers statically
     * (matching UsersEndpoint's pattern) rather than DI-wiring all of
     * them through Plugin.php — those are leaf utilities, and the cold-
     * start endpoint already pays the constructor cost once per request.
     *
     * The reviews and disputes counts are the viewer's (F-571), from the
     * same per-viewer helper the shared prefetch uses
     * (MemberSummaryPrefetcher::contentCountsFor()).
     *
     * @param list<int> $userIds
     * @return array<string, array<int, mixed>>
     */
    private static function buildOperatorPrefetch(array $userIds, int $viewerId): array
    {
        if ($userIds === []) {
            return [];
        }

        $solidId = \BCC\Trust\Core\Support\ReactionTypeRegistry::solidId();
        $solidsReceivedCounts = $solidId === null
            ? []
            : (new \BCC\Trust\Core\Repositories\PeepSoReactionRepository())
                ->countReceivedByUsers($userIds, $solidId);
        $contentCounts = \BCC\Trust\Core\Support\MemberSummaryPrefetcher::contentCountsFor($userIds, $viewerId);

        // ⚠⚠ Primes the per-Hall hide list for these rows (F-610). It adds
        // no key to the array below: `getSummary()` reads the list itself,
        // through bcc-core's guarded reader, whose memo `update_meta_cache()`
        // does not fill. Without this it is one guarded read PER MEMBER.
        //
        // This block is bounded at about four rows, so the cost is small --
        // but the other list reader primes, and two list readers of the same
        // key wired differently is how one of them quietly regresses. The
        // wiring test requires the call in both.
        \BCC\Trust\Core\Support\ProfileAccess::primeHiddenHallIds($userIds);

        return [
            'follower_counts'              => \BCC\Core\Repositories\PeepSoFollowerRepository::getFollowersCountForUsers($userIds),
            'primary_halls'                => \BCC\Trust\Onchain\Repositories\HallRepository::primaryHallsForUsers($userIds),
            'owned_pages_counts'           => UserSyncRepository::getOwnedPageCountsForUsers($userIds),
            'owned_pages_by_type'          => \BCC\Core\Repositories\PeepSoPageRepository::getOwnedPageTypeCountsForUsers($userIds),
            'endorsements_received_counts' => (new \BCC\Trust\Core\Repositories\AttestationRepository())
                ->countActiveVouchesByTargets('user_profile', $userIds),
            'solids_received_counts'       => $solidsReceivedCounts,
            'reviews_written_counts'       => $contentCounts['reviews_written_counts'],
            'disputes_signed_counts'       => $contentCounts['disputes_signed_counts'],
            'wallets_verified_counts'      => \BCC\Trust\Onchain\Repositories\WalletRepository::getVerifiedCountsForUsers($userIds),
            'x_connections'                => (new \BCC\Trust\Core\Repositories\XRepository())
                ->getConnectionsForUsers($userIds),
            'github_connections'           => (new \BCC\Trust\Core\Repositories\GitHubRepository())
                ->getConnectionsForUsers($userIds),
            // Batched member-state for the rank chip (Rank redesign
            // Phase 5) — one bounded rank_state read for the 4 rows.
            'member_states'                => \BCC\Trust\Core\Plugin::instance()
                ->rankStateService()->memberStatesFor($userIds),
        ];
    }

    /**
     * Hot-posts block — 2 entries via FeedRankingService::getHotFeed.
     * Returns the fully-hydrated FeedItem[] (author / body / reactions
     * / etc.) — no extra hydration here, no shape transformation.
     *
     * @return list<array<string, mixed>>
     */
    private function composeHotPosts(int $viewerId): array
    {
        // Request the warm-cron page size (the only hot-feed entry that is
        // primed) and slice locally to the 2 we show. Asking for
        // HOT_POSTS_LIMIT directly keyed a separate `hot:v1:2` entry the cron
        // never warms, so cold-start rebuilt the hot feed inline on every call.
        // [audit L-B6]
        //
        // F-78: the viewer is passed so getHotFeed() drops authors blocked
        // either way with them. That filter runs on this request's copy,
        // AFTER the shared anonymous cache and never written back into it,
        // so the warm cache is still hit. Anonymous (0) is unchanged.
        //
        // F-276: a SIGNED-IN viewer reads their own hot page instead. The
        // shared page is hydrated anonymously, so through it their own
        // reaction, vouch state and report/delete menu all read as a
        // stranger's. getHotFeedForViewer() is the tag feed's visibility
        // without the hashtag, hydrated for them, and never touches the
        // shared cache. It asks only for the posts shown here.
        $payload = $viewerId > 0
            ? $this->feedRankingService->getHotFeedForViewer($viewerId, self::HOT_POSTS_LIMIT)
            : $this->feedRankingService->getHotFeed(null, FeedRankingService::HOT_WARM_LIMIT, 0);

        $items = $payload['items'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
            if (count($out) >= self::HOT_POSTS_LIMIT) {
                break;
            }
        }
        return $out;
    }
}
