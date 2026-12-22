<?php
/**
 * CorsHandler — the single CORS authority for every WordPress REST route.
 *
 * Allowlist sourced from the BCC_FRONTEND_ORIGIN constant, parsed in
 * exactly one place: {@see FrontendOrigin}. This class never re-splits,
 * re-prefixes or re-canonicalises the constant — it asks FrontendOrigin
 * whether an Origin matches and echoes what comes back.
 *
 * The rules themselves (allowed methods and headers, max-age, route
 * detection, the allow/deny decision) live in {@see CorsPolicy}, which has
 * no WordPress dependency, so `includes/early-preflight.php` can answer a
 * preflight with the same rules before WordPress loads. This class owns
 * WHEN they apply: the hooks, the priorities and sending the headers.
 *
 * ## The bug this closes
 *
 * WordPress core registers `rest_send_cors_headers()` on
 * `rest_pre_serve_request` at priority 10, from inside
 * `rest_api_default_filters()` (wp-includes/rest-api.php:252, hooked to
 * `rest_api_init` at 10). That callback reflects ANY `Origin` back as
 * `Access-Control-Allow-Origin` with `Access-Control-Allow-Credentials:
 * true`, against no allowlist, on EVERY REST route.
 *
 * This class used to guard only `/bcc/v1/*` and `/bcc-trust/v1/*` and to
 * run at the same priority 10 — but registered at plugin-load time, i.e.
 * BEFORE core, so core ran second and won. Verified on production
 * 2026-08-19: `https://evil.example.com` was echoed back from
 * `/wp-json/wp/v2/types` with credentials.
 *
 * Three changes close it, and all three are load-bearing:
 *
 *   1. Core's emitter is REMOVED (`removeCoreCorsHeaders()`), rather than
 *      raced and cleaned up after.
 *   2. Ownership is EVERY REST route, not the two BCC namespaces.
 *   3. This class runs LAST on `rest_pre_serve_request`
 *      (`FINAL_AUTHORITY_PRIORITY`), stripping every header it owns before
 *      deciding, so a third-party plugin cannot re-add an unsafe one.
 *
 * ## No credentials, ever
 *
 * `Access-Control-Allow-Credentials` is deliberately never emitted. The
 * headless chain is Bearer-only: every WordPress-bound request from the
 * frontend sets `credentials: "omit"` (bcc-frontend/src/lib/api/client.ts
 * :100,486). The `credentials: "include"` calls in that file target
 * same-origin `/api/auth/*` Next.js routes and never reach WordPress. The
 * header is on {@see CorsPolicy::MANAGED_HEADERS} precisely BECAUSE we never
 * send it — core does, and stripping is the only way to be sure it is gone.
 *
 * ## Hook points
 *
 *   1. `init` priority 1 — preflight OPTIONS short-circuit, before WP
 *      routing, so the OPTIONS never reaches the REST stack. Only for
 *      requests that carry an `Origin` AND resolve to a REST route:
 *      an Origin-less OPTIONS is not a CORS preflight and is left to WP's
 *      `Allow:` handling, and an ordinary page request resolves to no
 *      route at all. When wp-config.php loads the early file, most
 *      preflights are answered there and never get here.
 *   2. `rest_api_init` priority 11 — core-emitter removal. Must be 11:
 *      core adds the filter at 10 on the same hook, so removing any
 *      earlier is a silent no-op.
 *   3. `rest_pre_serve_request` at PHP_INT_MAX — the response headers.
 *
 * Browsers reject duplicate `Access-Control-Allow-*` values, so the
 * strip-then-emit order in {@see self::emit()} is critical.
 *
 * Configuration example (wp-config.php):
 *
 *   define('BCC_FRONTEND_ORIGIN',
 *       'https://bluecollarcrypto.io' .
 *       ',regex:^https://bcc-frontend-[a-z0-9]{9}-phillip-simon-s-projects\.vercel\.app$'
 *
 *   ⚠ The regex shape is restricted (F-121, FrontendOrigin::isSafePreviewPattern):
 *   an exact-length hash slot and a literal team slug. The old example
 *   `[a-z0-9]+` matched an attacker's git-branch alias
 *   (bcc-frontend-git-phillip-simon-s-projects.vercel.app from a project in
 *   THEIR OWN team "simon-s-projects") and is now ignored.
 *   );
 *
 * @package BCC\Trust\Core\Support
 * @since V1 (2026-04, Phase 2 hardening)
 */

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class CorsHandler
{
    /**
     * Priority for the response-header callback on `rest_pre_serve_request`.
     *
     * Last, deliberately. Core's emitter is already gone by then, but a
     * third-party plugin registering on the same hook is not — and running
     * after it is what makes {@see CorsPolicy::MANAGED_HEADERS} stripping mean
     * something.
     */
    public const FINAL_AUTHORITY_PRIORITY = PHP_INT_MAX;

    /**
     * Priority at which the core-CORS removal runs on `rest_api_init`.
     *
     * WordPress registers `rest_send_cors_headers` from inside
     * `rest_api_default_filters()`, which is hooked to `rest_api_init` at
     * priority 10 (wp-includes/default-filters.php:532). The removal must
     * therefore run AFTER that — 11 is the first priority that qualifies.
     * Removing earlier is a silent no-op: the filter does not exist yet,
     * `remove_filter()` returns false, and core re-adds it moments later.
     */
    public const CORE_CORS_REMOVAL_PRIORITY = 11;

    /**
     * Priority at which WordPress core registers `rest_send_cors_headers`
     * on `rest_pre_serve_request` — `add_filter()`'s default, i.e. 10
     * (wp-includes/rest-api.php:252). `remove_filter()` matches on
     * (hook, callback, priority), so this value must be exact: passing
     * any other priority removes nothing and returns false.
     */
    public const CORE_CORS_PRIORITY = 10;

    /** Guards against double registration — two registrations would emit
     *  duplicate CORS headers, which is itself a spec violation. */
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        // Preflight OPTIONS — short-circuit before WP routing.
        add_action('init', [self::class, 'handlePreflight'], 1);

        // Take core OUT of the CORS business entirely.
        add_action(
            'rest_api_init',
            [self::class, 'removeCoreCorsHeaders'],
            self::CORE_CORS_REMOVAL_PRIORITY
        );

        // Actual REST response. LAST on the hook, so anything another
        // plugin emits is still stripped even though core no longer does.
        add_filter(
            'rest_pre_serve_request',
            [self::class, 'sendCorsHeaders'],
            self::FINAL_AUTHORITY_PRIORITY,
            3
        );
    }

    /**
     * `rest_api_init` callback. An action callback must return nothing, so
     * the removal's result — which is worth asserting on — lives on
     * {@see self::detachCoreCorsEmitter()} instead of being swallowed here.
     */
    public static function removeCoreCorsHeaders(): void
    {
        self::detachCoreCorsEmitter();
    }

    /**
     * Detach WordPress core's REST CORS emitter.
     *
     * Deliberately narrow: this removes exactly one callback from exactly
     * one hook at exactly one priority. `rest_handle_options_request` and
     * every other core REST filter are left alone — only the header
     * emitter goes.
     *
     * @return bool True when the callback was present and removed. False
     *              means core's filter was not registered at the expected
     *              priority, which is a contract change worth failing a
     *              test over.
     */
    public static function detachCoreCorsEmitter(): bool
    {
        return remove_filter(
            'rest_pre_serve_request',
            'rest_send_cors_headers',
            self::CORE_CORS_PRIORITY
        );
    }

    /** Test seam: forget that register() ran. */
    public static function resetRegistrationForTests(): void
    {
        self::$registered = false;
    }

    public static function handlePreflight(): void
    {
        if (self::requestMethod() !== 'OPTIONS') {
            return;
        }

        // No Origin => not a CORS preflight. Leave WP's normal OPTIONS
        // handling (which advertises `Allow:`) alone.
        if (self::requestOrigin() === null) {
            return;
        }

        if (!CorsPolicy::ownsRoute(self::routeFromRequestUri())) {
            return;
        }

        // Allowed or denied, the answer is decided here — a denied
        // preflight terminates with 204 and NO Access-Control-* headers
        // rather than falling through to WP.
        self::emit(CorsPolicy::preflightHeaders(self::requestOrigin(), headers_list()));

        status_header(204);

        // Defensive: a 204 response should have an empty body. If a
        // plugin echoed during plugins_loaded (page-hit counters,
        // debug bars, sloppy auto-loaders), that output is buffered
        // and would tail the 204 status line. Browsers ignore the
        // body for preflight, but well-formed > tolerated.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        exit;
    }

    /**
     * Hooked LAST on `rest_pre_serve_request`. WP passes
     * `($served, $result, $request, $server)`; we take the first three and
     * mutate none of them — the return value is a pass-through so we never
     * short-circuit serving.
     *
     * @param  bool  $served  whether the request has already been served
     * @param  mixed $result  the WP_REST_Response being served
     * @param  mixed $request the WP_REST_Request that produced it
     * @return bool           pass-through
     */
    public static function sendCorsHeaders(bool $served, $result = null, $request = null): bool
    {
        if (!CorsPolicy::ownsRoute(self::routeFor($result, $request))) {
            return $served;
        }

        self::emit(CorsPolicy::responseHeaders(self::requestOrigin(), headers_list()));

        return $served;
    }

    /**
     * Strip every header we own, then send the decision. In that order: a
     * header core or another plugin already set must not survive beside ours.
     *
     * @param list<string> $lines
     */
    private static function emit(array $lines): void
    {
        foreach (CorsPolicy::MANAGED_HEADERS as $name) {
            header_remove($name);
        }
        foreach ($lines as $line) {
            header($line);
        }
    }

    /**
     * The REST route for the in-flight response. `WP_REST_Request::get_route()`
     * is the reliable source — it is populated even for 404s and for the
     * namespace index, where `WP_REST_Response::get_matched_route()` is
     * empty or root-shaped.
     *
     * @param mixed $result
     * @param mixed $request
     */
    private static function routeFor($result, $request): string
    {
        if ($request instanceof \WP_REST_Request) {
            $route = $request->get_route();
            if ($route !== '') {
                return $route;
            }
        }

        if ($result instanceof \WP_REST_Response) {
            $matched = $result->get_matched_route();
            if (is_string($matched) && $matched !== '') {
                return $matched;
            }
        }

        return self::routeFromRequestUri();
    }

    /** The REST route in the request URI, or `''` when it is not a REST request. */
    private static function routeFromRequestUri(): string
    {
        return CorsPolicy::routeFromRequestUri(
            CorsPolicy::requestUri($_SERVER),
            rest_get_url_prefix()
        );
    }

    private static function requestMethod(): string
    {
        return isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper($_SERVER['REQUEST_METHOD'])
            : '';
    }

    /** Raw `Origin` request header, or null when absent/empty. */
    private static function requestOrigin(): ?string
    {
        return CorsPolicy::requestOrigin($_SERVER);
    }
}
