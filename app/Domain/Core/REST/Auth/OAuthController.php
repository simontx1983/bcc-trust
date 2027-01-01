<?php
/**
 * OAuthController — /auth OAuth SSO bridge routes.
 *
 * Routes:
 *   - POST /auth/oauth          — OAuth SSO bridge (find user → JWT / handle_required)
 *   - POST /auth/oauth-complete — create a BCC account from an OAuth challenge
 *
 * Split out of AuthEndpoint (Phase 11 architecture split #3 of 4). Route
 * blocks + handler bodies are VERBATIM; shared helpers + constants moved
 * to AuthSupport. The OAuth-only server-to-server gate (oauthBridgeGate)
 * stays a private method here. No OAuth state-binding, provider-token
 * storage, or key string changed.
 *
 * @package BCC\Trust\Core\REST\Auth
 * @since V1 (Phase 11 split — 2026-06)
 */

namespace BCC\Trust\Core\REST\Auth;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\AuthMailer;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Services\OAuthIdentity;
use BCC\Trust\Core\Services\TermsConfirmation;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\JwtToken;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthController
{
    /**
     * Max clock skew (seconds) tolerated on a signed /auth/oauth bridge
     * request, and the TTL of its single-use nonce. Bounds how long a
     * captured signed request stays replayable.
     */
    private const OAUTH_BRIDGE_MAX_SKEW_SECONDS = 300;

    public static function register(): void
    {
        $instance = new self();

        // POST /auth/oauth — OAuth SSO bridge.
        // Finds an existing BCC user by OAuth provider ID or email, mints a JWT
        // (same AuthTokenResponse shape as /auth/login), and returns it. When no
        // matching user is found, issues a short-lived provider_token and returns
        // {status: "handle_required"} so the frontend can collect a handle before
        // creating the account via /auth/oauth-complete.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/oauth',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'oauthLogin'],
                'permission_callback' => '__return_true',
                'args' => [
                    'provider' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'provider_id' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'email' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => '',
                        // As sent: oauthLogin() decides whether it is a plain address.
                        'sanitize_callback' => static fn ($value): string => is_string($value) ? $value : '',
                    ],
                    'display_name' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // POST /auth/oauth-complete — create a new BCC account from an OAuth
        // handle-required challenge. Consumes the provider_token issued by
        // /auth/oauth, validates and reserves the handle, creates the WP user,
        // and returns a full JWT so the frontend can establish a NextAuth session
        // via the bcc-verified bridge.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/oauth-complete',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'oauthComplete'],
                'permission_callback' => '__return_true',
                'args' => [
                    'provider_token' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'handle' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'display_name' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'email' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_email',
                    ],
                ],
            ]
        );
    }

    /**
     * Server-to-server gate for the OAuth SSO bridge.
     *
     * `/auth/oauth` trusts the caller's asserted OAuth identity (provider +
     * email) to mint a JWT, so it MUST only be reachable by the trusted
     * NextAuth backend — which performs the actual Google/Twitter token
     * verification before calling here.
     *
     * The caller proves it holds `BCC_OAUTH_BRIDGE_SECRET` by SIGNING each
     * request rather than transmitting the secret (audit HIGH #4). It sends:
     *   - x-bcc-oauth-timestamp — unix seconds, must be within the skew window
     *   - x-bcc-oauth-nonce     — random, single-use within that window
     *   - x-bcc-oauth-signature — hex HMAC-SHA256(secret, "{ts}\n{nonce}\n{rawBody}")
     * The secret is now a signing key that never crosses the wire, so a
     * TLS-terminating proxy or a request log can't capture a replayable
     * bearer value; the timestamp + single-use nonce bound replay of a
     * captured signed request. The old x-bcc-oauth-secret bearer header is no
     * longer accepted (atomic cutover with the NextAuth caller).
     *
     * Without this gate the endpoint is a pre-auth account takeover: an
     * anonymous caller could POST a victim's email and receive a valid session
     * JWT for that account (password + email-2FA both bypassed).
     *
     * Fail-closed: if the secret isn't configured, refuse — OAuth SSO stays
     * disabled until an operator pins the secret rather than running open.
     *
     * @return WP_REST_Response|null  Error response when the gate fails; null when OK.
     */
    private function oauthBridgeGate(WP_REST_Request $request): ?WP_REST_Response
    {
        $secret = defined('BCC_OAUTH_BRIDGE_SECRET')
            ? (string) constant('BCC_OAUTH_BRIDGE_SECRET')
            : '';
        if ($secret === '') {
            Logger::error('[AuthEndpoint] BCC_OAUTH_BRIDGE_SECRET not configured — /auth/oauth disabled');
            return ApiResponse::error('bcc_internal', 'OAuth bridge not configured.', 500);
        }

        $timestamp = (string) $request->get_header('x-bcc-oauth-timestamp');
        $nonce     = (string) $request->get_header('x-bcc-oauth-nonce');
        $signature = (string) $request->get_header('x-bcc-oauth-signature');

        if ($timestamp === '' || $nonce === '' || $signature === '') {
            return ApiResponse::error('bcc_unauthorized', 'OAuth bridge authentication failed.', 401);
        }

        // Timestamp must be a fresh unix time within the skew window.
        if (!ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > self::OAUTH_BRIDGE_MAX_SKEW_SECONDS
        ) {
            return ApiResponse::error('bcc_unauthorized', 'OAuth bridge authentication failed.', 401);
        }

        // Verify the HMAC over timestamp + nonce + raw body BEFORE spending a
        // nonce, so bad-signature floods can't churn the nonce store.
        $expected = hash_hmac(
            'sha256',
            $timestamp . "\n" . $nonce . "\n" . $request->get_body(),
            $secret
        );
        if (!hash_equals($expected, $signature)) {
            return ApiResponse::error('bcc_unauthorized', 'OAuth bridge authentication failed.', 401);
        }

        // Single-use nonce — rejects replay of a captured, still-in-window
        // signed request.
        if (!AuthSupport::consumeOauthBridgeNonce($nonce, self::OAUTH_BRIDGE_MAX_SKEW_SECONDS)) {
            return ApiResponse::error('bcc_unauthorized', 'OAuth bridge authentication failed.', 401);
        }

        return null;
    }

    /**
     * The address exactly as the provider confirmed it, or ''.
     *
     * An address counts only when WordPress's own cleaning leaves it as it
     * is. Any other one is no address here, as for a provider that sends
     * none: /auth/oauth-complete then asks for one, and a code confirms it.
     */
    private static function plainEmail(string $email): string
    {
        return sanitize_email($email) === $email ? $email : '';
    }

    /**
     * POST /auth/oauth — OAuth SSO login bridge.
     *
     * Called by the Next.js `signIn` callback after a successful Google/Twitter
     * OAuth redirect. Looks up the BCC user by provider ID (stored in user meta)
     * or by email (first-time link for users who already have an email account).
     *
     * Existing user → mint JWT → return AuthTokenResponse (same as /auth/login).
     * New user → generate provider_token → return {status:"handle_required", provider_token}.
     *
     * The caller checks `status === "handle_required"` and redirects to
     * /signup/complete-profile?pt=<provider_token> to collect a handle before
     * creating the account via /auth/oauth-complete.
     */
    public function oauthLogin(WP_REST_Request $request): WP_REST_Response
    {
        // Server-to-server secret — only the NextAuth backend (which already
        // verified the Google/Twitter token) may reach this. Closes the
        // pre-auth account-takeover; see oauthBridgeGate().
        $gate = $this->oauthBridgeGate($request);
        if ($gate !== null) {
            return $gate;
        }

        $provider    = (string) $request->get_param('provider');
        $providerId  = (string) $request->get_param('provider_id');
        $email       = self::plainEmail((string) $request->get_param('email'));

        if (!in_array($provider, ['google', 'twitter', 'github'], true)) {
            return ApiResponse::error('bcc_invalid_request', 'Unsupported OAuth provider.', 400);
        }
        if ($providerId === '') {
            return ApiResponse::error('bcc_invalid_request', 'provider_id is required.', 400);
        }

        // Throttle per PROVIDER IDENTITY (+ a route-wide ceiling), AFTER the
        // HMAC bridge gate (F-131): unsigned junk never touches a bucket, and
        // every signed call is a completed provider sign-in. Not per IP —
        // every call comes from the frontend server's single IP, so a per-IP
        // bucket was shared by every Google/X sign-in.
        if (!AuthSupport::allowIdentityAttempt(
            'oauth_login',
            $provider . "\n" . $providerId,
            AuthSupport::OAUTH_LOGIN_RATE_LIMIT,
            AuthSupport::OAUTH_LOGIN_GLOBAL_LIMIT
        )) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please wait.', 429);
        }

        // Is the forwarded email one the PROVIDER verified? Only when the
        // signed bridge payload says so explicitly (`email_verified: true`,
        // a JSON boolean) AND the provider is one whose verification we
        // trust (Google, GitHub). Fail closed otherwise — an email's mere presence
        // proves nothing (a provider can return an unverified address).
        $emailVerifiedByProvider = AuthSupport::isProviderVerifiedEmail(
            $provider,
            $email,
            $request->get_param('email_verified')
        );

        // Lookup order:
        //   1. Exact provider-ID match: the sign-in link in user meta, or a
        //      connection made by the guarded Connect step (see OAuthIdentity).
        //      Exactly one member must hold it; two or more is refused and
        //      audited, never picked between.
        //   2. Email match (covers users who signed up with email/password and
        //      are signing in via OAuth for the first time with the same email).
        //      Only applies when the provider VERIFIED the email (above) AND
        //      the matched account's own email is proven — see the gate below.
        //      Taken under the identity's lock, with the lookup repeated inside.
        $identity = new OAuthIdentity();
        try {
            $holders = $identity->holders($provider, $providerId);
        } catch (RepositoryException $e) {
            Logger::error('[bcc-trust] oauth identity lookup failed', ['provider' => $provider]);
            return ApiResponse::error('bcc_unavailable', 'Sign-in is unavailable. Please try again.', 503);
        }
        if (count($holders) > 1) {
            OAuthIdentity::auditAmbiguous($provider, $providerId, $holders);
            return self::identityRefused();
        }
        $userId = $holders[0] ?? null;

        if ($userId === null && $emailVerifiedByProvider) {
            $wpUser = get_user_by('email', $email);
            if ($wpUser instanceof \WP_User) {
                $candidateId = (int) $wpUser->ID;
                // Anti-pre-registration gate: link by email ONLY into an account
                // whose email ownership was proven ('1'). Fail closed on '0'
                // (pending: email signup, X signup, wallet signup), '' (legacy,
                // never verified) and anything else — an email match against an
                // unproven address proves nothing about identity. Without this,
                // an attacker could sign up (wallet or X) with a victim's
                // address and the victim's first Google sign-in would land
                // inside the attacker's account. A '' account can verify via
                // /auth/resend-verification and link afterwards.
                $emailVerified = (string) get_user_meta($candidateId, AuthSupport::META_EMAIL_VERIFIED, true);
                if (AuthSupport::mayLinkOauthByEmail($emailVerified)) {
                    if (!OAuthIdentity::acquire($provider, $providerId)) {
                        return ApiResponse::error('bcc_unavailable', 'Sign-in is unavailable. Please try again.', 503);
                    }
                    try {
                        // Look again inside the lock: another request may have
                        // taken the identity since the check above.
                        try {
                            // Writers look at every claim, a connection from before the marker included.
                            $again = $identity->claimants($provider, $providerId);
                        } catch (RepositoryException $e) {
                            Logger::error('[bcc-trust] oauth identity lookup failed', ['provider' => $provider]);
                            return ApiResponse::error('bcc_unavailable', 'Sign-in is unavailable. Please try again.', 503);
                        }
                        if (count($again) > 1) {
                            OAuthIdentity::auditAmbiguous($provider, $providerId, $again);
                            return self::identityRefused();
                        }
                        if ($again !== [] && $again[0] !== $candidateId) {
                            return self::identityClaimed();
                        }
                        $userId = $candidateId;
                        // Store the OAuth link so the next sign-in skips the email lookup.
                        update_user_meta($userId, AuthSupport::META_OAUTH_PREFIX . $provider, $providerId);
                        $identity->releaseFormer($userId, $provider, $providerId);
                    } finally {
                        OAuthIdentity::release($provider, $providerId);
                    }
                    // A new identity was just attached to this account. Revoke
                    // every Bearer token minted before the link, so a session
                    // that predates it (e.g. one held by whoever created the
                    // account before the email was proven) cannot outlive it.
                    // Revoke FIRST; the token minted below carries the bumped
                    // version and survives. Provider-id sign-ins (the lookup
                    // above) do not reach this branch, so only the first link
                    // revokes.
                    JwtToken::revokeAllForUser($userId);
                    // Members are told when a sign-in method is added. This
                    // link has no setting to remove it under, so the notice
                    // omits that step. Best effort: a failed mail never
                    // blocks the sign-in.
                    try {
                        AccountSecurityMailer::signInMethodAdded($userId, $provider, false);
                    } catch (\Throwable $e) {
                        // counted by the mailer when it can be; the sign-in stands
                    }
                }
            }
        }

        if ($userId !== null) {
            $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
            if ($handle === '') {
                return ApiResponse::error(
                    'bcc_invalid_state',
                    'Account is missing a handle — contact support.',
                    409
                );
            }

            $token = JwtToken::encodeNewSession($userId, $handle);

            do_action('bcc_user_login', $userId, $handle);

            Logger::audit('user_login_oauth', [
                'user_id'  => $userId,
                'provider' => $provider,
            ]);

            $response = ApiResponse::ok([
                'user_id'          => $userId,
                'handle'           => $handle,
                'token'            => $token,
                'expires_in'       => AuthSupport::JWT_TTL_SECONDS,
                'token_type'       => 'Bearer',
                'in_good_standing' => AuthSupport::resolveInGoodStanding($userId),
                // F-305: a suspended member signs in READ-ONLY; the client shows
                // the suspension notice from this flag. Every write gate refuses.
                'suspended'        => AuthSupport::resolveSuspended($userId),
                'can_moderate'     => AuthSupport::resolveCanModerate($userId),
                ...AuthSupport::termsPendingFlag($userId),
            ]);
            $response->header('Cache-Control', 'no-store');
            return $response;
        }

        // No matching user. If a member already has this provider account
        // connected (a connection that does not sign in, e.g. one made before
        // the marker), do not offer a second account for it: say so now. The
        // sign-up repeats this check under the identity's lock.
        try {
            if ($identity->claimants($provider, $providerId) !== []) {
                return self::identityClaimed();
            }
        } catch (RepositoryException $e) {
            Logger::error('[bcc-trust] oauth identity lookup failed', ['provider' => $provider]);
            return ApiResponse::error('bcc_unavailable', 'Sign-in is unavailable. Please try again.', 503);
        }

        // Issue a provider_token so the frontend can
        // collect a handle and create the account via /auth/oauth-complete.
        $providerToken = bin2hex(random_bytes(32));
        AuthSupport::storeOauthProviderToken($providerToken, [
            'provider'       => $provider,
            'provider_id'    => $providerId,
            'email'          => $email,
            // Carried server-side so oauth-complete never has to infer it
            // from the email's presence.
            'email_verified' => $emailVerifiedByProvider,
        ]);

        $response = ApiResponse::ok([
            'status'         => 'handle_required',
            'provider_token' => $providerToken,
            'email'          => $email,
        ]);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * POST /auth/oauth-complete — finish OAuth signup by choosing a handle.
     *
     * Consumes the provider_token issued by /auth/oauth, creates a BCC account
     * (random password), links the OAuth provider ID in user meta, and returns
     * a full JWT.
     *
     * If /auth/oauth didn't capture an email for this provider (Twitter), the
     * `email` param is required here — /signup/complete-profile collects it.
     * An address the provider did not confirm belongs to nobody until its code
     * or link comes back: it waits (PendingEmailService::
     * META_PENDING_SIGNUP_EMAIL), and the account carries a stand-in address
     * meanwhile, as after a wallet sign-up.
     *
     * Validation errors (invalid handle, handle taken, invalid/missing email,
     * email taken) leave the provider_token intact so the user can correct and
     * retry without restarting the OAuth flow. The token is consumed only when
     * user creation succeeds.
     *
     * F-294: a retry is the same sign-up. A second submit with the same
     * provider_token used to answer "That handle is already taken." (two
     * submits racing, both reading the token before either consumed it) or
     * "Session expired." (a retry after the first had succeeded and consumed
     * it). Now:
     *   - submits for one token are serialised by an advisory lock, so the
     *     second waits for the first instead of racing it;
     *   - a successful create remembers (token hash → account + its token
     *     version) for OAUTH_RETRY_SECONDS, and ONE retry of the same
     *     request signs in as that account: a fresh session, the same 201
     *     response shape. No second account, no second mail.
     * The token sits in the complete-profile URL, so the replay is kept as
     * narrow as a lost response needs (review, blocking): one use (the
     * marker is deleted, under the lock, before anything is answered), two
     * minutes, the SAME handle, and no "sign out everywhere" since. Anything
     * else answers the spent-token 400. Only a hash of the token is stored;
     * the token itself stays single-use for CREATING an account.
     */
    public function oauthComplete(WP_REST_Request $request): WP_REST_Response
    {
        if (!\BCC\Core\Security\Throttle::allow('oauth_complete', AuthSupport::OAUTH_COMPLETE_RATE_LIMIT, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please wait.', 429);
        }

        // Before anything is stored or used up.
        $refusal = TermsConfirmation::signUpRefusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $providerToken = sanitize_text_field((string) $request->get_param('provider_token'));
        if ($providerToken === '') {
            return ApiResponse::error('bcc_invalid_request', 'provider_token is required.', 400);
        }

        $lockKey = self::OAUTH_COMPLETE_LOCK_PREFIX . self::tokenHash($providerToken);
        if (!\BCC\Core\DB\AdvisoryLock::acquire($lockKey, self::OAUTH_COMPLETE_LOCK_WAIT)) {
            // The other submit still holds it; nothing was created by this one.
            return ApiResponse::error('bcc_unavailable', 'Your sign-up is still being completed. Please try again.', 503);
        }
        try {
            $doneKey = self::OAUTH_DONE_PREFIX . self::tokenHash($providerToken);
            $done    = get_transient($doneKey);
            if ($done !== false) {
                return self::replayCompletedSignup($doneKey, $done, $request);
            }

            return $this->completeOauthSignup($request, $providerToken);
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($lockKey);
        }
    }

    /**
     * F-294: the one retry a completed provider_token may answer (see
     * oauthComplete()). Runs under the token's lock.
     *
     * @param mixed $done the completion marker: {user_id, tv}
     */
    private static function replayCompletedSignup(string $doneKey, $done, WP_REST_Request $request): WP_REST_Response
    {
        // Single use: the marker goes FIRST. Under this token's lock no
        // other submit can read it in between, so whatever happens below,
        // it never answers again. A delete that fails refuses the replay.
        if (!delete_transient($doneKey) || !is_array($done)) {
            return self::spentProviderToken();
        }
        $userId = (int) ($done['user_id'] ?? 0);
        $tv     = $done['tv'] ?? null;
        if ($userId <= 0 || !is_int($tv) || get_userdata($userId) === false) {
            return self::spentProviderToken();
        }

        // The same request only: the handle it created. And not after a
        // "sign out everywhere", which moves the account's token version.
        $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
        $asked  = strtolower(trim((string) $request->get_param('handle')));
        // F-462: the guarded read, refused when unknown (null !== an int).
        if ($handle === '' || $asked !== $handle || JwtToken::tokenVersion($userId) !== $tv) {
            return self::spentProviderToken();
        }

        Logger::audit('oauth_complete_retry_signin', ['user_id' => $userId]);

        return self::signedInResponse($userId, $handle);
    }

    /**
     * One identity found on more than one member: a generic refusal that
     * says nothing about who holds it. The audit line has the detail.
     */
    private static function identityRefused(): WP_REST_Response
    {
        return ApiResponse::error('bcc_invalid_state', 'This sign-in cannot be used right now. Contact support.', 409);
    }

    /**
     * The provider account is already connected to a member, but this sign-in
     * is not that member's (or cannot be shown to be). Names no one.
     */
    private static function identityClaimed(): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_conflict',
            'That account is already linked to a member. Sign in to that member first.',
            409
        );
    }

    /**
     * The handle or the address is in use. `reason_code` says which of the
     * two, and only when the provider confirmed the address: then it is the
     * caller's own. With a typed address the answer carries no reason,
     * neither for the address nor for the handle.
     */
    private static function taken(string $message, string $reason, bool $emailProviderVerified): WP_REST_Response
    {
        return ApiResponse::error('bcc_conflict', $message, 409, $emailProviderVerified ? ['reason_code' => $reason] : null);
    }

    private static function spentProviderToken(): WP_REST_Response
    {
        return ApiResponse::error('bcc_invalid_oauth_token', 'Session expired. Please sign in again.', 400);
    }

    /**
     * F-294: how long a completed provider_token can answer its one retry.
     * Enough for a lost response, no more: the token is in a URL.
     */
    public const OAUTH_RETRY_SECONDS = 120;

    /** F-294: how long a second submit waits for the first (seconds). */
    private const OAUTH_COMPLETE_LOCK_WAIT = 5;

    private const OAUTH_COMPLETE_LOCK_PREFIX = 'bcc_oauth_complete_';
    private const OAUTH_DONE_PREFIX          = 'bcc_oauth_done_';

    private static function tokenHash(string $providerToken): string
    {
        return substr(hash('sha256', $providerToken), 0, 40);
    }

    /**
     * The 201 every successful oauth-complete answers with, for $userId: a
     * fresh session.
     */
    private static function signedInResponse(int $userId, string $handle): WP_REST_Response
    {
        $response = ApiResponse::ok([
            'user_id'          => $userId,
            'handle'           => $handle,
            'token'            => JwtToken::encodeNewSession($userId, $handle),
            'expires_in'       => AuthSupport::JWT_TTL_SECONDS,
            'token_type'       => 'Bearer',
            'in_good_standing' => AuthSupport::resolveInGoodStanding($userId),
            // F-305: a suspended member signs in READ-ONLY; the client shows
            // the suspension notice from this flag. Every write gate refuses.
            'suspended'        => AuthSupport::resolveSuspended($userId),
            'can_moderate'     => AuthSupport::resolveCanModerate($userId),
            ...AuthSupport::termsPendingFlag($userId),
        ], 201);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /** The create path, under the per-token lock (see oauthComplete()). */
    private function completeOauthSignup(WP_REST_Request $request, string $providerToken): WP_REST_Response
    {
        // No server-to-server secret gate here (unlike /auth/oauth): this
        // endpoint is browser-called from /signup/complete-profile, and its
        // security rests on the provider_token — an unforgeable, single-use,
        // server-issued capability that ONLY the secret-gated /auth/oauth can
        // mint, carrying server-stored (not client-supplied) provider data.
        $handle        = strtolower(trim((string) $request->get_param('handle')));
        $displayName   = AuthSupport::sanitizePublicDisplayName(sanitize_text_field((string) $request->get_param('display_name')));

        if ($providerToken === '') {
            return ApiResponse::error('bcc_invalid_request', 'provider_token is required.', 400);
        }

        // Peek without consuming — validation errors below leave the token intact.
        $data = AuthSupport::peekOauthProviderToken($providerToken);
        if ($data === null) {
            return self::spentProviderToken();
        }

        $provider   = (string) ($data['provider'] ?? '');
        $providerId = (string) ($data['provider_id'] ?? '');
        $email      = (string) ($data['email'] ?? '');

        // '1' ONLY when the bridge explicitly said the provider verified this
        // email (stored on the provider token by oauthLogin as
        // `email_verified === true`, Google only). Fail closed: a stored
        // email without that bit — including every token minted before this
        // field existed — is treated as unverified, so the account starts
        // '0' and goes through the standard verify-email flow. Twitter's
        // OAuth2 user-context never returns an email, so
        // /signup/complete-profile collects it directly — required here
        // whenever the provider supplied none. A collected email is
        // USER-TYPED: never trusted for identity (see the email-fallback gate
        // in oauthLogin()).
        $emailProviderVerified = ($data['email_verified'] ?? false) === true
            && AuthSupport::isProviderVerifiedEmail($provider, $email, true)
            // F-458: on the reserved domain it is replaced by a typed one below.
            && \BCC\Trust\Core\Services\AccountRecoveryService::isUsableEmail($email);

        $handleService = Plugin::instance()->handleService();
        $err           = $handleService->validate($handle);
        if ($err !== null) {
            return ApiResponse::error($err, AuthSupport::handleErrorMessage($err), 422);
        }
        if (!$handleService->isAvailable($handle)) {
            return self::taken('That handle is already taken.', 'handle_taken', $emailProviderVerified);
        }

        // A name left empty is the handle, as in the wallet and password
        // sign-ups. The form never shows the provider's name, so it is not
        // used, and /auth/oauth does not keep it.
        if ($displayName === '') {
            $displayName = $handle;
        }

        // F-458: an address on the reserved placeholder domain is not usable,
        // from the provider or typed.
        if (!\BCC\Trust\Core\Services\AccountRecoveryService::isUsableEmail($email)) {
            // A typed address is never the provider's verified one.
            $emailProviderVerified = false;
            $email = sanitize_email((string) $request->get_param('email'));
            if (!\BCC\Trust\Core\Services\AccountRecoveryService::isUsableEmail($email)) {
                return ApiResponse::error(
                    'bcc_invalid_email',
                    'A valid email address is required.',
                    422
                );
            }
        }

        // The identity must not already be held by another member, and two
        // requests for the same identity must not both pass that check: take
        // its lock and look again inside it (see OAuthIdentity). Held until
        // the sign-in link is written.
        $identity       = new OAuthIdentity();
        $lockedIdentity = $provider !== '' && $providerId !== '';
        if ($lockedIdentity && !OAuthIdentity::acquire($provider, $providerId)) {
            return ApiResponse::error('bcc_unavailable', 'Your sign-up is still being completed. Please try again.', 503);
        }
        try {
            if ($lockedIdentity) {
                try {
                    $holders = $identity->claimants($provider, $providerId);
                } catch (RepositoryException $e) {
                    Logger::error('[bcc-trust] oauth identity lookup failed', ['provider' => $provider]);
                    return ApiResponse::error('bcc_unavailable', 'Sign-up is unavailable. Please try again.', 503);
                }
                if ($holders !== []) {
                    // The provider token stays valid; nothing was created.
                    return self::identityClaimed();
                }
            }

            $accountEmail = $email;
            $waiting      = [];
            if (!$emailProviderVerified) {
                // wp_insert_user() only sees the stand-in address, so whether
                // the typed one is in use is asked here.
                if (email_exists($email) !== false) {
                    return self::taken('An account with that email already exists.', 'email_taken', false);
                }
                $accountEmail = AuthSupport::newPlaceholderEmail();
                $waiting      = [\BCC\Trust\Core\Services\PendingEmailService::META_PENDING_SIGNUP_EMAIL => $email];
            }

            $login    = AuthSupport::deriveLogin($handle);
            $password = wp_generate_password(64, true, true);

            $userId = \BCC\Trust\Core\Services\AccountRecoveryService::createAccount([
                'user_login'   => $login,
                'user_email'   => $accountEmail,
                'user_pass'    => $password,
                'display_name' => $displayName,
                'role'         => 'subscriber',
                // Core saves meta_input BEFORE firing user_register, so the
                // handle-assignment hook in Plugin.php sees the chosen handle
                // and leaves it alone. The waiting address is stored here too:
                // there is never an account without it.
                'meta_input'   => [
                    HandleService::META_HANDLE => $handle,
                    ...$waiting,
                ],
            ], false, TermsConfirmation::shownIn($request)); // the password above is random and never shown

            if (is_wp_error($userId)) {
                $code = $userId->get_error_code();
                if ($code === 'existing_user_login' || AuthSupport::isDuplicateKeyError($userId)) {
                    return self::taken('That handle is already taken.', 'handle_taken', $emailProviderVerified);
                }
                if ($code === 'existing_user_email') {
                    return self::taken('An account with that email already exists.', 'email_taken', $emailProviderVerified);
                }
                if ($code === \BCC\Trust\Core\Services\AccountRecoveryService::ADDRESS_BUSY) {
                    return ApiResponse::error('bcc_unavailable', 'Your sign-up is still being completed. Please try again.', 503);
                }
                Logger::error('[bcc-trust] oauth-complete wp_insert_user failed', [
                    'code'     => $code,
                    'error'    => $userId->get_error_message(),
                    'provider' => $provider,
                ]);
                return ApiResponse::error('bcc_internal_error', 'Failed to create account.', 500);
            }

            $userIdInt = (int) $userId;
            update_user_meta($userIdInt, HandleService::META_HANDLE, $handle);
            // Provider-verified email (Google) → '1'. User-typed email (Twitter)
            // → '0' until /auth/verify-email succeeds. '0' blocks password login
            // (see login()) and the oauthLogin() email-fallback link, but NOT
            // provider sign-in — oauthLogin matches by provider ID first, so the
            // user keeps signing in with the provider they signed up with.
            update_user_meta($userIdInt, AuthSupport::META_EMAIL_VERIFIED, $emailProviderVerified ? '1' : '0');
            if (!$emailProviderVerified) {
                // The sign-up is still waiting for its code: that code sends the welcome mail.
                update_user_meta($userIdInt, AuthSupport::META_WELCOME_DUE, '1');
            }
            if ($provider !== '' && $providerId !== '') {
                update_user_meta($userIdInt, AuthSupport::META_OAUTH_PREFIX . $provider, $providerId);
                $identity->releaseFormer($userIdInt, $provider, $providerId);
            }
        } finally {
            if ($lockedIdentity) {
                OAuthIdentity::release($provider, $providerId);
            }
        }

        // Consume the provider_token only after the user row is committed.
        // F-294: one retry of this request signs in as this account, while
        // its token version stands (replayCompletedSignup()).
        set_transient(
            self::OAUTH_DONE_PREFIX . self::tokenHash($providerToken),
            ['user_id' => $userIdInt, 'tv' => JwtToken::currentTokenVersion($userIdInt)],
            self::OAUTH_RETRY_SECONDS
        );
        AuthSupport::consumeOauthProviderToken($providerToken);


        Logger::audit('user_signup', [
            'user_id'  => $userIdInt,
            'handle'   => $handle,
            'via'      => 'oauth',
            'provider' => $provider,
        ]);

        do_action('bcc_user_signup', $userIdInt, $handle);

        if ($emailProviderVerified) {
            // Welcome email — best-effort, mirrors finalizeVerification().
            // Provider-verified accounts are fully active immediately (no
            // separate verify-email step), so send here.
            AuthMailer::sendWelcomeEmail(
                $email,
                $handle,
                FrontendRedirect::defaultReturn('/')
            );
        } else {
            // User-typed email: send the standard verification email instead
            // (same OTP + link machinery as the email-signup path above).
            // finalizeVerification() sends the welcome email once verified;
            // /auth/resend-verification works for this account because the
            // flag is '0'. Best-effort — a mail failure does not roll back
            // the signup, and the JWT below is issued regardless.
            AuthSupport::beginEmailVerification($userIdInt, $email);
        }

        return self::signedInResponse($userIdInt, $handle);
    }
}
