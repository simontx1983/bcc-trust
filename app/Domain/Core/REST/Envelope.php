<?php

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\ApiResponse;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Response envelope wrapper for the BCC REST API.
 *
 * Per docs/api-contract-v1.md §1.4 / §1.5, every response under
 * /wp-json/bcc/v1/ and /wp-json/bcc-trust/v1/ MUST be enveloped:
 *
 *   Success: { data: <payload>, _meta: { ... } }
 *   Error:   { error: { code, message, status, data? }, _meta: { ... } }
 *
 * The `_meta` this class builds (buildMeta) is { version, request_id }, on
 * the success wrap AND on a re-shaped WP-style error. Envelopes a handler
 * already built (ApiResponse::ok/error, legacy { success }) pass through
 * byte-identical — this class never adds keys to someone else's `_meta`.
 *
 * The frontend's bccFetch wrapper (bcc-frontend/src/lib/api/client.ts)
 * relies on this shape for envelope-vs-error discrimination. Without
 * the envelope, the client throws bcc_invalid_envelope on every read.
 *
 * Legacy shape (recognized, not produced):
 *   bcc-trust/v1 also accepts the older { success: true, data: ... }
 *   envelope emitted directly via WP_REST_Response by several
 *   trust-era handlers (TrustRestController, XController,
 *   GitHubController, UserStatusController).
 *   The frontend's bcc-trust-client.ts isTrustEnvelope() understands
 *   that shape; this wrapper recognizes it in isAlreadyEnveloped()
 *   so the response is not nest-wrapped into
 *   { data: { success: true, data: ... }, _meta: ... } — which would
 *   silently fail every trust client call.
 *
 * This class hooks rest_post_dispatch to wrap responses uniformly.
 * Endpoints that already return an enveloped shape are detected and
 * passed through unchanged (idempotent).
 */
final class Envelope
{
    private const NAMESPACES = ['/bcc/v1/', '/bcc-trust/v1/'];

    public static function init(): void
    {
        // Priority 999 so this runs AFTER any endpoint-level transformation
        // hooks (which use the default priority 10).
        add_filter('rest_post_dispatch', [self::class, 'wrap'], 999, 3);
    }

    /**
     * @param mixed $response
     * @param \WP_REST_Server $server
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @return mixed
     */
    public static function wrap($response, \WP_REST_Server $server, \WP_REST_Request $request)
    {
        if (!($response instanceof \WP_REST_Response)) {
            return $response;
        }

        $route = $request->get_route();
        if (!self::isOurNamespace($route)) {
            return $response;
        }

        // Phase 4c: surface the request-correlation id as a response header on
        // EVERY BCC response — success, error, and already-enveloped — so a
        // client/proxy can log it even on a shape whose _meta has no request_id
        // (ApiResponse::ok/error) or that has no _meta at all (legacy { success }).
        if (class_exists(\BCC\Core\Http\RequestContext::class)) {
            $response->header('X-Request-Id', \BCC\Core\Http\RequestContext::requestId());
        }

        $data   = $response->get_data();
        $status = (int) $response->get_status();

        // Text a member typed leaves the API as typed: WordPress stores it
        // entity-encoded ("&amp;"), and the website draws what it is given as
        // text. Success answers only, so an error's own wording is never
        // rewritten. See PlainTextFields for the list of keys and why.
        if ($status >= 200 && $status < 300 && is_array($data)) {
            $data = PlainTextFields::inResponse($data);
            $response->set_data($data);
        }

        // Phase 6: on a rate-limit 429, advertise backoff guidance — Retry-After
        // + X-RateLimit-* headers and an optional data.retry_after_seconds
        // (contract §1.3 / §1.4.4) — sourced from the throttle call that denied
        // this request, so every throttled endpoint gets it without threading
        // limit/window through each call site. Runs before the already-enveloped
        // pass-through because the canonical error shape is enveloped.
        // bcc-core is a hard dependency and merges before bcc-trust (PR order),
        // so Throttle::lastDenial() is always present at runtime; class_exists
        // guards only the bcc-core-absent degradation case.
        //
        // ⚠ Only for a 429 that did NOT set its own Retry-After. An endpoint
        // that knows its exact wait (the 7-day handle cooldown, F-333) is not
        // a throttle denial, and lastDenial() then describes some EARLIER
        // throttle call in the request (the shared me_write bucket, 60 s),
        // which used to overwrite the real wait with "60" (account-flows
        // review, F-294).
        //
        // F-289: the wait advertised is the time LEFT on the bucket that
        // refused, not its window. A sliding-window bucket can need anything
        // from 0 up to two windows, so the window was wrong both ways, and
        // a retry that comes too early on a counting bucket extends the block.
        // bcc-core records it with the denial (`retry_after`, solved exactly
        // by RateLimiter::retryAfterByKey()); the seconds since come off. An
        // older bcc-core records no `retry_after`, and the window stays the
        // fallback. Since F-289 bcc-core also records ONLY denials, so a 429
        // no throttle caused (the captcha step-up's bcc_captcha_required, with
        // every bucket having let the request through) gets nothing injected.
        //
        // F-391: bcc-trust's own RateLimiter::allow() records its denials in
        // the same shape, and latestDenial() picks whichever refused.
        $ownRetryAfter = isset($response->get_headers()['Retry-After']);
        if ($status === 429 && !$ownRetryAfter) {
            $denial = self::latestDenial();
            if (is_array($denial)) {
                $window     = max(1, (int) ($denial['window'] ?? 60));
                $limit      = max(0, (int) ($denial['limit'] ?? 0));
                $since      = max(0, time() - (int) ($denial['at'] ?? time()));
                $retryAfter = max(1, (int) ($denial['retry_after'] ?? $window) - $since);
                $response->header('Retry-After', (string) $retryAfter);
                $response->header('X-RateLimit-Limit', (string) $limit);
                $response->header('X-RateLimit-Remaining', '0');
                $response->header('X-RateLimit-Reset', (string) (time() + $retryAfter));

                if (is_array($data) && isset($data['error']) && is_array($data['error'])) {
                    $errData = (isset($data['error']['data']) && is_array($data['error']['data']))
                        ? $data['error']['data']
                        : [];
                    $errData['retry_after_seconds'] = $retryAfter;
                    $data['error']['data'] = $errData;
                    $response->set_data($data);
                }
            }
        }

        // F-288: a 401 `bcc_unauthorized` on a request whose PRESENTED bearer
        // token failed says why (contract §1.4.3): `bcc_token_expired` (a
        // plain expiry — refresh and retry) or `bcc_token_invalid` (malformed,
        // revoked, signed out, superseded — sign out). No token presented
        // keeps `bcc_unauthorized`; a public route that served the anonymous
        // view is untouched (it isn't a 401). Status and shape are unchanged.
        // Not on POST /auth/refresh itself: its 401 means "this token can't
        // be refreshed" — relabelling a past-grace expiry as
        // bcc_token_expired ("refresh and retry") would send a
        // contract-following client round in a loop. The route is
        // lowercased first (F-337: REST routes match case-insensitively).
        if ($status === 401
            && rtrim(strtolower($route), '/') !== '/bcc/v1/auth/refresh'
            && is_array($data)
            && is_array($data['error'] ?? null)
            && ($data['error']['code'] ?? null) === 'bcc_unauthorized'
        ) {
            $failure = \BCC\Trust\Core\Support\BearerAuth::presentedTokenFailure();
            if ($failure === \BCC\Trust\Core\Support\BearerAuth::TOKEN_UNAVAILABLE) {
                // F-462: the token's revocation state could not be read. It is
                // neither expired nor invalid, and saying "invalid" would make the
                // app sign the member out (#673), so it is the same 503 that
                // BearerAuth::refuseUnknownTokenState() gives at the door (this
                // catches a request that reached a handler without that check,
                // such as an internal dispatch).
                $data['error']['code']    = 'bcc_unavailable';
                $data['error']['message'] = \BCC\Trust\Core\Support\BearerAuth::UNAVAILABLE_MESSAGE;
                $data['error']['status']  = 503;
                $response->set_data($data);
                $response->set_status(503);
                $response->header('Cache-Control', 'private, no-store');
            } elseif ($failure !== null) {
                $expired = $failure === \BCC\Trust\Core\Support\BearerAuth::TOKEN_EXPIRED;
                $data['error']['code']    = $expired ? 'bcc_token_expired' : 'bcc_token_invalid';
                $data['error']['message'] = $expired
                    ? 'Your session has expired. Refresh it and try again.'
                    : 'Your session is no longer valid. Please sign in again.';
                $response->set_data($data);
            }
        }

        // Phase 6: ETag / If-None-Match for cacheable reads (cards, feed, …).
        // Any GET 200 that opted into caching (Cache-Control max-age>0) gets a
        // content-hash ETag; a matching If-None-Match short-circuits to 304 with
        // no body (saves the payload transfer on an unchanged refetch). The ETag
        // IS a hash of the `data` payload, so it can NEVER serve stale content;
        // `_meta` is excluded (version/reaction_types are stable and the request
        // id lives in the X-Request-Id header, which would otherwise vary the tag).
        if (
            $status === 200
            && $request->get_method() === 'GET'
            && is_array($data)
            && array_key_exists('data', $data)
            && self::isEtagEligible($response)
        ) {
            $etag = '"' . md5((string) wp_json_encode($data['data'])) . '"';
            $response->header('ETag', $etag);

            $ifNoneMatch = $request->get_header('If-None-Match');
            if (is_string($ifNoneMatch) && trim($ifNoneMatch) === $etag) {
                $response->set_status(304);
                $response->set_data(null);
                return $response;
            }
        }

        // Already enveloped — pass through.
        if (self::isAlreadyEnveloped($data)) {
            return $response;
        }

        // Error path: WP-style { code, message, data: { status } } → contract
        // shape { error: { code, message, status, data? } }.
        if ($status >= 400 && self::looksLikeWpError($data)) {
            $response->set_data([
                'error' => [
                    'code'    => (string) $data['code'],
                    'message' => (string) ($data['message'] ?? ''),
                    'status'  => $status,
                    'data'    => $data['data'] ?? null,
                ],
                '_meta' => self::buildMeta(),
            ]);
            return $response;
        }

        // Success path: wrap.
        $response->set_data([
            'data'  => $data,
            '_meta' => self::buildMeta(),
        ]);

        return $response;
    }

    /**
     * F-391: the rate-limit denial that refused this request, or null.
     *
     * Two limiters record one: bcc-core's Throttle (most routes, and the
     * permission-stage buckets) and bcc-trust's RateLimiter::allow() (watch,
     * unwatch, user status, X share). Both record only denials. If both did in
     * one request, the later one is what refused it; on the same second the
     * RateLimiter one wins, because its calls run inside handlers, after the
     * permission stage. bcc-core may be absent (degradation), so Throttle is
     * feature-detected.
     *
     * @return array<string, mixed>|null
     */
    private static function latestDenial(): ?array
    {
        $core = class_exists(\BCC\Core\Security\Throttle::class)
            ? \BCC\Core\Security\Throttle::lastDenial()
            : null;
        $trust = RateLimiter::lastDenial();

        if (!is_array($core)) {
            return $trust;
        }
        if ($trust === null) {
            return $core;
        }
        return $trust['at'] >= (int) ($core['at'] ?? 0) ? $trust : $core;
    }

    private static function isOurNamespace(string $route): bool
    {
        // F-337: WordPress dispatches routes case-INSENSITIVELY
        // (WP_REST_Server::match_request_to_handler, '@^…$@i'), so
        // /BCC/v1/… reaches a bcc/v1 handler; it must be enveloped too.
        $route = strtolower($route);
        foreach (self::NAMESPACES as $prefix) {
            if (strpos($route, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a response opted into caching (Cache-Control max-age>0, and not
     * no-store/no-cache) and is therefore eligible for a content-hash ETag.
     */
    private static function isEtagEligible(\WP_REST_Response $response): bool
    {
        $cc = '';
        foreach ($response->get_headers() as $name => $value) {
            if (strtolower((string) $name) === 'cache-control') {
                $cc = strtolower(is_array($value) ? implode(',', $value) : (string) $value);
                break;
            }
        }
        if ($cc === '' || strpos($cc, 'no-store') !== false || strpos($cc, 'no-cache') !== false) {
            return false;
        }
        return preg_match('/max-age=[1-9][0-9]*/', $cc) === 1;
    }

    /**
     * @param mixed $data
     */
    private static function isAlreadyEnveloped($data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        // Canonical success envelope marker: { data, _meta }.
        if (array_key_exists('data', $data) && array_key_exists('_meta', $data)) {
            return true;
        }

        // Canonical error envelope marker: { error: { code, message, status, ... } }.
        if (
            isset($data['error'])
            && is_array($data['error'])
            && isset($data['error']['code'], $data['error']['message'], $data['error']['status'])
        ) {
            return true;
        }

        // Legacy bcc-trust/v1 success envelope: { success: true, data: ... }.
        //
        // Predates the canonical { data, _meta } shape. Several handlers
        // (TrustRestController, XController, GitHubController,
        // UserStatusController) historically emit
        // this directly via WP_REST_Response. Recognize so wrap() does
        // not nest-wrap into { data: { success: true, data: ... }, _meta }
        // — which is the live regression this patch fixes (see commit log
        // for 2026-05-13 Phase α + the operational audit's V-07/V-29
        // entry). The frontend's bcc-trust-client.ts isTrustEnvelope()
        // expects this exact shape at the top level.
        //
        // Strictly bounded match: requires the literal boolean `true` on
        // `success`, a sibling `data` key, AND the absence of `_meta`.
        // This avoids accidental recognition of any future endpoint that
        // happens to include a `success` field inside its own payload —
        // the canonical envelope always carries `_meta`, so its presence
        // is the disambiguator.
        //
        // Do NOT loosen this rule. New endpoints should emit the
        // canonical { data, _meta } shape via ApiResponse::ok(); the
        // legacy shape is recognized for backwards compatibility only
        // and is not a contract option for new code.
        if (
            array_key_exists('success', $data)
            && $data['success'] === true
            && array_key_exists('data', $data)
            && !array_key_exists('_meta', $data)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param mixed $data
     */
    private static function looksLikeWpError($data): bool
    {
        return is_array($data)
            && isset($data['code'])
            && is_string($data['code']);
    }

    /**
     * `_meta` for envelopes this class builds: { version, request_id }.
     * `version` is ApiResponse::VERSION, so it can never drift from what
     * ApiResponse-built envelopes carry (contract §1.4).
     *
     * @return array{version: string, request_id: string}
     */
    private static function buildMeta(): array
    {
        return [
            'version'    => ApiResponse::VERSION,
            'request_id' => self::requestId(),
        ];
    }

    private static function requestId(): string
    {
        // The correlation id was bound at the REST boundary by bcc-core's
        // rest_pre_dispatch (from a client X-BCC-Request-Id or minted), so
        // _meta.request_id matches the X-Request-Id header and the server logs.
        // The `request_id` key is contract-stable — only its source changed.
        if (class_exists(\BCC\Core\Http\RequestContext::class)) {
            return \BCC\Core\Http\RequestContext::requestId();
        }

        // Defensive fallback only (bcc-core is a hard dependency, so this is
        // unreachable in practice) — keep the contract field populated.
        try {
            $requestId = bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            $requestId = (string) hexdec(uniqid());
        }

        return $requestId;
    }
}
