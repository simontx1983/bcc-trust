<?php
/**
 * Feed Endpoints — handles /bcc/v1/feed/* routes.
 *
 * Phase 1 routes registered:
 *   - GET /feed/hot — global trending / zero-follow fallback (§F2)
 *   - GET /feed     — personalized feed, three scopes (§N6)
 *
 * Locals do NOT get their own feed route. A Local is a semantic wrapper
 * around a PeepSo group; the Local detail page consumes
 * GET /bcc/v1/groups/:id/feed (registered in GroupsDetailEndpoint) via
 * the same FeedRankingService::getGroupFeed() path. See §4.7 composition
 * note in docs/api-contract-v1.md.
 *
 * All feed routes route through FeedRankingService (per §F3 — one brain).
 *
 * Cache policy:
 *   - /feed/hot — public, short TTL with stale-while-revalidate (anonymous-cacheable, SEO-relevant)
 *   - /feed     — private, no shared cache (per-viewer scope filtering + auth)
 *
 * F-275: a feed read that did not run answers 503 `bcc_unavailable`,
 * `private, no-store`, on every route here (FeedUnavailable), never an empty
 * page or a 404.
 *
 * ─────────────────────────────────────────────────────────────────
 *  Pagination convention (LOCKED — see also WatchingEndpoint for the
 *  inverse rule):
 *
 *    Feed     = cursor pagination (next_cursor / has_more)
 *    Watching = offset pagination (page / page_size / total / total_pages)
 *
 *  Feed responses MUST emit cursor pagination. Do not "optimize" to
 *  offset later — keyset cursors are required for stable feed paging
 *  under continuous insert pressure.
 * ─────────────────────────────────────────────────────────────────
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04)
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\Feed\ViewerExclusions;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedUnavailable;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const DEFAULT_LIMIT   = 20;
    private const MAX_LIMIT       = 50;

    /** /feed/hot and /feed/tag, each per 60 s: per member when signed in, else per network. */
    private const OPEN_FEED_RATE_LIMIT = 60;

    /** @var list<string> */
    /**
     * 'groups' = "My Groups" (F-416): posts from the groups and Halls the
     * viewer belongs to. ⚠ Needs bcc-core with F-416, so core deploys first:
     * against an older core this scope answers the retryable 503
     * `bcc_unavailable` (FeedRankingService::getMyGroupsFeed() checks the
     * core), and every other scope is unaffected.
     */
    private const VALID_SCOPES = ['for_you', 'following', 'signals', 'groups'];

    public static function register(): void
    {
        $instance = new self();

        $sharedArgs = [
            'cursor' => [
                'required'          => false,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'limit' => [
                'required'          => false,
                'type'              => 'integer',
                'default'           => self::DEFAULT_LIMIT,
                'minimum'           => 1,
                'maximum'           => self::MAX_LIMIT,
                'sanitize_callback' => 'absint',
            ],
        ];

        // GET /feed/hot — anonymous-OK trending feed (§F2)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/hot',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'hot'],
                'permission_callback' => '__return_true',
                // ⚠ `authored_only` is declared HERE and not in
                // $sharedArgs: /feed/tag and /feed read the same shared
                // page sizes, but neither builds the authored variant, so
                // advertising the parameter on them would promise a filter
                // that silently does nothing.
                'args'                => $sharedArgs + [
                    'authored_only' => [
                        'required'          => false,
                        'type'              => 'boolean',
                        'default'           => false,
                        'sanitize_callback' => 'rest_sanitize_boolean',
                    ],
                ],
            ]
        );

        // GET /feed/tag — anonymous-OK hashtag feed. Same posture +
        // envelope as /feed/hot; narrowed to one hashtag (§F3 — one brain).
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/tag',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'tagFeed'],
                'permission_callback' => '__return_true',
                'args'                => $sharedArgs + [
                    'tag' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // GET /feed — auth-required personalized feed (§N6)
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'feed'],
                // Auth is checked inside the handler so unauthenticated
                // requests can return the canonical error envelope.
                'permission_callback' => '__return_true',
                'args'                => $sharedArgs + [
                    'scope' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => 'for_you',
                        'enum'              => self::VALID_SCOPES,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        // GET /feed/{id} — single-activity permalink, anonymous-OK
        // (numeric-only so it never collides with /feed/hot, /feed/tag).
        // Backs the post-detail page; the frontend already calls this.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/(?P<id>\d+)',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'feedItem'],
                'permission_callback' => '__return_true',
            ]
        );

        // GET /feed/{code} — shortcode permalink resolver, anonymous-OK.
        // Exactly 8 ASCII letters, which is disjoint from the numeric
        // route above (\d+) AND from /feed/hot + /feed/tag (3-letter
        // literals can never match {8}); PostShortcodeRepository's
        // RESERVED list backstops that by construction. Backs the
        // /u/{handle}/post/{code} post-detail page.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/feed/(?P<id>[a-zA-Z]{8})',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'feedItemByShortcode'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    public function hot(WP_REST_Request $request): WP_REST_Response
    {
        if (($limited = self::refuseIfTooFast('feed_hot')) !== null) {
            return $limited;
        }

        [$cursor, $limit] = $this->paginationArgs($request);

        // §K1 mutual invisibility applies to a signed-in reader here too,
        // so the viewer is passed through; 0 keeps the anonymous posture.
        $viewerId = get_current_user_id();

        // §F2 "on the floor" peek: posts people WROTE, never the automatic
        // items ({@see \BCC\Trust\Core\Support\AuthoredPostKinds}).
        //
        // ⚠ Refused alongside a cursor, rather than quietly ignored. The
        // authored page is built by filtering a candidate page, so its
        // `next_cursor` is always null and a caller that passed one would be
        // paging a feed whose cursor cannot mean what it thinks. Saying so
        // is better than returning a first page forever.
        $authoredOnly = (bool) $request->get_param('authored_only');
        if ($authoredOnly && $cursor !== null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'authored_only cannot be combined with a cursor.',
                400
            );
        }

        try {
            $payload = Plugin::instance()->feedRankingService()->getHotFeed($cursor, $limit, $viewerId, $authoredOnly);
        } catch (ActivityReadFailedException) {
            // ⚠ Not hotCacheHeaders(): an outage must never be shared-cached.
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        foreach (self::hotCacheHeaders($viewerId) as $header => $value) {
            $response->header($header, $value);
        }

        return $response;
    }

    /** The 429 once this reader is past the limit, else null. Called before any read. */
    private static function refuseIfTooFast(string $bucket): ?WP_REST_Response
    {
        if (\BCC\Core\Security\Throttle::allow($bucket, self::OPEN_FEED_RATE_LIMIT, 60)) {
            return null;
        }

        $response = ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        // Never hotCacheHeaders(): one reader's refusal is not everyone's page.
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The cache posture for /feed/hot, which now depends on the viewer.
     *
     * ⚠⚠ THIS IS A SECURITY HEADER, NOT BOOKKEEPING. The route used to
     * send `public, max-age=60, stale-while-revalidate=120` with NO `Vary`,
     * which was correct while every reader got the identical payload. Now
     * that a signed-in reader's feed is filtered for §K1, serving it under
     * that header would let a shared cache — a CDN or reverse proxy — store
     * ONE viewer's filtered feed and hand it to everyone else, including
     * logged-out visitors, for up to three minutes. That leaks who that
     * viewer blocks, by absence, and is strictly worse than the unfiltered
     * feed it replaced.
     *
     * ⭐ `Vary` IS SENT ON BOTH RESPONSES, not only the signed-in one. A
     * shared cache that does not know the response varies on credentials
     * could otherwise hand the cached ANONYMOUS copy to a signed-in request
     * — which leaks nothing, but silently defeats the filter.
     *
     * The anonymous posture is otherwise unchanged, so the public, SEO
     * -relevant caching this route exists for is preserved exactly.
     *
     * ⚠ 15s for the signed-in case matches `tagFeed()` below, which solved
     * the same problem for the same reason; one number, not two.
     *
     * @return array<string, string>
     */
    private static function hotCacheHeaders(int $viewerId): array
    {
        return [
            'Cache-Control' => $viewerId > 0
                ? 'private, max-age=15'
                : 'public, max-age=60, stale-while-revalidate=120',
            'Vary'          => 'Authorization, Cookie',
        ];
    }

    public function tagFeed(WP_REST_Request $request): WP_REST_Response
    {
        // Public, same posture as the anon hot feed. 0 = anonymous viewer.
        $viewerId = get_current_user_id();

        if (($limited = self::refuseIfTooFast('feed_tag')) !== null) {
            return $limited;
        }

        [$cursor, $limit] = $this->paginationArgs($request);

        // Strip a leading '#' the client may have passed; the repository
        // LIKE rebuilds the '#tag' token itself.
        $tagParam = $request->get_param('tag');
        $tag      = is_string($tagParam) ? ltrim(trim($tagParam), '#') : '';
        if ($tag === '') {
            return ApiResponse::error('bcc_invalid_request', 'A tag is required.', 400);
        }

        try {
            $payload = Plugin::instance()->feedRankingService()->getTagFeed($viewerId, $tag, $cursor, $limit);
        } catch (ActivityReadFailedException) {
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        // Same cache style as the existing personalized feed: viewer state
        // (viewer_reaction, can_report) varies the response, so no shared cache.
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function feed(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        [$cursor, $limit] = $this->paginationArgs($request);

        $scopeParam = $request->get_param('scope');
        $scope      = is_string($scopeParam) && in_array($scopeParam, self::VALID_SCOPES, true)
            ? $scopeParam
            : 'for_you';

        try {
            /** @var 'for_you'|'following'|'signals'|'groups' $scope */
            $payload = Plugin::instance()->feedRankingService()->getFeed($viewerId, $scope, $cursor, $limit);
        } catch (ActivityReadFailedException) {
            return FeedUnavailable::response();
        }

        $response = ApiResponse::ok($payload);
        // Per-viewer scope filtering — no shared cache.
        $response->header('Cache-Control', 'private, max-age=15');
        // The scope tag varies the response; keep CDNs honest.
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    /**
     * GET /feed/{id} — single-activity permalink (post-detail). Same
     * hydration + visibility gates as the list feed (§F3 — one brain) via
     * FeedRankingService::getActivityById(); 404s rather than leaking a
     * not-found/not-visible distinction to the client.
     */
    public function feedItem(WP_REST_Request $request): WP_REST_Response
    {
        return $this->respondWithFeedItem((int) $request->get_param('id'));
    }

    /**
     * GET /feed/{code} — 8-letter shortcode permalink. Resolves the code
     * via PostShortcodeRepository, then shares feedItem()'s body — same
     * gates, same envelope, same 404 posture (unknown code and hidden /
     * not-visible item are indistinguishable to the client).
     *
     * ⚠ F-438: THE VIEWER'S EXCLUSION LISTS ARE READ BEFORE THE CODE IS
     * RESOLVED. Resolving first would answer an unknown code 404 straight
     * away while a known one reached the lists and answered 503, so the
     * answer would depend on whether the code exists. Probed first, a list
     * that cannot be read is the same 503 for every code, and the lists are
     * handed on rather than read twice. A code lookup that did not run is
     * the same 503, never "no such code".
     */
    public function feedItemByShortcode(WP_REST_Request $request): WP_REST_Response
    {
        $code = $request->get_param('id');

        try {
            $exclusions = Plugin::instance()->feedRankingService()->viewerExclusions(get_current_user_id());
            $actId      = is_string($code) ? Plugin::instance()->postShortcodeRepository()->resolveActId($code) : null;
        } catch (ActivityReadFailedException) {
            return FeedUnavailable::response(FeedUnavailable::POST_MESSAGE);
        } catch (RepositoryReadFailure) {
            return FeedUnavailable::response(FeedUnavailable::POST_MESSAGE);
        }

        if ($actId === null) {
            return ApiResponse::error('bcc_not_found', 'Post not found.', 404);
        }

        return $this->respondWithFeedItem($actId, $exclusions);
    }

    /**
     * Shared single-activity body for the numeric + shortcode permalink
     * routes — one gate path, one envelope, one cache posture.
     *
     * @param ViewerExclusions|null $exclusions the viewer's lists when the
     *        route already probed them (the shortcode route); null reads them
     */
    private function respondWithFeedItem(int $actId, ?ViewerExclusions $exclusions = null): WP_REST_Response
    {
        $viewerId = get_current_user_id();

        try {
            $item    = Plugin::instance()->feedRankingService()->getActivityById($actId, $viewerId, $exclusions);
            $article = $item !== null && self::isArticle($item) ? self::articleText($item, $actId) : null;
        } catch (ActivityReadFailedException) {
            // A read that did not run is not "not found": a 404 here would
            // tell the client the post is gone.
            return FeedUnavailable::response(FeedUnavailable::POST_MESSAGE);
        }
        // An article whose group tags could not be read is refused exactly as
        // a missing post is: nobody knows who may read it.
        if ($item === null || (self::isArticle($item) && $article === null)) {
            return ApiResponse::error('bcc_not_found', 'Post not found.', 404);
        }

        // Single post only: the list feeds carry neither of these and pay
        // nothing. An article a signed-out reader gets only the summary of is
        // not for search engines either.
        if ($article !== null) {
            $item['body'] = array_merge(is_array($item['body'] ?? null) ? $item['body'] : [], [
                'full_text'  => $article['full_text'],
                'updated_at' => $article['updated_at'],
            ]);
        }
        $item['indexable'] = ($article === null || $article['open_to_everyone']) && self::mayBeIndexed($item);

        $response = ApiResponse::ok($item);
        $response->header('Cache-Control', 'private, max-age=15');
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    /** @param array<string, mixed> $item a hydrated feed item */
    private static function isArticle(array $item): bool
    {
        return ($item['post_kind'] ?? null) === 'blog_excerpt';
    }

    /**
     * What the article's own page adds to the summary
     * ({@see \BCC\Trust\Core\Services\BlogService::articlePageText()}).
     *
     * @param array<string, mixed> $item a hydrated article this reader may open
     * @return array{full_text: string, updated_at: ?string, open_to_everyone: bool}|null
     */
    private static function articleText(array $item, int $actId): ?array
    {
        $postId   = $item['external_id'] ?? null;
        $postedAt = $item['posted_at'] ?? null;

        return is_int($postId) && is_string($postedAt)
            ? Plugin::instance()->blogService()->articlePageText($postId, $actId, $postedAt)
            : null;
    }

    /**
     * F-518: may a search engine index this post's page?
     *
     * The page shows the post and, for a quote or repost, the original inside
     * it, so both must be allowed. The original is the one this response
     * carries; a signed-out reader, which is what a search engine is, gets
     * every original anyone signed out may see.
     *
     * @param array<string, mixed> $item a hydrated feed item
     */
    private static function mayBeIndexed(array $item): bool
    {
        $original = $item['repost_of'] ?? null;

        return self::authorAllowsIndexing($item)
            && (!is_array($original) || self::authorAllowsIndexing($original));
    }

    /**
     * A member's post follows its AUTHOR, by the one rule their profile and
     * the sitemap follow (PublicProfileIndex), so a member who is kept out of
     * search engines has their words kept out too. That includes a post made
     * through a validator page: it still names the member who wrote it.
     *
     * False on anything that cannot be trusted: a failed read, or an item
     * with no usable author.
     *
     * @param array<string, mixed> $item one post as hydrated
     */
    private static function authorAllowsIndexing(array $item): bool
    {
        $author   = is_array($item['author'] ?? null) ? $item['author'] : [];
        $authorId = $author['id'] ?? null;

        return is_int($authorId) && Plugin::instance()->publicProfileIndex()->isIndexable($authorId);
    }

    /**
     * @return array{0: ?string, 1: int}
     */
    private function paginationArgs(WP_REST_Request $request): array
    {
        $cursorParam = $request->get_param('cursor');
        $cursor      = is_string($cursorParam) && $cursorParam !== '' ? $cursorParam : null;

        $limit = (int) $request->get_param('limit');
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }

        return [$cursor, $limit];
    }
}
