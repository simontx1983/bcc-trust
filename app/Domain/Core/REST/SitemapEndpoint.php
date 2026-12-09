<?php
/**
 * SitemapEndpoint — the public index the app's /sitemap.xml is built from
 * (F-518).
 *
 *   GET /bcc/v1/sitemap/members?after=&limit=   member profiles   (/u/{handle})
 *   GET /bcc/v1/sitemap/pages?after=&limit=     entity pages      (/v/, /p/, /c/{slug})
 *   GET /bcc/v1/sitemap/groups?after=&limit=    open groups       (/communities/{slug})
 *   GET /bcc/v1/sitemap/announcements?after=&limit=
 *                                               validator-page announcements (/v/{slug}/a/{id}, F-678)
 *   GET /bcc/v1/sitemap/blogs?after=&limit=     member blog posts (/u/{handle}/post/{code}, F-680)
 *
 * Each answers `{ items: [{ path, updated_at? }], next_after }`, keyset-paged
 * by id. `updated_at` (ISO 8601 UTC, F-678) is on pages, groups,
 * announcements and blog posts; members carry none.
 * `next_after` is the last id SCANNED, so a page can hold fewer items than
 * `limit` (eligibility is checked after the scan) and still have a next one;
 * it is null when the scan reached the end. The blogs section scans at most
 * 200 per page whatever `limit` asks (PublicProfileIndex::blogsAfter()).
 *
 * ⚠ VIEWER-INDEPENDENT. What is listed is the anonymous answer, decided by
 * {@see \BCC\Trust\Core\Services\PublicProfileIndex}. This class never reads
 * the current user, so a signed-in or admin token cannot widen the list, and
 * the response is the same for every caller (shared-cacheable).
 *
 * ⚠ FAIL CLOSED. When any read behind a page cannot be trusted the answer
 * is 503 `bcc_unavailable` with no items, never a partial list: the sitemap
 * keeps its last good copy rather than listing an unknown member or
 * silently dropping part of the index.
 *
 * Bounds: `limit` 1..1000 (default 500), `after` ≥ 0 (default 0), refused
 * with 400 `bcc_invalid_request` when out of range, never clamped.
 *
 * @package BCC\Trust\Core\REST
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BoundedIntParam;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class SitemapEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public const DEFAULT_LIMIT = 500;
    public const MAX_LIMIT     = PublicIndexRepository::PAGE_MAX;

    /**
     * ⚠ ONE SHARED BUCKET. All five sections reach `respond()` below,
     * which passes the same `'sitemap_index'` action with no `$key`, so
     * members, pages, groups, announcements and blogs compete for this
     * single 120/60. The blogs section's smaller page (200) means a walk of
     * it takes up to five times as many requests as another section's. The routes
     * are anonymous by design, so Throttle falls back to an IP subnet; and
     * the sitemap client sends no token at all (bcc-frontend
     * `src/lib/api/sitemap-endpoints.ts` passes `token: null`), so these
     * reads are ALWAYS keyed by address, never per user, and every
     * server-side rebuild shares the one bucket.
     *
     * ⛔ "A rebuild walks a few pages" was wrong too. The client asks for
     * `limit=1000` and walks up to MAX_SCAN_PAGES = 200 pages per section
     * before giving up (bcc-frontend `src/lib/seo/public-index.ts`), and
     * the scan is all-or-nothing: one refused page fails the whole
     * section. This route answers that page 429; it is the FRONTEND's
     * sitemap route that turns the failed section into the 503 a crawler
     * answers by keeping its last good copy. A large index can therefore
     * need more pages in one rebuild than this window allows, and the
     * cost of the refusal is a whole section rather than one page.
     *
     * The figure is unchanged here — raising it is a decision
     * (F-624 part 2).
     */
    private const RATE_LIMIT  = 120;
    private const RATE_WINDOW = 60;

    /** The anonymous answer is the same for everyone: shared-cacheable. */
    private const CACHE_CONTROL = 'public, max-age=300';

    public static function register(): void
    {
        // Five literal registrations, each with its own literal `methods`,
        // so contract-parity's scan resolves every path AND method (a route
        // array built by a helper call is UNRESOLVED there, which fails CI).
        // Anonymous by design: this is the public index.
        register_rest_route(self::ROUTE_NAMESPACE, '/sitemap/members', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => static fn (WP_REST_Request $request): WP_REST_Response => self::respond($request, 'members'),
            'permission_callback' => '__return_true',
            'args'                => self::args(),
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, '/sitemap/pages', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => static fn (WP_REST_Request $request): WP_REST_Response => self::respond($request, 'pages'),
            'permission_callback' => '__return_true',
            'args'                => self::args(),
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, '/sitemap/groups', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => static fn (WP_REST_Request $request): WP_REST_Response => self::respond($request, 'groups'),
            'permission_callback' => '__return_true',
            'args'                => self::args(),
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, '/sitemap/announcements', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => static fn (WP_REST_Request $request): WP_REST_Response => self::respond($request, 'announcements'),
            'permission_callback' => '__return_true',
            'args'                => self::args(),
        ]);
        register_rest_route(self::ROUTE_NAMESPACE, '/sitemap/blogs', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => static fn (WP_REST_Request $request): WP_REST_Response => self::respond($request, 'blogs'),
            'permission_callback' => '__return_true',
            'args'                => self::args(),
        ]);
    }

    /**
     * The two query arguments every route takes.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function args(): array
    {
        return [
            // ⚠ keepScalar, not absint: absint('-5') is 5, and the handler
            // must see the caller's text to refuse it (see BoundedIntParam).
            // minimum/maximum document the bound; the handler is where it
            // binds.
            'after' => [
                'required'          => false,
                'type'              => 'integer',
                'default'           => 0,
                'minimum'           => 0,
                'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
            ],
            'limit' => [
                'required'          => false,
                'type'              => 'integer',
                'default'           => self::DEFAULT_LIMIT,
                'minimum'           => 1,
                'maximum'           => self::MAX_LIMIT,
                'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
            ],
        ];
    }

    /**
     * @param 'members'|'pages'|'groups'|'announcements'|'blogs' $kind
     */
    private static function respond(WP_REST_Request $request, string $kind): WP_REST_Response
    {
        $after = BoundedIntParam::parse($request->get_param('after'), 0, null);
        $limit = BoundedIntParam::parse($request->get_param('limit'), 1, self::MAX_LIMIT);
        if ($after === null || $limit === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'after must be 0 or more and limit between 1 and ' . self::MAX_LIMIT . '.',
                400
            );
        }

        if (!\BCC\Core\Security\Throttle::allow('sitemap_index', self::RATE_LIMIT, self::RATE_WINDOW)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please wait a moment.', 429);
        }

        $index = Plugin::instance()->publicProfileIndex();
        $page  = match ($kind) {
            'members'       => $index->membersAfter($after, $limit),
            'pages'         => $index->pagesAfter($after, $limit),
            'groups'        => $index->groupsAfter($after, $limit),
            'announcements' => $index->announcementsAfter($after, $limit),
            'blogs'         => $index->blogsAfter($after, $limit),
        };
        if ($page === null) {
            $resp = ApiResponse::error('bcc_unavailable', 'The public index is temporarily unavailable.', 503);
            $resp->header('Cache-Control', 'no-store');
            return $resp;
        }

        $resp = ApiResponse::ok($page);
        $resp->header('Cache-Control', self::CACHE_CONTROL);
        $resp->header('Vary', 'Authorization, Cookie');

        return $resp;
    }
}
