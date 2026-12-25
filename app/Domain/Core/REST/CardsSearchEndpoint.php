<?php
/**
 * Cards-Search Endpoint — GET /bcc/v1/cards/search.
 *
 * Powers the §G1 global nav-bar autocomplete. Thin wrapper over the
 * existing `bcc-search` plugin's `/bcc/v1/search` endpoint (FULLTEXT
 * index + trust enrichment + caching + rate limiting are already
 * solved there) — this endpoint's job is to map the flat
 * `SearchResult` rows into the canonical Card-shaped
 * `SearchSuggestion` view-model the headless frontend speaks per §A2.
 *
 * Why we wrap instead of consuming bcc-search directly from the
 * frontend:
 *   - bcc-search returns `tier: 'elite'` (reputation tier).
 *     §A2 forbids the frontend from mapping a tier onto a display
 *     label. The mapping must happen server-side.
 *   - The §C1 contract speaks `card_kind: 'project'`, while a page
 *     stores its legacy type (`_bcc_page_type: 'builder'`). Same rule:
 *     card_kind is read from that stored type (bcc-search's
 *     `category_slug` is a PeepSo category, not a page type).
 *   - bcc-search returns the WordPress permalink in `page_url`. The
 *     headless frontend uses Next.js routes (`/v/:slug`, `/p/:slug`,
 *     `/c/:slug`). We resolve those server-side too.
 *   - v1.70: the All-scope response merges the groups + users
 *     verticals server-side (community + member rows) under a
 *     deterministic floor/quota allocation, and `kind=member|community`
 *     routes to that single vertical. The merge lives HERE so the
 *     frontend keeps its single-request-per-keystroke design — the
 *     dropdown never fans out client-side.
 *
 * Response shape is intentionally smaller than the full Card view-model
 * — autocomplete needs name + handle + tier + click-through, not stats
 * / permissions / social proof. Reusing the larger Card type would
 * waste payload + cycle through CardViewService for every keystroke.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04, §G1 directory)
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\InternalPath;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\ReputationTierMap;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class CardsSearchEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    /**
     * Frontend route prefixes per card_kind. Same shape as the
     * CardViewService::buildLinks output — kept in this file (not
     * pulled from CardUrlMap) because we want the prefix as a string,
     * not a {self,...} object.
     *
     * @var array<string, string>
     */
    private const KIND_TO_ROUTE_PREFIX = [
        'validator' => '/v/',
        'project'   => '/p/',
        'creator'   => '/c/',
    ];

    /** @var list<string> */
    private const ALLOWED_KINDS = ['validator', 'project', 'creator', 'member', 'community'];

    /**
     * Response cap (contract §4.9, documented v1.70). Mirrors
     * bcc-search SearchController::LIMIT — the pages vertical never
     * returns more than 12 rows. Deliberately NOT a public `limit`
     * param: the endpoint has exactly one consumer (GlobalSearch) and
     * it has never passed one; revisit only when a second consumer
     * needs a variable N.
     */
    private const MAX_ITEMS = 12;

    /** All-scope per-vertical quotas (contract §4.9 allocation). */
    private const COMMUNITY_QUOTA = 3;
    private const MEMBER_QUOTA    = 3;

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/cards/search',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'handle'],
                'permission_callback' => '__return_true',
                'args' => [
                    'q' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'kind' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    // `name` = one page suggestion per name, as on GET /search.
                    'group' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $query = trim((string) $request->get_param('q'));

        // Mirror bcc-search's quality gate at the boundary so callers
        // get a fast empty response on junk queries instead of the
        // wrapper round-tripping for nothing.
        if ($query === '' || mb_strlen($query) < 2) {
            return self::okEmpty();
        }

        $kindParam = (string) $request->get_param('kind');
        if ($kindParam !== '' && !in_array($kindParam, self::ALLOWED_KINDS, true)) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'kind must be validator, project, creator, member, or community.',
                400
            );
        }

        $group = (string) $request->get_param('group');
        if ($group !== '' && $group !== 'name') {
            return ApiResponse::error('bcc_invalid_request', 'group must be name.', 400);
        }

        // Scoped single-vertical paths (v1.70): member/community skip
        // the pages pipeline entirely — a scoped keystroke costs
        // exactly one vertical query.
        if ($kindParam === 'community') {
            $communities = $this->communitySuggestions($query, self::MAX_ITEMS);
            return self::okItems($communities ?? [], $communities === null);
        }
        if ($kindParam === 'member') {
            $members = $this->memberSuggestions($query, self::MAX_ITEMS);
            return self::okItems($members ?? [], $members === null);
        }

        // Internal call — same WordPress request, no HTTP round-trip.
        // bcc-search's controller does FULLTEXT lookup + trust
        // enrichment + 60s cache + rate limit. We just consume the
        // result.
        //
        // A page kind goes through as bcc-search's `kind` (F-592), which
        // filters on the page's stored type in the same vocabulary. Only
        // the three page kinds reach here (member/community returned
        // above). NOT `type`: that is a PeepSo CATEGORY slug, no category
        // is named after a page type, and an unknown category answers
        // with nothing, so every page-scoped search came back empty.
        $internal = new WP_REST_Request('GET', '/bcc/v1/search');
        $internal->set_param('q', $query);
        if ($kindParam !== '') {
            $internal->set_param('kind', $kindParam);
        }
        if ($group !== '') {
            $internal->set_param('group', $group);
        }
        $upstream = rest_do_request($internal);

        $incomplete = false;
        if ($upstream->is_error()) {
            // bcc-search returns 503 on degraded paths and 429 when the
            // shared `search` throttle bucket is exhausted (trending +
            // the /search Projects tab debit the same bucket).
            if ($kindParam !== '') {
                // Page-kind scope: pages ARE the response — degrade to
                // an empty list; autocomplete never blocks mid-type. F-421:
                // flagged incomplete, so it does not read as "no matches".
                return self::okItems([], true);
            }
            // All scope: a degraded pages vertical must be ABSENT from the
            // merge, not authoritative emptiness — the §4.9 contract
            // promises communities/members still appear. (Pre-fix this
            // returned okEmpty() and blanked the whole dropdown whenever
            // the pages bucket 429'd.) F-421: absent, but no longer silent.
            $rows       = [];
            $incomplete = true;
        } else {
            $body = $upstream->get_data();
            $rows = is_array($body) && isset($body['results']) && is_array($body['results'])
                ? $body['results']
                : [];
        }

        // Batch-resolve on-chain claim-verified status for every result
        // page, those inside a name's group included, in a SINGLE bounded
        // query (autocomplete tops out at bcc-search's page cap) so per-row
        // buildSuggestion() stays N+1-free.
        $resultPageIds = [];
        foreach ($rows as $row) {
            foreach (self::pageRowsOf((array) $row) as $pageRow) {
                $pid = isset($pageRow['page_id']) ? (int) $pageRow['page_id'] : 0;
                if ($pid > 0) {
                    $resultPageIds[] = $pid;
                }
            }
        }
        $claimVerifiedMap = $resultPageIds !== []
            ? \BCC\Trust\Onchain\Repositories\ClaimRepository::getVerifiedPagesMap($resultPageIds)
            : [];

        // Prime the WP post + post-meta object caches in ONE batch so the
        // per-row get_post()/get_post_meta('_bcc_page_type') in buildSuggestion()
        // are served from cache — bcc-search hydrates via raw $wpdb and never
        // primes core's caches, so without this each row is an uncached
        // SELECT. Second arg false skips terms (unused); third true primes
        // meta (buildSuggestion reads _bcc_page_type). Keeps buildSuggestion
        // N+1-free.
        if ($resultPageIds !== []) {
            _prime_post_caches($resultPageIds, false, true);
        }

        $items = [];
        foreach ($rows as $row) {
            $rowArr = (array) $row;
            $suggestion = isset($rowArr['pages'])
                ? self::buildNameGroup($rowArr, $claimVerifiedMap)
                : self::buildSuggestion($rowArr, $claimVerifiedMap);
            if ($suggestion !== null) {
                $items[] = $suggestion;
            }
        }

        // Page-kind scope: pages only, capped.
        if ($kindParam !== '') {
            return self::okItems(array_slice($items, 0, self::MAX_ITEMS), false);
        }

        // All scope (v1.70): merge in the community + member verticals
        // under the deterministic floor/quota allocation (§4.9). A vertical
        // that could not be read (null) is absent from the merge and makes
        // the answer incomplete (F-421).
        $communities = $this->communitySuggestions($query, self::COMMUNITY_QUOTA);
        $members     = $this->memberSuggestions($query, self::MEMBER_QUOTA);

        return self::okItems(
            self::allocateSuggestions($items, $communities ?? [], $members ?? [], self::MAX_ITEMS),
            $incomplete || $communities === null || $members === null
        );
    }

    /**
     * Deterministic All-scope allocation (contract §4.9, v1.70).
     *
     * Floors first, in priority order — 1 page, then 1 community, then
     * 1 member, each only when that vertical has results and capacity
     * remains — then communities top up to COMMUNITY_QUOTA, members to
     * MEMBER_QUOTA, and pages absorb ALL remaining capacity (unused
     * community/member quota flows back to pages). Display grouping is
     * pages → communities → members; within a vertical the upstream
     * ranking order is preserved. Never exceeds $limit; may return
     * fewer (vertical shortfall).
     *
     * Public static: pure, exercised directly by unit tests. Not part
     * of any external API.
     *
     * @param list<array<string, mixed>> $pages
     * @param list<array<string, mixed>> $communities
     * @param list<array<string, mixed>> $members
     * @return list<array<string, mixed>>
     */
    public static function allocateSuggestions(
        array $pages,
        array $communities,
        array $members,
        int $limit
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $p = 0;
        $c = 0;
        $m = 0;
        $cap = $limit;

        // No $cap guard on the first floor: $cap === $limit ≥ 1 here
        // (the ≤ 0 case returned above).
        if ($pages !== []) {
            $p = 1;
            $cap--;
        }
        if ($communities !== [] && $cap > 0) {
            $c = 1;
            $cap--;
        }
        if ($members !== [] && $cap > 0) {
            $m = 1;
            $cap--;
        }

        $add = min(min(count($communities), self::COMMUNITY_QUOTA) - $c, $cap);
        if ($add > 0) {
            $c += $add;
            $cap -= $add;
        }
        $add = min(min(count($members), self::MEMBER_QUOTA) - $m, $cap);
        if ($add > 0) {
            $m += $add;
            $cap -= $add;
        }
        $add = min(count($pages) - $p, $cap);
        if ($add > 0) {
            $p += $add;
        }

        return array_merge(
            array_slice($pages, 0, $p),
            array_slice($communities, 0, $c),
            array_slice($members, 0, $m)
        );
    }

    /**
     * Fetch + normalize community suggestions from the groups vertical.
     *
     * Zero queries of its own — id/name/slug/kind/group_url all arrive
     * in the proxied payload (bcc-search batches the kind meta in its
     * single three-JOIN query).
     *
     * @return list<array<string, mixed>>|null null when the groups vertical
     *         could not be read (F-421); [] means it found nothing
     */
    private function communitySuggestions(string $query, int $limit): ?array
    {
        $internal = new WP_REST_Request('GET', '/bcc/v1/search/groups');
        $internal->set_param('q', $query);
        $internal->set_param('limit', $limit);
        $upstream = rest_do_request($internal);

        if ($upstream->is_error()) {
            // Degraded / rate-limited vertical → absent from the merge
            // (same "never block mid-type" rule as pages). F-421: null, not
            // [], so the caller can flag the answer incomplete.
            return null;
        }

        $body = $upstream->get_data();
        $rows = is_array($body) && isset($body['results']) && is_array($body['results'])
            ? $body['results']
            : [];

        $out = [];
        foreach ($rows as $row) {
            $suggestion = self::buildCommunitySuggestion(is_array($row) ? $row : (array) $row);
            if ($suggestion !== null) {
                $out[] = $suggestion;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Fetch + normalize member suggestions from the users vertical,
     * enriched with REAL reputation values.
     *
     * ONE bounded batch (≤ $limit ≤ 12 ids) via
     * ReputationRepository::primeByUserIds warms the row memo, so the
     * per-row getTier()/getScore() reads below are free — the
     * MemberCardPrefetcher::primeFor pattern. No per-row queries.
     *
     * ⚠ F-421 follow-up: a DB failure INSIDE member matching is not seen
     * here. bcc-search delegates matching to MemberSearchCandidates::ids(),
     * whose get_users() returns nothing on a DB error, so bcc-search
     * answers 200 with no results and this reads as "found nothing".
     *
     * @return list<array<string, mixed>>|null null when the users vertical
     *         could not be read (F-421); [] means it found nothing
     */
    private function memberSuggestions(string $query, int $limit): ?array
    {
        $internal = new WP_REST_Request('GET', '/bcc/v1/search/users');
        $internal->set_param('q', $query);
        $internal->set_param('limit', $limit);
        $upstream = rest_do_request($internal);

        if ($upstream->is_error()) {
            // F-421: null, not [], as for communitySuggestions().
            return null;
        }

        $body = $upstream->get_data();
        $rows = is_array($body) && isset($body['results']) && is_array($body['results'])
            ? $body['results']
            : [];
        if ($rows === []) {
            return [];
        }

        $userIds = [];
        foreach ($rows as $row) {
            $rowArr = is_array($row) ? $row : (array) $row;
            $uid    = isset($rowArr['id']) ? (int) $rowArr['id'] : 0;
            if ($uid > 0) {
                $userIds[] = $uid;
            }
        }

        $repo = new ReputationRepository();
        if ($userIds !== []) {
            $repo->primeByUserIds($userIds);
        }

        $out = [];
        foreach ($rows as $row) {
            $rowArr = is_array($row) ? $row : (array) $row;
            $uid    = isset($rowArr['id']) ? (int) $rowArr['id'] : 0;
            if ($uid <= 0) {
                continue;
            }

            // Real values — memo reads after the batch prime. ALL
            // tiers surface, risky/caution included: autocomplete is a
            // lookup surface, not an endorsement surface (§4.9).
            // resolveReputation() normalizes BOTH halves of the pair —
            // an off-vocabulary tier string in bcc_trust_page_scores
            // must not emit `reputation_tier: "<weird>"` beside a
            // 'Neutral' label (the pages path normalizes identically).
            $rep   = ReputationTierMap::resolveReputation($repo->getTier($uid));
            $tier  = $rep['reputation_tier'];
            $label = $rep['reputation_tier_label'];
            $score = (int) round($repo->getScore($uid));

            $suggestion = self::buildMemberSuggestion($rowArr, $tier, $label, $score);
            if ($suggestion !== null) {
                $out[] = $suggestion;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Build a community SearchSuggestion from a /search/groups row, or
     * null when required fields are missing or the href fails
     * internal-path validation.
     *
     * Field semantics (contract §4.9 / §3.2.4, v1.70):
     *   - Trust placeholders: tier 'neutral' + label null (the FE tier
     *     chip is null-label-suppressed) + trust_score null (this shape
     *     admits null, unlike the Card shape's 0).
     *   - is_claim_verified false — §3.2: communities are not
     *     on-chain-claimed.
     *   - NO `is_verified` key: no owner-email verification meaning
     *     exists for a community on this surface. Omitted, never false.
     *   - href is CONSUMED from the vertical's kind-aware relative
     *     group_url — this class builds no community URL of its own, so
     *     CardUrlMap's no-inline-prefix rule is not in play. The
     *     InternalPath gate drops any absolute/protocol-relative URL a
     *     version-skewed (pre-v1.70) bcc-search could still emit.
     *
     * Public static: pure, exercised directly by unit tests.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public static function buildCommunitySuggestion(array $row): ?array
    {
        $id   = isset($row['id']) ? (int) $row['id'] : 0;
        $name = isset($row['name']) && is_string($row['name']) ? $row['name'] : '';
        $slug = isset($row['slug']) && is_string($row['slug']) ? $row['slug'] : '';
        $url  = isset($row['group_url']) && is_string($row['group_url']) ? $row['group_url'] : '';

        if ($id <= 0 || $name === '' || !InternalPath::isValid($url)) {
            return null;
        }

        return [
            'id'                    => $id,
            'name'                  => $name,
            'handle'                => $slug,
            'card_kind'             => 'community',
            'reputation_tier'       => 'neutral',
            'reputation_tier_label' => null,
            'trust_score'           => null,
            'is_claim_verified'     => false,
            'href'                  => $url,
        ];
    }

    /**
     * Build a member SearchSuggestion from a /search/users row plus its
     * batch-resolved reputation values, or null when required fields
     * are missing or the href fails internal-path validation.
     *
     * Field semantics (contract §4.9, v1.70):
     *   - REAL tier/label/score — the same values the member Card
     *     carries. Callers resolve them via the primed
     *     ReputationRepository memo (no per-row queries).
     *   - is_claim_verified false — §3.2: member self-pages
     *     (ID_BASE + user_id) can never key an on-chain claim.
     *   - NO `is_verified` key: /search/users does not provide the
     *     authoritative email-verification signal
     *     (bcc_trust_user_info.is_verified) and no bounded batch
     *     reader exists for it. Omission means UNAVAILABLE, not false —
     *     members do have a real email-verification value; emitting
     *     false would assert something untrue about verified members.
     *   - href is CONSUMED from the vertical's relative profile_url
     *     (/u/{handle}, v1.46-hardened) after the InternalPath gate.
     *
     * Public static: pure, exercised directly by unit tests.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public static function buildMemberSuggestion(
        array $row,
        string $tier,
        string $label,
        int $score
    ): ?array {
        $id       = isset($row['id']) ? (int) $row['id'] : 0;
        $username = isset($row['username']) && is_string($row['username']) ? $row['username'] : '';
        $display  = isset($row['display_name']) && is_string($row['display_name']) ? $row['display_name'] : '';
        $url      = isset($row['profile_url']) && is_string($row['profile_url']) ? $row['profile_url'] : '';

        if ($id <= 0 || $username === '' || !InternalPath::isValid($url)) {
            return null;
        }

        return [
            'id'                    => $id,
            // "Hide my real name" honoured (F-28); $username is the handle.
            'name'                  => \BCC\Trust\Core\Support\PublicIdentity::visibleName($id, $display, '', $username),
            'handle'                => $username,
            'card_kind'             => 'member',
            'reputation_tier'       => $tier,
            'reputation_tier_label' => $label,
            'trust_score'           => $score,
            'is_claim_verified'     => false,
            'href'                  => $url,
        ];
    }

    /**
     * F-421: `incomplete` is ALWAYS present. true = a vertical this request
     * searched could not be read (bcc-search answered 503 degraded, or 429
     * from the shared `search` throttle bucket), so `items` holds only what
     * the other verticals found, possibly nothing. A client then shows
     * "suggestions unavailable", not "no matches". Still 200: autocomplete
     * never blocks mid-type.
     *
     * An incomplete answer is `private, no-store`, so the browser does not
     * replay it for the same query after the vertical recovers.
     *
     * @param list<array<string, mixed>> $items
     */
    private static function okItems(array $items, bool $incomplete): WP_REST_Response
    {
        $response = ApiResponse::ok(['items' => $items, 'incomplete' => $incomplete]);
        $response->header('Cache-Control', $incomplete ? 'private, no-store' : 'private, max-age=15');
        // `private` is per cache, not per sign-in, and the route is
        // auth-optional: key the stored copy on the credential, on BOTH variants,
        // like the other per-viewer `private, max-age` responses.
        $response->header('Vary', 'Authorization, Cookie');
        return $response;
    }

    /**
     * The page rows of one bcc-search result: the pages of a name's group, or
     * the row itself.
     *
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private static function pageRowsOf(array $row): array
    {
        if (!isset($row['pages'])) {
            return [$row];
        }

        return is_array($row['pages']) ? array_map(static fn ($page): array => (array) $page, array_values($row['pages'])) : [];
    }

    /**
     * Build the suggestion for a name with several pages (`group=name`). It
     * carries no tier, check mark, chain or link of its own: sharing a name
     * says nothing about who owns a page. Each page inside is a normal page
     * suggestion.
     *
     * A page buildSuggestion() drops isn't counted, and a name with one page
     * left is that page's own suggestion.
     *
     * @param array<string, mixed> $row
     * @param array<int, true> $claimVerifiedMap
     * @return array<string, mixed>|null
     */
    private static function buildNameGroup(array $row, array $claimVerifiedMap): ?array
    {
        $rows  = self::pageRowsOf($row);
        $pages = [];
        foreach ($rows as $pageRow) {
            $page = self::buildSuggestion($pageRow, $claimVerifiedMap);
            if ($page !== null) {
                $pages[] = $page;
            }
        }
        if (count($pages) < 2) {
            return $pages[0] ?? null;
        }

        $found = isset($row['page_count']) ? (int) $row['page_count'] : count($rows);

        return [
            'card_kind'             => 'name_group',
            'name'                  => $pages[0]['name'],
            'page_count'            => max($found - (count($rows) - count($pages)), count($pages)),
            'page_count_is_minimum' => (bool) ($row['page_count_is_minimum'] ?? false),
            'pages'                 => $pages,
        ];
    }

    /**
     * Build a single SearchSuggestion from a bcc-search row, or null
     * when the row is missing required fields, the page is gone, or its
     * stored type is outside our allowed kinds (e.g. 'dao' which is not
     * a card kind in V1 per §C1).
     *
     * @param array<string, mixed> $row
     * @param array<int, true> $claimVerifiedMap page_id => true for pages
     *        with a verified on-chain operator/creator claim.
     * @return array{
     *   id: int,
     *   name: string,
     *   handle: string,
     *   card_kind: string,
     *   reputation_tier: string,
     *   reputation_tier_label: string,
     *   trust_score: int|null,
     *   is_verified: bool,
     *   is_claim_verified: bool,
     *   chain_name: string|null,
     *   href: string
     * }|null
     */
    private static function buildSuggestion(array $row, array $claimVerifiedMap = []): ?array
    {
        $pageId = isset($row['page_id']) ? (int) $row['page_id'] : 0;
        if ($pageId <= 0) {
            return null;
        }

        // A page gone since bcc-search read it has no stored type to
        // route by.
        $post = get_post($pageId);
        if ($post === null) {
            return null;
        }

        // Resolve handle from post_name (bcc-search doesn't include
        // it). Falls back to the page_id — the CardsEndpoint route
        // accepts numeric IDs as a slug per its ID_PATTERN regex.
        $handle = $post->post_name !== '' ? $post->post_name : (string) $pageId;

        // card_kind comes ONLY from the page's stored `_bcc_page_type`
        // (F-592): the store PageTypeMap names canonical, which the card
        // route validates against and bcc-search's `kind` filters on. A
        // page with no stored type is a project, as everywhere else. NOT
        // bcc-search's `category_slug`: that is a PeepSo category, and
        // reading it first could link a page under a kind its own card
        // route rejects.
        $kind = PageTypeMap::kindForStoredPageType(
            (string) get_post_meta($pageId, '_bcc_page_type', true)
        );
        if ($kind === null || !isset(self::KIND_TO_ROUTE_PREFIX[$kind])) {
            return null;
        }

        $tier = isset($row['tier']) && is_string($row['tier']) ? $row['tier'] : '';
        $rep  = ReputationTierMap::resolveReputation($tier);

        $trustScore = isset($row['trust_score']) && is_numeric($row['trust_score'])
            ? (int) $row['trust_score']
            : null;

        $name = isset($row['page_name']) && is_string($row['page_name']) ? $row['page_name'] : '';
        $isVerified = isset($row['verified']) ? (bool) $row['verified'] : false;
        // On-chain claim-verified (operator/creator) — distinct from the
        // owner-EMAIL `is_verified` above. Sourced from the pre-batched map
        // so no per-suggestion query fires.
        $isClaimVerified = isset($claimVerifiedMap[$pageId]);

        return [
            'id'                  => $pageId,
            'name'                => $name,
            'handle'              => $handle,
            'card_kind'           => $kind,
            'reputation_tier'       => $rep['reputation_tier'],
            'reputation_tier_label' => $rep['reputation_tier_label'],
            'trust_score'         => $trustScore,
            'is_verified'         => $isVerified,
            'is_claim_verified'   => $isClaimVerified,
            // bcc-search's answer. Null: not a validator, or not known now.
            'chain_name'          => isset($row['chain_name']) && is_string($row['chain_name']) && $row['chain_name'] !== '' ? $row['chain_name'] : null,
            'href'                => self::KIND_TO_ROUTE_PREFIX[$kind] . $handle,
        ];
    }

    /** A query too short to search: nothing was searched, so nothing is missing. */
    private static function okEmpty(): WP_REST_Response
    {
        return self::okItems([], false);
    }
}
