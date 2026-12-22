<?php
/**
 * CorsPolicy — the CORS rules for every WordPress REST route, as pure
 * functions: which requests are ours, which origins are allowed, and the
 * exact header lines the answer carries.
 *
 * Two callers, one set of rules:
 *
 *   - {@see CorsHandler}, on WordPress's hooks (every REST response, and
 *     any preflight that reached WordPress);
 *   - `includes/early-preflight.php`, from wp-config.php, before WordPress
 *     loads and so before a database connection is opened.
 *
 * ⚠ KEEP THIS FILE FREE OF WORDPRESS. The early caller runs before any
 * WordPress function exists; a call to one here would send every preflight
 * back to a full WordPress boot. It also emits nothing itself: it returns
 * header lines, and the callers send them. The only class it may use is
 * {@see FrontendOrigin}, which the early caller loads beside it.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class CorsPolicy
{
    /**
     * Browser preflight cache window (seconds). 7200 = 2 hours, the most
     * Chromium honours; a larger value is clamped to it.
     *
     * ⚠ Removing an origin from BCC_FRONTEND_ORIGIN is NOT an immediate
     * cut-off. A browser that already holds a cached answer can keep SENDING
     * requests from that origin for up to this long, and WordPress still
     * runs them if they carry a valid token. Only READING the answer is
     * blocked at once, because the browser checks
     * `Access-Control-Allow-Origin` on every actual response. To stop the
     * requests themselves, revoke the sessions.
     *
     * Adding is immediate: a denied preflight is not cached, and a method or
     * header the cached answer does not list triggers a new preflight.
     */
    public const PREFLIGHT_MAX_AGE = 7200;

    /** Methods accepted across BCC routes. Mirrors what register_rest_route declares. */
    public const ALLOWED_METHODS = 'GET, POST, PATCH, PUT, DELETE, OPTIONS';

    /** Headers the frontend is allowed to send on a cross-origin request.
     *  `Authorization` is the whole point — the chain is Bearer-only.
     *  `Sentry-Trace` + `Baggage` are injected by `@sentry/nextjs` for
     *  distributed tracing on requests matching `tracePropagationTargets` in
     *  `bcc-frontend/src/instrumentation-client.ts`. They are not "simple" CORS
     *  headers, so the browser issues a preflight and blocks the request when
     *  they are not on the allowlist — surfacing as "Failed to fetch" with no
     *  further detail. */
    public const ALLOWED_HEADERS = 'Authorization, Content-Type, X-WP-Nonce, X-Requested-With, Sentry-Trace, Baggage';

    /** Phase 4c: let the cross-origin frontend READ the correlation id off the
     *  response (X-Request-Id, emitted by Envelope) so a frontend error can be
     *  tied back to the server logs. Exposed (readable), not allowed (inbound)
     *  — the client does not send it, avoiding a CORS preflight on otherwise-
     *  simple anonymous GETs. */
    public const EXPOSED_HEADERS = 'X-Request-Id';

    /**
     * Every response header the CORS authority takes ownership of on a REST
     * route. Removed unconditionally before any decision is sent, so a
     * header emitted by core — or by a third party on an earlier priority —
     * cannot survive into the response.
     *
     * `Access-Control-Allow-Credentials` is listed precisely BECAUSE it is
     * never sent: core sends it, and stripping is the only way to be sure it
     * is gone.
     *
     * `Access-Control-Expose-Headers` is on the list because
     * `WP_REST_Server::serve_request()` emits it unconditionally, before
     * dispatch and regardless of Origin. It is inert without an ACAO, but
     * leaving it behind means a denied response still carries an
     * `Access-Control-*` header — and makes the OPTIONS and GET paths
     * disagree, since a short-circuited preflight never runs that
     * preamble. Strip it so "denied" means literally no CORS output.
     */
    public const MANAGED_HEADERS = [
        'Access-Control-Allow-Origin',
        'Access-Control-Allow-Credentials',
        'Access-Control-Allow-Methods',
        'Access-Control-Allow-Headers',
        'Access-Control-Expose-Headers',
        'Access-Control-Max-Age',
    ];

    /**
     * Don't let edge / reverse-proxy caches (LiteSpeed, Cloudflare,
     * Varnish) store the preflight. They cache by URL including the
     * query string, so a single stale entry made before
     * BCC_FRONTEND_ORIGIN was configured (or before the plugin
     * loaded) would lock out every subsequent OPTIONS to that exact
     * URL with a no-CORS response. Access-Control-Max-Age is the
     * BROWSER preflight cache (different layer); this is the
     * SERVER-side cache prevention.
     */
    private const PREFLIGHT_CACHE_CONTROL = 'Cache-Control: no-store, no-cache, must-revalidate';

    /**
     * The one CORS decision, as header lines: the full allowed set for an
     * allowlisted origin, or nothing but `Vary`.
     *
     * `Vary: Origin` is returned on BOTH branches: a shared cache that
     * stored an allowed response must not replay it to a denied origin,
     * and vice versa.
     *
     * The caller removes {@see self::MANAGED_HEADERS} first, then sends
     * these. Browsers reject duplicate `Access-Control-Allow-*` values.
     *
     * @param  string|null  $requestOrigin the request's Origin, or null
     * @param  list<string> $sentHeaders   header lines already on the response
     * @return list<string>
     */
    public static function responseHeaders(?string $requestOrigin, array $sentHeaders): array
    {
        $lines  = [self::varyOnOrigin($sentHeaders)];
        $origin = self::allowedOrigin($requestOrigin);
        if ($origin === null) {
            // Denied, malformed, missing, or `null`: reflect nothing.
            return $lines;
        }

        $lines[] = 'Access-Control-Allow-Origin: ' . $origin;
        $lines[] = 'Access-Control-Allow-Methods: ' . self::ALLOWED_METHODS;
        $lines[] = 'Access-Control-Allow-Headers: ' . self::ALLOWED_HEADERS;
        $lines[] = 'Access-Control-Expose-Headers: ' . self::EXPOSED_HEADERS;
        $lines[] = 'Access-Control-Max-Age: ' . self::PREFLIGHT_MAX_AGE;

        // Access-Control-Allow-Credentials is deliberately absent. See the
        // CorsHandler docblock — the headless chain is Bearer-only and sets
        // `credentials: "omit"`. Do not "restore" it.
        return $lines;
    }

    /**
     * {@see self::responseHeaders()} plus the server-side cache prevention a
     * preflight answer needs.
     *
     * @param  string|null  $requestOrigin
     * @param  list<string> $sentHeaders
     * @return list<string>
     */
    public static function preflightHeaders(?string $requestOrigin, array $sentHeaders): array
    {
        return [...self::responseHeaders($requestOrigin, $sentHeaders), self::PREFLIGHT_CACHE_CONTROL];
    }

    /**
     * Which REST routes the CORS authority covers: ALL of them.
     *
     * This used to be `isBccRoute()` — a substring test for the two BCC
     * namespaces. That was wrong twice over:
     *
     *   1. Scope. Core's `rest_send_cors_headers` reflected ANY Origin with
     *      credentials on EVERY REST route, so leaving `/wp-json/` and
     *      `/wp/v2/*` to "core's behaviour" left the hole open on exactly
     *      the routes no BCC code guarded. Verified on production
     *      2026-08-19: `evil.example.com` was echoed back from
     *      `/wp-json/wp/v2/types`.
     *   2. Coupling. An earlier draft of this fix delegated the gate to
     *      `EdgeCache::appliesTo()`, i.e. let a CACHE policy decide a
     *      SECURITY boundary. A future narrowing of the cache exclusion
     *      would then silently re-open CORS. The two answers coincide
     *      today; they are not the same question, so they do not share a
     *      predicate. This one is deliberately standalone.
     *
     * The empty string is the one thing out of scope, and it means "no REST
     * route could be resolved from this request". On `rest_pre_serve_request`
     * that never happens — `WP_REST_Request::get_route()` is populated even
     * for 404s and for the index. On a preflight it is how an ordinary page
     * request looks, which is what keeps non-REST OPTIONS traffic on
     * WordPress's own handling.
     */
    public static function ownsRoute(string $route): bool
    {
        return $route !== '';
    }

    /**
     * Recover a REST route (`/bcc/v1/…`) from a raw request URI, for the
     * preflight path where no WP_REST_Request exists yet. Handles both
     * addressing forms: pretty (`/wp-json/bcc/v1/x`) and plain-permalink
     * (`/?rest_route=/bcc/v1/x`). Returns `''` when the URI is not a REST
     * request at all.
     *
     * Deliberately permissive about WHERE the REST prefix sits in the path
     * (sub-directory installs put it after the site path). The only cost of
     * a false positive is that an OPTIONS request to a non-REST URL that
     * happens to contain `/wp-json/` answers 204 — no data crosses. A false
     * NEGATIVE, by contrast, is what left the namespace index on core's
     * reflected headers, so err permissive here.
     *
     * @param string $uri        REQUEST_URI, raw
     * @param string $restPrefix what `rest_get_url_prefix()` returns
     */
    public static function routeFromRequestUri(string $uri, string $restPrefix): string
    {
        if ($uri === '') {
            return '';
        }

        $parts = self::parseUri($uri);

        $query = $parts['query'] ?? '';
        if ($query !== '') {
            $params = [];
            parse_str($query, $params);
            $restRoute = $params['rest_route'] ?? null;
            if (is_string($restRoute) && $restRoute !== '') {
                return self::normalizeRoute($restRoute);
            }
        }

        $path = $parts['path'] ?? '';
        if ($path === '') {
            return '';
        }

        $prefix = '/' . trim($restPrefix, '/') . '/';
        $at     = strpos($path, $prefix);
        if ($at === false) {
            return '';
        }

        return self::normalizeRoute(substr($path, $at + strlen($prefix) - 1));
    }

    /**
     * Raw `Origin` request header, or null when absent/empty.
     *
     * @param array<array-key, mixed> $server $_SERVER
     */
    public static function requestOrigin(array $server): ?string
    {
        $origin = $server['HTTP_ORIGIN'] ?? null;
        if (!is_string($origin)) {
            return null;
        }
        $origin = trim($origin);

        return $origin === '' ? null : $origin;
    }

    /**
     * Raw request URI, or `''`.
     *
     * @param array<array-key, mixed> $server $_SERVER
     */
    public static function requestUri(array $server): string
    {
        $uri = $server['REQUEST_URI'] ?? null;

        return is_string($uri) ? $uri : '';
    }

    /**
     * Resolve the request's Origin against the BCC_FRONTEND_ORIGIN
     * allowlist. Returns the matched origin to echo back, or null
     * when no match (or no allowlist configured).
     *
     * The allowlist grammar (exact origins vs `regex:` patterns) and
     * the exact-then-regex resolution order are owned by
     * {@see FrontendOrigin} — the single parser of the constant. Do not
     * re-implement the split here: CORS is the one consumer that may
     * consider regex entries at all, and keeping the rules in one place
     * is what stops it drifting from the JWT-audience and redirect
     * consumers, which must only ever see concrete origins.
     */
    private static function allowedOrigin(?string $requestOrigin): ?string
    {
        if ($requestOrigin === null || !FrontendOrigin::isConfigured()) {
            return null;
        }

        return FrontendOrigin::match($requestOrigin);
    }

    /**
     * Merge `Origin` into whatever `Vary` is already on the response
     * instead of replacing it — core appends `Vary: Origin` as a second
     * header line, and other layers may have added `Accept-Encoding` etc.
     * A single collapsed header is what caches actually want.
     *
     * @param list<string> $sentHeaders
     */
    private static function varyOnOrigin(array $sentHeaders): string
    {
        $tokens = ['origin' => 'Origin'];

        foreach ($sentHeaders as $line) {
            if (stripos($line, 'Vary:') !== 0) {
                continue;
            }
            foreach (explode(',', substr($line, 5)) as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                $tokens[strtolower($token)] ??= $token;
            }
        }

        return 'Vary: ' . implode(', ', array_values($tokens));
    }

    /**
     * The path and query of a request URI, read the way WordPress's
     * `wp_parse_url()` reads them. PHP's own `parse_url()` refuses some
     * valid relative URIs (a path that ends in `:80`, for one), so a stand-in
     * scheme and host go in front first, exactly as WordPress does.
     *
     * @return array{path?: string, query?: string}
     */
    private static function parseUri(string $uri): array
    {
        if (str_starts_with($uri, '//')) {
            $uri = 'placeholder:' . $uri;
        } elseif (str_starts_with($uri, '/')) {
            $uri = 'placeholder://placeholder' . $uri;
        }

        $parts = parse_url($uri);

        return is_array($parts) ? $parts : [];
    }

    /** Leading slash, no trailing slash — the shape WP_REST_Request uses. */
    private static function normalizeRoute(string $route): string
    {
        $route = '/' . ltrim($route, '/');

        return $route === '/' ? '/' : rtrim($route, '/');
    }
}
