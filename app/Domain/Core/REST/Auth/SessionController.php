<?php
/**
 * SessionController — /auth session-lifecycle routes.
 *
 * Routes:
 *   - POST /auth/logout-everywhere — revoke every outstanding token
 *   - POST /auth/refresh           — silent-refresh an expired-OK JWT
 *   - GET  /auth/session           — validate the presented Bearer JWT and
 *                                     say whose session it is (no refresh grace)
 *   - POST /auth/logout            — sign out the presented Bearer JWT only
 *                                     (per-jti denylist); always 200
 *
 * Split out of AuthEndpoint (Phase 11 architecture split #3 of 4). Route
 * blocks + handler bodies are VERBATIM; shared helpers + constants moved
 * to AuthSupport. No token-version, revocation, or JWT logic changed.
 *
 * @package BCC\Trust\Core\REST\Auth
 * @since V1 (Phase 11 split — 2026-06)
 */

namespace BCC\Trust\Core\REST\Auth;

use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\JwtToken;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class SessionController
{
    public static function register(): void
    {
        $instance = new self();

        // POST /auth/logout-everywhere — destructive: invalidate every
        // outstanding token for the current user (including the one
        // making this request). Closes the §J / Track-F stolen-session
        // threat-model loop: the user can respond to a suspected
        // hijack by nuking all sessions, then sign back in fresh.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/logout-everywhere',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'logoutEverywhere'],
                'permission_callback' => '__return_true',
            ]
        );

        // POST /auth/refresh — exchange a (recently-expired-OK) JWT for
        // a fresh one. Survivability seam for mobile clients whose
        // backgrounded app exits the 7-day TTL window. Auth is checked
        // inside the handler via JwtToken::decodeForRefresh on the
        // Bearer token; no session cookie required.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/refresh',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'refresh'],
                'permission_callback' => '__return_true',
            ]
        );

        // GET /auth/session — server-side validation of a Bearer JWT for the
        // frontend's NextAuth `bcc-verified` provider, so it builds a session
        // from what the SERVER says the token is, never from a POST body.
        // Auth is decided inside the handler from the presented token itself.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/session',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'session'],
                'permission_callback' => '__return_true',
            ]
        );

        // POST /auth/logout — sign out THIS token (F-120). Before it, "sign
        // out" only cleared the browser's NextAuth cookie; a copied bearer
        // stayed valid until expiry. Auth is the presented token itself.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/logout',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'logout'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /** Per-TOKEN ceiling for GET /auth/session (calls arrive from one BFF IP). */
    public const SESSION_RATE_LIMIT = 60;

    /** Per-TOKEN ceiling for POST /auth/logout. */
    public const LOGOUT_RATE_LIMIT = 30;

    /**
     * The hourly counter behind the log lines about refused renewals. NOT on
     * bcc-core's health map, on purpose: most refusals are normal (a sign-in
     * ends), so they must never raise a degradation alert.
     */
    public const REFUSED_REFRESH_COUNTER = 'auth_refresh_refused';

    /** Why POST /auth/refresh refused => whether that is worth a warning. */
    public const REFUSED_REFRESH_KINDS = [
        'ended'        => false,
        'signed_out'   => false,
        'switched_off' => false,
        'replaced'     => false,
        'suspended'    => false,
        'invalid'      => false,
        'no_token'     => false,
        'limited'      => true,
        'unavailable'  => true,
        'no_handle'    => true,
    ];

    /** One line at the 1st, 10th, ... refusal of a kind per UTC hour, none in between. */
    private const REFUSED_REFRESH_LINES_AT = [1, 10, 100, 1000];

    /**
     * POST /auth/logout — sign out the PRESENTED Bearer token, and only it.
     *
     * Decodes the token itself (never the cookie session) with
     * decodeForRefresh(), so a token still inside its refresh-grace window —
     * one /auth/refresh would accept — is signed out too. A valid token's jti
     * is denylisted (JwtToken::logOut) until it could no longer be used:
     * afterwards it fails every authenticated route, /auth/refresh and
     * GET /auth/session with ERR_LOGGED_OUT. Other sessions of the same user
     * are untouched (that is POST /auth/logout-everywhere).
     *
     * Always 200 `{ ok: true }`, idempotent: logging out must never fail
     * visibly, and a missing, invalid or already-dead token has nothing left
     * to sign out. Per-token throttle (429), no-store + Vary: Authorization.
     */
    public function logout(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $token = BearerAuth::readBearerToken();
        if ($token === null) {
            return self::sessionHeaders(ApiResponse::ok(['ok' => true]));
        }

        if (!\BCC\Core\Security\Throttle::allow(
            'auth_logout',
            self::LOGOUT_RATE_LIMIT,
            60,
            'auth_logout:' . substr(hash('sha256', $token), 0, 32)
        )) {
            return self::sessionHeaders(ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429));
        }

        $decoded = JwtToken::decodeForRefresh($token);
        // F-462: whether this token is still live is unknown, or its sign-out
        // could not be recorded. Say so (503, try again) rather than claim a
        // sign-out that did not happen.
        if (!$decoded['ok'] && $decoded['error'] === JwtToken::ERR_STATE_UNAVAILABLE) {
            return self::stateUnavailable();
        }
        if ($decoded['ok']) {
            if (!JwtToken::logOut($decoded['payload'])) {
                return self::stateUnavailable();
            }
            Logger::audit('user_logout', [
                'user_id' => (int) ($decoded['payload']['user_id'] ?? 0),
            ]);
        }

        return self::sessionHeaders(ApiResponse::ok(['ok' => true]));
    }

    /**
     * GET /auth/session — whose session is this Bearer token?
     *
     * Validates the token PRESENTED in the Authorization header — read with
     * BearerAuth's own header reader and decoded with the canonical
     * JwtToken::decode() (signature, iss, aud, exp + 60 s skew, token-version
     * revocation; NOT decodeForRefresh's grace window). It deliberately does
     * NOT use get_current_user_id(): BearerAuth defers to any earlier auth, so
     * a request carrying a valid WP cookie plus a forged Bearer would read as
     * the cookie's user — exactly the "trust something other than the token"
     * this route exists to remove.
     *
     * 200 `{ user_id, handle, in_good_standing, expires_at }`:
     *   - handle: the CURRENT handle from user meta (the token's claim goes
     *     stale after a handle change);
     *   - in_good_standing: AuthSupport::resolveInGoodStanding — FAILS OPEN,
     *     so it is display state, never a security gate;
     *   - expires_at: the token's own `exp` (unix seconds). decode() accepts
     *     a token up to 60 s past it.
     * 401 `bcc_unauthorized` for a missing, malformed, invalid, expired or
     * revoked token, or a deleted user — one code, no reason (the reason goes
     * to the audit log only). 409 `bcc_invalid_state` when the user has no
     * handle. 429 per token, checked BEFORE decode.
     */
    public function session(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $token = BearerAuth::readBearerToken();
        if ($token === null) {
            return self::sessionUnauthorized('missing');
        }

        // Per-TOKEN bucket, before any decode work: every call arrives from
        // the frontend server's single egress IP, so a per-IP bucket would
        // be shared by all users. A hash, so the bucket key is not the token.
        // The key is passed EXPLICITLY (4th argument): without it, Throttle
        // folds an anonymous caller's IP subnet into the key, so the bucket
        // would really be per (token, IP) rather than per token.
        if (!\BCC\Core\Security\Throttle::allow(
            'auth_session',
            self::SESSION_RATE_LIMIT,
            60,
            'auth_session:' . substr(hash('sha256', $token), 0, 32)
        )) {
            return self::sessionHeaders(ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429));
        }

        $decoded = JwtToken::decode($token);
        if (!$decoded['ok'] && $decoded['error'] === JwtToken::ERR_STATE_UNAVAILABLE) {
            // F-462: unknown, not invalid. A 401 here would sign the app out.
            return self::stateUnavailable();
        }
        if (!$decoded['ok']) {
            return self::sessionUnauthorized($decoded['error']);
        }
        $payload = $decoded['payload'];

        $userId = (int) ($payload['user_id'] ?? 0);
        $exp    = (int) ($payload['exp'] ?? 0);
        if ($userId <= 0 || $exp <= 0 || !(get_userdata($userId) instanceof \WP_User)) {
            return self::sessionUnauthorized('user');
        }

        $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
        if ($handle === '') {
            return self::sessionHeaders(ApiResponse::error('bcc_invalid_state', 'Account is missing a handle — contact support.', 409));
        }

        return self::sessionHeaders(ApiResponse::ok([
            'user_id'          => $userId,
            'handle'           => $handle,
            'in_good_standing' => AuthSupport::resolveInGoodStanding($userId),
            // F-305: a suspended member signs in READ-ONLY; the client shows
            // the suspension notice from this flag. Every write gate refuses.
            'suspended'        => AuthSupport::resolveSuspended($userId),
            'can_moderate'     => AuthSupport::resolveCanModerate($userId),
            ...AuthSupport::termsPendingFlag($userId),
            'expires_at'       => $exp,
        ]));
    }

    /** One 401 for every rejection; the reason is logged, never returned. */
    private static function sessionUnauthorized(string $reason): WP_REST_Response
    {
        Logger::audit('auth_session_rejected', ['reason' => $reason]);
        return self::sessionHeaders(ApiResponse::error('bcc_unauthorized', 'Not signed in.', 401));
    }

    /**
     * Every /auth/session response — 200, 401, 409, 429 — is per-token and
     * must never be cached or served to a different Authorization.
     */
    /**
     * F-462: the token's state could not be read (or, F-495, a revocation
     * could not be recorded). 503 `bcc_unavailable`, private and never
     * stored: the client keeps its session and tries again, instead of
     * signing the member out on a database blip.
     */
    private static function stateUnavailable(): WP_REST_Response
    {
        return BearerAuth::unavailableResponse();
    }

    private static function sessionHeaders(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');
        $response->header('Vary', 'Authorization');
        return $response;
    }

    /**
     * POST /auth/logout-everywhere — destructive credential-class
     * mutation. Bumps the user's token-version counter so every
     * outstanding JWT (including the request's own bearer) fails the
     * version check on its next use, destroys every WordPress cookie
     * session and deletes every application password (H3). Writes a
     * `sessions_revoked_all` audit row + fires the AccountSecurityMailer
     * confirmation email.
     *
     * BCC sessions are bearer tokens only: no BCC route sets a WordPress
     * auth cookie (they used to, but every caller is the NextAuth server or
     * a `credentials: "omit"` fetch, so no browser ever stored one; the
     * cookie only left a 14-day WordPress session behind that sign-out
     * could not end). So POST /auth/logout has no cookie to clear.
     *
     * The current token IS revoked; the response is the last
     * authenticated reply this session will get. The client MUST call
     * NextAuth `signOut()` immediately after a 200 so the local
     * session state matches the server.
     *
     * Throttle: 5/60/user (`logout_everywhere` bucket). Low cardinality —
     * a user has no reason to fire this more than a few times per
     * minute, and the destructive blast-radius justifies a tight cap.
     */
    public function logoutEverywhere(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Throttle BEFORE the destructive mutation — per
        // project_destructive_mutation_hardening Tier 1 doctrine:
        // Throttle::allow runs BEFORE credential gates.
        if (!\BCC\Core\Security\Throttle::allow('logout_everywhere', 5, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        // Mutation: bump the token-version meta. Every outstanding JWT
        // for this user fails ERR_REVOKED on next use, including the
        // bearer that authenticated THIS request. F-495: when that write
        // does not land, nothing was revoked, so the answer is 503 (try
        // again), never 200. The WordPress-side credentials and the push
        // subscriptions below are still cut: each is its own write.
        $revoked = JwtToken::revokeAllForUser($userId) !== null;

        // ...and every emailed sign-in proof of the account (the verify links
        // and the pending email code, each attempted whatever the other's
        // result): each one signs the account in, so none may outlive "sign
        // out everywhere". A void that did not land is only logged (a code
        // that could not be burned too, by AuthSupport::burnEmailOtp()): the
        // tokens, the WordPress credentials and the push subscriptions are
        // this route's answer, and they are handled as before.
        if (!AuthSupport::voidEmailProofsAfterRotation($userId)) {
            Logger::warning('[bcc-trust] sign out everywhere: verify links not voided; links mailed before it still work', [
                'user_id' => $userId,
            ]);
        }

        if ($revoked) {
            // F-508: the audit row and the "sessions revoked" email come
            // AFTER the revocation landed, so neither claims one that did
            // not happen, and a retried 503 repeats neither. The audit row
            // still comes before the mailer, so the in-app timeline records
            // the action even if the mail fails. Neither throws; a mail
            // failure records a DegradationMetric.
            AuditLogger::log('sessions_revoked_all', $userId, [], 'user', $userId);
            AccountSecurityMailer::sessionsRevokedAll($userId);
        } else {
            // Audited for admins (SessionsPage), not on the member's timeline.
            AuditLogger::log('sessions_revoke_failed', $userId, [], 'user', $userId);
        }

        // ...and every WordPress-side credential of the account (security
        // review 2026-11-18, H3): its cookie sessions (an admin's wp-admin;
        // any member session from wp-login.php, or one of the 14-day
        // sessions BCC's own sign-ins created while they still set a WP
        // cookie) and its application passwords, which never expire.
        \WP_Session_Tokens::get_instance($userId)->destroy_all();
        \WP_Application_Passwords::delete_all_application_passwords($userId);

        // Revoking every token must also stop pushes to every device: a
        // push subscription outlives the session that registered it, so
        // without this a "sign out everywhere" kept notifying (and leaking
        // notification text to) the very devices it was meant to cut off.
        // Each device re-registers on its next sign-in. [F-76]
        (new PushSubscriptionRepository())->deleteAllForUser($userId);

        if (!$revoked) {
            return self::stateUnavailable();
        }

        $response = ApiResponse::ok(['ok' => true]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * POST /auth/refresh — silent-refresh path for clients whose
     * Bearer JWT has expired within the REFRESH_GRACE_SECONDS window.
     * Mobile-survivability seam.
     *
     * Contract:
     *   Input:  Authorization: Bearer <expired-or-near-expiry JWT>
     *   Output: { token, expires_in, token_type }      — canonical envelope
     *   Errors: bcc_unauthorized (missing/malformed bearer, JWT decode failed,
     *                             grace exceeded, user suspended)
     *           bcc_rate_limited (Throttle)
     *           bcc_invalid_state (handle missing — mirrors token())
     *
     * Security posture:
     *   - Every JWT check OTHER than `exp` is identical to the canonical
     *     decode path: signature, issuer, audience, version, revocation
     *     (tv claim) all enforced. A token whose signing-key rotated, or
     *     whose user was revoked via revokeAllForUser, can NEVER refresh.
     *   - Suspended users cannot refresh (Permissions::is_not_suspended).
     *     A user account flagged compromised mid-session loses refresh
     *     capability on the next attempt.
     *   - Per-user Throttle limits replay attempts on the grace window.
     *   - Grace window is bounded (REFRESH_GRACE_SECONDS = 86400). After
     *     that the path 401s and the user re-authenticates fully.
     *   - One sign-in lasts at most JwtToken::MAX_SESSION_SECONDS (90 days),
     *     counted from the real sign-in: past it nothing is renewed, and a
     *     renewed token never ends after it. A token that doesn't say when
     *     its sign-in began is not renewed; it runs to its own end.
     *
     * Every refusal goes through refusedRefresh(), which counts and logs it.
     * One never gets here: when the state of a token that still counts can't
     * be read, BearerAuth answers the 503 before the route runs.
     *
     *   - F-282: the presented token is RETIRED once the new one is minted
     *     (JwtToken::retireAfterRefresh): it keeps working for
     *     REFRESH_OVERLAP_SECONDS so the session's other tabs and in-flight
     *     requests can pick up the new token, then fails everywhere. Before,
     *     it stayed usable until exp + the refresh grace, so a copy taken
     *     before the refresh outlived it by days.
     *
     * Not in scope:
     *   - Rotating refresh tokens (single-use, separate from access JWT).
     *     revokeAllForUser is the kill switch for compromised accounts.
     */
    public function refresh(WP_REST_Request $request): WP_REST_Response
    {
        // IP-keyed throttle (the caller is not yet authenticated by the
        // standard means — we're INSIDE the auth-recovery path).
        if (!\BCC\Core\Security\Throttle::allow('auth_refresh', AuthSupport::REFRESH_RATE_LIMIT, 60)) {
            return self::refusedRefresh('limited', ApiResponse::error('bcc_rate_limited', 'Too many refresh attempts.', 429));
        }

        $authHeader = (string) ($request->get_header('Authorization') ?? '');
        if (stripos($authHeader, 'Bearer ') !== 0) {
            return self::refusedRefresh('no_token', ApiResponse::error('bcc_unauthorized', 'Bearer token required.', 401));
        }
        $token = trim(substr($authHeader, 7));
        if ($token === '') {
            return self::refusedRefresh('no_token', ApiResponse::error('bcc_unauthorized', 'Bearer token required.', 401));
        }

        $decoded = JwtToken::decodeForRefresh($token);
        if ($decoded['ok'] !== true && $decoded['error'] === JwtToken::ERR_STATE_UNAVAILABLE) {
            // F-462: whether this token was revoked, signed out or retired is
            // unknown. Mint nothing, write nothing; the client tries again.
            return self::refusedRefresh('unavailable', self::stateUnavailable());
        }
        if ($decoded['ok'] !== true) {
            // F-305: a suspension revokes every token (F-119), so a suspended
            // member's refresh fails HERE, before any suspension check, and
            // read as a plain sign-out. Say why, so the client can show the
            // notice and send them to sign in again (read-only). Only for a
            // REVOKED token (the signature verified) of a user KNOWN to be
            // suspended; everything else stays the uniform 401.
            if ($decoded['error'] === JwtToken::ERR_REVOKED
                && AuthSupport::resolveSuspended((int) ($decoded['user_id'] ?? 0))
            ) {
                return self::refusedRefresh('suspended', ApiResponse::error(
                    'bcc_forbidden',
                    'Your account is suspended. Sign in again to browse read-only.',
                    403,
                    ['reason_code' => 'account_suspended']
                ));
            }
            // Don't leak the specific JWT failure code — every failure
            // is bcc_unauthorized to the client. The PHP-side audit log
            // is the place to inspect the underlying error if needed.
            return self::refusedRefresh(
                self::refusedRefreshKind($decoded['error']),
                ApiResponse::error('bcc_unauthorized', 'Token cannot be refreshed.', 401)
            );
        }

        $payload = $decoded['payload'];
        $userId  = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
        if ($userId <= 0) {
            return self::refusedRefresh('invalid', ApiResponse::error('bcc_unauthorized', 'Token cannot be refreshed.', 401));
        }

        // The longest one sign-in may last. Refused like any ended sign-in,
        // and before anything is written.
        $session = JwtToken::sessionOf($payload);
        if ($session['started_at'] <= 0 || JwtToken::continuationLifetime($session) === 0) {
            return self::refusedRefresh('ended', ApiResponse::error('bcc_unauthorized', 'Token cannot be refreshed.', 401));
        }

        // F-305 (user decision 2026-11-12): a suspended member stays signed
        // in READ-ONLY, so a suspension no longer refuses the refresh. The
        // response carries `suspended` for the notice; every write gate
        // refuses on its own. (The suspension itself revoked every token
        // minted before it — see the REVOKED branch above.)

        // Re-read the handle from authoritative storage rather than
        // trusting the JWT payload — a handle change since the original
        // mint should be reflected in the fresh token.
        $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
        if ($handle === '') {
            return self::refusedRefresh('no_handle', ApiResponse::error(
                'bcc_invalid_state',
                'Account is missing a handle — re-login required.',
                409
            ));
        }

        // F-282: the old token stops working once the overlap has passed.
        // F-462: retired BEFORE the new one is minted, so a retired list that
        // cannot be read (and so must not be written) mints nothing. Safe in
        // this order: the old token keeps its overlap, and refreshing it again
        // within the overlap keeps the first cutoff.
        if (!JwtToken::retireAfterRefresh($payload)) {
            return self::refusedRefresh('unavailable', self::stateUnavailable());
        }

        // A refresh continues the same sign-in: keep when it began (F-253's
        // "wallet linked before this sign-in" rule must not reset here).
        $fresh = JwtToken::encodeContinuation($userId, $handle, $session);

        Logger::audit('token_refreshed', [
            'user_id' => $userId,
        ]);

        $response = ApiResponse::ok([
            'token'      => $fresh['token'],
            'expires_in' => $fresh['expires_in'],
            'token_type' => 'Bearer',
            'suspended'  => AuthSupport::resolveSuspended($userId),
            'can_moderate' => AuthSupport::resolveCanModerate($userId),
            ...AuthSupport::termsPendingFlag($userId),
        ]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Count a refused renewal, log it now and then, and hand the answer back
     * untouched. The line carries the kind and how many of it there were this
     * hour: never the member, their address or anything of the token.
     *
     * Read before and after, so that two refusals at the same moment can log
     * a step twice but never skip it.
     *
     * @param key-of<self::REFUSED_REFRESH_KINDS> $kind
     */
    private static function refusedRefresh(string $kind, WP_REST_Response $answer): WP_REST_Response
    {
        $before = DegradationMetrics::readEvent(self::REFUSED_REFRESH_COUNTER, $kind, time());
        DegradationMetrics::record(self::REFUSED_REFRESH_COUNTER, $kind);
        $count = DegradationMetrics::readEvent(self::REFUSED_REFRESH_COUNTER, $kind, time());

        foreach (self::REFUSED_REFRESH_LINES_AT as $step) {
            if ($before < $step && $step <= $count) {
                $line = ['kind' => $kind, 'this_hour' => $count];
                self::REFUSED_REFRESH_KINDS[$kind]
                    ? Logger::warning('[bcc-trust] sign-in renewal refused', $line)
                    : Logger::audit('[bcc-trust] sign-in renewal refused', $line);
                break;
            }
        }

        return $answer;
    }

    /** @return key-of<self::REFUSED_REFRESH_KINDS> the kind for a JwtToken::ERR_* */
    private static function refusedRefreshKind(string $error): string
    {
        return match ($error) {
            JwtToken::ERR_EXPIRED                        => 'ended',
            JwtToken::ERR_LOGGED_OUT                     => 'signed_out',
            JwtToken::ERR_REVOKED, JwtToken::ERR_CUT_OFF => 'switched_off',
            JwtToken::ERR_SUPERSEDED                     => 'replaced',
            default                                      => 'invalid',
        };
    }
}
